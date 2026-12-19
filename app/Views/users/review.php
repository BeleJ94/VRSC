<?php
/**
 * Revue des habilitations : un compte par ligne, avec ses droits effectifs et ses signalements. Exportable (Excel/PDF).
 * @var array $rows  @var string|null $flag  @var array<string, int> $counts  @var int $total
 */
use App\Domain\Role;
use App\Repositories\UserRepository;

$roleLabel = static fn (string $r): string => Role::tryFrom($r) !== null ? t(Role::from($r)->labelKey()) : $r;
$functions = static fn (?string $list): string => $list === null ? '' : implode(', ', array_map(static function (string $item) use ($roleLabel): string {
    [$role, $rest] = explode('@', $item, 2) + [1 => ''];

    return $roleLabel($role) . ' (' . ($rest === '*' || str_starts_with($rest, '* ') ? t('users.review_all_sites') . substr($rest, 1) : $rest) . ')';
}, explode(', ', $list)));
$scope = static fn (array $r): string => (int) $r['all_sites'] ? t('users.review_all_sites') : (string) ($r['sites'] ?? '—');
$login = static fn (array $r): string => $r['last_login_at'] === null ? t('users.review_never_logged') : format_date($r['last_login_at']) . ' (' . t('risk.days', ['n' => (int) $r['days_since_login']]) . ')';
$flagLabels = ['never' => t('users.flag_never'), 'dormant' => t('users.flag_dormant'), 'inactive' => t('users.flag_inactive'),
    'export' => t('users.flag_export'), 'delegated' => t('users.flag_delegated')];
$flagText = static fn (array $r): string => implode(', ', array_map(static fn (string $f): string => $flagLabels[$f], $r['flags']));
$flagBadge = ['inactive' => 'neutral', 'never' => 'waiting_part', 'dormant' => 'high', 'export' => 'maintenance', 'delegated' => 'maintenance'];
$report = ['title' => t('users.review'), 'subtitle' => t('users.review_subtitle', ['days' => UserRepository::DORMANT_DAYS]) . ' · ' . format_date(date('Y-m-d')),
    'headers' => [t('fields.name'), t('fields.email'), t('fields.role'), t('users.review_scope'), t('users.extra_roles'), t('users.review_delegations'), t('users.review_last_login'), t('users.review_flags')],
    'types' => array_fill(0, 8, 'text'),
    'rows' => array_map(static fn (array $r): array => [$r['name'], $r['email'], $roleLabel($r['role']), $scope($r), $functions($r['functions']),
        $functions($r['delegations']), $login($r), $flagText($r)], $rows)];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="shield-check"></i></span>
        <div><h1><?= e(t('users.review')) ?></h1><div class="page-title__meta"><span><?= e(t('users.review_subtitle', ['days' => UserRepository::DORMANT_DAYS])) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/users')) ?>"><i data-lucide="users"></i><?= e(t('nav.users')) ?></a>
        <a class="btn" href="<?= e(url('/activity', ['entity_type' => 'user'])) ?>"><i data-lucide="history"></i><?= e(t('users.review_history')) ?></a>
    </div>
</div>

<nav class="chips" aria-label="<?= e(t('users.review_flags')) ?>">
    <a class="chip-btn" aria-pressed="<?= $flag === null ? 'true' : 'false' ?>" href="<?= e(url('/users/review')) ?>"><?= e(t('common.all')) ?> <span class="muted">(<?= e((string) $total) ?>)</span></a>
    <?php foreach (UserRepository::REVIEW_FLAGS as $f): ?>
        <a class="chip-btn" aria-pressed="<?= $flag === $f ? 'true' : 'false' ?>" href="<?= e(url('/users/review', ['flag' => $f])) ?>"><?= e($flagLabels[$f]) ?> <span class="muted">(<?= e((string) $counts[$f]) ?>)</span></a>
    <?php endforeach; ?>
</nav>

<section class="card">
    <div class="card__title"><h2><?= e(t('users.review_accounts', ['count' => count($rows)])) ?></h2><div><?= $view->partial('finance/vat/_export', ['id' => 'users-review-export', 'report' => $report]) ?></div></div>
    <p class="muted small"><?= e(t('users.review_hint')) ?></p>
    <?php if ($rows === []): ?>
        <div class="empty-state"><i data-lucide="shield-check"></i><p><?= e(t('users.review_none')) ?></p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr>
                    <th><?= e(t('fields.name')) ?></th><th><?= e(t('fields.role')) ?></th><th><?= e(t('users.review_scope')) ?></th>
                    <th><?= e(t('users.extra_roles')) ?></th><th><?= e(t('users.review_delegations')) ?></th><th><?= e(t('users.review_last_login')) ?></th><th><?= e(t('users.review_flags')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><a href="<?= e(url('/users/' . $r['id'] . '/edit')) ?>"><strong><?= e($r['name']) ?></strong></a><br><span class="muted small"><?= e($r['email']) ?></span></td>
                        <td><?= e($roleLabel($r['role'])) ?></td>
                        <td class="small"><?= e($scope($r)) ?></td>
                        <td class="small"><?= e($functions($r['functions']) ?: '—') ?></td>
                        <td class="small"><?= e($functions($r['delegations']) ?: '—') ?></td>
                        <td class="small"><?= e($login($r)) ?></td>
                        <td><?php foreach ($r['flags'] as $f): ?><span class="badge badge--<?= e($flagBadge[$f]) ?>"><?= e($flagLabels[$f]) ?></span> <?php endforeach; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
