<?php /* VOICE_AVATAR_ICONS_V1 */ ?>
<?php
$_SESSION['avatar_csrf'] ??= bin2hex(random_bytes(32));

$notice = $_SESSION['avatar_notice'] ?? null;
unset($_SESSION['avatar_notice']);
?>

<form method="post"
      id="avatar-form"
      action="/avatar.php"
      enctype="multipart/form-data"
      class="avatar-form">

    <input type="hidden" name="csrf"
           value="<?=e($_SESSION['avatar_csrf'])?>">

    <label>
        アイコン画像

        <input type="file"
               id="avatar-file"
               name="avatar"
               accept="image/jpeg,image/png,image/webp">
    </label>

    <div class="avatar-actions">

        <button id="avatar-upload"
                name="avatar_action"
                value="upload">
            <svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="3" y="3" width="18" height="18" rx="1"/><circle cx="8" cy="8" r="2"/><path d="m3 18 6-6 4 4 3-3 5 5"/></svg><span>画像を設定</span>
        </button>

        <?php if(is_file(avatarPath((int)$user['id']))): ?>
        <button class="avatar-delete"
                name="avatar_action"
                value="delete">
            <svg class="vp-ui-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7"/></svg><span>画像を削除</span>
        </button>
        <?php endif; ?>

        <?php if($notice): ?>
        <span class="<?=$notice['error']?'avatar-error':''?>">
            <?=e($notice['message'])?>
        </span>
        <?php endif; ?>

    </div>

    <p id="avatar-editor-notice" class="avatar-error"
       role="alert"></p>

</form>

<dialog id="avatar-editor"
        aria-labelledby="avatar-editor-title">

    <div class="avatar-editor-header">
        <button type="button" id="avatar-cancel">
            ←戻る
        </button>

        <h2 id="avatar-editor-title">切り抜きと回転</h2>
    </div>

    <canvas id="avatar-canvas"
            width="512"
            height="512"
            aria-label="アイコン画像の編集領域">
    </canvas>

    <label class="avatar-zoom-label">
        拡大・縮小

        <input type="range"
               id="avatar-zoom"
               min="0"
               max="1000"
               value="0">
    </label>

    <div class="avatar-editor-controls">

        <button type="button" id="avatar-rotate">
            ↻ 回転
        </button>

        <button type="button" id="avatar-fit">
            全体を収める
        </button>

        <button type="button" id="avatar-reset">
            リセット
        </button>

    </div>

    <div class="avatar-editor-save">
        <button type="button" id="avatar-save">
            登録する
        </button>
    </div>

</dialog>

<script src="/assets/avatar-editor.js?v=1" defer></script>
