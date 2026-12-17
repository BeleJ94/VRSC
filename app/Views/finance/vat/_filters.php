<?php
/** Filtres communs : mois de début, mois de fin, site. @var string $from  @var string $to  @var array $sites  @var int|null $siteId */
?>
<?php foreach (['from' => $from, 'to' => $to] as $name => $value): ?>
    <div class="field">
        <label for="filter-<?= e($name) ?>"><?= e(t($name === 'from' ? 'vat.from' : 'vat.to')) ?></label>
        <input id="filter-<?= e($name) ?>" type="month" name="<?= e($name) ?>" class="input" value="<?= e($value) ?>" data-filter>
    </div>
<?php endforeach; ?>
<?= $view->partial('partials/site_filter', ['sites' => $sites, 'selected' => $siteId]) ?>
