<?php
/**
 * Position de TVA d'un mois et état préparatoire à la déclaration : TVA collectée reportée, TVA sur achats par taux, arrêté du mois.
 * @var string $period  @var int|null $siteId  @var array $sites  @var array $position  @var array $byRate  @var array $collected  @var array|null $closing
 * @var int $anomalyCount  @var array $entrySites  @var bool $canManage  @var bool $canClose
 */
$p = $position;
$credit = $p['balance'] < 0;
$statement = [[t('vat.collected'), $p['collected_base'], $p['collected']]];
foreach ($byRate as $r) {
    $label = t('vat.purchases') . ' – ' . t('vat_regime.' . $r['regime']);
    if ($r['regime'] === 'taxable') {
        $label .= ' ' . format_number($r['vat_rate'], 2) . ' % – ' . t((int) $r['is_deductible'] ? 'vat.deductible' : 'vat.non_deductible');
    }
    $statement[] = [$label, (float) $r['net'], (float) $r['vat']];
}
if ($p['unspecified'] != 0.0) {
    $statement[] = [t('vat.purchases') . ' – ' . t('vat.unspecified'), $p['unspecified'], null];
}
$statement[] = [t('vat.total_deductible'), null, $p['deductible']];
$statement[] = [t('vat.total_non_deductible'), null, $p['non_deductible']];
$statement[] = [t($credit ? 'vat.credit' : 'vat.due'), null, abs($p['balance'])];
$siteName = $siteId !== null ? (string) (array_column($sites, 'name', 'id')[$siteId] ?? '') : t('common.all_sites');
$f = static fn (string $name, string $type, array $extra = []) => $view->partial('partials/field', $extra + [
    'name' => $name, 'labelKey' => 'fields.' . $name, 'type' => $type, 'value' => old($name),
]);
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="percent"></i></span>
        <div>
            <h1><?= e(t('nav.finance_vat')) ?></h1>
            <div class="page-title__meta"><span><?= e($period) ?> · <?= e($siteName) ?></span>
                <?php if ($closing !== null): ?><span class="badge badge--available"><?= e(t('vat.closed_by', ['date' => format_date($closing['closed_at'], true), 'name' => $closing['closer'] ?? '—'])) ?></span><?php endif; ?></div>
        </div>
    </div>
    <div class="page-header__actions">
        <?= $view->partial('finance/vat/_export', ['id' => 'vat-statement', 'report' => [
            'title' => t('vat.statement') . ' ' . $period, 'subtitle' => $siteName . ' · ' . t('vat.statement_note'),
            'headers' => [t('vat.heading'), t('vat.base'), t('vat.vat')], 'types' => ['text', 'money', 'money'], 'rows' => $statement,
        ]]) ?>
    </div>
</div>
<?= $view->partial('finance/vat/_nav', ['active' => 'index']) ?>

<form class="filters" method="get" action="<?= e(url('/finance/vat')) ?>">
    <div class="field"><label for="filter-period"><?= e(t('fields.period')) ?></label><input id="filter-period" type="month" name="period" class="input" value="<?= e($period) ?>" data-filter></div>
    <?= $view->partial('partials/site_filter', ['sites' => $sites, 'selected' => $siteId]) ?>
</form>

<?php if ($anomalyCount > 0): ?>
    <div class="alert alert--warning"><i data-lucide="alert-triangle"></i><span><?= e(t('vat.anomalies_count', ['count' => $anomalyCount])) ?>
        <a href="<?= e(url('/finance/vat/anomalies', ['from' => $period, 'to' => $period])) ?>"><?= e(t('vat.see_anomalies')) ?></a></span></div>
<?php endif; ?>

<div class="kpis kpis--compact">
    <div class="kpi" data-report-table="#vat-collected" data-report-icon="receipt" role="button" tabindex="0"><div class="kpi__label"><?= e(t('vat.collected')) ?></div><div class="kpi__value"><?= e(format_money($p['collected'])) ?></div></div>
    <div class="kpi" data-report-table="#vat-statement" data-report-icon="percent" role="button" tabindex="0"><div class="kpi__label"><?= e(t('vat.total_deductible')) ?></div><div class="kpi__value"><?= e(format_money($p['deductible'])) ?></div></div>
    <div class="kpi" data-report-table="#vat-statement" data-report-icon="percent" role="button" tabindex="0"><div class="kpi__label"><?= e(t('vat.total_non_deductible')) ?></div><div class="kpi__value"><?= e(format_money($p['non_deductible'])) ?></div></div>
    <div class="kpi kpi--hero" data-report-table="#vat-statement" data-report-icon="percent" role="button" tabindex="0"><div class="kpi__label"><?= e(t($credit ? 'vat.credit' : 'vat.due')) ?></div><div class="kpi__value"><?= e(format_money(abs($p['balance']))) ?></div></div>
</div>

<div class="grid grid--main-side">
    <div>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.statement')) ?></h2></div>
            <div class="table-wrap"><table class="table" id="vat-statement">
                <thead><tr><th><?= e(t('vat.heading')) ?></th><th class="num"><?= e(t('vat.base')) ?></th><th class="num"><?= e(t('vat.vat')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($statement as $n => [$label, $base, $vat]): ?>
                        <?php $strong = $n >= count($statement) - 3; ?>
                        <tr><td><?= $strong ? '<strong>' . e($label) . '</strong>' : e($label) ?></td><td class="num"><?= $base !== null ? e(format_money($base)) : '' ?></td>
                            <td class="num"><?= $vat !== null ? ($strong ? '<strong>' . e(format_money($vat)) . '</strong>' : e(format_money($vat))) : '—' ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="hint small"><?= e(t('vat.statement_note')) ?></p>
        </section>

        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.collected')) ?></h2></div>
            <p class="hint small"><?= e(t('vat.collected_hint')) ?></p>
            <?php if (field_error('cancel_reason')): ?><p class="error"><?= e(field_error('cancel_reason')) ?></p><?php endif; ?>
            <?php if ($collected === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
            <div class="table-wrap"><table class="table table--compact" id="vat-collected">
                <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.site_id')) ?></th><th class="num"><?= e(t('vat.base')) ?></th><th class="num"><?= e(t('vat.vat')) ?></th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($collected as $c): ?>
                        <tr>
                            <td><strong><?= e($c['reference']) ?></strong><br><span class="muted small"><?= e($c['author'] ?? '—') ?> · <?= e(format_date($c['created_at'], true)) ?><?= $c['note'] ? ' · ' . e($c['note']) : '' ?></span></td>
                            <td><?= e($c['site']) ?></td>
                            <td class="num"><?= e(format_money($c['base_amount'])) ?></td>
                            <td class="num"><?= e(format_money($c['vat_amount'])) ?></td>
                            <td class="num">
                                <?php if ($c['status'] === 'cancelled'): ?><span class="badge badge--neutral"><?= e(t('order_status.cancelled')) ?></span> <span class="muted small"><?= e($c['cancel_reason']) ?></span>
                                <?php elseif ($canManage): ?>
                                    <form method="post" action="<?= e(url('/finance/vat/collected/' . $c['id'] . '/cancel')) ?>" class="filters">
                                        <?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period) ?>">
                                        <input type="text" name="cancel_reason" class="input" maxlength="255" placeholder="<?= e(t('stock.cancel_reason')) ?>" aria-label="<?= e(t('stock.cancel_reason')) ?>" required>
                                        <button type="submit" class="btn btn--sm"><i data-lucide="ban"></i><?= e(t('common.cancel')) ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </section>
    </div>

    <div>
        <?php if ($canManage && $entrySites !== []): ?>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.collected_new')) ?></h2></div>
            <form method="post" action="<?= e(url('/finance/vat/collected')) ?>" class="form">
                <?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period) ?>">
                <?= $f('site_id', 'select', ['required' => true, 'options' => (count($entrySites) === 1 ? [] : ['' => '—']) + array_column($entrySites, 'name', 'id')]) ?>
                <?= $f('reference', 'text', ['required' => true, 'hint' => t('vat.collected_reference'), 'attrs' => ['maxlength' => 80]]) ?>
                <?= $f('base_amount', 'number', ['required' => true, 'labelKey' => 'vat.base', 'attrs' => ['min' => '0', 'step' => '0.01']]) ?>
                <?= $f('vat_amount', 'number', ['required' => true, 'labelKey' => 'vat.vat', 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?>
                <?= $f('note', 'text', ['attrs' => ['maxlength' => 255]]) ?>
                <div class="form-actions"><button type="submit" class="btn btn--primary"><i data-lucide="plus"></i><?= e(t('common.add')) ?></button></div>
            </form>
        </section>
        <?php endif; ?>

        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.closing')) ?></h2></div>
            <?php if ($closing !== null): ?>
                <dl class="dl">
                    <dt><?= e(t('vat.collected')) ?></dt><dd><?= e(format_money($closing['collected'])) ?></dd>
                    <dt><?= e(t('vat.total_deductible')) ?></dt><dd><?= e(format_money($closing['deductible'])) ?></dd>
                    <dt><?= e(t((float) $closing['balance'] < 0 ? 'vat.credit' : 'vat.due')) ?></dt><dd><strong><?= e(format_money(abs((float) $closing['balance']))) ?></strong></dd>
                    <?php if ($closing['note']): ?><dt><?= e(t('fields.note')) ?></dt><dd><?= e($closing['note']) ?></dd><?php endif; ?>
                </dl>
            <?php elseif ($canClose): ?>
                <p class="small"><?= e(t('vat.closing_hint')) ?></p>
                <form method="post" action="<?= e(url('/finance/vat/close')) ?>" class="form" data-confirm="<?= e(t('vat.closing_confirm', ['period' => $period])) ?>" data-confirm-kind="apply">
                    <?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period) ?>">
                    <?= $f('note', 'text', ['attrs' => ['maxlength' => 255]]) ?>
                    <button type="submit" class="btn btn--primary"><i data-lucide="lock"></i><?= e(t('vat.close', ['period' => $period])) ?></button>
                </form>
            <?php else: ?>
                <p class="empty"><?= e(t('vat.not_closable')) ?></p>
            <?php endif; ?>
        </section>
    </div>
</div>
