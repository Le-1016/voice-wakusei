<?php
declare(strict_types=1);
function rtcLock() {
    $fp = fopen('/var/lib/kurenai/voice-rtc.lock', 'c');
    if ($fp === false) throw new RuntimeException('RTC lock unavailable');
    if (!flock($fp, LOCK_EX)) { fclose($fp); throw new RuntimeException('RTC lock failed'); }
    return $fp;
}
function rtcMarkLogout(PDO $db, int $uid): void {
    $lock = rtcLock();
    try {
        $q = $db->prepare('UPDATE voice_rtc_members SET touched=0 WHERE uid=?');
        $q->execute([$uid]);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
