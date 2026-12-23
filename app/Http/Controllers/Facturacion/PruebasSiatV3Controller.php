<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Helpers\SiatMetodoPagoHelper;
use App\Models\Articulo;
use App\Models\Cliente;
use App\Models\Configuracion\Configuracion;
use App\Models\Configuracion\PuntoVenta;
use App\Models\Cufd;
use App\Models\Cuis;
use App\Models\EventoSignificativo;
use App\Models\Factura;
use App\Models\FacturaAnulacion;
use App\Models\SiatSincronizacion;
use App\Models\SinMetodoPago;
use App\Models\SinMotivoAnulacion;
use App\Support\SiatVersion;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class PruebasSiatV3Controller extends Controller
{
    private const ORIGEN_PRUEBA = 'siat_v3_piloto_prueba';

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
        $eventosActivos = EventoSignificativo::query()
            ->whereIn('punto_venta_id', $ids)
            ->where('ambiente_facturacion', 'piloto')
            ->where('estado', 'activo_local')
            ->pluck('punto_venta_id');
        $sincronizaciones = SiatSincronizacion::query()
            ->where('siat_version', 'v3')
            ->where('estado', 'exitosa')
            ->get(['codigo_sucursal', 'codigo_punto_venta', 'tipo_catalogo']);
        $tiposCatalogo = array_keys(array_merge(config('siat.catalogs', []), config('siat.catalogs_v3', [])));

        $facturas = Factura::query()
            ->where('ambiente_facturacion', 'piloto')
            ->where('siat_version', 'v3');
        $facturasPrueba = (clone $facturas)->where('origen', self::ORIGEN_PRUEBA)
            ->whereIn('punto_venta_id', $ids)
            ->orderBy('id')->get();
        $anulacionesExitosas = FacturaAnulacion::query()
            ->whereIn('factura_id', $facturasPrueba->pluck('id'))
            ->get()
            ->filter(fn (FacturaAnulacion $anulacion) => ($anulacion->datos_respuesta_siat['success'] ?? false) === true)
            ->pluck('factura_id')->unique();
        $cufdSolicitados = Cufd::query()
            ->whereIn('punto_venta_id', $ids)
            ->where('ambiente_facturacion', 'piloto')
            ->where('siat_version', 'v3')
            ->whereNotNull('codigo')
            ->whereNotNull('codigo_interno')
            ->whereNotNull('codigo_control')
            ->get(['punto_venta_id', 'codigo_respuesta'])
            ->filter(fn (Cufd $registro) => $registro->codigo_respuesta !== 'MANUAL')
            ->countBy('punto_venta_id');
        $metodosPrueba = SinMetodoPago::query()->where('estado', true)
            ->where('habilitado_venta', true)->orderByDesc('es_predeterminado')
            ->get(['codigo_clasificador', 'descripcion'])
            ->filter(fn (SinMetodoPago $metodo) => ! SiatMetodoPagoHelper::requiresCardNumber((string) $metodo->codigo_clasificador, $metodo->descripcion)
                && ! SiatMetodoPagoHelper::requiresGiftCardAmount((string) $metodo->codigo_clasificador, $metodo->descripcion))
            ->values();

        return response()->json(['data' => [
            'configuracion' => [
                'soap' => extension_loaded('soap'),
                'token' => filled($configuracion->tokenSiatActivo()),
                'codigo_sistema' => filled($configuracion->codigo_sistema),
            ],
            'catalogos_requeridos' => count($tiposCatalogo),
            'rondas_requeridas' => 5,
            'origen_prueba' => self::ORIGEN_PRUEBA,
            'preparacion' => [
                'clientes' => Cliente::query()->where('estado', true)
                    ->where(fn ($query) => $query->whereNull('correo')->orWhere('correo', ''))
                    ->whereNotNull('nit_ci')
                    ->whereNotNull('tipo_documento_identidad')
                    ->orderBy('nombre')->get(['id', 'nombre', 'razon_social', 'nit_ci'])
                    ->filter(fn (Cliente $cliente) => filled(trim((string) $cliente->nit_ci))
                        && preg_match('/^0+$/', trim((string) $cliente->nit_ci)) !== 1)->values(),
                'articulos' => Articulo::query()->where('estado', true)
                    ->whereNotNull('codigo_actividad_economica')->whereNotNull('codigo_producto_sin')
                    ->whereNotNull('codigo_unidad_medida_siat')->where('precio_base', '>', 0)
                    ->orderBy('nombre')->get(['id', 'nombre', 'descripcion', 'codigo_generico', 'codigo_actividad_economica', 'codigo_producto_sin', 'codigo_unidad_medida_siat', 'precio_base']),
                'metodos_pago' => $metodosPrueba,
                'motivos_anulacion' => SinMotivoAnulacion::query()->where('estado', true)
                    ->orderBy('descripcion')->get(['codigo_clasificador', 'descripcion']),
            ],
            'puntos' => $puntos->map(function (PuntoVenta $punto) use ($cuis, $cufd, $eventosActivos, $sincronizaciones, $tiposCatalogo, $cufdSolicitados, $facturasPrueba, $anulacionesExitosas): array {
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
                    'evento_activo' => $eventosActivos->contains($punto->id),
                    'cufd_vigencia' => $cufd->get($punto->id)?->fecha_vigencia?->format('Y-m-d H:i:s'),
                    'cufd_solicitados' => (int) ($cufdSolicitados[$punto->id] ?? 0),
                    'emisiones_prueba' => $facturasPrueba->where('punto_venta_id', $punto->id)
                        ->filter(fn (Factura $factura) => (int) $factura->codigo_emision === 1 && filled($factura->codigo_recepcion))->count(),
                    'anulaciones_prueba' => $facturasPrueba->where('punto_venta_id', $punto->id)
                        ->filter(fn (Factura $factura) => $anulacionesExitosas->contains($factura->id))->count(),
                    'reversiones_prueba' => $facturasPrueba->where('punto_venta_id', $punto->id)
                        ->filter(fn (Factura $factura) => filled($factura->anulacion_revertida_at))->count(),
                    'catalogos' => collect($tiposCatalogo)->map(fn (string $tipo) => [
                        'tipo' => $tipo,
                        'exitosas' => (int) ($conteos[$tipo] ?? 0),
                    ])->values(),
                ];
            })->values(),
            'evidencia' => [
                'facturas_prueba' => $facturasPrueba->map(fn (Factura $factura) => [
                    'id' => $factura->id,
                    'punto_venta_id' => $factura->punto_venta_id,
                    'numero' => $factura->numero_factura,
                    'cuf' => $factura->cuf,
                    'codigo_recepcion' => $factura->codigo_recepcion,
                    'estado' => $factura->estado_factura?->value,
                    'anulada' => $anulacionesExitosas->contains($factura->id),
                    'revertida' => filled($factura->anulacion_revertida_at),
                ])->values(),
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
