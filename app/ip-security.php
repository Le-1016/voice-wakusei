<?php
declare(strict_types=1);

function normalizePublicIp(string $ip): ?string {

    $binary=inet_pton($ip);

    if($binary===false){
        return null;
    }

    // IPv4-mapped IPv6をIPv4に統一
    if(strlen($binary)===16
        && substr($binary,0,12)===str_repeat("\0",10)."\xff\xff"){
        $binary=substr($binary,12);
    }

    $ip=inet_ntop($binary);

    if(filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_GLOBAL_RANGE
    )===false){
        return null;
    }

    // マルチキャスト等を除外
    if(strlen($binary)===4 && ord($binary[0])>=224){
        return null;
    }

    if(strlen($binary)===16 && ord($binary[0])===255){
        return null;
    }

    return $ip;
}

function clientPublicIp(): ?string {

    return normalizePublicIp(
        (string)($_SERVER['REMOTE_ADDR']??'')
    );
}

function securityDatabase(): PDO {

    $old=umask(0077);

    try{
        $db=new PDO(
            'sqlite:/var/lib/kurenai/access.sqlite',
            null,null,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
        );

        $db->exec('PRAGMA busy_timeout=5000');

        return $db;

    }finally{
        umask($old);
    }
}

function isIpBanned(PDO $db,string $ip): bool {

    $ip=normalizePublicIp($ip);

    if($ip===null){
        return false;
    }

    $q=$db->prepare(
        'SELECT 1 FROM ip_bans WHERE ip=?'
    );

    $q->execute([$ip]);

    return (bool)$q->fetchColumn();
}
