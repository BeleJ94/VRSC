<?php
/** Où trouver un article : stock de chaque magasin du périmètre. @var string $q  @var array $rows */
$state = static function (array $r): string {
    if ((float) $r['available'] <= 0) {
        return 'out';
    }

    return (float) $r['quantity'] <= (float) $r['min_quantity'] ? 'low' : 'ok';
};
$totals = [];
$counts = ['ok' => 0, 'low' => 0, 'out' => 0];
$servedSites = [];
$transit = 0;
$hasLocation = false;
foreach ($rows as $i => $r) {
    $rows[$i]['state'] = $state($r);
    $counts[$rows[$i]['state']]++;
    $totals[$r['part_id']] = ($totals[$r['part_id']] ?? 0.0) + (float) $r['available'];
    if ((float) $r['available'] > 0) {
        $servedSites[$r['site_id']] = true;
    }
    $transit += (float) $r['in_transit'] > 0 ? 1 : 0;
    $hasLocation = $hasLocation || (string) $r['location'] !== '';
}
// Dans chaque article, le magasin le mieux fourni vient en premier.
usort($rows, static fn (array $a, array $b): int => [$a['reference'], (float) $b['available'], $a['site']] <=> [$b['reference'], (float) $a['available'], $b['site']]);
$stateLabels = ['ok' => t('stock.w_available'), 'low' => t('stock.w_low'), 'out' => t('stock.w_out')];
$report = ['title' => t('stock.where'), 'subtitle' => $q,
    'headers' => [t('fields.reference'), t('fields.name'), t('fields.site_id'), t('fields.location'), t('stock.w_qty'), t('stock.w_reserved'), t('stock.w_available'), t('stock.in_transit'), t('fields.status')],
    'types' => ['text', 'text', 'text', 'text', 'number', 'number', 'number', 'number', 'text'],
    'rows' => array_map(static fn (array $r): array => [$r['reference'], $r['name'], $r['site'], (string) $r['location'], (float) $r['quantity'], (float) $r['reserved'], (float) $r['available'], (float) $r['in_transit'], $stateLabels[$r['state']]], $rows)];
$tiles = [
    ['label' => t('stock.w_articles'), 'value' => count($totals), 'hint' => t('stock.w_lines', ['n' => count($rows)]), 'tone' => '', 'rows' => '', 'icon' => 'package'],
    ['label' => t('stock.w_sites'), 'value' => count($servedSites), 'hint' => '', 'tone' => count($servedSites) > 0 ? 'ok' : 'off', 'rows' => 'served=1', 'icon' => 'warehouse'],
    ['label' => t('stock.w_low'), 'value' => $counts['low'], 'hint' => '', 'tone' => $counts['low'] > 0 ? 'warn' : 'off', 'rows' => 'status=low', 'icon' => 'triangle-alert'],
    ['label' => t('stock.w_out'), 'value' => $counts['out'], 'hint' => '', 'tone' => $counts['out'] > 0 ? 'bad' : 'off', 'rows' => 'status=out', 'icon' => 'package-x'],
    ['label' => t('stock.in_transit'), 'value' => $transit, 'hint' => '', 'tone' => $transit > 0 ? '' : 'off', 'rows' => 'transit=1', 'icon' => 'truck'],
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="map-pin"></i></span>
        <div><h1><?= e(t('stock.where')) ?></h1></div>
    </div>
    <?php if ($rows !== []): ?><div class="page-header__actions"><?= $view->partial('finance/vat/_export', ['id' => 'stock-where-export', 'report' => $report]) ?></div><?php endif; ?>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'where']) ?>

<?php if ($rows !== []): ?>
<div class="risk-strip stk-strip">
    <?php foreach ($tiles as $tile): ?>
        <button type="button" class="edb-stat<?= $tile['tone'] !== '' ? ' edb-stat--' . e($tile['tone']) : '' ?>" data-report-table="#where-table"<?= $tile['rows'] !== '' ? ' data-report-rows="' . e($tile['rows']) . '"' : '' ?> data-report-title="<?= e($tile['label']) ?>" data-report-icon="<?= e($tile['icon']) ?>"<?= $tile['tone'] === 'off' ? ' disabled' : '' ?>>
            <span><?= e($tile['label']) ?></span>
            <strong><?= $tile['tone'] === 'off' ? '—' : e($tile['value']) ?></strong>
            <em<?= $tile['hint'] === '' ? ' hidden' : '' ?>><?= e($tile['hint']) ?></em>
        </button>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<section class="card po-card">
    <form method="get" action="<?= e(url('/stock/where')) ?>" class="filters stk-filters">
        <div class="field stk-search">
            <label class="sr-only" for="where-q"><?= e(t('stock.where_search')) ?></label>
            <i data-lucide="search"></i>
            <input id="where-q" class="input" type="search" name="q" value="<?= e($q) ?>" minlength="2" placeholder="<?= e(t('stock.where_search')) ?>" autocomplete="off" required<?= $rows === [] ? ' autofocus' : '' ?>>
        </div>
        <div class="field"><button type="submit" class="btn btn--primary"><i data-lucide="search"></i><?= e(t('common.search')) ?></button></div>
        <?php if ($rows !== []): ?>
            <nav class="chips po-chips" aria-label="<?= e(t('fields.status')) ?>" data-status-filter="#where-table">
                <a class="chip-btn" data-value="" aria-pressed="true" href="<?= e(url('/stock/where?q=' . rawurlencode($q))) ?>"><?= e(t('common.all')) ?> <b><?= e(count($rows)) ?></b></a>
                <?php foreach ($counts as $key => $n): ?>
                    <?php if ($n > 0): ?><a class="chip-btn" data-value="<?= e($key) ?>" aria-pressed="false" href="<?= e(url('/stock/where?q=' . rawurlencode($q))) ?>"><?= e($stateLabels[$key]) ?> <b><?= e($n) ?></b></a><?php endif; ?>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    </form>
    <?php if ($q === ''): ?>
        <p class="empty"><?= e(t('stock.where_hint')) ?></p>
    <?php elseif ($rows === []): ?>
        <p class="empty"><?= e(t('stock.where_none', ['q' => $q])) ?></p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--compact" id="where-table">
            <thead><tr>
                <th><?= e(t('fields.reference')) ?></th>
                <th><?= e(t('fields.site_id')) ?></th>
                <?php if ($hasLocation): ?><th><?= e(t('fields.location')) ?></th><?php endif; ?>
                <th class="num"><?= e(t('stock.w_qty')) ?></th>
                <th class="num"><?= e(t('stock.w_reserved')) ?></th>
                <th class="num"><?= e(t('stock.w_available')) ?></th>
                <th><?= e(t('stock.w_share')) ?></th>
                <th class="num"><?= e(t('stock.in_transit')) ?></th>
                <th><?= e(t('fields.status')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <?php $share = (int) round((float) $r['available'] / max($totals[$r['part_id']], 0.0001) * 100); ?>
                <tr data-status="<?= e($r['state']) ?>" data-served="<?= (float) $r['available'] > 0 ? '1' : '0' ?>" data-transit="<?= (float) $r['in_transit'] > 0 ? '1' : '0' ?>">
                    <td class="nowrap"><a href="<?= e(url('/parts/' . $r['part_id'])) ?>"><strong><?= e($r['reference']) ?></strong></a> <span class="muted small"><?= e($r['name']) ?></span></td>
                    <td class="nowrap"><?= e($r['site']) ?></td>
                    <?php if ($hasLocation): ?><td><?= (string) $r['location'] !== '' ? e($r['location']) : '—' ?></td><?php endif; ?>
                    <td class="num nowrap"><?= e(format_number($r['quantity'])) ?> <span class="muted small"><?= e($r['unit']) ?></span></td>
                    <td class="num"><?= (float) $r['reserved'] > 0 ? e(format_number($r['reserved'])) : '—' ?></td>
                    <td class="num"><strong class="<?= $r['state'] === 'out' ? 'tr-late' : '' ?>"><?= e(format_number($r['available'])) ?></strong></td>
                    <td><div class="part-share"><div class="meter"><span style="width: <?= e($share) ?>%"></span></div><span class="muted small"><?= e($share) ?> %</span></div></td>
                    <td class="num"><?= (float) $r['in_transit'] > 0 ? e(format_number($r['in_transit'])) : '—' ?></td>
                    <td><span class="<?= $r['state'] === 'ok' ? 'tr-ok' : ($r['state'] === 'out' ? 'tr-late' : 'badge badge--waiting_part') ?>"><?= e($stateLabels[$r['state']]) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
