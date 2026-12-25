<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StationSeeder extends Seeder
{
    public function run(): void
    {
        // Full station atlas with names, extracted from LtrA.Dat 64-byte record table.
        // ЕСР kept as zero-padded 6-char string (codes can have leading zeros, e.g. 009912).
        $path = database_path('seeders/data/stations_named.csv');
        $fh = fopen($path, 'r');
        fgetcsv($fh); // header: esr,name,type,city

        DB::table('stations')->truncate();
        $batch = [];
        $total = 0;
        $seen = [];
        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) < 2 || $row[1] === '') {
                continue;
            }
            $esr = str_pad(preg_replace('/\D/', '', $row[0]), 6, '0', STR_PAD_LEFT);
            if (strlen($esr) !== 6 || isset($seen[$esr])) {
                continue; // dedupe (table has code- and name-sorted parts)
            }
            $seen[$esr] = true;
            $batch[] = [
                'esr'   => $esr,
                'code5' => (int) substr($esr, 0, 5),
                'name'  => $row[1],
                'type'  => ($row[2] ?? '') !== '' ? $row[2] : null,
                'city'  => ($row[3] ?? '') !== '' ? $row[3] : null,
            ];
            if (count($batch) >= 1000) {
                DB::table('stations')->insertOrIgnore($batch);
                $total += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            DB::table('stations')->insertOrIgnore($batch);
            $total += count($batch);
        }
        fclose($fh);
        $this->command?->info("Seeded {$total} named stations.");
    }
}
