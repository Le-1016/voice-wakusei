<?php
declare(strict_types=1);

function vmDb(): PDO {
    $old=umask(0077);
    try {
        $db=new PDO('sqlite:'.(getenv('VOICE_DATA_DIR') ?: '/var/lib/kurenai').'/maintenance-control.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=3000');
        return $db;
    } finally { umask($old); }
}
function vmInit(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS control(id INTEGER PRIMARY KEY CHECK(id=1),mode TEXT NOT NULL CHECK(mode IN ('off','scheduled','emergency')),starts INTEGER NOT NULL,ends INTEGER NOT NULL,message TEXT NOT NULL,updated INTEGER NOT NULL);
    INSERT OR IGNORE INTO control VALUES(1,'off',0,0,'',0);
    CREATE TABLE IF NOT EXISTS control_log(id INTEGER PRIMARY KEY AUTOINCREMENT,ts INTEGER NOT NULL,actor TEXT NOT NULL,mode TEXT NOT NULL,starts INTEGER NOT NULL,ends INTEGER NOT NULL,message TEXT NOT NULL);");
}
function vmState(): array {
    $r=vmDb()->query('SELECT * FROM control WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if(!$r) throw new RuntimeException('maintenance state missing');
    return $r;
}
function vmActive(array $r): bool {
    $now=time();
    return $r['mode']==='emergency' || ($r['mode']==='scheduled' && (int)$r['starts']<=$now && $now<(int)$r['ends']);
}
function vmSave(string $mode,int $start,int $end,string $message,string $actor): void {
    $db=vmDb();
    $db->beginTransaction();
    try {
        $q=$db->prepare('UPDATE control SET mode=?,starts=?,ends=?,message=?,updated=? WHERE id=1');
        $q->execute([$mode,$start,$end,$message,time()]);
        $q=$db->prepare('INSERT INTO control_log(ts,actor,mode,starts,ends,message) VALUES(?,?,?,?,?,?)');
        $q->execute([time(),$actor,$mode,$start,$end,$message]);
        $db->commit();
    } catch(Throwable $ex) { if($db->inTransaction()) $db->rollBack(); throw $ex; }
}
function vmAdmin(PDO $db): bool {
    $uid=$_SESSION['uid']??null;
    if(!is_int($uid)) return false;
    $q=$db->prepare("SELECT 1 FROM users WHERE id=? AND public_id=0 AND role='admin'");
    $q->execute([$uid]);
    return $q->fetchColumn()!==false;
}
function vmDate(int $ts,string $format='Y/m/d H:i'): string {
    return $ts>0 ? (new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format($format) : '';
}
function vmParseTime(mixed $v): int {
    if(!is_string($v)) throw new DomainException('日時を入力してください。');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$v,new DateTimeZone('Asia/Tokyo'));
    if(!$d || $d->format('Y-m-d\TH:i')!==$v) throw new DomainException('日時が正しくありません。');
    return $d->getTimestamp();
}
// 呼び出し位置は既存の adminTotpGuard の直後。
function vmHandleAdmin(PDO $db): void {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST' || ($_POST['action']??null)!=='voice_maintenance_save') return;
    if(!vmAdmin($db)){ http_response_code(404); exit; }
    $token=$_POST['csrf']??null;
    if(!is_string($token) || !is_string($_SESSION['csrf']??null) || !hash_equals($_SESSION['csrf'],$token)){ http_response_code(403); exit; }
    try {
        $mode=$_POST['mode']??null;
        if(!in_array($mode,['off','scheduled','emergency'],true)) throw new DomainException('種別が正しくありません。');
        $msg=$_POST['message']??'';
        if(!is_string($msg) || strlen($msg)>3000) throw new DomainException('案内文が長すぎます。');
        $start=0; $end=0;
        if($mode==='scheduled'){
            $start=vmParseTime($_POST['starts']??null);
            $end=vmParseTime($_POST['ends']??null);
            if($end<=max(time(),$start)) throw new DomainException('終了時刻は開始時刻・現在時刻より後にしてください。');
        } elseif($mode==='emergency') { $start=time(); }
        $otp=$_POST['otp']??null;
        if(!is_string($otp) || !preg_match('/^[0-9]{6}$/D',$otp) || !is_string(adminTotpVerify($db,(int)$_SESSION['uid'],$otp))) throw new DomainException('管理者認証に失敗しました。');
        vmSave($mode,$start,$end,trim($msg),'admin:'.(int)$_SESSION['uid']);
        $_SESSION['vm_notice']='メンテナンス設定を保存しました。';
    } catch(Throwable $ex) {
        if(!($ex instanceof DomainException)) error_log($ex->getMessage());
        $_SESSION['vm_notice']=$ex instanceof DomainException ? $ex->getMessage() : '設定の保存に失敗しました。';
    }
    header('Location: /admin.php?panel=maintenance#voice-maintenance-control',true,303); exit;
}
function vmGuard(PDO $db): void {
    // 既存の二段階認証ガードを通過した管理者だけバイパス。
    if(vmAdmin($db)) return;
    try { $r=vmState(); } catch(Throwable $ex) {
        error_log($ex->getMessage());
        $r=['mode'=>'emergency','starts'=>0,'ends'=>0,'message'=>'現在システムを確認しています。'];
    }
    if(!vmActive($r)) return;
    // 管理者の再ログインに必要な未認証画面・000000のログインPOSTだけを許可。
    if(basename($_SERVER['SCRIPT_NAME']??'')==='index.php' && !isset($_SESSION['uid'])){
        $method=$_SERVER['REQUEST_METHOD']??'';
        if($method==='GET' && ($_GET['p']??null)==='login' && ($_GET['maintenance_login']??null)==='1') return;
        if($method==='POST' && ($_POST['action']??null)==='login' && ($_POST['id']??null)==='000000') return;
    }
    http_response_code(503);
    header('Cache-Control: no-store, private');
    header('Retry-After: 300');
    header('Content-Type: text/html; charset=UTF-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'");
    $emergency=$r['mode']==='emergency';
    $title=$emergency?'緊急メンテナンス中':'定期メンテナンス中';
    $message=$r['message']!==''?$r['message']:($emergency?'緊急対応のため、サービスを一時停止しています。':'現在、サービスの保守作業を実施しています。');
    ?>
<!doctype html><html lang="ja"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=e($title)?> | Voice惑星</title><link rel="stylesheet" href="/assets/voice-maintenance-screen.css?v=1"></head>
<body><main class="vm-screen"><header><span>VOICE PLANET / SYSTEM STATUS</span><span>HTTP 503</span></header><div class="vm-content"><svg aria-hidden="true" width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="M12 8v5m0 3h.01"/></svg><p class="vm-kind"><?=$emergency?'EMERGENCY MAINTENANCE':'SCHEDULED MAINTENANCE'?></p><h1><?=e($title)?></h1><p class="vm-message"><?=nl2br(e($message))?></p><dl><dt>STATUS</dt><dd>SERVICE TEMPORARILY OFFLINE</dd><dt>復旧予定 / ETA</dt><dd><?=$emergency?'未定':e(vmDate((int)$r['ends']).' JST')?></dd></dl><p class="vm-note">ご不便をおかけしております。復旧後に再度アクセスしてください。</p><a href="/">再読み込み</a> <a href="/?p=login&amp;maintenance_login=1">管理者ログイン</a></div><footer>VOICE PLANET &mdash; MAINTENANCE SYSTEM</footer></main></body></html>
    <?php
    exit;
}
if(PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    vmInit(vmDb());
    switch($argv[1]??'init'){
        case 'init': echo "Maintenance DB ready\n"; break;
        case 'off': vmSave('off',0,0,'','local-cli'); echo "Maintenance OFF\n"; break;
        case 'status': echo json_encode(vmState(),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n"; break;
        default: exit(1);
    }
}
