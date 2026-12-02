<?php
declare(strict_types=1);
// First-party security identifier only. Never used as authentication.
function veKeyPath(): string {
    return (getenv('VOICE_DATA_DIR') ?: '/var/lib/kurenai').'/voice-evidence.key';
}
const VE_COOKIE='voice_device';
function veKey(): string {
    static $key=null;
    if($key!==null)return $key;
    if(is_link(veKeyPath())||!is_file(veKeyPath())||(fileperms(veKeyPath())&0077)!==0)throw new RuntimeException('Evidence key unavailable');
    $k=file_get_contents(veKeyPath());
    if($k===false||strlen($k)!==32)throw new RuntimeException('Invalid evidence key');
    return $key=$k;
}
function veDerived(string $purpose): string {return hash_hmac('sha256',$purpose,veKey(),true);}
function veSeal(array $data): string {
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
    return base64_encode($nonce.sodium_crypto_secretbox($json,$nonce,veDerived('evidence-v1')));
}
function veOpen(string $blob): array {
    $raw=base64_decode($blob,true);
    if($raw===false||strlen($raw)<40)throw new RuntimeException('Invalid evidence');
    $n=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$n,veDerived('evidence-v1'));
    if($plain===false)throw new RuntimeException('Evidence authentication failed');
    $data=json_decode($plain,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data))throw new RuntimeException('Invalid evidence data');
    return $data;
}
function veSchema(PDO $db): void {
    $required=['users'=>['id','public_id','role'],'reports'=>['id','reporter_id','reporter_code','target_id','target_code','target_name','room_id','message_id','evidence','reason','detail','created'],'room_messages'=>['id','uid','room_id','body','ts','kind']];
    foreach($required as $t=>$cols){$have=array_column($db->query('PRAGMA table_info('.$t.')')->fetchAll(PDO::FETCH_ASSOC),'name');if(array_diff($cols,$have))throw new RuntimeException('Schema mismatch: '.$t.' '.implode(',',array_diff($cols,$have)));}
}
function veInit(PDO $db): void {
    veSchema($db);
    if(!extension_loaded('sodium')||!method_exists($db,'sqliteCreateFunction'))throw new RuntimeException('Required SQLite/sodium support unavailable');
    $db->exec("CREATE TABLE IF NOT EXISTS ve_devices(uid INTEGER NOT NULL,device TEXT NOT NULL,first_seen INTEGER NOT NULL,last_seen INTEGER NOT NULL,client TEXT NOT NULL,PRIMARY KEY(uid,device));
    CREATE INDEX IF NOT EXISTS ve_device_lookup ON ve_devices(device,last_seen);
    CREATE TABLE IF NOT EXISTS ve_observations(id INTEGER PRIMARY KEY AUTOINCREMENT,uid INTEGER NOT NULL,device TEXT NOT NULL,ts INTEGER NOT NULL,client TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS ve_obs_ts ON ve_observations(ts);
    CREATE INDEX IF NOT EXISTS ve_obs_uid ON ve_observations(uid,ts);
    CREATE TABLE IF NOT EXISTS ve_posts(message_id INTEGER PRIMARY KEY,uid INTEGER NOT NULL,device TEXT NOT NULL,ts INTEGER NOT NULL);
    CREATE INDEX IF NOT EXISTS ve_posts_ts ON ve_posts(ts);
    CREATE TABLE IF NOT EXISTS ve_evidence(report_id INTEGER PRIMARY KEY,created INTEGER NOT NULL,target_uid INTEGER NOT NULL,sealed TEXT NOT NULL);
    CREATE INDEX IF NOT EXISTS ve_evidence_target ON ve_evidence(target_uid,created);
    CREATE INDEX IF NOT EXISTS ve_evidence_created ON ve_evidence(created);
    CREATE TABLE IF NOT EXISTS ve_audit(id INTEGER PRIMARY KEY AUTOINCREMENT,ts INTEGER NOT NULL,admin_uid INTEGER NOT NULL,action TEXT NOT NULL,subject TEXT NOT NULL);");
    if(!file_exists(veKeyPath())){
        $n=(int)$db->query('SELECT (SELECT count(*) FROM ve_evidence)+(SELECT count(*) FROM ve_devices)+(SELECT count(*) FROM ve_posts)+(SELECT count(*) FROM ve_observations)')->fetchColumn();
        if($n!==0)throw new RuntimeException('Existing records require original key; will not generate replacement');
        $mask=umask(0077);
        try{$f=fopen(veKeyPath(),'xb');if(!$f)throw new RuntimeException('Key creation failed');try{if(fwrite($f,random_bytes(32))!==32||!fflush($f))throw new RuntimeException('Key write failed');}finally{fclose($f);}}finally{umask($mask);}
    }
    $test=veSeal(['test'=>'ok']);if(veOpen($test)!==['test'=>'ok'])throw new RuntimeException('Crypto self-test failed');
    veUpgradeStorage($db);
}
function veDevice(): ?string {
    static $done=false,$id=null;
    if($done)return $id;$done=true;
    $https=isset($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!==''&&$_SERVER['HTTPS']!=='off';
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    $local=preg_match('/^(localhost|127\.0\.0\.1)(:[0-9]+)?$/D',$host)===1;
    if(!$https&&!$local)return null;
    $raw=$_COOKIE[VE_COOKIE]??null;
    if(!is_string($raw)||!preg_match('/^[a-f0-9]{64}$/D',$raw)){
        $raw=bin2hex(random_bytes(32));
        if(headers_sent())return null;
        if(!setcookie(VE_COOKIE,$raw,['expires'=>time()+90*86400,'path'=>'/','secure'=>$https,'httponly'=>true,'samesite'=>'Lax']))return null;
    }
    return $id=hash_hmac('sha256',$raw,veDerived('device-v1'));
}
function veClient(): string {
    $ua=substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,512);
    $os=match(true){str_contains($ua,'Android')=>'Android',str_contains($ua,'iPhone')||str_contains($ua,'iPad')=>'iOS/iPadOS',str_contains($ua,'Windows')=>'Windows',str_contains($ua,'Macintosh')=>'macOS',str_contains($ua,'Linux')=>'Linux',default=>'不明'};
    $browser=match(true){str_contains($ua,'Edg/')=>'Edge',str_contains($ua,'Firefox/')=>'Firefox',str_contains($ua,'Chrome/')||str_contains($ua,'CriOS/')=>'Chrome',str_contains($ua,'Safari/')=>'Safari',default=>'不明'};
    return "$os / $browser";
}
/* VOICE_ANTI_ABUSE_V3 */
// Never create a new guest cookie. Reuse only the existing first-party identifier.
function veExistingDevice(): ?string {
    $raw=$_COOKIE[VE_COOKIE]??null;
    if(!is_string($raw)||!preg_match('/^[a-f0-9]{64}$/D',$raw))return null;
    return hash_hmac('sha256',$raw,veDerived('device-v1'));
}
// Deliberately disabled until the actual ingress and trusted proxy are verified.
// Do not use X-Forwarded-For, Forwarded, or other client-provided headers.
function veVerifiedIp(): ?string {return null;}
function veObserve(PDO $db): ?array {
    $uid=$_SESSION['uid']??null;
    if(!is_int($uid)||$uid<0)return null;
    $q=$db->prepare('SELECT 1 FROM users WHERE id=?');$q->execute([$uid]);if(!$q->fetchColumn())return null;
    $device=veDevice();if($device===null)return null;
    $now=time();$client=veClient();$ip=veVerifiedIp();
    // At most one observation per session/device per day; no request/body history.
    $last=$_SESSION['ve_observed']??[];
    if(!is_array($last)||($last['uid']??null)!==$uid||($last['device']??null)!==$device||($last['ts']??0)<$now-86400||(($last['ip']??null)!==$ip)){
        $q=$db->prepare('INSERT INTO ve_observations(uid,device,ts,client,ip) VALUES(?,?,?,?,?)');$q->execute([$uid,$device,$now,$client,$ip]);
        $_SESSION['ve_observed']=['uid'=>$uid,'device'=>$device,'ts'=>$now,'ip'=>$ip];
    }
    if(!isset($_SESSION['ve_link_ts'])||!is_array($_SESSION['ve_link_ts'])||($_SESSION['ve_link_ts']['uid']??null)!==$uid||($_SESSION['ve_link_ts']['device']??null)!==$device||($_SESSION['ve_link_ts']['ts']??0)<$now-300){
        $q=$db->prepare('INSERT INTO ve_devices(uid,device,first_seen,last_seen,client) VALUES(?,?,?,?,?) ON CONFLICT(uid,device) DO UPDATE SET last_seen=excluded.last_seen,client=excluded.client');$q->execute([$uid,$device,$now,$now,$client]);
        $_SESSION['ve_link_ts']=['uid'=>$uid,'device'=>$device,'ts'=>$now];
    }
    return ['uid'=>$uid,'device'=>$device];
}
function vePostHook(PDO $db,array $ctx): void {
    // Connection-local trigger, records only actual accepted chat posts by the authenticated actor.
    $uid=(int)$ctx['uid'];$device=$db->quote($ctx['device']);
    $db->exec("CREATE TEMP TRIGGER IF NOT EXISTS ve_post_capture AFTER INSERT ON main.room_messages WHEN NEW.uid=$uid AND NEW.kind='message' BEGIN INSERT INTO ve_posts(message_id,uid,device,ts) VALUES(NEW.id,NEW.uid,$device,NEW.ts); END");
}
function veUpgradeStorage(PDO $db): void {
    // Old SQLite pages, WAL files and backups need their own retention and disposal policy.
    $db->exec('PRAGMA secure_delete=ON');
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Keep the SQL compatible with existing databases; IP collection stays disabled.
        $observations = $db->query('PRAGMA table_info(ve_observations)')->fetchAll(PDO::FETCH_ASSOC);
        if (!in_array('ip', array_column($observations, 'name'), true)) {
            $db->exec('ALTER TABLE ve_observations ADD COLUMN ip TEXT');
        }
        $legacy = $db->prepare('SELECT r.id, r.target_id, r.created, r.evidence, v.sealed
            FROM reports r LEFT JOIN ve_evidence v ON v.report_id=r.id
            WHERE r.evidence IS NOT NULL ORDER BY r.id LIMIT 100');
        $store = $db->prepare('INSERT INTO ve_evidence(report_id, created, target_uid, sealed) VALUES(?, ?, ?, ?)');
        $clear = $db->prepare('UPDATE reports SET evidence=NULL WHERE id=?');
        do {
            $legacy->execute();
            $rows = $legacy->fetchAll(PDO::FETCH_ASSOC);
            $legacy->closeCursor();
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                if ($row['sealed'] === null) {
                    $sealed = veSeal([
                        'format' => 'voice-evidence-v1',
                        'captured_at' => (int)$row['created'],
                        'report' => ['report_id' => $id, 'reported_evidence' => $row['evidence']],
                        'source' => 'legacy report snapshot',
                    ]);
                    $store->execute([$id, $row['created'], $row['target_id'], $sealed]);
                } else {
                    $package = veOpen($row['sealed']);
                    if (($package['report']['report_id'] ?? null) !== $id
                        || ($package['report']['reported_evidence'] ?? null) !== $row['evidence']) {
                        throw new RuntimeException('Legacy report evidence differs from the sealed snapshot');
                    }
                }
                $clear->execute([$id]);
            }
        } while (count($rows) === 100);
        $db->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ve_no_plain_report_insert
BEFORE INSERT ON reports WHEN NEW.evidence IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'Plaintext report evidence is disabled'); END;
CREATE TRIGGER IF NOT EXISTS ve_no_plain_report_update
BEFORE UPDATE OF evidence ON reports WHEN NEW.evidence IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'Plaintext report evidence is disabled'); END;
SQL);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function veReportHook(PDO $db): void {
    // Same SQLite transaction as the report. If sealing fails, the report INSERT fails rather than silently losing evidence.
    veKey();
    $db->sqliteCreateFunction('ve_seal_report',static function(...$v): string {
        $keys=['report_id','created','reporter_uid','reporter_code','target_uid','target_code','target_name','room_id','message_id','reported_evidence','reason','detail','actual_body','actual_ts','posting_device'];
        return veSeal(['format'=>'voice-evidence-v1','captured_at'=>time(),'report'=>array_combine($keys,$v),'ip_status'=>'not collected: public ingress not verified']);
    },15);
    $db->exec(<<<'SQL'
CREATE TEMP TRIGGER IF NOT EXISTS ve_report_capture AFTER INSERT ON main.reports BEGIN
  INSERT INTO ve_evidence(report_id,created,target_uid,sealed)
  VALUES(NEW.id,CAST(strftime('%s','now') AS INTEGER),NEW.target_id,ve_seal_report(
    NEW.id,NEW.created,NEW.reporter_id,NEW.reporter_code,NEW.target_id,NEW.target_code,NEW.target_name,NEW.room_id,NEW.message_id,NULL,NEW.reason,NEW.detail,
    (SELECT body FROM room_messages WHERE id=NEW.message_id AND room_id=NEW.room_id AND uid=NEW.target_id AND kind='message'),
    (SELECT ts FROM room_messages WHERE id=NEW.message_id AND room_id=NEW.room_id AND uid=NEW.target_id AND kind='message'),
    (SELECT p.device FROM ve_posts p JOIN room_messages m ON m.id=p.message_id WHERE p.message_id=NEW.message_id AND p.uid=NEW.target_id AND m.room_id=NEW.room_id AND m.uid=NEW.target_id AND m.kind='message')
  ));
END
SQL);
}
function veRequest(PDO $db,string $page): void {
    // No cookie issuance for guests; link only successfully authenticated sessions.
    try{$ctx=veObserve($db);if($page==='rooms'&&$ctx!==null&&($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??null)==='send')vePostHook($db,$ctx);}catch(Throwable $ex){error_log('VOICE device observation failed: '.get_class($ex));}
}
function veAdmin(PDO $db): bool {
    $uid=$_SESSION['uid']??null;if(!is_int($uid))return false;
    $q=$db->prepare("SELECT 1 FROM users WHERE id=? AND public_id=0 AND role='admin'");$q->execute([$uid]);return (bool)$q->fetchColumn();
}
function veAudit(PDO $db,string $action,string $subject): void {$q=$db->prepare('INSERT INTO ve_audit(ts,admin_uid,action,subject) VALUES(?,?,?,?)');$q->execute([time(),(int)$_SESSION['uid'],$action,$subject]);}
function veAdminHandle(PDO $db): void {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_POST['action']??null)!=='voice_evidence_query')return;
    if(!veAdmin($db)){http_response_code(404);exit;}
    $csrf=$_POST['csrf']??null;if(!is_string($csrf)||!is_string($_SESSION['csrf']??null)||!hash_equals($_SESSION['csrf'],$csrf)){http_response_code(403);exit;}
    $GLOBALS['ve_result']=[];$GLOBALS['ve_notice']='';
    try{
        $mode=$_POST['mode']??null;$value=$_POST['value']??null;
        if(!is_string($value)||!in_array($mode,['account','device','report','export'],true))throw new DomainException('検索条件が不正です。');
        $value=trim($value);
        if($mode==='device'?!preg_match('/^[a-f0-9]{64}$/D',$value):!preg_match('/^[0-9]{1,16}$/D',$value))throw new DomainException('IDの形式が正しくありません。');
        $otp=$_POST['otp']??null;
        if(!is_string($otp)||!preg_match('/^[0-9]{6}$/D',$otp)||!is_string(adminTotpVerify($db,(int)$_SESSION['uid'],$otp)))throw new DomainException('管理者認証に失敗しました。新しい認証コードで再試行してください。');
        veAudit($db,$mode,$mode==='device'?substr($value,0,12):$value);
        if($mode==='account'||$mode==='device'){
            $where=$mode==='account'?'d.uid=?':'d.device=?';
            $q=$db->prepare('SELECT d.uid,u.public_id,d.device,d.first_seen,d.last_seen,d.client FROM ve_devices d LEFT JOIN users u ON u.id=d.uid WHERE '.$where.' AND d.last_seen>=? ORDER BY d.last_seen DESC LIMIT 30');$q->execute([$mode==='account'?(int)$value:$value,time()-90*86400]);
            $GLOBALS['ve_result']['devices']=$q->fetchAll(PDO::FETCH_ASSOC);
            // The same cookie is a correlation clue, not evidence of the same person.
            $cutoff=time()-90*86400;
            if($mode==='account'){
                $q=$db->prepare('SELECT DISTINCT d.uid,u.public_id,d.device,d.last_seen,d.client FROM ve_devices own JOIN ve_devices d ON d.device=own.device LEFT JOIN users u ON u.id=d.uid WHERE own.uid=? AND own.last_seen>=? AND d.last_seen>=? AND d.uid<>own.uid ORDER BY d.last_seen DESC LIMIT 30');
                $q->execute([(int)$value,$cutoff,$cutoff]);
            }else{
                $q=$db->prepare('SELECT d.uid,u.public_id,d.device,d.last_seen,d.client FROM ve_devices d LEFT JOIN users u ON u.id=d.uid WHERE d.device=? AND d.last_seen>=? ORDER BY d.last_seen DESC LIMIT 30');
                $q->execute([$value,$cutoff]);
            }
            $GLOBALS['ve_result']['related_accounts']=$q->fetchAll(PDO::FETCH_ASSOC);
            $whereIp=$mode==='account'?'uid=?':'device=?';
            $q=$db->prepare('SELECT uid,device,ip,MAX(ts) AS last_seen FROM ve_observations WHERE '.$whereIp.' AND ts>=? AND ip IS NOT NULL GROUP BY uid,device,ip ORDER BY last_seen DESC LIMIT 30');
            $q->execute([$mode==='account'?(int)$value:$value,$cutoff]);
            $GLOBALS['ve_result']['verified_ip_history']=$q->fetchAll(PDO::FETCH_ASSOC);
            $GLOBALS['ve_result']['ip_status']='disabled: verified public ingress required';
            if($mode==='account'){
                $q=$db->prepare('SELECT ts,device,client,ip FROM ve_observations WHERE uid=? AND ts>=? ORDER BY ts DESC LIMIT 30');$q->execute([(int)$value,time()-90*86400]);$GLOBALS['ve_result']['observations']=$q->fetchAll(PDO::FETCH_ASSOC);
                $q=$db->prepare('SELECT report_id,created FROM ve_evidence WHERE target_uid=? AND created>=? ORDER BY created DESC LIMIT 30');$q->execute([(int)$value,time()-180*86400]);$GLOBALS['ve_result']['reports']=$q->fetchAll(PDO::FETCH_ASSOC);
            }
        }else{
            $q=$db->prepare('SELECT sealed,report_id,target_uid FROM ve_evidence WHERE report_id=? AND created>=?');$q->execute([(int)$value,time()-180*86400]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)throw new DomainException('保全証拠がありません。');
            $data=veOpen($row['sealed']);
            if (($data['report']['report_id'] ?? null) !== (int)$row['report_id']) {
                throw new RuntimeException('Evidence report ID mismatch');
            }if((int)($data['report']['report_id']??-1)!==(int)$row['report_id']||(int)($data['report']['target_uid']??-1)!==(int)$row['target_uid'])throw new RuntimeException('Evidence binding mismatch');
            $package=['integrity'=>'authenticated ciphertext verified at export/view','ciphertext_sha256'=>hash('sha256',$row['sealed']),'evidence'=>$data];
            if($mode==='export'){
                header('Cache-Control: no-store');header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="voice-evidence-'.(int)$value.'.json"');echo json_encode($package,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;
            }
            $GLOBALS['ve_result']['evidence']=$package;
        }
        $GLOBALS['ve_notice']='検索完了（最大30件／項目）';
    }catch(Throwable $ex){if(!($ex instanceof DomainException))error_log('VOICE evidence query failed: '.get_class($ex));$GLOBALS['ve_notice']=$ex instanceof DomainException?$ex->getMessage():'証拠の取得・整合性検査に失敗しました。';}
}
/* VOICE_ROOM_ADMIN_V1 VOICE_ROOM_ADMIN_V2 */
function vePrune(PDO $db): void {
    $q=$db->prepare("DELETE FROM ve_audit WHERE action='room_message_delete_evidence' AND ts<?");$q->execute([time()-180*86400]);
    $db->beginTransaction();try{foreach(['ve_devices'=>['last_seen',90],'ve_observations'=>['ts',90],'ve_posts'=>['ts',90],'ve_evidence'=>['created',180],'ve_audit'=>['ts',365]] as $table=>[$col,$days]){$q=$db->prepare("DELETE FROM $table WHERE $col<?");$q->execute([time()-$days*86400]);}$db->commit();}catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
}
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    require __DIR__.'/bootstrap.php';
    $cmd=$argv[1]??'';
    if($cmd==='check'){veSchema($db);if(!extension_loaded('sodium')||!method_exists($db,'sqliteCreateFunction'))exit(1);echo "Schema and extensions OK\n";}
    elseif($cmd==='init'){veInit($db);echo "Evidence tables and key ready\n";}
    elseif($cmd==='prune'){vePrune($db);require_once __DIR__.'/voice-anti-abuse.php';$a=vaOpen();$q=$a->prepare('DELETE FROM va_v3_window WHERE expires<=?');$q->execute([time()]);echo "Evidence retention cleanup OK\n";}
    else{fwrite(STDERR,"Use check, init or prune\n");exit(1);}
}
