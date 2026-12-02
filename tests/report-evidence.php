<?php
declare(strict_types=1);

// This fixture uses only a temporary database and a randomly generated key.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$source = realpath($argv[1] ?? dirname(__DIR__));
$dir = sys_get_temp_dir().'/voice-evidence-test-'.bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create temporary fixture directory');
}
putenv('VOICE_DATA_DIR='.$dir);
putenv('KURENAI_DB=:memory:');

function verify(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

try {
    require $source.'/app/bootstrap.php';
    require $source.'/app/voice-evidence.php';
    $body = 'synthetic-message-'.bin2hex(random_bytes(8));
    $db->exec("INSERT INTO rooms(name, owner, created) VALUES('fixture', 2, 1)");
    $message = $db->prepare('INSERT INTO room_messages(room_id, uid, body, ts) VALUES(1, 2, ?, 1)');
    $message->execute([$body]);
    $report = $db->prepare("INSERT INTO reports(reporter_id, reporter_code, target_id, target_code, target_name, room_id, message_id, evidence, reason, detail, created)
        VALUES(1, '1', 2, '2', 'fixture', 1, 1, ?, 'fixture', '', ?)");
    for ($i = 0; $i < 101; ++$i) {
        $report->execute([$body, time()]);
    }

    veInit($db);
    veInit($db);
    $db->exec("INSERT INTO ve_observations(uid,device,ts,client,ip) VALUES(1,'fixture',1,'fixture',NULL)");
    verify($db->query('SELECT ip FROM ve_observations')->fetchColumn() === null, 'IP collection must remain disabled');
    verify((int)$db->query('SELECT COUNT(*) FROM reports WHERE evidence IS NOT NULL')->fetchColumn() === 0, 'Legacy plaintext remains');
    verify((int)$db->query('SELECT COUNT(*) FROM ve_evidence')->fetchColumn() === 101, 'Legacy rows lost or duplicated');
    $sealed = $db->query('SELECT sealed FROM ve_evidence WHERE report_id=1')->fetchColumn();
    verify(veOpen($sealed)['report']['reported_evidence'] === $body, 'Legacy snapshot mismatch');

    veReportHook($db);
    $report->execute([null, time()]);
    $created = $db->query('SELECT sealed FROM ve_evidence WHERE report_id=102')->fetchColumn();
    verify(!str_contains($created, $body), 'Plaintext in new evidence');
    verify(veOpen($created)['report']['actual_body'] === $body, 'New snapshot mismatch');
    $raw = base64_decode($created, true);
    $raw[strlen($raw)-1] = $raw[strlen($raw)-1] ^ "\x01";
    try {
        veOpen(base64_encode($raw));
        throw new LogicException('Modified ciphertext accepted');
    } catch (RuntimeException $expected) {
        verify($expected->getMessage() === 'Evidence authentication failed', 'Unexpected decryption failure');
    }
    try {
        $report->execute([$body, time()]);
        throw new LogicException('Plaintext insert accepted');
    } catch (PDOException $expected) {
        verify(str_contains($expected->getMessage(), 'Plaintext report evidence'), 'Unexpected constraint failure');
    }
    verify((int)$db->query('SELECT COUNT(*) FROM reports')->fetchColumn() === 102, 'Rejected insert changed state');
    echo "Evidence encryption, migration, and plaintext rejection: PASS
";
} finally {
    unset($report, $message, $db);
    foreach (glob($dir.'/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
