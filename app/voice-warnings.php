<?php

function vwInit(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS user_warnings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        target_uid INTEGER NOT NULL,
        admin_uid INTEGER NOT NULL,
        report_id INTEGER NOT NULL,
        severity INTEGER NOT NULL CHECK(severity BETWEEN 1 AND 3),
        reason TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        acknowledged_at INTEGER,
        revoked_at INTEGER,
        revoked_by INTEGER
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS vw_target
        ON user_warnings(target_uid,acknowledged_at,revoked_at)");

    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS vw_report_active
        ON user_warnings(report_id) WHERE revoked_at IS NULL");
}

function vwPending(PDO $db, int $uid): ?array {
    vwInit($db);

    $q=$db->prepare("SELECT w.* FROM user_warnings w
        JOIN users u ON u.id=w.target_uid
        WHERE w.target_uid=? AND u.role='user'
        AND w.acknowledged_at IS NULL
        AND w.revoked_at IS NULL
        ORDER BY severity DESC,id ASC LIMIT 1");

    $q->execute([$uid]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function vwGuard(PDO $db): void {
    $uid=$_SESSION['uid']??null;

    if(!is_int($uid)) return;

    if(basename($_SERVER['SCRIPT_NAME']??'')==='index.php'
        && ($_SERVER['REQUEST_METHOD']??'')==='POST'
        && ($_POST['action']??'')==='logout') return;

    if(!vwPending($db,$uid)) return;

    header('Cache-Control: private, no-store');
    header('Location: /warning.php',true,303);
    exit;
}

function vwTitle(int $level): string {
    return match($level){
        1=>'注意',
        2=>'警告',
        default=>'最終警告'
    };
}

function vwEnglish(int $level): string {
    return match($level){
        1=>'NOTICE',
        2=>'WARNING',
        default=>'FINAL WARNING'
    };
}

function vwDate(int $ts): string {
    return (new DateTimeImmutable('@'.$ts))
        ->setTimezone(new DateTimeZone('Asia/Tokyo'))
        ->format('Y/m/d H:i:s');
}

function vwCsrf(): void {
    $token=$_POST['csrf']??null;

    if(!is_string($token)
        || !is_string($_SESSION['csrf']??null)
        || !hash_equals($_SESSION['csrf'],$token)){
        http_response_code(403);
        exit('Invalid CSRF token');
    }
}

function vwReportTarget(PDO $db,int $report): array {
    $columns=$db->query("PRAGMA table_info(reports)")
        ->fetchAll(PDO::FETCH_ASSOC);

    $names=array_column($columns,'name');

    $matches=array_values(array_intersect(
        ['target_id','target_uid','target_user_id'],
        $names
    ));

    if(count($matches)!==1){
        throw new DomainException(
            '通報対象のデータ構造を確認できません。'
        );
    }

    $column=$matches[0];

    $q=$db->prepare("SELECT u.id,u.nickname,u.public_id
        FROM reports r JOIN users u ON u.id=r.$column
        WHERE r.id=? AND u.role='user' AND u.public_id>0");

    $q->execute([$report]);
    $user=$q->fetch(PDO::FETCH_ASSOC);

    if(!$user){
        throw new DomainException('警告対象者が見つかりません。');
    }

    return $user;
}
