<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
require_once __DIR__.'/../app/admin-totp.php';
require_once __DIR__.'/../app/voice-rtc.php';
require_once __DIR__.'/../app/voice-rtc-lock.php';
require_once __DIR__.'/../app/voice-room-control.php';
require_once __DIR__.'/../app/voice-maintenance-control.php';
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['httponly'=>true,'secure'=>true,'samesite'=>'Lax','path'=>'/']);
session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
function voiceResult(int $status,array $data): never {
    http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); exit;
}
if (!empty($_SERVER['PATH_INFO'])) voiceResult(404,['error'=>'Not Found']);
if ($_SERVER['REQUEST_METHOD']!=='POST') {header('Allow: POST');voiceResult(405,['error'=>'Method not allowed']);}
$raw=$_SESSION['uid']??null;
if ((!is_int($raw)&&!is_string($raw))||!preg_match('/^(0|[1-9][0-9]{0,8})$/D',(string)$raw)) voiceResult(401,['error'=>'ログインが必要です']);
$uid=(int)$raw; adminTotpGuard($db); vmGuard($db);
require_once __DIR__.'/../app/voice-warnings.php';
vwGuard($db);

$csrf=$_POST['csrf']??null;
if (!is_string($csrf)||!is_string($_SESSION['csrf']??null)||!hash_equals($_SESSION['csrf'],$csrf)) voiceResult(403,['error'=>'認証エラー']);
$rid=filter_var($_POST['room_id']??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if ($rid===false) voiceResult(400,['error'=>'部屋IDが無効です']);
$action=$_POST['action']??'';
if (!is_string($action)||!in_array($action,['status','join','leave','heartbeat'],true)) voiceResult(400,['error'=>'操作が無効です']);
function trialAccess(PDO $db,int $rid,int $uid): array {
    $q=$db->prepare('SELECT u.id,u.nickname,u.role,u.public_id,r.owner,COALESCE(s.enabled,0) AS enabled,a.ban_until AS room_ban,a.mute_until AS room_mute,b.ban_until AS voice_ban,b.mute_until AS voice_mute FROM users u JOIN room_members m ON m.uid=u.id JOIN rooms r ON r.id=m.room_id LEFT JOIN voice_rtc_rooms s ON s.room_id=r.id LEFT JOIN room_restrictions a ON a.room_id=r.id AND a.uid=u.id LEFT JOIN voice_rtc_restrictions b ON b.room_id=r.id AND b.uid=u.id WHERE u.id=? AND r.id=? AND r.official=0 AND m.touched>=?');
    $q->execute([$uid,$rid,time()-300]);$u=$q->fetch(PDO::FETCH_ASSOC);
    if (!$u||vrActive($u['room_ban'])||vrActive($u['voice_ban'])) throw new DomainException('入室権限がありません',403);
    return ['enabled'=>(int)$u['enabled']===1,'muted'=>vrActive($u['room_mute'])||vrActive($u['voice_mute']),'manager'=>(int)$u['owner']===$uid||vrAdmin($u),'nickname'=>$u['nickname']];
}
try {
    $lock=rtcLock();
    $q=$db->prepare('SELECT issued_at,touched FROM voice_rtc_members WHERE room_id=? AND uid=?');$q->execute([$rid,$uid]);$lease=$q->fetch(PDO::FETCH_ASSOC);
    $own=$lease && (int)$lease['issued_at']===($_SESSION['rtc_trial'][$rid]??null);
    if ($action==='leave') {
        if($own){$q=$db->prepare('UPDATE voice_rtc_members SET touched=0 WHERE room_id=? AND uid=?');$q->execute([$rid,$uid]);}
        unset($_SESSION['rtc_trial'][$rid]);voiceResult(200,['enabled'=>false]);
    }
    $a=trialAccess($db,$rid,$uid);
    if($action==='status')voiceResult(200,['authorized'=>true,'capacity'=>5,'enabled'=>$a['enabled'],'muted'=>$a['muted'],'manager'=>$a['manager']]);
    if(!$a['enabled'])voiceResult(503,['error'=>'音声機能は停止中です']);
    if($action==='heartbeat'){
        if(!$own || (int)$lease['touched']<time()-30)voiceResult(403,['error'=>'音声接続が失効しました']);
        $q=$db->prepare('UPDATE voice_rtc_members SET touched=? WHERE room_id=? AND uid=? AND touched>=?');$q->execute([time(),$rid,$uid,time()-30]);
        voiceResult(200,['enabled'=>true,'muted'=>$a['muted']]);
    }
    if($lease)voiceResult(409,['error'=>'前の音声接続の終了を待ってください']);
    if(time()-(int)($_SESSION['rtc_trial_last']??0)<10)voiceResult(429,['error'=>'少し間隔を空けてください']);
    $_SESSION['rtc_trial_last']=time();
    $q=$db->prepare('SELECT COUNT(*) FROM voice_rtc_members WHERE room_id=?');$q->execute([$rid]);if((int)$q->fetchColumn()>=5)voiceResult(409,['error'=>'音声部屋は満員です']);
    $c=rtcConfig();$name=rtcRoomName($c,$rid);rtcEnsureRoom($c,$name);
    $a=trialAccess($db,$rid,$uid);if(!$a['enabled'])voiceResult(503,['error'=>'音声機能は停止中です']);
    $now=time();$identity=rtcIdentity($uid);
    $token=rtcParticipantToken($c,$name,$identity,$a['nickname'],$a['muted']);
    $q=$db->prepare('INSERT INTO voice_rtc_members(room_id,uid,identity,issued_at,touched) VALUES(?,?,?,?,?)');$q->execute([$rid,$uid,$identity,$now,$now]);
    $_SESSION['rtc_trial'][$rid]=$now;
    voiceResult(200,['enabled'=>true,'muted'=>$a['muted'],'url'=>$c['url'],'token'=>$token]);
} catch(DomainException $ex){voiceResult(403,['error'=>'入室権限がありません']);}
catch(Throwable $ex){error_log('VOICE RTC trial failed');voiceResult(503,['error'=>'音声機能を利用できません']);}
