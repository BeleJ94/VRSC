<?php
/** Sous-pages de la TVA. @var string $active */
$pages = [
    'index' => ['/finance/vat', 'vat.position'], 'journal' => ['/finance/vat/journal', 'vat.journal'], 'summary' => ['/finance/vat/summary', 'vat.summary'],
    'anomalies' => ['/finance/vat/anomalies', 'vat.anomalies'], 'settings' => ['/finance/vat/settings', 'vat.settings'],
];
?>
<?= $view->partial('finance/_tabs', ['active' => 'vat']) ?>
<nav class="segmented" aria-label="<?= e(t('nav.finance_vat')) ?>" style="margin-bottom: var(--space-4)">
    <?php foreach ($pages as $key => [$path, $label]): ?>
        <a class="segmented__link<?= $key === $active ? ' is-active' : '' ?>"<?= $key === $active ? ' aria-current="page"' : '' ?> href="<?= e(url($path)) ?>"><?= e(t($label)) ?></a>
    <?php endforeach; ?>
</nav>
