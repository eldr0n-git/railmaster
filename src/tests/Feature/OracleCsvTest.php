<?php

namespace Tests\Feature;

use App\Services\Tariff\KzhTariffCalculator;
use Tests\TestCase;

/**
 * Параметризованный оракул по эталонному kzh_mzhs_oracle.csv (расчёты сняты с GUI «Полюс-2026»):
 * колонки full_km, el_km, mult_mzhs, base_mzhs, split, route, note.
 *
 * Строка проверяется через KzhTariffCalculator::calculate() с параметрами:
 * уголь 16101, универсальный крытый, 68 т, 01.01.2026 (первый период ставок),
 * км зоны B = full_km - el_km (el_km — км в зоне A).
 *
 * Допуск: для схемы 1 на массе 68 т модель воспроизводит Полюс до тенге (REVERSE_ENGINEERING.md
 * §12.6.1), а множитель и база показываются с точностью 0.01 (2 знака). Поэтому порог — 0.01
 * по множителю МЖС и 0.01 ₸ по базовой ставке. Известное отклонение модели до ~1,8 % относится
 * к коротким расстояниям ниже 68 т (27-57 км, серия 6) и в этот CSV не входит.
 */
class OracleCsvTest extends TestCase
{
    private const MULTIPLIER_TOLERANCE = 0.01;
    private const BASE_TOLERANCE = 0.01;

    /**
     * Заранее известные отклонения модели для строк этого CSV: 'route|field' => допустимое |расхождение|.
     * Сейчас пуст: все 20 строк на 68 т совпадают точно.
     */
    private const KNOWN_DEVIATIONS = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-01-01 12:00'));
    }

    public function test_kzh_mzhs_oracle_csv_matches_model(): void
    {
        $csvPath = database_path('seeders/data/kzh_mzhs_oracle.csv');
        $raw = file_get_contents($csvPath);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $lines = preg_split('/\r?\n/', trim($raw));
        $rows = array_map('str_getcsv', $lines);
        $header = array_map('trim', array_shift($rows));

        $this->assertSame(
            ['full_km', 'el_km', 'mult_mzhs', 'base_mzhs', 'split', 'route', 'note'],
            $header,
        );

        $calc = new KzhTariffCalculator();
        $deviations = [];
        $rowsOver = [];
        $rowsChecked = 0;

        foreach ($rows as $row) {
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $rec = array_combine($header, array_pad($row, count($header), ''));
            $full = (int) $rec['full_km'];
            $el = (int) $rec['el_km'];
            $kmB = $full - $el;
            $expectedMult = (float) $rec['mult_mzhs'];
            $expectedBase = (float) $rec['base_mzhs'];
            $route = $rec['route'];
            $rowsChecked++;

            $result = $calc->calculate($full, '16101', 'универсальный крытый', 68.0, $kmB, '2026-01-01');
            $this->assertSame('ok', $result['status'], $route);
            $b = $result['breakdown'];

            $this->assertSame($el, $b['km_zone_a'], $route.': км зоны A');
            $this->assertSame($kmB, $b['km_zone_b'], $route.': км зоны B');
            $this->assertSame((int) $rec['split'], $kmB > 0 && $el > 0 ? 1 : 0, $route.': признак split');
            $this->assertFalse($result['approximate'], $route.': ответ должен быть точным');

            $fields = [
                'mult_mzhs' => [
                    (float) $b['multiplier_m'],
                    $expectedMult,
                    self::MULTIPLIER_TOLERANCE,
                ],
                // В CSV база указана по основной зоне строки: при наличии зоны A (el_km > 0) — зона A,
                // иначе весь маршрут в зоне B.
                'base_mzhs' => [
                    (float) ($el > 0 ? $b['base_rates']['zone_a']['mzhs'] : $b['base_rates']['zone_b']['mzhs']),
                    $expectedBase,
                    self::BASE_TOLERANCE,
                ],
            ];

            foreach ($fields as $field => [$actual, $expected, $tolerance]) {
                $deviation = abs($actual - $expected);
                $known = self::KNOWN_DEVIATIONS[$route.'|'.$field] ?? 0.0;
                if ($deviation > max($tolerance, $known)) {
                    $rowsOver[$route] = true;
                }
                if ($deviation > $tolerance) {
                    $deviations[] = [
                        $route, $full, $el, $kmB, $field, $expected, $actual,
                        round($deviation, 4), $tolerance, $rec['note'],
                    ];
                }
            }
        }

        $logPath = storage_path('logs/oracle_deviations.csv');
        if (! is_dir(dirname($logPath))) {
            mkdir(dirname($logPath), 0777, true);
        }
        $fh = fopen($logPath, 'w');
        fputcsv($fh, ['route', 'full_km', 'el_km', 'km_zone_b', 'field', 'expected', 'actual', 'deviation', 'tolerance', 'note']);
        foreach ($deviations as $deviation) {
            fputcsv($fh, $deviation);
        }
        fclose($fh);

        $overCount = count($rowsOver);
        fwrite(STDERR, sprintf(
            "\n[oracle.csv] проверено строк: %d, строк с превышением порога: %d, отклонений полей: %d; отчёт: %s\n",
            $rowsChecked,
            $overCount,
            count($deviations),
            $logPath,
        ));

        $this->assertSame(20, $rowsChecked);
        $this->assertSame(
            0,
            $overCount,
            sprintf('Строк с превышением порога: %d из %d; отклонений полей: %d; см. %s', $overCount, $rowsChecked, count($deviations), $logPath),
        );
    }
}
