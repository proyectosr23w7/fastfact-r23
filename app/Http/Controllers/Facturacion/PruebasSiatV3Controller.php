<?php

namespace App\Http\Controllers\Facturacion;

use App\Enums\SiatCatalogoEnum;
use App\Http\Controllers\Controller;
use App\Models\Configuracion\Configuracion;
use App\Models\Configuracion\PuntoVenta;
use App\Models\Cufd;
use App\Models\Cuis;
use App\Models\EventoSignificativo;
use App\Models\Factura;
use App\Models\FacturaAnulacion;
use App\Models\SiatSincronizacion;
use App\Support\SiatVersion;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class PruebasSiatV3Controller extends Controller
{
    public function index(): Response
    {
        $this->asegurarPilotoV3();

        return Inertia::render('facturacion/PruebasSiatV3View');
    }

    public function estado(): JsonResponse
    {
        $configuracion = $this->asegurarPilotoV3();
        $puntos = PuntoVenta::query()->with('sucursal:id,codigo,nombre')->orderBy('sucursal_id')->orderBy('codigo')->get();
        $ids = $puntos->pluck('id');
        $vigentes = fn ($query) => $query
            ->whereIn('punto_venta_id', $ids)
            ->where('ambiente_facturacion', 'piloto')
            ->where('siat_version', 'v3')
            ->where('estado', true)
            ->where(fn ($query) => $query->whereNull('fecha_vigencia')->orWhere('fecha_vigencia', '>=', now()))
            ->orderByDesc('id')
            ->get()
            ->unique('punto_venta_id')
            ->keyBy('punto_venta_id');

        $cuis = $vigentes(Cuis::query());
        $cufd = $vigentes(Cufd::query());
        $sincronizaciones = SiatSincronizacion::query()
            ->where('siat_version', 'v3')
            ->where('estado', 'exitosa')
            ->get(['codigo_sucursal', 'codigo_punto_venta', 'tipo_catalogo']);
        $tiposCatalogo = array_map(fn (SiatCatalogoEnum $catalogo) => $catalogo->value, SiatCatalogoEnum::cases());

        $facturas = Factura::query()
            ->where('ambiente_facturacion', 'piloto')
            ->where('siat_version', 'v3');

        return response()->json(['data' => [
            'configuracion' => [
                'soap' => extension_loaded('soap'),
                'token' => filled($configuracion->tokenSiatActivo()),
                'codigo_sistema' => filled($configuracion->codigo_sistema),
            ],
            'catalogos_requeridos' => count($tiposCatalogo),
            'rondas_requeridas' => 5,
            'puntos' => $puntos->map(function (PuntoVenta $punto) use ($cuis, $cufd, $sincronizaciones, $tiposCatalogo): array {
                $codigoSucursal = (int) $punto->sucursal->codigo;
                $codigoPunto = (int) $punto->codigo;
                $conteos = $sincronizaciones
                    ->where('codigo_sucursal', $codigoSucursal)
                    ->where('codigo_punto_venta', $codigoPunto)
                    ->countBy('tipo_catalogo');

                return [
                    'id' => $punto->id,
                    'sucursal_id' => $punto->sucursal_id,
                    'sucursal' => $punto->sucursal->nombre,
                    'codigo_sucursal' => $codigoSucursal,
                    'codigo' => $codigoPunto,
                    'nombre' => $punto->nombre,
                    'cuis_vigente' => $cuis->has($punto->id),
                    'cufd_vigente' => $cufd->has($punto->id),
                    'cufd_vigencia' => $cufd->get($punto->id)?->fecha_vigencia?->format('Y-m-d H:i:s'),
                    'catalogos' => collect($tiposCatalogo)->map(fn (string $tipo) => [
                        'tipo' => $tipo,
                        'exitosas' => (int) ($conteos[$tipo] ?? 0),
                    ])->values(),
                ];
            })->values(),
            'evidencia' => [
                'emisiones_en_linea' => (clone $facturas)->where('codigo_emision', 1)->whereNotNull('codigo_recepcion')->count(),
                'anulaciones' => FacturaAnulacion::query()->where('siat_version', 'v3')->whereHas('factura', fn ($query) => $query->where('ambiente_facturacion', 'piloto'))->count(),
                'reversiones' => (clone $facturas)->whereNotNull('anulacion_revertida_at')->count(),
                'eventos' => EventoSignificativo::query()->where('siat_version', 'v3')->where('ambiente_facturacion', 'piloto')->whereNotNull('registrado_siat_at')->count(),
                'ultimas_facturas' => (clone $facturas)->orderByDesc('id')->limit(8)->get(['id', 'numero_factura', 'cuf', 'codigo_recepcion', 'estado_factura', 'punto_venta_id'])
                    ->map(fn (Factura $factura) => [
                        'id' => $factura->id,
                        'numero' => $factura->numero_factura,
                        'cuf' => $factura->cuf,
                        'codigo_recepcion' => $factura->codigo_recepcion,
                        'estado' => $factura->estado_factura?->value,
                        'punto_venta_id' => $factura->punto_venta_id,
                    ]),
            ],
        ]]);
    }

    private function asegurarPilotoV3(): Configuracion
    {
        $configuracion = Configuracion::current();
        abort_unless($configuracion?->facturacionSiatActiva()
            && $configuracion->ambiente_facturacion === 'piloto'
            && SiatVersion::current($configuracion) === 'v3', 404);

        return $configuracion;
    }
}
