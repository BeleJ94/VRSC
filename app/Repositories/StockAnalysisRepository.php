<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Analyses de stock (cahier des charges complémentaire § 8.1) : où trouver un article dans tous les magasins,
 * consommation mensuelle comparée par famille, projet, site ou engin. Filtré par le périmètre de sites.
 */
final class StockAnalysisRepository extends Repository
{
    public const GROUPS = ['part_type', 'project', 'site', 'equipment'];

    /** Articles correspondant à la recherche, avec stock, réservé, disponible et en transit par magasin. */
    public function where(string $search, int $limit = 300): array
    {
        if (mb_strlen(trim($search)) < 2) {
            return [];
        }
        [$scopeSql, $params] = $this->scope->clause('ps.site_id');
        $params += ['q1' => '%' . trim($search) . '%', 'q2' => '%' . trim($search) . '%', 'q3' => '%' . trim($search) . '%'];

        return $this->db->fetchAll(
            "SELECT p.id AS part_id, p.reference, p.name, p.unit, p.part_type, s.id AS site_id, s.name AS site, ps.location,
                    ps.quantity, ps.reserved, GREATEST(ps.quantity - ps.reserved, 0) AS available, ps.min_quantity,
                    COALESCE((SELECT SUM(l.qty_shipped) FROM stock_transfers t JOIN stock_transfer_lines l ON l.transfer_id = t.id
                               WHERE t.status = 'shipped' AND t.to_site_id = ps.site_id AND l.part_id = ps.part_id), 0) AS in_transit
               FROM part_stocks ps
               JOIN parts p ON p.id = ps.part_id
               JOIN sites s ON s.id = ps.site_id
              WHERE $scopeSql AND p.is_active = 1
                AND (p.reference LIKE :q1 OR p.name LIKE :q2 OR p.manufacturer LIKE :q3)
              ORDER BY p.reference, s.name
              LIMIT " . max(1, $limit),
            $params
        );
    }

    /**
     * Consommation (sorties de magasin, hors transferts) des $months derniers mois achevés + mois en cours,
     * en valeur, regroupée selon $group. Renvoie [mois[], lignes[{label, values[mois => valeur], total}]].
     *
     * @return array{months: list<string>, rows: list<array{label: string, values: array<string, float>, total: float}>}
     */
    public function consumption(string $group, int $months = 6, ?int $siteId = null): array
    {
        $group = in_array($group, self::GROUPS, true) ? $group : 'part_type';
        $start = date('Y-m-01', (int) strtotime('first day of -' . ($months - 1) . ' months'));
        $list = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $list[] = date('Y-m', (int) strtotime('first day of -' . $i . ' months'));
        }
        [$scopeSql, $params] = $this->scope->clause('m.site_id');
        $params['start'] = $start;
        $siteSql = '';
        if ($siteId !== null) {
            $siteSql = ' AND m.site_id = :site';
            $params['site'] = $siteId;
        }
        $label = match ($group) {
            'project' => "COALESCE(CONCAT(pj.code, ' – ', pj.name), '')",
            'site' => 's.name',
            'equipment' => "COALESCE(CONCAT(e.code, ' – ', e.name), '')",
            default => 'p.part_type',
        };
        $rows = $this->db->fetchAll(
            "SELECT $label AS label, DATE_FORMAT(m.moved_on, '%Y-%m') AS month, SUM(-COALESCE(m.value, m.delta * COALESCE(m.unit_cost, 0))) AS amount
               FROM stock_movements m
               JOIN parts p ON p.id = m.part_id
               JOIN sites s ON s.id = m.site_id
               LEFT JOIN equipment e ON e.id = m.equipment_id
               LEFT JOIN projects pj ON pj.id = COALESCE(m.project_id, e.project_id)
              WHERE m.type = 'out' AND m.moved_on >= :start AND $scopeSql$siteSql
              GROUP BY label, month",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $key = (string) $r['label'];
            $out[$key] ??= ['label' => $key, 'values' => array_fill_keys($list, 0.0), 'total' => 0.0];
            if (isset($out[$key]['values'][$r['month']])) {
                $out[$key]['values'][$r['month']] += round((float) $r['amount'], 2);
                $out[$key]['total'] += round((float) $r['amount'], 2);
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return ['months' => $list, 'rows' => $out];
    }

    /**
     * Détail d'un poste de consommation : articles sortis sur la même fenêtre, par libellé de regroupement.
     *
     * @return array<string, list<array{reference: string, name: string, unit: string, moves: int, quantity: float, amount: float}>>
     */
    public function consumptionParts(string $group, int $months = 6, ?int $siteId = null): array
    {
        $group = in_array($group, self::GROUPS, true) ? $group : 'part_type';
        [$scopeSql, $params] = $this->scope->clause('m.site_id');
        $params['start'] = date('Y-m-01', (int) strtotime('first day of -' . ($months - 1) . ' months'));
        $siteSql = '';
        if ($siteId !== null) {
            $siteSql = ' AND m.site_id = :site';
            $params['site'] = $siteId;
        }
        $label = match ($group) {
            'project' => "COALESCE(CONCAT(pj.code, ' – ', pj.name), '')",
            'site' => 's.name',
            'equipment' => "COALESCE(CONCAT(e.code, ' – ', e.name), '')",
            default => 'p.part_type',
        };
        $rows = $this->db->fetchAll(
            "SELECT $label AS label, p.reference, p.name, p.unit, COUNT(*) AS moves, SUM(-m.delta) AS quantity,
                    SUM(-COALESCE(m.value, m.delta * COALESCE(m.unit_cost, 0))) AS amount
               FROM stock_movements m
               JOIN parts p ON p.id = m.part_id
               JOIN sites s ON s.id = m.site_id
               LEFT JOIN equipment e ON e.id = m.equipment_id
               LEFT JOIN projects pj ON pj.id = COALESCE(m.project_id, e.project_id)
              WHERE m.type = 'out' AND m.moved_on >= :start AND $scopeSql$siteSql
              GROUP BY label, p.id
              ORDER BY amount DESC",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['label']][] = ['reference' => (string) $row['reference'], 'name' => (string) $row['name'], 'unit' => (string) $row['unit'],
                'moves' => (int) $row['moves'], 'quantity' => (float) $row['quantity'], 'amount' => round((float) $row['amount'], 2)];
        }

        return $out;
    }
}