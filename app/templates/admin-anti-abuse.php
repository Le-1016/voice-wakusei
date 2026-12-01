<?php /* VOICE_WEB_DEFENSE_V1 */ require __DIR__."/admin-web-defense.php"; ?>
<?php
(static function(PDO $db): void {
    require_once __DIR__.'/../voice-anti-abuse.php';
    if(!function_exists('veAdmin')||!veAdmin($db))return;
    $rows=[];$counts=[];$available=false;
    try{
        $a=vaOpen();$q=$a->prepare('SELECT reason,SUM(hits) AS hits FROM va_events WHERE minute>=? GROUP BY reason');$q->execute([intdiv(time()-86400,60)*60]);
        $counts=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        $rows=$a->query('SELECT minute,uid,reason,hits FROM va_events ORDER BY minute DESC,uid DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
        $available=true;
    }catch(Throwable $ex){error_log('VOICE anti-abuse panel unavailable');}
?>
<h3><svg class="admin-feature-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#FF0000" stroke-width="1.7" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 8 9 10 5-2 9-5 9-10V6z"/><path d="m8 12 3 3 5-6"/></svg> VOICE ANTI-ABUSE / 荒らし防御</h3>
<p>チャット投稿防御：投稿間隔2秒／同じ部屋への同文45秒／30秒間に8投稿まで。</p>
<!-- VOICE_ANTI_ABUSE_V2 -->
<p>URL防御：1投稿3リンクまで／60秒間にURL付き投稿3回まで（HTTP・HTTPS・www）。</p>
<p>入室防御：未入室の部屋への入室試行は60秒間に6回まで。退室は制限しません。</p>
<!-- VOICE_ANTI_ABUSE_V3 -->
<p>登録防御：既存ブラウザIDがある場合、入力検証済みの登録試行を1時間3回まで。新規Cookieの強制発行なし。</p>
<p>部屋作成防御：入力検証済みの作成試行を10分5回まで。不可視制御文字17個以上の投稿は拒否。</p>
<?php if(!$available): ?><p class="error">検知ログを取得できません。</p><?php else: ?>
<p>直近24時間の投稿・入室拒否件数：<?=number_format(array_sum($counts))?> 件</p>
<?php foreach(['interval','duplicate','burst','url_count','url_rate','join_rate','room_create_rate','register_rate','invisible'] as $reason): ?>
<p><?=e(vaReason($reason))?>：<?=number_format((int)($counts[$reason]??0))?> 件</p>
<?php endforeach; ?>
<h4>直近の拒否記録（最大30行・1分単位で集約）</h4>
<?php if(!$rows): ?><p>記録なし</p><?php endif; ?>
<?php foreach($rows as $r): ?>
<article><p><?=e((new DateTimeImmutable('@'.(int)$r['minute']))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i'))?> ／ <?=((int)$r['uid']===-1?'未ログイン（集計）':'内部ID '.e((string)$r['uid']))?> ／ <?=e(vaReason($r['reason']))?> ／ <?=(int)$r['hits']?> 件</p></article>
<?php endforeach; ?>
<?php endif; ?>
<p>拒否記録に投稿本文・IP・端末IDは保存しません。自動永久BAN・強制削除なし。通報証拠は既存EVIDENCE BOTで保全します。</p>
<?php
})($db);
