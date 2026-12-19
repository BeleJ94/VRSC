<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

final class UserRepository extends Repository
{
    public const SORTABLE = [
        'name' => 'u.last_name',
        'email' => 'u.email',
        'role' => 'u.role',
        'is_active' => 'u.is_active',
        'last_login_at' => 'u.last_login_at',
    ];

    /**
     * Un utilisateur est visible s'il partage au moins un site du périmètre
     * (ou s'il est « tous sites » et que le périmètre est global).
     */
    private function visibility(): array
    {
        if ($this->scope->isAll()) {
            return ['1=1', []];
        }
        [$scopeSql, $params] = $this->scope->clause('us.site_id', 'uvis');

        return ["EXISTS (SELECT 1 FROM user_sites us WHERE us.user_id = u.id AND $scopeSql)", $params];
    }

    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$visSql, $params] = $this->visibility();
        $where = [];
        $filterParams = [];
        if (!empty($filters['role'])) {
            $where[] = 'u.role = :role';
            $filterParams['role'] = $filters['role'];
        }

        return $this->paginate(
            $dt,
            "u.id, u.email, u.first_name, u.last_name, CONCAT(u.first_name, ' ', u.last_name) AS name, u.role,
             u.all_sites, u.is_active, u.last_login_at,
             (SELECT GROUP_CONCAT(s.code ORDER BY s.code SEPARATOR ', ')
                FROM user_sites us2 JOIN sites s ON s.id = us2.site_id WHERE us2.user_id = u.id) AS sites",
            'users u',
            [$visSql],
            $params,
            $where,
            $filterParams,
            ['u.email', 'u.first_name', 'u.last_name'],
        );
    }

    /** Sans connexion depuis ce nombre de jours, un compte actif est signalé « dormant » dans la revue. */
    public const DORMANT_DAYS = 90;
    public const REVIEW_FLAGS = ['never', 'dormant', 'inactive', 'export', 'delegated'];

    /**
     * Revue des habilitations : pour chaque compte visible, profil, sites, fonctions par site, délégations en cours,
     * droit d'export, dernière connexion et signalements (jamais connecté, dormant, désactivé).
     */
    public function review(?string $flag = null): array
    {
        [$visSql, $params] = $this->visibility();
        $rows = $this->db->fetchAll(
            "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name, u.email, u.role, u.all_sites, u.can_export, u.is_active, u.last_login_at, u.created_at,
                    DATEDIFF(NOW(), u.last_login_at) AS days_since_login,
                    (SELECT GROUP_CONCAT(s.code ORDER BY s.code SEPARATOR ', ') FROM user_sites us2 JOIN sites s ON s.id = us2.site_id WHERE us2.user_id = u.id) AS sites,
                    (SELECT GROUP_CONCAT(CONCAT(ur.role, '@', COALESCE(s.code, '*')) ORDER BY ur.role, s.code SEPARATOR ', ')
                       FROM user_roles ur LEFT JOIN sites s ON s.id = ur.site_id WHERE ur.user_id = u.id) AS functions,
                    (SELECT GROUP_CONCAT(CONCAT(d.role, '@', COALESCE(s.code, '*'), ' → ', DATE_FORMAT(d.ends_on, '%d/%m/%Y')) ORDER BY d.ends_on SEPARATOR ', ')
                       FROM delegations d LEFT JOIN sites s ON s.id = d.site_id
                      WHERE d.to_user_id = u.id AND d.revoked_at IS NULL AND CURDATE() BETWEEN d.starts_on AND d.ends_on) AS delegations
               FROM users u WHERE $visSql ORDER BY u.is_active DESC, u.last_name, u.first_name",
            $params
        );
        foreach ($rows as &$r) {
            $r['flags'] = array_values(array_filter([
                !(int) $r['is_active'] ? 'inactive' : null,
                (int) $r['is_active'] && $r['last_login_at'] === null ? 'never' : null,
                (int) $r['is_active'] && $r['last_login_at'] !== null && (int) $r['days_since_login'] > self::DORMANT_DAYS ? 'dormant' : null,
                (int) $r['can_export'] ? 'export' : null,
                $r['delegations'] !== null ? 'delegated' : null,
            ]));
        }
        unset($r);

        return $flag === null ? $rows : array_values(array_filter($rows, static fn (array $r): bool => in_array($flag, $r['flags'], true)));
    }

    public function find(int $id): ?array
    {
        [$visSql, $params] = $this->visibility();
        $user = $this->db->fetchOne(
            "SELECT u.id, u.email, u.first_name, u.last_name, u.role, u.locale, u.all_sites, u.can_export, u.is_active, u.last_login_at
               FROM users u WHERE u.id = :id AND $visSql",
            ['id' => $id] + $params
        );
        if ($user !== null) {
            $user['site_ids'] = $this->siteIds($id);
            $user['extra_roles'] = $this->roles($id);
        }

        return $user;
    }

    /** @return list<int> */
    public function siteIds(int $userId): array
    {
        return array_map('intval', array_column(
            $this->db->fetchAll('SELECT site_id FROM user_sites WHERE user_id = :id ORDER BY site_id', ['id' => $userId]),
            'site_id'
        ));
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return (bool) $this->db->fetchValue(
            'SELECT 1 FROM users WHERE email = :email AND id <> :id',
            ['email' => mb_strtolower($email), 'id' => $exceptId ?? 0]
        );
    }

    public function create(array $data, string $passwordHash): int
    {
        return $this->db->insert(
            'INSERT INTO users (email, password_hash, first_name, last_name, role, locale, all_sites, can_export, is_active)
             VALUES (:email, :hash, :first_name, :last_name, :role, :locale, :all_sites, :can_export, :is_active)',
            self::params($data) + ['hash' => $passwordHash]
        );
    }

    public function update(int $id, array $data): void
    {
        $this->db->execute(
            'UPDATE users SET email = :email, first_name = :first_name, last_name = :last_name, role = :role,
                    locale = :locale, all_sites = :all_sites, can_export = :can_export, is_active = :is_active
              WHERE id = :id',
            self::params($data) + ['id' => $id]
        );
    }

    public function updatePassword(int $id, string $hash): void
    {
        $this->db->execute(
            'UPDATE users SET password_hash = :hash, failed_logins = 0, locked_until = NULL WHERE id = :id',
            ['hash' => $hash, 'id' => $id]
        );
    }

    /** @param list<int> $siteIds */
    public function syncSites(int $userId, array $siteIds): void
    {
        $this->db->execute('DELETE FROM user_sites WHERE user_id = :id', ['id' => $userId]);
        foreach ($siteIds as $siteId) {
            $this->scope->assertAllows($siteId);
            $this->db->execute(
                'INSERT INTO user_sites (user_id, site_id) VALUES (:user, :site)',
                ['user' => $userId, 'site' => $siteId]
            );
        }
    }

    /** @return list<array{role: string, site_id: int|null}> fonctions supplémentaires de l'utilisateur */
    public function roles(int $userId): array
    {
        return array_map(
            static fn (array $r): array => ['role' => (string) $r['role'], 'site_id' => $r['site_id'] !== null ? (int) $r['site_id'] : null],
            $this->db->fetchAll('SELECT role, site_id FROM user_roles WHERE user_id = :id ORDER BY role, site_id', ['id' => $userId])
        );
    }

    /** @param list<array{role: string, site_id: int|null}> $roles */
    public function syncRoles(int $userId, array $roles, ?int $grantedBy): void
    {
        $this->db->execute('DELETE FROM user_roles WHERE user_id = :id', ['id' => $userId]);
        foreach ($roles as $role) {
            if ($role['site_id'] !== null) {
                $this->scope->assertAllows($role['site_id']);
            } elseif (!$this->scope->isAll()) {
                throw \App\Core\HttpException::forbidden();
            }
            $this->db->execute(
                'INSERT INTO user_roles (user_id, role, site_id, granted_by) VALUES (:user, :role, :site, :by)',
                ['user' => $userId, 'role' => $role['role'], 'site' => $role['site_id'], 'by' => $grantedBy]
            );
        }
    }

    /**
     * Utilisateurs actifs exerçant $role sur $siteId (profil principal ou fonction supplémentaire).
     * Sert aux contrôles de délégation et aux listes d'approbateurs.
     */
    public function holdsRole(int $userId, string $role, ?int $siteId): bool
    {
        $row = $this->db->fetchOne('SELECT role, all_sites, is_active FROM users WHERE id = :id', ['id' => $userId]);
        if ($row === null || (int) $row['is_active'] !== 1) {
            return false;
        }
        if ($row['role'] === $role) {
            if ($role === 'admin' || (int) $row['all_sites'] === 1) {
                return true;
            }
            if ($siteId !== null && in_array($siteId, $this->siteIds($userId), true)) {
                return true;
            }
        }
        foreach ($this->roles($userId) as $extra) {
            if ($extra['role'] === $role && ($extra['site_id'] === null || ($siteId !== null && $extra['site_id'] === $siteId))) {
                return true;
            }
        }

        return false;
    }

    /** Liste simple des comptes actifs (listes déroulantes d'administration). */
    public function listActive(): array
    {
        return $this->db->fetchAll(
            "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name, u.email, u.role FROM users u WHERE u.is_active = 1 ORDER BY u.last_name, u.first_name"
        );
    }

    /** Intervenants possibles (techniciens, responsables) ayant accès au site. */
    public function assignableForSite(int $siteId): array
    {
        if (!$this->scope->allows($siteId)) {
            return [];
        }

        return $this->db->fetchAll(
            "SELECT u.id, CONCAT(u.first_name, ' ', u.last_name) AS name, u.role
               FROM users u
              WHERE u.is_active = 1
                AND u.role IN ('technician', 'manager', 'admin')
                AND (u.role = 'admin' OR u.all_sites = 1
                     OR EXISTS (SELECT 1 FROM user_sites us WHERE us.user_id = u.id AND us.site_id = :site))
              ORDER BY u.last_name, u.first_name",
            ['site' => $siteId]
        );
    }

    private static function params(array $data): array
    {
        return [
            'email' => mb_strtolower((string) $data['email']),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'role' => $data['role'],
            'locale' => $data['locale'] ?? 'fr',
            'all_sites' => !empty($data['all_sites']) ? 1 : 0,
            'can_export' => !empty($data['can_export']) ? 1 : 0,
            'is_active' => !empty($data['is_active']) ? 1 : 0,
        ];
    }
}
