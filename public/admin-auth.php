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

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

if(isset($_SESSION['uid'])
    || !isset($_SESSION['admin_pending'])
    || ($_SESSION['admin_pending_until']??0)<time()){

    unset(
        $_SESSION['admin_pending'],
        $_SESSION['admin_pending_until']
    );

    header('Location: /',true,303);
    exit;
}

$error='';

if($_SERVER['REQUEST_METHOD']==='POST'){

    $csrf=$_POST['csrf']??'';

    if(!is_string($csrf)
        || !hash_equals($_SESSION['csrf'],$csrf)){
        http_response_code(403);
        exit;
    }

    $code=$_POST['code']??'';
    $uid=(int)$_SESSION['admin_pending'];

    $stamp=is_string($code) && strlen($code)<=32
        ? adminTotpVerify($db,$uid,$code)
        : null;

    if($stamp!==null){

        session_regenerate_id(true);

        $_SESSION=[
            'uid'=>$uid,
            'csrf'=>bin2hex(random_bytes(32)),
            'admin_mfa'=>[
                'uid'=>$uid,
                'stamp'=>$stamp,
                'until'=>time()+43200
            ]
        ];

        header('Location: /',true,303);
        exit;
    }

    $error='認証に失敗しました。コードまたは試行制限を確認してください。';
}

?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>管理者認証 - Voice惑星</title>
<link rel="stylesheet" href="/assets/style.css">
<script src="/assets/space.js?v=1" defer></script>
</head>
<body>

<?php require __DIR__.'/../app/templates/header.php'; ?>

<main>

<h1>二段階認証</h1>

<?php if($error): ?>
<p class="error"><?=e($error)?></p>
<?php endif; ?>

<form method="post" action="/admin-auth.php">

    <input type="hidden" name="csrf"
        value="<?=e($_SESSION['csrf'])?>">

    <p>Google Authenticatorの認証コードを入力してください。</p>

    <label>認証コード
        <input name="code"
            class="code-cyber"
            autocomplete="one-time-code"
            maxlength="32"
            required autofocus>
    </label>

    <button>認証する</button>

    <p>リカバリーコードでも認証できます。</p>

    <a href="/">ログイン画面に戻る</a>

</form>

</main>

<?php require __DIR__.'/../app/templates/footer.php'; ?>

</body>
</html>
