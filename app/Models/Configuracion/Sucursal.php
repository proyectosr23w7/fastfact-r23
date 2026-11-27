<?php

namespace App\Models\Configuracion;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sucursal extends Model
{
    public const DEPARTAMENTOS = [
        'BENI', 'CHUQUISACA', 'COCHABAMBA', 'LA PAZ', 'ORURO',
        'PANDO', 'POTOSI', 'SANTA CRUZ', 'TARIJA',
    ];

    protected $table = 'sucursales';

    protected $fillable = [
        'codigo',
        'nombre',
        'municipio',
        'departamento',
        'direccion',
        'telefono',
        'estado',
    ];

    protected function casts(): array
    {
        return [
            'estado' => 'boolean',
        ];
    }

    public function puntosVenta(): HasMany
    {
        return $this->hasMany(PuntoVenta::class);
    }
}
