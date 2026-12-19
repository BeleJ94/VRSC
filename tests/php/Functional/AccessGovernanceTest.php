<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Domain\Role;
use App\Services\UserService;
use Tests\DatabaseTestCase;

/** Gouvernance des accès (cahier des charges complémentaire § 2 et 2.1) : rôles, exports, refus journalisés. */
final class AccessGovernanceTest extends DatabaseTestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const AJAX = ['x-requested-with' => 'XMLHttpRequest'];

    private int $site;
    private int $sysadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = $this->createSite('KOLWEZI');
        $this->sysadmin = $this->createUser('sysadmin', []);
    }

    private function get(int $user, string $path, array $headers = []): Response
    {
        return $this->http(Session::memory(['auth_user_id' => $user, '_csrf_token' => self::TOKEN]), 'GET', $path, [], $headers);
    }

    private function post(int $user, string $path, array $body): Response
    {
        return $this->http(Session::memory(['auth_user_id' => $user, '_csrf_token' => self::TOKEN]), 'POST', $path, ['_csrf' => self::TOKEN] + $body, self::AJAX);
    }

    private function account(array $extra = []): array
    {
        return $extra + ['email' => 'x@test.local', 'first_name' => 'X', 'last_name' => 'Y', 'role' => 'finance', 'locale' => 'fr', 'all_sites' => '1', 'is_active' => '1', 'password' => 'Mot-De-Passe-42'];
    }

    public function testTechnicalAdministratorConfiguresButSeesNoBusinessData(): void
    {
        $equipment = $this->createEquipment($this->site, 'PEL-01');
        foreach (['/users', '/users/create', '/sites', '/references/suppliers', '/settings/tasks', '/settings/mail', '/backups', '/activity'] as $path) {
            self::assertSame(200, $this->get($this->sysadmin, $path)->status, $path);
        }
        foreach (["/equipment/$equipment", '/equipment/data', '/work-orders', '/stock', '/edb', '/finance', '/finance/vat', '/costs', '/reports', '/approvals', '/search?q=PEL', '/notifications', '/dashboard/data', "/sites/{$this->site}", '/backups/1/download'] as $path) {
            self::assertSame(403, $this->get($this->sysadmin, $path)->status, $path);
        }
        $home = $this->get($this->sysadmin, '/');
        self::assertSame(302, $home->status);
        self::assertStringEndsWith('/users', $home->headers['Location']);

        // Journal : éléments techniques seulement.
        $this->db->execute("INSERT INTO activity_log (user_name, entity_type, entity_id, action, summary) VALUES ('A', 'payment_request', 1, 'payment', 'DD-SECRET'), ('A', 'ref_suppliers', 1, 'update', 'FRN-VISIBLE')");
        $seen = $this->get($this->sysadmin, '/activity/data?draw=1&length=100', self::AJAX)->body;
        self::assertStringContainsString('FRN-VISIBLE', $seen);
        self::assertStringNotContainsString('DD-SECRET', $seen);
        self::assertStringContainsString('DD-SECRET', $this->get($this->createUser('admin'), '/activity/data?draw=1&length=100', self::AJAX)->body);
    }

    public function testTechnicalAdministratorCannotRaiseItsOwnRights(): void
    {
        $service = fn (): UserService => $this->service($this->sysadmin, UserService::class);
        $refused = function (string $field, callable $action): void {
            try {
                $action();
                self::fail("Refus attendu : $field");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors);
            }
        };
        $admin = $this->createUser('admin');
        $refused('role', fn () => $service()->create($this->account(['role' => 'admin'])));
        $refused('role', fn () => $service()->update($admin, $this->account(['role' => 'admin'])));
        $refused('role', fn () => $service()->update($admin, $this->account(['role' => 'viewer'])));
        self::assertSame(403, $this->get($this->sysadmin, "/users/$admin/edit")->status);
        self::assertStringNotContainsString('value="admin"', $this->get($this->sysadmin, '/users/create')->body);

        $self = $this->account(['role' => 'sysadmin', 'all_sites' => '0', 'can_export' => '1', 'password' => '']);
        $refused('role', fn () => $service()->update($this->sysadmin, ['role' => 'finance', 'all_sites' => '1'] + $self));
        $refused('extra_roles', fn () => $service()->update($this->sysadmin, $self + ['extra_roles' => [['role' => 'finance', 'site_id' => '']]]));
        $service()->update($this->sysadmin, $self);
        self::assertSame('X', $this->value('SELECT first_name FROM users WHERE id = :id', ['id' => $this->sysadmin]), 'Son nom, oui ; ses droits, non');

        // Ni délégable, ni cumulable ; les autres comptes se gèrent normalement.
        self::assertNotContains(Role::SysAdmin, Role::assignable());
        $refused('extra_roles', fn () => $service()->create($this->account(['email' => 'y@test.local', 'extra_roles' => [['role' => 'sysadmin', 'site_id' => '']]])));
        $id = $service()->create($this->account(['email' => 'y@test.local']));
        self::assertSame([0, 1], [(int) $this->value('SELECT can_export FROM users WHERE id = :id', ['id' => $id]), (int) $this->value('SELECT all_sites FROM users WHERE id = :id', ['id' => $id])]);
    }

    public function testExportNeedsTheRightAndIsLogged(): void
    {
        $this->createEquipment($this->site, 'PEL-01');
        $allowed = $this->createUser('manager', [$this->site]);
        $denied = $this->createUser('manager', [$this->site]);
        $this->db->execute('UPDATE users SET can_export = 0 WHERE id = :id', ['id' => $denied]);

        $url = '/equipment/data?draw=0&length=-1&format=excel&export_title=' . rawurlencode('Équipements') . '&status=available';
        self::assertSame(200, $this->get($allowed, $url, self::AJAX)->status);
        $log = $this->row("SELECT summary, after_data, user_id FROM activity_log WHERE action = 'export'");
        self::assertSame(['Équipements (EXCEL)', $allowed], [$log['summary'], (int) $log['user_id']]);
        self::assertSame(['format' => 'excel', 'rows' => 1, 'filters' => 'status=available'], json_decode($log['after_data'], true));

        self::assertSame(403, $this->get($denied, $url, self::AJAX)->status);
        self::assertSame(403, $this->post($denied, '/exports', ['title' => 'État TVA', 'format' => 'pdf'])->status);
        $equipment = (int) $this->value('SELECT id FROM equipment');
        self::assertSame(403, $this->get($denied, "/equipment/$equipment/report", self::AJAX)->status);
        self::assertSame(200, $this->get($denied, '/equipment/data?draw=1&length=25', self::AJAX)->status, 'La consultation reste permise');
        self::assertStringContainsString('data-no-export', $this->get($denied, '/equipment')->body);
        self::assertStringNotContainsString('data-no-export', $this->get($allowed, '/equipment')->body);
        self::assertSame(200, $this->post($allowed, '/exports', ['title' => 'État TVA', 'format' => 'pdf'])->status);
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE action = 'export'"));
    }

    public function testRefusedAccessIsLoggedOncePerPage(): void
    {
        $other = $this->createEquipment($this->createSite('LIKASI'), 'LIK-01');
        $manager = $this->createUser('manager', [$this->site]);
        self::assertSame(404, $this->get($manager, "/equipment/$other")->status, 'Site B invisible depuis le site A');
        self::assertSame(403, $this->get($manager, '/finance')->status);
        self::assertSame(403, $this->get($manager, '/finance')->status);
        self::assertSame(404, $this->get($manager, '/nimporte-quoi')->status);
        $rows = $this->db->fetchAll("SELECT summary FROM activity_log WHERE action = 'access_denied' AND user_id = :u ORDER BY id", ['u' => $manager]);
        self::assertSame(["404 GET /equipment/$other", '403 GET /finance'], array_column($rows, 'summary'));
        self::assertSame(302, $this->http(Session::memory(), 'GET', '/finance')->status);
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE action = 'access_denied'"), 'Un visiteur non connecté est renvoyé à la connexion');
    }

    public function testOperationsManagementSeesAllSitesWithoutFinance(): void
    {
        $lik = $this->createSite('LIKASI');
        $this->createEquipment($this->site, 'KOL-01', 'breakdown');
        $this->createEquipment($lik, 'LIK-01');
        $user = $this->createUser('operations', [], true);
        $page = $this->get($user, '/');
        self::assertSame(200, $page->status);
        foreach (['Site KOLWEZI', 'Site LIKASI', 'KOL-01', 'Articles à réapprovisionner'] as $needle) {
            self::assertStringContainsString($needle, $page->body, $needle);
        }
        self::assertStringNotContainsString('Dépenses payées', $page->body);
        foreach (['/equipment', '/work-orders', '/preventive', '/stock', '/edb', '/edb/reports', '/fleet-transfers', '/costs', '/reports', '/fuel', '/documents'] as $path) {
            self::assertSame(200, $this->get($user, $path)->status, $path);
        }
        foreach (['/finance', '/finance/vat', '/users', '/activity', '/dashboard/drill/payments?draw=1'] as $path) {
            self::assertSame(403, $this->get($user, $path)->status, $path);
        }
    }

    /** Revue des habilitations : droits effectifs par compte, signalements, filtre, export ; la modification des droits garde l'avant / après. */
    public function testAccessReviewListsEffectiveRightsAndFlags(): void
    {
        $never = $this->createUser('finance', [$this->site], false, 'jamais@test.local');
        $dormant = $this->createUser('storekeeper', [$this->site], false, 'dormant@test.local');
        $active = $this->createUser('buyer', [$this->site], false, 'actif@test.local');
        $off = $this->createUser('cashier', [$this->site], false, 'parti@test.local');
        $this->db->execute('UPDATE users SET can_export = 0');
        $this->db->execute("UPDATE users SET last_login_at = DATE_SUB(NOW(), INTERVAL 120 DAY) WHERE id = :id", ['id' => $dormant]);
        $this->db->execute('UPDATE users SET last_login_at = NOW(), can_export = 1 WHERE id = :id', ['id' => $active]);
        $this->db->execute('UPDATE users SET is_active = 0 WHERE id = :id', ['id' => $off]);
        $this->db->execute("INSERT INTO user_roles (user_id, role, site_id) VALUES (:u, 'storekeeper', :s)", ['u' => $active, 's' => $this->site]);

        $rows = array_column($this->service($this->sysadmin, \App\Repositories\UserRepository::class)->review(), null, 'email');
        self::assertSame(['never'], $rows['jamais@test.local']['flags']);
        self::assertSame(['dormant'], $rows['dormant@test.local']['flags']);
        self::assertSame(['export'], $rows['actif@test.local']['flags']);
        self::assertSame(['inactive'], $rows['parti@test.local']['flags']);
        self::assertSame('storekeeper@KOLWEZI', $rows['actif@test.local']['functions']);

        $page = $this->get($this->sysadmin, '/users/review?flag=dormant');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('dormant@test.local', $page->body);
        self::assertStringNotContainsString('jamais@test.local', $page->body);
        self::assertStringContainsString('users-review-export', $page->body);
        self::assertSame(403, $this->get($never, '/users/review')->status);

        // Modification des droits : le journal garde les sites et fonctions d'avant et d'après.
        $this->service($this->createUser('admin'), UserService::class)->update($active, $this->account(['email' => 'actif@test.local', 'role' => 'buyer', 'all_sites' => '0',
            'site_ids' => [$this->site], 'extra_roles' => []]));
        $log = $this->db->fetchOne("SELECT before_data, after_data FROM activity_log WHERE entity_type = 'user' AND entity_id = :id AND action = 'update' ORDER BY id DESC LIMIT 1", ['id' => $active]);
        self::assertSame([['role' => 'storekeeper', 'site_id' => $this->site]], json_decode($log['before_data'], true)['extra_roles']);
        self::assertSame([], json_decode($log['after_data'], true)['extra_roles']);
    }
}
