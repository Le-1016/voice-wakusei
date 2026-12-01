<?php
declare(strict_types=1);

const INTEL_DB='/var/lib/kurenai/intel.sqlite';

const INTEL_SOURCES=[
    'VPNGATE'=>'https://www.vpngate.net/api/iphone/',
    'MULLVAD'=>'https://api.mullvad.net/www/relays/all/',
    'VPN4'=>'https://raw.githubusercontent.com/X4BNet/lists_vpn/main/output/vpn/ipv4.txt',
    'VPN6'=>'https://raw.githubusercontent.com/X4BNet/lists_vpn/main/output/vpn/ipv6.txt',
    'PROXY'=>'https://cdn.jsdelivr.net/gh/proxyscrape/free-proxy-list@main/proxies/all/data.txt',
    'TOR'=>'https://check.torproject.org/exit-addresses'
];

function intelDb(): PDO {
    $db=new PDO(
        'sqlite:'.INTEL_DB,
        null,null,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
    );
    $db->exec('PRAGMA busy_timeout=5000');
    return $db;
}

function intelInit(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS intel_ranges (
            source TEXT NOT NULL,
            family INTEGER NOT NULL,
            first_ip TEXT NOT NULL,
            last_ip TEXT NOT NULL,
            PRIMARY KEY(source,family,first_ip,last_ip)
        );

        CREATE TABLE IF NOT EXISTS intel_feeds (
            source TEXT PRIMARY KEY,
            checked INTEGER NOT NULL DEFAULT 0,
            updated INTEGER NOT NULL DEFAULT 0,
            total INTEGER NOT NULL DEFAULT 0,
            added INTEGER NOT NULL DEFAULT 0,
            removed INTEGER NOT NULL DEFAULT 0,
            error TEXT NOT NULL DEFAULT ''
        );

        CREATE TABLE IF NOT EXISTS intel_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source TEXT NOT NULL,
            ts INTEGER NOT NULL,
            total INTEGER NOT NULL,
            added INTEGER NOT NULL,
            removed INTEGER NOT NULL
        );
    ");
}

function intelRange(string $value): ?array {
    $parts=explode('/',trim($value),2);
    $bin=@inet_pton($parts[0]);

    if($bin===false) return null;

    $bits=strlen($bin)*8;

    if(isset($parts[1]) && !ctype_digit($parts[1])){
        return null;
    }

    $prefix=isset($parts[1])?(int)$parts[1]:$bits;

    if($prefix<($bits===32?8:16) || $prefix>$bits){
        return null;
    }

    $first='';
    $last='';

    for($i=0;$i<strlen($bin);$i++){
        $n=max(0,min(8,$prefix-$i*8));
        $mask=(255 << (8-$n)) & 255;
        $first.=chr(ord($bin[$i]) & $mask);
        $last.=chr((ord($bin[$i]) & $mask) | (255 ^ $mask));
    }

    if(!filter_var(
        inet_ntop($first),
        FILTER_VALIDATE_IP,
        FILTER_FLAG_GLOBAL_RANGE
    )) return null;

    if($bits===32 && ord($first[0])>=224) return null;
    if($bits===128 && ord($first[0])===255) return null;

    return [
        $bits===32?4:6,
        bin2hex($first),
        bin2hex($last)
    ];
}

function intelDownload(string $url): string {
    $ctx=stream_context_create([
        'http'=>[
            'timeout'=>30,
            'follow_location'=>0,
            'user_agent'=>'Voice-Security-BOT/1.0'
        ],
        'ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true
        ]
    ]);

    $limit=8*1024*1024;

    $body=@file_get_contents(
        $url,false,$ctx,0,$limit+1
    );

    if($body===false || strlen($body)>$limit){
        throw new RuntimeException('取得失敗またはサイズ超過');
    }

    return $body;
}

function intelParse(string $source,string $body): array {

    if($source==='VPNGATE'){

        $lines=preg_split('/\r\n|\n|\r/',$body);

        if(trim($lines[0]??'')!=='*vpn_servers'
            || !str_starts_with($lines[1]??'','#HostName,IP,')
            || trim(rtrim($body))===''
            || !str_ends_with(rtrim($body),"\n*")){
            throw new RuntimeException('VPN Gate CSV形式異常');
        }

        $ips=[];

        foreach(array_slice($lines,2) as $line){

            $line=trim($line);

            if($line==='' || $line==='*'){
                continue;
            }

            $row=str_getcsv($line,',','"','');

            $ip=$row[1]??'';

            if(!filter_var($ip,FILTER_VALIDATE_IP)){
                throw new RuntimeException('VPN Gate IP形式異常');
            }

            $ips[]=$ip;
        }

        $body=implode("\n",$ips);

    }elseif($source==='MULLVAD'){

        $data=json_decode(
            $body,true,512,JSON_THROW_ON_ERROR
        );

        if(!is_array($data) || !array_is_list($data)){
            throw new RuntimeException('Mullvad JSON形式異常');
        }

        $ips=[];

        foreach($data as $row){

            if(!is_array($row)
                || !isset($row['active'],$row['type'])){
                throw new RuntimeException('Mullvad形式変更');
            }

            if($row['active']!==true
                || !in_array(
                    $row['type'],
                    ['wireguard','openvpn'],
                    true
                )){
                continue;
            }

            foreach(['ipv4_addr_in','ipv6_addr_in'] as $key){

                $ip=$row[$key]??null;

                if(is_string($ip)
                    && filter_var($ip,FILTER_VALIDATE_IP)){
                    $ips[]=$ip;
                }
            }
        }

        $body=implode("\n",$ips);
    }

    $rows=[];
    $invalid=0;

    foreach(explode("\n",$body) as $line){
        $line=trim($line);

        if($line==='' || str_starts_with($line,'#')){
            continue;
        }

        if($source==='TOR'){
            if(!str_starts_with($line,'ExitAddress ')){
                continue;
            }

            $line=preg_split('/\s+/',$line)[1]??'';

        }elseif($source==='PROXY'){
            $host=parse_url($line,PHP_URL_HOST);
            $line=is_string($host)?trim($host,'[]'):'';
        }

        $r=intelRange($line);

        if(!$r
            || ($source==='VPN4' && $r[0]!==4)
            || ($source==='VPN6' && $r[0]!==6)){
            $invalid++;
            continue;
        }

        $rows[implode(':',$r)]=$r;
    }

    if(count($rows)<10
        || $invalid>max(10,count($rows)*0.05)){
        throw new RuntimeException('リスト形式異常');
    }

    return $rows;
}

function intelSync(PDO $db): int {
    $failures=0;

    foreach(INTEL_SOURCES as $source=>$url){

    $interval=match($source){
        'VPN4','VPN6','MULLVAD'=>21600,
        default=>1800
    };

    $q=$db->prepare(
        'SELECT checked,error FROM intel_feeds WHERE source=?'
    );

    $q->execute([$source]);

    $previous=$q->fetch(PDO::FETCH_ASSOC);

    if($previous){

        if($previous['error']!==''){
            $interval=1800;
        }

        if(time()-(int)$previous['checked']<$interval){
            echo "$source SKIP\n";
            continue;
        }
    }


        try {
            $rows=intelParse(
                $source,intelDownload($url)
            );

            $db->beginTransaction();

            $q=$db->prepare(
                'SELECT family,first_ip,last_ip
                 FROM intel_ranges WHERE source=?'
            );
            $q->execute([$source]);

            $old=[];

            foreach($q->fetchAll(PDO::FETCH_NUM) as $r){
                $old[implode(':',$r)]=true;
            }

            if(count($old)>0 && count($rows)<count($old)*0.5){
                throw new RuntimeException('件数の急減を検知');
            }

            $added=count(array_diff_key($rows,$old));
            $removed=count(array_diff_key($old,$rows));

            $q=$db->prepare(
                'DELETE FROM intel_ranges WHERE source=?'
            );
            $q->execute([$source]);

            $q=$db->prepare(
                'INSERT INTO intel_ranges VALUES(?,?,?,?)'
            );

            foreach($rows as $r){
                $q->execute([$source,...$r]);
            }

            $q=$db->prepare(
                "INSERT OR REPLACE INTO intel_feeds
                 VALUES(?,?,?,?,?,?,?)"
            );

            $q->execute([
                $source,time(),time(),count($rows),
                $added,$removed,''
            ]);

            $q=$db->prepare(
                'INSERT INTO intel_history
                 (source,ts,total,added,removed)
                 VALUES(?,?,?,?,?)'
            );

            $q->execute([
                $source,time(),count($rows),$added,$removed
            ]);

            $db->commit();

            echo "$source OK ".count($rows)
                ." +$added -$removed\n";

        }catch(Throwable $ex){

            if($db->inTransaction()){
                $db->rollBack();
            }

            $q=$db->prepare(
                'INSERT INTO intel_feeds(source,checked,error)
                 VALUES(?,?,?)
                 ON CONFLICT(source) DO UPDATE SET
                 checked=excluded.checked,error=excluded.error'
            );

            $q->execute([$source,time(),$ex->getMessage()]);
            $failures++;

            echo "$source ERROR ".$ex->getMessage()."\n";
        }
    }

    // 更新履歴は90日間保持
    $db->exec(
        'DELETE FROM intel_history WHERE ts<'.(time()-7776000)
    );

    return $failures===0?0:1;
}

function intelLookup(PDO $db,string $ip): array {
    if(str_contains($ip,'/')) return [];

    $r=intelRange($ip);

    if(!$r) return [];

    $q=$db->prepare(
        'SELECT DISTINCT r.source
         FROM intel_ranges r
         JOIN intel_feeds f ON f.source=r.source
         WHERE r.family=?
         AND r.first_ip<=?
         AND r.last_ip>=?
         AND f.updated>=?'
    );

    $q->execute([
        $r[0],$r[1],$r[1],time()-86400
    ]);

    return $q->fetchAll(PDO::FETCH_COLUMN);
}

if(PHP_SAPI==='cli'
    && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){

    umask(0077);

    $lock=fopen('/var/lib/kurenai/intel.lock','c');

    if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){
        exit(1);
    }

    $db=intelDb();
    intelInit($db);

    switch($argv[1]??'status'){

        case 'sync':
            exit(intelSync($db));

        case 'lookup':
            print_r(intelLookup($db,$argv[2]??''));
            break;

        case 'status':
            print_r($db->query(
                'SELECT * FROM intel_feeds'
            )->fetchAll(PDO::FETCH_ASSOC));
            break;

        default:
            exit(1);
    }
}
