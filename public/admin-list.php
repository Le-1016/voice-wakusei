<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['httponly'=>true,'secure'=>true,'samesite'=>'Lax','path'=>'/']);
session_start();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
require_once __DIR__.'/../app/admin-totp.php';
adminTotpGuard($db);
$uid=filter_var($_SESSION['uid']??null,FILTER_VALIDATE_INT);
$q=$db->prepare("SELECT 1 FROM users WHERE id=? AND public_id=0 AND role='admin'");
$q->execute([$uid===false?-1:$uid]);
if(!$q->fetchColumn()){http_response_code(404);exit;}
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
date_default_timezone_set('Asia/Tokyo');
$tab=$_GET['tab']??'accounts';
if(!is_string($tab)||!in_array($tab,['accounts','rooms','reports'],true))$tab='accounts';
$search=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,100):'';
$where='';$args=[];
if($tab==='accounts'){
 $table='users';$fields='id,public_id,nickname,created,bio,status_message,name_color,presence,role';$order='public_id ASC,id ASC';
 if($search!==''){$where=" WHERE (instr(nickname,?)>0 OR instr(printf('%06d',public_id),?)>0)";$args=[$search,$search];}
}elseif($tab==='rooms'){
 $table='rooms';$fields='id,name,owner,capacity,created';$order='id DESC';$where=' WHERE official=0';
 if($search!==''){$where.=' AND instr(name,?)>0';$args=[$search];}
}else{
 $table='reports';$fields='id,reporter_code,target_code,target_name,reason,detail,created,status';$order="CASE status WHEN 'pending' THEN 0 ELSE 1 END,id DESC";
 if($search!==''){$where=' WHERE (instr(target_name,?)>0 OR instr(target_code,?)>0 OR instr(reason,?)>0)';$args=[$search,$search,$search];}
}
$q=$db->prepare('SELECT COUNT(*) FROM '.$table.$where);$q->execute($args);$total=(int)$q->fetchColumn();
$pages=max(1,(int)ceil($total/6));$raw=filter_var($_GET['page']??1,FILTER_VALIDATE_INT);$page=max(1,min($pages,$raw===false?1:$raw));
$q=$db->prepare('SELECT '.$fields.' FROM '.$table.$where.' ORDER BY '.$order.' LIMIT 6 OFFSET '.(($page-1)*6));$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
function vlUrl(string $tab,string $search,int $page):string{return '/admin-list.php?'.http_build_query(['tab'=>$tab,'q'=>$search,'page'=>$page]);}
function vlDate($ts):string{return date('Y/m/d H:i',(int)$ts);}
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ADMINISTRATION / LIST</title><link rel="stylesheet" href="/assets/voice-admin-list.css?v=1"></head><body><main>
<h1>ADMINISTRATION</h1><p><a href="/admin.php">管理画面に戻る</a></p>
<nav aria-label="管理一覧"><?php foreach(['accounts'=>'アカウント管理','rooms'=>'チャット部屋管理','reports'=>'通報管理'] as $k=>$label):?><a <?= $tab===$k?'aria-current="page"':'' ?> href="<?=e(vlUrl($k,'',1))?>"><?=e($label)?></a><?php endforeach;?></nav>
<form method="get"><input type="hidden" name="tab" value="<?=e($tab)?>"><label>検索<input name="q" maxlength="100" value="<?=e($search)?>"></label><button>検索</button></form>
<p><?= $total ?>件 ／ <?= $page ?> / <?= $pages ?> ページ</p>
<?php foreach($rows as $r):?><article><details><summary><?php if($tab==='accounts'):?> <span class="red"><?=e($r['public_id']===null?'未設定':sprintf('%06d',(int)$r['public_id']))?></span> <?=e($r['nickname'])?><?php elseif($tab==='rooms'):?><?=e($r['name'])?> ／ ID <?= (int)$r['id'] ?><?php else:?>#<?= (int)$r['id'] ?> <?=e($r['target_name'])?> ／ <?= $r['status']==='pending'?'未対応':'対応済み' ?><?php endif;?></summary>
<?php if($tab==='accounts'):?>
<img class="avatar" src="/avatar.php?uid=<?=(int)$r['id']?>" alt="プロフィール画像" loading="lazy">
<dl><dt>登録日時</dt><dd><?=e(vlDate($r['created']))?></dd><dt>自己紹介</dt><dd><?=nl2br(e($r['bio']))?></dd><dt>ステータスメッセージ</dt><dd><?=nl2br(e($r['status_message']))?></dd><dt>ニックネームカラー</dt><dd><?=e($r['name_color'])?></dd><dt>設定された状態</dt><dd><?=e($r['presence'])?></dd><dt>最終確認IP</dt><dd>未取得（信頼できる取得経路未確認）</dd></dl>
<a href="/admin.php?panel=accounts#accounts">既存のアカウント操作へ</a>
<?php elseif($tab==='rooms'):?><dl><dt>定員</dt><dd><?=(int)$r['capacity']?></dd><dt>登録日時</dt><dd><?=e(vlDate($r['created']))?></dd></dl><a href="/rooms.php?room=<?=(int)$r['id']?>">部屋を開く</a>
<?php else:?><dl><dt>通報日時</dt><dd><?=e(vlDate($r['created']))?></dd><dt>通報者</dt><dd><?=e($r['reporter_code'])?></dd><dt>対象者</dt><dd><?=e($r['target_code'])?></dd><dt>理由</dt><dd><?=e($r['reason'])?></dd><dt>詳細</dt><dd><?=nl2br(e($r['detail']))?></dd></dl><a href="/admin.php?panel=reports#reports">既存の通報操作へ</a><?php endif;?>
</details></article><?php endforeach;?>
<?php if(!$rows):?><p>該当する項目はありません。</p><?php endif;?>
<nav aria-label="ページ切り替え"><?php if($page>1):?><a href="<?=e(vlUrl($tab,$search,$page-1))?>">前へ</a><?php endif;?><?php $nums=array_unique(array_merge([1],range(max(1,$page-2),min($pages,$page+2)),[$pages]));$prev=0;foreach($nums as $n):if($prev&&$n>$prev+1):?>…<?php endif;?><a <?= $n===$page?'aria-current="page"':'' ?> href="<?=e(vlUrl($tab,$search,$n))?>"><?=$n?></a><?php $prev=$n;endforeach;?><?php if($page<$pages):?><a href="<?=e(vlUrl($tab,$search,$page+1))?>">次へ</a><?php endif;?></nav>
</main></body></html>
