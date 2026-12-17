<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Validator;
use App\Domain\Role;
use App\Repositories\UserRepository;
use App\Security\Auth;

final class UserService
{
    public const MIN_PASSWORD = 10;

    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
    ) {
    }

    private static function rules(bool $passwordRequired): array
    {
        return [
            'email' => 'required|email|max:190',
            'first_name' => 'required|string|max:80',
            'last_name' => 'required|string|max:80',
            'role' => 'required|in:' . implode(',', Role::values()),
            'locale' => 'required|in:fr,en',
            'all_sites' => 'bool',
            'can_export' => 'bool',
            'is_active' => 'bool',
            'site_ids' => 'array',
            'extra_roles' => 'array',
            'password' => ($passwordRequired ? 'required|' : '') . 'string|min:' . self::MIN_PASSWORD . '|max:200',
        ];
    }

    public function create(array $input): int
    {
        $data = $this->prepare($input, null);
        $this->assertMayGrant($data['role']);

        return $this->db->transaction(function () use ($data): int {
            $id = $this->users->create($data, password_hash((string) $data['password'], PASSWORD_DEFAULT));
            $this->users->syncSites($id, $data['site_ids']);
            $this->users->syncRoles($id, $data['extra_roles'], $this->auth->user()?->id);
            unset($data['password']);
            $this->logger->log('create', 'user', $id, null, null, $data, $data['email']);

            return $id;
        });
    }

    public function update(int $id, array $input): void
    {
        $data = $this->prepare($input, $id);
        $actor = $this->auth->user();
        if ($id === $actor?->id && (!$data['is_active'] || $data['role'] !== $actor->role->value)) {
            // Empêche un administrateur de se retirer ses propres droits par erreur.
            throw Validator::fail('role', 'self_lockout');
        }
        $this->db->transaction(function () use ($id, $data, $actor): void {
            $before = $this->users->find($id) ?? throw HttpException::notFound();
            $this->assertMayGrant($data['role']);
            $this->assertMayGrant((string) $before['role']);
            if ($id === $actor?->id && $actor->role === Role::SysAdmin && self::rightsOf($data) !== self::rightsOf($before)) {
                // Séparation : l'administrateur technique ne se donne pas lui-même un accès métier.
                throw Validator::fail('extra_roles', 'self_grant');
            }
            $this->users->update($id, $data);
            $this->users->syncSites($id, $data['site_ids']);
            $this->users->syncRoles($id, $data['extra_roles'], $this->auth->user()?->id);
            if ($data['password'] !== null) {
                $this->users->updatePassword($id, password_hash($data['password'], PASSWORD_DEFAULT));
            }
            $after = $data;
            $after['password'] = $data['password'] !== null ? 'changed' : null;
            unset($before['last_login_at']);
            $this->logger->log('update', 'user', $id, null, $before + ['password' => null], $after, $data['email']);
        });
    }

    /** Seul un administrateur complet crée, modifie ou nomme un administrateur complet. */
    private function assertMayGrant(string $role): void
    {
        $actor = $this->auth->user();
        if ($role === Role::Admin->value && $actor !== null && $actor->role !== Role::Admin) {
            throw Validator::fail('role', 'admin_reserved');
        }
    }

    /** Droits d'un compte, sous une forme comparable. */
    private static function rightsOf(array $user): array
    {
        $roles = array_map(static fn (array $r): string => $r['role'] . ':' . ($r['site_id'] ?? 'all'), $user['extra_roles']);
        $sites = array_map('intval', $user['site_ids']);
        sort($roles);
        sort($sites);

        return [$roles, $sites, (bool) $user['all_sites'], (bool) $user['can_export']];
    }

    /**
     * Fonctions supplémentaires saisies : lignes [role, site_id] (site vide = tous les sites), sans doublon.
     *
     * @return list<array{role: string, site_id: int|null}>
     */
    private static function normalizeRoles(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $role = is_array($row) ? (string) ($row['role'] ?? '') : '';
            if ($role === '') {
                continue;
            }
            if (Role::tryFrom($role)?->isAdministrative() ?? true) {
                throw Validator::fail('extra_roles', 'in');
            }
            $site = $row['site_id'] ?? null;
            $siteId = is_numeric($site) && (int) $site > 0 ? (int) $site : null;
            $out[$role . ':' . ($siteId ?? 'all')] = ['role' => $role, 'site_id' => $siteId];
        }

        return array_values($out);
    }

    private function prepare(array $input, ?int $id): array
    {
        $data = Validator::validate($input, self::rules($id === null));
        $data['email'] = mb_strtolower($data['email']);
        if ($this->users->emailExists($data['email'], $id)) {
            throw Validator::fail('email', 'unique');
        }
        $data['site_ids'] = array_values(array_unique(array_map('intval', $data['site_ids'])));
        if (!Role::from($data['role'])->isAdministrative() && !$data['all_sites'] && $data['site_ids'] === []) {
            throw Validator::fail('site_ids', 'required');
        }
        $data['extra_roles'] = self::normalizeRoles($data['extra_roles']);

        return $data;
    }
}
