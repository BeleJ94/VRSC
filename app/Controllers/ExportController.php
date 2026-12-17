<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\ExportLogger;

/** Autorise et journalise un export que le navigateur produit à partir de données déjà affichées. */
final class ExportController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly ExportLogger $exports)
    {
        parent::__construct($ctx);
    }

    public function store(Request $request): Response
    {
        if (!$this->user()->canExport) {
            throw HttpException::forbidden();
        }
        $data = Validator::validate($request->body, ['title' => 'required|string|max:190', 'format' => 'required|in:excel,pdf']);
        $this->exports->write($data['title'], $data['format']);

        return $this->json(['ok' => true]);
    }
}
