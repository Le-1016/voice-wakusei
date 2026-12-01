<?php
declare(strict_types=1);

/* VOICE_ROOM_CONTROL_V1 */
function vrSchema(PDO $db): void {
    $db->exec('BEGIN IMMEDIATE');
    try {
        $cols=array_column($db->query('PRAGMA table_info(rooms)')->fetchAll(PDO::FETCH_ASSOC),'name');
        if(!in_array('entry_closed',$cols,true)){
            $db->exec('ALTER TABLE rooms ADD COLUMN entry_closed INTEGER NOT NULL DEFAULT 0 CHECK(entry_closed IN (0,1))');
        }
        if (!in_array('join_password_hash', $cols, true)) {
            $db->exec('ALTER TABLE rooms ADD COLUMN join_password_hash TEXT');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS room_restrictions (
            room_id INTEGER NOT NULL REFERENCES rooms(id) ON DELETE CASCADE,
            uid INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            ban_until INTEGER DEFAULT NULL,
            mute_until INTEGER DEFAULT NULL,
            PRIMARY KEY(room_id,uid)
        )");
        $db->exec('COMMIT');
    } catch(Throwable $ex) {
        $db->exec('ROLLBACK');
        throw $ex;
    }
}
function vrAdmin(array $user): bool {
    return isset($user['public_id']) && (int)$user['public_id']===0 && ($user['role']??'')==='admin';
}
function vrCanManage(array $room,array $user): bool {
    return (int)$room['official']===0 && ((int)$room['owner']===(int)$user['id'] || vrAdmin($user));
}
function vrActive($until): bool {
    return $until!==null && ((int)$until===0 || (int)$until>time());
}
function vrRestriction(PDO $db,int $rid,int $uid): array {
    $q=$db->prepare('SELECT ban_until,mute_until FROM room_restrictions WHERE room_id=? AND uid=?');
    $q->execute([$rid,$uid]);
    return $q->fetch(PDO::FETCH_ASSOC)?:['ban_until'=>null,'mute_until'=>null];
}
function vrUntil($until): string {
    if(!vrActive($until))return 'なし';
    return (int)$until===0?'無期限':date('Y/m/d H:i:s',(int)$until).' まで';
}
function vrMuted(PDO $db,int $rid,int $uid): bool {
    return vrActive(vrRestriction($db,$rid,$uid)['mute_until']);
}
function vrJoinReason(PDO $db,array $room,array $user): string {
    if(vrCanManage($room,$user))return '';
    $r=vrRestriction($db,(int)$room['id'],(int)$user['id']);
    if(vrActive($r['ban_until']))return 'この部屋への参加が制限されています（'.vrUntil($r['ban_until']).'）。';
    if((int)$room['entry_closed']===1)return 'この部屋は新規入室を停止しています。';
    return '';
}
function vrManage(PDO $db,int $rid,int $actor,array $post): void {
    $op=$post['control']??'';
    if(!is_string($op)||!in_array($op,['kick','ban','unban','mute','unmute','close','open'],true)){
        throw new DomainException('操作が無効です。',400);
    }
    $db->exec('BEGIN IMMEDIATE');
    try{
        $q=$db->prepare('SELECT * FROM rooms WHERE id=? AND official=0');
        $q->execute([$rid]);$room=$q->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT id,public_id,role FROM users WHERE id=?');
        $q->execute([$actor]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if(!$room||!$user||!vrCanManage($room,$user))throw new DomainException('操作する権限がありません。',403);
        if($op==='close'||$op==='open'){
            $closed=$op==='close'?1:0;
            if((int)$room['entry_closed']!==$closed){
                $q=$db->prepare('UPDATE rooms SET entry_closed=? WHERE id=?');
                $q->execute([$closed,$rid]);
                roomEvent($db,$rid,$actor,$closed?'部屋の新規入室を停止しました。':'部屋の新規入室を再開しました。');
            }
        }else{
            $raw=$post['target_uid']??'';
            if(!is_string($raw)||!preg_match('/^[1-9][0-9]{0,8}$/D',$raw))throw new DomainException('対象が無効です。',400);
            $target=(int)$raw;
            $q=$db->prepare('SELECT id,public_id,role,nickname FROM users WHERE id=?');
            $q->execute([$target]);$u=$q->fetch(PDO::FETCH_ASSOC);
            if(!$u||$target===$actor||$target===(int)$room['owner']||($u['role']??'')==='admin'||(isset($u['public_id'])&&(int)$u['public_id']===0)){
                throw new DomainException('この利用者は操作できません。',403);
            }
            $q=$db->prepare('SELECT 1 FROM room_members WHERE room_id=? AND uid=? AND touched>=?');
            $q->execute([$rid,$target,time()-300]);$member=(bool)$q->fetchColumn();
            $r=vrRestriction($db,$rid,$target);
            if(in_array($op,['kick','ban','mute'],true)&&!$member){
                throw new DomainException('対象が入室していません。',409);
            }
            if(in_array($op,['unban','unmute'],true)&&!vrActive($r[$op==='unban'?'ban_until':'mute_until'])){
                throw new DomainException('有効な制限がありません。',409);
            }
            $until=null;
            if($op==='ban'||$op==='mute'){
                $duration=$post['duration']??'';
                if(!is_string($duration)||!in_array($duration,['300','1800','3600','86400','0'],true)){
                    throw new DomainException('制限時間が無効です。',400);
                }
                $until=$duration==='0'?0:time()+(int)$duration;
            }
            if($op==='kick')$r['ban_until']=time()+30;
            elseif($op==='ban')$r['ban_until']=$until;
            elseif($op==='unban')$r['ban_until']=null;
            elseif($op==='mute')$r['mute_until']=$until;
            elseif($op==='unmute')$r['mute_until']=null;
            $q=$db->prepare('INSERT INTO room_restrictions(room_id,uid,ban_until,mute_until) VALUES(?,?,?,?) ON CONFLICT(room_id,uid) DO UPDATE SET ban_until=excluded.ban_until,mute_until=excluded.mute_until');
            $q->execute([$rid,$target,$r['ban_until'],$r['mute_until']]);
            if($op==='kick'||$op==='ban'){
                $q=$db->prepare('DELETE FROM room_members WHERE room_id=? AND uid=?');
                $q->execute([$rid,$target]);
            }
            $label=match($op){
                'kick'=>'強制退室（30秒間再入室不可）',
                'ban'=>'参加禁止（'.vrUntil($until).'）',
                'mute'=>'発言禁止（'.vrUntil($until).'）',
                'unban'=>'参加禁止解除',
                'unmute'=>'発言禁止解除'
            };
            roomEvent($db,$rid,$actor,$u['nickname'].'（'.code($target).'）に対して'.$label.'を実行しました。');
        }
        $q=$db->prepare('DELETE FROM room_restrictions WHERE room_id=? AND (ban_until IS NULL OR (ban_until<>0 AND ban_until<=?)) AND (mute_until IS NULL OR (mute_until<>0 AND mute_until<=?))');
        $q->execute([$rid,time(),time()]);
        $db->exec('COMMIT');
    }catch(Throwable $ex){
        $db->exec('ROLLBACK');
        throw $ex;
    }
}
