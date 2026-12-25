<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StationSeeder extends Seeder
{
    /** Размер пакета: 5 колонок × 1000 строк = 5000 параметров (в лимитах SQLite и PostgreSQL). */
    private const BATCH = 1000;

    public function run(): void
    {
        // Полный атлас станций с названиями из таблицы записей LtrA.Dat (64 байта).
        // ЕСР хранится строкой из 6 символов с ведущими нулями (например, 009912).
        $path = database_path('seeders/data/stations_named.csv');
        $fh = fopen($path, 'r');
        fgetcsv($fh); // заголовок: esr,name,type,city

        $batch = [];
        $total = 0;
        $seen = [];
        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) < 2 || $row[1] === '') {
                continue;
            }
            $esr = str_pad(preg_replace('/\D/', '', $row[0]), 6, '0', STR_PAD_LEFT);
            if (strlen($esr) !== 6 || isset($seen[$esr])) {
                continue; // дедупликация: в CSV есть части, отсортированные по коду и по имени
            }
            $seen[$esr] = true;
            $batch[] = [
                'esr'   => $esr,
                'code5' => (int) substr($esr, 0, 5),
                'name'  => $row[1],
                'type'  => ($row[2] ?? '') !== '' ? $row[2] : null,
                'city'  => ($row[3] ?? '') !== '' ? $row[3] : null,
            ];
            if (count($batch) >= self::BATCH) {
                $this->upsertBatch($batch);
                $total += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            $this->upsertBatch($batch);
            $total += count($batch);
        }
        fclose($fh);
        $this->command?->info("Seeded {$total} named stations.");
    }

    /**
     * Идемпотентная запись пакета по первичному ключу esr (PostgreSQL и SQLite).
     */
    private function upsertBatch(array $batch): void
    {
        DB::table('stations')->upsert($batch, ['esr'], ['code5', 'name', 'type', 'city']);
    }
}
