<?php

require __DIR__.'/../app/bootstrap.php';
require __DIR__.'/../app/avatar.php';

ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'secure' => true,
    'samesite' => 'Lax',
    'path' => '/'
]);

session_start();

require_once __DIR__.'/../app/admin-totp.php';
adminTotpGuard($db);
require_once __DIR__."/../app/voice-maintenance-control.php";
vmGuard($db);
require_once __DIR__.'/../app/voice-warnings.php';
vwGuard($db);


header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['uid'])) {
    http_response_code(403);
    exit;
}

$uid = (int)$_SESSION['uid'];

$q = $db->prepare('SELECT 1 FROM users WHERE id=?');
$q->execute([$uid]);

if (!$q->fetchColumn()) {
    http_response_code(403);
    exit;
}

/* 画像配信 */

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close();

    $id = (string)($_GET['id'] ?? '');

    if (!preg_match('/^[0-9]{1,6}$/D', $id)) {
        http_response_code(404);
        exit;
    }

    $path = avatarPath((int)$id);

    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: image/webp');
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

if (
    empty($_SESSION['avatar_csrf']) ||
    !hash_equals(
        $_SESSION['avatar_csrf'],
        (string)($_POST['csrf'] ?? '')
    )
) {
    http_response_code(403);
    exit;
}

function avatarResult(string $message, bool $error=false): never {
    $_SESSION['avatar_notice'] = [
        'message' => $message,
        'error' => $error
    ];

    header('Location: /', true, 303);
    exit;
}

$action = $_POST['avatar_action'] ?? '';

/* 画像削除 */

if ($action === 'delete') {
    $path = avatarPath($uid);

    if (is_file($path) && !@unlink($path)) {
        avatarResult('画像を削除できませんでした。', true);
    }

    avatarResult('完了しました');
}

if ($action !== 'upload') {
    http_response_code(400);
    exit;
}

/* 画像の検証 */

$file = $_FILES['avatar'] ?? null;

if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
    avatarResult('2MB以下の画像を選択してください。', true);
}

if (
    !is_uploaded_file($file['tmp_name']) ||
    $file['size'] > 2097152
) {
    avatarResult('画像は2MB以下にしてください。', true);
}

$info = @getimagesize($file['tmp_name']);

if (!$info) {
    avatarResult('画像を読み込めませんでした。', true);
}

[$width, $height, $type] = $info;

if (
    $width < 1 || $height < 1 ||
    $width > 4096 || $height > 4096 ||
    $width * $height > 10000000
) {
    avatarResult('画像の解像度が大きすぎます。', true);
}

$image = match ($type) {
    IMAGETYPE_JPEG =>
        @imagecreatefromjpeg($file['tmp_name']),

    IMAGETYPE_PNG =>
        @imagecreatefrompng($file['tmp_name']),

    IMAGETYPE_WEBP =>
        @imagecreatefromwebp($file['tmp_name']),

    default => false
};

if (!$image) {
    avatarResult('JPEG・PNG・WebPのみ使用できます。', true);
}

/* 256×256に中央トリミング */

$size = min($width, $height);
$x = intdiv($width - $size, 2);
$y = intdiv($height - $size, 2);

$output = imagecreatetruecolor(256, 256);

imagealphablending($output, false);
imagesavealpha($output, true);

imagecopyresampled(
    $output,
    $image,
    0, 0, $x, $y,
    256, 256, $size, $size
);

/* 公開領域外に保存 */

if (
    !is_dir(AVATAR_DIR) &&
    !@mkdir(AVATAR_DIR, 0700, true) &&
    !is_dir(AVATAR_DIR)
) {
    avatarResult('画像を保存できませんでした。', true);
}

$temp = tempnam(AVATAR_DIR, 'avatar-');

if ($temp === false) {
    avatarResult('画像を保存できませんでした。', true);
}

if (
    !@imagewebp($output, $temp, 85) ||
    filesize($temp) === 0 ||
    !@rename($temp, avatarPath($uid))
) {
    @unlink($temp);
    avatarResult('画像を保存できませんでした。', true);
}

chmod(avatarPath($uid), 0600);

avatarResult('完了しました');
