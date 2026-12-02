<?php
declare(strict_types=1);
$db = new PDO('sqlite:'.(getenv('KURENAI_DB') ?: '/var/lib/kurenai/site.sqlite'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
$db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id BETWEEN 0 AND 999999),
    nickname TEXT NOT NULL,
    password TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'user',
    created INTEGER NOT NULL,
    public_id INTEGER,
    bio TEXT NOT NULL DEFAULT '',
    status_message TEXT NOT NULL DEFAULT '',
    name_color TEXT NOT NULL DEFAULT '#FFFFFF',
    presence TEXT NOT NULL DEFAULT 'online'
);
CREATE TABLE IF NOT EXISTS attempts (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS attempts_ip ON attempts(ip, ts);
CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    uid INTEGER NOT NULL REFERENCES users(id),
    body TEXT NOT NULL,
    ts INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reporter_id INTEGER NOT NULL,
    reporter_code TEXT NOT NULL,
    target_id INTEGER NOT NULL,
    target_code TEXT NOT NULL,
    target_name TEXT NOT NULL,
    room_id INTEGER,
    message_id INTEGER,
    evidence TEXT,
    reason TEXT NOT NULL,
    detail TEXT NOT NULL,
    created INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'resolved'))
);
CREATE INDEX IF NOT EXISTS reports_reporter_created ON reports(reporter_id, created);
CREATE TABLE IF NOT EXISTS admin_audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL,
    action TEXT NOT NULL,
    subject_id INTEGER NOT NULL,
    public_code TEXT NOT NULL,
    reason TEXT NOT NULL,
    created INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS rooms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    owner INTEGER NOT NULL,
    capacity INTEGER NOT NULL DEFAULT 10,
    official INTEGER NOT NULL DEFAULT 0,
    join_password_hash TEXT,
    created INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS room_members (
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    touched INTEGER NOT NULL,
    PRIMARY KEY(room_id,uid),
    FOREIGN KEY(room_id) REFERENCES rooms(id)
        ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS room_join_attempts (
    uid INTEGER NOT NULL,
    ts INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS room_join_attempts_uid ON room_join_attempts(uid);
CREATE INDEX IF NOT EXISTS room_join_attempts_ts ON room_join_attempts(ts);
CREATE TABLE IF NOT EXISTS room_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    body TEXT NOT NULL,
    ts INTEGER NOT NULL,
    kind TEXT NOT NULL DEFAULT 'message',
    FOREIGN KEY(room_id) REFERENCES rooms(id)
        ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS room_msg_index
ON room_messages(room_id,id);
CREATE TABLE IF NOT EXISTS voice_rtc_rooms (
    room_id INTEGER PRIMARY KEY,
    enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1))
);
CREATE TABLE IF NOT EXISTS voice_rtc_members (
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    identity TEXT NOT NULL,
    issued_at INTEGER NOT NULL,
    touched INTEGER NOT NULL,
    PRIMARY KEY(room_id, uid)
);
CREATE TABLE IF NOT EXISTS voice_rtc_restrictions (
    room_id INTEGER NOT NULL,
    uid INTEGER NOT NULL,
    ban_until INTEGER,
    mute_until INTEGER,
    PRIMARY KEY(room_id, uid)
);
SQL);
require_once __DIR__.'/site-schema.php';
voiceInitializeSiteSchema($db);
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function displayCode(int $id): string {
    global $db;
    $number = code($id);

    if ($number !== '000000') {
        return $number;
    }

    $q = $db->prepare(
        'SELECT role FROM users WHERE id=?'
    );
    $q->execute([$id]);

    return $q->fetchColumn() === 'admin'
        ? 'ADMIN'
        : $number;
}

function code(int $id): string {
    global $db;

    $q = $db->prepare(
        'SELECT public_id FROM users WHERE id=?'
    );

    $q->execute([$id]);
    $number = $q->fetchColumn();

    return $number === false || $number === null
        ? '削除済み'
        : sprintf('%06d', (int)$number);
}

function registerWithPublicId(
    string $nickname,
    string $password
): int {
    global $db;

    $hash = password_hash($password, PASSWORD_ARGON2ID);

    $db->exec('BEGIN IMMEDIATE');

    try {
        $number = voiceNextPublicId($db);

        $q = $db->prepare(
            'INSERT INTO users
             (nickname,password,created,public_id)
             VALUES(?,?,?,?)'
        );

        $q->execute([
            $nickname,$hash,time(),(int)$number
        ]);

        $internalId = (int)$db->lastInsertId();

        $db->exec('COMMIT');

        return $internalId;

    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}
function hashpw(string $pw):string{return password_hash($pw, PASSWORD_ARGON2ID);}
