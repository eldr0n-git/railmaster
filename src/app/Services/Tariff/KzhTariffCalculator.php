<?php

namespace App\Services\Tariff;

/**
 * КТЖ freight rate — reconstruction of VtkTb.Dll TARIFFKZH2004_GK (Прейскурант 10-01, Изд. 2004 Казахстана).
 *
 * Formula recovered by oracle from the live Полюс-2026 GUI (see C:/Ltr2026/REVERSE_ENGINEERING.md §7-12):
 *
 *   per_wagon_no_vat = Σ_c  mult_c · base_c           c ∈ {МЖС, ЛТ, ГК, ПВ}
 *     mult_c = round(N(d,q) · unit_c)                  N = integer belt number by distance d, corrected for mass q
 *     МЖС, ЛТ are ZONE-SPLIT: each zone's km share of base is charged and rounded separately,
 *     tariff zone A (937.48…) and B (884.41…); ГК, ПВ use the full distance (no split); ПВ base = 3705 (universal).
 *   per_tonne = per_wagon / mass ;  with_vat = per_wagon · 1.16 (НДС 16%).
 *
 * Verified to the тенге against the GUI (e.g. Алматы→Караганда 1100 км, уголь, 68 т, all Zone A:
 *   МЖС 142.22·937.48=133328, ЛТ 118.81·863.35=102575, ГК 3.445·1003=3455, ПВ 45.93·3705=170171,
 *   Σ=409529; /68=6022.49; ·1.16=475053.64).
 *
 * Own wagons (scheme 2) and tanks (schemes 19, 20, 27) use the same rates with per-belt tables (§12.10):
 *   scheme 2:  no ПВ; ЛТ, ГК = round((N − k) · unit_c), МЖС = round(N · unit) − c
 *   tanks:     mult_c = round(T · unit_c) · mass, T in steps of 0.1 by belt, independent of mass
 *
 * Calibration model (belts, units, per-cargo base rates by zone) lives in
 * database/seeders/data/tariff_kzh_model.json. Limitations are documented there — notably the
 * zone split (km per zone) is network topology and must be supplied by the caller (default: all Zone A).
 */
class KzhTariffCalculator
{
    private array $model;

    public function __construct(?string $path = null)
    {
        $path ??= database_path('seeders/data/tariff_kzh_model.json');
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path));
        $this->model = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param int         $distance   total tariff distance, km
     * @param string|null $cargoEtsng ЕТСНГ code (≥3 digits, with or without the check digit); mapped to a cargo
     * @param string|null $wagon      wagon type; see wagons_calibrated and schemes in the model. Null = treated as covered, with a warning.
     * @param float       $mass       wagon load, tonnes (≥ minimum norm)
     * @param int         $kmZoneB    km of the route lying in tariff zone B (base 884.41). 0 = entirely zone A.
     *                               Зона — это ТОПОЛОГИЯ (магистрали Алматы = зона A; западнее Арыса, восток и
     *                               ветки = зона B), а не вид тяги; задаётся вызывающим.
     * @param string|null $date       shipment date, Y-m-d; selects the rate period (§12.18). Null = today in Kazakhstan.
     *
     * @return array{status:string,rate:?int,breakdown:array,approximate?:bool,warnings?:list<string>}
     */
    public function calculate(int $distance, ?string $cargoEtsng, ?string $wagon, float $mass, int $kmZoneB = 0, ?string $date = null): array
    {
        $date ??= now('Asia/Almaty')->toDateString();
        $cargo = $this->findCargo($cargoEtsng);
        if ($cargo === null) {
            return [
                'status' => 'cargo_unmapped',
                'rate' => null,
                'breakdown' => [
                    'distance_km' => $distance,
                    'cargo_etsng' => $cargoEtsng,
                    'known_groups' => array_map(fn ($c) => $c['name'], $this->model['cargoes']),
                    'note' => 'Код груза не сопоставлен с калиброванной группой ЕТСНГ. Укажите cargo_etsng из известных групп.',
                ],
            ];
        }

        $warnings = [];
        $wagonName = mb_strtolower(trim((string) $wagon));
        $scheme = $this->schemeFor($wagonName, $cargoEtsng, $warnings);
        if (!$this->schemeCalibrated($scheme)) {
            return [
                'status' => 'wagon_not_calibrated',
                'rate' => null,
                'breakdown' => [
                    'distance_km' => $distance,
                    'wagon' => $wagon,
                    'scheme' => $scheme,
                    'known_wagons' => $this->knownWagons(),
                    'note' => 'Для этого типа вагона или этого груза в цистерне ставка не откалибрована: откалиброваны схемы 1, 2, 19, 20 и 27.',
                ],
            ];
        }

        $period = $this->ratePeriod($date);
        if ($period === null) {
            return [
                'status' => 'date_not_covered',
                'rate' => null,
                'breakdown' => [
                    'distance_km' => $distance,
                    'rate_date' => $date,
                    'note' => 'Для этой даты нет ставок: тариф известен с '.$this->model['rate_periods']['periods'][0]['from'].'.',
                ],
            ];
        }
        if (!$period['verified']) {
            $warnings[] = 'Ставки, действующие с '.date('d.m.Y', strtotime($period['from'])).', взяты из справочника Полюса и ещё не сверены с его расчётом.';
        }

        $full = max(1, $distance);
        $kmB = max(0, min($kmZoneB, $full));
        $kmA = $full - $kmB;

        if ($wagonName === '') {
            $warnings[] = 'Тип вагона не указан: расчёт как для крытого вагона.';
        }

        [$n68, $beltMeasured] = $this->beltNumber($full);
        if (!$beltMeasured) {
            $warnings[] = 'Тарифный пояс для этого расстояния не снят: множитель интерполирован.';
        }

        $tableMeasured = true;
        if ($scheme === 1) {
            $n = $this->applyMass($n68, $full, $mass, $warnings);
            $m = $this->beltMultipliers($n);
            $massExact = $mass == $this->model['multiplier']['mass']['reference_t'];
        } elseif ($scheme === 2) {
            $n = $this->applyMass($n68, $full, $mass, $warnings);
            [$m, $tableMeasured] = $this->ownWagonMultipliers($n68, $n);
            $massExact = $mass == $this->model['multiplier']['mass']['reference_t'];
        } else {
            $n = $n68;
            [$m, $tableMeasured] = $this->tankMultipliers($scheme, $n68, $mass);
            $massExact = $this->tankMassChecked($mass, $warnings);
        }
        if ($beltMeasured && !$tableMeasured) {
            $warnings[] = "Для схемы {$scheme} этот пояс не снят: множитель интерполирован.";
        }

        $a = $this->ratesOn($cargo['a'], $cargo, $period);
        $b = $this->ratesOn($cargo['b'], $cargo, $period);

        // split components (МЖС, ЛТ): the GUI rounds each zone's share on its own
        $split = fn (float $m, float $ba, float $bb): int
            => (int) (round($m * $ba * $kmA / $full) + round($m * $bb * $kmB / $full));

        $chMzhs = $split($m['mzhs'], $a['mzhs'], $b['mzhs']);
        $chLt   = $split($m['lt'], $a['lt'], $b['lt']);
        $chGk   = (int) round($m['gk'] * $a['gk']);            // no zone split
        $chPv   = isset($m['pv']) ? (int) round($m['pv'] * $this->model['pv_base']) : 0; // no zone split; own wagons have no ПВ

        $perWagon = $chMzhs + $chLt + $chGk + $chPv;
        $vat = (float) $this->model['vat'];
        $withVat = round($perWagon * (1 + $vat), 2);

        return [
            'status' => 'ok',
            'rate' => $perWagon, // тенге за вагон, без НДС
            'approximate' => !$beltMeasured || !$tableMeasured || !$massExact || !$period['verified'],
            'warnings' => $warnings,
            'breakdown' => [
                'distance_km'   => $full,
                'km_zone_a'     => $kmA,
                'km_zone_b'     => $kmB,
                'cargo'         => $cargo['name'],
                'cargo_etsng'   => $cargoEtsng,
                'wagon'         => $wagon,
                'scheme'        => $scheme,
                'mass_t'        => $mass,
                'belt_n'        => round($n, 2),
                'multiplier_m'  => $m['mzhs'],
                'multipliers'   => $m,
                'rate_date'     => $date,
                'rate_period'   => ['from' => $period['from'], 'to' => $period['to']],
                'base_rates'    => ['zone_a' => $a, 'zone_b' => $b],
                'components'    => [
                    'mzhs' => $chMzhs,
                    'lt'   => $chLt,
                    'gk'   => $chGk,
                    'pv'   => $chPv,
                ],
                'per_wagon_no_vat'   => $perWagon,
                'per_wagon_with_vat' => $withVat,
                'per_tonne_no_vat'   => $mass > 0 ? round($perWagon / $mass, 2) : null,
                'per_tonne_with_vat' => $mass > 0 ? round($withVat / $mass, 2) : null,
                'currency' => 'KZT',
                'note' => 'Реконструкция TARIFFKZH2004_GK: МЖС+ЛТ+ГК+ПВ, ступенчатый множитель. Зона B задаётся kmZoneB (по умолчанию весь путь — зона A).',
            ],
        ];
    }

    /** Rate period of a shipment date (Y-m-d), null before the first one. */
    private function ratePeriod(string $date): ?array
    {
        foreach ($this->model['rate_periods']['periods'] as $period) {
            if ($period['from'] <= $date && ($period['to'] === null || $date <= $period['to'])) {
                return $period;
            }
        }

        return null;
    }

    /** Base rates of one zone in a rate period: МЖС and ЛТ are indexed, the rest is not. */
    private function ratesOn(array $rates, array $cargo, array $period): array
    {
        if ($cargo['indexed'] ?? true) {
            foreach ($period['factor'] as $c => $factor) {
                $rates[$c] = round($rates[$c] * $factor, 2);
            }
        }

        return $rates;
    }

    /**
     * N(d): tariff belt number by distance (§12.3).
     * Between measured belts N is interpolated by belt centres, beyond them extrapolated along the nearest pair.
     * A belt with a fourth element false was inferred rather than measured (§12.12).
     *
     * @return array{0:float,1:bool} [N, belt was measured]
     */
    private function beltNumber(int $d): array
    {
        $belts = $this->model['multiplier']['belts']; // sorted [[from_km, to_km, N, measured?], ...]
        foreach ($belts as $belt) {
            [$from, $to, $n] = $belt;
            if ($from <= $d && $d <= $to) {
                return [(float) $n, $belt[3] ?? true];
            }
        }

        $last = count($belts) - 1;
        $i = 0;
        while ($i < $last - 1 && $d > $belts[$i + 1][1]) {
            $i++;
        }
        $x0 = ($belts[$i][0] + $belts[$i][1]) / 2;
        $x1 = ($belts[$i + 1][0] + $belts[$i + 1][1]) / 2;
        $n0 = $belts[$i][2];
        $n1 = $belts[$i + 1][2];

        return [(float) round($n0 + ($n1 - $n0) * ($d - $x0) / ($x1 - $x0)), false];
    }

    /** N(d,q): corrects the belt number for mass; adds a warning where the result is not reliable. */
    private function applyMass(float $n, int $d, float $mass, array &$warnings): float
    {
        $cfg = $this->model['multiplier']['mass'];
        $x = $mass - $cfg['reference_t'];

        if ($mass < $cfg['min_checked_t']) {
            $warnings[] = "Масса ниже {$cfg['min_checked_t']} т: минимальная весовая норма не проверена.";
        }
        if ($mass > $cfg['max_checked_t']) {
            $warnings[] = "Масса выше {$cfg['max_checked_t']} т: поправка на массу не проверена.";
        }

        if ($x < 0) {
            $slope = $cfg['below_k'] * ($n - $cfg['below_n0']);
            $y = -$x;
            // near 68 t the drop follows a line through zero, so there is no jump (§12.12)
            $drop = $slope * min($cfg['below_near_a'] * $y, $y + $cfg['below_c']);

            return round($n - $drop);
        }

        return round($n + $d * ($cfg['above_1_per_km_t'] * $x + $cfg['above_2_per_km_t2'] * $x * $x));
    }

    /** mult_c = round(N × units_c, decimals_c). */
    private function beltMultipliers(float $n): array
    {
        $m = [];
        foreach (array_keys($this->model['multiplier']['units']) as $c) {
            $m[$c] = $this->beltMultiplier($n, $c);
        }

        return $m;
    }

    /** Множитель одной составляющей: round(N × units_c, decimals_c). */
    private function beltMultiplier(float $n, string $component): float
    {
        return round(
            $n * $this->model['multiplier']['units'][$component],
            $this->model['multiplier']['decimals'][$component],
        );
    }

    /**
     * Scheme 2 (§12.10): k and c depend on the belt at 68 t, N carries the mass correction.
     *
     * @return array{0:array<string,float>,1:bool} [multipliers, belt was measured]
     */
    private function ownWagonMultipliers(float $n68, float $n): array
    {
        [[$k, $c], $measured] = $this->beltTable($this->model['schemes']['own_wagon']['belts'], $n68);
        // beltMultipliers($n) считаем один раз; для МЖС переиспользуем результат,
        // а для уменьшенного пояса (N - k) нужны только ЛТ и ГК
        $base = $this->beltMultipliers($n);
        $reducedN = $n - round($k);

        return [[
            'mzhs' => round($base['mzhs'] - round($c, 2), 2),
            'lt'   => $this->beltMultiplier($reducedN, 'lt'),
            'gk'   => $this->beltMultiplier($reducedN, 'gk'),
        ], $measured];
    }

    /**
     * Tank schemes (§12.10): per-tonne multiplier from T by belt, charge proportional to mass.
     *
     * @return array{0:array<string,float>,1:bool} [multipliers, every T was measured]
     */
    private function tankMultipliers(int $scheme, float $n68, float $mass): array
    {
        $schemes = $this->model['schemes']['tank']['schemes'];
        $cfg = $schemes[$scheme];
        $decimals = $this->model['multiplier']['decimals'];

        $measured = true;
        $mult = function (array $table, float $unit, int $digits) use ($n68, $mass, &$measured): float {
            [[$t10], $known] = $this->beltTable($table, $n68);
            $measured = $measured && $known;

            return round(round(round($t10) / 10 * $unit, $digits) * $mass, $digits);
        };

        $m = [];
        foreach ($this->model['multiplier']['units'] as $c => $unit) {
            if ($c !== 'pv' || empty($cfg['no_pv'])) {
                $m[$c] = $mult($cfg['t10'], $unit, $decimals[$c]);
            }
        }
        if (isset($cfg['mzhs'])) {
            $m['mzhs'] = $mult($schemes[$cfg['mzhs']['t10_of']]['t10'], $cfg['mzhs']['unit'], $decimals['mzhs']);
        }

        return [$m, $measured];
    }

    /** Tanks: the charge stayed proportional at the measured masses; outside them adds a warning and returns false. */
    private function tankMassChecked(float $mass, array &$warnings): bool
    {
        $cfg = $this->model['schemes']['tank']['mass'];

        if ($mass < $cfg['min_checked_t']) {
            $warnings[] = "Масса ниже {$cfg['min_checked_t']} т: минимальная весовая норма для цистерн не проверена.";

            return false;
        }
        if ($mass > $cfg['max_checked_t']) {
            $warnings[] = "Масса выше {$cfg['max_checked_t']} т: пропорциональность массе для цистерн не проверена.";

            return false;
        }

        return true;
    }

    /**
     * Row of a per-belt table [[N, v1, v2, ...], ...] sorted by N.
     * Between rows the values are interpolated by N, beyond them extrapolated along the nearest pair.
     *
     * @return array{0:list<float>,1:bool} [values, row was measured]
     */
    private function beltTable(array $rows, float $n): array
    {
        foreach ($rows as $row) {
            if ($row[0] == $n) {
                return [array_slice($row, 1), true];
            }
        }

        $last = count($rows) - 1;
        $i = 0;
        while ($i < $last - 1 && $n > $rows[$i + 1][0]) {
            $i++;
        }
        $from = $rows[$i];
        $to = $rows[$i + 1];
        $share = ($n - $from[0]) / ($to[0] - $from[0]);

        $values = [];
        for ($j = 1; $j < count($from); $j++) {
            $values[] = $from[$j] + ($to[$j] - $from[$j]) * $share;
        }

        return [$values, false];
    }

    /** Tariff scheme of a wagon name, null if the name is unknown. In tanks it follows the cargo group (§12.10). */
    private function schemeFor(string $wagonName, ?string $cargoEtsng, array &$warnings): ?int
    {
        if ($wagonName === '' || in_array($wagonName, $this->model['wagons_calibrated'], true)) {
            return 1;
        }
        if (in_array($wagonName, $this->model['schemes']['own_wagon']['wagons'], true)) {
            return 2;
        }

        $tank = $this->model['schemes']['tank'];
        $group = $this->findByEtsng($tank['groups'], $cargoEtsng);
        if (in_array($wagonName, $tank['wagons'], true)) {
            return $group['scheme'] ?? $tank['other_scheme'];
        }
        if (in_array($wagonName, $tank['own_wagons'], true)) {
            if (isset($group['own_specialised'])) {
                $warnings[] = "Расчёт по схеме {$tank['own_scheme']}, как для цистерны без специализации. Для специализированной цистерны действует схема {$group['own_specialised']}, она не откалибрована.";
            }

            return $tank['own_scheme'];
        }

        return null;
    }

    private function schemeCalibrated(?int $scheme): bool
    {
        return $scheme !== null
            && ($scheme === 1 || $scheme === 2 || isset($this->model['schemes']['tank']['schemes'][$scheme]));
    }

    /** Справочник групп груза: коды ЕТСНГ и название (для UI и выпадающих списков). */
    public function cargoGroups(): array
    {
        $out = [];
        foreach ($this->model['cargoes'] as $cargo) {
            foreach ($cargo['etsng'] as $code) {
                $out[] = ['etsng' => (string) $code, 'name' => $cargo['name']];
            }
        }

        return $out;
    }

    /** Справочник типов вагона с тарифной схемой (1 — общий парк, 2 — собственный, 19/20/27 — цистерны). */
    public function wagonTypes(): array
    {
        $out = [];
        foreach ($this->model['wagons_calibrated'] as $w) {
            $out[] = ['name' => $w, 'scheme' => 1];
        }
        foreach ($this->model['schemes']['own_wagon']['wagons'] as $w) {
            $out[] = ['name' => $w, 'scheme' => 2];
        }
        foreach ($this->model['schemes']['tank']['wagons'] as $w) {
            $out[] = ['name' => $w, 'scheme' => null];
        }
        foreach ($this->model['schemes']['tank']['own_wagons'] as $w) {
            $out[] = ['name' => $w, 'scheme' => null];
        }

        return $out;
    }

    private function knownWagons(): array
    {
        $schemes = $this->model['schemes'];

        return array_merge($this->model['wagons_calibrated'], $schemes['own_wagon']['wagons'], $schemes['tank']['wagons'], $schemes['tank']['own_wagons']);
    }

    private function findCargo(?string $etsng): ?array
    {
        return $this->findByEtsng($this->model['cargoes'], $etsng);
    }

    /** ЕТСНГ code → entry: listed exact codes (first 5 digits, the 6th is a check digit) win over the leading 3 digits. */
    private function findByEtsng(array $entries, ?string $etsng): ?array
    {
        $digits = preg_replace('/\D/', '', (string) $etsng);
        if (strlen($digits) < 3) {
            return null;
        }

        $code = substr($digits, 0, 5);
        foreach ($entries as $e) {
            if (in_array($code, $e['etsng_codes'] ?? [], true)) {
                return $e;
            }
        }

        $group = (int) substr($digits, 0, 3);
        foreach ($entries as $e) {
            if (in_array($group, $e['etsng'], true)) {
                return $e;
            }
        }

        return null;
    }
}
