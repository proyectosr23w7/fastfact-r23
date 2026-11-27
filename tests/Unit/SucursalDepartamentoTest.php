<?php

use App\Actions\Facturacion\GenerarPdfFacturaAction;
use App\Http\Requests\Configuracion\Sucursal\StoreSucursalRequest;
use App\Http\Resources\Configuracion\SucursalResource;
use App\Models\Configuracion\Sucursal;
use App\Models\Factura;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

uses(Tests\TestCase::class);

test('invoice location includes a different department and avoids repeated names', function ($municipio, $departamento, $expected) {
    $factura = new Factura;
    $factura->setRelation('sucursal', new Sucursal(compact('municipio', 'departamento')));
    $location = (new ReflectionMethod(GenerarPdfFacturaAction::class, 'resolveMunicipio'))
        ->invoke(new GenerarPdfFacturaAction, $factura);

    expect($location)->toBe($expected);
})->with([
    ['La Paz', 'LA PAZ', 'LA PAZ - BOLIVIA'],
    ['El Alto', 'LA PAZ', 'EL ALTO - LA PAZ - BOLIVIA'],
    ['Tupiza', 'POTOSI', 'TUPIZA - POTOSI - BOLIVIA'],
    ['Sucre', 'CHUQUISACA', 'SUCRE - CHUQUISACA - BOLIVIA'],
    ["Potos\u{00ED}", 'POTOSI', "POTOS\u{00CD} - BOLIVIA"],
    [null, null, 'LA PAZ - BOLIVIA'],
]);

test('branch department accepts only the nine configured departments', function () {
    $rules = (new StoreSucursalRequest)->rules();
    $base = ['codigo' => 1, 'municipio' => 'LA PAZ'];

    foreach (Sucursal::DEPARTAMENTOS as $departamento) {
        expect(Validator::make($base + compact('departamento'), $rules)->passes())->toBeTrue();
    }

    expect(Validator::make($base, $rules)->errors()->has('departamento'))->toBeTrue();
    expect(Validator::make($base + ['departamento' => 'BOLIVIA'], $rules)->fails())->toBeTrue();
});

test('branch resource exposes its department', function () {
    $sucursal = new Sucursal(['codigo' => 3, 'municipio' => 'TUPIZA', 'departamento' => 'POTOSI']);
    expect((new SucursalResource($sucursal))->toArray(new Request)['departamento'])->toBe('POTOSI');
});

test('department migration defaults to La Paz without overwriting existing municipalities', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('sucursales', function (Blueprint $table) {
        $table->id();
        $table->string('municipio')->nullable();
    });
    DB::table('sucursales')->insert([
        ['municipio' => 'TUPIZA'], ['municipio' => null], ['municipio' => '  '],
    ]);
    $migration = require database_path('migrations/2026_11_27_000001_add_departamento_to_sucursales_table.php');
    $migration->up();
    expect(DB::table('sucursales')->pluck('departamento')->all())->toBe(['LA PAZ', 'LA PAZ', 'LA PAZ']);
    expect(DB::table('sucursales')->pluck('municipio')->all())->toBe(['TUPIZA', 'LA PAZ', 'LA PAZ']);

    DB::table('sucursales')->where('id', 1)->update(['departamento' => 'POTOSI']);
    $migration->up();
    expect(DB::table('sucursales')->where('id', 1)->value('departamento'))->toBe('POTOSI');
    $migration->down();
    expect(Schema::hasColumn('sucursales', 'departamento'))->toBeFalse();
});
