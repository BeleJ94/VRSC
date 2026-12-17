<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Request;
use App\Core\Response;

/** Trace de chaque export Excel / PDF : qui, quoi, avec quels filtres et combien de lignes. */
final class ExportLogger
{
    /** Paramètres techniques de DataTables, sans intérêt pour le journal. */
    private const NOISE = ['draw', 'start', 'length', 'columns', 'order', 'search', '_', 'format', 'export_title'];

    public function __construct(private readonly ActivityLogger $logger)
    {
    }

    public function table(Request $request, Response $response): void
    {
        $filters = array_filter(array_diff_key($request->query, array_flip(self::NOISE)), static fn (mixed $v): bool => is_scalar($v) && $v !== '');
        $search = $request->query['search']['value'] ?? '';
        if (is_string($search) && trim($search) !== '') {
            $filters['search'] = mb_substr(trim($search), 0, 100);
        }
        $rows = json_decode($response->body, true)['recordsFiltered'] ?? null;
        $title = $request->string('export_title') ?? $request->path;
        $this->write($title, (string) $request->string('format'), $filters, is_int($rows) ? $rows : null, $request->int('site_id'));
    }

    public function write(string $title, string $format, array $filters = [], ?int $rows = null, ?int $siteId = null): void
    {
        $format = in_array($format, ['excel', 'pdf'], true) ? $format : 'data';
        $this->logger->log('export', 'export', null, $siteId, null,
            ['format' => $format] + ($rows !== null ? ['rows' => $rows] : []) + ($filters !== [] ? ['filters' => http_build_query($filters, '', ' ; ')] : []),
            mb_substr($title, 0, 240) . ' (' . strtoupper($format) . ')');
    }
}
