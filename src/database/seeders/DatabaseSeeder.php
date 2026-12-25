<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Заполняет БД всеми справочниками приложения.
     *
     * Идемпотентен: повторный `php artisan migrate --seed` не падает и не дублирует строки
     * (станции пишутся через upsert/insertOrIgnore, пользователь — через firstOrCreate).
     */
    public function run(): void
    {
        $this->call([
            KzhStationSeeder::class,
            StationSeeder::class,
        ]);

        User::firstOrCreate(
            ['email' => 'test@example.com'],
            ['name' => 'Test User', 'password' => 'password'],
        );
    }
}
