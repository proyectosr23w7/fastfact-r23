<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sucursales', 'departamento')) {
            Schema::table('sucursales', function (Blueprint $table) {
                $table->string('departamento', 30)->default('LA PAZ')->after('municipio');
            });
        }

        DB::table('sucursales')
            ->whereNull('departamento')->orWhereRaw("TRIM(departamento) = ''")
            ->update(['departamento' => 'LA PAZ']);

        DB::table('sucursales')
            ->whereNull('municipio')->orWhereRaw("TRIM(municipio) = ''")
            ->update(['municipio' => 'LA PAZ']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('sucursales', 'departamento')) {
            Schema::table('sucursales', function (Blueprint $table) {
                $table->dropColumn('departamento');
            });
        }
    }
};
