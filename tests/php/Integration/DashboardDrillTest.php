<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Session;
use App\Services\WorkOrderService;
use Tests\DatabaseTestCase;

/** Tableau de bord interactif : fenêtres de détail (filtres serveur) et notifications. */
final class DashboardDrillTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $site;
    private int $manager;
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = $this->createSite('KAMAO');
        $this->manager = $this->createUser('manager', [$this->site]);
        $this->session = Session::memory(['auth_user_id' => $this->manager, '_csrf_token' => str_repeat('a', 64)]);
    }

    private function json(string $path): array
    {
        $res = $this->http($this->session, 'GET', $path, [], self::AJAX);
        self::assertSame(200, $res->status, $path);

        return json_decode($res->body, true);
    }

    public function testDashboardExposesDrillTriggersAndWeekKeys(): void
    {
        $page = $this->http($this->session, 'GET', '/');
        self::assertSame(200, $page->status);
        self::assertGreaterThanOrEqual(7, substr_count($page->body, 'data-drill="'), 'Chaque KPI ouvre un détail');
        self::assertStringContainsString('data-notifications', $page->body);
        // OT par semaine : 8 barres cliquables, la dernière est la semaine en cours.
        preg_match_all('#<button type="button" class="xweek"[^>]*data-drill="([^"]+)"#', $page->body, $m);
        self::assertCount(8, $m[1]);
        self::assertSame((int) date('oW'), json_decode(html_entity_decode(end($m[1])), true)['params']['week']);
    }

    public function testDrillFiltersWeekClosedAndContracts(): void
    {
        $eq = $this->createEquipment($this->site, 'KAM-01');
        $wo = $this->service($this->manager, WorkOrderService::class);
        $old = $wo->create(['equipment_id' => $eq, 'title' => 'Ancien']);
        $this->db->execute('UPDATE work_orders SET reported_at = NOW() - INTERVAL 21 DAY WHERE id = :id', ['id' => $old]);
        $recent = $wo->create(['equipment_id' => $eq, 'title' => 'Récent']);
        $wo->transition($recent, ['status' => 'done', 'resolution' => 'OK', 'failure_cause' => 'wear']);

        $week = (int) date('oW');
        self::assertSame(['Récent'], array_column($this->json("/work-orders/data?draw=1&week=$week")['data'], 'title'));
        self::assertSame(['Récent'], array_column($this->json('/work-orders/data?draw=1&closed_days=90&type=corrective')['data'], 'title'));
        self::assertSame(2, $this->json('/work-orders/data?draw=1&week=abc')['recordsFiltered'], 'Paramètre invalide ignoré');

        $this->db->execute("UPDATE equipment SET ownership = 'rental', contract_end = CURDATE() + INTERVAL 5 DAY WHERE id = :id", ['id' => $eq]);
        $this->createEquipment($this->site, 'KAM-02');
        self::assertSame(['KAM-01'], array_column($this->json('/equipment/data?draw=1&contract_days=30')['data'], 'code'));
    }

    public function testReportAndSiteDrillFilters(): void
    {
        $eq = $this->createEquipment($this->site, 'KAM-01');
        $wo = $this->service($this->manager, WorkOrderService::class);
        $misuse = $wo->create(['equipment_id' => $eq, 'title' => 'Choc', 'immobilizing' => '1']);
        $wo->transition($misuse, ['status' => 'done', 'resolution' => 'OK', 'failure_cause' => 'misuse']);
        $wear = $wo->create(['equipment_id' => $eq, 'title' => 'Usure']);
        $wo->transition($wear, ['status' => 'done', 'resolution' => 'OK', 'failure_cause' => 'wear']);
        $old = $wo->create(['equipment_id' => $eq, 'title' => 'Ancien']);
        $this->db->execute('UPDATE work_orders SET reported_at = NOW() - INTERVAL 60 DAY WHERE id = :id', ['id' => $old]);

        $titles = fn (string $q) => array_column($this->json("/work-orders/data?draw=1&$q")['data'], 'title');
        self::assertSame(['Choc'], $titles('cause=usage&closed_days=30'));
        self::assertSame(['Usure'], $titles('cause=wear'));
        self::assertSame(['Choc'], $titles('immobilizing=1&closed_days=30'));
        self::assertEqualsCanonicalizing(['Choc', 'Usure'], $titles('reported_days=30'));
        self::assertCount(3, $titles('cause=bogus'), 'Cause inconnue ignorée');

        foreach (["/sites/{$this->site}", '/reports'] as $path) {
            $page = $this->http($this->session, 'GET', $path);
            self::assertSame(200, $page->status, $path);
            self::assertGreaterThanOrEqual(5, substr_count($page->body, 'data-drill="'), $path);
        }
    }

    public function testNotificationsListActionableItemsWithDrillSpecs(): void
    {
        $eq = $this->createEquipment($this->site, 'KAM-01');
        $wo = $this->service($this->manager, WorkOrderService::class);
        $id = $wo->create(['equipment_id' => $eq, 'title' => 'Fuite', 'priority' => 'critical', 'immobilizing' => '1', 'due_date' => date('Y-m-d', strtotime('-2 days'))]);

        $json = $this->json('/notifications');
        $byKey = array_column($json['items'], null, 'key');
        self::assertSame(['down', 'critical', 'overdue', 'meter_stale'], array_keys($byKey), 'KAM-01 n\'a jamais été relevé');
        self::assertSame(3, $json['count']);
        self::assertSame(['status' => 'active', 'priority' => 'critical'], $byKey['critical']['drill']['params']);
        self::assertSame('work_orders', $byKey['overdue']['drill']['table']);
        // Sans liste serveur : la notification porte elle-même ses lignes, ouvertes en fenêtre.
        self::assertNull($byKey['meter_stale']['drill']);
        self::assertCount(1, $byKey['meter_stale']['report']['rows']);
        self::assertStringStartsWith('KAM-01', $byKey['meter_stale']['report']['rows'][0][0]);
        self::assertStringEndsWith('/equipment/' . $eq, $byKey['meter_stale']['report']['links'][0]);

        self::assertStringEndsWith('/work-orders/data', $byKey['overdue']['drill']['source']);

        // Le détail pointé par la notification renvoie bien l'OT.
        self::assertSame([$id], array_map('intval', array_column($this->json('/work-orders/data?draw=1&status=active&priority=critical')['data'], 'id')));

        // Sans droit de lecture sur les OT (Direction logistique) : seulement ce que le compte peut ouvrir.
        $logistics = $this->createUser('logistics', [$this->site]);
        $res = $this->http(Session::memory(['auth_user_id' => $logistics]), 'GET', '/notifications', [], self::AJAX);
        self::assertSame(['down', 'meter_stale'], array_column(json_decode($res->body, true)['items'], 'key'));

        // Tableau de bord maintenance : la Direction générale ouvre le détail des OT ; un profil sans droit sur les OT
        // voit les mêmes chiffres, mais sans élément cliquable vers des données qu'il ne peut pas lire.
        $director = $this->createUser('director', [$this->site]);
        $directorSession = Session::memory(['auth_user_id' => $director]);
        self::assertSame(200, $this->http($directorSession, 'GET', '/work-orders/data?draw=1', [], self::AJAX)->status);
        self::assertStringContainsString('/work-orders/data', $this->http($directorSession, 'GET', '/?view=maintenance')->body);
        $page = $this->http(Session::memory(['auth_user_id' => $logistics]), 'GET', '/?view=maintenance')->body;
        self::assertStringNotContainsString('/work-orders/data', $page);
        self::assertStringContainsString('data-drill-off', $page);

        // Hors périmètre : rien.
        $other = $this->createUser('manager', [$this->createSite('METALKOL')]);
        $res = $this->http(Session::memory(['auth_user_id' => $other]), 'GET', '/notifications', [], self::AJAX);
        self::assertSame([], json_decode($res->body, true)['items']);
    }
}
