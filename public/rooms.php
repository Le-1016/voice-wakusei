<?php
require __DIR__.'/../app/bootstrap.php';

ini_set('session.use_strict_mode','1');
session_set_cookie_params([
    'httponly'=>true,
    'secure'=>true,
    'samesite'=>'Lax',
    'path'=>'/'
]);
session_start();

require_once __DIR__.'/../app/admin-totp.php';
adminTotpGuard($db);
require_once __DIR__."/../app/voice-maintenance-control.php";
vmGuard($db);
require_once __DIR__.'/../app/voice-warnings.php';
vwGuard($db);

/* VOICE_EVIDENCE_V1 */ require_once __DIR__."/../app/voice-evidence.php"; veRequest($db,'rooms');

header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; connect-src 'self' https://*.livekit.cloud wss://*.livekit.cloud; media-src 'self' blob:");
header('X-Content-Type-Options: nosniff');

date_default_timezone_set('Asia/Tokyo');

if(!isset($_SESSION['uid'])){
    header('Location: /');
    exit;
}

$uid = (int)$_SESSION['uid'];

$q = $db->prepare('SELECT * FROM users WHERE id=?');
$q->execute([$uid]);
$user = $q->fetch(PDO::FETCH_ASSOC);

if(!$user){
    header('Location: /');
    exit;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

$db->exec('PRAGMA busy_timeout=5000');
$db->exec('PRAGMA foreign_keys=ON');

$db->exec("
CREATE TABLE IF NOT EXISTS rooms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    owner INTEGER NOT NULL,
    capacity INTEGER NOT NULL DEFAULT 10,
    official INTEGER NOT NULL DEFAULT 0,
    created INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS room_members (
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    touched INTEGER NOT NULL,
    PRIMARY KEY(room_id,uid),
    FOREIGN KEY(room_id) REFERENCES rooms(id)
        ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS room_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    body TEXT NOT NULL,
    ts INTEGER NOT NULL,
    kind TEXT NOT NULL DEFAULT 'message',
    FOREIGN KEY(room_id) REFERENCES rooms(id)
        ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS room_msg_index
ON room_messages(room_id,id);


");

/* VOICE_ROOM_CONTROL_V1 */
require_once __DIR__.'/../app/voice-room-control.php';

function roomToken(): void {
    echo '<input type="hidden" name="csrf" value="'
        .e($_SESSION['csrf']).'">';
}

function roomGo(string $query=''): never {
    header('Location: /rooms.php'.$query,true,303);
    exit;
}

function roomEvent($db,$rid,$uid,$text): void {
    $q=$db->prepare(
        "INSERT INTO room_messages
        (room_id,uid,body,ts,kind)
        VALUES(?,?,?,?,'system')"
    );
    $q->execute([$rid,$uid,$text,time()]);
}

function isMember($db,$rid,$uid): bool {
    $q=$db->prepare(
        'SELECT 1 FROM room_members
        WHERE room_id=? AND uid=? AND touched>=?'
    );
    $q->execute([$rid,$uid,time()-300]);
    return (bool)$q->fetchColumn();
}

/* ニックネームの文字色をCSSとして配信 */
if(isset($_GET['colors'])){
    header('Content-Type: text/css; charset=UTF-8');
    echo 'html body .chat-log article p span.voice-admin-ink,html[data-voice-admin][data-voice-admin] body .chat-log article p span.voice-admin-ink{background-color:#000000!important;color:#FF0000!important;padding:0 3px;box-decoration-break:clone;-webkit-box-decoration-break:clone;overflow-wrap:anywhere;}html body .chat-log article small .voice-admin-label,html[data-voice-admin][data-voice-admin] body .chat-log article small .voice-admin-label{background-color:#000000!important;color:#FF0000!important;padding:0 3px;}';

    foreach($db->query(
        'SELECT id,name_color FROM users'
    ) as $u){
        if(preg_match(
            '/^#[0-9a-fA-F]{6}$/D',
            $u['name_color']
        )){
            echo '.name-'.(int)$u['id']
                .'{color:'.$u['name_color'].';}';
        }
    }
    exit;
}

$err='';
$rid=max(0,(int)($_GET['room']??0));
if($_SERVER['REQUEST_METHOD']==='GET' && isset($_GET['room_access'])){
    header('Content-Type: application/json; charset=UTF-8');
    $q=$db->prepare('SELECT 1 FROM rooms WHERE id=? AND official=0');
    $q->execute([$rid]);
    echo json_encode(['joined'=>(bool)$q->fetchColumn() && isMember($db,$rid,$uid)],JSON_THROW_ON_ERROR);
    exit;
}

/* 5分間操作がない利用者を人数集計から除外 */
$q=$db->prepare(
    'DELETE FROM room_members WHERE touched<?'
);
$q->execute([time()-300]);

if($_SERVER['REQUEST_METHOD']==='POST'){

    if(!hash_equals(
        $_SESSION['csrf'],
        (string)($_POST['csrf']??'')
    )){
        http_response_code(403);
        /* VOICE_CSRF_DEBUG_V1 */
        error_log('VOICE_CSRF_DEBUG '.json_encode([
            'content_type' => substr(
                $_SERVER['CONTENT_TYPE'] ?? '', 0, 150
            ),
            'content_length' => (int)(
                $_SERVER['CONTENT_LENGTH'] ?? 0
            ),
            'post_fields_count' => count($_POST),
            'expected_fields' => array_values(array_intersect(
                ['csrf','action','room_id','body','async'],
                array_keys($_POST)
            )),
            'cookie_present' => isset(
                $_COOKIE[session_name()]
            ),
            'csrf_present' => isset($_POST['csrf']),
            'csrf_length' => is_string($_POST['csrf'] ?? null)
                ? strlen($_POST['csrf']) : 0,
            'session_csrf_present' => isset($_SESSION['csrf']),
            'session_csrf_length' =>
                is_string($_SESSION['csrf'] ?? null)
                ? strlen($_SESSION['csrf']) : 0
        ], JSON_INVALID_UTF8_SUBSTITUTE));
        exit('Invalid CSRF token');
    }

    $action=$_POST['action']??'';
    $rid=max(0,(int)($_POST['room_id']??0));

    $q=$db->prepare('SELECT * FROM rooms WHERE id=? AND official=0');
    $q->execute([$rid]);
    $target=$q->fetch(PDO::FETCH_ASSOC);

    /* VOICE_ROOM_ADMIN_V1 VOICE_ROOM_ADMIN_V2 */
    if($action==='admin_delete_message'){
        if(!$target||!vrCanManage($target,$user)){http_response_code(403);exit('操作する権限がありません。');}
        $raw=$_POST['message_id']??null;$reason=$_POST['reason']??null;
        if(!is_string($raw)||!preg_match('/^[1-9][0-9]{0,15}$/D',$raw)||!is_string($reason)||!preg_match('/^.{1,200}$/usD',trim($reason))||strlen($reason)>800){http_response_code(400);exit('削除対象または理由が無効です。');}
        $mid=(int)$raw;$reason=trim($reason);
        $db->exec('BEGIN IMMEDIATE');
        try{
            // Recheck current actor and room ownership under the write lock.
            $q=$db->prepare('SELECT * FROM rooms WHERE id=? AND official=0');$q->execute([$rid]);$liveRoom=$q->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare('SELECT * FROM users WHERE id=?');$q->execute([$uid]);$liveActor=$q->fetch(PDO::FETCH_ASSOC);
            if(!$liveRoom||!$liveActor||!vrCanManage($liveRoom,$liveActor))throw new DomainException('操作する権限がありません。',403);
            $actorRole=vrAdmin($liveActor)?'admin':'room_owner';
            if(!$target||!isMember($db,$rid,$uid))throw new DomainException('対象の部屋に入室してください。',403);
            $q=$db->prepare("SELECT m.id,m.room_id,m.uid,m.body,m.ts,u.public_id,u.nickname FROM room_messages m JOIN rooms r ON r.id=m.room_id LEFT JOIN users u ON u.id=m.uid WHERE m.id=? AND m.room_id=? AND m.kind='message' AND r.official=0");
            $q->execute([$mid,$rid]);$message=$q->fetch(PDO::FETCH_ASSOC);
            if(!$message)throw new DomainException('発言が存在しないか、既に削除されています。',409);
            // Evidence and audit must succeed in the same transaction as deletion.
            veAudit($db,'room_message_delete_evidence',veSeal(['message'=>$message,'reason'=>$reason,'actor'=>$uid,'actor_role'=>$actorRole,'deleted_at'=>time()]));
            veAudit($db,'room_message_delete',json_encode(['room_id'=>$rid,'message_id'=>$mid,'target_uid'=>(int)$message['uid'],'actor_role'=>$actorRole,'reason'=>$reason],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $q=$db->prepare("DELETE FROM room_messages WHERE id=? AND room_id=? AND kind='message'");$q->execute([$mid,$rid]);
            if($q->rowCount()!==1)throw new DomainException('発言を削除できませんでした。',409);
            $db->exec('COMMIT');
        }catch(DomainException $ex){$db->exec('ROLLBACK');http_response_code($ex->getCode());exit(e($ex->getMessage()));}
        catch(Throwable $ex){$db->exec('ROLLBACK');error_log('VOICE room message delete failed: '.get_class($ex));http_response_code(503);exit('削除処理に失敗しました。発言は変更していません。');}
        roomGo('?room='.$rid);
    }elseif($action==='room_bulk_delete'){
        /* VOICE_ROOM_BULK_DELETE_V1 */
        if(!$target||!vrCanManage($target,$user)||!isMember($db,$rid,$uid)){
            http_response_code(403);exit('操作する権限がありません。');
        }
        $raw=$_POST['bulk_uid']??null;
        if(!is_string($raw)||!preg_match('/^(0|[1-9][0-9]{0,15})$/D',$raw)||($_POST['bulk_confirm']??null)!=='1'){
            http_response_code(400);exit('対象者を選択し、削除を確認してください。');
        }
        $bulkUid=(int)$raw;
        $db->exec('BEGIN IMMEDIATE');
        try{
            $q=$db->prepare('SELECT * FROM rooms WHERE id=? AND official=0');$q->execute([$rid]);$liveRoom=$q->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare('SELECT * FROM users WHERE id=?');$q->execute([$uid]);$liveActor=$q->fetch(PDO::FETCH_ASSOC);
            if(!$liveRoom||!$liveActor||!vrCanManage($liveRoom,$liveActor)||!isMember($db,$rid,$uid))throw new DomainException('操作する権限がありません。',403);
            $actorRole=vrAdmin($liveActor)?'admin':'room_owner';
            // Count and seal all targeted messages before deletion; never delete system events.
            $q=$db->prepare("SELECT COUNT(*) FROM room_messages WHERE room_id=? AND uid=? AND kind='message'");$q->execute([$rid,$bulkUid]);$count=(int)$q->fetchColumn();
            if($count===0)throw new DomainException('対象の発言はありません。',409);
            $q=$db->prepare("SELECT m.id,m.room_id,m.uid,m.body,m.ts,u.public_id,u.nickname FROM room_messages m LEFT JOIN users u ON u.id=m.uid WHERE m.room_id=? AND m.uid=? AND m.kind='message' ORDER BY m.id");
            $q->execute([$rid,$bulkUid]);$saved=0;$now=time();
            while($message=$q->fetch(PDO::FETCH_ASSOC)){
                veAudit($db,'room_message_delete_evidence',veSeal(['message'=>$message,'reason'=>'一括強制削除','actor'=>$uid,'actor_role'=>$actorRole,'deleted_at'=>$now]));
                $saved++;
            }
            $q->closeCursor();
            if($saved!==$count)throw new RuntimeException('Evidence count mismatch');
            $q=$db->prepare("DELETE FROM room_messages WHERE room_id=? AND uid=? AND kind='message'");$q->execute([$rid,$bulkUid]);
            if($q->rowCount()!==$count)throw new RuntimeException('Deletion count mismatch');
            veAudit($db,'room_message_bulk_delete',json_encode(['room_id'=>$rid,'target_uid'=>$bulkUid,'count'=>$count,'actor_role'=>$actorRole,'reason'=>'一括強制削除'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $db->exec('COMMIT');
        }catch(DomainException $ex){$db->exec('ROLLBACK');http_response_code($ex->getCode());exit(e($ex->getMessage()));}
        catch(Throwable $ex){$db->exec('ROLLBACK');error_log('VOICE bulk deletion failed: '.get_class($ex));http_response_code(503);exit('一括削除に失敗しました。発言は変更していません。');}
        $_SESSION['voice_bulk_delete_flash']=['room'=>$rid,'count'=>$count];
        roomGo('?room='.$rid);
    }elseif($action==='room_control'){
        try{
            vrManage($db,$rid,$uid,$_POST);
            roomGo('?room='.$rid);
        }catch(DomainException $ex){
            http_response_code(in_array($ex->getCode(),[400,403,409],true)?$ex->getCode():400);
            $err=$ex->getMessage();
        }
    }elseif($action==='create'){

        $name=trim((string)($_POST['name']??''));
        $capacity=(int)($_POST['capacity']??10);
        $type=$_POST['room_type']??'public';
        $password=$_POST['room_password']??'';

        if(!preg_match('/^.{1,40}$/uD',$name)){
            $err='部屋名を入力してください。';

        }elseif($capacity<2 || $capacity>10){
            $err='定員は2〜10人にしてください。';

        }elseif(!in_array($type,['public','locked'],true)){
            $err='部屋の種類を選択してください。';

        }elseif(!is_string($password)){
            $err='パスワードが無効です。';

        }elseif($type==='locked'
            && ($password==='' || strlen($password)>128)){
            $err='入室パスワードを入力してください（128バイト以内）。';

        }elseif($type==='public' && $password!==''){
            $err='通常部屋ではパスワードを空欄にしてください。';

        }elseif((function(int $uid): bool {require_once __DIR__."/../app/voice-anti-abuse.php"; return !vaCreateAllowed($uid);})((int)$uid)){ /* VOICE_ANTI_ABUSE_V3 */ http_response_code(429); $err="短時間の部屋作成試行が多すぎます。"; }else{ $hash=$type==='locked'
                ? password_hash($password,PASSWORD_ARGON2ID)
                : null;

            $db->exec('BEGIN IMMEDIATE');

            try{
                $q=$db->prepare(
                    'SELECT COUNT(*) FROM rooms
                     WHERE owner=? AND official=0'
                );

                $q->execute([$uid]);

                if((int)$q->fetchColumn()>=5){
                    $db->exec('ROLLBACK');
                    $err='作成できる部屋は5室までです。';

                }else{

                    $q=$db->prepare(
                        'INSERT INTO rooms
                        (name,owner,capacity,created,join_password_hash)
                        VALUES(?,?,?,?,?)'
                    );

                    $q->execute([
                        $name,$uid,$capacity,time(),$hash
                    ]);

                    $newId=(int)$db->lastInsertId();

                    $db->exec('COMMIT');

                    roomGo('?room='.$newId);
                }

            }catch(Throwable $ex){
                $db->exec('ROLLBACK');
                throw $ex;
            }
        }

    }elseif($action==='join'&&$target){

        $db->exec('BEGIN IMMEDIATE');

        try{

            $q=$db->prepare(
                'SELECT * FROM rooms
                 WHERE id=? AND official=0'
            );

            $q->execute([$rid]);
            $target=$q->fetch(PDO::FETCH_ASSOC);

            if(!$target){
                $db->exec('COMMIT');
                roomGo();
            }

            if(isMember($db,$rid,$uid)){
                $db->exec('COMMIT');
                roomGo('?room='.$rid);
            }

            $q=$db->prepare(
                'SELECT COUNT(*) FROM room_members
                 WHERE room_id=? AND touched>=?'
            );

            $q->execute([$rid,time()-300]);

            /* VOICE_ANTI_ABUSE_V2 */
            require_once __DIR__.'/../app/voice-anti-abuse.php';
            if(($err=vrJoinReason($db,$target,$user))!==''){
                http_response_code(403);
            }elseif(!vaJoinAllowed((int)$uid)){
                $err='短時間の入室試行が多すぎます。少しお待ちください。';
            }else if((int)$q->fetchColumn()>=(int)$target['capacity']){

                $err='満室です。';

            }elseif($target['join_password_hash']!==null && !vrAdmin($user)){

                $now=time();

                $q=$db->prepare(
                    'DELETE FROM room_join_attempts WHERE ts<?'
                );

                $q->execute([$now-900]);

                $q=$db->prepare(
                    'SELECT COUNT(*) FROM room_join_attempts
                     WHERE uid=?'
                );

                $q->execute([$uid]);

                $password=$_POST['room_password']??'';

                if((int)$q->fetchColumn()>=5){

                    $err='試行回数の上限です。しばらくお待ちください。';

                }elseif(
                    !is_string($password)
                    || strlen($password)>128
                    || !password_verify(
                        $password,
                        $target['join_password_hash']
                    )
                ){

                    $q=$db->prepare(
                        'INSERT INTO room_join_attempts(uid,ts)
                         VALUES(?,?)'
                    );

                    $q->execute([$uid,$now]);

                    $err='入室パスワードが違います。';
                }
            }

            if($err===''){

                $q=$db->prepare(
                    'INSERT OR REPLACE INTO room_members
                     VALUES(?,?,?)'
                );

                $q->execute([$rid,$uid,time()]);

                roomEvent(
                    $db,$rid,$uid,
                    $user['nickname'].' が入室しました。'
                );

                $db->exec('COMMIT');

                roomGo('?room='.$rid);
            }

            $db->exec('COMMIT');

        }catch(Throwable $ex){
            $db->exec('ROLLBACK');
            throw $ex;
        }

}elseif($action==='leave'&&$target){

        $q=$db->prepare(
            'DELETE FROM room_members
            WHERE room_id=? AND uid=?'
        );
        $q->execute([$rid,$uid]);

        if($q->rowCount()>0){
            roomEvent(
                $db,$rid,$uid,
                $user['nickname'].' が退室しました。'
            );
        }

        roomGo();

    }elseif($action==='send'){

    $async = ($_POST['async'] ?? '') === '1';
    $body = trim((string)($_POST['body'] ?? ''));

    $status = 200;
    $message = '';

    if (!$target) {
        $status = 404;
        $message = '部屋が存在しません。';

    } elseif (!isMember($db,$rid,$uid)) {
        $status = 403;
        $message = '入室し直してください。';

    } elseif (
        !preg_match('/^.{1,600}$/usD',$body)
        || strlen($body)>2400
    ) {
        $status = 422;
        $message = 'メッセージは1〜600文字で入力してください。';

    } else {

        /* VOICE_ANTI_ABUSE_V1 */
        require_once __DIR__.'/../app/voice-anti-abuse.php';
        $vaReason=vaSend($db,(int)$rid,(int)$uid,$body);
        if($vaReason!==null){
            $status=in_array($vaReason,['membership','room_muted'],true)?403:429;
            $message=match($vaReason){
                'membership'=>'入室し直してください。',
                'room_muted'=>'この部屋では発言が制限されています。',
                'duplicate'=>'同じ文章の連続投稿はお控えください。',
                'invisible'=>'不可視制御文字が多すぎます。',
                'url_count'=>'1投稿に含められるURLは3件までです。',
                'url_rate'=>'URLの連続投稿はお控えください。',
                'burst'=>'短時間の投稿数が上限に達しました。少しお待ちください。',
                default=>'少し間隔を空けて送信してください。'
            };
        }
    }

    if ($async) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');

        echo json_encode([
            'ok' => $status === 200,
            'message' => $message
        ], JSON_UNESCAPED_UNICODE);

        exit;
    }

    if (!$target) {
        roomGo();
    }

    if ($status === 200) {
        roomGo('?room='.$rid);
    }

    $err = $message;

    }elseif($action==='delete'&&$target){

        if(vrCanManage($target,$user)){

            $q=$db->prepare(
                'DELETE FROM rooms WHERE id=? AND official=0'
            );
            $q->execute([$rid]);

            roomGo();
        }

        http_response_code(403);
        exit('操作する権限がありません。');
    }
}

$room=null;
$joined=false;

if($rid){
    $q=$db->prepare('SELECT * FROM rooms WHERE id=? AND official=0');
    $q->execute([$rid]);
    $room=$q->fetch(PDO::FETCH_ASSOC);

    if(!$room){
        roomGo();
    }

    $joined=isMember($db,$rid,$uid);

    if($joined){
        $q=$db->prepare(
            'UPDATE room_members SET touched=?
            WHERE room_id=? AND uid=?'
        );
        $q->execute([time(),$rid,$uid]);
    }
}

$search=trim((string)($_GET['q']??''));
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>紅 KURENAI</title>
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/rooms.css">
<link rel="stylesheet" href="/assets/voice-rtc-ui.css?v=compact2">
<script src="/assets/vendor/livekit-client-2.25.0.js" defer></script>
<script src="/assets/voice-rtc-ui.js?v=compact2" defer></script>
<link rel="stylesheet" href="/rooms.php?colors=1">
<script src="/assets/chat.js?v=0.6" defer></script>
<script src="/assets/voice-room-control.js?v=1" defer></script>
<script src="/assets/validation.js?v=1" defer></script><script src="/assets/space.js?v=1795927732" defer></script><script src="/assets/room-lock.js?v=1" defer></script><link rel="stylesheet" href="/assets/voice-general-ui.css?v=1"><link rel="stylesheet" href="/assets/voice-observatory.css?v=1">
</head>
<body>

<?php require __DIR__.'/../app/templates/header.php'; ?>

<main><?php require_once __DIR__."/../app/avatar.php"; ?>

<?php if(isset($_SESSION['voice_bulk_delete_flash']) && (int)$_SESSION['voice_bulk_delete_flash']['room']===$rid): ?>
<p role="status"><?=(int)$_SESSION['voice_bulk_delete_flash']['count']?>件の発言を一括削除しました。</p>
<?php unset($_SESSION['voice_bulk_delete_flash']); endif; ?>
<?php if($err): ?>
<p class="error"><?=e($err)?></p>
<?php endif; ?>


<?php if(!$room && isset($_GET['create'])): ?>

<div class="create-toolbar">
    <a class="cancel-button" href="/rooms.php"
       aria-label="キャンセル">×</a>
</div>

<form method="post" id="create-room" action="/rooms.php?create=1">
    <?php roomToken(); ?>
    <input type="hidden" name="action" value="create">
    <h2>部屋作成</h2>

    <label>部屋名
        <input name="name" maxlength="40" required>
    </label>

    <label>定員
        <input name="capacity" type="number"
            min="2" max="10" value="10" required>
    </label>

    <label>鍵
        <select name="room_type" id="room-lock-type">
            <option value="public">なし</option>
            <option value="locked">あり</option>
        </select>
    </label>

    <div id="room-password-field">
        <label>入室パスワード
            <input type="password"
                name="room_password"
                maxlength="128"
                autocomplete="new-password">
        </label>
    </div>

    <button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg><span>作成する</span></button>
</form>

<?php elseif(!$room): ?>


<div class="room-title">
    <h1 class="vp-ui-heading"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11a8 8 0 0 1-8 8H5l-3 3 1-7a8 8 0 1 1 18-4Z"/></svg><span>部屋一覧</span></h1>
    <a href="/rooms.php"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 7v5h-5M4 17v-5h5M5 7a8 8 0 0 1 14-1l1 6M4 12l1 6a8 8 0 0 0 14-1"/></svg><span>更新</span></a>
    <a class="create-button"
       href="/rooms.php?create=1"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg><span>部屋作成</span></a>
    
</div>



<form method="get" class="room-search">
    <input name="q" placeholder="部屋名検索"
        value="<?=e($search)?>" maxlength="40">
    <button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></svg><span>検索</span></button>
</form>

<div class="room-list">
<?php
$q=$db->prepare(
    'SELECT r.*,u.nickname,
    (SELECT COUNT(*) FROM room_members m
    WHERE m.room_id=r.id AND m.touched>=?) AS members
    FROM rooms r
    LEFT JOIN users u ON r.owner=u.id
    WHERE official=0 AND instr(r.name,?)>0
    ORDER BY r.id DESC LIMIT 100'
);

/* 空文字検索は全件取得 */
$q->execute([time()-300,$search]);
$rows=$q->fetchAll(PDO::FETCH_ASSOC);

if(!$rows):
?>
<p class="empty-room">部屋はありません。</p>
<?php endif; ?>

<?php foreach($rows as $r): ?>
<div class="room-item">
    <div>
        <a href="/rooms.php?room=<?=(int)$r['id']?>">
            <?php if($r['join_password_hash']===null): ?><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11a8 8 0 0 1-8 8H5l-3 3 1-7a8 8 0 1 1 18-4Z"/></svg><?php else: ?>
                <span class="room-lock" title="鍵付きの部屋"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="11" rx="1"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg></span>
            <?php endif; ?>
            <?=e($r['name'])?>
        </a>
        <small class="room-owner">
            作成者：<?=e($r['nickname']??'不明')?>
        </small>
    </div>
    <span><?=(int)$r['members']?> / <?=(int)$r['capacity']?></span>
</div>
<?php endforeach; ?>
</div>





<?php else: ?>

<div class="room-title">
    <h1>
        <?php if($room['join_password_hash']!==null): ?>
            <span class="room-lock" title="鍵付きの部屋"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="11" rx="1"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg></span>
        <?php endif; ?>
        <?=e($room['name'])?>
    </h1>
    <a href="/rooms.php"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5m7-7-7 7 7 7"/></svg><span>一覧へ戻る</span></a>
</div>

<?php if(!$joined): ?>
<?php $vrJoinNotice=vrJoinReason($db,$room,$user); ?>
<?php if($vrJoinNotice!==''): ?>
<p class="error"><?=e($vrJoinNotice)?></p>
<?php else: ?>
<form method="post">
    <?php roomToken(); ?>
    <input type="hidden" name="action" value="join">
    <input type="hidden" name="room_id" value="<?=$rid?>">
    <?php if($room['join_password_hash']!==null && vrAdmin($user)): ?>
        <p>管理者権限で入室できます。入室パスワードは不要です。</p>
    <?php elseif($room['join_password_hash']!==null): ?>

        <p class="room-password-note">
            この部屋には鍵がかかっています。
        </p>

        <label>入室パスワード
            <input type="password"
                name="room_password"
                maxlength="128"
                autocomplete="off"
                required>
        </label>

    <?php endif; ?>

    <button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 12h12m-5-5 5 5-5 5M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/></svg><span>入室する</span></button>
</form>
<?php endif; ?>

<?php else: ?>

<div class="room-toolbar">
    <a href="/rooms.php?room=<?=$rid?>"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 7v5h-5M4 17v-5h5M5 7a8 8 0 0 1 14-1l1 6M4 12l1 6a8 8 0 0 0 14-1"/></svg><span>更新</span></a>
    <form method="post">
        <?php roomToken(); ?>
        <input type="hidden" name="action" value="leave">
        <input type="hidden" name="room_id" value="<?=$rid?>">
        <button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>退室</span></button>
    </form>
</div>

<details class="member-list">
    <?php
    $q=$db->prepare(
        'SELECT u.id,u.nickname
        FROM room_members m JOIN users u ON u.id=m.uid
        WHERE m.room_id=? AND m.touched>=?'
    );
    $q->execute([$rid,time()-300]);
    $members=$q->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <summary>
        <span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="3"/><path d="M2 21v-2a7 7 0 0 1 14 0v2m1-16a3 3 0 0 1 0 6m1 3a6 6 0 0 1 4 5v2"/></svg><span>入室者</span></span> <?=count($members)?> / <?=(int)$room['capacity']?>
    </summary>

    <?php foreach($members as $m): ?>
    <p>
        <?=avatarHtml((int)$m["id"])?><a class="profile-link" href="/profile.php?uid=<?=(int)$m['id']?>&amp;return_room=<?=$rid?>"><span class="name-<?=(int)$m['id']?>">
            <?=e($m['nickname'])?>
        </span></a>
        <small>識別番号:<?=displayCode((int)$m['id'])?></small>
    </p>
    <?php endforeach; ?>
</details>

<?php if(vrCanManage($room,$user) && isset($_GET['moderate_message'])):
    $vrDeleteRaw=$_GET['moderate_message'];
    $vrDeleteRow=false;
    if(is_string($vrDeleteRaw)&&preg_match('/^[1-9][0-9]{0,15}$/D',$vrDeleteRaw)){
        $q=$db->prepare("SELECT id,body FROM room_messages WHERE id=? AND room_id=? AND kind='message'");$q->execute([(int)$vrDeleteRaw,$rid]);$vrDeleteRow=$q->fetch(PDO::FETCH_ASSOC);
    }
?>
<section class="voice-room-controls">
    <h3>発言の強制削除</h3>
    <?php if($vrDeleteRow): ?>
    <p><?=nl2br(e($vrDeleteRow['body']))?></p>
    <form method="post" action="/rooms.php?room=<?=$rid?>">
        <?php roomToken(); ?>
        <input type="hidden" name="action" value="admin_delete_message">
        <input type="hidden" name="room_id" value="<?=$rid?>">
        <input type="hidden" name="message_id" value="<?=(int)$vrDeleteRow['id']?>">
        <label>削除理由<input name="reason" maxlength="200" required></label>
        <button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span>強制削除を実行</span></button>
    </form>
    <?php else: ?><p>対象の発言は存在しません。</p><?php endif; ?>
    <a href="/rooms.php?room=<?=$rid?>"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m6 6 12 12M18 6 6 18"/></svg><span>キャンセル</span></a>
</section>
<?php endif; ?>
<?php require __DIR__."/../app/templates/voice-rtc-panel.php"; ?>
<section class="chat-log" data-room-access="<?=$rid?>">
<?php
$q=$db->prepare(
    'SELECT m.*,u.nickname,u.public_id AS author_public_id,u.role AS author_role
    FROM room_messages m
    LEFT JOIN users u ON u.id=m.uid
    WHERE room_id=?
    ORDER BY m.id DESC LIMIT 50'
);
$q->execute([$rid]);

foreach(array_reverse($q->fetchAll(PDO::FETCH_ASSOC)) as $m):
?>
<?php if($m['kind']==='system'): ?>
    <p class="system-message">
        <?=e(date('H:i',$m['ts']))?>
        <?=e($m['body'])?>
        <span class="code-cyber"><?=e(displayCode((int)$m['uid']))?></span>
    </p>
<?php else: ?>
    <article>
        <?=avatarHtml((int)$m["uid"])?><a class="profile-link" href="/profile.php?uid=<?=(int)$m['uid']?>&amp;return_room=<?=$rid?>"><span class="name-<?=(int)$m['uid']?>">
            <?=e($m['nickname']??'不明')?>
        </span></a>
        <small>
            <?=code((int)$m["uid"])==="000000"?"<span class=\"voice-admin-label\">ADMIN</span>":e(code((int)$m["uid"]))?>
            · <?=e(date('H:i',$m['ts']))?>
        </small>
        <?php if((int)$m['uid']!==$uid): ?>
<a class="report-link"
    href="/report.php?message=<?=(int)$m['id']?>">
    <svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 21V3m0 1h13l-3 4 3 4H5"/></svg><span>通報</span>
</a>
<?php endif; ?>
<?php if(vrCanManage($room,$user) && $m['kind']==='message'): ?>
<a class="report-link" href="/rooms.php?room=<?=$rid?>&amp;moderate_message=<?=(int)$m['id']?>"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span>強制削除</span></a>
<?php endif; ?>
<p><?php if(isset($m['author_public_id']) && (int)$m['author_public_id']===0 && $m['author_role']==='admin'): ?><span class="voice-admin-ink"><?=nl2br(e($m['body']))?></span><?php else: ?><?=nl2br(e($m['body']))?><?php endif; ?></p>
    </article>
<?php endif; ?>
<?php endforeach; ?>
</section>

<?php if(vrMuted($db,$rid,$uid)): ?><p class="error">この部屋では発言が制限されています。</p><?php endif; ?>
<form method="post" class="vp-ui-composer">
    <?php roomToken(); ?>
    <input type="hidden" name="action" value="send">
    <input type="hidden" name="room_id" value="<?=$rid?>">
    <textarea name="body" maxlength="600"
        placeholder="メッセージを入力" aria-label="メッセージを入力" required></textarea>
    <button class="vp-ui-action vp-ui-send"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg><span>送信</span></button>
</form>

<?php endif; ?>

<?php if(vrCanManage($room,$user)): ?>

<details>
    <summary><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="3"/><path d="m10 2 4 0 1 3 3 1 3 3-2 3 2 3-3 3-3 1-1 3h-4l-1-3-3-1-3-3 2-3-2-3 3-3 3-1z"/></svg><span>部屋管理</span></summary>
    <?php if($joined): ?>
    <section class="voice-room-controls">
        <h3>利用者の発言を一括削除</h3>
        <?php
        $bulkQ=$db->prepare("SELECT m.uid,u.nickname,u.public_id,u.role,COUNT(*) AS total FROM room_messages m LEFT JOIN users u ON u.id=m.uid WHERE m.room_id=? AND m.kind='message' GROUP BY m.uid,u.nickname,u.public_id,u.role ORDER BY total DESC,m.uid");
        $bulkQ->execute([$rid]);$bulkAuthors=$bulkQ->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <?php if(!$bulkAuthors): ?><p>削除できる発言はありません。</p><?php else: ?>
        <form method="post" action="/rooms.php?room=<?=$rid?>">
            <?php roomToken(); ?>
            <input type="hidden" name="action" value="room_bulk_delete">
            <input type="hidden" name="room_id" value="<?=$rid?>">
            <label>対象者
                <select name="bulk_uid" required>
                    <option value="" selected disabled>利用者を選択</option>
                    <?php foreach($bulkAuthors as $bulkAuthor): ?>
                    <option value="<?=(int)$bulkAuthor['uid']?>"><?=e($bulkAuthor['nickname']??'削除済み利用者')?> ／ <?=e(isset($bulkAuthor['public_id'])&&(int)$bulkAuthor['public_id']===0&&$bulkAuthor['role']==='admin'?'ADMIN':code((int)$bulkAuthor['uid']))?> ／ <?=(int)$bulkAuthor['total']?>件</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <p>選択した利用者の、この部屋の発言をすべて削除します。退室済みの利用者も対象です。アカウントや他の部屋の発言は削除されません。</p>
            <label><input type="checkbox" name="bulk_confirm" value="1" required> 一括削除を確認しました</label>
            <button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span>発言を一括削除</span></button>
        </form>
        <?php endif; ?>
    </section>
    <?php else: ?><p>発言の一括削除は入室後に利用できます。</p><?php endif; ?>
    <?php if(vrCanManage($room,$user)) require __DIR__.'/../app/templates/voice-room-controls.php'; ?>
    <form method="post">
        <?php roomToken(); ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="room_id" value="<?=$rid?>">
        <p>部屋とその会話履歴を削除します。</p>
        <button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span>部屋を削除</span></button>
    </form>
</details>

<?php endif; ?>
<?php endif; ?>

</main>
<?php require __DIR__.'/../app/templates/footer.php'; ?>
</body>
</html>
