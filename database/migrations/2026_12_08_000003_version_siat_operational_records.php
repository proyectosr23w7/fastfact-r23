<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLES = [
        'cuis', 'cufd', 'siat_sincronizaciones', 'eventos_significativos',
        'evento_significativo_paquetes', 'evento_significativo_reportes',
        'factura_anulaciones', 'cafc',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name) || Schema::hasColumn($name, 'siat_version')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table): void {
                $table->string('siat_version', 2)->default('v2')->index();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'siat_version')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('siat_version');
                });
            }
        }
    }
};
