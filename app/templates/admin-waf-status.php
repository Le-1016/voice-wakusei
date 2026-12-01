<?php
(static function(PDO $db,string $view): void {
    if(!function_exists('veAdmin') || !veAdmin($db)) return;
    $raw=@file_get_contents('/var/lib/kurenai/waf-status.json',false,null,0,16385);
    $s=is_string($raw)&&strlen($raw)<=16384?json_decode($raw,true):null;
    $fresh=is_array($s)&&isset($s['ts'])&&time()-(int)$s['ts']>=-60&&time()-(int)$s['ts']<=180;
    $health=['healthy'=>'正常','starting'=>'起動中','unhealthy'=>'異常','none'=>'検査設定なし','unknown'=>'不明'];
?>
<h3><svg class="admin-feature-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#FF0000" stroke-width="1.7" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 8 9 10 5-2 9-5 9-10V6z"/><path d="m7 12 3 3 7-7"/></svg> Web攻撃防御<?= $view==='log'?'・通信拒否集計':'・稼働状況' ?></h3>
<?php if(!$fresh): ?><p class="error">監視結果未取得・更新停止</p><?php else: ?>
<p>防御コンテナ：<?=!empty($s['running'])?'稼働中':'停止中・未取得'?> ／ ヘルスチェック：<?=e($health[$s['health']??'unknown']??'不明')?></p>
<p>設定上の防御モード：<?=e(match($s['mode']??''){'On'=>'遮断','DetectionOnly'=>'検知のみ','Off'=>'停止',default=>'不明'})?></p>
<p>最終集計：<?=e((new DateTimeImmutable('@'.(int)$s['ts']))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s'))?> JST</p>
<?php if($view==='log'): ?>
<?php if(empty($s['ok'])): ?><p class="error">集計不可：ログ設定・コンテナ状態を確認してください。</p><?php else: ?>
<p>直近5分の観測件数：<?=number_format((int)($s['total']??0))?> 件</p>
<p>入口での403（転送なし）：<?=number_format((int)($s['edge403']??0))?> 件</p>
<p>転送ありの403：<?=number_format((int)($s['forward403']??0))?> 件</p>
<p>HTTP 429：<?=number_format((int)($s['limited']??0))?> 件 ／ HTTP 5xx：<?=number_format((int)($s['errors']??0))?> 件</p>
<?php if(!empty($s['truncated'])): ?><p class="error">ログ上限到達：一部の件数のみ表示</p><?php endif; ?>
<p>入口403は攻撃遮断の参考値で、すべてが攻撃とは限りません。試験アクセスを含み、ログ回転で欠落する場合があります。</p>
<?php endif; endif; endif; ?>
<p>防御経路：127.0.0.1:8083（試験用）。従来の8082はこの防御を経由しません。IP自動BANは無効。</p>
<?php if($view==='ban'): ?><p>通信拒否件数は「セキュリティログ」で確認できます。</p><?php endif; ?>
<?php })($db,($voiceWafView??'log')); ?>

<?php /* VOICE_TRAFFIC_PANEL_V1 */ if (($voiceWafView??"log")==="ban") require __DIR__."/admin-traffic-status.php"; ?>
