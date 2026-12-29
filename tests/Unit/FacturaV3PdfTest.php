<?php

use App\Actions\Facturacion\GenerarPdfFacturaV3Action;
use App\Helpers\BoliviaPdfHelper;
use App\Models\Configuracion\Empresa;
use App\Models\Configuracion\PuntoVenta;
use App\Models\Configuracion\Sucursal;
use App\Models\Factura;
use App\Models\FacturaDetalle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

uses(Tests\TestCase::class);

function facturaV3ParaPdf(int $rows = 1): Factura
{
    $factura = new Factura([
        'siat_version' => 'v3',
        'ambiente_facturacion' => 'piloto',
        'numero_factura' => 2015,
        'cuf' => str_repeat('ABC123', 10),
        'fecha_emision' => '2026-12-29 10:30:00',
        'cliente_id' => 1,
        'subtotal_neto' => 10 * $rows,
        'total_precio_neto' => 10 * $rows,
        'monto_sujeto_iva' => 10 * $rows,
        'iva' => 1.3 * $rows,
        'monto_total' => 11.3 * $rows,
        'descuento_global' => 0,
    ]);
    $factura->setRelation('sucursal', new Sucursal([
        'nombre' => 'CASA MATRIZ', 'direccion' => 'CALLE DE PRUEBA',
        'municipio' => 'LA PAZ', 'departamento' => 'LA PAZ',
    ]));
    $factura->setRelation('puntoVenta', new PuntoVenta(['codigo' => 0]));
    $factura->setRelation('cliente', new class extends Model
    {
        protected $guarded = [];

        public function __construct()
        {
            parent::__construct(['razon_social' => 'PEREZ', 'nit_ci' => '12345678', 'complemento' => '0']);
        }
    });
    $items = new Collection;
    for ($i = 0; $i < $rows; $i++) {
        $item = new FacturaDetalle([
            'codigo_producto' => 'P-'.$i,
            'descripcion' => str_repeat('DESCRIPCION EXTENSA ', 6),
            'cantidad' => 1, 'unidad_medida' => 57,
            'precio_unitario' => 10, 'monto_descuento' => 0, 'subtotal' => 10,
        ]);
        $item->setRelation('articulo', null);
        $items->push($item);
    }
    $factura->setRelation('detalles', $items);

    return $factura;
}

test('V3 roll and letter PDFs show the fiscal net price, IVA, payable amount and complement', function (string $format) {
    BoliviaPdfHelper::bootLibraries();
    $pdf = (new GenerarPdfFacturaV3Action)(
        facturaV3ParaPdf(),
        new Empresa(['razon_social' => 'EMPRESA DE PRUEBA', 'nit' => '123456789']),
        $format
    );
    $pdf->SetCompression(false);
    $content = BoliviaPdfHelper::output($pdf);

    expect($content)->toStartWith('%PDF-');
    expect($content)->toContain('TOTAL PRECIO NETO Bs');
    expect($content)->toContain('IVA Bs');
    expect($content)->toContain('MONTO A PAGAR Bs');
    expect($content)->toContain('11.30');
    expect($content)->toContain('Complemento');
    expect($content)->toContain('SIN VALOR LEGAL');
    expect($pdf->PageNo())->toBe(1);
})->with(['rollo', 'carta']);

test('V3 letter invoice continues long details on further pages', function () {
    BoliviaPdfHelper::bootLibraries();
    $pdf = (new GenerarPdfFacturaV3Action)(
        facturaV3ParaPdf(40),
        new Empresa(['razon_social' => 'EMPRESA DE PRUEBA', 'nit' => '123456789']),
        'carta'
    );

    expect($pdf->PageNo())->toBeGreaterThan(1);
    expect($pdf->GetY())->toBeLessThan(270);
    expect(BoliviaPdfHelper::output($pdf))->toStartWith('%PDF-');
});
