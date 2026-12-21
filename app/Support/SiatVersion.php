<?php

namespace App\Support;

use App\Models\Configuracion\Configuracion;

class SiatVersion
{
    public static function current(?Configuracion $configuracion = null): string
    {
        $version = $configuracion?->siat_version ?? Configuracion::current()?->siat_version;

        return $version === 'v3' ? 'v3' : 'v2';
    }
}
