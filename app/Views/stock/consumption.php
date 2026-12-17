<?php
/** Consommation mensuelle comparée. @var string $group  @var int|null $siteId  @var array $sites  @var array $consumption {months, rows} */
$groupLabels = ['part_type' => t('stock.group.part_type'), 'project' => t('stock.group.project'), 'site' => t('stock.group.site'), 'equipment' => t('stock.group.equipment')];
$labelOf = static fn (string $l): string => $l === '' ? t('stock.unassigned') : ($group === 'part_type' ? t('part_type.' . $l) : $l);
$report = ['title' => t('stock.consumption'), 'subtitle' => $groupLabels[$group],
    'headers' => array_merge([$groupLabels[$group]], $consumption['months'], [t('stock.w_total')]),
    'types' => array_merge(['text'], array_fill(0, count($consumption['months']) + 1, 'money')),
    'rows' => array_map(static fn (array $r): array => array_merge([$labelOf($r['label'])], array_values($r['values']), [$r['total']]), $consumption['rows'])];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="bar-chart-3"></i></span>
        <div><h1><?= e(t('stock.consumption')) ?></h1><div class="page-title__meta"><span><?= e(t('stock.consumption_subtitle')) ?></span></div></div>
    </div>
    <div class="page-header__actions"><?= $view->partial('finance/vat/_export', ['id' => 'stock-consumption-export', 'report' => $report]) ?></div>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'consumption']) ?>
<section class="card">
    <form method="get" action="<?= e(url('/stock/consumption')) ?>" class="filters">
        <div class="field"><label for="c-group"><?= e(t('stock.group_by')) ?></label>
            <select id="c-group" name="group" class="input">
                <?php foreach (\App\Repositories\StockAnalysisRepository::GROUPS as $g): ?><option value="<?= e($g) ?>"<?= $g === $group ? ' selected' : '' ?>><?= e($groupLabels[$g]) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label for="c-site"><?= e(t('fields.site_id')) ?></label>
            <select id="c-site" name="site_id" class="input">
                <option value=""><?= e(t('common.all')) ?></option>
                <?php foreach ($sites as $s): ?><option value="<?= e($s['id']) ?>"<?= (int) $siteId === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><button type="submit" class="btn btn--primary"><i data-lucide="filter"></i><?= e(t('stock.w_filter')) ?></button></div>
    </form>
    <?php if ($consumption['rows'] === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e($groupLabels[$group]) ?></th><?php foreach ($consumption['months'] as $m): ?><th class="dt-right"><?= e($m) ?></th><?php endforeach; ?><th class="dt-right"><?= e(t('stock.w_total')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($consumption['rows'] as $r): $prev = null; ?>
                <tr><td><?= e($labelOf($r['label'])) ?></td>
                <?php foreach ($r['values'] as $v): ?>
                    <td class="dt-right"><?= $v != 0 ? e(format_money($v)) : '—' ?><?php if ($prev !== null && $prev > 0 && $v > $prev * 1.5): ?><br><span class="badge badge--breakdown">+<?= e(format_number(($v / $prev - 1) * 100, 0)) ?> %</span><?php endif; $prev = $v; ?></td>
                <?php endforeach; ?>
                <td class="dt-right"><strong><?= e(format_money($r['total'])) ?></strong></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint small"><?= e(t('stock.consumption_hint')) ?></p>
    <?php endif; ?>
</section>