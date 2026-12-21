<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('puntos_venta', function (Blueprint $table): void {
            $table->unsignedTinyInteger('codigo_tipo_punto_venta')->nullable();
            $table->timestamp('siat_registrado_v3_at')->nullable();
            $table->string('siat_registro_mensaje')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('puntos_venta', function (Blueprint $table): void {
            $table->dropColumn(['codigo_tipo_punto_venta', 'siat_registrado_v3_at', 'siat_registro_mensaje']);
        });
    }
};
