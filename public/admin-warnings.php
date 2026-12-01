<?php
require __DIR__.'/../app/bootstrap.php';
require_once __DIR__.'/../app/admin-totp.php';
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
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

$uid=$_SESSION['uid']??null;

if(!is_int($uid)){
    http_response_code(404);
    exit;
}

$q=$db->prepare("SELECT 1 FROM users
    WHERE id=? AND public_id=0 AND role='admin'");
$q->execute([$uid]);

if(!$q->fetchColumn()){
    http_response_code(404);
    exit;
}

adminTotpGuard($db);
vwInit($db);

$_SESSION['csrf']??=bin2hex(random_bytes(32));

$error='';
$notice=$_SESSION['vw_notice']??'';
unset($_SESSION['vw_notice']);

$report=filter_var(
    $_POST['report_id']??$_GET['report']??0,
    FILTER_VALIDATE_INT
) ?: 0;

$target=null;
$transaction=false;

try {
    if($_SERVER['REQUEST_METHOD']==='POST'){
        vwCsrf();

        $action=$_POST['action']??'';

        $db->exec('BEGIN IMMEDIATE');
        $transaction=true;

        if($action==='issue'){
            $target=vwReportTarget($db,$report);

            $level=filter_var(
                $_POST['severity']??'',
                FILTER_VALIDATE_INT
            );

            $reason=$_POST['reason']??'';

            if(!$level || $level<1 || $level>3
                || !is_string($reason)
                || trim($reason)===''
                || !mb_check_encoding($reason,'UTF-8')
                || mb_strlen($reason)>1000){
                throw new DomainException('入力内容を確認してください。');
            }

            $q=$db->prepare("SELECT 1 FROM user_warnings
                WHERE report_id=? AND revoked_at IS NULL");
            $q->execute([$report]);

            if($q->fetchColumn()){
                throw new DomainException('この通報には発行済みです。');
            }

            $q=$db->prepare("INSERT INTO user_warnings
                (target_uid,admin_uid,report_id,severity,reason,created_at)
                VALUES(?,?,?,?,?,?)");

            $q->execute([
                (int)$target['id'],$uid,$report,
                $level,trim($reason),time()
            ]);

            // 既存の音声接続を失効対象にする。
            $q=$db->prepare("UPDATE voice_rtc_members
                SET touched=0 WHERE uid=?");
            $q->execute([(int)$target['id']]);

            $_SESSION['vw_notice']='警告を発行しました。';

        }elseif($action==='revoke'){
            $id=filter_var(
                $_POST['warning_id']??'',
                FILTER_VALIDATE_INT
            );

            if(!$id){
                throw new DomainException('無効な警告番号です。');
            }

            $q=$db->prepare("UPDATE user_warnings
                SET revoked_at=?,revoked_by=?
                WHERE id=? AND revoked_at IS NULL");

            $q->execute([time(),$uid,$id]);

            if($q->rowCount()!==1){
                throw new DomainException('取消対象がありません。');
            }

            $_SESSION['vw_notice']='警告を取り消しました。';

        }else{
            throw new DomainException('無効な操作です。');
        }

        $db->exec('COMMIT');
        $transaction=false;

        header('Location: /admin-warnings.php?report='.$report,true,303);
        exit;
    }

    if($report>0){
        $target=vwReportTarget($db,$report);
    }

}catch(Throwable $ex){
    if($transaction) $db->exec('ROLLBACK');

    if($ex instanceof DomainException){
        $error=$ex->getMessage();
    }else{
        error_log('VOICE WARNING operation failed');
        $error='警告処理に失敗しました。';
    }
}

$recommended=1;

if($target){
    $q=$db->prepare("SELECT COUNT(*) FROM user_warnings
        WHERE target_uid=? AND revoked_at IS NULL");
    $q->execute([(int)$target['id']]);

    $recommended=min(3,1+(int)$q->fetchColumn());
}

$selectedLevel=filter_var(
    $_GET['severity']??'',
    FILTER_VALIDATE_INT
);

if(in_array($selectedLevel,[1,2,3],true)){
    $recommended=$selectedLevel;
}

$page=max(1,min(100000,(int)($_GET['page']??1)));
$offset=($page-1)*50;

$rows=$db->query("SELECT w.*,u.nickname,u.public_id
    FROM user_warnings w
    LEFT JOIN users u ON u.id=w.target_uid
    ORDER BY w.id DESC LIMIT 51 OFFSET ".$offset)
    ->fetchAll(PDO::FETCH_ASSOC);

$hasNext=count($rows)>50;
$rows=array_slice($rows,0,50);
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>警告管理 | Voice惑星</title>
<link rel="stylesheet" href="/assets/voice-warnings.css?v=1">
</head>
<body class="vw-admin">
<main>
<a href="/admin.php?panel=reports#reports">通報管理へ戻る</a>
<h1>警告管理 / ADMIN</h1>

<?php if($error!==''): ?>
<p class="vw-error"><?=e($error)?></p>
<?php endif; ?>

<?php if($notice!==''): ?>
<p><?=e($notice)?></p>
<?php endif; ?>

<?php if($target): ?>
<section class="vw-card">
<h2>警告発行</h2>
<p>対象：<?=e($target['nickname'])?></p>
<p>識別番号：<?=sprintf('%06d',(int)$target['public_id'])?></p>
<p>通報番号：<?=$report?></p>
<p>推奨段階：<?=e(vwTitle($recommended))?></p>

<form method="post">
<input type="hidden" name="csrf"
value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="issue">
<input type="hidden" name="report_id" value="<?=$report?>">

<?php for($i=1;$i<=3;$i++): ?>
<label class="vw-choice vw-level-<?=$i?>">
<input type="radio" name="severity" value="<?=$i?>"
<?=$recommended===$i?'checked':''?> required>
LEVEL 0<?=$i?> — <?=e(vwTitle($i))?>
</label>
<?php endfor; ?>

<label>警告理由
<textarea name="reason" maxlength="1000" rows="6"
required placeholder="利用者に表示する警告理由"></textarea>
</label>

<label>
<input type="checkbox" required>
対象者と警告内容を確認しました。
</label>

<button type="submit">警告を発行する</button>
</form>
</section>
<?php endif; ?>

<h2>警告履歴</h2>

<?php foreach($rows as $w): ?>
<article class="vw-card vw-level-<?=(int)$w['severity']?>">
<h3 class="vw-colored">
WARN-<?=sprintf('%06d',(int)$w['id'])?>
— <?=e(vwTitle((int)$w['severity']))?>
</h3>

<p>対象：<?=e($w['nickname']??'削除済み利用者')?></p>
<p>発行：<?=e(vwDate((int)$w['created_at']))?></p>
<p>通報番号：<?=(int)$w['report_id']?></p>
<p><?=nl2br(e($w['reason']))?></p>

<?php if($w['revoked_at']!==null): ?>
<p>取消済み：<?=e(vwDate((int)$w['revoked_at']))?></p>
<?php elseif($w['acknowledged_at']!==null): ?>
<p>確認済み：<?=e(vwDate((int)$w['acknowledged_at']))?></p>
<?php else: ?>
<p class="vw-colored">未確認</p>
<?php endif; ?>

<?php if($w['revoked_at']===null): ?>
<form method="post">
<input type="hidden" name="csrf"
value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="revoke">
<input type="hidden" name="warning_id"
value="<?=(int)$w['id']?>">
<button>警告を取り消す</button>
</form>
<?php endif; ?>
</article>
<?php endforeach; ?>

<?php if($page>1): ?>
<a href="?page=<?=$page-1?>">前のページ</a>
<?php endif; ?>

<?php if($hasNext): ?>
<a href="?page=<?=$page+1?>">次のページ</a>
<?php endif; ?>

</main>
</body>
</html>
