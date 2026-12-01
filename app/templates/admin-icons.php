<?php

function adminFeatureIcon(string $name): string {

    $path=match($name){

        'アカウント管理'=>
            '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
             <circle cx="9" cy="7" r="4"/>
             <path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',

        'チャット部屋管理'=>
            '<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8
             8.5 8.5 0 0 1-7.6 4.7
             8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7
             a8.4 8.4 0 0 1-.9-3.8
             8.5 8.5 0 0 1 4.7-7.6
             8.4 8.4 0 0 1 3.8-.9h.5
             a8.5 8.5 0 0 1 8 8z"/>',

        'BAN・アクセス制御'=>
            '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
             <circle cx="12" cy="11" r="4"/>
             <path d="m9.2 8.2 5.6 5.6"/>',

        'VPN・Proxy・Tor監視'=>
            '<circle cx="12" cy="12" r="10"/>
             <circle cx="12" cy="12" r="6"/>
             <circle cx="12" cy="12" r="2"/>
             <path d="m12 12 8-8"/>',

        'セキュリティログ','VOICE ACCESS MONITOR'=>
            '<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
             <path d="M12 8v4M12 16h.01"/>',

        'システム監視'=>
            '<path d="M2 12h4l3-8 5 16 3-8h5"/>',

        'メンテナンス'=>
            '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6
             a1 1 0 0 0 1.4 0L21.5 5.5
             a6 6 0 0 1-7.9 7.9l-7.1 7.1
             a2.1 2.1 0 0 1-3-3l7.1-7.1
             a6 6 0 0 1 7.9-7.9z"/>',

        '管理者認証設定'=>
            '<rect x="3" y="11" width="18" height="11" rx="2"/>
             <path d="M7 11V6a5 5 0 0 1 10 0v5"/>
             <circle cx="12" cy="16" r="1"/>
             <path d="M12 17v2"/>',

        '通報管理'=>
            '<path d="M4 22V3c5-4 11 4 16 0v12c-5 4-11-4-16 0"/>',

        'VOICE SECURITY BOT'=>
            '<rect x="4" y="7" width="16" height="14" rx="2"/>
             <path d="M12 3v4M1 12h3M20 12h3M8 17h8"/>
             <circle cx="9" cy="12" r="1"/>
             <circle cx="15" cy="12" r="1"/>',

        default=>''
    };

    if($path==='') return '';

    return '<svg class="admin-feature-icon"
        xmlns="http://www.w3.org/2000/svg"
        width="24" height="24"
        viewBox="0 0 24 24"
        fill="none"
        stroke="#A096F8"
        stroke-width="1.7"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        focusable="false">'.$path.'</svg>';
}
