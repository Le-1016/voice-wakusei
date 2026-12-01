<?php
require __DIR__.'/../app/bootstrap.php';
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['httponly'=>true,'secure'=>true,'samesite'=>'Lax','path'=>'/']);
session_start();

require_once __DIR__.'/../app/admin-totp.php';
adminTotpGuard($db);
require_once __DIR__."/../app/voice-maintenance-control.php";
vmGuard($db);
require_once __DIR__.'/../app/voice-warnings.php';
vwGuard($db);

/* VOICE_EVIDENCE_V1 */ require_once __DIR__."/../app/voice-evidence.php"; veRequest($db,'index');
header('Cache-Control: no-store'); header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'"); header('X-Content-Type-Options: nosniff');
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
function token():void{echo '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';}
function go(string $p=''):never{header('Location: /'.$p,true,303);exit;}
$user=null;$err='';$registerErrors=[];
if(isset($_SESSION['uid'])){$s=$db->prepare('SELECT * FROM users WHERE id=?');$s->execute([$_SESSION['uid']]);$user=$s->fetch(PDO::FETCH_ASSOC)?:null;}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))){http_response_code(403);exit('Invalid CSRF token');}
 $action=$_POST['action']??'';$nick=trim((string)($_POST['nickname']??''));$pw=(string)($_POST['password']??'');
 if(in_array($action,['login','register'],true)){
 $ip=$_SERVER['REMOTE_ADDR']??'unknown';$now=time();$db->exec('BEGIN IMMEDIATE');
 try{$s=$db->prepare('DELETE FROM attempts WHERE ts < ?');$s->execute([$now-900]);$s=$db->prepare('SELECT COUNT(*) FROM attempts WHERE ip=?');$s->execute([$ip]);$limited=(int)$s->fetchColumn()>=10;if(!$limited){$s=$db->prepare('INSERT INTO attempts VALUES(?,?)');$s->execute([$ip,$now]);}$db->exec('COMMIT');}catch(Throwable $x){$db->exec('ROLLBACK');throw $x;}
 if($limited){http_response_code(429);$err='試行回数の上限です。しばらくお待ちください。';}
 elseif($action==='register'){
 if ($nick === '') {
    $registerErrors['nickname'] =
        'ニックネームを入力してください。';
} elseif (!preg_match('/^.{1,30}$/usD', $nick)) {
    $registerErrors['nickname'] =
        'ニックネームは30文字以内にしてください。';
}

if ($pw === '') {
    $registerErrors['password'] =
        'パスワードを入力してください。';
} elseif (!preg_match('/^[\x21-\x7E]+$/D', $pw)) {
    $registerErrors['password'] =
        '半角英数字・記号を使用してください。';
} elseif (strlen($pw) < 8 || strlen($pw) > 128) {
    $registerErrors['password'] =
        'パスワードは8〜128文字にしてください。';
} elseif (!preg_match('/[A-Za-z]/', $pw)
       || !preg_match('/[0-9]/', $pw)) {
    $registerErrors['password'] =
        'パスワードには英字と数字の両方を含めてください。';
}

if (($_POST['confirm'] ?? '') === '') {
    $registerErrors['confirm'] =
        '確認用パスワードを入力してください。';
} elseif ($pw !== ($_POST['confirm'] ?? '')) {
    $registerErrors['confirm'] =
        'パスワードが一致しません。';
}

if ($registerErrors) {
    http_response_code(422);
}
 elseif((function(): bool { require_once __DIR__."/../app/voice-anti-abuse.php"; return !vaRegisterAllowed(); })()){ /* VOICE_ANTI_ABUSE_V3 */ http_response_code(429); $err="短時間の登録試行が多すぎます。時間をおいてお試しください。"; } else{try{$registeredId = registerWithPublicId($nick,$pw);
session_regenerate_id(true);
unset($_SESSION['uid']);
$_SESSION['registration_id'] = $registeredId;
$_SESSION['csrf'] = bin2hex(random_bytes(32));
go('?p=registered');}catch(PDOException $x){$err='登録できませんでした。';}}
 }else{$id=(string)($_POST['id']??'');$s=$db->prepare('SELECT * FROM users WHERE public_id=?');$s->execute([preg_match('/^[0-9]{6}$/D',$id)?(int)$id:-1]);$u=$s->fetch(PDO::FETCH_ASSOC);if($u&&strlen($pw)<=128&&password_verify($pw,$u['password'])){session_regenerate_id(true);adminTotpStart($u);
$_SESSION['uid']=(int)$u['id'];go();}$err='識別番号またはパスワードが違います。';}
 }elseif($user&&$action==='logout'){require_once __DIR__.'/../app/voice-rtc-lock.php';try{rtcMarkLogout($db,(int)$user['id']);}catch(Throwable $ex){error_log('VOICE logout invalidation failed');}$_SESSION=[];session_destroy();go();}

 elseif($user&&$action==='profile'){
    $bio = trim((string)($_POST['bio'] ?? ''));
    $status = trim((string)($_POST['status_message'] ?? ''));
    $color = (string)($_POST['name_color'] ?? '#FFFFFF');
    $presence = (string)($_POST['presence'] ?? 'online');

    if(preg_match('/^\s*$/u', $nick)){
        $err = 'ニックネームを入力してください。';
    }elseif(!preg_match('/^.{1,30}$/usD', $nick)){
        $err = '30文字以内で入力してください。';
    }elseif(strlen($bio)>1500 || strlen($status)>240
        || !preg_match('/^#[0-9a-fA-F]{6}$/D', $color)
        || !in_array($presence,['online','away','hidden'],true)){
        $err = '入力内容を確認してください。';
    }else{
        $q = $db->prepare(
            'UPDATE users SET nickname=?, bio=?,
            status_message=?, name_color=?, presence=? WHERE id=?'
        );
        $q->execute([
            $nick,$bio,$status,$color,$presence,$user['id']
        ]);

        $_SESSION['profile_saved'] = true;
        go();
    }
 }
 elseif($user&&$action==='nickname'){if($nick!==''&&strlen($nick)<=90){$s=$db->prepare('UPDATE users SET nickname=? WHERE id=?');$s->execute([$nick,$user['id']]);go('?p=settings');}$err='名前を確認してください。';}
 elseif($user&&$action==='send'){$body=trim((string)($_POST['body']??''));if($body!==''&&strlen($body)<=2000){$s=$db->prepare('INSERT INTO messages(uid,body,ts) SELECT ?,?,? WHERE NOT EXISTS(SELECT 1 FROM messages WHERE uid=? AND ts>?)');$s->execute([$user['id'],$body,time(),$user['id'],time()-2]);}go('?p=chat');}
}
$p=$_GET['p']??'home';

if ($p === 'registered') {
    if ($user || !isset($_SESSION['registration_id'])) {
        go();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    unset($_SESSION['registration_id']);
}
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>紅 KURENAI</title><link rel="stylesheet" href="/assets/style.css"><script src="/assets/validation.js?v=3" defer></script><script src="/assets/space.js?v=1795927732" defer></script><link rel="stylesheet" href="/assets/voice-general-ui.css?v=1"><link rel="stylesheet" href="/assets/voice-observatory.css?v=1">
</head><body><?php require __DIR__.'/../app/templates/header.php'; ?><main>
<?php if($err && !(($_POST['action']??'')==='profile' && (preg_match('/^\s*$/u',$nick) || !preg_match('/^.{1,30}$/usD',$nick)))):?><p class="error"><?=e($err)?></p><?php endif;?>
<?php if(!$user && $p==='registered'): ?>

<h1 class="registration-heading">登録完了</h1>

<section class="registration-complete">

    <p>アカウントの登録が完了しました。</p>

    <div class="registration-id-label">
        識別番号
    </div>

    <div class="registration-id">
        <?=e(code((int)$_SESSION['registration_id']))?>
    </div>

    <p class="registration-warning">
        ⚠&#xFE0E;識別番号はログイン時に必要です。必ず控えてください。
    </p>

    <a class="registration-login" href="/">LOGIN</a>

</section>

<?php elseif(!$user): ?>
<?php if($p==='register'): ?>
<div class="auth-back">
    <a href="/">←ログイン画面に戻る</a>
</div>
<?php endif; ?>
<h1><?= $p==='register'?'新規登録':'LOGIN' ?></h1><form method="post"><?php token();?><input type="hidden" name="action" value="<?=$p==='register'?'register':'login'?>"><?php if($p==='register'):?><label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>ニックネーム</span></span>
    <input name="nickname"
        class="<?=isset($registerErrors['nickname'])?'registration-invalid':''?>"
        value="<?=e((string)($_POST['nickname']??''))?>"
        required maxlength="30">

    <?php if(isset($registerErrors['nickname'])): ?>
        <span class="validation-warning">
            <?=e($registerErrors['nickname'])?>
        </span>
    <?php endif; ?>
</label><?php else:?><label>識別番号<input name="id" inputmode="numeric" pattern="[0-9]{6}" required maxlength="6"></label><?php endif;?><label><?= $p==="register"?"パスワード":"PASSWORD" ?>

    <input type="password" name="password"
        class="<?=isset($registerErrors['password'])?'registration-invalid':''?>"
        required>

    <?php if(isset($registerErrors['password'])): ?>
        <span class="validation-warning">
            <?=e($registerErrors['password'])?>
        </span>
    <?php endif; ?>

</label><?php if($p==='register'):?><label>確認
    <input type="password" name="confirm"
        class="<?=isset($registerErrors['confirm'])?'registration-invalid':''?>"
        required>

    <?php if(isset($registerErrors['confirm'])): ?>
        <span class="validation-warning">
            <?=e($registerErrors['confirm'])?>
        </span>
    <?php endif; ?>
</label><?php endif;?><button> <?=$p==='register'?'発行する':'LOGIN'?> </button></form><?php if($p!=='register'): ?>
<a href="/?p=register">アカウントを新規作成</a>
<?php endif; ?>
<?php elseif($p==='chat'):?><h1>雑談広場</h1><p><a href="/?p=chat">新着を更新</a></p><section><?php $rows=$db->query('SELECT m.*,u.nickname FROM messages m JOIN users u ON u.id=m.uid ORDER BY m.id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);foreach(array_reverse($rows) as $m):?><article><small><?=e($m['nickname'])?> #<?=code((int)$m['uid'])?> · <?=e(date('H:i',$m['ts']))?></small><p><?=nl2br(e($m['body']))?></p></article><?php endforeach;?></section><form method="post"><?php token();?><input type="hidden" name="action" value="send"><label>メッセージ<textarea name="body" required maxlength="600"></textarea></label><button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg><span>送信</span></button></form>
<?php elseif($p==='settings'):?><h1>利用者設定</h1><p>識別番号：<?=displayCode((int)$user['id'])?></p><form method="post"><?php token();?><input type="hidden" name="action" value="nickname"><label>ニックネーム<input name="nickname" value="<?=e($user['nickname'])?>" required maxlength="30"></label><button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 3h13l3 3v15H4zM8 3v7h8V3M8 21v-7h8v7"/></svg><span>変更</span></button></form><form method="post"><?php token();?><input type="hidden" name="action" value="logout"><button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>ログアウト</span></button></form>

<?php else: ?>
<?php
$saved = !empty($_SESSION['profile_saved']);
unset($_SESSION['profile_saved']);

$editing = $_SERVER['REQUEST_METHOD']==='POST'
    && ($_POST['action']??'')==='profile';

$value = function($key) use($editing,$user){
    return $editing
        ? (string)($_POST[$key]??'')
        : (string)($user[$key]??'');
};

$nickError = $editing && (
    preg_match('/^\s*$/u',$value('nickname')) ||
    !preg_match('/^.{1,30}$/usD',$value('nickname'))
);
?>

<section class="profile-header">
<?php require_once __DIR__."/../app/avatar.php"; ?>
<?=avatarHtml((int)$user["id"], "large")?>

    <h2><?=e($user['nickname'])?></h2>
    <span class="red">
        識別番号:<?=displayCode((int)$user['id'])?>
    </span>
</section>


<?php if(
    $user
    && (int)($user['public_id']??-1)===0
    && ($user['role']??'')==='admin'
): ?>

<section class="admin-home-menu">
    <p>ADMINISTRATOR</p>
    <a href="/admin.php">管理者画面を開く</a>
</section>

<?php endif; ?>
<?php require __DIR__."/../app/templates/avatar-form.php"; ?>
<form method="post" class="profile-form" action="/">
    <?php token(); ?>
    <input type="hidden" name="action" value="profile">

    <h2 class="vp-ui-heading"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>プロフィール</span></h2>

    <label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>ニックネーム</span></span>
        <input name="nickname"
            class="<?=$nickError?'invalid':''?>"
            maxlength="30"
            value="<?=e($value('nickname'))?>">
    </label>

    <?php if($nickError): ?>
        <p class="field-warning"><?=e($err)?></p>
    <?php endif; ?>

    <label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3a9 9 0 1 0 0 18h2a2 2 0 0 0 0-4 2 2 0 0 1 0-4h4a3 3 0 0 0 3-3c0-4-4-7-9-7Z"/><circle cx="7" cy="10" r=".7"/><circle cx="11" cy="6" r=".7"/><circle cx="16" cy="8" r=".7"/></svg><span>ニックネームの文字色</span></span>
        <input type="color" name="name_color"
            value="<?=e($value('name_color')?:'#FFFFFF')?>">
    </label>

    <label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 3h9l3 3v15H6zM9 10h6m-6 4h6m-6 4h4"/></svg><span>自己紹介</span></span>
        <textarea name="bio" maxlength="500"
            rows="4"><?=e($value('bio'))?></textarea>
    </label>

    <label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11a8 8 0 0 1-8 8H5l-3 3 1-7a8 8 0 1 1 18-4Z"/></svg><span>ひとこと</span></span>
        <input name="status_message" maxlength="80"
            value="<?=e($value('status_message'))?>">
    </label>

    <label><span class="vp-ui-field"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12h5l3-7 4 14 3-7h5"/></svg><span>接続状態</span></span>
        <select name="presence">
            <option value="online"
                <?=$value('presence')==='online'?'selected':''?>>
                オンライン
            </option>
            <option value="away"
                <?=$value('presence')==='away'?'selected':''?>>
                離席中
            </option>
            <option value="hidden"
                <?=$value('presence')==='hidden'?'selected':''?>>
                非表示
            </option>
        </select>
    </label>

    <div class="save-row">
        <button class="vp-ui-action"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 3h13l3 3v15H4zM8 3v7h8V3M8 21v-7h8v7"/></svg><span>変更を保存</span></button>
        <?php if($saved): ?>
            <span class="save-result">完了しました</span>
        <?php endif; ?>
    </div>
</form>



<form method="post" class="logout-form">
    <?php token(); ?>
    <input type="hidden" name="action" value="logout">
    <button class="vp-ui-action vp-ui-danger"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M10 17l5-5-5-5m5 5H3m9-9h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>ログアウト</span></button>
</form>
<?php endif;?></main><?php require __DIR__.'/../app/templates/footer.php'; ?></body></html>
