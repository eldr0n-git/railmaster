<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StationSearchTest extends TestCase
{
    use RefreshDatabase;

    private function seedAtlas(): void
    {
        DB::table('stations')->insert([
            ['esr' => '700007', 'code5' => 70000, 'name' => 'Алматы I', 'type' => 'г', 'city' => 'Алматы'],
            ['esr' => '700100', 'code5' => 70010, 'name' => 'Тест%Станция', 'type' => null, 'city' => null],
            ['esr' => '700200', 'code5' => 70020, 'name' => 'ТестXСтанция', 'type' => null, 'city' => null],
            ['esr' => '700300', 'code5' => 70030, 'name' => 'Тест_Станция', 'type' => null, 'city' => null],
            ['esr' => '700400', 'code5' => 70040, 'name' => 'ТестYСтанция', 'type' => null, 'city' => null],
        ]);
    }

    /** Поиск по имени не зависит от регистра, в т.ч. для кириллицы (SQLite + PostgreSQL). */
    public function test_name_prefix_search_is_case_insensitive(): void
    {
        $this->seedAtlas();

        $response = $this->getJson('/api/tariff/stations/search?q='.rawurlencode('алм'));

        $response->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(['Алматы I'], array_column($response->json('stations'), 'name'));
    }

    /** Символы % и _ во вводе экранируются и не работают как шаблон LIKE. */
    public function test_name_search_escapes_like_wildcards(): void
    {
        $this->seedAtlas();

        $pct = $this->getJson('/api/tariff/stations/search?q='.rawurlencode('Тест%'));
        $pct->assertOk();
        $this->assertSame(['Тест%Станция'], array_column($pct->json('stations'), 'name'));

        $underscore = $this->getJson('/api/tariff/stations/search?q='.rawurlencode('Тест_'));
        $underscore->assertOk();
        $this->assertSame(['Тест_Станция'], array_column($underscore->json('stations'), 'name'));
    }

    public function test_esr_prefix_search_still_works(): void
    {
        $this->seedAtlas();

        $response = $this->getJson('/api/tariff/stations/search?q=700');

        $response->assertOk();
        $this->assertCount(5, $response->json('stations'));
        $this->assertSame('700007', $response->json('stations.0.esr'));
    }

    public function test_short_query_returns_empty_list(): void
    {
        $this->seedAtlas();

        $this->getJson('/api/tariff/stations/search?q='.rawurlencode('а'))
            ->assertOk()
            ->assertJson(['ok' => true, 'stations' => []]);
    }
}
