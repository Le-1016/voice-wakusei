<?php
(static function(): void {
    $raw=@file_get_contents('/var/lib/kurenai/os-security-summary.json',false,null,0,262145);
    $r=is_string($raw)&&strlen($raw)<=262144?json_decode($raw,true):null;
    $fresh=is_array($r)&&is_int($r['ts']??null)&&time()-$r['ts']<=108000&&$r['ts']<=time()+60;
    $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $statuses=['upgrade_available'=>'更新可能','upgrade_available_not_preferred'=>'優先設定の確認が必要','pending_attach'=>'Ubuntu Pro契約が必要','pending_enable'=>'対象サービスの有効化が必要','upgrade_unavailable'=>'契約条件により更新不可'];
    $sources=['standard-security'=>'通常セキュリティ更新','esm-apps'=>'拡張保守（アプリ）','esm-infra'=>'拡張保守（基盤）'];
?>
<hr>
<h3><svg class="admin-feature-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#FF0000" stroke-width="1.7" aria-hidden="true"><path d="M12 2 3 6v6c0 5 4 8 9 10 5-2 9-5 9-10V6z"/><path d="m8 12 3 3 5-6"/></svg> Ubuntuセキュリティ更新検査</h3>
<p>ホストOSの更新情報を毎日確認します。自動更新・再起動は実行しません。</p>
<?php if(!$fresh): ?><p class="error">検査未実行、または結果の更新が停止しています。</p>
<?php else: ?>
<p>最終検査：<?=$esc((new DateTimeImmutable('@'.$r['ts']))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s'))?> JST</p>
<?php if(empty($r['ok'])): ?><p class="error"><?=$esc($r['error']??'検査失敗')?>。更新件数は不明です。</p>
<?php else: ?>
<p>通常セキュリティ更新：<?=number_format((int)$r['counts']['num_standard_security_updates'])?> 件</p>
<p>拡張保守（アプリ）：<?=number_format((int)$r['counts']['num_esm_apps_updates'])?> 件</p>
<p>拡張保守（基盤）：<?=number_format((int)$r['counts']['num_esm_infra_updates'])?> 件</p>
<p>通常のその他の更新：<?=number_format((int)$r['counts']['num_standard_updates'])?> 件</p>
<details><summary>セキュリティ更新対象一覧（最大200件）</summary>
<?php foreach($r['updates'] as $u): ?>
<p><?=$esc($u['package'])?> ／ <?=$esc($u['version'])?> ／ <?=$esc($sources[$u['source']]??'不明')?> ／ <?=$esc($statuses[$u['status']]??'状態不明')?></p>
<?php endforeach; ?>
<?php if(($r['listed_total']??0)>200): ?><p>200件を超えるため一部のみ表示。</p><?php endif; ?>
<?php if(empty($r['updates'])): ?><p>一覧対象なし。</p><?php endif; ?>
</details>
<?php endif; ?>
<p>再起動要求ファイル：<?=!empty($r['reboot'])?'あり（管理者確認）':'なし'?></p>
<?php endif; ?>
<p>更新件数は脆弱性件数ではありません。Dockerイメージ内・第三者製ソフトの脆弱性検査は対象外です。</p>
<?php
})();
