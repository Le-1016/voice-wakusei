<?php
(static function():void{
 $raw=@file_get_contents('/var/lib/kurenai/docker-security-summary.json',false,null,0,1048577);
 $r=is_string($raw)&&strlen($raw)<=1048576?json_decode($raw,true):null;
 $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
 $date=static fn($ts)=>(new DateTimeImmutable('@'.(int)$ts))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s');
 $labels=['CRITICAL'=>'重大','HIGH'=>'高','MEDIUM'=>'中','LOW'=>'低','UNKNOWN'=>'不明'];
 $fresh=is_array($r)&&is_int($r['ts']??null)&&$r['ts']<=time()+60&&time()-$r['ts']<=108000;
?>
<hr>
<h3><svg class="admin-feature-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="#FF0000" stroke-width="1.7" aria-hidden="true"><rect x="3" y="4" width="18" height="16"/><path d="M7 8h10M7 12h10M7 16h5"/></svg> Dockerイメージ脆弱性検査</h3>
<p>対象：Voice惑星のWebコンテナの元イメージ。毎日06:10 JST。自動更新なし。</p>
<?php if(!$fresh): ?><p class="error">未検査、または結果が古くなっています。</p>
<?php else: ?>
<p>最終検査：<?=$esc($date($r['ts']))?> JST</p>
<p>対象イメージ：<?=$esc(substr((string)($r['image']??''),0,19))?></p>
<?php if(empty($r['ok'])): ?><p class="error"><?=$esc($r['error']??'検査失敗')?>。検出件数は不明です。</p>
<?php else: ?>
<p>イメージ内OS：<?=$esc($r['os']??'不明')?></p>
<?php if(!empty($r['eol'])): ?><p class="error">OSサポート終了の可能性があります。</p><?php endif; ?>
<?php foreach($labels as $k=>$label): ?><p><?=$esc($label)?>：<?=number_format((int)($r['counts'][$k]??0))?> 件</p><?php endforeach; ?>
<details><summary>検出した脆弱性一覧（最大200件）</summary>
<?php foreach($r['rows']??[] as $v): ?><article class="admin-log"><p><?=$esc($labels[$v['severity']]??'不明')?> ／ <?=$esc($v['id'])?> ／ <?=$esc($v['package'])?></p><p>導入版：<?=$esc($v['installed'])?> ／ 修正版：<?=$esc($v['fixed']?:'情報なし')?></p></article><?php endforeach; ?>
<?php if(($r['total']??0)>200): ?><p>重大度順の先頭200件を表示しています。</p><?php endif; ?>
<?php if(($r['total']??0)===0): ?><p>今回の検査で既知の脆弱性は検出されませんでした。</p><?php endif; ?>
</details>
<?php endif; endif; ?>
<details><summary>検査履歴（直近30回）</summary>
<?php foreach(($r['history']??[]) as $h): ?><p><?=$esc($date($h['ts']))?> JST ／ <?=!empty($h['ok'])?number_format((int)$h['total']).' 件':'検査失敗'?> ／ <?=$esc(substr((string)$h['image'],0,19))?></p><?php endforeach; ?>
</details>
<p>件数はパッケージごとの検出件数です。コンテナ作成後の変更・ボリューム・ホストOSは対象外です。検出ゼロは安全の保証ではありません。</p>
<?php })(); ?>
