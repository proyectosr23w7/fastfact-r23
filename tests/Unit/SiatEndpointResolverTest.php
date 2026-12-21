<?php

use App\Enums\TipoFacturacionEnum;
use App\Models\Configuracion\Configuracion;
use App\Services\Facturacion\SiatEndpointResolver;

function siatResolverConfiguration(string $environment = 'piloto', string $version = 'v2'): Configuracion
{
    return (new Configuracion)->forceFill([
        'ambiente_facturacion' => $environment,
        'siat_version' => $version,
        'tipo_facturacion' => TipoFacturacionEnum::ELECTRONICA->value,
        'codigo_sistema' => '',
    ]);
}

test('the SIAT endpoint resolver keeps V2 as the default profile', function () {
    $profile = (new SiatEndpointResolver)->profile(siatResolverConfiguration());
    $endpoint = (new SiatEndpointResolver)->resolve('facturacion_electronica', siatResolverConfiguration());

    expect($profile['version'])->toBe('v2')
        ->and($endpoint['wsdl'])->toContain('/v2/ServicioFacturacionCompraVenta?wsdl')
        ->and($endpoint['configured'])->toBeTrue();
});

test('the pilot V3 profile resolves the SIAT-provided SF WSDLs', function () {
    $resolver = new SiatEndpointResolver;
    $configuration = siatResolverConfiguration('piloto', 'v3');

    expect($resolver->profile($configuration)['version'])->toBe('v3')
        ->and($resolver->resolve('codigos', $configuration)['wsdl'])
        ->toBe('https://pilotosiatservicios.impuestos.gob.bo/sf/FacturacionCodigos?wsdl')
        ->and($resolver->resolve('sincronizacion', $configuration)['wsdl'])
        ->toBe('https://pilotosiatservicios.impuestos.gob.bo/sf/FacturacionSincronizacion?wsdl')
        ->and($resolver->resolve('operaciones', $configuration)['wsdl'])
        ->toBe('https://pilotosiatservicios.impuestos.gob.bo/sf/FacturacionOperaciones?wsdl')
        ->and($resolver->facturacionModule(TipoFacturacionEnum::COMPUTARIZADA->value, $configuration)['wsdl'])
        ->toBe('https://pilotosiatservicios.impuestos.gob.bo/sf/ServicioFacturacionCompraVenta?wsdl');
});

test('V3 is not configured for production without explicit official endpoints', function () {
    $endpoint = (new SiatEndpointResolver)->resolve('codigos', siatResolverConfiguration('produccion', 'v3'));

    expect($endpoint['configured'])->toBeFalse()
        ->and($endpoint['wsdl'])->toBeNull();
});

test('unknown SIAT versions fall back to V2', function () {
    $profile = (new SiatEndpointResolver)->profile(siatResolverConfiguration('piloto', 'v4'));

    expect($profile['version'])->toBe('v2')
        ->and($profile['modules'])->toHaveCount(5);
});
