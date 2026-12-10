<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Пометка «не вышел на смену»: слот сохраняется (плановые времена нужны отчёту),
     * но работник не считается работающим (доска, простои).
     */
    public function up(): void
    {
        Schema::table('slots', function (Blueprint $table) {
            $table->boolean('no_show')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('slots', function (Blueprint $table) {
            $table->dropColumn('no_show');
        });
    }
};
