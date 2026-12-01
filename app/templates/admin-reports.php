<?php /* VOICE_EVIDENCE_V1 */ require __DIR__."/voice-evidence-panel.php"; ?>
<?php

$reportCount=(int)$db->query('SELECT COUNT(*) FROM reports')->fetchColumn();
[$reportPage,$reportLast]=vapPage('reports_page',$reportCount);
$reportRows=$db->query("SELECT * FROM reports ORDER BY CASE WHEN status='pending' THEN 0 ELSE 1 END,id DESC LIMIT 6 OFFSET ".(($reportPage-1)*6))->fetchAll(PDO::FETCH_ASSOC);

$reportPending=(int)$db->query(
    "SELECT COUNT(*) FROM reports WHERE status='pending'"
)->fetchColumn();

?>

<details id="reports" <?=($panel==="reports")?"open":""?>>
    <summary><?=adminFeatureIcon('通報管理')?> 通報管理（<?=$reportPending?>件）</summary>
    <p><a href="/admin-warnings.php">警告履歴・警告管理</a></p>


    <?php if(!$reportRows): ?>
        <p>通報はありません。</p>
    <?php endif; ?>

    <?php foreach($reportRows as $report): ?>

    <article class="admin-report">

        <h3>通報 No.<?=sprintf('%06d',(int)$report['id'])?></h3>
        


        <p class="report-state">
            <?=$report['status']==='pending'?'未対応':'対応済み'?>
        </p>

        <p>日時：<?=date('Y/m/d H:i',(int)$report['created'])?></p>

        <p>通報対象：<?=e($report['target_name'])?></p>

        <p class="admin-code">
            <?=e($report['target_code'])?>
        </p>

        <p>通報者：<?=e($report['reporter_code'])?></p>

        <p>理由：<?=e($report['reason'])?></p>

        <p><?=nl2br(e($report['detail']))?></p>

        <?php if($report['evidence']!==null): ?>

        <p>保存された発言</p>

        <blockquote>
            <?=nl2br(e($report['evidence']))?>
        </blockquote>

        <?php endif; ?>

    <div class="vw-report-actions">
<h4>管理者対応</h4>

<a class="vw-report-level vw-report-purple"
href="/admin-warnings.php?report=<?=(int)$report['id']?>&amp;severity=1">
LEVEL 01 — 注意
</a>

<a class="vw-report-level vw-report-yellow"
href="/admin-warnings.php?report=<?=(int)$report['id']?>&amp;severity=2">
LEVEL 02 — 警告
</a>

<a class="vw-report-level vw-report-red"
href="/admin-warnings.php?report=<?=(int)$report['id']?>&amp;severity=3">
LEVEL 03 — 最終警告
</a>

<?php if($report['status']==='pending'): ?>
<form method="post" action="/admin-moderation.php">
<input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="resolve_report">
<input type="hidden" name="report_id" value="<?=(int)$report['id']?>">
<button class="vw-report-resolve">対応済みにする</button>
</form>
<?php endif; ?>
</div>
</article>

    <?php endforeach; ?>
    <?php vapNav('reports_page','reports',$reportPage,$reportLast,$reportCount); ?>

</details>
