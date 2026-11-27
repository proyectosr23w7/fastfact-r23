<?php

namespace App\Actions\Facturacion;

use App\Models\Articulo;
use Illuminate\Validation\ValidationException;

class PrepararDetallesFacturaPorArticuloAction
{
    public function __invoke(array $detalles): array
    {
        $articulos = Articulo::query()
            ->whereIn('id', array_column($detalles, 'articulo_id'))
            ->where('estado', true)
            ->get()
            ->keyBy('id');

        $resultado = [];
        foreach ($detalles as $index => $detalle) {
            $articulo = $articulos->get($detalle['articulo_id']);
            if (! $articulo) {
                throw ValidationException::withMessages([
                    "detalles.{$index}.articulo_id" => 'El producto no existe o esta inactivo.',
                ]);
            }

            $descripcion = trim((string) $articulo->descripcion);
            $fiscales = [
                'actividad_economica' => trim((string) $articulo->codigo_actividad_economica),
                'codigo_producto_sin' => trim((string) $articulo->codigo_producto_sin),
                'codigo_producto' => trim((string) $articulo->codigo_generico),
                'descripcion' => $descripcion !== '' ? $descripcion : trim((string) $articulo->nombre),
                'unidad_medida' => trim((string) $articulo->codigo_unidad_medida_siat),
            ];

            if (in_array('', $fiscales, true)) {
                throw ValidationException::withMessages([
                    "detalles.{$index}.articulo_id" => "El producto {$articulo->id} no tiene datos fiscales y homologacion SIAT completos. Solicita su configuracion al administrador.",
                ]);
            }

            // Apply the same five-decimal line calculation as direct billing.
            $subtotal = round(
                round((float) $detalle['cantidad'], 5) * round((float) $detalle['precio_unitario'], 5)
                - round((float) $detalle['monto_descuento'], 5),
                5,
            );
            if ($subtotal <= 0) {
                throw ValidationException::withMessages([
                    "detalles.{$index}.monto_descuento" => 'El detalle debe tener un subtotal mayor a 0.',
                ]);
            }

            $resultado[] = array_merge($detalle, $fiscales);
        }

        return $resultado;
    }
}
