<?php

namespace App\Actions\Facturacion;

use App\Helpers\SiatXmlHelper;
use DOMDocument;
use DOMElement;
class GenerarXmlFacturaAction
{
    private string $version = 'v2';
    /**
     * Campos monetarios/decimales que conviene serializar con formato estable
     * para evitar observaciones del SIAT por valores enteros o sin escala.
     *
     * @var array<int, string>
     */
    private array $decimalFields = [
        'cantidad',
        'precioUnitario',
        'precioNetoUnitario',
        'montoDescuento',
        'subTotal',
        'montoTotal',
        'montoTotalSujetoIva',
        'subTotalNeto',
        'totalPrecioNeto',
        'iva',
        'montoaPagar',
        'tipoCambio',
        'montoTotalMoneda',
        'montoGiftCard',
        'descuentoAdicional',
    ];

    /**
     * Campos opcionales del XSD que deben omitirse por completo cuando no tienen valor,
     * en lugar de serializarse como xsi:nil.
     *
     * @var array<int, string>
     */
    private array $omitWhenEmpty = [
        'montoGiftCard',
        'descuentoAdicional',
        'codigoExcepcion',
    ];

    public function __construct(
        private readonly ValidarXmlFacturaXsdAction $validarXmlFacturaXsd,
    ) {
    }

    public function __invoke(array $payload, int $ventaId): array
    {
        $this->version = \App\Support\SiatVersion::current();
        $xml = $this->buildXml($payload);
        $schemaPath = $this->resolveSchemaPath($payload['root'] ?? '');
        $signedV3 = $this->version === 'v3'
            && ($payload['root'] ?? '') === 'facturaElectronicaCompraVenta';
        $validation = $signedV3 ? ['valid' => true, 'errors' => []]
            : ($this->validarXmlFacturaXsd)($xml, $schemaPath);

        if (! $validation['valid']) {
            abort(422, 'El XML generado no cumple el XSD SIAT: '.implode(' | ', $validation['errors']));
        }

        return [
            'xml' => $xml,
            'path' => null,
            'hash' => SiatXmlHelper::hashXml($xml),
            'schema_path' => $schemaPath,
            'filename' => "factura-venta-{$ventaId}.xml",
        ];
    }

    private function buildXml(array $payload): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;
        $document->xmlStandalone = true;

        $rootName = (string) ($payload['root'] ?? 'facturaElectronicaCompraVenta');
        $schemaLocation = (string) ($payload['schema_location'] ?? 'facturaElectronicaCompraVenta.xsd');
        $root = $document->createElement($rootName);
        $root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:noNamespaceSchemaLocation', $schemaLocation);
        $document->appendChild($root);

        $this->appendArray($document, $root, [
            'cabecera' => $payload['cabecera'] ?? [],
            'detalle' => $this->detalleFiscal($payload['detalle'] ?? []),
        ]);

        return $document->saveXML() ?: '';
    }

    private function detalleFiscal(array $detalles): array
    {
        if ($this->version === 'v3') {
            return array_map(function (array $detalle): array {
                $fiscal = array_intersect_key($detalle, array_flip([
                    'actividadEconomica', 'codigoProductoSin', 'codigoProducto', 'descripcion',
                    'cantidad', 'unidadMedida', 'montoDescuento', 'subTotal', 'numeroSerie', 'numeroImei',
                ]));
                $keys = array_keys($fiscal);
                $position = array_search('montoDescuento', $keys, true);
                return array_slice($fiscal, 0, $position, true)
                    + ['precioNetoUnitario' => $detalle['precioUnitario']]
                    + array_slice($fiscal, $position, null, true);
            }, $detalles);
        }

        $camposPermitidos = [
            'actividadEconomica',
            'codigoProductoSin',
            'codigoProducto',
            'descripcion',
            'cantidad',
            'unidadMedida',
            'precioUnitario',
            'montoDescuento',
            'subTotal',
            'numeroSerie',
            'numeroImei',
        ];

        return array_map(
            fn (array $detalle): array => array_intersect_key($detalle, array_flip($camposPermitidos)),
            $detalles,
        );
    }

    private function appendArray(DOMDocument $document, DOMElement $parent, array $payload): void
    {
        foreach ($payload as $key => $value) {
            $name = is_string($key) ? $key : 'item';

            if ($this->shouldOmitElement($name, $value)) {
                continue;
            }

            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) {
                    $child = $document->createElement($name);
                    $parent->appendChild($child);

                if (is_array($item)) {
                    $this->appendArray($document, $child, $item);
                } else {
                    $this->appendValue($document, $child, $item, $name);
                }
                }

                continue;
            }

            $child = $document->createElement($name);
            $parent->appendChild($child);

            if (is_array($value)) {
                $this->appendArray($document, $child, $value);
                continue;
            }

            $this->appendValue($document, $child, $value, $name);
        }
    }

    private function appendValue(DOMDocument $document, DOMElement $element, mixed $value, ?string $fieldName = null): void
    {
        if ($this->version === 'v3' && $fieldName === 'complemento' && ($value === null || $value === '')) {
            $element->appendChild($document->createTextNode('0'));

            return;
        }

        if ($value === null || $value === '') {
            $element->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:nil', 'true');

            return;
        }

        if ($value instanceof \DateTimeInterface) {
            $element->appendChild($document->createTextNode($value->format('Y-m-d\TH:i:s.v')));

            return;
        }

        if ($fieldName !== null && in_array($fieldName, $this->decimalFields, true) && is_numeric($value)) {
            $element->appendChild($document->createTextNode(number_format((float) $value, 2, '.', '')));

            return;
        }

        $element->appendChild($document->createTextNode((string) $value));
    }

    private function shouldOmitElement(string $name, mixed $value): bool
    {
        if ($this->version === 'v3') {
            return false;
        }

        if (! in_array($name, $this->omitWhenEmpty, true)) {
            return false;
        }

        return $value === null || $value === '';
    }

    private function resolveSchemaPath(string $rootName): string
    {
        $version = $this->version;
        $key = $rootName === 'facturaComputarizadaCompraVenta'
            ? 'factura_computarizada_compra_venta' : 'factura_electronica_compra_venta';
        return (string) config("siat.files.xsd_by_version.{$version}.{$key}");

    }
}
