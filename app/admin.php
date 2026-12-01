<?php
require __DIR__.'/bootstrap.php';
if(PHP_SAPI!=='cli') exit(1);
$pw=rtrim((string)fgets(STDIN),"\r\n");
if(strlen($pw)<12 || strlen($pw)>128) exit("Password must be 12–128 bytes.\n");
$s=$db->prepare('INSERT INTO users(id,nickname,password,role,created) VALUES(0,?,?,?,?)');
$s->execute(['管理者',hashpw($pw),'admin',time()]);
echo "Created 000000\n";
