<?php
if(isset($GLOBALS['ve_panel_rendered'])||!defined('VE_COOKIE')||!isset($db)||!veAdmin($db))return;
$GLOBALS['ve_panel_rendered']=true;
$veR=$GLOBALS['ve_result']??[];$veN=$GLOBALS['ve_notice']??'';
?>
<link rel="stylesheet" href="/assets/voice-evidence.css?v=1">
<details id="voice-evidence-panel" <?=($veN!=="" || $veR)?"open":""?>>
<summary><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#ff0000" stroke-width="1.5" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 8 9 10 5-2 9-5 9-10V6z"/><path d="m8 12 3 3 5-6"/></svg> VOICE EVIDENCE BOT</summary>
<p>DEVICE INTELLIGENCE / DIGITAL EVIDENCE</p>
<p>新規通報を受付時に暗号化保全。端末IDはブラウザ単位・認証とは独立。アカウント検索で同一ブラウザIDの関連アカウントを表示。IP関連付け欄は準備済み（収集は無効）。<!-- VOICE_ANTI_ABUSE_V3 --></p>
<p>保全期間：端末・投稿関連付け90日／新規通報証拠180日／調査操作ログ365日。</p>
<?php if($veN!==''): ?><p><?=e($veN)?></p><?php endif; ?>
<form method="post" action="/admin.php#voice-evidence-panel">
<input type="hidden" name="action" value="voice_evidence_query">
<input type="hidden" name="csrf" value="<?=e((string)($_SESSION['csrf']??''))?>">
<label>調査種別<select name="mode"><option value="account">内部アカウントID</option><option value="device">DEVICE HASH ID（完全一致）</option><option value="report">通報ID・証拠閲覧</option><option value="export">通報ID・JSON出力</option></select></label>
<label>対象ID<input name="value" maxlength="64" required autocomplete="off"></label>
<label>管理者認証コード<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
<button type="submit">調査・証拠確認</button>
</form>
<?php if($veR): ?>
<p>検索結果はこの応答にのみ表示されます。端末一致は本人一致を意味しません。</p>
<pre class="ve-result"><?=e(json_encode($veR,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR))?></pre>
<?php endif; ?>
<p>※ JSON出力には個人に関連する情報が含まれる場合があります。必要な場合だけ安全な保管先へ保存してください。</p>
</details>
