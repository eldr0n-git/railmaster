<?php

namespace Tests\Feature;

use Database\Seeders\StationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    /** Повторный запуск DatabaseSeeder не падает и не дублирует строки. */
    public function test_database_seeder_is_idempotent_and_populates_stations(): void
    {
        $this->seed(); // DatabaseSeeder: KzhStationSeeder + StationSeeder + User
        $this->seed(); // повторно

        $this->assertSame(1, DB::table('users')->where('email', 'test@example.com')->count());
        $this->assertSame(9111, DB::table('stations')->count());
        $this->assertSame(9111, DB::table('stations')->distinct()->count('esr'));
        $this->assertSame(30, DB::table('kzh_stations')->count());
        $this->assertSame(30, DB::table('kzh_stations')->distinct()->count('code'));

        $this->assertSame('Алматы I', DB::table('stations')->where('esr', '700007')->value('name'));
        $this->assertSame('Московский узел', DB::table('stations')->where('esr', '009912')->value('name'));

        $kzh = DB::table('kzh_stations')->where('code', 66200)->first();
        $this->assertSame(1, (int) $kzh->zone);
        $this->assertFalse((bool) $kzh->excluded);
        $this->assertTrue((bool) DB::table('kzh_stations')->where('code', 71010)->value('excluded'));
    }

    /** Все ЕСР из эталонного stations_esr.csv присутствуют в таблице stations после сидера. */
    public function test_every_station_from_stations_esr_csv_is_seeded(): void
    {
        $this->seed(StationSeeder::class);
        $dbEsr = array_flip(DB::table('stations')->pluck('esr')->all());

        $fh = fopen(database_path('seeders/data/stations_esr.csv'), 'r');
        fgetcsv($fh);
        $missing = [];
        $count = 0;
        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) < 2) {
                continue;
            }
            $count++;
            $esr = str_pad(preg_replace('/\D/', '', $row[1]), 6, '0', STR_PAD_LEFT);
            if (! isset($dbEsr[$esr])) {
                $missing[] = $esr;
            }
        }
        fclose($fh);

        $this->assertSame(8351, $count);
        $this->assertSame([], $missing);
    }
}
