<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Calcul d'une facture fournisseur : HT et TVA par ligne dans la devise de la facture, puis contre-valeur
 * dans la devise de l'application. Fonction pure, sans accès à la base.
 *
 * Arrondi : chaque ligne est arrondie au centime. Si le fournisseur arrondit la TVA sur le total, le petit écart
 * (un centime par ligne au plus) est porté sur la ligne taxable la plus forte : le montant à payer est celui du papier.
 */
final class InvoiceCalculator
{
    /**
     * @param list<array{label: string, quantity: float, unit_price: float, vat_rate_id: int, regime: string, vat_rate: float, is_deductible: bool}> $lines
     * @param float $exchangeRate unités de la devise de la facture pour 1 unité de la devise de l'application
     * @param float $stated total TTC imprimé sur la facture
     * @return array{lines: list<array>, total_currency: float, net_amount: float, vat_amount: float, vat_deductible: float, amount: float, gap: float}
     *         gap ≠ 0 : le total imprimé ne correspond pas aux lignes
     */
    public static function compute(array $lines, float $exchangeRate, float $stated): array
    {
        $total = 0;
        $largest = null;
        foreach ($lines as $i => $line) {
            $net = self::cents($line['quantity'] * $line['unit_price']);
            $vat = $line['regime'] === 'taxable' ? self::cents($net / 100 * $line['vat_rate'] / 100) : 0;
            $lines[$i]['is_deductible'] = $line['is_deductible'] && $vat > 0;
            $lines[$i]['net_c'] = $net;
            $lines[$i]['vat_c'] = $vat;
            $total += $net + $vat;
            if ($vat > 0 && ($largest === null || $vat > $lines[$largest]['vat_c'])) {
                $largest = $i;
            }
        }

        $gap = self::cents($stated) - $total;
        if ($gap !== 0 && $largest !== null && abs($gap) <= count($lines)) {
            $lines[$largest]['vat_c'] += $gap;
            $total += $gap;
            $gap = 0;
        }

        $net = $vat = $deductible = 0;
        $out = [];
        foreach ($lines as $line) {
            $netBase = self::cents($line['net_c'] / 100 / $exchangeRate);
            $vatBase = self::cents($line['vat_c'] / 100 / $exchangeRate);
            $net += $netBase;
            $vat += $vatBase;
            $deductible += $line['is_deductible'] ? $vatBase : 0;
            $out[] = [
                'label' => $line['label'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'vat_rate_id' => $line['vat_rate_id'],
                'regime' => $line['regime'], 'vat_rate' => $line['vat_rate'], 'is_deductible' => $line['is_deductible'] ? 1 : 0,
                'net_currency' => $line['net_c'] / 100, 'vat_currency' => $line['vat_c'] / 100, 'net_amount' => $netBase / 100, 'vat_amount' => $vatBase / 100,
            ];
        }

        return ['lines' => $out, 'total_currency' => $total / 100, 'net_amount' => $net / 100, 'vat_amount' => $vat / 100,
            'vat_deductible' => $deductible / 100, 'amount' => ($net + $vat) / 100, 'gap' => $gap / 100];
    }

    /** Note de crédit : mêmes montants, en négatif. */
    public static function negate(array $result): array
    {
        foreach (['total_currency', 'net_amount', 'vat_amount', 'vat_deductible', 'amount'] as $key) {
            $result[$key] = -$result[$key];
        }
        foreach ($result['lines'] as &$line) {
            foreach (['quantity', 'net_currency', 'vat_currency', 'net_amount', 'vat_amount'] as $key) {
                $line[$key] = -$line[$key];
            }
        }

        return $result;
    }

    private static function cents(float $value): int
    {
        return (int) round(round($value, 6) * 100);
    }
}
