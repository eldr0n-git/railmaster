<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Full КТЖ station atlas extracted from LtrA.Dat (numeric atlas, 8351 stations).
        Schema::create('stations', function (Blueprint $table) {
            $table->integer('code')->primary();        // 5-digit internal code
            $table->integer('esr')->unique();          // 6-digit ЕСР (with check digit)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stations');
    }
};
