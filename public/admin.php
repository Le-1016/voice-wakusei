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
vmHandleAdmin($db);
/* VOICE_EVIDENCE_V1 */ require_once __DIR__."/../app/voice-evidence.php"; veAdminHandle($db);
$vmNotice=$_SESSION["vm_notice"]??""; unset($_SESSION["vm_notice"]);

if(($_GET['system_live']??null)==='1'){

    $uid=$_SESSION['uid']??null;

    $q=$db->prepare(
        "SELECT 1 FROM users
         WHERE id=? AND public_id=0 AND role='admin'"
    );

    $q->execute([is_int($uid)?$uid:-1]);

    if($q->fetchColumn()===false){
        http_response_code(404);
        exit;
    }

    session_write_close();

    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    $raw=@file_get_contents(
        '/var/lib/kurenai/system-live.json',
        false,null,0,65537
    );

    $data=is_string($raw) && strlen($raw)<=65536
        ? json_decode($raw,true)
        : null;

    if(!is_array($data)){
        http_response_code(503);
        echo '{"error":"monitor unavailable"}';
        exit;
    }

    $size=@filesize(
        getenv('KURENAI_DB') ?: '/var/lib/kurenai/site.sqlite'
    );

    if($size!==false){
        $data['db_bytes']=$size;
    }

    echo json_encode(
        $data,
        JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR
    );

    exit;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

/* 最高管理者の内部IDだけ許可 */

if(($_SESSION['uid']??null)!==0){
    http_response_code(404);
    exit('Not Found');
}

$q=$db->query("SELECT id,nickname FROM users WHERE id=0 AND public_id=0 AND role='admin'");
$admin=$q->fetch(PDO::FETCH_ASSOC);

if(!$admin){
    http_response_code(404);
    exit('Not Found');
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$panel=$_GET['panel']??'';
$notice=$_SESSION['moderation_notice']??'';
$error=$_SESSION['moderation_error']??'';
unset($_SESSION['moderation_notice'],$_SESSION['moderation_error']);
require_once __DIR__.'/../app/admin-ip-panel.php';
adminIpPost($db);
session_write_close();
require_once __DIR__."/../app/templates/admin-icons.php";

$totalUsers=(int)$db->query(
    'SELECT COUNT(*) FROM users'
)->fetchColumn();

$totalRooms=(int)$db->query(
    'SELECT COUNT(*) FROM rooms WHERE official=0'
)->fetchColumn();

$q=$db->prepare(
    'SELECT COUNT(DISTINCT uid) FROM room_members
     WHERE touched>=?'
);
$q->execute([time()-300]);
$activeUsers=(int)$q->fetchColumn();

/* VOICE_ADMIN_PAGES_V2 */
require_once __DIR__.'/../app/ip-security.php';
function vapPage(string $key,int $count): array {
    $last=max(1,(int)ceil($count/6));
    $raw=filter_var($_GET[$key]??1,FILTER_VALIDATE_INT);
    return [max(1,min($last,$raw===false?1:$raw)),$last];
}
function vapNav(string $key,string $panel,int $page,int $last,int $count): void {
    $params=[];
    foreach(['q','accounts_page','rooms_page','reports_page'] as $k){
        if(isset($_GET[$k])&&is_string($_GET[$k])&&strlen($_GET[$k])<=120)$params[$k]=$_GET[$k];
    }
    $params['panel']=$panel;
    $link=static function(int $n)use($params,$key,$panel):string{
        return '/admin.php?'.http_build_query(array_replace($params,[$key=>$n])).'#'.$panel;
    };
    echo '<p>'.($count?($page-1)*6+1:0).'〜'.min($count,$page*6).' / '.$count.'件</p>';
    if($last<=1)return;
    echo '<nav class="vap-pages" aria-label="ページ切り替え">';
    if($page>1)echo '<a href="'.e($link($page-1)).'">前へ</a>';
    $nums=array_unique(array_merge([1],range(max(1,$page-2),min($last,$page+2)),[$last]));$prev=0;
    foreach($nums as $n){
        if($prev&&$n>$prev+1)echo '<span>…</span>';
        echo '<a '.($n===$page?'aria-current="page" ':'').'href="'.e($link($n)).'">'.$n.'</a>';$prev=$n;
    }
    if($page<$last)echo '<a href="'.e($link($page+1)).'">次へ</a>';
    echo '</nav>';
}
$search=is_string($_GET['q']??null)?substr($_GET['q'],0,120):'';
$where=" WHERE instr(nickname,?)>0 OR printf('%06d',public_id)=?";
$q=$db->prepare('SELECT COUNT(*) FROM users'.$where);$q->execute([$search,$search]);$accountCount=(int)$q->fetchColumn();
[$accountPage,$accountLast]=vapPage('accounts_page',$accountCount);
$q=$db->prepare('SELECT id,public_id,nickname,created,role,bio,status_message,name_color,presence FROM users'.$where.' ORDER BY public_id,id LIMIT 6 OFFSET '.(($accountPage-1)*6));
$q->execute([$search,$search]);$users=$q->fetchAll(PDO::FETCH_ASSOC);
[$roomPage,$roomLast]=vapPage('rooms_page',$totalRooms);
$rooms=$db->query('SELECT id,name,capacity,join_password_hash IS NOT NULL AS locked FROM rooms WHERE official=0 ORDER BY id DESC LIMIT 6 OFFSET '.(($roomPage-1)*6))->fetchAll(PDO::FETCH_ASSOC);
function vapIp(PDO $db,int $uid): ?array {
    try {
        $q=$db->prepare('SELECT ip,ts FROM ve_observations WHERE uid=? AND ip IS NOT NULL AND ts>=? ORDER BY ts DESC,id DESC LIMIT 1');
        $q->execute([$uid,time()-90*86400]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if($r&&($ip=normalizePublicIp((string)$r['ip']))!==null)return ['ip'=>$ip,'ts'=>(int)$r['ts']];
    }catch(Throwable $ex){error_log('VOICE admin IP record unavailable');}
    return null;
}

date_default_timezone_set('Asia/Tokyo');
?>
<!doctype html>
<html data-voice-admin="1" lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Voice惑星 ADMIN</title>
<link rel="stylesheet" href="/assets/style.css">
<link rel="stylesheet" href="/assets/rooms.css">
<link rel="stylesheet" href="/assets/admin.css?v=300">
<link rel="stylesheet" href="/assets/voice-admin-pages.css?v=2">
<script src="/assets/space.js?v=1" defer></script>
<link rel="stylesheet" href="/assets/admin-system.css?v=301">
<script defer src="/assets/admin-system.js?v=1"></script>
</head>
<body>

<?php require __DIR__.'/../app/templates/header.php'; ?>

<main class="admin-panel">

<h1>ADMINISTRATION</h1>
<?php if(isset($GLOBALS["ve_notice"])) require __DIR__."/../app/templates/voice-evidence-panel.php"; ?>
<?php if($vmNotice!==""): ?><p><?=e($vmNotice)?></p><?php endif; ?>
<?php if($notice): ?>
<p class="save-result"><?=e($notice)?></p>
<?php endif; ?>
<?php if($error): ?>
<p class="error"><?=e($error)?></p>
<?php endif; ?>


<p class="admin-identity">
    <?=e($admin['nickname'])?>
    / 000000
</p>

<div class="admin-stats">

    <section>
        <small>登録アカウント</small>
        <strong><?=$totalUsers?></strong>
    </section>

    <section>
        <small>登録済みの部屋</small>
        <strong><?=$totalRooms?></strong>
    </section>

    <section>
        <small>入室中の利用者</small>
        <strong><?=$activeUsers?></strong>
    </section>

</div>

<details id="accounts" <?=($panel==="accounts" || $search!=="")?"open":""?>><summary><?=adminFeatureIcon('アカウント管理')?> アカウント管理</summary>

    <form method="get" action="/admin.php#accounts">
        <input type="hidden" name="panel" value="accounts">
        <input name="q"
            value="<?=e($search)?>"
            placeholder="識別番号・ニックネーム検索">
        <button>検索</button>
    </form>

    <?php foreach($users as $u): ?>
    <div class="admin-item">
        <span class="admin-code">
            <?=sprintf('%06d',(int)$u['public_id'])?>
        </span>
        <span><?=e($u['nickname'])?></span>
        <small><?=date('Y/m/d H:i',(int)$u['created'])?></small>
<details class="vap-profile"><summary>詳細情報</summary>
<img class="vap-avatar" src="/avatar.php?id=<?=(int)$u['id']?>" alt="プロフィール画像" loading="lazy">
<dl>
<dt>自己紹介</dt><dd><?=nl2br(e($u['bio']!==''?$u['bio']:'未設定'))?></dd>
<dt>ステータスメッセージ</dt><dd><?=nl2br(e($u['status_message']!==''?$u['status_message']:'未設定'))?></dd>
<dt>名前の色</dt><dd><?=e($u['name_color'])?></dd>
<dt>設定された状態</dt><dd><?=e($u['presence'])?></dd>
<?php $vapRecord=vapIp($db,(int)$u['id']); ?>
<dt>最終確認IP（証拠記録）</dt><dd><?=e($vapRecord['ip']??'未確認')?></dd>
<dt>確認日時</dt><dd><?= $vapRecord?e(date('Y/m/d H:i',$vapRecord['ts'])):'未確認' ?></dd>
</dl></details>
<?php if((int)$u['id']>0 && (int)$u['public_id']>0 && $u['role']==='user'): ?>
<details class="delete-control">
<summary>強制削除</summary>
<form method="post" action="/admin-moderation.php">
<input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="delete_user">
<input type="hidden" name="target_id" value="<?=(int)$u['id']?>">
<p class="error">アカウント・投稿・所有部屋を削除します。</p>
<label>対象の識別番号
<input name="confirm_id" pattern="[0-9]{6}" maxlength="6" required>
</label>
<button class="admin-danger">強制削除</button>
</form>
</details>
<?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php vapNav('accounts_page','accounts',$accountPage,$accountLast,$accountCount); ?>

</details>

<details id="rooms" <?=($panel==='rooms')?'open':''?>>
    <summary><?=adminFeatureIcon('チャット部屋管理')?> チャット部屋管理</summary>

    <?php foreach($rooms as $r): ?>
    <div class="admin-item">
        <a href="/rooms.php?room=<?=(int)$r['id']?>">
            <?php if($r['locked']): ?>🔒<?php endif; ?>
            <?=e($r['name'])?>
        </a>
        <small>定員：<?=(int)$r['capacity']?>人</small>
    </div>
    <?php endforeach; ?>
    <?php vapNav('rooms_page','rooms',$roomPage,$roomLast,$totalRooms); ?>

</details>

<?php foreach([
    'BAN・アクセス制御',
    'VPN・Proxy・Tor監視',

    'セキュリティログ',
    'システム監視',
    'メンテナンス',
    '管理者認証設定'
] as $label): ?>

<details <?=($label==="BAN・アクセス制御" && $panel==="ip")?"open":""?>><summary><?=adminFeatureIcon($label)?> <?=e($label)?></summary>
    <?php if($label==='BAN・アクセス制御'): ?>
<?php /* VOICE_WAF_STATUS_V1 */ $voiceWafView="ban"; require __DIR__."/../app/templates/admin-waf-status.php"; unset($voiceWafView); ?>

<div id="ip">
    <?php
    try {
        adminIpPanel();
    } catch (PDOException $error) {
        error_log('VOICE adminIpPanel unavailable');
        echo '<p>IPリストを表示できません。</p>';
    }
    ?>
</div>

<?php elseif($label==='セキュリティログ'): ?>
<?php /* VOICE_ANTI_ABUSE_V1 */ require __DIR__."/../app/templates/admin-anti-abuse.php"; ?>

<?php require __DIR__.'/../app/templates/admin-monitor.php'; ?>

<?php foreach($db->query('SELECT * FROM admin_audit ORDER BY id DESC LIMIT 100') as $log): ?>
<article class="admin-log">
<p><?=date('Y/m/d H:i:s',(int)$log['created'])?></p>
<p class="admin-code"><?=e($log['action'])?></p>
<p>対象：<?=e($log['public_code'])?></p>
<p><?=e($log['reason'])?></p>
</article>
<?php endforeach; ?>

<?php
    try {
        adminIpLogs();
    } catch (PDOException $error) {
        error_log('VOICE adminIpLogs unavailable');
        echo '<p>IP操作ログを表示できません。</p>';
    }
    ?>

<?php elseif($label==='VPN・Proxy・Tor監視'): ?>

<?php require __DIR__.'/../app/templates/admin-intel.php'; ?>

<?php elseif($label==='システム監視'): ?>

<?php require __DIR__.'/../app/templates/admin-system.php'; ?>

<?php elseif($label==='メンテナンス'): ?>

<?php require __DIR__.'/../app/templates/admin-maintenance.php'; ?>

<?php elseif($label==='管理者認証設定'): ?>
<p>二段階認証：有効</p>
<?php else: ?>
<p class="admin-disabled">未実装</p>
<?php endif; ?>
</details>

<?php endforeach; ?>

<?php require __DIR__.'/../app/templates/admin-reports.php'; ?>
</main>

<?php require __DIR__.'/../app/templates/footer.php'; ?>

</body>
</html>
