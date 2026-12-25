<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('stations');
        // Full station atlas (LtrA.Dat). ЕСР codes are always 6 digits incl. leading
        // zeros, so store as a fixed-width string to preserve them.
        Schema::create('stations', function (Blueprint $table) {
            $table->char('esr', 6)->primary();   // 6-digit ЕСР (zero-padded)
            $table->integer('code5')->index();   // first 5 digits as int (for КТЖ joins)
            $table->string('name')->index();
            $table->string('type', 8)->nullable();
            $table->string('city')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stations');
    }
};
