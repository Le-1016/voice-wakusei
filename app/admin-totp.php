<?php
declare(strict_types=1);

function adminNeedsTotp(array $u): bool {
    return (int)$u['id']===0
        || (int)$u['public_id']===0
        || $u['role']==='admin';
}

function adminTotpKey(): string {
    $key=@file_get_contents(
        '/var/lib/kurenai/admin-totp.key'
    );

    if($key===false || strlen($key)!==32){
        throw new RuntimeException('MFA key unavailable');
    }

    return $key;
}

function adminTotpEncrypt(string $secret): string {
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    return base64_encode(
        $nonce.sodium_crypto_secretbox(
            $secret,$nonce,adminTotpKey()
        )
    );
}

function adminTotpDecrypt(string $data): string {
    $raw=base64_decode($data,true);

    if($raw===false){
        throw new RuntimeException('Invalid MFA data');
    }

    $n=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

    $secret=sodium_crypto_secretbox_open(
        substr($raw,$n),
        substr($raw,0,$n),
        adminTotpKey()
    );

    if($secret===false){
        throw new RuntimeException('MFA decrypt failed');
    }

    return $secret;
}

function adminBase32(string $raw): string {
    $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits='';

    foreach(str_split($raw) as $c){
        $bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
    }

    $out='';

    foreach(str_split($bits,5) as $chunk){
        $out.=$alphabet[bindec(str_pad($chunk,5,'0'))];
    }

    return $out;
}

function adminTotpCode(string $secret,int $step): string {
    $hash=hash_hmac(
        'sha1',
        pack('J',$step),
        $secret,
        true
    );

    $offset=ord($hash[19]) & 15;

    $value=unpack(
        'N',
        substr($hash,$offset,4)
    )[1] & 0x7fffffff;

    return sprintf('%06d',$value%1000000);
}

function adminTotpMatch(
    string $secret,
    string $code,
    int $last=-1
): ?int {

    if(!preg_match('/^[0-9]{6}$/D',$code)){
        return null;
    }

    $step=intdiv(time(),30);

    foreach([$step,$step-1] as $candidate){
        if($candidate>$last
            && hash_equals(
                adminTotpCode($secret,$candidate),
                $code
            )){
            return $candidate;
        }
    }

    return null;
}

function adminTotpStart(array $user): void {
    if(!adminNeedsTotp($user)) return;

    $_SESSION=[];

    $_SESSION['admin_pending']=(int)$user['id'];
    $_SESSION['admin_pending_until']=time()+300;
    $_SESSION['csrf']=bin2hex(random_bytes(32));

    header('Location: /admin-auth.php',true,303);
    exit;
}

function adminTotpGuard(PDO $db): void {
    if(!isset($_SESSION['uid'])) return;

    $uid=(int)$_SESSION['uid'];

    $q=$db->prepare(
        'SELECT id,public_id,role FROM users WHERE id=?'
    );

    $q->execute([$uid]);
    $u=$q->fetch(PDO::FETCH_ASSOC);

    if(!$u || !adminNeedsTotp($u)) return;

    $q=$db->prepare(
        'SELECT secret FROM admin_totp WHERE uid=?'
    );

    $q->execute([$uid]);
    $secret=$q->fetchColumn();

    $proof=$_SESSION['admin_mfa']??[];

    if(
        is_string($secret)
        && ($proof['uid']??null)===$uid
        && ($proof['until']??0)>time()
        && hash_equals(
            hash('sha256',$secret),
            (string)($proof['stamp']??'')
        )
    ){
        return;
    }

    $_SESSION=[];
    session_regenerate_id(true);

    header('Location: /',true,303);
    exit;
}

function adminTotpVerify(
    PDO $db,int $uid,string $code
): ?string {

    $db->exec('BEGIN IMMEDIATE');

    try {

        $q=$db->prepare(
            "SELECT t.* FROM admin_totp t
             JOIN users u ON u.id=t.uid
             WHERE t.uid=? AND u.public_id=0
             AND u.role='admin'"
        );

        $q->execute([$uid]);
        $r=$q->fetch(PDO::FETCH_ASSOC);

        if(!$r){
            $db->exec('COMMIT');
            return null;
        }

        $now=time();
        $window=(int)$r['window_start'];
        $failures=(int)$r['failures'];

        if($now-$window>=900){
            $window=$now;
            $failures=0;
        }

        if($failures>=5){
            $db->exec('COMMIT');
            return null;
        }

        $code=strtolower(trim($code));

        $step=adminTotpMatch(
            adminTotpDecrypt($r['secret']),
            $code,
            (int)$r['last_step']
        );

        $recovery=json_decode(
            $r['recovery'],true,512,JSON_THROW_ON_ERROR
        );

        $valid=$step!==null;

        if(!$valid && preg_match('/^[0-9a-f]{32}$/D',$code)){

            $hash=hash('sha256',$code);

            foreach($recovery as $i=>$saved){
                if(hash_equals($saved,$hash)){
                    unset($recovery[$i]);
                    $valid=true;
                    break;
                }
            }
        }

        $q=$db->prepare(
            'UPDATE admin_totp SET
             last_step=?, recovery=?,
             failures=?, window_start=?
             WHERE uid=?'
        );

        $q->execute([
            $step??(int)$r['last_step'],
            json_encode(array_values($recovery)),
            $valid?0:$failures+1,
            $valid?0:$window,
            $uid
        ]);

        $db->exec('COMMIT');

        return $valid
            ? hash('sha256',$r['secret'])
            : null;

    }catch(Throwable $ex){
        $db->exec('ROLLBACK');
        throw $ex;
    }
}
