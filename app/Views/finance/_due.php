<?php
/** Pastille d'échéance d'une facture impayée : en retard de N j, ou due sous peu. @var array $invoice */
if ((float) $invoice['unpaid'] <= 0.005) {
    return;
}
$late = (int) $invoice['overdue_days'];
?>
<?php if ($late > 0): ?>
    <br><span class="badge badge--critical"><?= e(t('finance.due_late_by', ['days' => $late])) ?></span>
<?php elseif ($late >= -\App\Repositories\FinanceRepository::DUE_SOON_DAYS): ?>
    <br><span class="badge badge--high"><?= e($late === 0 ? t('finance.due_today') : t('finance.due_in', ['days' => -$late])) ?></span>
<?php endif; ?>