<?php

(static function(): void {

    $path='/var/lib/kurenai/intel.sqlite';

    if(!is_file($path)){
        echo '<p>監視データがありません。</p>';
        return;
    }

    try {

        $intel=new PDO(
            'sqlite:'.$path,
            null,null,
            [
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY
            ]
        );

        $intel->exec('PRAGMA busy_timeout=5000');

        $feeds=$intel->query(
            'SELECT * FROM intel_feeds'
        )->fetchAll(PDO::FETCH_ASSOC);

        $history=$intel->query(
            'SELECT * FROM intel_history
             ORDER BY id DESC LIMIT 30'
        )->fetchAll(PDO::FETCH_ASSOC);

    }catch(Throwable $ex){
        error_log($ex->getMessage());
        echo '<p class="error">監視データの取得に失敗しました。</p>';
        return;
    }

    $names=[
        'VPNGATE'=>['VPN Gate — 筑波大学','30分'],
        'MULLVAD'=>['Mullvad VPN','6時間'],
        'VPN4'=>['X4BNet IPv4','6時間'],
        'VPN6'=>['X4BNet IPv6','6時間'],
        'PROXY'=>['ProxyScrape','30分'],
        'TOR'=>['Tor Project','30分']
    ];

    $indexed=array_column($feeds,null,'source');

    $date=static function(int $ts): string {
        if($ts<=0) return '未取得';

        return (new DateTimeImmutable('@'.$ts))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))
            ->format('Y/m/d H:i:s');
    };

?>

<h3><?=adminFeatureIcon('VOICE SECURITY BOT')?> VOICE SECURITY BOT</h3>

<p>GLOBAL VPN INTELLIGENCE</p>

<p>登録件数：
    <span class="admin-code">
        <?=number_format(array_sum(array_column($feeds,'total')))?>
    </span>
</p>

<p>監視情報源：<?=count($names)?>種類</p>

<p>自動更新確認間隔：30分</p>

<p>検知専用・自動BANなし</p>

<?php foreach($names as $key=>$info): ?>

<?php
    $r=$indexed[$key]??null;

    $state=match(true){
        !$r=>'未取得',
        $r['error']!==''=>'ERROR',
        (int)$r['updated']===0=>'未取得',
        (int)$r['updated']<time()-86400=>'期限切れ',
        default=>'OK'
    };
?>

<details class="admin-intel-source">

    <summary>
        <?=e($info[0])?>
        ／ <?=number_format((int)($r['total']??0))?>件
        ／ <span class="<?=$state==='OK'?'admin-code':'error'?>">
            <?=e($state)?>
        </span>
    </summary>

    <p>更新間隔：<?=e($info[1])?></p>

    <p>最終確認：
        <?=e($date((int)($r['checked']??0)))?>
    </p>

    <p>最終成功：
        <?=e($date((int)($r['updated']??0)))?>
    </p>

    <p>追加：+<?=number_format((int)($r['added']??0))?></p>

    <p>削除：-<?=number_format((int)($r['removed']??0))?></p>

    <?php if(!empty($r['error'])): ?>
        <p class="error"><?=e($r['error'])?></p>
    <?php endif; ?>

</details>

<?php endforeach; ?>

<details>

    <summary>BOT更新履歴</summary>

    <?php foreach($history as $r): ?>

    <article class="admin-log">

        <small><?=e($date((int)$r['ts']))?></small>

        <p class="admin-code"><?=e($r['source'])?></p>

        <p>
            <?=number_format((int)$r['total'])?>件
            ／ +<?=(int)$r['added']?>
            ／ -<?=(int)$r['removed']?>
        </p>

    </article>

    <?php endforeach; ?>

</details>

<?php

})();
