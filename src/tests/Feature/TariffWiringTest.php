<?php

namespace Tests\Feature;

use App\Services\Tariff\KzhTariffCalculator;
use Tests\TestCase;

class TariffWiringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-01-01 12:00'));
    }

    /** Калькулятор приходит в TariffController через DI (без app() внутри метода). */
    public function test_calculate_endpoint_uses_injected_calculator(): void
    {
        $this->app->instance(KzhTariffCalculator::class, new class extends KzhTariffCalculator {
            public function __construct() {}

            public function calculate(int $distance, ?string $cargoEtsng, ?string $wagon, float $mass, int $kmZoneB = 0, ?string $date = null): array
            {
                return [
                    'status' => 'ok',
                    'rate' => 123456,
                    'approximate' => false,
                    'warnings' => [],
                    'breakdown' => ['stub' => true],
                ];
            }
        });

        $this->postJson('/api/tariff/calculate', [
            'distance' => 1100,
            'cargo_etsng' => '16101',
            'wagon' => 'крытый',
            'mass' => 68,
        ])
            ->assertOk()
            ->assertJson(['ok' => true, 'rate' => 123456, 'breakdown' => ['stub' => true]]);
    }

    /** Множители схемы 2 считаются с одним переиспользованием beltMultipliers; числа не изменились. */
    public function test_own_wagon_multipliers_are_stable(): void
    {
        $calc = new KzhTariffCalculator();

        $r = $calc->calculate(1100, '16101', 'крытый собственный', 68.0, 0, '2026-01-01');
        $this->assertSame('ok', $r['status']);
        $this->assertSame(202235, $r['rate']);
        $this->assertSame(['mzhs' => 110538, 'lt' => 88709, 'gk' => 2988, 'pv' => 0], $r['breakdown']['components']);
        $this->assertSame(117.91, $r['breakdown']['multiplier_m']);

        $r75 = $calc->calculate(1100, '16101', 'крытый собственный', 75.0, 0, '2026-01-01');
        $this->assertSame(214256, $r75['rate']);
        $this->assertSame(125.05, $r75['breakdown']['multiplier_m']);
    }
}
