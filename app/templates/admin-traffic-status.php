<?php
(static function(PDO $db): void {
    if(!function_exists('veAdmin') || !veAdmin($db)) return;
    $raw=@file_get_contents('/var/lib/kurenai/traffic-status.json',false,null,0,8193);
    $s=is_string($raw)&&strlen($raw)<=8192?json_decode($raw,true):null;
    $ok=is_array($s)&&!empty($s['ok'])&&isset($s['ts'])&&time()-(int)$s['ts']<=180&&time()-(int)$s['ts']>=-60;
?>
<details>
<summary>大量通信攻撃対策・通信頻度制限</summary>
<?php if(!$ok): ?><p class="error">集計未取得・更新停止</p><?php else: ?>
<p>設定ファイル上のモード：<?=e(match($s['mode']??''){'detect'=>'検知のみ','block'=>'遮断','unknown'=>'不明',default=>'不明'})?></p>
<p>導入時の設定：全体毎秒20件 ／ 瞬間増加40件 ／ 同時処理32件</p>
<p>最終集計：<?=e((new DateTimeImmutable('@'.(int)$s['ts']))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s'))?> JST</p>
<p>直近5分（1分ごとに集計）</p>
<p>観測通信：<?=number_format((int)$s['total'])?> 件 ／ 制限判定あり：<?=number_format((int)$s['evaluated'])?> 件</p>
<p>頻度超過（検知のみ）：<?=number_format((int)$s['reqdry'])?> 件</p>
<p>同時処理超過（検知のみ）：<?=number_format((int)$s['conndry'])?> 件</p>
<p>遅延対象（検知のみ）：<?=number_format((int)$s['delaydry'])?> 件</p>
<p>制限による実拒否：<?=number_format((int)$s['rejected'])?> 件</p>
<?php if(!empty($s['truncated'])): ?><p class="error">ログ上限到達：一部のみ集計</p><?php endif; ?>
<?php if(empty($s['total'])): ?><p>直近5分に集計対象の通信がありません。ログ設定停止との区別はできません。</p><?php endif; ?>
<?php endif; ?>
<p>超過は攻撃の確定ではありません。検知モードでは超過を理由に拒否しません。試験アクセスを含み、初回5分・ログ回転時は一部のみの集計となる場合があります。</p>
<p>対象：8083試験経路のみ。8082には適用されません。IP自動BANなし。</p>
</details>
<?php })($db); ?>
