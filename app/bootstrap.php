<?php
declare(strict_types=1);
$db = new PDO('sqlite:'.(getenv('KURENAI_DB') ?: '/var/lib/kurenai/site.sqlite'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id BETWEEN 0 AND 999999), nickname TEXT NOT NULL, password TEXT NOT NULL, role TEXT NOT NULL DEFAULT "user", created INTEGER NOT NULL); CREATE TABLE IF NOT EXISTS attempts(ip TEXT NOT NULL, ts INTEGER NOT NULL); CREATE INDEX IF NOT EXISTS attempts_ip ON attempts(ip,ts); CREATE TABLE IF NOT EXISTS messages(id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL REFERENCES users(id), body TEXT NOT NULL, ts INTEGER NOT NULL)');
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
        $number = $db->query(
            'SELECT MIN(a.public_id+1)
             FROM users a
             WHERE a.public_id BETWEEN 0 AND 999998
             AND NOT EXISTS (
                 SELECT 1 FROM users b
                 WHERE b.public_id=a.public_id+1
             )'
        )->fetchColumn();

        if ($number === null || $number === false) {
            throw new PDOException('識別番号に空きがありません。');
        }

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
