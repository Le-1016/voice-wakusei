<?php /* VOICE_WAF_STATUS_V1 */ require __DIR__."/admin-waf-status.php"; ?>
<?php
(static function(PDO $db): void {
    if(!function_exists('veAdmin')||!veAdmin($db))return;
    $path='/var/lib/kurenai/web-defense-summary.json';
    $raw=@file_get_contents($path,false,null,0,65537);
    $s=is_string($raw)&&strlen($raw)<=65536?json_decode($raw,true):null;
    $ok=is_array($s)&&isset($s['ts'],$s['mode'],$s['counts'])&&time()-(int)$s['ts']<=180&&time()-(int)$s['ts']>=-60;
    $labels=['secret'=>'秘密設定・リポジトリ探索','scanner'=>'未導入管理ツール探索','internal'=>'内部ディレクトリ・構成ファイル探索'];
?>
<h3><svg class="admin-feature-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#FF0000" stroke-width="1.7" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 8 9 10 5-2 9-5 9-10V6z"/><path d="M12 8v5m0 3v1"/></svg> 不正侵入検知・Web攻撃防御</h3>
<p>公開していないパスへの探索アクセスを検知します。対象通信の拒否は遮断モードのみ。IP単位のBANは実行しません。</p>
<?php if(!$ok): ?><p class="error">監視結果未取得、または更新停止</p><?php else: ?>
<p>設定状態：<?=e(match($s['mode']){'detect'=>'検知のみ','block'=>'対象パスの通信拒否','off'=>'停止',default=>'不明'})?></p>
<p>最終集計：<?=e((new DateTimeImmutable('@'.(int)$s['ts']))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s'))?> JST</p>
<?php if(!empty($s['truncated'])): ?><p class="error">ログ上限に到達しました。件数は一部のみです。</p><?php endif; ?>
<p>直近15分の探索アクセス（1分ごとに集計）</p>
<?php foreach($labels as $k=>$label): ?>
<p><?=e($label)?>：<?=number_format((int)($s['counts'][$k]['total']??0))?> 件 ／ HTTP 403：<?=number_format((int)($s['counts'][$k]['forbidden']??0))?> 件</p>
<?php endforeach; ?>
<?php endif; ?>
<p>HTTP 403には既存の拒否処理も含まれます。検知は侵入成功を意味しません。この探索検知と、試験経路のWeb攻撃防御は別の集計です。</p>
<?php
})($db);
