<?php
declare(strict_types=1);
function vaPath(): string {
    return (getenv('VOICE_DATA_DIR') ?: '/var/lib/kurenai').'/anti-abuse.sqlite';
}
function vaOpen(): PDO {
    if(!is_file(vaPath())||is_link(vaPath()))throw new RuntimeException('Anti-abuse DB unavailable');
    $a=new PDO('sqlite:'.vaPath(),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $a->exec('PRAGMA busy_timeout=1500');
    return $a;
}
function vaInit(PDO $db): void {
    $cols=array_column($db->query('PRAGMA table_info(room_messages)')->fetchAll(PDO::FETCH_ASSOC),'name');
    if(array_diff(['id','uid','room_id','body','ts','kind'],$cols))throw new RuntimeException('room_messages schema mismatch');
    $db->exec('CREATE INDEX IF NOT EXISTS va_room_uid_kind_ts ON room_messages(uid,kind,ts)');
    if(is_link(vaPath()))throw new RuntimeException('Invalid anti-abuse path');
    $mask=umask(0077);
    try{
        $a=new PDO('sqlite:'.vaPath(),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if(!chmod(vaPath(),0600))throw new RuntimeException('DB permissions');
        $a->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL');
        $a->exec("CREATE TABLE IF NOT EXISTS va_events(minute INTEGER NOT NULL,uid INTEGER NOT NULL,reason TEXT NOT NULL,hits INTEGER NOT NULL DEFAULT 1,PRIMARY KEY(minute,uid,reason)); CREATE TABLE IF NOT EXISTS va_meta(k TEXT PRIMARY KEY,v INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS va_join_window(uid INTEGER NOT NULL,ts INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS va_join_window_uid ON va_join_window(uid);
            CREATE INDEX IF NOT EXISTS va_join_window_ts ON va_join_window(ts);
            CREATE TABLE IF NOT EXISTS va_v3_window(kind TEXT NOT NULL,subject TEXT NOT NULL,expires INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS va_v3_window_expires ON va_v3_window(expires);
            CREATE INDEX IF NOT EXISTS va_v3_window_subject ON va_v3_window(kind,subject,expires);");
    }finally{umask($mask);}
}
function vaLog(int $uid,string $reason): void {
    try{
        $a=vaOpen();$now=time();$bucket=intdiv($now,60)*60;
        $a->beginTransaction();
        $q=$a->prepare('INSERT INTO va_events(minute,uid,reason,hits) VALUES(?,?,?,1) ON CONFLICT(minute,uid,reason) DO UPDATE SET hits=hits+1');
        $q->execute([$bucket,$uid,$reason]);
        $last=(int)$a->query("SELECT v FROM va_meta WHERE k='prune'")->fetchColumn();
        if($last<$now-3600){
            $q=$a->prepare('DELETE FROM va_events WHERE minute<?');$q->execute([$now-90*86400]);
            $q=$a->prepare("INSERT INTO va_meta(k,v) VALUES('prune',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v");$q->execute([$now]);
        }
        $a->commit();
    }catch(Throwable $ex){if(isset($a)&&$a->inTransaction())$a->rollBack();error_log('VOICE anti-abuse log unavailable: '.get_class($ex));}
}
// Must be called only after existing authentication, CSRF, membership and body checks.
function vaSend(PDO $db,int $rid,int $uid,string $body): ?string {
    $now=time();$reason=null;
    $db->exec('BEGIN IMMEDIATE');
    try{
        $q=$db->prepare("SELECT 1 FROM room_members WHERE room_id=? AND uid=?");$q->execute([$rid,$uid]);
        if(!$q->fetchColumn()){$db->exec('ROLLBACK');return 'membership';}
        /* VOICE_ROOM_CONTROL_V1 */ require_once __DIR__.'/voice-room-control.php';
        if(vrMuted($db,$rid,$uid)){$db->exec('ROLLBACK');return 'room_muted';}
        $q=$db->prepare("SELECT 1 FROM room_messages WHERE uid=? AND kind='message' AND ts>? LIMIT 1");$q->execute([$uid,$now-2]);
        if($q->fetchColumn())$reason='interval';
        if($reason===null){
            $q=$db->prepare("SELECT 1 FROM room_messages WHERE uid=? AND kind='message' AND ts>? AND room_id=? AND body=? LIMIT 1");$q->execute([$uid,$now-45,$rid,$body]);
            if($q->fetchColumn())$reason='duplicate';
        }
        if($reason===null){
            $q=$db->prepare("SELECT count(*) FROM room_messages WHERE uid=? AND kind='message' AND ts>?");$q->execute([$uid,$now-30]);
            if((int)$q->fetchColumn()>=8)$reason='burst';
        }
        if($reason===null){
            if(vaInvisibleAbuse($body))$reason='invisible';
        }
        if($reason===null){
            $links=vaUrlCount($body);
            if($links>3){$reason='url_count';}
            elseif($links>0){
                $q=$db->prepare("SELECT body FROM room_messages WHERE uid=? AND kind='message' AND ts>? ORDER BY ts DESC LIMIT 60");
                $q->execute([$uid,$now-60]);
                $linkPosts=0;
                while(($previous=$q->fetchColumn())!==false){if(vaUrlCount((string)$previous)>0)$linkPosts++;}
                if($linkPosts>=3)$reason='url_rate';
            }
        }
        if($reason===null){
            // Existing EVIDENCE BOT connection-local AFTER INSERT trigger remains active.
            $q=$db->prepare('INSERT INTO room_messages(room_id,uid,body,ts) VALUES(?,?,?,?)');$q->execute([$rid,$uid,$body,$now]);
        }
        $db->exec('COMMIT');
    }catch(Throwable $ex){$db->exec('ROLLBACK');throw $ex;}
    if($reason!==null)vaLog($uid,$reason);
    return $reason;
}
/* VOICE_ANTI_ABUSE_V2 */
// Ordinary HTTP(S) and www links; no external requests or URL reputation claims.
function vaUrlCount(string $body): int {
    $n=preg_match_all('~(?:https?://|www\.)[^\s<>"\x00-\x1f]+~iu',$body);
    return $n===false?0:$n;
}
function vaJoinAllowed(int $uid): bool {
    $a=vaOpen();$now=time();
    $a->beginTransaction();
    try{
        // First write acquires the SQLite writer lock before the count.
        $q=$a->prepare('DELETE FROM va_join_window WHERE ts<=?');$q->execute([$now-60]);
        $q=$a->prepare('SELECT COUNT(*) FROM va_join_window WHERE uid=?');$q->execute([$uid]);
        $ok=(int)$q->fetchColumn()<6;
        if($ok){$q=$a->prepare('INSERT INTO va_join_window(uid,ts) VALUES(?,?)');$q->execute([$uid,$now]);}
        $a->commit();
    }catch(Throwable $ex){if($a->inTransaction())$a->rollBack();throw $ex;}
    if(!$ok)vaLog($uid,'join_rate');
    return $ok;
}
/* VOICE_ANTI_ABUSE_V3 */
// Rate-limit attempts, not a permanent ban. No new tracking identifier is issued.
function vaV3Window(string $type,string $key,int $seconds,int $limit): bool {
    $a=vaOpen();$now=time();$a->beginTransaction();
    try{
        $q=$a->prepare('DELETE FROM va_v3_window WHERE expires<=?');$q->execute([$now]);
        $q=$a->prepare('SELECT COUNT(*) FROM va_v3_window WHERE kind=? AND subject=? AND expires>?');$q->execute([$type,$key,$now]);
        $ok=(int)$q->fetchColumn()<$limit;
        if($ok){$q=$a->prepare('INSERT INTO va_v3_window(kind,subject,expires) VALUES(?,?,?)');$q->execute([$type,$key,$now+$seconds]);}
        $a->commit();return $ok;
    }catch(Throwable $e){if($a->inTransaction())$a->rollBack();throw $e;}
}
function vaRegisterAllowed(): bool {
    // Existing cookie is optional, never a credential. Guests without one use the old limiter.
    $id=veExistingDevice();
    if($id===null)return true;
    $ok=vaV3Window('register',hash_hmac('sha256',$id,veDerived('registration-rate-v1')),3600,3);
    if(!$ok)vaLog(-1,'register_rate'); // Anonymous aggregate only, no cookie or password in log.
    return $ok;
}
function vaCreateAllowed(int $uid): bool {
    $ok=vaV3Window('room_create',(string)$uid,600,5);
    if(!$ok)vaLog($uid,'room_create_rate');
    return $ok;
}
// Allow emoji ZWJ, variation selectors, and natural multilingual text.
// Reject extreme amounts of invisible controls only, not their ordinary use.
function vaInvisibleAbuse(string $body): bool {
    $n=preg_match_all('/[\x{200B}\x{2060}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',$body);
    return $n!==false&&$n>16;
}
function vaReason(string $reason): string {
    return match($reason){'interval'=>'投稿間隔制限','duplicate'=>'同一文章の連投','burst'=>'短時間の大量投稿','url_count'=>'1投稿のURL数超過','url_rate'=>'短時間のURL投稿','join_rate'=>'短時間の入室試行','room_create_rate'=>'短時間の部屋作成試行','register_rate'=>'短時間の登録試行','invisible'=>'過剰な不可視制御文字',default=>'不明'};
}
