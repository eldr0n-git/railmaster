<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Справочники из database/seeders/data/refs.
 *
 * Факт, проверенный по миграциям и данным: в БД есть только таблицы станций
 * stations (6-значный ЕСР) и kzh_stations (5-значный код КТЖ, пояс) — их наполняют
 * StationSeeder и KzhStationSeeder. Файлы out_etsng.csv и out_tnved.csv — это
 * грузовые номенклатуры (5-значные коды ЕТСНГ и коды ТНВЭД разной разрядности),
 * а не станционные справочники; таблиц для них в БД нет, поэтому искать их коды
 * в stations/kzh_stations нельзя (пересечение с кодами станций случайно).
 * Тест проверяет фактическое наполнение этих файлов и то, что коды грузов,
 * используемые моделью тарифа, в эталонном ЕТСНГ присутствуют.
 */
class ReferenceBooksTest extends TestCase
{
    public function test_out_etsng_reference_is_well_formed_and_covers_tariff_codes(): void
    {
        $path = database_path('seeders/data/refs/out_etsng.csv');
        $fh = fopen($path, 'r');
        $header = array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)), fgetcsv($fh));
        $this->assertSame(['code', 'name'], $header);

        $codes = [];
        $invalid = [];
        $rows = 0;
        while (($row = fgetcsv($fh)) !== false) {
            $rows++;
            if (count($row) < 2) {
                continue;
            }
            $code = trim((string) $row[0]);
            if ($code === '') {
                continue;
            }
            if (! preg_match('/^\d{5}$/', $code)) {
                $invalid[] = $code;
            }
            $codes[$code] = trim((string) $row[1]);
        }
        fclose($fh);

        // fgetcsv в PHP склеивает часть многострочных записей, поэтому проверяем по уникальным кодам:
        // эталонный файл содержит 10009 уникальных 5-значных кодов ЕТСНГ.
        $this->assertGreaterThan(40000, $rows);
        $this->assertSame([], $invalid);
        $this->assertCount(10009, $codes);

        // Коды, которые реально использует тарифная модель / тесты калькулятора (ЕТСНГ, 5 цифр).
        foreach (['16101', '21101', '33101', '31101', '59101', '15106', '07201', '22602', '22606', '22610', '23101', '31601', '12101'] as $code) {
            $this->assertArrayHasKey($code, $codes, "код ЕТСНГ {$code} отсутствует в out_etsng.csv");
            $this->assertNotSame('', $codes[$code], "пустое имя для ЕТСНГ {$code}");
        }
    }

    public function test_out_tnved_reference_is_well_formed(): void
    {
        $path = database_path('seeders/data/refs/out_tnved.csv');
        $fh = fopen($path, 'r');
        $header = array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)), fgetcsv($fh));
        $this->assertSame(['code', 'name', 'flag'], $header);

        $codes = [];
        $invalid = [];
        $rows = 0;
        $emptyCode = 0;
        while (($row = fgetcsv($fh)) !== false) {
            $rows++;
            $code = trim((string) ($row[0] ?? ''));
            $name = trim((string) ($row[1] ?? ''));
            if ($code === '') {
                $emptyCode++;
                if ($name === '') {
                    $invalid[] = 'row '.$rows.': пустые код и имя';
                }
                continue;
            }
            // Коды ТНВЭД — 4-9 цифр (позиции/субпозиции); это не 6-значные ЕСР станций.
            if (! preg_match('/^\d{4,9}$/', $code)) {
                $invalid[] = $code;
            }
            $codes[$code] = true;
        }
        fclose($fh);

        $this->assertSame(15698, $rows);
        $this->assertSame(13126, count($codes));
        $this->assertSame(2572, $emptyCode);
        $this->assertSame([], $invalid);
        $this->assertArrayHasKey('720110900', $codes);
        $this->assertArrayHasKey('010121000', $codes);
    }
}
