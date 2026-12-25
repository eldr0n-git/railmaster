<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->string('name')->nullable()->index();
            $table->string('type', 8)->nullable();   // г/п/с/рзд...
            $table->string('city')->nullable();       // parent узел/city
        });
    }

    public function down(): void
    {
        Schema::table('stations', function (Blueprint $table) {
            $table->dropColumn(['name', 'type', 'city']);
        });
    }
};
