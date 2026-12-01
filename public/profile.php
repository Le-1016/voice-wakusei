<?php

require __DIR__.'/../app/bootstrap.php';
require_once __DIR__.'/../app/avatar.php';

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


header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');

if(!isset($_SESSION['uid'])){
    header('Location: /');
    exit;
}

$q=$db->prepare('SELECT 1 FROM users WHERE id=?');
$q->execute([(int)$_SESSION['uid']]);

if(!$q->fetchColumn()){
    header('Location: /');
    exit;
}

$id=filter_var(
    $_GET['uid']??'',
    FILTER_VALIDATE_INT,
    ['options'=>['min_range'=>0]]
);

$profile=null;

if($id!==false){

    $q=$db->prepare(
        'SELECT id,nickname,bio,status_message,
        name_color,presence
        FROM users WHERE id=?'
    );

    $q->execute([$id]);
    $profile=$q->fetch(PDO::FETCH_ASSOC);
}

if(!$profile){
    http_response_code(404);
}

?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>プロフィール - Voice惑星</title>
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/rooms.css">
<link rel="stylesheet" href="/rooms.php?colors=1">
<script src="/assets/space.js?v=1" defer></script>
<link rel="stylesheet" href="/assets/voice-general-ui.css?v=1"><link rel="stylesheet" href="/assets/voice-observatory.css?v=1">
</head>
<body>

<?php require __DIR__.'/../app/templates/header.php'; ?>

<main class="profile-view">

    <div class="room-title">
        <h1 class="vp-ui-heading"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>プロフィール</span></h1>
        <div class="profile-view-actions">
    <a href="/rooms.php"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5m7-7-7 7 7 7"/></svg><span>一覧へ戻る</span></a>
    <a class="profile-close"
       href="/rooms.php<?=((int)($_GET['return_room']??0)>0)?'?room='.(int)$_GET['return_room']:''?>"
       aria-label="閉じる"
       title="閉じる"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m6 6 12 12M18 6 6 18"/></svg></a>
</div>
    </div>

    <?php if(!$profile): ?>

        <p>利用者が見つかりません。</p>

    <?php else: ?>

        <section class="profile-view-header">

            <?=avatarHtml((int)$profile['id'],'large')?>

            <div>
                <h2 class="name-<?=(int)$profile['id']?>">
                    <?=e($profile['nickname'])?>
                </h2>

                <p class="profile-view-id">
                    識別番号:<?=e(displayCode((int)$profile['id']))?>
                </p>

                <?php if($profile['presence']==='online'): ?>
                    <span class="presence-online">
                        ● オンライン
                    </span>
                <?php elseif($profile['presence']==='away'): ?>
                    <span class="presence-away">
                        ● 離席中
                    </span>
                <?php endif; ?>

            </div>

        </section>

        <?php if((int)$profile['id']!==(int)$_SESSION['uid']): ?>
<p>
    <a class="report-link"
        href="/report.php?uid=<?=(int)$profile['id']?>">
        <svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 21V3m0 1h13l-3 4 3 4H5"/></svg><span>通報</span>
    </a>
</p>
<?php endif; ?>
<section class="profile-view-section">
            <h3 class="vp-ui-heading"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11a8 8 0 0 1-8 8H5l-3 3 1-7a8 8 0 1 1 18-4Z"/></svg><span>ひとこと</span></h3>
            <p><?=nl2br(e((string)($profile['status_message']??'')))?></p>
        </section>

        <section class="profile-view-section">
            <h3 class="vp-ui-heading"><svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 3h9l3 3v15H6zM9 10h6m-6 4h6m-6 4h4"/></svg><span>自己紹介</span></h3>
            <p><?=nl2br(e((string)($profile['bio']??'')))?></p>
        </section>

    <?php endif; ?>

</main>

<?php require __DIR__.'/../app/templates/footer.php'; ?>

</body>
</html>
