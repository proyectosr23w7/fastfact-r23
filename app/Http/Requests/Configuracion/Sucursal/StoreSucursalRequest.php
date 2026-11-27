<?php

namespace App\Http\Requests\Configuracion\Sucursal;

use App\Models\Configuracion\Sucursal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSucursalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'codigo' => ['required', 'integer', 'min:0'],
            'municipio' => ['required', 'string', 'max:100'],
            'departamento' => ['required', 'string', Rule::in(Sucursal::DEPARTAMENTOS)],
            'direccion' => ['nullable', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'estado' => ['sometimes', 'boolean'],
        ];
    }
}
