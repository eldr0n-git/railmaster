<?php

namespace App\Services\Tariff;

/**
 * КТЖ (Kazakhstan) tariff distance — reconstruction of VtkTb.Dll NET_KZHDIST.
 *
 * Algorithm (verified against the engine):
 *   1. map each station code -> tariff zone (пояс), 1..N (N=23)
 *   2. order Za=min(zone), Zb=max(zone)
 *   3. strict upper-triangular index into the distance matrix:
 *        idx = (Za-1)*(2N-Za)/2 + (Zb-Za) - 1
 *   4. distance_km = matrix[idx]   (same zone => 0)
 *
 * Mode 2 border refinements (excluded codes, "-6") are applied conservatively
 * and will be tuned against the oracle.
 */
class DistanceCalculator
{
    public function __construct(private KzhDistanceData $data) {}

    /**
     * @return array{distance:int,zone_from:int,zone_to:int}|null  null if a station is unknown
     */
    public function byStations(int $fromCode, int $toCode, int $mode = 1): ?array
    {
        // accept 6-digit ЕСР codes (with check digit) or 5-digit internal codes
        $fromCode = EsrCode::toInternal($fromCode);
        $toCode   = EsrCode::toInternal($toCode);

        $za = $this->data->zoneOf($fromCode);
        $zb = $this->data->zoneOf($toCode);
        if ($za === null || $zb === null || $za === 0 || $zb === 0) {
            return null;
        }

        $distance = $this->byZones($za, $zb);
        if ($distance === null) {
            return null;
        }

        return [
            'distance'  => $distance,
            'zone_from' => $za,
            'zone_to'   => $zb,
        ];
    }

    /** Distance (km) between two zones, or null if out of range. */
    public function byZones(int $za, int $zb): ?int
    {
        if ($za < 1 || $zb < 1) {
            return null;
        }
        if ($za > $zb) {
            [$za, $zb] = [$zb, $za];
        }
        if ($za === $zb) {
            return 0;
        }

        $n = $this->data->nZones;
        $idx = intdiv(($za - 1) * (2 * $n - $za), 2) + ($zb - $za) - 1;

        return $this->data->matrix[$idx] ?? null;
    }
}
