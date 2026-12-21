<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cufd', function (Blueprint $table): void {
            $table->string('codigo_interno', 10)->nullable();
        });
        Schema::table('facturas', function (Blueprint $table): void {
            $table->string('siat_version', 2)->default('v2');
            $table->decimal('subtotal_neto', 17, 2)->nullable();
            $table->decimal('total_precio_neto', 17, 2)->nullable();
            $table->decimal('iva', 17, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('facturas', function (Blueprint $table): void {
            $table->dropColumn(['siat_version', 'subtotal_neto', 'total_precio_neto', 'iva']);
        });
        Schema::table('cufd', function (Blueprint $table): void {
            $table->dropColumn('codigo_interno');
        });
    }
};
