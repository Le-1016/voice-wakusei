<?php
declare(strict_types=1);
ini_set("display_errors","0");
ini_set("log_errors","1");
function entryDataPath(string $name): string {
    return (getenv('VOICE_DATA_DIR') ?: '/var/lib/kurenai').'/'.$name;
}
const ENTRY_COOKIE='__Host-voice-entry';
const ENTRY_CSRF='__Host-voice-entry-csrf';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
function entryToken(string $key,string $purpose,int $exp):string{
    $v=$exp.'.'.bin2hex(random_bytes(16));
    return $v.'.'.hash_hmac('sha256',$purpose.'.'.$v,$key);
}
function entryValid(string $key,string $purpose,mixed $token,int $max):bool{
    if(!is_string($token)||!preg_match('/^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D',$token,$m))return false;
    $now=time();$exp=(int)$m[1];
    return $exp>$now&&$exp<=$now+$max&&hash_equals(hash_hmac('sha256',$purpose.'.'.$m[1].'.'.$m[2],$key),$m[3]);
}
function entryCookie(string $name,string $value,int $exp):void{
    setcookie($name,$value,['expires'=>$exp,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
}
function entryTry(string $code,string $hash):int{
    // A global limit is intentional: the proxy address is not a reliable client IP.
    $db=new PDO('sqlite:'.entryDataPath('voice-entry-rate.sqlite'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('CREATE TABLE IF NOT EXISTS entry_attempts(ts INTEGER NOT NULL)');
    $db->exec('BEGIN IMMEDIATE');
    try{
        $now=time();$q=$db->prepare('DELETE FROM entry_attempts WHERE ts<=?');$q->execute([$now-600]);
        if((int)$db->query('SELECT COUNT(*) FROM entry_attempts')->fetchColumn()>=5){$db->exec('COMMIT');return 429;}
        $ok=strlen($code)<=128&&password_verify($code,$hash);
        if(!$ok){$q=$db->prepare('INSERT INTO entry_attempts(ts) VALUES(?)');$q->execute([$now]);}
        $db->exec('COMMIT');return $ok?200:403;
    }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
}
try{
    $raw=@file_get_contents(entryDataPath('voice-entry.json'));
    $cfg=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $key=hex2bin($cfg['key']);$hash=$cfg['hash'];
    if($key===false||strlen($key)!==32||!is_string($hash))throw new RuntimeException('Configuration unavailable');
    $valid=entryValid($key,'entry',$_COOKIE[ENTRY_COOKIE]??null,2592000);
    if(($_SERVER['HTTP_X_VOICE_ENTRY_CHECK']??'')==='1'){http_response_code($valid?204:401);exit;}
    if($valid){header('Location: /',true,303);exit;}
    $error='';
    if($_SERVER['REQUEST_METHOD']==='POST'){
        $csrf=$_POST['csrf']??null;$cookie=$_COOKIE[ENTRY_CSRF]??null;$code=$_POST['code']??null;
        if(!is_string($csrf)||!is_string($cookie)||!hash_equals($cookie,$csrf)||!entryValid($key,'csrf',$csrf,600)||!is_string($code)){
            http_response_code(403);$error='認証画面を開き直してください。';
        }else{
            $status=entryTry($code,$hash);
            if($status===200){$exp=time()+2592000;entryCookie(ENTRY_COOKIE,entryToken($key,'entry',$exp),$exp);entryCookie(ENTRY_CSRF,'',time()-3600);header('Location: /',true,303);exit;}
            http_response_code($status);
            if($status===429){header('Retry-After: 600');$error='認証試行が多すぎます。10分ほどおいてください。';}
            else $error='招待コードが違います。';
        }
    }elseif($_SERVER['REQUEST_METHOD']!=='GET'&&$_SERVER['REQUEST_METHOD']!=='HEAD'){
        header('Allow: GET, HEAD, POST');http_response_code(405);exit;
    }
    $exp=time()+600;$csrf=entryToken($key,'csrf',$exp);entryCookie(ENTRY_CSRF,$csrf,$exp);
}catch(Throwable $e){error_log('VOICE invite: unavailable');http_response_code(503);exit('認証サービスを利用できません。');}
function en(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title>アクセス認証</title><style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#020308;color:#EEEEFA;font-family:serif;padding:20px}main{width:min(100%,420px);border:1px solid #343650;background:#10111C;padding:28px}h1{color:#A096F8;font-size:24px;text-align:center;margin:0 0 22px}p{line-height:1.7}label{display:block}input,button{width:100%;font:inherit;padding:12px;border:1px solid #343650;border-radius:0;margin-top:8px}input{background:#191B33;color:#EEEEFA}button{background:#8074D8;color:#020308;cursor:pointer}button:hover{background:#BEB8FC}.error{color:#FF0000}small{color:#A7A9C3}
</style></head><body><main><h1>アクセス認証</h1><p>招待コードを入力してください。</p><?php if($error!==''):?><p class="error"><?=en($error)?></p><?php endif;?><form method="post" action="/__voice_entry"><input type="hidden" name="csrf" value="<?=en($csrf)?>"><label>招待コード<input name="code" type="password" maxlength="128" required autocomplete="off"></label><button>認証する</button></form><p><small>招待された利用者のみアクセスできます。</small></p></main></body></html>
