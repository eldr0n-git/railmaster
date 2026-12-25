<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class KzhStationSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/data/distance_kzh.json');
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path));
        $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $excluded = array_map('intval', $json['excluded_station_codes'] ?? []);

        $rows = [];
        foreach ($json['stations'] ?? [] as $s) {
            $rows[] = [
                'code'     => (int) $s['code'],
                'zone'     => (int) $s['zone'],
                'excluded' => in_array((int) $s['code'], $excluded, true),
            ];
        }

        DB::table('kzh_stations')->upsert($rows, ['code'], ['zone', 'excluded']);
        $this->command?->info('Seeded '.count($rows).' KZH stations.');
    }
}
