<?php

namespace App\Services\Tariff;

/**
 * Loads KZH (КТЖ) distance data extracted from VtkTb.Dll NET_KZHDIST:
 *   - station code -> tariff zone (пояс) map  (table 0x437E7C / 0x437EF8)
 *   - upper-triangular distance matrix         (table 0x437F34, 253 x uint16, km)
 *
 * Source JSON: database/seeders/data/distance_kzh.json
 */
class KzhDistanceData
{
    private static ?array $cache = null;

    /** @var array<int,int> station code => zone */
    public array $stationZone = [];
    /** @var int[] flattened upper-triangular distance matrix (km) */
    public array $matrix = [];
    public int $nZones = 23;
    /**
     * @var int[] спец-коды станций из distance_kzh.json (excluded_station_codes), которые
     *              NET_KZHDIST не сопоставляет с поясом. См. также DistanceCalculator::MODES.
     */
    public array $excluded = [];

    public function __construct(?string $path = null)
    {
        $path ??= database_path('seeders/data/distance_kzh.json');

        if (self::$cache === null || $path !== database_path('seeders/data/distance_kzh.json')) {
            $raw = file_get_contents($path);
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw); // strip UTF-8 BOM if present
            $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if ($path === database_path('seeders/data/distance_kzh.json')) {
                self::$cache = $json;
            }
        } else {
            $json = self::$cache;
        }

        $this->nZones   = (int) ($json['n_zones'] ?? 23);
        $this->matrix   = array_map('intval', $json['distance_matrix'] ?? []);
        $this->excluded = array_map('intval', $json['excluded_station_codes'] ?? []);
        foreach ($json['stations'] ?? [] as $s) {
            $this->stationZone[(int) $s['code']] = (int) $s['zone'];
        }
    }

    public function zoneOf(int $stationCode): ?int
    {
        return $this->stationZone[$stationCode] ?? null;
    }

    /** Исключён ли спец-код станции из поиска станция→пояс (список из distance_kzh.json). */
    public function isExcluded(int $stationCode): bool
    {
        return in_array($stationCode, $this->excluded, true);
    }
}
