<?php
try { $vm=vmState(); } catch(Throwable $ex){ error_log($ex->getMessage()); $vm=null; }
?>
<section id="voice-maintenance-control" class="admin-panel">
<h3><?=function_exists('adminFeatureIcon')?adminFeatureIcon('メンテナンス'):''?> MAINTENANCE CONTROL</h3>
<?php if(!$vm): ?><p class="error">メンテナンス設定を取得できません。</p><?php else: ?>
<p>現在：<?=vmActive($vm)?'メンテナンス中':($vm['mode']==='scheduled' && (int)$vm['starts']>time()?'定期メンテナンス予約済み':'通常稼働')?></p>
<form method="post" action="/admin.php">
<input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="voice_maintenance_save">
<label>種別<select name="mode"><option value="off" <?=$vm['mode']==='off'?'selected':''?>>通常稼働・解除</option><option value="scheduled" <?=$vm['mode']==='scheduled'?'selected':''?>>定期メンテナンス（日時予約）</option><option value="emergency" <?=$vm['mode']==='emergency'?'selected':''?>>緊急メンテナンス（即時開始）</option></select></label>
<label>開始日時（JST・定期のみ）<input type="datetime-local" name="starts" value="<?=e(vmDate((int)$vm['starts'],'Y-m-d\TH:i'))?>"></label>
<label>終了日時（JST・定期のみ）<input type="datetime-local" name="ends" value="<?=e(vmDate((int)$vm['ends'],'Y-m-d\TH:i'))?>"></label>
<label>案内文<textarea name="message" maxlength="1000" rows="4"><?=e($vm['message'])?></textarea></label>
<label>管理者認証コード<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
<button>設定を保存</button>
</form>
<p>定期：指定期間のみ停止し、終了時刻に自動解除。緊急：手動解除まで停止。</p>
<p>通常のバックアップ・更新検査BOTは、サイトを自動停止しません。</p>
<?php endif; ?>
</section><hr>
