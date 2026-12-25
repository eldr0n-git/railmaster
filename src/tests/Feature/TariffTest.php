<?php

namespace Tests\Feature;

use App\Services\Tariff\KzhTariffCalculator;
use Tests\TestCase;

class TariffTest extends TestCase
{
    /** The reference rows were shot at the rates of the first period (to 20.09.2026). */
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-01-01 12:00'));
    }

    private function calc(): KzhTariffCalculator
    {
        return new KzhTariffCalculator();
    }

    /**
     * Rates by shipment date (§12.18): МЖС ×1.235 from 21.09.2026, ЛТ ×1.235 from 01.12.2026.
     * The December sums are calculations of the new Полюс (kzh_oracle_series10.csv). The autumn sum follows from
     * its Ltr.Cnf only, so that period stays flagged approximate.
     */
    public function test_rates_follow_the_shipment_date(): void
    {
        $sums = [
            '2026-01-01' => 409529, '2026-09-20' => 409529, // 142.22 × 937.48, 118.81 × 863.35
            '2026-09-21' => 440862, '2026-11-30' => 440862, // 142.22 × 1157.79
            '2026-12-01' => 464966, '2027-06-01' => 464966, // and 118.81 × 1066.23
        ];
        foreach ($sums as $date => $expected) {
            $r = $this->calc()->calculate(1100, '16101', 'крытый', 68.0, 0, $date);
            $autumn = $date >= '2026-09-21' && $date <= '2026-11-30';

            $this->assertSame($expected, $r['rate'], $date);
            $this->assertSame([3455, 170171], [$r['breakdown']['components']['gk'], $r['breakdown']['components']['pv']], $date);
            $this->assertSame($autumn, $r['approximate'], $date);
            $this->assertSame($autumn, $r['warnings'] !== [], $date);
        }
    }

    /** Алматы I → Актобе I in the new Полюс: both traction kinds, every component (kzh_oracle_series10.csv). */
    public function test_december_rates_with_diesel_traction_match_to_the_tenge(): void
    {
        $r = $this->calc()->calculate(2252, '16101', 'универсальный крытый', 68.0, 1427, '2026-12-23');

        $this->assertSame(873107, $r['rate']);
        $this->assertSame(['mzhs' => 185078 + 113421, 'lt' => 160887 + 87261, 'gk' => 6496, 'pv' => 319964], $r['breakdown']['components']);
        $this->assertSame([1157.79, 1066.23], [$r['breakdown']['base_rates']['zone_a']['mzhs'], $r['breakdown']['base_rates']['zone_a']['lt']]);
        $this->assertSame([1092.25, 1136.53], [$r['breakdown']['base_rates']['zone_b']['mzhs'], $r['breakdown']['base_rates']['zone_b']['lt']]);
        $this->assertFalse($r['approximate']);
    }

    public function test_default_date_is_today_in_kazakhstan(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-11-30 20:00', new \DateTimeZone('UTC'))); // 01.12 01:00 in Almaty

        $r = $this->calc()->calculate(1100, '16101', 'крытый', 68.0, 0);

        $this->assertSame('2026-12-01', $r['breakdown']['rate_date']);
        $this->assertSame(464966, $r['rate']);
    }

    public function test_date_before_the_first_period_has_no_rate(): void
    {
        $r = $this->calc()->calculate(1100, '16101', 'крытый', 68.0, 0, '2025-12-31');

        $this->assertSame('date_not_covered', $r['status']);
        $this->assertNull($r['rate']);
    }

    /** Zone A rates [ЕТСНГ, МЖС, ЛТ] of Ltr.Cnf from 01.12.2026, shown there without decimals. LPG was not indexed. */
    public function test_rates_from_december_match_the_polus_cargo_table(): void
    {
        $table = [
            ['16101', 1157, 1066], ['20101', 6237, 7406], ['21101', 4374, 2550], ['22602', 4374, 2550], ['22601', 1671, 1082],
            ['12101', 2549, 1662], ['23101', 2549, 1175], ['01101', 1308, 1073], ['33101', 5231, 2881], ['31101', 4740, 2808],
            ['31601', 4740, 2944], ['151060', 3246, 2645], ['07201', 4883, 2910], ['59101', 3571, 2126],
        ];
        foreach ($table as [$etsng, $mzhs, $lt]) {
            $a = $this->calc()->calculate(1100, $etsng, 'крытый', 68.0, 0, '2026-12-01')['breakdown']['base_rates']['zone_a'];

            $this->assertSame([$mzhs, $lt], [(int) $a['mzhs'], (int) $a['lt']], $etsng);
        }
    }

    public function test_calculate_endpoint_takes_a_date(): void
    {
        $body = ['distance' => 1100, 'cargo_etsng' => '16101', 'wagon' => 'крытый', 'mass' => 68];

        $this->postJson('/api/tariff/calculate', $body + ['date' => '2026-12-23'])->assertOk()
            ->assertJson(['rate' => 464966,'breakdown' => ['rate_period' => ['from' => '2026-12-01', 'to' => null]]]);
        $this->postJson('/api/tariff/calculate', $body + ['date' => '23.12.2026'])->assertStatus(422);
    }

    /**
     * Reference oracle case captured from the live Полюс-2026 GUI:
     * Алматы I → Караганда-Сортировочная = 1100 км, уголь (ЕТСНГ 161),
     * повагонная / универсальный крытый / общий парк, вес 68 т, целиком зона A.
     * GUI breakdown: МЖС 133328 + ЛТ 102575 + ГК 3455 + ПВ 170171 = 409529 ₸/вагон,
     *               с тонны 6022.49, с НДС 475053.64.
     */
    public function test_reference_coal_1100km_zoneA(): void
    {
        $r = $this->calc()->calculate(1100, '16101', 'универсальный крытый', 68.0, 0);

        $this->assertSame('ok', $r['status']);
        $b = $r['breakdown'];

        // headline per-wagon rate matches the GUI to the tenge
        $this->assertSame(409529, $r['rate']);
        $this->assertSame(409529, $b['per_wagon_no_vat']);

        // component breakdown (ЛТ/ПВ within a few ₸ of the GUI due to weight rounding)
        $this->assertSame(133328, $b['components']['mzhs']);
        $this->assertSame(3455, $b['components']['gk']);
        $this->assertEqualsWithDelta(102575, $b['components']['lt'], 3);
        $this->assertEqualsWithDelta(170171, $b['components']['pv'], 3);

        // derived figures
        $this->assertEqualsWithDelta(6022.49, $b['per_tonne_no_vat'], 0.05);
        $this->assertEqualsWithDelta(475053.64, $b['per_wagon_with_vat'], 3.0);
        $this->assertSame(1100, $b['km_zone_a']);
        $this->assertSame(0, $b['km_zone_b']);
    }

    /**
     * Split route (crosses the Arys zone boundary): Алматы → Кызылорда = 1219 км,
     * 825 км в зоне A + 394 км в зоне B. Base rate is blended per zone; guards the
     * zone-split arithmetic (regression value, exact under the current model).
     */
    public function test_split_route_blends_zone_bases(): void
    {
        $r = $this->calc()->calculate(1219, '16101', 'универсальный крытый', 68.0, 394);

        $this->assertSame('ok', $r['status']);
        $b = $r['breakdown'];
        $this->assertSame(825, $b['km_zone_a']);
        $this->assertSame(394, $b['km_zone_b']);
        // Zone-B МЖС base (884.41) is cheaper than zone A (937.48): blended МЖС is
        // below the all-zone-A value at the same distance.
        $allA = $this->calc()->calculate(1219, '16101', 'универсальный крытый', 68.0, 0);
        $this->assertLessThan($allA['breakdown']['components']['mzhs'], $b['components']['mzhs']);
        // regression guard for the full per-wagon rate
        $this->assertSame(455082, $r['rate']);
    }

    /**
     * Rows of C:/Ltr2026/_tools/extract/kzh_oracle_series2.csv (68 т, уголь, сх.1): [km, km zone B, ₸/вагон].
     * Covers equal charge inside a belt, the jump between belts and Петропавловск on the same belt as Кушмурун.
     */
    public function test_oracle_routes_match_to_the_tenge(): void
    {
        $routes = [
            [930, 0, 368415], [952, 0, 368415], [956, 0, 368415], [965, 0, 381067],
            [934, 109, 368333], [1056, 0, 409529], [1374, 418, 500912], [1385, 0, 501205],
            [1394, 1341, 500279], [1403, 1341, 516103], [1614, 0, 586618], [1765, 151, 616554],
            [1809, 195, 646567], [1834, 0, 646701], [100, 55, 110555],
            // kzh_oracle_series3.csv: belts added after the model forecast was checked (§12.8)
            [27, 0, 88545], [57, 57, 97822], [347, 347, 186198], [574, 0, 260893], [780, 0, 319391],
            [1122, 0, 425330], [1158, 0, 441122], [1296, 471, 470838], [1464, 0, 532852], [1576, 0, 554970],
            [2158, 1333, 737511], [2550, 1725, 860590], [2859, 2034, 952138], [3078, 2863, 1011712], [3253, 3038, 1073243],
        ];

        foreach ($routes as [$km, $kmB, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'универсальный крытый', 68.0, $kmB);

            $this->assertSame($expected, $r['rate'], "{$km} км");
            $this->assertFalse($r['approximate'], "{$km} км");
        }
    }

    public function test_mass_changes_the_wagon_charge(): void
    {
        $rows = [
            [1100, 0, 40.0, 369970], [1100, 0, 60.0, 396867], [1394, 1341, 40.0, 449801],
            [543, 0, 75.0, 262485], [1100, 0, 75.0, 430063], [1394, 1341, 75.0, 527134], [2252, 1427, 80.0, 852789],
        ];

        foreach ($rows as [$km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'универсальный крытый', $mass, $kmB);

            $this->assertEqualsWithDelta($expected, $r['rate'], $expected * 0.0065, "{$km} км, {$mass} т");
            $this->assertTrue($r['approximate']);
        }
    }

    /**
     * Rows of C:/Ltr2026/_tools/extract/kzh_oracle_series4.csv (сх.1): [ЕТСНГ, km, km zone B, mass, ₸/вагон].
     * Other cargoes share the belts and the mass correction of coal, only the base rates differ.
     */
    public function test_other_cargoes_match_to_the_tenge(): void
    {
        $rows = [
            ['01101', 1100, 0, 68.0, 427812], ['01101', 347, 347, 68.0, 194101], ['01101', 2252, 1427, 68.0, 802350],
            ['12101', 1100, 0, 68.0, 628407], ['12101', 347, 347, 68.0, 283506], ['12101', 2252, 1427, 68.0, 1174347],
            ['31101', 1100, 0, 68.0, 995199], ['31101', 347, 347, 68.0, 447412], ['31101', 2252, 1427, 68.0, 1855657],
            ['21101', 1100, 0, 68.0, 928020], ['21101', 347, 347, 68.0, 417149], ['21101', 2252, 1427, 68.0, 1730239],
            ['20101', 2252, 1427, 68.0, 3038529], ['22601', 2252, 1427, 68.0, 1008148], ['23101', 2252, 1427, 68.0, 1082632],
            ['33101', 2252, 1427, 68.0, 1971729], ['31601', 2252, 1427, 68.0, 1881214], ['151060', 2252, 1427, 68.0, 1510717],
            ['07201', 2252, 1427, 68.0, 1902597], ['59101', 2252, 1427, 68.0, 1477392],
            ['01101', 2252, 1427, 75.0, 845182], ['31101', 2252, 1427, 75.0, 1954722],
        ];

        foreach ($rows as [$etsng, $km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, $etsng, 'универсальный крытый', $mass, $kmB);

            $this->assertSame($expected, $r['rate'], "{$etsng}, {$km} км, {$mass} т");
        }

        // The correction below 68 t is a fit: 2252 км, 40 т stays 0.23% high on every cargo (§12.11).
        foreach ([['01101', 716683], ['31101', 1657519], ['23101', 967038], ['33101', 1761198]] as [$etsng, $expected]) {
            $r = $this->calc()->calculate(2252, $etsng, 'универсальный крытый', 40.0, 1427);

            $this->assertEqualsWithDelta($expected, $r['rate'], $expected * 0.0025, $etsng);
        }
    }

    /**
     * Rows of kzh_oracle_series6.csv (scheme 1, coal): [km, km zone B, mass, ₸/вагон].
     * The coefficients of the correction were fitted on these rows, so this guards against regressions and proves no more.
     */
    public function test_mass_below_68t_matches_on_short_distances(): void
    {
        $exact = [
            [156, 0, 40.0, 118582], [263, 0, 40.0, 151777], [347, 347, 40.0, 170427], [407, 0, 40.0, 188149], [543, 0, 40.0, 227670],
            [780, 0, 40.0, 289353], [57, 57, 60.0, 96278], [156, 0, 60.0, 124917], [263, 0, 60.0, 159696], [347, 347, 60.0, 181474],
            [407, 0, 60.0, 199217], [543, 0, 60.0, 243498], [780, 0, 60.0, 309917], [2252, 1427, 60.0, 742224],
            [263, 0, 50.0, 154954], [543, 0, 50.0, 235589],
        ];
        foreach ($exact as [$km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'универсальный крытый', $mass, $kmB);

            $this->assertSame($expected, $r['rate'], "{$km} км, {$mass} т");
            $this->assertTrue($r['approximate'], "{$km} км, {$mass} т");
        }

        // One N is about 1.8% at these distances.
        foreach ([[27, 0, 40.0, 85358], [57, 57, 40.0, 93098], [27, 0, 60.0, 88545]] as [$km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'универсальный крытый', $mass, $kmB);

            $this->assertEqualsWithDelta($expected, $r['rate'], $expected * 0.019, "{$km} км, {$mass} т");
            $this->assertTrue($r['approximate'], "{$km} км, {$mass} т");
        }
    }

    /** The two lines of the correction meet near 62.7 t and reach N68 at 68 t: the charge grows with mass without a jump. */
    public function test_mass_correction_below_68t_has_no_jump(): void
    {
        foreach ([27, 156, 543, 1100, 2252] as $km) {
            $previous = $this->calc()->calculate($km, '16101', 'крытый', 30.0, 0)['rate'];
            for ($mass = 30.5; $mass <= 68.0; $mass += 0.5) {
                $rate = $this->calc()->calculate($km, '16101', 'крытый', $mass, 0)['rate'];

                $this->assertGreaterThanOrEqual($previous, $rate, "{$km} км, {$mass} т");
                $this->assertEqualsWithDelta($previous, $rate, $previous * 0.02, "{$km} км, {$mass} т");
                $previous = $rate;
            }
        }
    }

    /**
     * Rows of kzh_oracle_series7.csv (random shipments, scheme 1): [ЕТСНГ, wagon, km, km zone B, mass, ₸/вагон].
     * They were a blind check of the former model; below_near_a was then fitted on them (§12.12), so this guards against regressions.
     */
    public function test_mass_between_60_and_68t_matches_series7(): void
    {
        $rows = [
            ['16101', 'универсальный крытый', 2220, 1395, 63.0, 751723], ['31101', 'полувагон', 1994, 1867, 63.0, 1590121],
            ['151060', 'полувагон', 1625, 1324, 64.0, 1128034], ['23101', 'универсальный крытый', 1766, 97, 64.0, 859285],
            ['31601', 'универсальный крытый', 1314, 1222, 60.0, 1146944],
        ];
        foreach ($rows as [$etsng, $wagon, $km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, $etsng, $wagon, $mass, $kmB);

            $this->assertSame($expected, $r['rate'], "{$etsng}, {$km} км, {$mass} т");
        }
    }

    /** At 466-468 km the correction near 68 t still removes one N too many (§12.12): within one N and flagged. */
    public function test_mass_near_68t_at_466_468_km_is_within_one_belt_number(): void
    {
        foreach ([['23101', 'универсальный крытый', 468, 239, 65.0, 311842], ['31101', 'платформа', 466, 466, 61.0, 523279]] as [$etsng, $wagon, $km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, $etsng, $wagon, $mass, $kmB);

            $this->assertEqualsWithDelta($expected, $r['rate'], $expected * 0.008, "{$km} км");
            $this->assertTrue($r['approximate'], "{$km} км");
        }
    }

    /**
     * Rows of kzh_oracle_series8b.csv (coal, covered, 68 т): [km, km zone B, ₸/вагон].
     * The 20/30/40 km grid below 641 km was read from these rows (§12.13), so this guards against regressions.
     */
    public function test_belt_grid_below_641_km(): void
    {
        $rows = [
            [71, 71, 104146], [137, 137, 121497], [158, 158, 127820], [179, 179, 132572], [203, 0, 145451], [219, 219, 145172],
            [226, 226, 151485], [238, 0, 151777], [246, 246, 157799], [261, 261, 164122], [262, 262, 164122], [274, 274, 164122],
            [284, 284, 170427], [299, 0, 170754], [330, 330, 176749], [355, 355, 186198], [367, 0, 196067], [391, 0, 205533],
            [399, 0, 205533], [420, 13, 205521], [426, 0, 215054], [445, 0, 215054], [453, 0, 222927], [460, 0, 222927],
            [464, 57, 222875], [475, 0, 222927], [496, 0, 232439], [523, 0, 241906], [559, 0, 251389], [596, 0, 260893],
            [604, 0, 270367], [630, 0, 270367], [639, 0, 270367],
        ];
        foreach ($rows as [$km, $kmB, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'универсальный крытый', 68.0, $kmB);

            $this->assertSame($expected, $r['rate'], "{$km} км");
            $this->assertFalse($r['approximate'], "{$km} км");
        }
        $this->assertTrue($this->calc()->calculate(10, '16101', 'крытый', 68.0, 0)['approximate']);
    }

    /** The GUI row '226 021, 069, 106' is priced as oil products, the rest of group 226 as liquefied gas. */
    public function test_gas_condensate_codes_use_oil_product_rates(): void
    {
        foreach (['22602', '226021', '22606', '226069', '22610', '226106'] as $code) {
            $this->assertSame(1730239, $this->calc()->calculate(2252, $code, 'крытый', 68.0, 1427)['rate'], $code);
        }
        foreach (['226', '22601', '226010', '22612'] as $code) {
            $this->assertSame(1008148, $this->calc()->calculate(2252, $code, 'крытый', 68.0, 1427)['rate'], $code);
        }
    }

    public function test_mass_outside_checked_range_warns(): void
    {
        foreach ([20.0, 85.0] as $mass) {
            $r = $this->calc()->calculate(1100, '16101', 'крытый', $mass, 0);

            $this->assertTrue($r['approximate']);
            $this->assertNotEmpty($r['warnings'], "{$mass} т");
        }
        $this->assertSame([], $this->calc()->calculate(1100, '16101', 'крытый', 75.0, 0)['warnings']);
    }

    public function test_unmeasured_belt_is_flagged_approximate(): void
    {
        $r = $this->calc()->calculate(3150, '16101', 'крытый', 68.0, 0);

        $this->assertSame('ok', $r['status']);
        $this->assertTrue($r['approximate']);
        $this->assertNotEmpty($r['warnings']);
    }

    public function test_covered_platform_and_gondola_cost_the_same(): void
    {
        foreach (['универсальный крытый', 'платформа', 'Полувагон'] as $wagon) {
            $this->assertSame(409529, $this->calc()->calculate(1100, '16101', $wagon, 68.0, 0)['rate'], $wagon);
        }
    }

    public function test_uncalibrated_wagon_has_no_rate(): void
    {
        $r = $this->calc()->calculate(1100, '16101', 'рефрижератор', 68.0, 0);

        $this->assertSame('wagon_not_calibrated', $r['status']);
        $this->assertNull($r['rate']);
    }

    /** Rows of kzh_oracle_series4.csv and kzh_oracle_series5.csv (scheme 2, 68 т): [km, km zone B, ₸/вагон]. */
    public function test_own_wagon_matches_to_the_tenge(): void
    {
        $routes = [
            [27, 0, 41980], [57, 57, 46237], [156, 0, 61187], [263, 0, 79577], [347, 347, 90585], [407, 0, 100149],
            [543, 0, 123142], [662, 0, 139017], [780, 0, 157006], [930, 0, 181749], [956, 0, 181749], [1100, 0, 202235],
            [1158, 0, 217802], [1506, 0, 274735], [1576, 0, 274735], [1834, 0, 320806], [2158, 1333, 366081],
            [2252, 1427, 382029], [2550, 1725, 428344], [2859, 2034, 473196],
        ];

        foreach ($routes as [$km, $kmB, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'крытый собственный', 68.0, $kmB);

            $this->assertSame($expected, $r['rate'], "{$km} км");
            $this->assertFalse($r['approximate'], "{$km} км");
            $this->assertSame(2, $r['breakdown']['scheme'], "{$km} км");
            $this->assertSame(0, $r['breakdown']['components']['pv'], "{$km} км");
        }

        foreach (['платформа собственная', 'полувагон собственный', 'собственный полувагон'] as $wagon) {
            $r = $this->calc()->calculate(1100, '16101', $wagon, 68.0, 0);

            $this->assertSame(202235, $r['rate'], $wagon);
            $this->assertSame(2, $r['breakdown']['scheme'], $wagon);
        }
        $this->assertSame(217424, $this->calc()->calculate(1100, '01101', 'крытый собственный', 68.0, 0)['rate']);
    }

    /** Own wagons take the mass correction of scheme 1 with its remaining errors (§12.10, §12.11). */
    public function test_own_wagon_follows_the_mass_correction(): void
    {
        $exact = [[543, 0, 40.0, 109277], [1100, 0, 75.0, 214256], [2252, 1427, 60.0, 366363], [2252, 1427, 75.0, 406012], [2252, 1427, 80.0, 430911]];
        foreach ($exact as [$km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'крытый собственный', $mass, $kmB);

            $this->assertSame($expected, $r['rate'], "{$km} км, {$mass} т");
            $this->assertTrue($r['approximate'], "{$km} км, {$mass} т");
        }

        $known = [[543, 0, 75.0, 129607], [1100, 0, 40.0, 178726], [2252, 1427, 40.0, 334079]];
        foreach ($known as [$km, $kmB, $mass, $expected]) {
            $r = $this->calc()->calculate($km, '16101', 'крытый собственный', $mass, $kmB);

            $this->assertEqualsWithDelta($expected, $r['rate'], $expected * 0.0075, "{$km} км, {$mass} т");
            $this->assertTrue($r['approximate'], "{$km} км, {$mass} т");
        }
    }

    /** Rows of kzh_oracle_series2.csv, series4 and series5 (schemes 19, 27, 20): [ЕТСНГ, km, km zone B, mass, ₸/вагон]. */
    public function test_tanks_match_to_the_tenge(): void
    {
        $tanks = [
            'цистерна' => [
                // scheme 19
                ['21101', 1100, 0, 68.0, 1459464], ['20101', 27, 0, 68.0, 463613], ['20101', 57, 57, 68.0, 552496], ['20101', 156, 0, 68.0, 718066],
                ['20101', 263, 0, 68.0, 975036], ['20101', 347, 347, 68.0, 1104103], ['20101', 407, 0, 68.0, 1225411], ['20101', 543, 0, 60.0, 1345196],
                ['20101', 543, 0, 68.0, 1524557], ['20101', 662, 0, 68.0, 1735276], ['20101', 780, 0, 68.0, 1949211], ['20101', 930, 0, 68.0, 2242405],
                ['20101', 956, 0, 68.0, 2242405], ['20101', 1100, 0, 40.0, 1491655], ['20101', 1100, 0, 60.0, 2237482], ['20101', 1100, 0, 68.0, 2535813],
                ['20101', 1158, 0, 68.0, 2707575], ['20101', 1506, 0, 68.0, 3467814], ['20101', 1576, 0, 68.0, 3467814], ['20101', 1834, 0, 68.0, 4021412],
                ['20101', 2158, 1333, 68.0, 4625094], ['20101', 2252, 1427, 40.0, 2845114], ['20101', 2252, 1427, 68.0, 4836695],
                ['20101', 2550, 1725, 68.0, 5431360], ['20101', 2859, 2034, 68.0, 5984141],
                ['20101', 1493, 1341, 68.0, 3311869], // series 7, the row N=337 of the table comes from it (§12.12)
                ['21101', 2047, 0, 67.0, 2521748], // series 8, the row N=448 comes from it (§12.15)
                // scheme 27
                ['16101', 57, 57, 68.0, 161882], ['16101', 263, 0, 68.0, 301813], ['16101', 347, 347, 68.0, 344374], ['16101', 543, 0, 68.0, 484041],
                ['16101', 780, 0, 68.0, 623634], ['16101', 956, 0, 68.0, 720707], ['16101', 1100, 0, 40.0, 474412], ['16101', 1100, 0, 68.0, 806499],
                ['16101', 1506, 0, 68.0, 1108312], ['16101', 1834, 0, 68.0, 1301771], ['16101', 2252, 1427, 50.0, 1136746],
                ['16101', 2252, 1427, 68.0, 1545974], ['16101', 2550, 1725, 68.0, 1739017],
            ],
            // scheme 20
            'цистерна собственная' => [
                ['20101', 57, 57, 68.0, 380984], ['20101', 347, 347, 68.0, 801742], ['20101', 543, 0, 68.0, 1096922], ['20101', 780, 0, 68.0, 1410973],
                ['20101', 956, 0, 68.0, 1646456], ['20101', 1100, 0, 40.0, 1083160], ['20101', 1100, 0, 68.0, 1841370], ['20101', 1506, 0, 68.0, 2524423],
                ['20101', 1834, 0, 68.0, 2941083], ['20101', 2252, 1427, 50.0, 2602466], ['20101', 2252, 1427, 68.0, 3539353], ['20101', 2550, 1725, 68.0, 3976461],
            ],
        ];

        foreach ($tanks as $wagon => $rows) {
            foreach ($rows as [$etsng, $km, $kmB, $mass, $expected]) {
                $r = $this->calc()->calculate($km, $etsng, $wagon, $mass, $kmB);

                $this->assertSame($expected, $r['rate'], "{$wagon}, {$etsng}, {$km} км, {$mass} т");
                $this->assertFalse($r['approximate'], "{$wagon}, {$etsng}, {$km} км, {$mass} т");
            }
        }
    }

    /** The tank screen of the GUI picks the scheme by cargo group; schemes 21, 23, 25 are not calibrated. */
    public function test_tank_scheme_follows_the_cargo_group(): void
    {
        foreach ([['20101', 19], ['21101', 19], ['22602', 19], ['16101', 27], ['59301', 27]] as [$etsng, $scheme]) {
            $this->assertSame($scheme, $this->calc()->calculate(1100, $etsng, 'цистерна', 68.0, 0)['breakdown']['scheme'], $etsng);
        }

        foreach ([['22612', 21], ['59401', 23], ['59101', 25]] as [$etsng, $scheme]) {
            $r = $this->calc()->calculate(1100, $etsng, 'цистерна', 68.0, 0);

            $this->assertSame('wagon_not_calibrated', $r['status'], $etsng);
            $this->assertNull($r['rate'], $etsng);
            $this->assertSame($scheme, $r['breakdown']['scheme'], $etsng);
        }
    }

    public function test_own_tank_warns_when_a_specialised_scheme_exists(): void
    {
        $r = $this->calc()->calculate(1100, '22612', 'цистерна собственная', 68.0, 0);

        $this->assertSame('ok', $r['status']);
        $this->assertSame(20, $r['breakdown']['scheme']);
        $this->assertNotEmpty($r['warnings']);
        $this->assertSame([], $this->calc()->calculate(1100, '20101', 'цистерна собственная', 68.0, 0)['warnings']);
    }

    public function test_belt_missing_from_a_scheme_table_is_flagged_approximate(): void
    {
        $cases = [[156, '16101', 'цистерна'], [1250, '20101', 'цистерна'], [156, '20101', 'цистерна собственная'], [1250, '16101', 'крытый собственный']];
        foreach ($cases as [$km, $etsng, $wagon]) {
            $r = $this->calc()->calculate($km, $etsng, $wagon, 68.0, 0);

            $this->assertSame('ok', $r['status'], "{$wagon}, {$km} км");
            $this->assertTrue($r['approximate'], "{$wagon}, {$km} км");
            $this->assertNotEmpty($r['warnings'], "{$wagon}, {$km} км");
        }
    }

    public function test_tank_mass_outside_checked_range_warns(): void
    {
        foreach ([30.0, 75.0] as $mass) {
            $r = $this->calc()->calculate(1100, '20101', 'цистерна', $mass, 0);

            $this->assertTrue($r['approximate'], "{$mass} т");
            $this->assertNotEmpty($r['warnings'], "{$mass} т");
        }
    }

    public function test_unknown_cargo_is_unmapped(): void
    {
        $r = $this->calc()->calculate(1100, '99999', null, 68.0, 0);

        $this->assertSame('cargo_unmapped', $r['status']);
        $this->assertNull($r['rate']);
    }

    public function test_calculate_endpoint_reference_case(): void
    {
        $this->postJson('/api/tariff/calculate', [
            'distance' => 1100,
            'cargo_etsng' => '16101',
            'mass' => 68,
            'km_zone_b' => 0,
        ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'distance' => 1100,
                'status' => 'ok',
                'rate' => 409529,
            ]);
    }
}
