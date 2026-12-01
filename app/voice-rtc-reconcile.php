<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/bootstrap.php';
require_once __DIR__.'/voice-rtc.php';
require_once __DIR__.'/voice-room-control.php';

require_once __DIR__."/voice-rtc-lock.php";
$rtcPassLock = rtcLock();
$now = time();
$failed = 0;

$q = $db->query(
    'SELECT v.room_id, v.uid, v.touched,
            m.touched AS room_touched,
            r.id AS room_exists,
            u.id AS user_exists,
            COALESCE(s.enabled,0) AS enabled,
            a.ban_until AS room_ban,
            b.ban_until AS voice_ban
     FROM voice_rtc_members v
     LEFT JOIN rooms r
       ON r.id=v.room_id AND r.official=0
     LEFT JOIN users u ON u.id=v.uid
     LEFT JOIN room_members m
       ON m.room_id=v.room_id AND m.uid=v.uid
     LEFT JOIN voice_rtc_rooms s
       ON s.room_id=v.room_id
     LEFT JOIN room_restrictions a
       ON a.room_id=v.room_id AND a.uid=v.uid
     LEFT JOIN voice_rtc_restrictions b
       ON b.room_id=v.room_id AND b.uid=v.uid'
);

foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $v) {
    $rid = (int)$v['room_id'];
    $uid = (int)$v['uid'];

    $invalid =
        $v['room_exists'] === null ||
        $v['user_exists'] === null ||
        (int)$v['enabled'] !== 1 ||
        (int)$v['room_touched'] < $now-300 ||
        (int)$v['touched'] < $now-30 ||
        vrActive($v['room_ban']) ||
        vrActive($v['voice_ban']);

    if (!$invalid) {
        continue;
    }

    try {
        rtcDisconnect($rid, $uid);

        $del = $db->prepare(
            'DELETE FROM voice_rtc_members
             WHERE room_id=? AND uid=? AND touched=?'
        );

        $del->execute([$rid, $uid, $v['touched']]);

        echo "VOICE DISCONNECTED\n";
    } catch (Throwable $ex) {
        $failed++;
        fwrite(STDERR, "VOICE DISCONNECT RETRY REQUIRED\n");
    }
}

echo "VOICE RECONCILE COMPLETE failures=$failed\n";
exit($failed > 0 ? 1 : 0);
