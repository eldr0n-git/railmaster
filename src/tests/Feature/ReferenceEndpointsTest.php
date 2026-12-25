<?php

namespace Tests\Feature;

use App\Services\Tariff\KzhTariffCalculator;
use Tests\TestCase;

class ReferenceEndpointsTest extends TestCase
{
    public function test_cargoes_endpoint_lists_calibrated_groups(): void
    {
        $r = $this->getJson('/api/tariff/cargos')->assertOk();
        $r->assertJsonPath('ok', true);

        $cargoes = $r->json('cargoes');
        $this->assertNotEmpty($cargoes);

        foreach ($cargoes as $c) {
            $this->assertArrayHasKey('etsng', $c);
            $this->assertArrayHasKey('name', $c);
            $this->assertNotSame('', $c['name']);
            $this->assertMatchesRegularExpression('/^\d+$/', (string) $c['etsng']);
        }

        $codes = array_column($cargoes, 'etsng');
        $this->assertContains('161', $codes);   // уголь каменный
        $this->assertContains('226', $codes);   // нефть и продукты
    }

    public function test_wagons_endpoint_lists_schemes(): void
    {
        $r = $this->getJson('/api/tariff/wagons')->assertOk();
        $r->assertJsonPath('ok', true);

        $wagons = $r->json('wagons');
        $this->assertNotEmpty($wagons);

        $names = array_column($wagons, 'name');
        $this->assertContains('крытый', $names);

        foreach ($wagons as $w) {
            $this->assertArrayHasKey('scheme', $w);
            $this->assertContains($w['scheme'], [1, 2, null]);
        }
    }

    public function test_calculate_reports_all_component_multipliers(): void
    {
        $r = $this->postJson('/api/tariff/calculate', [
            'distance' => 1100, 'cargo_etsng' => '161', 'wagon' => 'крытый', 'mass' => 68,
            'date' => '2026-01-01',
        ])->assertOk();

        $r->assertJsonPath('ok', true);
        $r->assertJsonPath('breakdown.multipliers.mzhs', 142.22);
        $this->assertArrayHasKey('lt', $r->json('breakdown.multipliers'));
        $this->assertArrayHasKey('gk', $r->json('breakdown.multipliers'));
        $this->assertArrayHasKey('pv', $r->json('breakdown.multipliers'));
    }

    public function test_explicit_zone_b_overrides_the_estimate(): void
    {
        // Алматы I → Актобе I: 2252 км. Без km_zone_b зона B оценивается по неэлектрифицированной
        // части (1427 км) и совпадает с расчётом Полюса за первый период (01.01.2026);
        // при явном km_zone_b = 0 путь целиком в зоне A.
        $auto = $this->postJson('/api/tariff/calculate', [
            'from' => 700007, 'to' => 689503, 'cargo_etsng' => '16101', 'mass' => 68,
            'date' => '2026-01-01',
        ])->assertOk();
        $this->assertSame(769087, $auto->json('rate'));
        $this->assertSame(1427, $auto->json('breakdown.km_zone_b'));

        $explicit = $this->postJson('/api/tariff/calculate', [
            'from' => 700007, 'to' => 689503, 'cargo_etsng' => '16101', 'mass' => 68,
            'km_zone_b' => 0, 'date' => '2026-01-01',
        ])->assertOk();
        $this->assertSame(0, $explicit->json('breakdown.km_zone_b'));
        $this->assertNotSame(769087, $explicit->json('rate'));
        $this->assertSame(2252, $explicit->json('breakdown.km_zone_a'));
    }

    public function test_zone_estimate_is_flagged_as_approximate(): void
    {
        $r = $this->postJson('/api/tariff/calculate', [
            'from' => 700007, 'to' => 689503, 'cargo_etsng' => '16101', 'mass' => 68,
            'date' => '2026-01-01',
        ])->assertOk();

        $warnings = implode(' ', $r->json('warnings') ?? []);
        $this->assertStringContainsString('Зона B', $warnings);
    }

    public function test_rate_period_follows_the_shipment_date(): void
    {
        // тот же маршрут в периоде с 01.12.2026 — ставка выше (коэффициент применяется к МЖС и ЛТ)
        $dec = $this->postJson('/api/tariff/calculate', [
            'from' => 700007, 'to' => 689503, 'cargo_etsng' => '16101', 'mass' => 68,
            'date' => '2026-12-01',
        ])->assertOk();
        $this->assertSame(873107, $dec->json('rate'));
        $this->assertSame('2026-12-01', $dec->json('breakdown.rate_period.from'));
    }

    public function test_calculator_exposes_the_same_reference_data(): void
    {
        $calc = app(KzhTariffCalculator::class);
        $this->assertNotEmpty($calc->cargoGroups());
        $this->assertNotEmpty($calc->wagonTypes());
    }
}
