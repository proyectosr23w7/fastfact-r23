<?php

use App\Repositories\Facturacion\EventoSignificativoRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

test('la contingencia activa entrega codigoInterno del CUFD a la emision V3', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    Schema::create('configuraciones', function (Blueprint $table) {
        $table->id();
        $table->string('siat_version');
        $table->timestamps();
    });
    DB::table('configuraciones')->insert(['siat_version' => 'v3']);
    Schema::create('sucursales', function (Blueprint $table) {
        $table->id();
        $table->integer('codigo');
        $table->string('nombre');
    });
    Schema::create('puntos_venta', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sucursal_id');
        $table->integer('codigo');
        $table->string('nombre');
    });
    Schema::create('cufd', function (Blueprint $table) {
        $table->id();
        $table->string('codigo');
        $table->string('codigo_control');
        $table->string('codigo_interno');
        $table->dateTime('fecha_vigencia');
    });
    Schema::create('eventos_significativos', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sucursal_id');
        $table->unsignedBigInteger('punto_venta_id');
        $table->unsignedBigInteger('cufd_evento_id');
        $table->unsignedBigInteger('cufd_recuperacion_id')->nullable();
        $table->unsignedBigInteger('cafc_id')->nullable();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('ambiente_facturacion');
        $table->string('siat_version');
        $table->string('estado');
        $table->dateTime('fecha_inicio');
    });
    Schema::create('evento_significativo_reportes', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('evento_significativo_id');
    });
    DB::table('sucursales')->insert(['id' => 1, 'codigo' => 0, 'nombre' => 'Casa Matriz']);
    DB::table('puntos_venta')->insert(['id' => 1, 'sucursal_id' => 1, 'codigo' => 0, 'nombre' => 'PV 0']);
    DB::table('cufd')->insert([
        'id' => 5,
        'codigo' => 'CUFD-PRUEBA',
        'codigo_control' => 'CONTROL',
        'codigo_interno' => 'INTERNO-V3',
        'fecha_vigencia' => now()->addDay(),
    ]);
    DB::table('eventos_significativos')->insert([
        'id' => 9,
        'sucursal_id' => 1,
        'punto_venta_id' => 1,
        'cufd_evento_id' => 5,
        'ambiente_facturacion' => 'piloto',
        'siat_version' => 'v3',
        'estado' => 'activo_local',
        'fecha_inicio' => now(),
    ]);

    $evento = (new EventoSignificativoRepository)->activeForContext(1, 1, 'piloto');
    expect($evento?->cufdEvento?->codigo_interno)->toBe('INTERNO-V3');
});
