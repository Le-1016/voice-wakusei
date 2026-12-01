<?php
require __DIR__.'/../app/bootstrap.php';
require_once __DIR__.'/../app/voice-warnings.php';

session_set_cookie_params([
    'httponly'=>true,
    'secure'=>true,
    'samesite'=>'Lax',
    'path'=>'/'
]);

session_start();

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$uid=$_SESSION['uid']??null;

if(!is_int($uid)){
    if(isset($_GET['status'])){
        http_response_code(401);
        header('Content-Type: application/json');
        exit('{"pending":false}');
    }

    header('Location: /',true,303);
    exit;
}

$_SESSION['csrf']??=bin2hex(random_bytes(32));

if($_SERVER['REQUEST_METHOD']==='POST'){
    vwCsrf();

    $id=filter_var(
        $_POST['warning_id']??'',
        FILTER_VALIDATE_INT
    );

    if(!$id || ($_POST['acknowledge']??'')!=='yes'){
        http_response_code(400);
        exit('警告内容を確認してください。');
    }

    vwInit($db);

    $q=$db->prepare("UPDATE user_warnings
        SET acknowledged_at=?
        WHERE id=? AND target_uid=?
        AND acknowledged_at IS NULL AND revoked_at IS NULL");

    $q->execute([time(),$id,$uid]);

    header('Location: /warning.php',true,303);
    exit;
}

if($_SERVER['REQUEST_METHOD']!=='GET'){
    http_response_code(405);
    exit;
}

$warning=vwPending($db,$uid);

if(isset($_GET['status'])){
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['pending'=>$warning!==null]);
    exit;
}

if(!$warning){
    header('Location: /',true,303);
    exit;
}

$level=(int)$warning['severity'];
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e(vwTitle($level))?> | Voice惑星</title>
<link rel="stylesheet" href="/assets/voice-warnings.css?v=1">
</head>
<body class="vw-page vw-level-<?=$level?>">
<main class="vw-screen">

<header>
<span>VOICE PLANET SECURITY</span>
<span>LEVEL 0<?=$level?></span>
</header>

<section class="vw-content">
<svg class="vw-icon" viewBox="0 0 24 24"
fill="none" stroke="currentColor" stroke-width="1.4"
stroke-linecap="round" stroke-linejoin="round"
aria-hidden="true">
<path d="M10.3 3.9 2.2 18a2 2 0 0 0 1.7 3h16.2a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>
<path d="M12 9v4M12 17h.01"/>
</svg>

<p class="vw-english"><?=e(vwEnglish($level))?></p>
<h1><?=e(vwTitle($level))?></h1>

<p>管理者から警告が発行されました。</p>

<dl>
<dt>発行者</dt>
<dd>ADMIN</dd>
<dt>警告番号</dt>
<dd>WARN-<?=sprintf('%06d',(int)$warning['id'])?></dd>
<dt>発行日時</dt>
<dd><?=e(vwDate((int)$warning['created_at']))?> JST</dd>
</dl>

<div class="vw-reason">
<h2>警告理由</h2>
<p><?=nl2br(e($warning['reason']))?></p>
</div>

<?php if($level===3): ?>
<p>今後の違反行為に対して、利用停止措置が
実施される場合があります。</p>
<?php endif; ?>

<form method="post" action="/warning.php">
<input type="hidden" name="csrf"
value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="warning_id"
value="<?=(int)$warning['id']?>">

<label class="vw-check">
<input type="checkbox" name="acknowledge"
value="yes" required>
警告内容を確認しました。
</label>

<button type="submit">確認して利用を再開する</button>
</form>

<form method="post" action="/">
<input type="hidden" name="csrf"
value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="logout">
<button class="vw-logout">ログアウト</button>
</form>

</section>

<footer>VOICE PLANET — ADMINISTRATION SYSTEM</footer>
</main>
</body>
</html>
