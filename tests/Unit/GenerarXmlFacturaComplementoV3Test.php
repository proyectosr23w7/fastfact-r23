<?php

use App\Actions\Facturacion\GenerarXmlFacturaAction;
use App\Actions\Facturacion\ValidarXmlFacturaXsdAction;

test('V3 sends zero when the customer has no complement and keeps a real complement', function () {
    $generator = new GenerarXmlFacturaAction(new ValidarXmlFacturaXsdAction);
    $version = new ReflectionProperty(GenerarXmlFacturaAction::class, 'version');
    $buildXml = new ReflectionMethod(GenerarXmlFacturaAction::class, 'buildXml');
    $version->setValue($generator, 'v3');

    foreach ([[null, '0'], ['', '0'], ['A1', 'A1']] as [$input, $expected]) {
        $xml = $buildXml->invoke($generator, [
            'root' => 'facturaElectronicaCompraVenta',
            'cabecera' => ['complemento' => $input],
            'detalle' => [],
        ]);
        $document = new DOMDocument();
        expect($document->loadXML($xml))->toBeTrue();
        $complemento = $document->getElementsByTagName('complemento')->item(0);
        expect($complemento?->textContent)->toBe($expected);
        expect($complemento?->hasAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'))->toBeFalse();
    }

    $version->setValue($generator, 'v2');
    $xml = $buildXml->invoke($generator, [
        'root' => 'facturaElectronicaCompraVenta',
        'cabecera' => ['complemento' => null],
        'detalle' => [],
    ]);
    $document = new DOMDocument();
    expect($document->loadXML($xml))->toBeTrue();
    expect($document->getElementsByTagName('complemento')->item(0)?->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil'))->toBe('true');
});
