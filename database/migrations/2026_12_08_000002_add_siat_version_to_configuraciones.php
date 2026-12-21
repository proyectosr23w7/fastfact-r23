<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('configuraciones', function (Blueprint $table): void {
            $table->string('siat_version', 2)->default('v2')->after('ambiente_facturacion');
        });
    }

    public function down(): void
    {
        Schema::table('configuraciones', function (Blueprint $table): void {
            $table->dropColumn('siat_version');
        });
    }
};
