<?php

namespace App\Services\Facturacion;

use App\Actions\Facturacion\GenerarPaqueteFacturasSiatAction;
use App\Enums\FacturaEstadoEnum;
use App\Models\Cafc;
use App\Models\Configuracion\Configuracion;
use App\Models\Cufd;
use App\Models\EventoSignificativo;
use App\Models\EventoSignificativoPaquete;
use App\Models\Factura;
use App\Models\User;
use App\Repositories\Facturacion\CufdRepository;
use App\Repositories\Facturacion\EventoSignificativoRepository;
use App\Support\OperationalContextScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class EventoSignificativoService
{
    private const EVENTOS_SIGNIFICATIVOS = [
        '1' => [
            'descripcion' => 'CORTE DEL SERVICIO DE INTERNET',
            'tipo_contingencia' => 'fuera_linea',
            'requiere_cafc' => false,
        ],
        '2' => [
            'descripcion' => 'INACCESIBILIDAD AL SERVICIO WEB DE LA ADMINISTRACION TRIBUTARIA',
            'tipo_contingencia' => 'fuera_linea',
            'requiere_cafc' => false,
        ],
        '3' => [
            'descripcion' => 'INGRESO A ZONAS SIN INTERNET POR DESPLIEGUE DE PUNTO DE VENTA EN VEHICULOS AUTOMOTORES',
            'tipo_contingencia' => 'fuera_linea',
            'requiere_cafc' => false,
        ],
        '4' => [
            'descripcion' => 'VENTA EN LUGARES SIN INTERNET',
            'tipo_contingencia' => 'fuera_linea',
            'requiere_cafc' => false,
        ],
        '5' => [
            'descripcion' => 'VIRUS INFORMATICO O FALLA DE SOFTWARE',
            'tipo_contingencia' => 'manual',
            'requiere_cafc' => true,
        ],
        '6' => [
            'descripcion' => 'CAMBIO DE INFRAESTRUCTURA DE SISTEMA O FALLA DE HARDWARE',
            'tipo_contingencia' => 'manual',
            'requiere_cafc' => true,
        ],
        '7' => [
            'descripcion' => 'CORTE DE SUMINISTRO DE ENERGIA ELECTRICA',
            'tipo_contingencia' => 'manual',
            'requiere_cafc' => true,
        ],
    ];

    private const TIPOS_REPORTE = [
        'cufd' => 'Falla al obtener CUFD',
        'sincronizacion_fecha_hora' => 'Falla en sincronizacion de fecha y hora',
        'recepcion_factura' => 'Falla al registrar factura',
        'otro' => 'Otra incidencia SIAT',
    ];

    public function __construct(
        private readonly EventoSignificativoRepository $repository,
        private readonly CufdRepository $cufdRepository,
        private readonly SiatClientService $client,
        private readonly CufdService $cufdService,
        private readonly GenerarPaqueteFacturasSiatAction $generarPaqueteFacturasSiat,
        private readonly FacturaCorreoService $facturaCorreoService,
    ) {}

    public function listar(array $filters = [], ?User $user = null): Collection
    {
        $filters = OperationalContextScope::mergeFilters($filters, $user);

        return $this->repository->allForIndex($filters);
    }

    public function activar(array $data, User $user)
    {
        $this->assertCanManageContingencia($user);

        return DB::transaction(function () use ($data, $user) {
            $configuracion = Configuracion::current();

            if (! $configuracion?->facturacionSiatActiva()) {
                abort(422, 'La facturacion no esta activa. No se puede abrir una contingencia fuera de linea.');
            }

            $ambiente = (string) ($configuracion->ambiente_facturacion ?: 'piloto');
            $codigoEvento = (string) $data['codigo_evento'];

            if (! array_key_exists($codigoEvento, self::EVENTOS_SIGNIFICATIVOS)) {
                abort(422, 'El codigo de evento significativo no es valido para este flujo.');
            }
            $eventoConfig = self::EVENTOS_SIGNIFICATIVOS[$codigoEvento];
            $tipoContingencia = (string) $eventoConfig['tipo_contingencia'];

            if ($this->repository->activeForContext($data['sucursal_id'], $data['punto_venta_id'], $ambiente)) {
                abort(422, 'Ya existe una contingencia activa para la sucursal y punto de venta seleccionados.');
            }

            $fechaInicio = Carbon::parse((string) $data['fecha_inicio'], config('app.timezone'))->timezone(config('app.timezone'));
            $cufdEvento = $this->resolveCufdEvento(
                $data['sucursal_id'],
                $data['punto_venta_id'],
                $ambiente,
                $fechaInicio,
                $codigoEvento,
                $data['cufd_evento_id'] ?? null,
            );
            $cafc = $tipoContingencia === 'manual'
                ? $this->resolveCafcEvento(
                    $data['sucursal_id'],
                    $data['punto_venta_id'],
                    $ambiente,
                    $fechaInicio,
                    $data['cafc_id'] ?? null,
                )
                : null;

            $evento = $this->repository->create([
                'sucursal_id' => $data['sucursal_id'],
                'punto_venta_id' => $data['punto_venta_id'],
                'ambiente_facturacion' => $ambiente,
                'tipo_contingencia' => $tipoContingencia,
                'modo_activacion' => 'manual',
                'cufd_evento_id' => $cufdEvento->id,
                'cafc_id' => $cafc?->id,
                'codigo_evento' => $codigoEvento,
                'descripcion' => trim((string) ($data['descripcion'] ?: $eventoConfig['descripcion'])),
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => null,
                'estado' => 'activo_local',
                'codigo_recepcion' => null,
                'registrado_siat_at' => null,
                'datos_respuesta_siat' => null,
                'observacion_interna' => $data['observacion_interna'] ?? null,
                'user_id' => $user->id,
            ]);

            return $this->repository->refresh($evento);
        });
    }

    public function cerrar(EventoSignificativo $evento, array $data, User $user)
    {
        $this->assertCanManageContingencia($user);

        return DB::transaction(function () use ($evento, $data) {
            $evento = $this->repository->findForProcess($evento);

            if ($evento->estado !== 'activo_local') {
                abort(422, 'Solo se pueden cerrar eventos significativos que se encuentren activos localmente.');
            }

            $fechaFin = Carbon::parse((string) $data['fecha_fin'], config('app.timezone'))->timezone(config('app.timezone'));

            if ($fechaFin->lt($evento->fecha_inicio)) {
                abort(422, 'La fecha de fin no puede ser menor a la fecha de inicio del evento.');
            }

            $ultimaFactura = $evento->facturas
                ->filter(fn ($factura) => $factura->fecha_emision !== null)
                ->sortByDesc('fecha_emision')
                ->first();

            if ($ultimaFactura && $ultimaFactura->fecha_emision?->gt($fechaFin)) {
                abort(422, 'No puedes cerrar el evento antes de la ultima factura emitida en contingencia para este contexto.');
            }

            return $this->repository->update($evento, [
                'fecha_fin' => $fechaFin,
                'estado' => 'cerrado_local',
                'observacion_interna' => $data['observacion_interna'] ?? $evento->observacion_interna,
            ]);
        });
    }

    public function procesarRecuperacion(EventoSignificativo $evento, User $user): EventoSignificativo
    {
        $this->assertCanManageContingencia($user);

        $configuracion = Configuracion::current();

        if (! $configuracion?->facturacionSiatActiva()) {
            abort(422, 'La facturacion no esta activa. No se puede procesar la recuperacion del evento significativo.');
        }

        $evento = $this->repository->findForProcess($evento);

        if (! in_array((string) $evento->tipo_contingencia, ['fuera_linea', 'manual'], true)) {
            abort(422, 'El tipo de contingencia del evento no es compatible con la recuperacion SIAT.');
        }

        if ($evento->estado === 'activo_local') {
            abort(422, 'Primero debes cerrar localmente la contingencia antes de registrar el evento en SIAT.');
        }

        if ($evento->estado === 'concluido') {
            abort(422, 'Este evento ya fue sincronizado completamente con SIAT.');
        }

        if (! $evento->fecha_fin) {
            abort(422, 'El evento debe tener fecha fin para procesar la recuperacion.');
        }

        $cufdRecuperacion = $this->resolveCufdRecuperacion($evento, $configuracion, $user);
        $evento = $this->repository->update($evento, [
            'cufd_recuperacion_id' => $cufdRecuperacion->id,
        ]);

        $evento = $this->registrarEventoSiatSiCorresponde($evento, $cufdRecuperacion);
        $evento = $this->validarPaquetesPendientes($evento, $cufdRecuperacion, $user);
        $evento = $this->enviarPaquetesPendientes($evento, $cufdRecuperacion, $user);

        return $this->actualizarEstadoFinalDelEvento($evento);
    }

    public function reportar(array $data, User $user): array
    {
        $configuracion = Configuracion::current();

        if (! $configuracion?->facturacionSiatActiva()) {
            abort(422, 'La facturacion no esta activa. No corresponde reportar incidencias SIAT en este momento.');
        }

        $ambiente = (string) ($configuracion->ambiente_facturacion ?: 'piloto');
        $activeEvent = $this->repository->activeForContext($data['sucursal_id'], $data['punto_venta_id'], $ambiente);

        $reporte = $this->repository->createReport([
            'siat_version' => \App\Support\SiatVersion::current($configuracion),
            'evento_significativo_id' => $activeEvent?->id,
            'sucursal_id' => $data['sucursal_id'],
            'punto_venta_id' => $data['punto_venta_id'],
            'ambiente_facturacion' => $ambiente,
            'tipo_falla' => $data['tipo_falla'],
            'descripcion' => $data['descripcion'] ?? null,
            'user_id' => $user->id,
        ]);

        return [
            'id' => $reporte->id,
            'evento_significativo_id' => $reporte->evento_significativo_id,
            'tipo_falla' => $reporte->tipo_falla,
            'descripcion' => $reporte->descripcion,
            'created_at' => optional($reporte->created_at)?->format('Y-m-d H:i:s'),
        ];
    }

    public function eventoActivoPorContexto(int $sucursalId, int $puntoVentaId, ?string $ambiente = null): ?EventoSignificativo
    {
        $configuracion = Configuracion::current();
        $activeAmbiente = $ambiente ?: (string) ($configuracion?->ambiente_facturacion ?: 'piloto');

        return $this->repository->activeForContext($sucursalId, $puntoVentaId, $activeAmbiente);
    }

    public function eventoManualPendientePorContexto(int $sucursalId, int $puntoVentaId, ?string $ambiente = null): ?EventoSignificativo
    {
        $configuracion = Configuracion::current();
        $activeAmbiente = $ambiente ?: (string) ($configuracion?->ambiente_facturacion ?: 'piloto');

        return $this->repository->manualPendingForContext($sucursalId, $puntoVentaId, $activeAmbiente);
    }

    public function eventosFacturablesPorContexto(array $filters = [], ?User $user = null): Collection
    {
        $configuracion = Configuracion::current();
        $filters['ambiente_facturacion'] = $filters['ambiente_facturacion'] ?? (string) ($configuracion?->ambiente_facturacion ?: 'piloto');
        $filters = OperationalContextScope::mergeFilters($filters, $user);

        return $this->repository->facturableEvents($filters);
    }

    public function meta(?User $user = null): array
    {
        $configuracion = Configuracion::current();
        $ambiente = (string) ($configuracion?->ambiente_facturacion ?: 'piloto');
        $filters = [
            'ambiente_facturacion' => $ambiente,
        ];
        $filters = OperationalContextScope::mergeFilters($filters, $user);

        $sucursales = OperationalContextScope::sucursalesQuery($user);
        $puntosVenta = OperationalContextScope::puntosVentaQuery($user);

        return [
            'sucursales' => $sucursales->get(['id', 'codigo', 'nombre']),
            'puntos_venta' => $puntosVenta->get(['id', 'sucursal_id', 'codigo', 'nombre']),
            'siat' => $this->client->profile(),
            'eventos_disponibles' => $this->availableEvents(),
            'cufd_disponibles' => $this->cufdDisponibles($filters),
            'cafc_disponibles' => $this->cafcDisponibles($filters),
            'tipos_reporte' => $this->reportTypes(),
            'eventos_activos' => $this->repository->activeEvents($filters)->map(fn (EventoSignificativo $evento) => [
                'id' => $evento->id,
                'codigo_evento' => $evento->codigo_evento,
                'descripcion' => $evento->descripcion,
                'tipo_contingencia' => $evento->tipo_contingencia,
                'sucursal_id' => $evento->sucursal_id,
                'punto_venta_id' => $evento->punto_venta_id,
                'fecha_inicio' => optional($evento->fecha_inicio)?->format('Y-m-d H:i:s'),
                'cufd_evento_id' => $evento->cufd_evento_id,
                'cufd_codigo' => $evento->cufdEvento?->codigo,
                'cafc_id' => $evento->cafc_id,
                'cafc_codigo' => $evento->cafc?->codigo,
            ])->values(),
            'reportes_recientes' => $this->repository->latestReports($filters)->map(fn ($reporte) => [
                'id' => $reporte->id,
                'siat_version' => $reporte->siat_version ?? 'v2',
                'evento_significativo_id' => $reporte->evento_significativo_id,
                'tipo_falla' => $reporte->tipo_falla,
                'descripcion' => $reporte->descripcion,
                'sucursal' => $reporte->sucursal?->nombre,
                'punto_venta' => $reporte->puntoVenta?->nombre,
                'usuario' => $reporte->user?->name,
                'created_at' => optional($reporte->created_at)?->format('Y-m-d H:i:s'),
            ])->values(),
            'puede_gestionar' => (bool) ($user?->canManageAllOperationalContexts() ?? false),
        ];
    }

    private function availableEvents(): array
    {
        return collect(self::EVENTOS_SIGNIFICATIVOS)
            ->map(fn (array $evento, string $codigo) => [
                'codigo' => $codigo,
                'descripcion' => $evento['descripcion'],
                'tipo_contingencia' => $evento['tipo_contingencia'],
                'requiere_cafc' => (bool) $evento['requiere_cafc'],
            ])
            ->values()
            ->all();
    }

    private function reportTypes(): array
    {
        return collect(self::TIPOS_REPORTE)
            ->map(fn (string $descripcion, string $codigo) => [
                'codigo' => $codigo,
                'descripcion' => $descripcion,
            ])
            ->values()
            ->all();
    }

    private function resolveCufdEvento(
        int $sucursalId,
        int $puntoVentaId,
        string $ambiente,
        Carbon $fechaInicio,
        string $codigoEvento,
        ?int $cufdEventoId = null,
    ) {
        $esEventoAutomatico = in_array($codigoEvento, ['1', '2', '3', '4'], true);

        if ($esEventoAutomatico) {
            $cufdEvento = $this->cufdRepository->ultimoGeneradoParaEvento($sucursalId, $puntoVentaId, $ambiente);

            if (! $cufdEvento) {
                abort(422, 'No existe un CUFD generado para la sucursal y punto de venta seleccionados.');
            }

            return $this->cufdRepository->refresh($cufdEvento);
        }

        if (! $cufdEventoId) {
            abort(422, 'Debes seleccionar el CUFD del evento para eventos significativos manuales 5 al 7.');
        }

        $cufdEvento = $this->cufdRepository->refresh(
            \App\Models\Cufd::query()->findOrFail($cufdEventoId),
        );

        if (
            $cufdEvento->sucursal_id !== $sucursalId
            || $cufdEvento->punto_venta_id !== $puntoVentaId
            || $cufdEvento->ambiente_facturacion !== $ambiente
        ) {
            abort(422, 'El CUFD seleccionado no corresponde al contexto operativo del evento.');
        }

        return $cufdEvento;
    }

    private function resolveCafcEvento(
        int $sucursalId,
        int $puntoVentaId,
        string $ambiente,
        Carbon $fechaInicio,
        ?int $cafcId = null,
    ): Cafc {
        $cafc = Cafc::query()
            ->when($cafcId, fn ($query) => $query->whereKey($cafcId))
            ->where('estado', true)
            ->where('sucursal_id', $sucursalId)
            ->where('punto_venta_id', $puntoVentaId)
            ->where('ambiente_facturacion', $ambiente)
            ->where(function ($query) use ($fechaInicio) {
                $query->whereNull('fecha_inicio_vigencia')
                    ->orWhere('fecha_inicio_vigencia', '<=', $fechaInicio);
            })
            ->where(function ($query) use ($fechaInicio) {
                $query->whereNull('fecha_fin_vigencia')
                    ->orWhere('fecha_fin_vigencia', '>=', $fechaInicio);
            })
            ->latest('fecha_fin_vigencia')
            ->latest('id')
            ->first();

        if (! $cafc) {
            abort(422, 'Debes seleccionar un CAFC activo y vigente para eventos significativos manuales 5 al 7.');
        }

        if ($cafc->numero_inicial !== null && $cafc->numero_final !== null && $cafc->numero_final >= $cafc->numero_inicial) {
            $rangoTotal = ((int) $cafc->numero_final - (int) $cafc->numero_inicial) + 1;
            $utilizados = $cafc->facturas()->count();

            if ($utilizados >= $rangoTotal) {
                abort(422, 'El CAFC seleccionado ya agoto su rango autorizado de numeracion manual.');
            }
        }

        return $cafc;
    }

    private function assertCanManageContingencia(User $user): void
    {
        if (! $user->canManageAllOperationalContexts()) {
            abort(403, 'Solo un usuario autorizado puede activar o cerrar contingencias SIAT.');
        }
    }

    private function cafcDisponibles(array $filters): array
    {
        return Cafc::query()
            ->with([
                'sucursal:id,codigo,nombre',
                'puntoVenta:id,sucursal_id,codigo,nombre',
            ])
            ->where('estado', true)
            ->where('ambiente_facturacion', (string) ($filters['ambiente_facturacion'] ?? 'piloto'))
            ->when(
                filled($filters['sucursal_id'] ?? null),
                fn ($query) => $query->where('sucursal_id', $filters['sucursal_id']),
            )
            ->when(
                filled($filters['punto_venta_id'] ?? null),
                fn ($query) => $query->where('punto_venta_id', $filters['punto_venta_id']),
            )
            ->orderByDesc('fecha_fin_vigencia')
            ->orderBy('codigo')
            ->get()
            ->map(fn (Cafc $cafc) => [
                'id' => $cafc->id,
                'codigo' => $cafc->codigo,
                'descripcion' => $cafc->descripcion,
                'sucursal_id' => $cafc->sucursal_id,
                'punto_venta_id' => $cafc->punto_venta_id,
                'fecha_inicio_vigencia' => optional($cafc->fecha_inicio_vigencia)?->format('Y-m-d H:i:s'),
                'fecha_fin_vigencia' => optional($cafc->fecha_fin_vigencia)?->format('Y-m-d H:i:s'),
            ])
            ->values()
            ->all();
    }

    private function cufdDisponibles(array $filters): array
    {
        return $this->cufdRepository
            ->disponiblesParaEvento($filters)
            ->map(fn (Cufd $cufd) => [
                'id' => $cufd->id,
                'codigo' => $cufd->codigo,
                'codigo_control' => $cufd->codigo_control,
                'sucursal_id' => $cufd->sucursal_id,
                'punto_venta_id' => $cufd->punto_venta_id,
                'ambiente_facturacion' => $cufd->ambiente_facturacion,
                'estado' => (bool) $cufd->estado,
                'created_at' => optional($cufd->created_at)?->format('Y-m-d H:i:s'),
                'fecha_vigencia' => optional($cufd->fecha_vigencia)?->format('Y-m-d H:i:s'),
            ])
            ->values()
            ->all();
    }

    private function resolveCufdRecuperacion(EventoSignificativo $evento, Configuracion $configuracion, User $user): Cufd
    {
        $ambiente = (string) ($evento->ambiente_facturacion ?: ($configuracion->ambiente_facturacion ?: 'piloto'));
        $vigente = $this->cufdRepository->vigente($evento->sucursal_id, $evento->punto_venta_id, $ambiente);

        if (
            $vigente
            && $vigente->id !== $evento->cufd_evento_id
            && $vigente->created_at
            && $vigente->created_at->gte($evento->fecha_inicio)
        ) {
            return $this->cufdRepository->refresh($vigente);
        }

        return $this->cufdService->registrar([
            'sucursal_id' => $evento->sucursal_id,
            'punto_venta_id' => $evento->punto_venta_id,
            'forzar_nuevo' => true,
        ], $user->id);
    }

    private function registrarEventoSiatSiCorresponde(EventoSignificativo $evento, Cufd $cufdRecuperacion): EventoSignificativo
    {
        if (filled($evento->codigo_recepcion) && $evento->registrado_siat_at) {
            return $evento;
        }

        $response = $this->client->registrarEventoSignificativo([
            'sucursal_id' => $evento->sucursal_id,
            'punto_venta_id' => $evento->punto_venta_id,
            'codigo_evento' => $evento->codigo_evento,
            'descripcion' => $evento->descripcion,
            'fecha_inicio' => $evento->fecha_inicio,
            'fecha_fin' => $evento->fecha_fin,
            'cufd_evento' => $evento->cufdEvento?->codigo,
        ]);

        if (($response['success'] ?? false) !== true || blank($response['codigo'] ?? null)) {
            $evento = $this->repository->update($evento, [
                'estado' => 'observado_siat',
                'datos_respuesta_siat' => $response,
                'cufd_recuperacion_id' => $cufdRecuperacion->id,
            ]);

            abort(422, 'No se pudo registrar el evento significativo en SIAT: '.($response['message'] ?? 'Sin detalle disponible.'));
        }

        return $this->repository->update($evento, [
            'codigo_recepcion' => (string) $response['codigo'],
            'registrado_siat_at' => now(config('app.timezone')),
            'datos_respuesta_siat' => $response,
            'estado' => 'registrado_siat',
            'cufd_recuperacion_id' => $cufdRecuperacion->id,
        ]);
    }

    private function validarPaquetesPendientes(EventoSignificativo $evento, Cufd $cufdRecuperacion, User $user): EventoSignificativo
    {
        $evento = $this->repository->findForProcess($evento);

        foreach ($evento->paquetes as $paquete) {
            if (! in_array((string) $paquete->estado, ['enviado', 'pendiente_validacion'], true) || blank($paquete->codigo_recepcion)) {
                continue;
            }

            $response = $this->client->validacionRecepcionPaqueteFactura([
                'sucursal_id' => $evento->sucursal_id,
                'punto_venta_id' => $evento->punto_venta_id,
                'codigo_recepcion' => $paquete->codigo_recepcion,
            ]);

            if (($response['success'] ?? false) !== true) {
                $this->markPaqueteAsObserved($paquete, $response, $user->id);
                $this->markFacturasAsObserved($paquete->facturas, $response);
                $this->repository->update($evento, ['estado' => 'observado_siat']);
                abort(422, 'SIAT observo la validacion del paquete: '.($response['message'] ?? 'Sin detalle disponible.'));
            }

            if ($this->isPaqueteValidado($response)) {
                $this->markPaqueteAsValidated($paquete, $response, $cufdRecuperacion->id, $user->id);
                $this->applyPackageValidationToInvoices($paquete, $paquete->facturas, $response, (string) $paquete->codigo_recepcion);

                continue;
            }

            $this->applyObservedPackageValidation($paquete, $paquete->facturas, $response, (string) $paquete->codigo_recepcion, $cufdRecuperacion->id, $user->id);
        }

        return $this->repository->findForProcess($evento);
    }

    private function enviarPaquetesPendientes(EventoSignificativo $evento, Cufd $cufdRecuperacion, User $user): EventoSignificativo
    {
        $evento = $this->repository->findForProcess($evento);

        if ((string) $evento->tipo_contingencia === 'manual' && ! $evento->cafc) {
            abort(422, 'El evento significativo manual no tiene un CAFC asociado. No se puede preparar el envio por paquetes.');
        }

        $paquetesPendientesRecepcion = $evento->paquetes
            ->filter(fn (EventoSignificativoPaquete $paquete) => (string) $paquete->estado === 'pendiente_recepcion')
            ->values();

        foreach ($paquetesPendientesRecepcion as $paquete) {
            $this->enviarPaqueteARecepcionSiat($evento, $paquete, $paquete->facturas, $cufdRecuperacion, $user);
        }

        $evento = $this->repository->findForProcess($evento);

        $facturasPendientes = $evento->facturas
            ->filter(fn (Factura $factura) => in_array((string) $factura->estado_sincronizacion, ['pendiente_paquete', 'paquete_preparado'], true))
            ->values();

        $numeroPaquete = ((int) $evento->paquetes->max('numero_paquete')) + 1;

        foreach ($facturasPendientes->chunk(500) as $chunk) {
            $paquete = EventoSignificativoPaquete::query()->create([
                'evento_significativo_id' => $evento->id,
                'cufd_envio_id' => $cufdRecuperacion->id,
                'numero_paquete' => $numeroPaquete,
                'cantidad_facturas' => $chunk->count(),
                'estado' => 'preparado',
                'user_id' => $user->id,
            ]);

            Factura::query()
                ->whereKey($chunk->pluck('id')->all())
                ->update([
                    'evento_significativo_paquete_id' => $paquete->id,
                    'estado_sincronizacion' => 'paquete_preparado',
                ]);

            $this->enviarPaqueteARecepcionSiat($evento, $paquete, $chunk, $cufdRecuperacion, $user);

            $numeroPaquete++;
        }

        return $this->repository->findForProcess($evento);
    }

    private function enviarPaqueteARecepcionSiat(
        EventoSignificativo $evento,
        EventoSignificativoPaquete $paquete,
        \Illuminate\Support\Collection $facturas,
        Cufd $cufdRecuperacion,
        User $user,
    ): void {
        if ($facturas->isEmpty()) {
            return;
        }

        $archivo = ($this->generarPaqueteFacturasSiat)($facturas, $evento->id, (int) $paquete->numero_paquete);

        $response = $this->client->recepcionPaqueteFactura([
            'sucursal_id' => $evento->sucursal_id,
            'punto_venta_id' => $evento->punto_venta_id,
            'archivo' => $archivo['binary'],
            'fecha_envio' => now(config('app.timezone')),
            'hash_archivo' => $archivo['hash'],
            'cantidad_facturas' => $archivo['cantidad'],
            'codigo_recepcion_evento' => $evento->codigo_recepcion,
            'cafc' => $evento->tipo_contingencia === 'manual' ? $evento->cafc?->codigo : null,
        ]);

        if (($response['success'] ?? false) !== true || blank($response['codigo_recepcion'] ?? $response['codigo'] ?? null)) {
            if ($this->isTimeoutResponse($response)) {
                $paquete->update([
                    'estado' => 'pendiente_recepcion',
                    'codigo_estado' => (string) ($response['code'] ?? 'SOAP_TIMEOUT'),
                    'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Timeout al enviar paquete a SIAT.'), 0, 1000),
                    'hash_archivo' => $archivo['hash'],
                    'nombre_archivo' => $archivo['nombre_archivo'],
                    'fecha_envio' => now(config('app.timezone')),
                    'datos_respuesta_recepcion' => $this->withPackageManifest($response, $archivo),
                    'cufd_envio_id' => $cufdRecuperacion->id,
                    'user_id' => $user->id,
                ]);

                Factura::query()
                    ->whereKey($facturas->pluck('id')->all())
                    ->update([
                        'estado_sincronizacion' => 'paquete_preparado',
                        'codigo_estado' => (string) ($response['code'] ?? 'SOAP_TIMEOUT'),
                        'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Timeout al enviar paquete a SIAT.'), 0, 1000),
                        'datos_respuesta_siat' => $response,
                        'evento_significativo_paquete_id' => $paquete->id,
                    ]);

                $this->repository->update($evento, ['estado' => 'pendiente_validacion_paquetes']);
                abort(422, 'SIAT no respondio a tiempo al recibir el paquete. El paquete queda pendiente de recepcion y se reintentara con el mismo numero.');
            }

            $paquete->update([
                'estado' => 'observado',
                'codigo_estado' => (string) ($response['code'] ?? ''),
                'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'SIAT observo el envio del paquete.'), 0, 1000),
                'hash_archivo' => $archivo['hash'],
                'nombre_archivo' => $archivo['nombre_archivo'],
                'datos_respuesta_recepcion' => $this->withPackageManifest($response, $archivo),
            ]);

            $this->markFacturasAsObserved($facturas, $response, $paquete->id);
            $this->repository->update($evento, ['estado' => 'observado_siat']);
            abort(422, 'No se pudo enviar el paquete SIAT: '.($response['message'] ?? 'Sin detalle disponible.'));
        }

        $codigoRecepcionPaquete = (string) ($response['codigo_recepcion'] ?? $response['codigo']);

        $paquete->update([
            'codigo_recepcion' => $codigoRecepcionPaquete,
            'codigo_estado' => (string) ($response['code'] ?? ''),
            'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Paquete recibido por SIAT.'), 0, 1000),
            'estado' => 'enviado',
            'hash_archivo' => $archivo['hash'],
            'nombre_archivo' => $archivo['nombre_archivo'],
            'fecha_envio' => now(config('app.timezone')),
            'datos_respuesta_recepcion' => $this->withPackageManifest($response, $archivo),
        ]);

        Factura::query()
            ->whereKey($facturas->pluck('id')->all())
            ->update([
                'estado_sincronizacion' => 'pendiente_validacion',
                'codigo_recepcion' => $codigoRecepcionPaquete,
                'codigo_estado' => (string) ($response['code'] ?? ''),
                'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Paquete recibido por SIAT. Pendiente de validacion.'), 0, 1000),
                'datos_respuesta_siat' => $response,
                'evento_significativo_paquete_id' => $paquete->id,
            ]);

        $validationResponse = $this->client->validacionRecepcionPaqueteFactura([
            'sucursal_id' => $evento->sucursal_id,
            'punto_venta_id' => $evento->punto_venta_id,
            'codigo_recepcion' => $codigoRecepcionPaquete,
        ]);

        if (($validationResponse['success'] ?? false) !== true) {
            $this->markPaqueteAsObserved($paquete, $validationResponse, $user->id);
            $this->markFacturasAsObserved($facturas, $validationResponse, $paquete->id);
            $this->repository->update($evento, ['estado' => 'observado_siat']);
            abort(422, 'SIAT observo la validacion del paquete: '.($validationResponse['message'] ?? 'Sin detalle disponible.'));
        }

        if ($this->isPaqueteValidado($validationResponse)) {
            $this->markPaqueteAsValidated($paquete, $validationResponse, $cufdRecuperacion->id, $user->id);
            $this->applyPackageValidationToInvoices($paquete, $facturas, $validationResponse, $codigoRecepcionPaquete);
        } else {
            $this->applyObservedPackageValidation($paquete, $facturas, $validationResponse, $codigoRecepcionPaquete, $cufdRecuperacion->id, $user->id);
        }
    }

    private function withPackageManifest(array $response, array $archivo): array
    {
        $response['manifiesto_paquete'] = $archivo['manifiesto'] ?? [];

        return $response;
    }

    private function applyPackageValidationToInvoices(
        EventoSignificativoPaquete $paquete,
        \Illuminate\Support\Collection $facturas,
        array $response,
        string $codigoRecepcionPaquete,
    ): void {
        $messagesByInvoice = $this->packageMessagesByInvoice($paquete, $facturas, $response);

        foreach ($facturas as $factura) {
            $messages = $messagesByInvoice[(int) $factura->id] ?? [];
            $message = $this->joinPackageMessages($messages, (string) ($response['message'] ?? 'Factura sincronizada por paquete SIAT.'));

            $factura->update([
                'estado_factura' => FacturaEstadoEnum::EMITIDA->value,
                'estado_sincronizacion' => 'sincronizada',
                'codigo_recepcion' => $codigoRecepcionPaquete,
                'codigo_estado' => (string) ($response['code'] ?? $factura->codigo_estado),
                'descripcion_estado' => mb_substr($message, 0, 1000),
                'datos_respuesta_siat' => $response,
                'evento_significativo_paquete_id' => $paquete->id,
            ]);

            $this->programarCorreoConfirmacionValidacion($factura);
        }
    }

    private function applyObservedPackageValidation(
        EventoSignificativoPaquete $paquete,
        \Illuminate\Support\Collection $facturas,
        array $response,
        string $codigoRecepcionPaquete,
        int $cufdRecuperacionId,
        int $userId,
    ): void {
        $messagesByInvoice = $this->packageMessagesByInvoice($paquete, $facturas, $response);
        $hasRejectedInvoice = false;
        $hasPendingInvoice = false;

        foreach ($facturas as $factura) {
            $messages = $messagesByInvoice[(int) $factura->id] ?? [];
            $hasCufAlreadyExists = collect($messages)->contains(fn (array $message) => $this->messageIndicatesExistingCuf($message));
            $blockingMessages = collect($messages)
                ->reject(fn (array $message) => $this->messageIndicatesExistingCuf($message))
                ->reject(fn (array $message) => (bool) ($message['advertencia'] ?? false))
                ->values()
                ->all();

            if ($hasCufAlreadyExists && $blockingMessages === []) {
                $factura->update([
                    'estado_factura' => FacturaEstadoEnum::EMITIDA->value,
                    'estado_sincronizacion' => 'sincronizada',
                    'codigo_recepcion' => $codigoRecepcionPaquete,
                    'codigo_estado' => (string) ($response['code'] ?? $factura->codigo_estado),
                    'descripcion_estado' => mb_substr($this->joinPackageMessages($messages, 'Factura registrada previamente en SIAT.'), 0, 1000),
                    'datos_respuesta_siat' => $response,
                    'evento_significativo_paquete_id' => $paquete->id,
                ]);

                $this->programarCorreoConfirmacionValidacion($factura);

                continue;
            }

            if ($blockingMessages !== []) {
                $hasRejectedInvoice = true;
                $factura->update([
                    'estado_factura' => FacturaEstadoEnum::RECHAZADA->value,
                    'estado_sincronizacion' => 'observado_paquete',
                    'codigo_recepcion' => $codigoRecepcionPaquete,
                    'codigo_estado' => (string) ($response['code'] ?? $factura->codigo_estado),
                    'descripcion_estado' => mb_substr($this->joinPackageMessages($blockingMessages, (string) ($response['message'] ?? 'Factura observada por SIAT.')), 0, 1000),
                    'datos_respuesta_siat' => $response,
                    'evento_significativo_paquete_id' => $paquete->id,
                ]);

                continue;
            }

            $factura->update([
                'estado_sincronizacion' => 'pendiente_validacion',
                'codigo_recepcion' => $codigoRecepcionPaquete,
                'codigo_estado' => (string) ($response['code'] ?? ''),
                'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Paquete pendiente de validacion en SIAT.'), 0, 1000),
                'datos_respuesta_siat' => $response,
                'evento_significativo_paquete_id' => $paquete->id,
            ]);

            $hasPendingInvoice = true;
        }

        $paquete->update([
            'estado' => match (true) {
                $hasRejectedInvoice => 'validado_parcial',
                $hasPendingInvoice => 'pendiente_validacion',
                default => 'validado',
            },
            'codigo_estado' => (string) ($response['code'] ?? $paquete->codigo_estado),
            'descripcion_estado' => mb_substr((string) ($response['message'] ?? $paquete->descripcion_estado), 0, 1000),
            'fecha_validacion' => now(config('app.timezone')),
            'datos_respuesta_validacion' => $response,
            'cufd_envio_id' => $cufdRecuperacionId,
            'user_id' => $userId,
        ]);
    }

    private function packageMessagesByInvoice(EventoSignificativoPaquete $paquete, \Illuminate\Support\Collection $facturas, array $response): array
    {
        $messages = $this->extractPackageMessages($response);
        $manifest = $this->packageManifest($paquete, $facturas);
        $byInvoice = [];

        foreach ($messages as $message) {
            $facturaId = $this->resolvePackageMessageFacturaId($message, $manifest, $facturas);

            if ($facturaId === null) {
                continue;
            }

            $byInvoice[$facturaId][] = $message;
        }

        return $byInvoice;
    }

    private function extractPackageMessages(array $response): array
    {
        $messages = $response['raw']['RespuestaServicioFacturacion']['mensajesList'] ?? [];

        if (! is_array($messages)) {
            return [];
        }

        if (array_is_list($messages)) {
            return array_values(array_filter($messages, 'is_array'));
        }

        return [array_filter($messages, fn ($value) => $value !== null)];
    }

    private function packageManifest(EventoSignificativoPaquete $paquete, \Illuminate\Support\Collection $facturas): array
    {
        $manifest = $paquete->datos_respuesta_recepcion['manifiesto_paquete'] ?? null;

        if (is_array($manifest) && $manifest !== []) {
            return $manifest;
        }

        return $facturas->values()
            ->map(fn (Factura $factura, int $index) => [
                'numero_archivo' => $index,
                'factura_id' => $factura->id,
                'numero_factura' => $factura->numero_factura,
                'cuf' => $factura->cuf,
            ])
            ->all();
    }

    private function resolvePackageMessageFacturaId(array $message, array $manifest, \Illuminate\Support\Collection $facturas): ?int
    {
        $numeroArchivo = $message['numeroArchivo'] ?? null;

        if ($numeroArchivo !== null) {
            foreach ($manifest as $item) {
                if ((string) ($item['numero_archivo'] ?? '') === (string) $numeroArchivo) {
                    return isset($item['factura_id']) ? (int) $item['factura_id'] : null;
                }
            }
        }

        $descripcion = mb_strtoupper((string) ($message['descripcion'] ?? ''));

        foreach ($facturas as $factura) {
            if ($factura->cuf && str_contains($descripcion, mb_strtoupper((string) $factura->cuf))) {
                return (int) $factura->id;
            }
        }

        return $facturas->count() === 1 ? (int) $facturas->first()->id : null;
    }

    private function messageIndicatesExistingCuf(array $message): bool
    {
        $descripcion = mb_strtoupper((string) ($message['descripcion'] ?? ''));

        return str_contains($descripcion, 'CUF')
            && str_contains($descripcion, 'YA EXISTE');
    }

    private function joinPackageMessages(array $messages, string $fallback): string
    {
        $descriptions = collect($messages)
            ->map(fn (array $message) => trim((string) ($message['descripcion'] ?? '')))
            ->filter()
            ->values()
            ->all();

        return $descriptions !== [] ? implode(' | ', $descriptions) : $fallback;
    }

    private function isTimeoutResponse(array $response): bool
    {
        $message = mb_strtolower((string) ($response['message'] ?? ''));

        return str_contains($message, 'timeoutexception')
            || str_contains($message, 'request timeout')
            || str_contains($message, 'timed out')
            || str_contains($message, 'timeout');
    }

    private function actualizarEstadoFinalDelEvento(EventoSignificativo $evento): EventoSignificativo
    {
        $evento = $this->repository->findForProcess($evento);
        $facturas = $evento->facturas;

        $todasSincronizadas = $facturas->isEmpty()
            || $facturas->every(fn (Factura $factura) => (string) $factura->estado_sincronizacion === 'sincronizada');

        if ($todasSincronizadas) {
            return $this->repository->update($evento, ['estado' => 'concluido']);
        }

        $hayPendienteValidacion = EventoSignificativoPaquete::query()
            ->where('evento_significativo_id', $evento->id)
            ->whereIn('estado', ['enviado', 'pendiente_validacion', 'pendiente_recepcion'])
            ->exists();

        if ($hayPendienteValidacion) {
            return $this->repository->update($evento, ['estado' => 'pendiente_validacion_paquetes']);
        }

        $hayObservados = EventoSignificativoPaquete::query()
            ->where('evento_significativo_id', $evento->id)
            ->whereIn('estado', ['observado', 'validado_parcial'])
            ->whereHas('facturas', fn ($facturas) => $facturas->where('estado_sincronizacion', '<>', 'sincronizada'))
            ->exists();

        $hayFacturasObservadas = $facturas->contains(
            fn (Factura $factura) => (string) $factura->estado_sincronizacion === 'observado_paquete'
        );

        if ($hayObservados || $hayFacturasObservadas) {
            return $this->repository->update($evento, ['estado' => 'observado_siat']);
        }

        return $this->repository->update($evento, ['estado' => 'registrado_siat']);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Factura>  $facturas
     */
    private function markFacturasAsObserved(\Illuminate\Support\Collection $facturas, array $response, ?int $paqueteId = null): void
    {
        foreach ($facturas as $factura) {
            $factura->update([
                'estado_sincronizacion' => 'observado_paquete',
                'codigo_estado' => (string) ($response['code'] ?? $factura->codigo_estado),
                'descripcion_estado' => mb_substr((string) ($response['message'] ?? $factura->descripcion_estado), 0, 1000),
                'datos_respuesta_siat' => $response,
                'evento_significativo_paquete_id' => $paqueteId ?? $factura->evento_significativo_paquete_id,
            ]);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Factura>  $facturas
     */
    private function markFacturasAsSynchronized(\Illuminate\Support\Collection $facturas, array $response, string $codigoRecepcionPaquete, ?int $paqueteId = null): void
    {
        foreach ($facturas as $factura) {
            $factura->update([
                'estado_factura' => FacturaEstadoEnum::EMITIDA->value,
                'estado_sincronizacion' => 'sincronizada',
                'codigo_recepcion' => $codigoRecepcionPaquete,
                'codigo_estado' => (string) ($response['code'] ?? $factura->codigo_estado),
                'descripcion_estado' => mb_substr((string) ($response['message'] ?? 'Factura sincronizada por paquete SIAT.'), 0, 1000),
                'datos_respuesta_siat' => $response,
                'evento_significativo_paquete_id' => $paqueteId ?? $factura->evento_significativo_paquete_id,
            ]);

            $this->programarCorreoConfirmacionValidacion($factura);
        }
    }

    private function programarCorreoConfirmacionValidacion(Factura $factura): void
    {
        if ((int) ($factura->codigo_emision ?? 1) !== 2) {
            return;
        }

        $callback = fn () => $this->facturaCorreoService->enviarConfirmacionFacturaValidada($factura->refresh());

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($callback);

            return;
        }

        $callback();
    }

    private function markPaqueteAsObserved(EventoSignificativoPaquete $paquete, array $response, int $userId): void
    {
        $paquete->update([
            'estado' => 'observado',
            'codigo_estado' => (string) ($response['code'] ?? $paquete->codigo_estado),
            'descripcion_estado' => mb_substr((string) ($response['message'] ?? $paquete->descripcion_estado), 0, 1000),
            'fecha_validacion' => now(config('app.timezone')),
            'datos_respuesta_validacion' => $response,
            'user_id' => $userId,
        ]);
    }

    private function markPaqueteAsValidated(EventoSignificativoPaquete $paquete, array $response, int $cufdRecuperacionId, int $userId): void
    {
        $paquete->update([
            'estado' => 'validado',
            'codigo_estado' => (string) ($response['code'] ?? $paquete->codigo_estado),
            'descripcion_estado' => mb_substr((string) ($response['message'] ?? $paquete->descripcion_estado), 0, 1000),
            'fecha_validacion' => now(config('app.timezone')),
            'datos_respuesta_validacion' => $response,
            'cufd_envio_id' => $cufdRecuperacionId,
            'user_id' => $userId,
        ]);
    }

    private function isPaqueteValidado(array $response): bool
    {
        if (($response['success'] ?? false) !== true) {
            return false;
        }

        $codigo = (string) ($response['code'] ?? '');
        $mensaje = mb_strtoupper((string) ($response['message'] ?? ''));

        return $codigo === '908'
            || str_contains($mensaje, 'VALIDADA')
            || str_contains($mensaje, 'VALIDADO');
    }
}
