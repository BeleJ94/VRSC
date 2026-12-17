<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\InvoiceCalculator;
use PHPUnit\Framework\TestCase;

final class InvoiceCalculatorTest extends TestCase
{
    private static function line(float $quantity, float $price, float $rate = 16.0, bool $deductible = true, string $regime = 'taxable'): array
    {
        return ['label' => 'x', 'quantity' => $quantity, 'unit_price' => $price, 'vat_rate_id' => 1, 'regime' => $regime, 'vat_rate' => $rate, 'is_deductible' => $deductible];
    }

    public function testMixesRegimesAndDeductibility(): void
    {
        $r = InvoiceCalculator::compute([self::line(10, 20), self::line(1, 50, 16, false), self::line(2, 15, 0, true, 'exempt')], 1.0, 320.0);
        self::assertSame(0.0, (float) $r['gap']);
        self::assertEquals([280.0, 40.0, 32.0, 320.0], [$r['net_amount'], $r['vat_amount'], $r['vat_deductible'], $r['amount']]);
        self::assertSame(0, $r['lines'][2]['is_deductible'], 'Sans TVA, rien à déduire');
    }

    public function testSupplierRoundingOnTheTotalIsAbsorbedButARealGapIsReported(): void
    {
        $r = InvoiceCalculator::compute([self::line(1, 100.03), self::line(1, 100.03), self::line(1, 100.03)], 1.0, 348.10);
        self::assertEquals([0.0, 348.10, 300.09, 48.01], [$r['gap'], $r['amount'], $r['net_amount'], $r['vat_amount']], 'Deux centimes sur trois lignes');
        self::assertEquals(5.0, InvoiceCalculator::compute([self::line(1, 100)], 1.0, 121.0)['gap']);
        self::assertEquals(0.01, InvoiceCalculator::compute([self::line(1, 100, 0, false, 'exempt')], 1.0, 100.01)['gap'], 'Sans TVA, pas de tolérance');
    }

    public function testConvertsToTheApplicationCurrencyAndNegatesCredits(): void
    {
        $r = InvoiceCalculator::compute([self::line(1, 280000)], 2800.0, 324800.0);
        self::assertEquals([324800.0, 100.0, 16.0, 116.0], [$r['total_currency'], $r['net_amount'], $r['vat_amount'], $r['amount']]);
        $c = InvoiceCalculator::negate($r);
        self::assertEquals([-116.0, -16.0, -1.0, 280000.0], [$c['amount'], $c['vat_deductible'], $c['lines'][0]['quantity'], $c['lines'][0]['unit_price']]);
    }
}
