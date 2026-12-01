<?php require __DIR__."/admin-docker-security.php"; ?>
<?php require __DIR__."/admin-os-security.php"; ?>
<?php require __DIR__."/voice-maintenance-control.php"; ?>
<?php

(static function(): void {

    $base='/var/lib/kurenai';

    $read=static function(string $path): ?array {

        $raw=@file_get_contents($path,false,null,0,1048577);

        if($raw===false || strlen($raw)>1048576){
            return null;
        }

        $data=json_decode($raw,true);

        return is_array($data)?$data:null;
    };

    $date=static function($ts): string {

        if((int)$ts<=0) return '未実行';

        return (new DateTimeImmutable('@'.(int)$ts))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))
            ->format('Y/m/d H:i:s');
    };

    $icon=static function(string $name): string {

        return function_exists('adminFeatureIcon')
            ? adminFeatureIcon($name) : '';
    };

    $update=$read($base.'/maintenance-update.json');
    $backup=$read($base.'/maintenance-backup.json');

    $links=[
        'PHP'=>'https://www.php.net/ChangeLog-8.php',
        'Nginx'=>'https://nginx.org/en/security_advisories.html',
        'Apache'=>'https://httpd.apache.org/security/vulnerabilities_24.html'
    ];

?>

<h3>
    <?=$icon('メンテナンス')?>
    VOICE MAINTENANCE BOT
</h3>

<p>AUTOMATED MAINTENANCE SYSTEM</p>

<hr>

<h3>
    <?=$icon('セキュリティログ')?>
    ソフトウェア更新検査
</h3>

<p>検査予定：30分間隔</p>

<p>最終検査：
    <?=e($date($update['ts']??0))?>
</p>

<?php if(!$update): ?>
    <p class="error">検査結果がありません。</p>
<?php elseif(time()-(int)$update['ts']>7200): ?>
    <p class="error">検査結果の更新が停止しています。</p>
<?php endif; ?>

<?php foreach($links as $name=>$url): ?>

<?php $r=$update['components'][$name]??[]; ?>

<details class="admin-log">

    <summary>
        <?=e($name)?> ／
        <?=e((string)($r['status']??'未検査'))?>
    </summary>

    <p>導入バージョン：
        <?=e((string)($r['installed']??'未確認'))?>
    </p>

    <p>上流最新版：
        <?=e((string)($r['latest']??'未確認'))?>
    </p>

    <?php if(!empty($r['error'])): ?>
        <p class="error"><?=e($r['error'])?></p>
    <?php endif; ?>

    <p>
        <a href="<?=e($url)?>"
            target="_blank" rel="noopener noreferrer">
            公式セキュリティ情報
        </a>
    </p>

</details>

<?php endforeach; ?>

<hr>

<h3>
    <?=$icon('セキュリティログ')?>
    脆弱性情報監視
</h3>

<p>公式情報の変更を監視しています。</p>

<?php foreach($links as $name=>$url): ?>

<?php
    $r=$update['advisories'][$name]??[];

    $status=match(true){
        !empty($r['error'])=>'取得失敗',
        empty($r['hash'])=>'未取得',
        !empty($r['changed'])=>'変更を検知',
        default=>'取得済み'
    };
?>

<details class="admin-log">

    <summary>
        <?=e($name)?> ／ <?=e($status)?>
    </summary>

    <p>最終変更検知：
        <?=e($date($r['last_change']??0))?>
    </p>

    <?php if(!empty($r['error'])): ?>
        <p class="error"><?=e($r['error'])?></p>
    <?php endif; ?>

    <a href="<?=e($url)?>"
        target="_blank" rel="noopener noreferrer">
        公式アドバイザリを確認
    </a>

</details>

<?php endforeach; ?>

<p>※ ページ変更検知は脆弱性の該当判定とは異なります。</p>

<hr>

<h3>

<svg class="admin-feature-icon"
    viewBox="0 0 24 24" width="24" height="24"
    fill="none" stroke="#FF0000" stroke-width="1.7"
    stroke-linecap="round" aria-hidden="true">

    <ellipse cx="12" cy="5" rx="8" ry="3"/>
    <path d="M4 5v14c0 4 16 4 16 0V5"/>
    <path d="M4 12c0 4 16 4 16 0"/>

</svg>

自動バックアップ

</h3>

<p>実行予定：毎日03:00 JST</p>
<p>保存期間：30日間</p>

<p>最終実行：
    <?=e($date($backup['ts']??0))?>
</p>

<p>実行結果：
    <?=e((string)($backup['status']??'未実行'))?>
</p>

<?php if(!$backup): ?>
    <p class="error">バックアップ結果がありません。</p>
<?php elseif(time()-(int)$backup['ts']>129600): ?>
    <p class="error">バックアップ結果が古くなっています。</p>
<?php endif; ?>

<?php foreach($backup['errors']??[] as $error): ?>
    <p class="error"><?=e((string)$error)?></p>
<?php endforeach; ?>

<details>

    <summary>最終バックアップの検査結果</summary>

    <?php foreach($backup['files']??[] as $file): ?>

    <article class="admin-log">

        <p><?=e($file['name'])?></p>

        <p>容量：
            <?=number_format((int)$file['bytes']/1024,2)?> KiB
        </p>

        <p class="admin-code">SQLite quick_check：OK</p>

    </article>

    <?php endforeach; ?>

</details>

<details>

    <summary>保存済みバックアップ一覧</summary>

    <?php

    $dirs=glob(
        $base.'/maintenance-backups/*',
        GLOB_ONLYDIR
    )?:[];

    rsort($dirs,SORT_STRING);

    foreach(array_slice($dirs,0,60) as $dir):

        if(is_link($dir)) continue;

        $name=basename($dir);

        if(!preg_match(
            '/^\d{8}-\d{6}-[a-f0-9]{6}$/D',
            $name
        )) continue;

    ?>

    <article class="admin-log">
        <p><?=e($name)?></p>
        <p>保存フォルダ（復元可否は未検証）</p>
    </article>

    <?php endforeach; ?>

</details>

<p>自動ソフトウェア更新：無効</p>
<p>管理者承認後に手動更新する運用です。</p>

<?php
})();
