<?php
declare(strict_types=1);

function rtcConfig(): array {
    $c = json_decode(
        file_get_contents('/var/lib/kurenai/livekit-cloud.json'),
        true, 512, JSON_THROW_ON_ERROR
    );

    if (!preg_match(
        '~^wss://[a-zA-Z0-9-]+\.livekit\.cloud$~D',
        $c['url'] ?? ''
    )) {
        throw new RuntimeException('Invalid configuration');
    }

    return $c;
}

function rtcBase64(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function rtcToken(array $c, array $claims): string {
    $claims['iss'] = $c['key'];
    $claims['nbf'] = time();
    $claims['exp'] = time() + 60;

    $token = rtcBase64(json_encode([
        'alg' => 'HS256',
        'typ' => 'JWT'
    ], JSON_THROW_ON_ERROR));

    $token .= '.' . rtcBase64(
        json_encode($claims, JSON_THROW_ON_ERROR)
    );

    return $token . '.' . rtcBase64(
        hash_hmac('sha256', $token, $c['secret'], true)
    );
}

function rtcRoomName(array $c, int $rid): string {
    return 'voice-' . substr(
        hash_hmac('sha256', 'room:' . $rid, $c['secret']),
        0, 40
    );
}

function rtcRequest(
    array $c,
    string $operation,
    array $body,
    array $grant
): array {
    $token = rtcToken($c, ['video' => $grant]);

    $ch = curl_init(
        'https://' . substr($c['url'], 6)
        . '/twirp/livekit.RoomService/' . $operation
    );

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token
        ],
        CURLOPT_POSTFIELDS => json_encode(
            (object)$body, JSON_THROW_ON_ERROR
        )
    ]);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $status !== 200) {
        throw new RuntimeException('Voice service unavailable');
    }

    return json_decode(
        $response, true, 512, JSON_THROW_ON_ERROR
    );
}

function rtcEnsureRoom(array $c, string $name): void {
    $room = rtcRequest(
        $c,
        'CreateRoom',
        [
            'name' => $name,
            'max_participants' => 5,
            'empty_timeout' => 60,
            'departure_timeout' => 20
        ],
        ['roomCreate' => true]
    );

    if ((int)($room['max_participants']
        ?? $room['maxParticipants'] ?? 0) !== 5) {
        throw new RuntimeException('Invalid room capacity');
    }
}

function rtcParticipantToken(
    array $c,
    string $room,
    string $identity,
    string $nickname,
    bool $muted
): string {
    return rtcToken($c, [
        'sub' => $identity,
        'name' => $nickname,
        'video' => [
            'roomJoin' => true,
            'room' => $room,
            'canPublish' => !$muted,
            'canPublishSources' => ['microphone'],
            'canSubscribe' => true,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
            'roomAdmin' => false,
            'roomCreate' => false,
            'roomRecord' => false,
            'roomList' => false
        ],
        'roomConfig' => [
            'name' => $room,
            'maxParticipants' => 5
        ]
    ]);
}


function rtcIdentity(int $uid): string {
    return 'voice-user-' . $uid;
}

function rtcDisconnect(int $rid, int $uid): void {
    $c = rtcConfig();
    $room = rtcRoomName($c, $rid);

    rtcRequest(
        $c,
        'RemoveParticipant',
        [
            'room' => $room,
            'identity' => rtcIdentity($uid),
            'revoke_token_ts' => time() + 1
        ],
        [
            'roomAdmin' => true,
            'room' => $room
        ]
    );
}

function rtcSetMuted(
    int $rid,
    int $uid,
    bool $muted
): void {
    $c = rtcConfig();
    $room = rtcRoomName($c, $rid);

    rtcRequest(
        $c,
        'UpdateParticipant',
        [
            'room' => $room,
            'identity' => rtcIdentity($uid),
            'permission' => [
                'can_publish' => !$muted,
                'can_subscribe' => true,
                'can_publish_data' => false,
                'can_publish_sources' => ['MICROPHONE'],
                'can_update_own_metadata' => false
            ]
        ],
        [
            'roomAdmin' => true,
            'room' => $room
        ]
    );
}


function rtcAccess(PDO $db, int $rid, int $uid): array {
    $q = $db->prepare(
        'SELECT u.id, u.nickname, u.role, u.public_id,
                r.owner,
                COALESCE(s.enabled,0) AS enabled,
                a.ban_until AS room_ban,
                a.mute_until AS room_mute,
                b.ban_until AS voice_ban,
                b.mute_until AS voice_mute
         FROM users u
         JOIN room_members m ON m.uid=u.id
         JOIN rooms r ON r.id=m.room_id
         LEFT JOIN voice_rtc_rooms s
           ON s.room_id=r.id
         LEFT JOIN room_restrictions a
           ON a.room_id=r.id AND a.uid=u.id
         LEFT JOIN voice_rtc_restrictions b
           ON b.room_id=r.id AND b.uid=u.id
         WHERE u.id=? AND r.id=?
           AND r.official=0 AND m.touched>=?'
    );

    $q->execute([$uid, $rid, time()-300]);
    $row = $q->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new DomainException('入室が必要です',403);
    }

    if (vrActive($row['room_ban'])
        || vrActive($row['voice_ban'])) {
        throw new DomainException('参加禁止中です',403);
    }

    return [
        'enabled' => (int)$row['enabled'] === 1,
        'muted' => vrActive($row['room_mute'])
                || vrActive($row['voice_mute']),
        'manager' => (int)$row['owner'] === $uid
                  || vrAdmin($row),
        'nickname' => $row['nickname'],
        'capacity' => 5
    ];
}
