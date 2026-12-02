<?php

function adminIpStore(): PDO {
    $data=getenv('VOICE_DATA_DIR') ?: '/var/lib/kurenai';
    $old=umask(0077);

    try {
        $db=new PDO(
            'sqlite:'.$data.'/access.sqlite',
            null,null,
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
        );

        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ip_bans (
    ip TEXT PRIMARY KEY NOT NULL,
    reason TEXT NOT NULL,
    admin_id INTEGER NOT NULL,
    created INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS ip_security_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL,
    ip TEXT NOT NULL,
    action TEXT NOT NULL,
    reason TEXT NOT NULL,
    created INTEGER NOT NULL
);
SQL);
        return $db;

    } finally {
        umask($old);
    }
}

function adminNormalizeIp(string $ip): ?string {

    $ip=trim($ip);

    if(!filter_var($ip,FILTER_VALIDATE_IP)){
        return null;
    }

    $bin=inet_pton($ip);

    if(strlen($bin)===16
        && substr($bin,0,12)===str_repeat("\0",10)."\xff\xff"){
        $bin=substr($bin,12);
    }

    $ip=inet_ntop($bin);

    if(!filter_var(
        $ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE
    )){
        return null;
    }

    if(strlen($bin)===4){
        $a=ord($bin[0]);
        $b=ord($bin[1]);

        if($a>=224 || ($a===100 && $b>=64 && $b<=127)){
            return null;
        }
    }

    if(strlen($bin)===16 && ord($bin[0])===255){
        return null;
    }

    return $ip;
}

function adminIpPost(PDO $db): void {

    $action=$_POST['action']??'';

    if($_SERVER['REQUEST_METHOD']!=='POST'
        || !in_array($action,['ban_ip','unban_ip'],true)){
        return;
    }

    $uid=(int)$_SESSION['uid'];

    $q=$db->prepare(
        "SELECT id FROM users
         WHERE id=? AND public_id=0 AND role='admin'"
    );

    $q->execute([$uid]);

    if($q->fetchColumn()===false){
        http_response_code(404);
        exit;
    }

    adminTotpGuard($db);

    $csrf=$_POST['csrf']??'';

    if(!is_string($csrf)
        || !hash_equals($_SESSION['csrf'],$csrf)){
        http_response_code(403);
        exit;
    }

    try {

        $raw=$_POST['ip']??'';
        $reason=$_POST['reason']??'';
        $otp=$_POST['otp']??'';

        $ip=is_string($raw)
            ? adminNormalizeIp($raw) : null;

        if($ip===null){
            throw new DomainException('公開IPを入力してください。');
        }

        if($action==='ban_ip'
            && $ip===adminNormalizeIp($_SERVER['REMOTE_ADDR']??'')){
            throw new DomainException('現在の接続元IPは登録できません。');
        }

        if(!is_string($reason)
            || trim($reason)===''
            || strlen($reason)>1000){
            throw new DomainException('理由を入力してください。');
        }

        if(!is_string($otp)
            || !preg_match('/^[0-9]{6}$/D',$otp)
            || adminTotpVerify($db,$uid,$otp)===null){
            throw new DomainException('管理者認証に失敗しました。');
        }

        $security=adminIpStore();
        $security->beginTransaction();

        try {

            if($action==='ban_ip'){

                $q=$security->prepare(
                    'INSERT OR IGNORE INTO ip_bans
                     (ip,reason,admin_id,created)
                     VALUES(?,?,?,?)'
                );

                $q->execute([$ip,trim($reason),$uid,time()]);

            }else{

                $q=$security->prepare(
                    'DELETE FROM ip_bans WHERE ip=?'
                );

                $q->execute([$ip]);
            }

            if($q->rowCount()!==1){
                throw new DomainException(
                    '登録済み、または対象が存在しません。'
                );
            }

            $q=$security->prepare(
                'INSERT INTO ip_security_logs
                 (admin_id,ip,action,reason,created)
                 VALUES(?,?,?,?,?)'
            );

            $q->execute([
                $uid,$ip,$action,trim($reason),time()
            ]);

            $security->commit();

        }catch(Throwable $ex){
            $security->rollBack();
            throw $ex;
        }

        $_SESSION['moderation_notice']=$action==='ban_ip'
            ? '永久BANリストに登録しました。'
            : 'BANを解除しました。';

    }catch(Throwable $ex){

        if($ex instanceof DomainException){
            $_SESSION['moderation_error']=$ex->getMessage();
        }else{
            error_log('VOICE IP list write failed: '.get_class($ex));
            $_SESSION['moderation_error']='処理に失敗しました。';
        }
    }

    header('Location: /admin.php?panel=ip#ip',true,303);
    exit;
}

function adminIpFields(string $action): void {
?>
<input type="hidden" name="action" value="<?=e($action)?>">
<input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>">
<label>理由
    <textarea name="reason" maxlength="300" required></textarea>
</label>
<label>管理者認証コード
    <input name="otp"
        inputmode="numeric"
        pattern="[0-9]{6}"
        maxlength="6"
        autocomplete="one-time-code" required>
</label>
<?php
}

function adminIpPanel(): void {

    $security=adminIpStore();

    $count=$security->query(
        'SELECT COUNT(*) FROM ip_bans'
    )->fetchColumn();

    $rows=$security->query(
        'SELECT * FROM ip_bans ORDER BY created DESC LIMIT 100'
    )->fetchAll(PDO::FETCH_ASSOC);

?>

<h3>IPブラックリスト（<?=(int)$count?>件）</h3>

<p class="admin-disabled">
    アクセス遮断：準備中
</p>

<form method="post" action="/admin.php">
    <label>IPアドレス
        <input name="ip" maxlength="45" required>
    </label>

    <?php adminIpFields('ban_ip'); ?>

    <button class="admin-danger">永久BAN登録</button>
</form>

<?php foreach($rows as $r): ?>

<details>
    <summary class="admin-code"><?=e($r['ip'])?></summary>

    <p>理由：<?=e($r['reason'])?></p>
    <p>日時：<?=date('Y/m/d H:i',(int)$r['created'])?></p>

    <form method="post" action="/admin.php">

        <input type="hidden" name="ip" value="<?=e($r['ip'])?>">

        <?php adminIpFields('unban_ip'); ?>

        <button>BAN解除</button>
    </form>
</details>

<?php endforeach; ?>

<?php if(!$rows): ?>
<p>登録されたIPはありません。</p>
<?php endif;
}

function adminIpLogs(): void {

    $rows=adminIpStore()->query(
        'SELECT * FROM ip_security_logs ORDER BY id DESC LIMIT 100'
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach($rows as $r):
?>
<article class="admin-log">
    <small><?=date('Y/m/d H:i:s',(int)$r['created'])?></small>
    <p><?=$r['action']==='ban_ip'?'IP永久BAN登録':'IP BAN解除'?></p>
    <p class="admin-code"><?=e($r['ip'])?></p>
    <p><?=nl2br(e($r['reason']))?></p>
</article>
<?php
    endforeach;
}
