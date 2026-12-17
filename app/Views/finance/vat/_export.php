<?php /** Export Excel / PDF d'un tableau déjà affiché. @var string $id  @var array $report {title, subtitle, headers, types, rows} */ ?>
<button type="button" class="btn" data-static-export="excel" data-export-source="<?= e($id) ?>"><i data-lucide="file-spreadsheet"></i><?= e(t('common.export_excel')) ?></button>
<button type="button" class="btn" data-static-export="pdf" data-export-source="<?= e($id) ?>"><i data-lucide="file-text"></i><?= e(t('common.export_pdf')) ?></button>
<script type="application/json" id="<?= e($id) ?>"><?= json_for_html($report) ?></script>
