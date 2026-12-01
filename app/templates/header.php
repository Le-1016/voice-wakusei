<?php

(static function(PDO $db): void {

    $headerUser=null;
    $isAdmin=false;

    if(isset($_SESSION['uid'])){

        $q=$db->prepare(
            'SELECT id,public_id,role FROM users WHERE id=?'
        );

        $q->execute([(int)$_SESSION['uid']]);
        $headerUser=$q->fetch(PDO::FETCH_ASSOC);

        if($headerUser
            && (int)$headerUser['public_id']===0
            && $headerUser['role']==='admin'){

            $q=$db->prepare(
                'SELECT secret FROM admin_totp WHERE uid=?'
            );

            $q->execute([(int)$headerUser['id']]);
            $secret=$q->fetchColumn();

            $proof=$_SESSION['admin_mfa']??[];

            $isAdmin=is_string($secret)
                && is_array($proof)
                && ($proof['uid']??null)===(int)$headerUser['id']
                && ($proof['until']??0)>time()
                && is_string($proof['stamp']??null)
                && hash_equals(
                    hash('sha256',$secret),
                    $proof['stamp']
                );
        }
    }

    $page=basename($_SERVER['SCRIPT_NAME']??'');

    $home=$page==='index.php';

    $chat=in_array(
        $page,
        ['rooms.php','profile.php','report.php'],
        true
    );

    $admin=in_array(
        $page,
        ['admin.php','admin-moderation.php'],
        true
    );

?>

<link rel="stylesheet" href="/assets/voice-header-nav.css?v=3">

<?php if($headerUser && !$isAdmin): ?>
<script src="/assets/voice-warnings.js?v=1" defer></script>
<?php endif; ?>
<header class="site-header">

    <a class="brand brand-image" href="/">
        <img class="site-logo"
            src="/assets/logo-transparent.webp"
            alt="Voice惑星">
    </a>

    <?php if($headerUser): ?>

    <nav>

        <a class="voice-header-link"
            href="/">ホーム</a>

        <a class="voice-header-link"
            href="/rooms.php">チャット</a>

        <?php if($isAdmin): ?>

        <a class="voice-header-link"
            href="/admin.php">ADMIN</a>

        <?php endif; ?>

    </nav>

    <?php endif; ?>

</header>

<?php

})($db);
