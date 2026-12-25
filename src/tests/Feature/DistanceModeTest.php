<?php

namespace Tests\Feature;

use App\Services\Tariff\DistanceCalculator;
use App\Services\Tariff\KzhDistanceData;
use Tests\TestCase;

class DistanceModeTest extends TestCase
{
    private function calc(): DistanceCalculator
    {
        return new DistanceCalculator(new KzhDistanceData());
    }

    public function test_mode_1_is_default_and_keeps_normal_pairs(): void
    {
        $calc = $this->calc();

        $this->assertSame(1479, $calc->byStations(66200, 66490)['distance']);
        $this->assertSame($calc->byStations(66200, 66490, 1), $calc->byStations(66200, 66490));
        $this->assertSame(1200, $calc->byStations(66200, 69370, 1)['distance']);
    }

    /** Спец-коды NET_KZHDIST не сопоставляются с поясом ни в одном режиме. */
    public function test_special_codes_are_excluded_in_both_modes(): void
    {
        $calc = $this->calc();

        foreach ([71010, 70780, 68871, 71060, 69590] as $code) {
            $this->assertNull($calc->byStations(66200, $code, 1), "режим 1, код {$code}");
            $this->assertNull($calc->byStations(66200, $code, 2), "режим 2, код {$code}");
        }
        $this->assertNull($calc->byStations(66200, 69383, 1)); // кода нет в таблице станций
    }

    /** В режиме 2 пояса 18 и 19 дают ошибку (расстояние 0 в NET_KZHDIST). */
    public function test_mode_2_excludes_zones_18_and_19(): void
    {
        $calc = $this->calc();

        $this->assertSame(
            ['distance' => 3261, 'zone_from' => 1, 'zone_to' => 18],
            $calc->byStations(66200, 71040, 1),
        );
        $this->assertNull($calc->byStations(66200, 71040, 2)); // 71040 — пояс 18
        $this->assertNull($calc->byStations(66200, 70780, 2)); // 70780 — пояс 19
    }

    /** Режим 2: для станции 69370 из расстояния вычитается 6 км, но только если оно >= 6. */
    public function test_mode_2_subtracts_6_km_for_station_69370(): void
    {
        $calc = $this->calc();

        $this->assertSame(1200, $calc->byStations(66200, 69370, 1)['distance']);
        $this->assertSame(1194, $calc->byStations(66200, 69370, 2)['distance']);
        $this->assertSame(1194, $calc->byStations(69370, 66200, 2)['distance']); // симметрично
        $this->assertSame(0, $calc->byStations(69370, 69380, 2)['distance']);   // 0 км < 6: без вычитания
    }

    /** Режим 2: для пары поясов (8,10) расстояние 1385 км заменяется на 1382 км. */
    public function test_mode_2_replaces_1385_with_1382_for_zone_pair_8_10(): void
    {
        $calc = $this->calc();

        $this->assertSame(1385, $calc->byStations(68870, 71110, 1)['distance']); // пояс 8 -> 10
        $this->assertSame(1382, $calc->byStations(68870, 71110, 2)['distance']);
        $this->assertSame(1382, $calc->byStations(71110, 68870, 2)['distance']); // порядок станций не важен
    }

    /** Неизвестный режим обрабатывается как режим по умолчанию (1). */
    public function test_unknown_mode_falls_back_to_default(): void
    {
        $calc = $this->calc();

        $this->assertSame($calc->byStations(68870, 71110, 1), $calc->byStations(68870, 71110, 3));
        $this->assertSame(1200, $calc->byStations(66200, 69370, 99)['distance']);
    }

    public function test_distance_endpoint_accepts_mode(): void
    {
        $this->postJson('/api/tariff/distance', ['from' => 66200, 'to' => 69370, 'mode' => 2])
            ->assertOk()
            ->assertJson(['ok' => true, 'distance' => 1194, 'zone_from' => 1, 'zone_to' => 23]);

        $this->postJson('/api/tariff/distance', ['from' => 66200, 'to' => 71040, 'mode' => 2])
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'error' => 'station_not_found']);
    }
}
