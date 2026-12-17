<?php
/** Onglets du module Finance. @var string $active */
$tabs = [
    'index' => ['/finance', 'finance.overview'],
    'payments' => ['/finance/payments', 'finance.payments'],
    'invoices' => ['/finance/invoices', 'finance.invoices'],
    'vat' => ['/finance/vat', 'nav.finance_vat', 'vat.view'],
    'cash' => ['/finance/cash', 'finance.cash'],
    'reconciliation' => ['/finance/reconciliation', 'finance.reconciliation'],
    'reports' => ['/finance/reports', 'finance.reports'],
];
?>
<nav class="chips" aria-label="<?= e(t('nav.finance')) ?>">
    <?php foreach ($tabs as $key => [$path, $label]): ?>
        <?php if (isset($tabs[$key][2]) && !$currentUser->can($tabs[$key][2])) { continue; } ?>
        <a class="chip-btn" aria-pressed="<?= $key === $active ? 'true' : 'false' ?>" href="<?= e(url($path)) ?>"><?= e(t($label)) ?></a>
    <?php endforeach; ?>
</nav>
