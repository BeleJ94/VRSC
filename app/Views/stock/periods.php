<?php
/**
 * Clôtures mensuelles, vue de pilotage : chiffres clés (clic = détail en fenêtre) puis une grille magasins × mois —
 * mois clôturé (verrou, valeur figée, lien vers l'état de stock) ou ouvert (bouton « Clôturer » sur le plus ancien).
 * Une période clôturée est verrouillée, ses soldes sont figés.
 * @var array $periods  une ligne par magasin et par mois (closed_at nul = ouverte ; value = stock figé à la clôture)  @var bool $canClose
 */
$months = array_values(array_unique(array_column($periods, 'period')));
sort($months);
$grid = [];
foreach ($periods as $row) {
    $grid[$row['site']][$row['period']] = $row;
}
$closed = array_values(array_filter($periods, static fn (array $r): bool => $r['closed_at'] !== null));
$open = array_values(array_filter($periods, static fn (array $r): bool => $r['closed_at'] === null));
// Stock figé : celui du dernier mois clôturé (tous magasins du périmètre).
$lastMonth = $closed === [] ? null : max(array_column($closed, 'period'));
$upToDate = count(array_filter($grid, static fn (array $cells): bool => array_filter($cells, static fn (array $r): bool => $r['closed_at'] === null) === []));
$frozen = array_sum(array_map(static fn (array $r): float => $r['period'] === $lastMonth ? (float) ($r['value'] ?? 0) : 0.0, $closed));
$latest = null;
foreach ($closed as $r) {
    if ($latest === null || $r['closed_at'] > $latest['closed_at']) {
        $latest = $r;
    }
}
$label = static fn (string $period): string => substr($period, 5, 2) . '/' . substr($period, 0, 4);
$pct = $periods === [] ? 0 : (int) round(count($closed) / count($periods) * 100);
// Détail des chiffres (fenêtre avec export) : toutes les périodes, les ouvertes, les clôturées.
$report = static function (string $id, string $title, array $rows) use ($label): array {
    usort($rows, static fn (array $a, array $b): int => [$a['site'], $b['period']] <=> [$b['site'], $a['period']]);

    return ['id' => $id, 'title' => $title, 'subtitle' => '', 'icon' => 'lock', 'linkLabel' => t('stock.statement'),
        'headers' => [t('fields.site_id'), t('fields.period'), t('fields.status'), t('stock.closed_by'), t('stock.closed_on'), t('stock.frozen_value')],
        'types' => ['text', 'text', 'text', 'text', 'text', 'money'],
        'rows' => array_map(static fn (array $r): array => [$r['site'], $label($r['period']), t($r['closed_at'] !== null ? 'stock.period_closed' : 'stock.period_open'), (string) ($r['closed_by_name'] ?? ''),
            $r['closed_at'] !== null ? format_date($r['closed_at'], true) : '', $r['closed_at'] !== null ? round((float) ($r['value'] ?? 0), 2) : ''], $rows),
        'links' => array_map(static fn (array $r): string => url('/stock', ['site_id' => $r['site_id'], 'period' => $r['period']]), $rows)];
};
$reports = ['per-rep' => $report('per-rep', t('stock.periods'), $periods), 'per-rep-open' => $report('per-rep-open', t('stock.periods_open'), $open), 'per-rep-closed' => $report('per-rep-closed', t('stock.periods_closed'), $closed)];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="lock"></i></span>
        <div><h1><?= e(t('stock.periods')) ?></h1></div>
    </div>
    <?php if ($periods !== []): ?>
        <div class="page-header__actions">
            <button type="button" class="btn" data-static-export="excel" data-export-source="per-rep"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
            <button type="button" class="btn" data-static-export="pdf" data-export-source="per-rep"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
        </div>
    <?php endif; ?>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'periods']) ?>
<?php if (field_error('period')): ?><p class="tr-note"><i data-lucide="triangle-alert"></i><?= e(field_error('period')) ?></p><?php endif; ?>

<?php if ($periods === []): ?>
    <section class="card"><p class="empty"><?= e(t('common.none')) ?></p></section>
<?php else: ?>
    <?php foreach ($reports as $rep): ?>
        <?php if ($rep['rows'] !== []): ?><script type="application/json" id="<?= e($rep['id']) ?>"><?= json_for_html($rep) ?></script><?php endif; ?>
    <?php endforeach; ?>
    <div class="risk-strip stk-strip">
        <div class="edb-stat edb-stat--progress"<?= $closed !== [] ? ' data-report="per-rep-closed" role="button" tabindex="0"' : '' ?>>
            <span><?= e(t('stock.periods_closed')) ?></span><strong><?= e(count($closed)) ?> <small class="muted">/ <?= e(count($periods)) ?></small></strong>
            <div class="meter<?= $pct === 100 ? ' meter--good' : '' ?>"><span style="width: <?= e($pct) ?>%"></span></div>
        </div>
        <div class="edb-stat<?= $open !== [] ? ' edb-stat--warn' : ' edb-stat--off' ?>"<?= $open !== [] ? ' data-report="per-rep-open" role="button" tabindex="0"' : '' ?>>
            <span><?= e(t('stock.periods_open')) ?></span><strong><?= $open !== [] ? e(count($open)) : '—' ?></strong>
        </div>
        <div class="edb-stat<?= $upToDate === count($grid) ? '' : ' edb-stat--warn' ?>"<?= $open !== [] ? ' data-report="per-rep-open" role="button" tabindex="0"' : '' ?>>
            <span><?= e(t('stock.sites_up_to_date')) ?></span><strong><?= e($upToDate) ?> <small class="muted">/ <?= e(count($grid)) ?></small></strong>
        </div>
        <div class="edb-stat<?= $frozen > 0 ? '' : ' edb-stat--off' ?>"<?= $frozen > 0 ? ' data-report="per-rep-closed" role="button" tabindex="0"' : '' ?>>
            <span><?= e(t('stock.frozen_value')) ?></span><strong><?= $frozen > 0 ? e(format_money($frozen)) : '—' ?></strong><?php if ($frozen > 0): ?><em><?= e($label((string) $lastMonth)) ?></em><?php endif; ?>
        </div>
        <div class="edb-stat<?= $latest !== null ? '' : ' edb-stat--off' ?>"<?= $latest !== null ? ' data-report="per-rep-closed" role="button" tabindex="0"' : '' ?>>
            <span><?= e(t('stock.last_closing')) ?></span><strong><?= $latest !== null ? e(format_date($latest['closed_at'])) : '—' ?></strong><?php if ($latest !== null): ?><em><?= e($latest['closed_by_name']) ?></em><?php endif; ?>
        </div>
    </div>

    <section class="card po-card">
        <div class="table-wrap">
            <table class="table table--compact per-grid" data-no-dt>
                <thead>
                    <tr>
                        <th><?= e(t('fields.site_id')) ?></th>
                        <?php foreach ($months as $m): ?><th class="per-grid__month"><?= e($label($m)) ?></th><?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($grid as $site => $cells): ?>
                        <?php
                        $openMonths = array_keys(array_filter($cells, static fn (array $r): bool => $r['closed_at'] === null));
                        sort($openMonths);
                        $firstOpen = $openMonths[0] ?? null;
                        ?>
                        <tr>
                            <td><strong><?= e($site) ?></strong></td>
                            <?php foreach ($months as $m): ?>
                                <?php $cell = $cells[$m] ?? null; ?>
                                <td class="per-grid__cell">
                                    <?php if ($cell === null): ?>
                                        <span class="muted">—</span>
                                    <?php elseif ($cell['closed_at'] !== null): ?>
                                        <a class="per-cell per-cell--closed" href="<?= e(url('/stock', ['site_id' => $cell['site_id'], 'period' => $m])) ?>" title="<?= e(t('stock.closed_by')) ?> <?= e($cell['closed_by_name']) ?> · <?= e(format_date($cell['closed_at'], true)) ?>">
                                            <i data-lucide="lock"></i><span><?= e(t('stock.period_closed')) ?></span>
                                            <?php if ((float) ($cell['value'] ?? 0) > 0): ?><em><?= e(format_money($cell['value'])) ?></em><?php endif; ?>
                                        </a>
                                    <?php elseif ($m === $firstOpen && $canClose && $currentUser->canAt('stock.close', (int) $cell['site_id'])): ?>
                                        <form method="post" action="<?= e(url('/stock/periods')) ?>" class="per-cell per-cell--todo">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="site_id" value="<?= e($cell['site_id']) ?>">
                                            <input type="hidden" name="period" value="<?= e($m) ?>">
                                            <button type="submit" class="btn btn--sm btn--primary"><i data-lucide="lock"></i><?= e(t('stock.close')) ?></button>
                                        </form>
                                    <?php else: ?>
                                        <a class="per-cell per-cell--open" href="<?= e(url('/stock', ['site_id' => $cell['site_id'], 'period' => $m])) ?>">
                                            <i data-lucide="lock-open"></i><span><?= e(t('stock.period_open')) ?></span>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="muted small tr-hint"><?= e(t('stock.periods_subtitle')) ?></p>
    </section>
<?php endif; ?>
