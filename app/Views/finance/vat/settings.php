<?php
/** Paramètres fiscaux : taux de TVA et taux de change. @var array $rates  @var array $currencies  @var array $history  @var bool $canManage */
use App\Repositories\VatRepository;

$regimes = array_combine(VatRepository::REGIMES, array_map(static fn (string $r): string => t('vat_regime.' . $r), VatRepository::REGIMES));
$rateForm = static function (?array $rate) use ($regimes): void {
    $id = $rate['id'] ?? 'new'; ?>
    <form method="post" action="<?= e(url('/finance/vat/rates' . ($rate !== null ? '/' . $rate['id'] : ''))) ?>" class="rate-row">
        <?= csrf_field() ?>
        <input type="text" name="code" class="input" maxlength="20" required value="<?= e($rate['code'] ?? '') ?>" placeholder="<?= e(t('fields.code')) ?>" aria-label="<?= e(t('fields.code')) ?>" style="width: 7rem">
        <input type="text" name="name" class="input" maxlength="100" required value="<?= e($rate['name'] ?? '') ?>" placeholder="<?= e(t('fields.name')) ?>" aria-label="<?= e(t('fields.name')) ?>">
        <select name="regime" class="input" aria-label="<?= e(t('vat.regime')) ?>"><?php foreach ($regimes as $value => $label): ?><option value="<?= e($value) ?>"<?= ($rate['regime'] ?? 'taxable') === $value ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
        <input type="number" name="rate" class="input" min="0" max="100" step="0.01" value="<?= e($rate !== null ? (float) $rate['rate'] : '') ?>" placeholder="%" aria-label="<?= e(t('vat.rate')) ?>" style="width: 6rem">
        <label class="check" for="rate-active-<?= e($id) ?>"><input type="hidden" name="is_active" value="0"><input id="rate-active-<?= e($id) ?>" type="checkbox" name="is_active" value="1"<?= $rate === null || (int) $rate['is_active'] ? ' checked' : '' ?>> <?= e(t('fields.is_active')) ?></label>
        <button type="submit" class="btn btn--sm<?= $rate === null ? ' btn--primary' : '' ?>"><i data-lucide="<?= $rate === null ? 'plus' : 'save' ?>"></i><?= e(t($rate === null ? 'common.add' : 'common.save')) ?></button>
    </form>
<?php };
?>
<div class="page-header">
    <div class="page-title"><span class="page-title__icon"><i data-lucide="settings-2"></i></span>
        <div><h1><?= e(t('vat.settings')) ?></h1><div class="page-title__meta"><span><?= e(t('vat.settings_hint')) ?></span></div></div></div>
</div>
<?= $view->partial('finance/vat/_nav', ['active' => 'settings']) ?>

<section class="card">
    <div class="card__title"><h2><?= e(t('vat.rates')) ?></h2></div>
    <?php foreach (['code', 'name', 'rate'] as $name): ?><?php if (field_error($name)): ?><p class="error"><?= e(field_error($name)) ?></p><?php endif; ?><?php endforeach; ?>
    <?php if ($canManage): ?>
        <?php foreach ($rates as $rate) { $rateForm($rate); } ?>
        <h3 class="subhead"><?= e(t('vat.rate_new')) ?></h3>
        <?php $rateForm(null); ?>
    <?php else: ?>
        <ul><?php foreach ($rates as $rate): ?><li><strong><?= e($rate['code']) ?></strong> – <?= e($rate['name']) ?> (<?= e(t('vat_regime.' . $rate['regime'])) ?>, <?= e(format_number($rate['rate'], 2)) ?> %)</li><?php endforeach; ?></ul>
    <?php endif; ?>
    <p class="hint small"><?= e(t('vat.rates_hint')) ?></p>
</section>

<section class="card">
    <div class="card__title"><h2><?= e(t('vat.exchange_rates')) ?></h2></div>
    <?php foreach (['currency_code', 'valid_from', 'exchange_rate'] as $name): ?><?php if (field_error($name)): ?><p class="error"><?= e(field_error($name)) ?></p><?php endif; ?><?php endforeach; ?>
    <?php if ($canManage): ?>
    <form method="post" action="<?= e(url('/finance/vat/exchange-rates')) ?>" class="rate-row">
        <?= csrf_field() ?>
        <div class="field"><label for="x-date"><?= e(t('fields.valid_from')) ?></label><input id="x-date" type="date" name="valid_from" class="input" required max="<?= e(date('Y-m-d')) ?>" value="<?= e(old('valid_from', date('Y-m-d'))) ?>"></div>
        <div class="field"><label for="x-rate">1 <?= e(currency_code()) ?> =</label><input id="x-rate" type="number" name="exchange_rate" class="input" required min="0.000001" step="any" value="<?= e(old('exchange_rate')) ?>"></div>
        <div class="field"><label for="x-cur"><?= e(t('fields.currency_code')) ?></label><select id="x-cur" name="currency_code" class="input"><?php foreach ($currencies as $c): ?><option value="<?= e($c['code']) ?>"><?= e($c['code']) ?> – <?= e($c['name']) ?></option><?php endforeach; ?></select></div>
        <button type="submit" class="btn btn--primary"><i data-lucide="plus"></i><?= e(t('common.add')) ?></button>
    </form>
    <?php endif; ?>
    <?php if ($history === []): ?><p class="empty"><?= e(t('vat.no_exchange_rate')) ?></p><?php else: ?>
    <div class="table-wrap"><table class="table table--compact">
        <thead><tr><th><?= e(t('fields.valid_from')) ?></th><th><?= e(t('fields.currency_code')) ?></th><th class="num">1 <?= e(currency_code()) ?> =</th><th><?= e(t('approvals.actor')) ?></th></tr></thead>
        <tbody><?php foreach ($history as $h): ?><tr><td><?= e(format_date($h['valid_from'])) ?></td><td><?= e($h['currency_code']) ?></td><td class="num"><?= e(format_number($h['rate'], 4)) ?></td><td><?= e($h['author'] ?? '—') ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
    <p class="hint small"><?= e(t('vat.exchange_rates_hint')) ?></p>
</section>
