<?php
/* VOICE_ROOM_CONTROL_V1 */
$q=$db->prepare("SELECT u.id,u.nickname,u.public_id FROM room_members m JOIN users u ON u.id=m.uid WHERE m.room_id=? AND m.touched>=? AND u.id<>? AND u.id<>? AND u.id>0 AND u.public_id>0 AND u.role<>'admin' ORDER BY u.id");
$q->execute([$rid,time()-300,$uid,(int)$room['owner']]);
$vrMembers=$q->fetchAll(PDO::FETCH_ASSOC);
$q=$db->prepare('SELECT r.*,u.nickname,u.public_id FROM room_restrictions r JOIN users u ON u.id=r.uid WHERE r.room_id=? AND (r.ban_until=0 OR r.ban_until>? OR r.mute_until=0 OR r.mute_until>?) ORDER BY r.uid');
$q->execute([$rid,time(),time()]);
$vrRestrictions=$q->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="voice-room-controls">
<h3>参加制限</h3>
<form method="post" action="/rooms.php?room=<?=$rid?>">
    <?php roomToken(); ?>
    <input type="hidden" name="action" value="room_control">
    <input type="hidden" name="room_id" value="<?=$rid?>">
    <input type="hidden" name="control" value="<?=(int)$room['entry_closed']?'open':'close'?>">
    <p>新規入室：<?=(int)$room['entry_closed']?'停止中':'受付中'?>（現在の入室者は維持）</p>
    <button><?=(int)$room['entry_closed']?'新規入室を再開':'新規入室を停止'?></button>
</form>
<h3>入室者の管理</h3>
<?php if(!$vrMembers): ?><p>操作可能な入室者はいません。</p><?php endif; ?>
<?php foreach($vrMembers as $vrM): ?>
<details>
    <summary><?=e($vrM['nickname'])?> ／ <?=e(code((int)$vrM['id']))?></summary>
    <form method="post" action="/rooms.php?room=<?=$rid?>">
        <?php roomToken(); ?>
        <input type="hidden" name="action" value="room_control">
        <input type="hidden" name="room_id" value="<?=$rid?>">
        <input type="hidden" name="target_uid" value="<?=(int)$vrM['id']?>">
        <label>操作
            <select name="control">
                <option value="kick">強制退室（30秒）</option>
                <option value="ban">参加禁止</option>
                <option value="mute">発言禁止</option>
            </select>
        </label>
        <label>制限時間（強制退室には適用しません）
            <select name="duration">
                <option value="300">5分</option><option value="1800">30分</option><option value="3600">1時間</option><option value="86400">24時間</option><option value="0">無期限</option>
            </select>
        </label>
        <button>実行</button>
    </form>
</details>
<?php endforeach; ?>
<h3>制限中の利用者</h3>
<?php if(!$vrRestrictions): ?><p>制限中の利用者はいません。</p><?php endif; ?>
<?php foreach($vrRestrictions as $vrR): ?>
<details>
    <summary><?=e($vrR['nickname'])?> ／ <?=e(code((int)$vrR['uid']))?></summary>
    <?php foreach(['ban_until'=>['unban','参加禁止'],'mute_until'=>['unmute','発言禁止']] as $vrKey=>$vrAction): ?>
        <?php if(vrActive($vrR[$vrKey])): ?>
        <form method="post" action="/rooms.php?room=<?=$rid?>">
            <?php roomToken(); ?>
            <input type="hidden" name="action" value="room_control">
            <input type="hidden" name="room_id" value="<?=$rid?>">
            <input type="hidden" name="target_uid" value="<?=(int)$vrR['uid']?>">
            <input type="hidden" name="control" value="<?=e($vrAction[0])?>">
            <p><?=e($vrAction[1])?>：<?=e(vrUntil($vrR[$vrKey]))?></p>
            <button><?=e($vrAction[1])?>を解除</button>
        </form>
        <?php endif; ?>
    <?php endforeach; ?>
</details>
<?php endforeach; ?>
</section>
