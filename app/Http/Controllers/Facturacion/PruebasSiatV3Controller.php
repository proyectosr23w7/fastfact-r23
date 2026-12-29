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
use App\Models\EventoSignificativoPaquete;
use App\Models\Factura;
use App\Models\FacturaAnulacion;
use App\Models\SiatSincronizacion;
use App\Models\SinMetodoPago;
use App\Models\SinMotivoAnulacion;
use App\Repositories\Facturacion\CufdRepository;
use App\Services\Facturacion\CufdService;
use App\Services\Facturacion\EventoSignificativoService;
use App\Support\SiatVersion;
use App\Services\Facturacion\SiatClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PruebasSiatV3Controller extends Controller
{
    private const ORIGEN_PRUEBA = 'siat_v3_piloto_prueba';
    private const EVENTO_ETAPA_13 = 'SIAT_V3_ETAPA_13';
    private const EVENTO_ETAPA_14 = 'SIAT_V3_ETAPA_14';
    private const EVENTO_VALIDACION = 'SIAT_V3_ETAPA_14_VALIDACION';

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
        $cufd = $vigentes(Cufd::query()
            ->whereNotNull('codigo')
            ->where('codigo', '<>', '')
            ->whereNotNull('codigo_control')
            ->where('codigo_control', '<>', '')
            ->whereNotNull('codigo_interno')
            ->where('codigo_interno', '<>', ''));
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
        $eventosPrueba = EventoSignificativo::query()
            ->whereIn('punto_venta_id', $ids)
            ->where('ambiente_facturacion', 'piloto')
            ->where('siat_version', 'v3')
            ->whereIn('observacion_interna', [self::EVENTO_ETAPA_13, self::EVENTO_ETAPA_14, self::EVENTO_VALIDACION])
            ->withCount('facturas')
            ->with('cufdEvento:id,codigo_interno')
            ->with(['paquetes' => fn ($query) => $query->select('id', 'evento_significativo_id', 'cantidad_facturas', 'codigo_recepcion', 'estado', 'datos_respuesta_validacion')])
            ->orderBy('id')->get();

        return response()->json(['data' => [
            'configuracion' => [
                'soap' => extension_loaded('soap'),
                'php_version' => PHP_VERSION,
                'php_sapi' => PHP_SAPI,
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
                'eventos_prueba' => $eventosPrueba->map(fn (EventoSignificativo $evento) => [
                    'id' => $evento->id,
                    'etapa' => $evento->observacion_interna === self::EVENTO_ETAPA_13 ? 13 : 14,
                    'tipo_prueba' => match ($evento->observacion_interna) {
                        self::EVENTO_ETAPA_13 => 'evento',
                        self::EVENTO_ETAPA_14 => 'paquete',
                        default => 'validacion',
                    },
                    'punto_venta_id' => $evento->punto_venta_id,
                    'codigo_evento' => (string) $evento->codigo_evento,
                    'estado' => $evento->estado,
                    'rango_fechas_invalido' => (bool) ($evento->fecha_fin && (
                        $evento->fecha_fin->lessThanOrEqualTo($evento->fecha_inicio)
                        || str_contains(mb_strtoupper((string) ($evento->datos_respuesta_siat['message'] ?? '')), 'RANGO DE FECHAS')
                    )),
                    'cufd_valido' => filled($evento->cufdEvento?->codigo_interno),
                    'codigo_recepcion' => $evento->codigo_recepcion,
                    'facturas' => (int) $evento->facturas_count,
                    'paquetes' => $evento->paquetes->map(fn (EventoSignificativoPaquete $paquete) => [
                        'id' => $paquete->id,
                        'cantidad_facturas' => (int) $paquete->cantidad_facturas,
                        'codigo_recepcion' => $paquete->codigo_recepcion,
                        'estado' => $paquete->estado,
                        'validaciones' => (int) (($paquete->datos_respuesta_validacion['success'] ?? false) === true
                            || count($paquete->datos_respuesta_validacion['pruebas_v3_validaciones_extra'] ?? []) > 0),
                    ])->values(),
                ])->values(),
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

    public function validarPaquetePrueba(Request $request, EventoSignificativoPaquete $paquete, SiatClientService $client): JsonResponse
    {
        $this->asegurarPilotoV3();
        $paquete->load('eventoSignificativo.sucursal', 'eventoSignificativo.puntoVenta');
        $evento = $paquete->eventoSignificativo;
        abort_unless($evento
            && $evento->siat_version === 'v3'
            && $evento->ambiente_facturacion === 'piloto'
            && $evento->observacion_interna === self::EVENTO_VALIDACION
            && (int) $evento->sucursal?->codigo === 0
            && in_array((int) $evento->puntoVenta?->codigo, [0, 1], true), 404);
        abort_unless(filled($paquete->codigo_recepcion), 422, 'El paquete todavía no tiene código de recepción SIAT.');

        $paquetesOriginales = EventoSignificativoPaquete::query()
            ->whereNotNull('codigo_recepcion')
            ->whereHas('eventoSignificativo', fn ($query) => $query
                ->where('punto_venta_id', $evento->punto_venta_id)
                ->where('ambiente_facturacion', 'piloto')
                ->where('siat_version', 'v3')
                ->where('observacion_interna', self::EVENTO_ETAPA_14))
            ->get(['datos_respuesta_validacion']);
        abort_if($paquetesOriginales->count() < 4, 422, 'Envía primero los cuatro paquetes de este punto de venta.');
        $paquetesValidados = EventoSignificativoPaquete::query()
            ->whereNotNull('codigo_recepcion')
            ->whereHas('eventoSignificativo', fn ($query) => $query
                ->where('punto_venta_id', $evento->punto_venta_id)
                ->where('ambiente_facturacion', 'piloto')
                ->where('siat_version', 'v3')
                ->whereIn('observacion_interna', [self::EVENTO_ETAPA_14, self::EVENTO_VALIDACION]))
            ->get(['datos_respuesta_validacion']);
        $validaciones = $paquetesValidados->filter(fn (EventoSignificativoPaquete $registro) =>
            ($registro->datos_respuesta_validacion['success'] ?? false) === true
            || count($registro->datos_respuesta_validacion['pruebas_v3_validaciones_extra'] ?? []) > 0)->count();
        abort_if($validaciones >= 7, 422, 'Ya se registraron las 7 validaciones de este punto de venta.');
        abort_if(($paquete->datos_respuesta_validacion['success'] ?? false) === true
            || count($paquete->datos_respuesta_validacion['pruebas_v3_validaciones_extra'] ?? []) > 0,
            422, 'Este paquete ya tiene una validación registrada. Usa otro paquete.');

        $respuesta = $client->validacionRecepcionPaqueteFactura([
            'sucursal_id' => $evento->sucursal_id,
            'punto_venta_id' => $evento->punto_venta_id,
            'codigo_recepcion' => $paquete->codigo_recepcion,
        ]);
        abort_unless(($respuesta['success'] ?? false) === true, 422,
            'SIAT no confirmó la validación: '.($respuesta['message'] ?? 'Sin detalle disponible.'));

        $datos = $paquete->datos_respuesta_validacion ?? [];
        $historial = $datos['pruebas_v3_validaciones_extra'] ?? [];
        $historial[] = [
            'codigo' => $respuesta['code'] ?? null,
            'mensaje' => $respuesta['message'] ?? null,
            'fecha' => now(config('app.timezone'))->toIso8601String(),
            'user_id' => $request->user()?->id,
        ];
        $datos['pruebas_v3_validaciones_extra'] = $historial;
        $paquete->update(['datos_respuesta_validacion' => $datos]);

        return response()->json(['success' => true, 'data' => [
            'codigo' => $respuesta['code'] ?? null,
            'mensaje' => $respuesta['message'] ?? null,
            'validaciones' => $validaciones + 1,
        ]]);
    }

    public function repararCufdEventoPrueba(Request $request, EventoSignificativo $evento, CufdRepository $repository, CufdService $cufdService): JsonResponse
    {
        $this->asegurarPilotoV3();
        $evento->load('sucursal', 'puntoVenta', 'cufdEvento');
        abort_unless($evento->siat_version === 'v3'
            && $evento->ambiente_facturacion === 'piloto'
            && $evento->observacion_interna === self::EVENTO_ETAPA_14
            && (int) $evento->sucursal?->codigo === 0
            && in_array((int) $evento->puntoVenta?->codigo, [0, 1], true), 404);
        abort_unless($evento->estado === 'activo_local'
            && blank($evento->codigo_recepcion)
            && ! $evento->facturas()->exists()
            && ! $evento->paquetes()->exists(), 422,
            'Solo se puede reparar un evento de prueba abierto, sin facturas ni paquetes.');

        if (filled($evento->cufdEvento?->codigo_interno)) {
            return response()->json(['success' => true, 'data' => ['evento_id' => $evento->id, 'reparado' => false]]);
        }

        $cufd = $repository->vigente($evento->sucursal_id, $evento->punto_venta_id, 'piloto')
            ?? $cufdService->registrar([
                'sucursal_id' => $evento->sucursal_id,
                'punto_venta_id' => $evento->punto_venta_id,
                'forzar_nuevo' => true,
            ], (int) $request->user()->id, $request->user());
        abort_unless(filled($cufd->codigo_interno), 422, 'SIAT no devolvió un CUFD V3 con codigoInterno.');

        $evento->update([
            'cufd_evento_id' => $cufd->id,
            'fecha_inicio' => now(config('app.timezone')),
        ]);

        return response()->json(['success' => true, 'data' => ['evento_id' => $evento->id, 'reparado' => true]]);
    }

    public function crearEventoEtapa13(Request $request, EventoSignificativoService $service): JsonResponse
    {
        $this->asegurarPilotoV3();
        $data = $request->validate([
            'sucursal_id' => ['required', 'integer'],
            'punto_venta_id' => ['required', 'integer'],
            'codigo_evento' => ['required', 'string', 'in:1,2,3,4'],
        ]);
        $punto = PuntoVenta::query()->with('sucursal')->findOrFail($data['punto_venta_id']);
        abort_unless((int) $punto->sucursal_id === (int) $data['sucursal_id']
            && (int) $punto->sucursal?->codigo === 0
            && in_array((int) $punto->codigo, [0, 1], true), 404);

        $evento = $service->activar([
            'sucursal_id' => $punto->sucursal_id,
            'punto_venta_id' => $punto->id,
            'codigo_evento' => $data['codigo_evento'],
            'descripcion' => '',
            'fecha_inicio' => now(config('app.timezone'))->toIso8601String(),
            'observacion_interna' => self::EVENTO_ETAPA_13,
        ], $request->user());

        return response()->json(['success' => true, 'data' => ['id' => $evento->id]], 201);
    }

    public function cerrarEventoEtapa13(Request $request, EventoSignificativo $evento, EventoSignificativoService $service): JsonResponse
    {
        $this->asegurarPilotoV3();
        $evento->load('sucursal', 'puntoVenta');
        abort_unless($evento->siat_version === 'v3'
            && $evento->ambiente_facturacion === 'piloto'
            && $evento->observacion_interna === self::EVENTO_ETAPA_13
            && (int) $evento->sucursal?->codigo === 0
            && in_array((int) $evento->puntoVenta?->codigo, [0, 1], true), 404);
        abort_unless($evento->estado === 'activo_local'
            && ! $evento->facturas()->exists()
            && ! $evento->paquetes()->exists(), 422,
            'Solo se puede cerrar un evento de etapa 13 abierto y sin facturas ni paquetes.');

        $cerrado = $service->cerrar($evento, [
            'fecha_fin' => now(config('app.timezone'))->toIso8601String(),
        ], $request->user());

        return response()->json(['success' => true, 'data' => ['id' => $cerrado->id]]);
    }

    public function crearEventoValidacion(Request $request, EventoSignificativoService $service): JsonResponse
    {
        $this->asegurarPilotoV3();
        $data = $request->validate([
            'sucursal_id' => ['required', 'integer'],
            'punto_venta_id' => ['required', 'integer'],
        ]);
        $punto = PuntoVenta::query()->with('sucursal')->findOrFail($data['punto_venta_id']);
        abort_unless((int) $punto->sucursal_id === (int) $data['sucursal_id']
            && (int) $punto->sucursal?->codigo === 0
            && in_array((int) $punto->codigo, [0, 1], true), 404);
        $enviados = EventoSignificativoPaquete::query()
            ->whereNotNull('codigo_recepcion')
            ->whereHas('eventoSignificativo', fn ($query) => $query
                ->where('punto_venta_id', $punto->id)
                ->where('ambiente_facturacion', 'piloto')
                ->where('siat_version', 'v3')
                ->where('observacion_interna', self::EVENTO_ETAPA_14))
            ->count();
        abort_if($enviados < 4, 422, 'Envía primero los cuatro paquetes originales de este punto de venta.');

        $evento = $service->activar([
            'sucursal_id' => $punto->sucursal_id,
            'punto_venta_id' => $punto->id,
            'codigo_evento' => '1',
            'descripcion' => '',
            'fecha_inicio' => now(config('app.timezone'))->toIso8601String(),
            'observacion_interna' => self::EVENTO_VALIDACION,
        ], $request->user());

        return response()->json(['success' => true, 'data' => ['id' => $evento->id]], 201);
    }

    public function cerrarEventoValidacion(Request $request, EventoSignificativo $evento, EventoSignificativoService $service): JsonResponse
    {
        $this->asegurarPilotoV3();
        $evento->load('sucursal', 'puntoVenta');
        abort_unless($evento->siat_version === 'v3'
            && $evento->ambiente_facturacion === 'piloto'
            && $evento->observacion_interna === self::EVENTO_VALIDACION
            && (int) $evento->sucursal?->codigo === 0
            && in_array((int) $evento->puntoVenta?->codigo, [0, 1], true), 404);
        abort_unless($evento->estado === 'activo_local'
            && blank($evento->codigo_recepcion)
            && $evento->facturas()->count() === 1
            && ! $evento->paquetes()->exists(), 422,
            'Este evento debe estar abierto y tener exactamente una factura sin paquete.');

        $cerrado = $service->cerrar($evento, [
            'fecha_fin' => now(config('app.timezone'))->toIso8601String(),
        ], $request->user());

        return response()->json(['success' => true, 'data' => ['id' => $cerrado->id]]);
    }

    public function reiniciarFechasEventoPrueba(EventoSignificativo $evento, CufdRepository $repository): JsonResponse
    {
        $this->asegurarPilotoV3();
        $evento->load('sucursal', 'puntoVenta');
        abort_unless($evento->siat_version === 'v3'
            && $evento->ambiente_facturacion === 'piloto'
            && $evento->observacion_interna === self::EVENTO_ETAPA_13
            && (int) $evento->sucursal?->codigo === 0
            && in_array((int) $evento->puntoVenta?->codigo, [0, 1], true), 404);

        $mensaje = mb_strtoupper((string) ($evento->datos_respuesta_siat['message'] ?? ''));
        abort_unless(in_array($evento->estado, ['cerrado_local', 'observado_siat'], true)
            && $evento->fecha_fin
            && ($evento->fecha_fin->lessThanOrEqualTo($evento->fecha_inicio)
                || str_contains($mensaje, 'RANGO DE FECHAS'))
            && blank($evento->codigo_recepcion)
            && ! $evento->facturas()->exists()
            && ! $evento->paquetes()->exists(), 422,
            'Solo se puede corregir un evento de etapa 13 sin recepción, facturas ni paquetes y con rango de fechas inválido.');
        abort_if(EventoSignificativo::query()
            ->where('punto_venta_id', $evento->punto_venta_id)
            ->where('ambiente_facturacion', 'piloto')
            ->where('estado', 'activo_local')
            ->where('id', '<>', $evento->id)
            ->exists(), 422, 'Ya existe otra contingencia activa en este punto de venta.');

        $cufd = $repository->ultimoGeneradoParaEvento($evento->sucursal_id, $evento->punto_venta_id, 'piloto');
        abort_unless($cufd && filled($cufd->codigo_interno), 422, 'Solicita un CUFD V3 vigente antes de reintentar.');

        $evento->update([
            'cufd_evento_id' => $cufd->id,
            'fecha_inicio' => now(config('app.timezone')),
            'fecha_fin' => null,
            'estado' => 'activo_local',
            'cufd_recuperacion_id' => null,
            'datos_respuesta_siat' => null,
        ]);

        return response()->json(['success' => true, 'data' => ['evento_id' => $evento->id]]);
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
