<?php

if(PHP_SAPI!=='cli'){
    http_response_code(404);
    exit;
}

require __DIR__.'/bootstrap.php';
require __DIR__.'/admin-totp.php';

umask(0077);

if(!function_exists('sodium_crypto_secretbox')){
    exit("Sodiumが利用できません。\n");
}

$admins=$db->query(
    "SELECT id,nickname,public_id,role FROM users
     WHERE public_id=0 OR id=0 OR role='admin'"
)->fetchAll(PDO::FETCH_ASSOC);

if(count($admins)!==1
    || (int)$admins[0]['id']!==0
    || $admins[0]['public_id']===null
    || (int)$admins[0]['public_id']!==0
    || $admins[0]['role']!=='admin'){
    exit("最高管理者を特定できません。\n");
}

$admin=$admins[0];

$db->exec("
CREATE TABLE IF NOT EXISTS admin_totp (
    uid INTEGER PRIMARY KEY
        REFERENCES users(id) ON DELETE CASCADE,
    secret TEXT NOT NULL,
    last_step INTEGER NOT NULL DEFAULT -1,
    recovery TEXT NOT NULL,
    failures INTEGER NOT NULL DEFAULT 0,
    window_start INTEGER NOT NULL DEFAULT 0
);
");

$q=$db->prepare(
    'SELECT 1 FROM admin_totp WHERE uid=?'
);

$q->execute([$admin['id']]);

if($q->fetchColumn()){
    exit("既に設定されています。\n");
}

$keyfile='/var/lib/kurenai/admin-totp.key';

if(!file_exists($keyfile)){
    $f=fopen($keyfile,'x');

    if(!$f){
        exit("鍵を作成できません。\n");
    }

    $written=fwrite($f,random_bytes(32));
    fclose($f);

    if($written!==32){
        exit("鍵の保存に失敗しました。\n");
    }

    chmod($keyfile,0600);
}

$secret=random_bytes(20);

echo "\n===== Voice惑星 管理者認証 =====\n";
echo "管理者: ".$admin['nickname']."\n";
echo "アカウント名: Voice惑星 000000\n";
echo "秘密鍵: ".adminBase32($secret)."\n";
echo "種類: 時間ベース\n\n";

echo "認証アプリの6桁コードを入力: ";

$input=fgets(STDIN);

if($input===false){
    exit("設定を中止しました。\n");
}

$step=adminTotpMatch($secret,trim($input));

if($step===null){
    exit("認証失敗。設定は有効化されていません。\n");
}

$codes=[];
$hashes=[];

for($i=0;$i<8;$i++){
    $code=bin2hex(random_bytes(16));

    $codes[]=$code;
    $hashes[]=hash('sha256',$code);
}

$q=$db->prepare(
    'INSERT INTO admin_totp
     (uid,secret,last_step,recovery)
     VALUES(?,?,?,?)'
);

$q->execute([
    $admin['id'],
    adminTotpEncrypt($secret),
    $step,
    json_encode($hashes)
]);

echo "\n===== リカバリーコード =====\n";

foreach($codes as $code){
    echo $code."\n";
}

echo "\n初期設定完了\n";
