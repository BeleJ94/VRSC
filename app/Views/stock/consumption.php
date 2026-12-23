<?php
/** Consommation mensuelle comparée. @var string $group  @var int|null $siteId  @var array $sites  @var array $consumption {months, rows}  @var array $parts articles sortis par libellé */
$groupLabels = ['part_type' => t('stock.group.part_type'), 'project' => t('stock.group.project'), 'site' => t('stock.group.site'), 'equipment' => t('stock.group.equipment')];
$labelOf = static fn (string $l): string => $l === '' ? t('stock.unassigned') : ($group === 'part_type' ? t('part_type.' . $l) : $l);
$monthLabel = static fn (string $m): string => substr($m, 5, 2) . '/' . substr($m, 0, 4);
// Variation d'un mois sur le précédent, en fraction ; null quand le mois précédent est vide (pas de base de comparaison).
$trendOf = static fn (float $prev, float $cur): ?float => $prev > 0 ? round($cur / $prev - 1, 4) : null;
// Repère affiché : ▲ hausse (rouge, la dépense augmente), ▼ baisse (vert), = stable ; appuyé au-delà de 50 % de hausse.
$mark = static function (?float $t): string {
    if ($t === null) {
        return '<span class="cons-trend"></span>';
    }
    $pct = (int) round($t * 100);
    if ($pct === 0) {
        return '<span class="cons-trend cons-trend--flat">= 0 %</span>';
    }

    return '<span class="cons-trend cons-trend--' . ($pct > 0 ? 'up' : 'down') . ($pct > 50 ? ' is-strong' : '') . '">' . ($pct > 0 ? '▲' : '▼') . ' ' . abs($pct) . ' %</span>';
};
$months = $consumption['months'];
$rows = $consumption['rows'];
$monthTotals = array_fill_keys($months, 0.0);
// Le mois en cours n'est pas terminé : il n'est pas comparé au précédent.
$current = $months[count($months) - 1];
$cellMax = 0.0;
$spikes = 0;
foreach ($rows as $i => $r) {
    $prev = null;
    $rows[$i]['trends'] = [];
    $spike = false;
    foreach ($r['values'] as $m => $v) {
        $monthTotals[$m] += $v;
        $cellMax = max($cellMax, $v);
        if ($prev !== null) {
            $rows[$i]['trends'][$m] = $m === $current ? null : $trendOf($prev, $v);
            $spike = $spike || ($rows[$i]['trends'][$m] !== null && $rows[$i]['trends'][$m] > 0.5);
        }
        $prev = $v;
    }
    $rows[$i]['spike'] = $spike;
    $spikes += $spike ? 1 : 0;
}
$grand = array_sum($monthTotals);
$monthMax = max($monthTotals ?: [0.0]);
$n = count($months);
$totalTrends = [];
for ($k = 1; $k < $n; $k++) {
    $totalTrends[$months[$k]] = $months[$k] === $current ? null : $trendOf($monthTotals[$months[$k - 1]], $monthTotals[$months[$k]]);
}
$last = $months[$n - 2];
$trend = $totalTrends[$last] !== null ? (int) round($totalTrends[$last] * 100) : null;
$top = $rows[0] ?? null;
$siteName = t('common.all_sites');
foreach ($sites as $s) {
    $siteName = (int) $s['id'] === (int) $siteId ? $s['name'] : $siteName;
}
$query = static fn (array $over): string => url('/stock/consumption?' . http_build_query(array_filter($over + ['group' => $group, 'site_id' => $siteId], static fn ($v): bool => $v !== null && $v !== '')));
$tiles = [
    ['label' => t('stock.c_total'), 'value' => format_money($grand), 'hint' => t('stock.c_avg', ['v' => format_number($grand / $n, 0) . ' ' . currency_symbol()]), 'tone' => $grand > 0 ? '' : 'off', 'rows' => '', 'icon' => 'bar-chart-3'],
    ['label' => t('stock.c_last_month'), 'value' => format_money($monthTotals[$last]), 'hint' => $monthLabel($last) . ($trend !== null ? ' · ' . ($trend > 0 ? '▲ ' : ($trend < 0 ? '▼ ' : '= ')) . abs($trend) . ' %' : ''), 'tone' => $monthTotals[$last] > 0 ? ($trend !== null && $trend > 50 ? 'bad' : '') : 'off', 'rows' => '', 'icon' => 'calendar-check'],
    ['label' => t('stock.c_current'), 'value' => format_money($monthTotals[$current]), 'hint' => $monthLabel($current), 'tone' => $monthTotals[$current] > 0 ? '' : 'off', 'rows' => '', 'icon' => 'calendar-clock'],
    ['label' => t('stock.c_top'), 'value' => $top !== null ? $labelOf($top['label']) : '', 'hint' => $top !== null ? t('stock.c_share', ['pct' => (int) round($top['total'] / max($grand, 0.01) * 100)]) : '', 'tone' => $top !== null ? 'text' : 'off', 'rows' => 'top=1', 'icon' => 'trophy'],
    ['label' => t('stock.c_spikes'), 'value' => (string) $spikes, 'hint' => '', 'tone' => $spikes > 0 ? 'bad' : 'off', 'rows' => 'spike=1', 'icon' => 'trending-up'],
];

// Détail au clic (fenêtre avec export) : une ligne → ses articles ; une barre → les postes du mois.
$journal = static fn (string $from, ?string $to = null): string => url('/stock/journal?' . http_build_query(array_filter(['type' => 'out', 'from' => $from, 'to' => $to, 'site_id' => $siteId], static fn ($v): bool => $v !== null)));
$sign = static fn (?float $t): string => $t === null ? '' : ((int) round($t * 100) === 0 ? '= 0 %' : ($t > 0 ? '▲ ' : '▼ ') . abs((int) round($t * 100)) . ' %');
$reports = [];
foreach ($rows as $i => $r) {
    $list = $parts[$r['label']] ?? [];
    $reports['cons-row-' . $i] = ['title' => $labelOf($r['label']), 'subtitle' => t('stock.consumption') . ' · ' . $monthLabel($months[0]) . ' – ' . $monthLabel($current), 'icon' => 'package',
        'headers' => [t('fields.reference'), t('fields.name'), t('stock.c_issues'), t('fields.quantity'), t('fields.unit'), t('js.drill.value'), t('parts.share')],
        'types' => ['text', 'text', 'num', 'num', 'text', 'money', 'text'],
        'rows' => array_map(static fn (array $p): array => [$p['reference'], $p['name'], $p['moves'], $p['quantity'], $p['unit'], $p['amount'], (int) round($p['amount'] / max($r['total'], 0.01) * 100) . ' %'], $list),
        'page' => $journal($months[0] . '-01')];
}
foreach ($months as $m) {
    $reports['cons-month-' . $m] = ['title' => t('stock.consumption') . ' ' . $monthLabel($m), 'subtitle' => $groupLabels[$group] . ' · ' . $siteName, 'icon' => 'calendar',
        'headers' => [$groupLabels[$group], t('js.drill.value'), t('parts.share'), t('stock.c_var')],
        'types' => ['text', 'money', 'text', 'text'],
        'rows' => array_values(array_map(
            static fn (array $r): array => [$labelOf($r['label']), $r['values'][$m], (int) round($r['values'][$m] / max($monthTotals[$m], 0.01) * 100) . ' %', $sign($r['trends'][$m] ?? null)],
            array_filter($rows, static fn (array $r): bool => $r['values'][$m] > 0)
        )),
        'page' => $journal($m . '-01', date('Y-m-t', (int) strtotime($m . '-01')))];
    usort($reports['cons-month-' . $m]['rows'], static fn (array $a, array $b): int => $b[1] <=> $a[1]);
}

// Fiche PDF / Excel : mêmes chiffres, une colonne « Var. » après chaque mois (nombre au format pourcentage).
$headers = [$groupLabels[$group]];
$formats = [null];
$widths = [34];
$pdfWidths = ['*'];
foreach ($months as $k => $m) {
    array_push($headers, $monthLabel($m));
    array_push($formats, 'money');
    array_push($widths, 15);
    array_push($pdfWidths, 50);
    if ($k > 0) {
        array_push($headers, t('stock.c_var'));
        array_push($formats, 'trend');
        array_push($widths, 9);
        array_push($pdfWidths, 34);
    }
}
array_push($headers, t('stock.w_total'), t('parts.share'));
array_push($formats, 'money', 'pct');
array_push($widths, 16, 8);
array_push($pdfWidths, 54, 26);
$ordered = static function (array $values, array $trends) use ($months): array {
    $out = [];
    foreach ($months as $k => $m) {
        $out[] = $values[$m] != 0 ? $values[$m] : null;
        if ($k > 0) {
            $out[] = $trends[$m] ?? null;
        }
    }

    return $out;
};
$period = $monthLabel($months[0]) . ' – ' . $monthLabel($current);
$sheet = [
    'title' => t('stock.consumption'),
    'code' => $groupLabels[$group],
    'name' => $siteName,
    'subtitle' => $period,
    'landscape' => true,
    'currency' => currency_symbol(),
    'generated' => t('dashboard.report_generated', ['date' => format_date(date('Y-m-d H:i:s'), true), 'name' => $currentUser->name()]),
    'confidential' => t('js.drill.confidential'),
    'filename' => 'consommation-' . $group . '-' . date('Ymd'),
    'labels' => ['summary' => t('parts.sheet_summary'), 'kpis' => t('parts.sheet_kpis'), 'identity' => t('stock.c_reading'), 'none' => t('common.none'), 'total' => t('js.total'), 'contents' => t('parts.sheet_contents')],
    'kpis' => array_map(static fn (array $x): array => ['label' => $x['label'], 'value' => $x['tone'] === 'off' ? '—' : $x['value'], 'hint' => $x['tone'] === 'off' ? '' : str_replace(['▲ ', '▼ ', '= '], ['+', '−', ''], $x['hint'])], $tiles),
    'identity' => [
        [t('stock.group_by'), $groupLabels[$group]],
        [t('fields.site_id'), $siteName],
        [t('stock.c_period'), $period],
        [t('stock.c_var'), t('stock.c_legend')],
    ],
    'sections' => [[
        'title' => t('stock.c_monthly'),
        'headers' => $headers,
        'formats' => $formats,
        'widths' => $widths,
        'pdf_widths' => $pdfWidths,
        'landscape' => true,
        'rows' => array_map(static fn (array $r): array => array_merge([$labelOf($r['label'])], $ordered($r['values'], $r['trends']), [$r['total'], round($r['total'] / max($grand, 0.01), 4)]), $rows),
        'footer' => array_merge([t('js.total')], $ordered($monthTotals, $totalTrends), [$grand, null]),
    ]],
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="bar-chart-3"></i></span>
        <div><h1><?= e(t('stock.consumption')) ?></h1></div>
    </div>
    <?php if ($rows !== []): ?>
        <div class="page-header__actions">
            <button type="button" class="btn" data-sheet-export="pdf" data-sheet-source="cons-sheet"><i data-lucide="eye"></i><?= e(t('parts.sheet_pdf')) ?></button>
            <button type="button" class="btn" data-sheet-export="excel" data-sheet-source="cons-sheet"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
            <script type="application/json" id="cons-sheet"><?= json_for_html($sheet) ?></script>
        </div>
    <?php endif; ?>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'consumption']) ?>

<div class="risk-strip stk-strip">
    <?php foreach ($tiles as $tile): ?>
        <button type="button" class="edb-stat<?= $tile['tone'] !== '' ? ' edb-stat--' . e($tile['tone']) : '' ?>" data-report-table="#cons-table"<?= $tile['rows'] !== '' ? ' data-report-rows="' . e($tile['rows']) . '"' : '' ?> data-report-title="<?= e($tile['label']) ?>" data-report-icon="<?= e($tile['icon']) ?>"<?= $tile['tone'] === 'off' ? ' disabled' : '' ?>>
            <span><?= e($tile['label']) ?></span>
            <strong title="<?= e($tile['value']) ?>"><?= $tile['tone'] === 'off' ? '—' : e($tile['value']) ?></strong>
            <em<?= $tile['hint'] === '' || $tile['tone'] === 'off' ? ' hidden' : '' ?>><?= e($tile['hint']) ?></em>
        </button>
    <?php endforeach; ?>
</div>

<section class="card po-card">
    <form method="get" action="<?= e(url('/stock/consumption')) ?>" class="filters stk-filters">
        <nav class="chips po-chips" aria-label="<?= e(t('stock.group_by')) ?>">
            <?php foreach (\App\Repositories\StockAnalysisRepository::GROUPS as $g): ?>
                <a class="chip-btn" aria-pressed="<?= $g === $group ? 'true' : 'false' ?>" href="<?= e($query(['group' => $g])) ?>"><?= e($groupLabels[$g]) ?></a>
            <?php endforeach; ?>
        </nav>
        <input type="hidden" name="group" value="<?= e($group) ?>">
        <?php if (count($sites) > 1): ?>
            <div class="field">
                <label class="sr-only" for="c-site"><?= e(t('fields.site_id')) ?></label>
                <select id="c-site" name="site_id" class="input" data-autosubmit>
                    <option value=""><?= e(t('common.all_sites')) ?></option>
                    <?php foreach ($sites as $s): ?><option value="<?= e($s['id']) ?>"<?= (int) $siteId === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
    </form>
    <?php if ($rows === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <ol class="cons-bars" aria-label="<?= e(t('stock.c_monthly')) ?>">
        <?php foreach ($monthTotals as $m => $v): ?>
            <li class="<?= $m === $current ? 'is-current' : '' ?><?= $v > 0 ? ' is-open' : '' ?>"<?= $v > 0 ? ' role="button" tabindex="0" data-report="cons-month-' . e($m) . '" title="' . e(t('js.drill.detail')) . '"' : '' ?>>
                <b title="<?= e(format_money($v)) ?>"><?= $v > 0 ? e(format_number($v, 0) . ' ' . currency_symbol()) : '—' ?></b>
                <?= $mark($totalTrends[$m] ?? null) ?>
                <span class="cons-bars__bar"><i style="height: <?= e((int) round($v / max($monthMax, 0.01) * 100)) ?>%"></i></span>
                <em><?= e($monthLabel($m)) ?></em>
            </li>
        <?php endforeach; ?>
    </ol>
    <div class="table-wrap">
        <table class="table table--compact cons-table" id="cons-table">
            <thead><tr>
                <th><?= e($groupLabels[$group]) ?></th>
                <?php foreach ($months as $m): ?><th class="num"><?= e($monthLabel($m)) ?></th><?php endforeach; ?>
                <th class="num"><?= e(t('stock.w_total')) ?></th>
                <th><?= e(t('parts.share')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $i => $r): ?>
                <?php $share = (int) round($r['total'] / max($grand, 0.01) * 100); ?>
                <tr class="row-peek" tabindex="0" data-report="cons-row-<?= e($i) ?>" data-top="<?= $i === 0 ? '1' : '0' ?>" data-spike="<?= $r['spike'] ? '1' : '0' ?>">
                    <td class="nowrap"><?= e($labelOf($r['label'])) ?></td>
                    <?php foreach ($r['values'] as $m => $v): ?>
                        <td class="num nowrap"<?= $v > 0 ? ' style="background: rgba(31, 78, 121, ' . e(number_format($v / max($cellMax, 0.01) * 0.14, 3, '.', '')) . ')"' : '' ?>><?= $v != 0 ? e(format_money($v)) : '<span class="muted">—</span>' ?><?= array_key_exists($m, $r['trends']) ? ' ' . $mark($r['trends'][$m]) : '' ?></td>
                    <?php endforeach; ?>
                    <td class="num nowrap"><strong><?= e(format_money($r['total'])) ?></strong></td>
                    <td><div class="part-share"><div class="meter"><span style="width: <?= e((int) round($r['total'] / max((float) $rows[0]['total'], 0.01) * 100)) ?>%"></span></div><span class="muted small"><?= e($share) ?> %</span></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <th><?= e(t('stock.w_total')) ?></th>
                <?php foreach ($monthTotals as $m => $v): ?><th class="num nowrap"><?= $v > 0 ? e(format_money($v)) : '—' ?><?= array_key_exists($m, $totalTrends) ? ' ' . $mark($totalTrends[$m]) : '' ?></th><?php endforeach; ?>
                <th class="num nowrap"><?= e(format_money($grand)) ?></th>
                <th></th>
            </tr></tfoot>
        </table>
    </div>
    <p class="hint small"><?= e(t('stock.consumption_hint')) ?></p>
    <?php foreach ($reports as $id => $rep): ?><script type="application/json" id="<?= e($id) ?>"><?= json_for_html($rep) ?></script><?php endforeach; ?>
    <?php endif; ?>
</section>
