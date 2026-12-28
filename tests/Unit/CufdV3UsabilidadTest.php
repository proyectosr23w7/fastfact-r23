<?php

use App\Repositories\Facturacion\CufdRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

test('el evento usa un CUFD V3 con codigoInterno y conserva los V2', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    Schema::create('configuraciones', function (Blueprint $table) {
        $table->id();
        $table->string('siat_version');
        $table->timestamps();
    });
    DB::table('configuraciones')->insert(['siat_version' => 'v3']);
    Schema::create('cufd', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('sucursal_id');
        $table->unsignedBigInteger('punto_venta_id');
        $table->string('ambiente_facturacion');
        $table->string('siat_version')->nullable();
        $table->string('codigo');
        $table->string('codigo_control');
        $table->string('codigo_interno')->nullable();
        $table->string('codigo_respuesta')->nullable();
        $table->dateTime('fecha_vigencia')->nullable();
        $table->boolean('estado');
        $table->timestamps();
    });
    foreach ([
        ['id' => 1, 'siat_version' => 'v3', 'codigo_interno' => 'INTERNO', 'estado' => true],
        ['id' => 2, 'siat_version' => 'v3', 'codigo_interno' => null, 'estado' => true],
        ['id' => 3, 'siat_version' => 'v2', 'codigo_interno' => null, 'estado' => true],
    ] as $registro) {
        DB::table('cufd')->insert($registro + [
            'sucursal_id' => 1,
            'punto_venta_id' => 1,
            'ambiente_facturacion' => 'piloto',
            'codigo' => 'CUFD-'.$registro['id'],
            'codigo_control' => 'CONTROL',
            'fecha_vigencia' => now()->addDay(),
            'created_at' => now()->addMinutes($registro['id']),
            'updated_at' => now(),
        ]);
    }

    $repository = new CufdRepository;
    expect($repository->vigente(1, 1, 'piloto')?->id)->toBe(1);
    expect($repository->ultimoGeneradoParaEvento(1, 1, 'piloto')?->id)->toBe(1);

    $repository->desactivarNoUsables(1, 1, 'piloto');
    expect((int) DB::table('cufd')->where('id', 2)->value('estado'))->toBe(0);
    expect((int) DB::table('cufd')->where('id', 3)->value('estado'))->toBe(1);
});
