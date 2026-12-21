<?php

namespace App\Services\Configuracion;

use App\Models\Configuracion\PuntoVenta;
use App\Models\Configuracion\Configuracion;
use App\Models\Cuis;
use App\Repositories\Configuracion\PuntoVentaRepository;
use App\Services\Facturacion\CuisService;
use App\Services\Facturacion\SiatClientService;
use App\Support\SiatVersion;
use Illuminate\Database\Eloquent\Collection;

class PuntoVentaService
{
    public function __construct(
        private readonly PuntoVentaRepository $repository,
        private readonly CuisService $cuisService,
        private readonly SiatClientService $siatClient,
    ) {
    }

    public function listar(): Collection
    {
        return $this->repository->allForIndex();
    }

    public function crear(array $data): PuntoVenta
    {
        if ($this->registroV3Activo() && (int) $data['codigo'] !== 0) {
            $this->aplicarRegistroSiat($data);
        }
        $puntoVenta = $this->repository->create($data);

        // La creacion de punto de venta no debe fallar si SIAT aun no tiene credenciales;
        // se intenta generar CUIS de forma segura y se registra advertencia si no se puede.
        $this->cuisService->generarSiNoExiste(
            (int) $puntoVenta->sucursal_id,
            (int) $puntoVenta->id,
            auth()->id(),
            silencioso: true,
        );

        return $puntoVenta;
    }

    public function registrarEnSiat(PuntoVenta $puntoVenta, int $codigoTipoPuntoVenta): PuntoVenta
    {
        if (! $this->registroV3Activo()) {
            abort(422, 'Selecciona V3 y ambiente piloto en Parámetros para registrar el punto en SIAT.');
        }
        if ((int) $puntoVenta->codigo === 0) {
            abort(422, 'El punto 0 corresponde a la sucursal y no requiere registro de punto de venta.');
        }
        if ($puntoVenta->siat_registrado_v3_at !== null) {
            abort(422, 'Este punto ya fue registrado en SIAT V3.');
        }

        $data = [
            'sucursal_id' => $puntoVenta->sucursal_id,
            'nombre' => $puntoVenta->nombre,
            'descripcion' => $puntoVenta->descripcion,
            'codigo_tipo_punto_venta' => $codigoTipoPuntoVenta,
        ];
        $this->aplicarRegistroSiat($data, $puntoVenta);

        Cuis::query()
            ->where('punto_venta_id', $puntoVenta->id)
            ->where('siat_version', 'v3')
            ->update(['estado' => false]);

        $puntoVenta = $this->repository->update($puntoVenta, $data);
        $this->cuisService->generarSiNoExiste(
            (int) $puntoVenta->sucursal_id,
            (int) $puntoVenta->id,
            auth()->id(),
            silencioso: true,
        );

        return $puntoVenta->refresh();
    }

    public function actualizar(PuntoVenta $puntoVenta, array $data): PuntoVenta
    {
        if ($puntoVenta->siat_registrado_v3_at !== null && (
            (int) ($data['codigo'] ?? $puntoVenta->codigo) !== (int) $puntoVenta->codigo
            || (int) ($data['sucursal_id'] ?? $puntoVenta->sucursal_id) !== (int) $puntoVenta->sucursal_id
            || (isset($data['codigo_tipo_punto_venta']) && (int) $data['codigo_tipo_punto_venta'] !== (int) $puntoVenta->codigo_tipo_punto_venta)
        )) {
            abort(422, 'El código, tipo y sucursal de un punto registrado en SIAT no se pueden modificar localmente.');
        }
        return $this->repository->update($puntoVenta, $data);
    }

    public function eliminar(PuntoVenta $puntoVenta): void
    {
        if ($puntoVenta->siat_registrado_v3_at !== null) {
            abort(422, 'No se puede eliminar localmente un punto registrado en SIAT sin cerrar antes sus operaciones.');
        }
        $this->repository->delete($puntoVenta);
    }

    private function registroV3Activo(): bool
    {
        $configuracion = Configuracion::current();

        return $configuracion?->facturacionSiatActiva()
            && $configuracion->ambiente_facturacion === 'piloto'
            && SiatVersion::current($configuracion) === 'v3';
    }

    private function aplicarRegistroSiat(array &$data, ?PuntoVenta $existente = null): void
    {
        if (empty($data['codigo_tipo_punto_venta'])) {
            abort(422, 'Selecciona el tipo de punto de venta SIAT antes de registrarlo.');
        }

        $response = $this->siatClient->registrarPuntoVenta($data);
        $codigo = $response['codigo'] ?? null;
        if (($response['success'] ?? false) !== true || ! is_numeric($codigo) || (int) $codigo <= 0) {
            abort(422, $response['message'] ?? 'SIAT no confirmó el registro del punto de venta.');
        }
        if (PuntoVenta::query()
            ->where('sucursal_id', $data['sucursal_id'])
            ->where('codigo', (int) $codigo)
            ->when($existente, fn ($query) => $query->where('id', '<>', $existente->id))
            ->exists()) {
            abort(422, 'SIAT registró el punto con un código que ya existe localmente. Revisa los puntos de esta sucursal antes de continuar.');
        }

        $data['codigo'] = (int) $codigo;
        $data['siat_registrado_v3_at'] = now();
        $data['siat_registro_mensaje'] = mb_substr((string) ($response['message'] ?? 'Registrado por SIAT V3.'), 0, 255);
    }
}
