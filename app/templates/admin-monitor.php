<?php

(static function(): void {

    $path='/var/lib/kurenai/monitor.sqlite';

    if(!is_file($path)){
        echo '<p>アクセス監視データがありません。</p>';
        return;
    }

    try {

        $monitor=new PDO(
            'sqlite:'.$path,
            null,null,
            [
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY
            ]
        );

        $monitor->exec('PRAGMA busy_timeout=3000');

        $rows=$monitor->query(
            'SELECT * FROM samples ORDER BY ts DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);

        if(!$rows){
            echo '<p>監視結果がありません。</p>';
            return;
        }

        $latest=$rows[0];

        $r=json_decode(
            $latest['payload'],true,512,JSON_THROW_ON_ERROR
        );

    }catch(Throwable $ex){
        error_log($ex->getMessage());
        echo '<p class="error">監視情報取得失敗</p>';
        return;
    }

    $date=static function(int $ts): string {
        return (new DateTimeImmutable('@'.$ts))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))
            ->format('Y/m/d H:i:s');
    };

?>

<h3><?=adminFeatureIcon('VOICE ACCESS MONITOR')?> VOICE ACCESS MONITOR</h3>

<p>自動監視間隔：5分</p>

<p>最終確認：<?=e($date((int)$latest['ts']))?></p>

<?php if(time()-(int)$latest['ts']>900): ?>
<p class="error">監視データの更新が停止しています。</p>
<?php endif; ?>

<p>アクセス数：<?=(int)$r['total']?></p>

<p>認証試行数：
    <?=e((string)($r['auth_attempts']??'取得失敗'))?>
</p>

<p>HTTP 403：<?=(int)$r['403']?></p>
<p>HTTP 404：<?=(int)$r['404']?></p>
<p>HTTP 429：<?=(int)$r['429']?></p>
<p>HTTP 5xx：<?=(int)$r['5xx']?></p>

<?php foreach($r['alerts'] as $alert): ?>
<p class="error"><?=e($alert)?></p>
<?php endforeach; ?>

<?php if(!$r['alerts']): ?>
<p class="admin-code">監視基準を超えた異常なし</p>
<?php endif; ?>

<details>
    <summary>アクセス監視履歴</summary>

    <?php foreach($rows as $row): ?>

    <?php $d=json_decode($row['payload'],true); ?>

    <article class="admin-log">
        <small><?=e($date((int)$row['ts']))?></small>
        <p>アクセス数：<?=(int)$d['total']?></p>

        <?php foreach($d['alerts'] as $alert): ?>
        <p class="error"><?=e($alert)?></p>
        <?php endforeach; ?>
    </article>

    <?php endforeach; ?>

</details>

<hr>

<?php
})();
