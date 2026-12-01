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

$uid=$_SESSION['uid']??null;

if(!is_int($uid)){
    http_response_code(404);
    exit('Not Found');
}

$q=$db->prepare(
    "SELECT id FROM users
     WHERE id=? AND public_id=0 AND role='admin'"
);

$q->execute([$uid]);

if($q->fetchColumn()===false){
    http_response_code(404);
    exit('Not Found');
}

adminTotpGuard($db);

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

date_default_timezone_set('Asia/Tokyo');

$error='';
$notice=$_SESSION['moderation_notice']??'';
unset($_SESSION['moderation_notice']);

function audit(
    PDO $db,int $admin,string $action,
    int $subject,string $code,string $reason
): void {

    $q=$db->prepare(
        'INSERT INTO admin_audit
         (admin_id,action,subject_id,public_code,reason,created)
         VALUES(?,?,?,?,?,?)'
    );

    $q->execute([
        $admin,$action,$subject,$code,$reason,time()
    ]);
}

if($_SERVER['REQUEST_METHOD']==='POST'){

    $csrf=$_POST['csrf']??'';

    if(!is_string($csrf)
        || !hash_equals($_SESSION['csrf'],$csrf)){
        http_response_code(403);
        exit;
    }

    $action=$_POST['action']??'';
    $transaction=false;

    try {

        if($action==='delete_user'){

            $target=filter_var(
                $_POST['target_id']??'',
                FILTER_VALIDATE_INT
            );

            $confirm=$_POST['confirm_id']??'';
            $reason="管理者による強制削除";

            if($target===false || $target<=0 || $target===$uid){
                throw new DomainException(
                    '削除できないアカウントです。'
                );
            }

            if(!is_string($confirm)
                || !preg_match('/^[0-9]{6}$/D',$confirm)){
                throw new DomainException(
                    '識別番号を確認してください。'
                );
            }


            $db->exec('BEGIN IMMEDIATE');
            $transaction=true;

            $q=$db->prepare(
                "SELECT id,public_id FROM users
                 WHERE id=? AND id<>0
                 AND public_id>0 AND role='user'"
            );

            $q->execute([$target]);
            $account=$q->fetch(PDO::FETCH_ASSOC);

            if(!$account
                || sprintf('%06d',(int)$account['public_id'])!==$confirm){
                throw new DomainException(
                    '削除対象が一致しません。'
                );
            }

            /* 未確認のテーブルが存在する場合は中止 */

            $known=[
                'users','attempts','messages',
                'rooms','room_members','room_messages',
                'room_join_attempts','room_invites',
                'reports','admin_totp','admin_audit', 've_devices','ve_observations','ve_posts','ve_evidence','ve_audit', 'room_restrictions','voice_rtc_rooms','voice_rtc_members','voice_rtc_restrictions','user_warnings'];

            $tables=$db->query(
                "SELECT name FROM sqlite_master
                 WHERE type='table'
                 AND name NOT LIKE 'sqlite_%'"
            )->fetchAll(PDO::FETCH_COLUMN);

            if(array_diff($tables,$known)){
                throw new DomainException(
                    '未確認のデータ構造があるため削除を中止しました。'
                );
            }

            /* 招待機能が存在する場合 */

            if(in_array('room_invites',$tables,true)){
                $q=$db->prepare(
                    'DELETE FROM room_invites
                     WHERE sender_id=? OR recipient_id=?'
                );
                $q->execute([$target,$target]);
            }

            /* Retain RTC leases until the reconciliation worker disconnects them. */
            if(in_array('voice_rtc_members',$tables,true)){
                $q=$db->prepare('UPDATE voice_rtc_members SET touched=0 WHERE uid=? OR room_id IN (SELECT id FROM rooms WHERE owner=?)');
                $q->execute([$target,$target]);
            }

            if(in_array('user_warnings',$tables,true)){
                $q=$db->prepare(
                    'DELETE FROM user_warnings WHERE target_uid=?'
                );
                $q->execute([$target]);
            }

            /* 所有する部屋と投稿を削除 */

            foreach([
                'DELETE FROM rooms WHERE owner=?',
                'DELETE FROM room_messages WHERE uid=?',
                'DELETE FROM room_members WHERE uid=?',
                'DELETE FROM room_join_attempts WHERE uid=?',
                'DELETE FROM messages WHERE uid=?'
            ] as $sql){

                $q=$db->prepare($sql);
                $q->execute([$target]);
            }

            $q=$db->prepare(
                "DELETE FROM users
                 WHERE id=? AND public_id>0 AND role='user'"
            );

            $q->execute([$target]);

            if($q->rowCount()!==1){
                throw new RuntimeException('Delete failed');
            }

            audit(
                $db,$uid,'ACCOUNT_DELETE',
                $target,$confirm,trim($reason)
            );

            $db->exec('COMMIT');
            $transaction=false;

            /* アイコン画像を削除 */

            $avatar='/var/lib/kurenai/avatars/'
                .$target.'.webp';

            $message='アカウントを強制削除しました。';

            if(is_file($avatar) && !unlink($avatar)){
                $message.=' アイコン画像は別途削除が必要です。';
                error_log('Avatar deletion failed: '.$target);
            }

            $_SESSION['moderation_notice']=$message;

        }elseif($action==='resolve_report'){

            $id=filter_var(
                $_POST['report_id']??'',
                FILTER_VALIDATE_INT
            );

            if($id===false || $id<=0){
                throw new DomainException('無効な通報です。');
            }

            $db->exec('BEGIN IMMEDIATE');
            $transaction=true;

            $q=$db->prepare(
                "UPDATE reports SET status='resolved'
                 WHERE id=? AND status='pending'"
            );

            $q->execute([$id]);

            if($q->rowCount()!==1){
                throw new DomainException(
                    '対応可能な通報が見つかりません。'
                );
            }

            audit(
                $db,$uid,'REPORT_RESOLVED',
                $id,'','通報対応完了'
            );

            $db->exec('COMMIT');
            $transaction=false;

            $_SESSION['moderation_notice']='対応済みにしました。';

        }else{
            throw new DomainException('無効な操作です。');
        }

        header('Location: /admin.php?panel='.($action==='resolve_report'?'reports#reports':'accounts#accounts'),true,303);
        exit;

    }catch(Throwable $ex){

        if($transaction){
            $db->exec('ROLLBACK');
        }

        if($ex instanceof DomainException){
            $error=$ex->getMessage();
        }else{
            error_log($ex->getMessage());
            $error='処理に失敗しました。';
        }
    }
}

if($error!==''){
    $_SESSION['moderation_error']=$error;
}
header('Location: /admin.php?panel='.(
    ($action??'')==='resolve_report'
    ? 'reports#reports'
    : 'accounts#accounts'
),true,303);
exit;