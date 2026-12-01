<?php
declare(strict_types=1);

function voiceNextPublicId(PDO $db): int
{
    $next = $db->query(
        'SELECT MIN(candidate)
         FROM (
             SELECT 1 AS candidate
             UNION ALL
             SELECT public_id + 1 FROM users WHERE public_id BETWEEN 1 AND 999998
         )
         WHERE NOT EXISTS (
             SELECT 1 FROM users WHERE public_id = candidate
         )'
    )->fetchColumn();

    if ($next === null || $next === false) {
        throw new PDOException('識別番号に空きがありません。');
    }
    return (int)$next;
}

function voiceInitializeSiteSchema(PDO $db): void
{
    $definition = [
        'public_id' => 'INTEGER',
        'bio' => "TEXT NOT NULL DEFAULT ''",
        'status_message' => "TEXT NOT NULL DEFAULT ''",
        'name_color' => "TEXT NOT NULL DEFAULT '#FFFFFF'",
        'presence' => "TEXT NOT NULL DEFAULT 'online'",
    ];
    $schemaReady = static function () use ($db): bool {
        return (bool)$db->query(
            "SELECT 1 FROM sqlite_master WHERE type='index' AND name='voice_users_public_id'"
        )->fetchColumn();
    };
    if ($schemaReady()) {
        return;
    }

    $db->exec('BEGIN IMMEDIATE');
    try {
        if (!$schemaReady()) {
            $columns = array_column($db->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach ($definition as $name => $type) {
                if (!in_array($name, $columns, true)) {
                    $db->exec("ALTER TABLE users ADD COLUMN $name $type");
                }
            }

            // For databases that predate public IDs, preserve the old displayed IDs when possible.
            $db->exec(
                "UPDATE users AS legacy SET public_id = id
                 WHERE public_id IS NULL AND (id > 0 OR (id = 0 AND role = 'admin'))
                 AND NOT EXISTS (SELECT 1 FROM users AS assigned WHERE assigned.public_id = legacy.id)"
            );
            $db->exec('CREATE UNIQUE INDEX voice_users_public_id ON users(public_id)');
            $unassigned = $db->query('SELECT id FROM users WHERE public_id IS NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            $assign = $db->prepare('UPDATE users SET public_id = ? WHERE id = ?');
            foreach ($unassigned as $id) {
                $assign->execute([voiceNextPublicId($db), $id]);
            }
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
