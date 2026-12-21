<?php

namespace App\Http\Requests\Configuracion\PuntoVenta;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegistrarPuntoVentaSiatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'codigo_tipo_punto_venta' => ['required', 'integer', Rule::in([1, 2, 3, 4, 5, 6])],
        ];
    }
}
