<?php

const AVATAR_DIR = '/var/lib/kurenai/avatars';

function avatarPath(int $uid): string {
    return AVATAR_DIR.'/'.$uid.'.webp';
}

function avatarHtml(int $uid, string $size='small'): string {
    $class = $size === 'large'
        ? 'avatar avatar-large'
        : 'avatar avatar-small';

    if (!is_file(avatarPath($uid))) {
        return '<img class="'.$class.' avatar-default" src="/assets/avatar-default.svg?v=1" alt="">';
    }

    return '<img class="'.$class.'" src="/avatar.php?id='
        .$uid.'" alt="">';
}
