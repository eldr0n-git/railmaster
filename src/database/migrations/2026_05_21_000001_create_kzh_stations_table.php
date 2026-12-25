<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kzh_stations', function (Blueprint $table) {
            $table->bigInteger('code')->primary();   // КТЖ station code
            $table->smallInteger('zone');            // tariff zone (пояс) 1..23
            $table->boolean('excluded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kzh_stations');
    }
};
