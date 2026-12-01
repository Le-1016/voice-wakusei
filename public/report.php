<?php
require __DIR__.'/../app/bootstrap.php';
require __DIR__.'/../app/admin-totp.php';

ini_set('session.use_strict_mode','1');

session_set_cookie_params([
    'httponly'=>true,
    'secure'=>true,
    'samesite'=>'Lax',
    'path'=>'/'
]);

session_start();
adminTotpGuard($db);
require_once __DIR__."/../app/voice-maintenance-control.php";
vmGuard($db);
require_once __DIR__.'/../app/voice-warnings.php';
vwGuard($db);

/* VOICE_EVIDENCE_V1 */ require_once __DIR__."/../app/voice-evidence.php"; veRequest($db,'report');

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

if(!isset($_SESSION['uid'])){
    header('Location: /',true,303);
    exit;
}

$uid=(int)$_SESSION['uid'];

$q=$db->prepare('SELECT id FROM users WHERE id=?');
$q->execute([$uid]);

if($q->fetchColumn()===false){
    header('Location: /',true,303);
    exit;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

$messageId=null;
$roomId=null;
$evidence=null;
$target=null;
$back='/rooms.php';

if(isset($_GET['message'])){

    $messageId=filter_var(
        $_GET['message'],FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1]]
    );

    $q=$db->prepare(
        "SELECT m.id AS message_id,m.room_id,m.body,
                u.id,u.nickname
         FROM room_messages m
         JOIN users u ON u.id=m.uid
         JOIN room_members rm ON rm.room_id=m.room_id
         WHERE m.id=? AND m.kind='message'
         AND rm.uid=? AND rm.touched>=?"
    );

    $q->execute([$messageId,$uid,time()-300]);
    $target=$q->fetch(PDO::FETCH_ASSOC);

    if($target){
        $roomId=(int)$target['room_id'];
        $evidence=$target['body'];
        $back='/rooms.php?room='.$roomId;
    }

}else{

    $id=filter_var(
        $_GET['uid']??'',FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>0]]
    );

    if($id!==false){
        $q=$db->prepare(
            'SELECT id,nickname FROM users WHERE id=?'
        );

        $q->execute([$id]);
        $target=$q->fetch(PDO::FETCH_ASSOC);

        $back='/profile.php?uid='.$id;
    }
}

if(!$target || (int)$target['id']===$uid){
    http_response_code(404);
    exit('通報できる対象が見つかりません。');
}

$reasons=[
    '荒らし・迷惑行為',
    '誹謗中傷・暴言',
    'スパム・宣伝',
    'なりすまし',
    '個人情報の晒し',
    '不適切な画像・発言',
    'その他'
];

$error='';
$sent=false;

if($_SERVER['REQUEST_METHOD']==='POST'){

    $csrf=$_POST['csrf']??'';

    if(!is_string($csrf)
        || !hash_equals($_SESSION['csrf'],$csrf)){
        http_response_code(403);
        exit;
    }

    $reason=$_POST['reason']??'';
    $detail=trim((string)($_POST['detail']??''));

    if(!in_array($reason,$reasons,true)
        || strlen($detail)>3000
        || ($reason==='その他' && $detail==='')){

        $error='入力内容を確認してください。';

    }else{

        $db->exec('BEGIN IMMEDIATE');

        try{

            $now=time();

            $q=$db->prepare(
                'SELECT COUNT(*) FROM reports
                 WHERE reporter_id=? AND created>?'
            );

            $q->execute([$uid,$now-3600]);

            if((int)$q->fetchColumn()>=10){
                throw new DomainException(
                    '通報回数の上限です。'
                );
            }

            $q=$db->prepare(
                'SELECT 1 FROM reports
                 WHERE reporter_id=? AND target_id=?
                 AND message_id IS ? AND created>?'
            );

            $q->execute([
                $uid,(int)$target['id'],
                $messageId,$now-86400
            ]);

            if($q->fetchColumn()){
                throw new DomainException(
                    '同じ対象はすでに通報しています。'
                );
            }

            if ($messageId !== null) {
                $q = $db->prepare("SELECT 1 FROM room_messages m
                    JOIN room_members rm ON rm.room_id=m.room_id
                    WHERE m.id=? AND m.room_id=? AND m.uid=? AND m.kind='message'
                    AND rm.uid=? AND rm.touched>=?");
                $q->execute([$messageId, $roomId, (int)$target['id'], $uid, $now-300]);
                if (!$q->fetchColumn()) {
                    throw new DomainException('通報できる発言が見つかりません。');
                }
            }
            veReportHook($db);
            $q=$db->prepare(
                'INSERT INTO reports
                (reporter_id,reporter_code,
                 target_id,target_code,target_name,
                 room_id,message_id,
                 reason,detail,created)
                 VALUES(?,?,?,?,?,?,?,?,?,?)'
            );

            $q->execute([
                $uid,code($uid),
                (int)$target['id'],
                code((int)$target['id']),
                $target['nickname'],
                $roomId,$messageId,
                $reason,$detail,$now
            ]);

            $db->exec('COMMIT');

            $sent=true;

        }catch(DomainException $ex){

            $db->exec('ROLLBACK');
            $error=$ex->getMessage();

        }catch(Throwable $ex){

            $db->exec('ROLLBACK');
            error_log('VOICE report submission failed: '.get_class($ex));
            $error='通報できませんでした。';
        }
    }
}
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>通報 - Voice惑星</title>
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/rooms.css">
<script src="/assets/space.js?v=1" defer></script>
<link rel="stylesheet" href="/assets/voice-observatory.css?v=1">
</head>
<body>

<?php require __DIR__.'/../app/templates/header.php'; ?>

<main>

<div class="room-title">
    <h1>通報</h1>
    <a class="cancel-button"
        href="<?=e($back)?>"
        aria-label="閉じる">×</a>
</div>

<?php if($sent): ?>

<section>
    <p>通報を受け付けました。</p>
    <a href="<?=e($back)?>">戻る</a>
</section>

<?php else: ?>

<?php if($error): ?>
<p class="error"><?=e($error)?></p>
<?php endif; ?>

<form method="post">

    <input type="hidden" name="csrf"
        value="<?=e($_SESSION['csrf'])?>">

    <p>通報対象：<?=e($target['nickname'])?></p>

    <p class="code-cyber">
        <?=e(code((int)$target['id']))?>
    </p>

    <?php if($evidence!==null): ?>
        <p>対象メッセージ</p>
        <blockquote><?=nl2br(e($evidence))?></blockquote>
    <?php endif; ?>

    <label>通報理由
        <select name="reason" required>
            <?php foreach($reasons as $r): ?>
            <option value="<?=e($r)?>"><?=e($r)?></option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>詳細
        <textarea name="detail"
            maxlength="1000" rows="5"></textarea>
    </label>

    <button>通報する</button>

    <p class="invite-note">
        通報者の情報は相手には公開されません。
    </p>

</form>

<?php endif; ?>

</main>

<?php require __DIR__.'/../app/templates/footer.php'; ?>

</body>
</html>
