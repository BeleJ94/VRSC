<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\VatRepository;
use App\Security\Auth;

/** Paramètres fiscaux (taux de TVA, taux de change), TVA collectée reportée et arrêté mensuel de la TVA. */
final class VatService
{
    public function __construct(
        private readonly Database $db,
        private readonly VatRepository $vat,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
    ) {
    }

    /** Changer un taux ne touche pas les factures passées : elles gardent le taux recopié à l'enregistrement. */
    public function saveRate(?int $id, array $input): void
    {
        $data = Validator::validate($input, [
            'code' => 'required|string|max:20', 'name' => 'required|string|max:100',
            'regime' => 'required|in:' . implode(',', VatRepository::REGIMES), 'rate' => 'numeric|min:0|max:100', 'is_active' => 'bool',
        ]);
        $data['code'] = mb_strtoupper($data['code']);
        $data['rate'] ??= 0.0;
        $data['is_active'] = $data['is_active'] ? 1 : 0;
        if ($data['regime'] !== 'taxable' && $data['rate'] > 0) {
            throw Validator::fail('rate', 'vat_rate_regime');
        }
        $this->db->transaction(function () use ($id, $data): void {
            $before = $id !== null ? ($this->vat->findRate($id) ?? throw HttpException::notFound()) : null;
            if ($this->vat->rateCodeExists($data['code'], $id)) {
                throw Validator::fail('code', 'unique');
            }
            $saved = $this->vat->saveRate($id, $data);
            $this->logger->log($id === null ? 'create' : 'update', 'vat_rate', $saved, null, $before, $data, $data['code']);
        });
    }

    /** Un taux de change enregistré ne se modifie pas : on en ajoute un nouveau, daté. */
    public function addExchangeRate(array $input): void
    {
        $data = Validator::validate($input, ['currency_code' => 'required|string|max:3', 'valid_from' => 'required|date', 'exchange_rate' => 'required|numeric|min:0.000001|max:100000000']);
        $code = strtoupper($data['currency_code']);
        if ($code === currency_code() || !$this->vat->currencyExists($code)) {
            throw Validator::fail('currency_code', 'exists');
        }
        if ($data['valid_from'] > date('Y-m-d')) {
            throw Validator::fail('valid_from', 'date_in_future');
        }
        $this->db->transaction(function () use ($code, $data): void {
            if ($this->vat->exchangeRateExists($code, $data['valid_from'])) {
                throw Validator::fail('valid_from', 'unique');
            }
            $id = $this->vat->addExchangeRate($code, $data['valid_from'], $data['exchange_rate'], $this->auth->user()?->id);
            $this->logger->log('create', 'exchange_rate', $id, null, null, $data, $code . ' ' . $data['valid_from']);
        });
    }

    public function addCollected(array $input): void
    {
        $data = Validator::validate($input, [
            'period' => 'required|string|max:7', 'site_id' => 'required|int', 'reference' => 'required|string|max:80',
            'base_amount' => 'required|numeric|min:0|max:100000000000', 'vat_amount' => 'required|numeric|min:0.01|max:100000000000', 'note' => 'string|max:255',
        ]);
        self::assertPeriod($data['period']);
        if (!($this->auth->user()?->canAt('vat.manage', $data['site_id']) ?? false)) {
            throw HttpException::forbidden();
        }
        $this->db->transaction(function () use ($data): void {
            $this->assertOpen($data['period'], 'period');
            if ($this->vat->collectedExists($data['site_id'], $data['reference'])) {
                throw Validator::fail('reference', 'unique');
            }
            $id = $this->vat->addCollected($data + ['created_by' => $this->auth->user()?->id]);
            $this->logger->log('create', 'vat_collected', $id, $data['site_id'], null, $data, $data['reference']);
        });
    }

    public function cancelCollected(int $id, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw Validator::fail('cancel_reason', 'required');
        }
        $this->db->transaction(function () use ($id, $reason): void {
            $entry = $this->vat->findCollected($id);
            if ($entry === null || $entry['status'] !== 'recorded') {
                throw HttpException::notFound();
            }
            if (!($this->auth->user()?->canAt('vat.manage', (int) $entry['site_id']) ?? false)) {
                throw HttpException::forbidden();
            }
            $this->assertOpen((string) $entry['period'], 'cancel_reason');
            $this->vat->cancelCollected($id, mb_substr($reason, 0, 255));
            $this->logger->log('transition', 'vat_collected', $id, (int) $entry['site_id'], ['status' => 'recorded'], ['status' => 'cancelled', 'reason' => $reason], $entry['reference']);
        });
    }

    /** Arrêté d'un mois échu, pour toute la société : il faut donc voir tous les sites. */
    public function close(string $period, ?string $note): void
    {
        self::assertPeriod($period);
        if ($period >= date('Y-m')) {
            throw Validator::fail('period', 'vat_period_not_over');
        }
        $user = $this->auth->user() ?? throw new HttpException(401, 'errors.unauthenticated');
        if (!$user->scopeFor('vat.manage')->isAll()) {
            throw HttpException::forbidden();
        }
        $note = trim((string) $note);
        $this->db->transaction(function () use ($period, $note, $user): void {
            $this->assertOpen($period, 'period');
            $f = $this->vat->position($period, $period, null);
            $this->vat->addClosing(['period' => $period, 'collected' => $f['collected'], 'deductible' => $f['deductible'], 'non_deductible' => $f['non_deductible'],
                'balance' => $f['balance'], 'note' => $note === '' ? null : mb_substr($note, 0, 255), 'closed_by' => $user->id]);
            $this->logger->log('vat_close', 'vat_period', (int) str_replace('-', '', $period), null, null, ['period' => $period] + $f, $period);
        });
    }

    private static function assertPeriod(string $period): void
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw Validator::fail('period', 'date');
        }
    }

    private function assertOpen(string $period, string $field): void
    {
        if ($this->vat->isClosed($period, true)) {
            throw Validator::fail($field, 'vat_period_closed', ['period' => $period]);
        }
    }
}
