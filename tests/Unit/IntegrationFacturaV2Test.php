<?php

use App\Actions\Facturacion\PrepararDetallesFacturaPorArticuloAction;
use App\Http\Controllers\Integracion\IntegrationController;
use App\Models\Articulo;
use App\Models\Factura;
use App\Models\User;
use App\Services\Facturacion\FacturaDirectaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(Tests\TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    foreach (['clientes', 'sucursales'] as $name) {
        Schema::create($name, fn (Blueprint $table) => $table->id());
        DB::table($name)->insert(['id' => 1]);
    }
    Schema::create('puntos_venta', function (Blueprint $table) {
        $table->id();
        $table->integer('sucursal_id');
        $table->boolean('estado');
    });
    DB::table('puntos_venta')->insert([
        ['id' => 1, 'sucursal_id' => 1, 'estado' => true],
        ['id' => 2, 'sucursal_id' => 1, 'estado' => true],
    ]);
    Schema::create('articulos', function (Blueprint $table) {
        $table->id();
        foreach (['codigo_generico', 'nombre', 'descripcion', 'codigo_actividad_economica', 'codigo_producto_sin', 'codigo_unidad_medida_siat'] as $field) {
            $table->string($field)->nullable();
        }
        $table->integer('unidad_medida_id')->nullable();
        $table->decimal('precio_base', 14, 2);
        $table->boolean('estado');
    });
    DB::table('articulos')->insert([
        'id' => 1, 'codigo_generico' => 'SERV-001', 'nombre' => 'Servicio de prueba',
        'descripcion' => 'Descripcion registrada', 'codigo_actividad_economica' => '012000',
        'codigo_producto_sin' => '123456', 'codigo_unidad_medida_siat' => '57',
        'unidad_medida_id' => 987, 'precio_base' => 500, 'estado' => true,
    ]);
    Schema::create('sin_metodos_pago', function (Blueprint $table) {
        $table->string('codigo_clasificador');
        $table->boolean('estado');
        $table->boolean('habilitado_venta');
    });
    DB::table('sin_metodos_pago')->insert(['codigo_clasificador' => '1', 'estado' => true, 'habilitado_venta' => true]);
    $this->billing = Mockery::mock(FacturaDirectaService::class);
    $this->app->instance(FacturaDirectaService::class, $this->billing);
    $this->controller = $this->app->make(IntegrationController::class);
    $this->resolver = new PrepararDetallesFacturaPorArticuloAction;
    $this->payload = [
        'cliente_id' => 1,
        'codigo_metodo_pago' => '1',
        'referencia_externa' => 'TDS-TEST-001',
        'detalles' => [['articulo_id' => 1, 'cantidad' => 2, 'precio_unitario' => 100, 'monto_descuento' => 10]],
    ];
});

function requestFacturaV2(array $data): Request
{
    $user = Mockery::mock(User::class)->makePartial();
    $user->forceFill(['id' => 7, 'sucursal_id' => 1, 'punto_venta_id' => 1]);
    $user->shouldReceive('hasRole')->andReturn(false);
    $request = Request::create('/api/integracion/v2/facturas', 'POST', $data);
    $request->setUserResolver(fn () => $user);

    return $request;
}

test('v2 uses product fiscal data and submitted prices without changing the product', function () {
    $this->billing->shouldReceive('emitir')->once()->withArgs(function ($data, $user) {
        expect($data['sucursal_id'])->toBe(1);
        expect($data['punto_venta_id'])->toBe(1);
        expect($data['detalles'][0])->toMatchArray([
            'articulo_id' => 1, 'cantidad' => 2, 'precio_unitario' => 100, 'monto_descuento' => 10,
            'actividad_economica' => '012000', 'codigo_producto_sin' => '123456',
            'unidad_medida' => '57', 'codigo_producto' => 'SERV-001', 'descripcion' => 'Descripcion registrada',
        ]);

        return (int) $user->id === 7;
    })->andReturn((new Factura)->forceFill(['id' => 123, 'numero_factura' => 4, 'estado_factura' => 'pendiente_envio', 'codigo_emision' => 2]));

    $response = $this->controller->emitirFacturaV2(requestFacturaV2($this->payload), $this->resolver);
    expect($response->getStatusCode())->toBe(201);
    expect($response->getData(true)['data']['estado_factura'])->toBe('pendiente_envio');
    expect((float) Articulo::find(1)->precio_base)->toBe(500.0);
});

test('v2 validates all details and retains repeated products in order', function () {
    DB::table('articulos')->where('id', 1)->update(['descripcion' => null]);
    $detail = $this->payload['detalles'][0];
    $resolved = ($this->resolver)([$detail, [...$detail, 'cantidad' => 3]]);
    expect($resolved)->toHaveCount(2);
    expect($resolved[0]['descripcion'])->toBe('Servicio de prueba');
    expect($resolved[1]['cantidad'])->toBe(3);
});

test('v2 rejects missing inactive and incomplete products before billing', function (string $case) {
    if ($case === 'missing') {
        DB::table('articulos')->delete();
    } elseif ($case === 'inactive') {
        DB::table('articulos')->update(['estado' => false]);
    } else {
        DB::table('articulos')->update(['codigo_actividad_economica' => null]);
    }
    $this->billing->shouldNotReceive('emitir');
    expect(fn () => $this->controller->emitirFacturaV2(requestFacturaV2($this->payload), $this->resolver))
        ->toThrow(ValidationException::class);
})->with(['missing', 'inactive', 'incomplete']);

test('v2 rejects invalid amounts missing fields and fiscal overrides', function (array $changes) {
    $this->payload['detalles'][0] = array_replace($this->payload['detalles'][0], $changes);
    $this->billing->shouldNotReceive('emitir');
    expect(fn () => $this->controller->emitirFacturaV2(requestFacturaV2($this->payload), $this->resolver))
        ->toThrow(ValidationException::class);
})->with([
    [['cantidad' => 0]], [['cantidad' => -1]], [['cantidad' => 0.000001]],
    [['precio_unitario' => 0]], [['precio_unitario' => -1]],
    [['monto_descuento' => -1]], [['monto_descuento' => null]],
    [['monto_descuento' => 200]], [['monto_descuento' => 201]],
    [['actividad_economica' => '999999']], [['unidad_medida' => 1]],
    [['descripcion' => 'Cambio externo']], [['articulo_id' => null]],
]);

test('v2 validates the entire request before making a fiscal operation', function () {
    $this->payload['detalles'][] = ['articulo_id' => 1, 'cantidad' => 1, 'precio_unitario' => 50, 'monto_descuento' => 50];
    $this->billing->shouldNotReceive('emitir');
    expect(fn () => $this->controller->emitirFacturaV2(requestFacturaV2($this->payload), $this->resolver))
        ->toThrow(ValidationException::class);
});

test('v2 preserves point of sale access restrictions', function () {
    $this->payload['sucursal_id'] = 1;
    $this->payload['punto_venta_id'] = 2;
    $this->billing->shouldNotReceive('emitir');
    try {
        $this->controller->emitirFacturaV2(requestFacturaV2($this->payload), $this->resolver);
        $this->fail('Expected access restriction');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
});

test('v1 still requires the original fiscal detail while v2 has a separate protected route', function () {
    $rules = (new ReflectionMethod(IntegrationController::class, 'facturaRules'))->invoke($this->controller);
    $validator = Validator::make([...$this->payload, 'sucursal_id' => 1, 'punto_venta_id' => 1], $rules);
    expect($validator->fails())->toBeTrue();
    expect($validator->errors()->has('detalles.0.actividad_economica'))->toBeTrue();
    $legacyPayload = [...$this->payload, 'sucursal_id' => 1, 'punto_venta_id' => 1];
    $legacyPayload['detalles'] = ($this->resolver)($legacyPayload['detalles']);
    $legacyPayload['detalles'][0]['descripcion'] = 'Descripcion enviada por integracion v1';
    expect(Validator::make($legacyPayload, $rules)->passes())->toBeTrue();
    $old = Route::getRoutes()->match(Request::create('/api/integracion/facturas', 'POST'));
    $new = Route::getRoutes()->match(Request::create('/api/integracion/v2/facturas', 'POST'));
    expect($old->getActionMethod())->toBe('emitirFactura');
    expect($new->getActionMethod())->toBe('emitirFacturaV2');
    expect($new->gatherMiddleware())->toContain('integration.auth', 'integration.permission:integracion.facturas.emitir');
});

test('v2 requires a bearer token', function () {
    $this->postJson('/api/integracion/v2/facturas', $this->payload)->assertUnauthorized();
});
