<?php

namespace Tests\Feature;

use App\Services\Tariff\DistanceCalculator;
use App\Services\Tariff\KzhDistanceData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DistanceTest extends TestCase
{
    private function calc(): DistanceCalculator
    {
        return new DistanceCalculator(new KzhDistanceData());
    }

    /** Known station-pair distances reconstructed from VtkTb.Dll NET_KZHDIST. */
    public static function knownPairs(): array
    {
        return [
            'z1<->z2'  => [66200, 66490, 1479],
            'z1<->z23' => [66200, 69380, 1200],
            'z7<->z9'  => [68580, 69750, 1209],
            'same zone (z10)' => [71110, 71130, 0],
        ];
    }

    #[DataProvider('knownPairs')]
    public function test_known_station_distances(int $from, int $to, int $expected): void
    {
        $r = $this->calc()->byStations($from, $to);
        $this->assertNotNull($r, "stations $from/$to should resolve");
        $this->assertSame($expected, $r['distance']);
    }

    public function test_unknown_station_returns_null(): void
    {
        $this->assertNull($this->calc()->byStations(66200, 99999999));
    }

    public function test_distance_endpoint(): void
    {
        $this->postJson('/api/tariff/distance', ['from' => 66200, 'to' => 69380])
            ->assertOk()
            ->assertJson(['ok' => true, 'distance' => 1200, 'zone_from' => 1, 'zone_to' => 23]);
    }

    public function test_distance_matrix_fully_covered(): void
    {
        $data = new KzhDistanceData();
        $n = $data->nZones;
        $maxIdx = intdiv(($n - 2) * (2 * $n - ($n - 1)), 2) + 1 - 1; // last pair (N-1,N)
        $this->assertSame(($n * ($n - 1)) / 2, count($data->matrix));
    }
}
