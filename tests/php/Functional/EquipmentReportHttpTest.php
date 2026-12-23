<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\Session;
use Tests\DatabaseTestCase;

/** Fiche exécutive d'un engin (PDF / Excel) : données, droits sur les coûts, périmètre. */
final class EquipmentReportHttpTest extends DatabaseTestCase
{
    public function testReportGathersSectionsAndHidesCostsWithoutPermission(): void
    {
        $site = $this->createSite('KOL');
        $equipment = $this->createEquipment($site, 'ADT-01', 'available', 1200);
        $this->db->insert("INSERT INTO work_orders (reference, site_id, equipment_id, type, priority, status, title, reported_at) VALUES ('OT-T-1', :s, :e, 'corrective', 'high', 'open', 'Fuite <b>hydraulique</b>', NOW())",
            ['s' => $site, 'e' => $equipment]);

        $manager = Session::memory(['auth_user_id' => $this->createUser('manager', [$site])]);
        $res = $this->http($manager, 'GET', "/equipment/$equipment/report", [], ['accept' => 'application/json']);
        self::assertSame(200, $res->status);
        $p = json_decode($res->body, true);
        self::assertSame('ADT-01', $p['code']);
        self::assertTrue($p['show_costs']);
        self::assertSame('OT-T-1', $p['work_orders']['rows'][0][0]);
        self::assertSame('Fuite <b>hydraulique</b>', $p['work_orders']['rows'][0][1], 'Texte brut : l\'échappement est fait par le PDF / Excel');
        self::assertSame('1 ouvert(s) · 1 panne(s)', $p['kpis'][2]['hint']);
        foreach (['identity', 'cost_kinds', 'months', 'cost_lines', 'preventive', 'documents', 'history', 'readings'] as $key) {
            self::assertArrayHasKey($key, $p, $key);
        }
        self::assertStringStartsWith('fiche-engin-ADT-01-', $p['filename']);

        $tech = Session::memory(['auth_user_id' => $this->createUser('technician', [$site])]);
        $t = json_decode($this->http($tech, 'GET', "/equipment/$equipment/report", [], ['accept' => 'application/json'])->body, true);
        self::assertFalse($t['show_costs']);
        self::assertSame([], $t['months']['rows']);
        self::assertSame([], $t['cost_lines']['rows']);
        self::assertCount(3, $t['kpis'], 'Pas d\'indicateur de coût');

        $other = Session::memory(['auth_user_id' => $this->createUser('manager', [$this->createSite('LUB')])]);
        self::assertSame(404, $this->http($other, 'GET', "/equipment/$equipment/report", [], ['accept' => 'application/json'])->status);
    }

    public function testFleetListShowsFiguresRecomputedWithFilters(): void
    {
        $kol = $this->createSite('KOL');
        $lik = $this->createSite('LIK');
        $this->createEquipment($kol, 'ADT-01');
        $this->createEquipment($kol, 'ADT-02', 'breakdown');
        $this->createEquipment($lik, 'PEL-01', 'out_of_service');
        $admin = Session::memory(['auth_user_id' => $this->createUser('admin')]);

        $page = $this->http($admin, 'GET', '/equipment?status=breakdown')->body;
        foreach (['data-live-summary', 'data-summary-for="equipment"', 'data-tile="breakdown" data-set-filter="status" data-value="breakdown" aria-pressed="true"',
            'data-tile="incomplete" data-set-filter="incomplete" data-value="1"', 'data-search-input="#eq-search"', 'data-tile="maintenance" data-set-filter="status" data-value="maintenance" aria-pressed="false" disabled'] as $needle) {
            self::assertStringContainsString($needle, $page, $needle);
        }
        $json = ['accept' => 'application/json', 'x-requested-with' => 'XMLHttpRequest'];
        $tiles = array_column(json_decode($this->http($admin, 'GET', '/equipment/summary', [], $json)->body, true)['tiles'], null, 'key');
        self::assertSame(['fleet', 'available', 'breakdown', 'maintenance', 'waiting_part', 'incomplete'], array_keys($tiles));
        self::assertSame(['3', t('equipment.kpi_retired', ['n' => 1]), '1', t('equipment.kpi_rate', ['pct' => 50]), '1', 'bad', '—', 'off'],
            [$tiles['fleet']['value'], $tiles['fleet']['hint'], $tiles['available']['value'], $tiles['available']['hint'], $tiles['breakdown']['value'], $tiles['breakdown']['tone'], $tiles['maintenance']['value'], $tiles['maintenance']['tone']]);
        $likTiles = array_column(json_decode($this->http($admin, 'GET', '/equipment/summary?site_id=' . $lik, [], $json)->body, true)['tiles'], null, 'key');
        self::assertSame(['1', '—'], [$likTiles['fleet']['value'], $likTiles['available']['value']]);
        // Périmètre : un responsable de Likasi ne compte que son site.
        $manager = Session::memory(['auth_user_id' => $this->createUser('manager', [$lik])]);
        self::assertSame('1', json_decode($this->http($manager, 'GET', '/equipment/summary', [], $json)->body, true)['tiles'][0]['value']);
    }
}
