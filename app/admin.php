<?php
if(PHP_SAPI!=='cli') exit(1);
require __DIR__.'/bootstrap.php';
$pw=rtrim((string)fgets(STDIN),"\r\n");
if(strlen($pw)<12 || strlen($pw)>128){
    fwrite(STDERR,"Password must be 12–128 bytes.\n");
    exit(1);
}
$s=$db->prepare('INSERT INTO users(id,public_id,nickname,password,role,created) VALUES(0,0,?,?,?,?)');
$s->execute(['管理者',hashpw($pw),'admin',time()]);
echo "Created 000000\n";
