<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){
    exit(1);
}

umask(0077);

$now=time();

$data=[
    'lines'=>0,
    'total'=>0,
    '403'=>0,
    '404'=>0,
    '429'=>0,
    '5xx'=>0,
    'auth_attempts'=>null,
    'alerts'=>[]
];

$pattern=<<<'RX'
~^\S+ \S+ \S+ \[[^\]]+\] "(?:[^"\\]|\\.)*" ([1-5][0-9]{2})(?:\s|$)~
RX;

while(($line=fgets(STDIN))!==false){

    $data['lines']++;

    if(!preg_match($pattern,$line,$m)){
        continue;
    }

    $data['total']++;

    $status=(int)$m[1];

    if(in_array($status,[403,404,429],true)){
        $data[(string)$status]++;
    }

    if($status>=500){
        $data['5xx']++;
    }
}

// 認証試行数を読み取り専用で取得
try {

    $site=new PDO(
        'sqlite:'.(
            getenv('KURENAI_DB')
            ?: '/var/lib/kurenai/site.sqlite'
        ),
        null,null,
        [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY
        ]
    );

    $site->exec('PRAGMA busy_timeout=3000');

    $q=$site->prepare(
        'SELECT COUNT(*) FROM attempts WHERE ts>=?'
    );

    $q->execute([$now-300]);

    $data['auth_attempts']=(int)$q->fetchColumn();

}catch(Throwable $ex){

    $data['alerts'][]='認証試行情報の取得失敗';
    error_log($ex->getMessage());
}

// 異常検知の初期基準

$rules=[
    'total'=>[1000,'大量アクセス'],
    '403'=>[20,'アクセス拒否の集中'],
    '404'=>[30,'存在しないページへのアクセス集中'],
    '429'=>[1,'レート制限発生'],
    '5xx'=>[5,'サーバーエラーの集中'],
    'auth_attempts'=>[30,'認証試行の集中']
];

foreach($rules as $key=>$rule){

    if($data[$key]!==null && $data[$key]>=$rule[0]){
        $data['alerts'][]=$rule[1];
    }
}

if($data['lines']>0 && $data['total']===0){
    $data['alerts'][]='解析可能なアクセスログなし';
}

if($data['lines']>=20001){
    $data['alerts'][]='ログ取得上限到達';
}

// 監視専用DB

$db=new PDO(
    'sqlite:/var/lib/kurenai/monitor.sqlite',
    null,null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

$db->exec('PRAGMA busy_timeout=5000');

$db->exec("
CREATE TABLE IF NOT EXISTS samples(
    ts INTEGER PRIMARY KEY,
    payload TEXT NOT NULL
);
");

$q=$db->prepare(
    'INSERT OR REPLACE INTO samples VALUES(?,?)'
);

$q->execute([
    $now,
    json_encode(
        $data,
        JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR
    )
]);

$q=$db->prepare('DELETE FROM samples WHERE ts<?');
$q->execute([$now-604800]);

echo json_encode(
    $data,
    JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT
)."\n";
