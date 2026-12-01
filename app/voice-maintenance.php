<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli') exit(1);

umask(0077);

const DATA='/var/lib/kurenai';

function saveResult(string $name,array $data): void {

    $tmp=tempnam(DATA,'maintenance-');

    if($tmp===false) exit(1);

    try {
        $json=json_encode(
            $data,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_UNICODE |
            JSON_THROW_ON_ERROR
        );

        if(file_put_contents($tmp,$json)===false
            || !rename($tmp,DATA.'/'.$name.'.json')){
            throw new RuntimeException('保存失敗');
        }
    } finally {
        if(is_file($tmp)) unlink($tmp);
    }
}

function download(string $url): string {

    $ctx=stream_context_create([
        'http'=>[
            'timeout'=>20,
            'follow_location'=>0,
            'user_agent'=>'Voice-Maintenance-BOT/1.0'
        ],
        'ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true
        ]
    ]);

    $limit=4*1024*1024;

    $body=@file_get_contents(
        $url,false,$ctx,0,$limit+1
    );

    if($body===false || strlen($body)>$limit){
        throw new RuntimeException('公式情報の取得失敗');
    }

    return $body;
}

function versions(string $body,string $pattern): array {

    preg_match_all($pattern,$body,$m);

    $v=array_values(array_unique($m[1]));

    if(!$v){
        throw new RuntimeException('バージョン解析失敗');
    }

    usort($v,static fn($a,$b)=>version_compare($b,$a));

    return $v;
}

function inspectUpdates(string $nginx): int {

    $result=[
        'ts'=>time(),
        'components'=>[],
        'advisories'=>[]
    ];

    $failed=false;

    $checks=[

        'PHP'=>static function(): array {

            $branch=PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

            $data=json_decode(
                download(
                    'https://www.php.net/releases/index.php'
                    .'?json&max=1&version='.$branch
                ),
                true,512,JSON_THROW_ON_ERROR
            );

            $latest=(string)array_key_first($data);

            if(!preg_match('/^\d+\.\d+\.\d+$/D',$latest)
                || !str_starts_with($latest,$branch.'.')){
                throw new RuntimeException('PHP更新情報解析失敗');
            }

            return [
                'installed'=>PHP_VERSION,
                'latest'=>$latest,
                'security_release'=>in_array(
                    'security',
                    $data[$latest]['tags']??[],
                    true
                ),
                'status'=>version_compare(
                    PHP_VERSION,$latest,'<'
                )?'更新あり':'最新版と照合済み'
            ];
        },

        'Nginx'=>static function() use($nginx): array {

            $v=versions(
                download('https://nginx.org/en/download.html'),
                '~nginx-(\d+\.\d+\.\d+)\.tar\.gz~'
            );

            return [
                'installed'=>$nginx,
                'latest'=>$v[0],
                'status'=>$nginx==='未検出'
                    ?'ホストに未検出'
                    :'上流版情報・パッケージ照合が必要'
            ];
        },

        'Apache'=>static function(): array {

            $installed=trim(
                shell_exec(
                    '/usr/sbin/apache2 -v 2>/dev/null'
                )??''
            );

            if(!preg_match(
                '~Apache/(\d+\.\d+\.\d+)~',
                $installed,$m
            )){
                throw new RuntimeException('Apache検出失敗');
            }

            $v=versions(
                download('https://httpd.apache.org/download.cgi'),
                '~httpd-(2\.4\.\d+)\.tar\.(?:gz|bz2)~'
            );

            return [
                'installed'=>$m[1],
                'latest'=>$v[0],
                'status'=>'Debianパッケージの修正状況を別途確認'
            ];
        }
    ];

    foreach($checks as $name=>$check){

        try {
            $result['components'][$name]=$check();

        }catch(Throwable $ex){

            $failed=true;

            $result['components'][$name]=[
                'status'=>'ERROR',
                'error'=>$ex->getMessage()
            ];
        }
    }

    // 公式アドバイザリのページ更新検知
    $sources=[
        'PHP'=>'https://www.php.net/ChangeLog-8.php',
        'Nginx'=>'https://nginx.org/en/security_advisories.html',
        'Apache'=>'https://httpd.apache.org/security/vulnerabilities_24.html'
    ];

    $previous=json_decode(
        @file_get_contents(DATA.'/maintenance-update.json')?:'{}',
        true
    );

    foreach($sources as $name=>$url){

        $old=$previous['advisories'][$name]??[];

        try {

            $hash=hash('sha256',download($url));

            $changed=isset($old['hash'])
                && $old['hash']!==$hash;

            $result['advisories'][$name]=[
                'hash'=>$hash,
                'changed'=>$changed,
                'last_change'=>$changed
                    ?time():($old['last_change']??null),
                'url'=>$url
            ];

        }catch(Throwable $ex){

            $failed=true;

            $result['advisories'][$name]=array_merge(
                $old,
                ['error'=>$ex->getMessage(),'url'=>$url]
            );
        }
    }

    saveResult('maintenance-update',$result);

    echo json_encode(
        $result,
        JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE
    )."\n";

    return $failed?1:0;
}

function backup(): int {

    $base=DATA.'/maintenance-backups';

    if(!is_dir($base) && !mkdir($base,0700,true)){
        throw new RuntimeException('保存先作成失敗');
    }

    chmod($base,0700);

    $dir=$base.'/'.gmdate('Ymd-His')
        .'-'.bin2hex(random_bytes(3));

    if(!mkdir($dir,0700)){
        throw new RuntimeException('保存先作成失敗');
    }

    $files=[];
    $errors=[];

    $databases=[
        'site.sqlite',
        'access.sqlite',
        'intel.sqlite',
        'monitor.sqlite'
    ];

    foreach($databases as $name){

        $source=DATA.'/'.$name;

        if(!is_file($source)){

            if($name==='site.sqlite'){
                $errors[]='site.sqlite がありません';
            }

            continue;
        }

        $dest=$dir.'/'.$name;

        try {

            $db=new PDO(
                'sqlite:'.$source,null,null,
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
            );

            $db->exec('PRAGMA busy_timeout=10000');

            $q=$db->prepare('VACUUM INTO ?');
            $q->execute([$dest]);

            $q=null;
            $db=null;

            chmod($dest,0600);

            $copy=new PDO(
                'sqlite:'.$dest,null,null,
                [
                    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                    PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY
                ]
            );

            if($copy->query('PRAGMA quick_check')
                ->fetchColumn()!=='ok'){
                throw new RuntimeException('整合性検査失敗');
            }

            $copy=null;

            $files[]=[
                'name'=>$name,
                'bytes'=>filesize($dest)
            ];

        }catch(Throwable $ex){

            $errors[]=$name.': '.$ex->getMessage();
        }
    }

    $result=[
        'ts'=>time(),
        'directory'=>basename($dir),
        'files'=>$files,
        'errors'=>$errors,
        'status'=>$errors?'ERROR':'OK'
    ];

    // 全DBのバックアップ成功時だけ古い世代を整理
    if(!$errors){

        foreach(glob($base.'/*',GLOB_ONLYDIR) as $old){

            if(is_link($old)
                || filemtime($old)>time()-2592000
                || !preg_match(
                    '/^\d{8}-\d{6}-[a-f0-9]{6}$/D',
                    basename($old)
                )){
                continue;
            }

            foreach($databases as $name){

                $path=$old.'/'.$name;

                if(is_file($path) && !is_link($path)){
                    unlink($path);
                }
            }

            @rmdir($old);
        }
    }

    saveResult('maintenance-backup',$result);

    echo json_encode(
        $result,
        JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE
    )."\n";

    return $errors?1:0;
}

exit(match($argv[1]??''){
    'check'=>inspectUpdates($argv[2]??'未検出'),
    'backup'=>backup(),
    default=>1
});
