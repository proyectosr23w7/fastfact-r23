<?php

namespace App\Actions\Facturacion;

use App\Helpers\BoliviaPdfHelper as Pdf;
use App\Models\Configuracion\Empresa;
use App\Models\Factura;

class GenerarPdfFacturaV3Action
{
    public function __invoke(Factura $factura, ?Empresa $empresa, string $formato): \FPDF
    {
        $qrPath = Pdf::createQrTempFile(Pdf::emisorQrUrl($factura, (string) ($empresa?->nit ?: ''), $formato === 'carta' ? 2 : 1));

        try {
            if ($formato === 'rollo') {
                $measured = $this->rollo($factura, $empresa, $qrPath, 100000);

                return $this->rollo($factura, $empresa, $qrPath, max(155, ceil($measured->GetY() + 6)));
            }

            return $this->carta($factura, $empresa, $qrPath);
        } finally {
            @unlink($qrPath);
        }
    }

    private function rollo(Factura $factura, ?Empresa $empresa, string $qrPath, float $height): FacturaV3Pdf
    {
        $pdf = new FacturaV3Pdf('P', 'mm', [80, $height]);
        $pdf->SetMargins(5, 5, 5);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        if ($factura->ambiente_facturacion === 'piloto') {
            $pdf->watermark(13, min($height / 2, 170));
        }

        $pdf->SetFont('Arial', 'B', 9);
        $this->center($pdf, $empresa?->razon_social ?: $empresa?->nombre_empresa ?: 'EMPRESA', 4.5);
        $pdf->SetFont('Arial', '', 7.5);
        $this->center($pdf, 'NIT: '.($empresa?->nit ?: '-'), 3.8);
        foreach ($this->issuerLines($factura, $empresa) as $line) {
            $this->center($pdf, $line, 3.8);
        }

        $pdf->Ln(2);
        $pdf->SetFont('Arial', 'B', 12);
        $this->center($pdf, 'FACTURA', 5);
        $pdf->SetFont('Arial', '', 8);
        $this->center($pdf, '(CON DERECHO A CREDITO FISCAL)', 4);
        $pdf->Ln(2);

        $boxY = $pdf->GetY();
        $cuf = Pdf::text((string) ($factura->cuf ?: '-'));
        $pdf->SetFont('Arial', '', 5.7);
        $boxHeight = max(16, 9 + $this->lineCount($pdf, $cuf, 66) * 2.7);
        $pdf->Rect(5, $boxY, 70, $boxHeight);
        $pdf->SetXY(7, $boxY + 2);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell(55, 4, Pdf::text('FACTURA N° '.($factura->numero_factura ?: '-')));
        $pdf->Cell(10, 4, 'C', 0, 1, 'R');
        $pdf->SetX(7);
        $pdf->SetFont('Arial', 'B', 6.5);
        $pdf->Cell(0, 3, 'COD. AUTORIZACION (CUF)', 0, 1);
        $pdf->SetX(7);
        $pdf->SetFont('Arial', '', 5.7);
        $pdf->MultiCell(66, 2.7, $cuf);
        $pdf->SetY(max($pdf->GetY() + 1, $boxY + $boxHeight + 1));

        $this->rolloField($pdf, 'Nombre/Razon social', $this->customerName($factura));
        $this->rolloField($pdf, 'NIT/CI/CEX', (string) ($factura->cliente?->nit_ci ?: '-'));
        $this->rolloField($pdf, 'Complemento', (string) ($factura->cliente?->complemento ?? ''));
        $this->rolloField($pdf, 'Cod. Cliente', $this->customerCode($factura));
        $this->rolloField($pdf, 'Fecha emision', $this->date($factura));
        $pdf->Ln(1);

        foreach ($factura->detalles as $item) {
            $pdf->SetFillColor(235, 235, 235);
            $pdf->SetFont('Arial', 'B', 7.5);
            $pdf->MultiCell(70, 4, Pdf::text($this->itemCode($item).' - '.$this->itemDescription($item)), 0, 'L', true);
            $pdf->SetFont('Arial', '', 7);
            $pdf->MultiCell(70, 3.5, Pdf::text('Unidad de medida: '.$this->itemUnit($item)));
            $pdf->Cell(44, 4, Pdf::text($this->quantity($item).' x '.Pdf::money($item->precio_unitario).' - '.Pdf::money($item->monto_descuento)), 0, 0);
            $pdf->Cell(26, 4, Pdf::money($item->subtotal), 0, 1, 'R');
            $pdf->Ln(1);
        }

        $pdf->Line(5, $pdf->GetY(), 75, $pdf->GetY());
        $pdf->Ln(1);
        $this->rolloTotal($pdf, 'SUBTOTAL Bs', $this->subtotal($factura));
        if ((float) $factura->monto_gift_card > 0) {
            $this->rolloTotal($pdf, 'MONTO GIFT CARD Bs', (float) $factura->monto_gift_card);
        }
        $this->rolloTotal($pdf, 'DESCUENTO Bs', (float) $factura->descuento_global);
        $this->rolloTotal($pdf, 'TOTAL PRECIO NETO Bs', $this->netPrice($factura));
        $this->rolloTotal($pdf, 'IVA Bs', $this->iva($factura));
        $pdf->SetFont('Arial', 'B', 8);
        $this->rolloTotal($pdf, 'MONTO A PAGAR Bs', (float) $factura->monto_total);
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(70, 3.5, Pdf::text('Son: '.Pdf::amountToWords((float) $factura->monto_total)));
        $pdf->Ln(3);

        $qrY = $pdf->GetY();
        $pdf->Image($qrPath, 25, $qrY, 30, 30);
        $pdf->SetY($qrY + 32);
        $this->legalLines($pdf, $factura, 70, 3.5);

        return $pdf;
    }

    private function carta(Factura $factura, ?Empresa $empresa, string $qrPath): FacturaV3Pdf
    {
        $pdf = new FacturaV3Pdf('P', 'mm', 'Letter');
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        $this->watermarkCarta($pdf, $factura);

        $pdf->SetXY(12, 11);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->MultiCell(105, 4, Pdf::text($empresa?->razon_social ?: $empresa?->nombre_empresa ?: 'EMPRESA'));
        $pdf->SetX(12);
        $pdf->SetFont('Arial', '', 8);
        $pdf->MultiCell(105, 3.7, Pdf::text('NIT: '.($empresa?->nit ?: '-')));
        foreach ($this->issuerLines($factura, $empresa) as $line) {
            $pdf->SetX(12);
            $pdf->MultiCell(105, 3.7, Pdf::text($line));
        }

        $pdf->Rect(125, 10, 80, 34);
        $pdf->SetXY(128, 12);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(0, 5, Pdf::text('FACTURA N° '.($factura->numero_factura ?: '-')));
        $pdf->SetXY(196, 12);
        $pdf->Cell(6, 5, 'C', 0, 1, 'R');
        $pdf->SetXY(128, 20);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(0, 4, 'COD. AUTORIZACION (CUF)', 0, 1);
        $pdf->SetXY(128, 25);
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(74, 3.4, Pdf::text((string) ($factura->cuf ?: '-')));

        $pdf->SetXY(10, 49);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->Cell(195, 7, 'FACTURA', 0, 1, 'C');
        $pdf->SetX(10);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(195, 5, '(CON DERECHO A CREDITO FISCAL)', 0, 1, 'C');

        $pdf->SetFillColor(240, 240, 240);
        $pdf->Rect(10, 69, 195, 25, 'F');
        $pdf->SetFont('Arial', '', 8);
        $this->cartaField($pdf, 13, 71, 92, 'Fecha emision', $this->date($factura));
        $this->cartaField($pdf, 109, 71, 93, 'NIT/CI/CEX', (string) ($factura->cliente?->nit_ci ?: '-'));
        $this->cartaField($pdf, 13, 78, 92, 'Nombre/Razon social', $this->customerName($factura));
        $this->cartaField($pdf, 109, 78, 93, 'Complemento', (string) ($factura->cliente?->complemento ?? ''));
        $this->cartaField($pdf, 13, 85, 92, 'Cod. Cliente', $this->customerCode($factura));

        $y = 102.0;
        $this->cartaTableHeader($pdf, $y);
        foreach ($factura->detalles as $item) {
            $pdf->SetFont('Arial', '', 7);
            $description = Pdf::text($this->itemDescription($item));
            $rowHeight = max(8, $this->lineCount($pdf, $description, 57) * 4 + 2);
            if ($y + $rowHeight > 225) {
                $pdf->AddPage();
                $this->watermarkCarta($pdf, $factura);
                $y = 18;
                $this->cartaTableHeader($pdf, $y);
                $pdf->SetFont('Arial', '', 7);
            }
            $pdf->SetXY(10, $y);
            $cells = [
                [27, $this->itemCode($item), 'L'],
                [13, $this->quantity($item), 'R'],
                [23, $this->itemUnit($item), 'L'],
            ];
            foreach ($cells as [$width, $value, $align]) {
                $pdf->Cell($width, $rowHeight, $this->fitText($pdf, Pdf::text($value), $width - 2), 1, 0, $align);
            }
            $pdf->Rect(73, $y, 59, $rowHeight);
            $pdf->SetXY(74, $y + 1);
            $pdf->MultiCell(57, 4, $description);
            $pdf->SetXY(132, $y);
            foreach ([
                [25, Pdf::money($item->precio_unitario)],
                [20, Pdf::money($item->monto_descuento)],
                [28, Pdf::money($item->subtotal)],
            ] as [$width, $value]) {
                $pdf->Cell($width, $rowHeight, $value, 1, 0, 'R');
            }
            $y += $rowHeight;
        }

        if ($y + 75 > 270) {
            $pdf->AddPage();
            $this->watermarkCarta($pdf, $factura);
            $y = 18;
        }
        $pdf->SetY($y + 4);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetX(10);
        $pdf->MultiCell(115, 4, Pdf::text('Son: '.Pdf::amountToWords((float) $factura->monto_total)));
        $totalsY = $y + 4;
        $this->cartaTotal($pdf, $totalsY, 'SUBTOTAL Bs', $this->subtotal($factura));
        if ((float) $factura->monto_gift_card > 0) {
            $this->cartaTotal($pdf, $totalsY, 'MONTO GIFT CARD Bs', (float) $factura->monto_gift_card);
        }
        $this->cartaTotal($pdf, $totalsY, 'DESCUENTO Bs', (float) $factura->descuento_global);
        $this->cartaTotal($pdf, $totalsY, 'TOTAL PRECIO NETO Bs', $this->netPrice($factura));
        $this->cartaTotal($pdf, $totalsY, 'IVA Bs', $this->iva($factura));
        $this->cartaTotal($pdf, $totalsY, 'MONTO A PAGAR Bs', (float) $factura->monto_total, true);

        $footerY = max($totalsY + 3, $y + 32);
        $pdf->Image($qrPath, 12, $footerY, 29, 29);
        $pdf->SetXY(11, $footerY + 29);
        $pdf->SetFont('Arial', '', 6);
        $pdf->Cell(33, 3, Pdf::text('Escanee para verificar'), 0, 1, 'C');
        $pdf->SetY($footerY + 33);
        $this->legalLines($pdf, $factura, 195, 3.8);

        return $pdf;
    }

    private function issuerLines(Factura $factura, ?Empresa $empresa): array
    {
        $municipio = mb_strtoupper(trim((string) ($factura->sucursal?->municipio ?: 'LA PAZ')));
        $departamento = mb_strtoupper(trim((string) ($factura->sucursal?->departamento ?: 'LA PAZ')));

        return [
            $factura->sucursal?->nombre ?: 'CASA MATRIZ',
            'Punto de venta: '.($factura->puntoVenta?->codigo ?? 0),
            $factura->sucursal?->direccion ?: $empresa?->direccion ?: '-',
            'Telefono: '.($factura->sucursal?->telefono ?: $empresa?->telefono ?: '-'),
            $municipio.($municipio === $departamento ? '' : ' - '.$departamento).' - BOLIVIA',
        ];
    }

    private function center(\FPDF $pdf, string $text, float $height): void
    {
        $pdf->MultiCell(70, $height, Pdf::text($text), 0, 'C');
    }

    private function rolloField(\FPDF $pdf, string $label, string $value): void
    {
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->Cell(34, 3.8, Pdf::text($label.':'), 0, 0);
        $pdf->SetFont('Arial', '', 7);
        $pdf->MultiCell(36, 3.8, Pdf::text($value !== '' ? $value : '-'));
    }

    private function rolloTotal(\FPDF $pdf, string $label, float $value): void
    {
        $pdf->Cell(51, 4, Pdf::text($label), 0, 0, 'R');
        $pdf->Cell(19, 4, Pdf::money($value), 0, 1, 'R');
    }

    private function cartaField(\FPDF $pdf, float $x, float $y, float $width, string $label, string $value): void
    {
        $pdf->SetXY($x, $y);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell(34, 5, Pdf::text($label.':'));
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell($width - 34, 5, $this->fitText($pdf, Pdf::text($value !== '' ? $value : '-'), $width - 36));
    }

    private function cartaTableHeader(\FPDF $pdf, float &$y): void
    {
        $pdf->SetXY(10, $y);
        $pdf->SetFillColor(235, 235, 235);
        $pdf->SetFont('Arial', 'B', 7);
        foreach ([
            [27, 'COD. PRODUCTO'], [13, 'CANT.'], [23, 'UNIDAD'],
            [59, 'DESCRIPCION'], [25, 'PRECIO NETO'], [20, 'DESCUENTO'], [28, 'SUBTOTAL'],
        ] as [$width, $label]) {
            $pdf->Cell($width, 10, Pdf::text($label), 1, 0, 'C', true);
        }
        $y += 10;
    }

    private function cartaTotal(\FPDF $pdf, float &$y, string $label, float $value, bool $bold = false): void
    {
        $pdf->SetXY(132, $y);
        $pdf->SetFont('Arial', $bold ? 'B' : '', 8);
        $pdf->Cell(45, 4.5, Pdf::text($label), 1, 0, 'R');
        $pdf->Cell(28, 4.5, Pdf::money($value), 1, 0, 'R');
        $y += 4.5;
    }

    private function legalLines(\FPDF $pdf, Factura $factura, float $width, float $lineHeight): void
    {
        $pdf->SetFont('Arial', 'B', 6.5);
        $pdf->MultiCell($width, $lineHeight, Pdf::text('ESTA FACTURA CONTRIBUYE AL DESARROLLO DEL PAIS, EL USO ILICITO SERA SANCIONADO PENALMENTE DE ACUERDO A LEY'), 0, 'C');
        $pdf->SetFont('Arial', '', 6.5);
        $pdf->MultiCell($width, $lineHeight, Pdf::text((string) ($factura->leyenda ?: 'Ley N 453: Puedes acceder a la reclamacion cuando tus derechos han sido vulnerados.')), 0, 'C');
        $modalidad = (int) ($factura->codigo_emision ?? 1) === 2
            ? 'Este documento es la Representacion Grafica de un Documento Fiscal Digital emitido fuera de linea, verifique su envio con su proveedor o en la pagina web www.impuestos.gob.bo.'
            : 'Este documento es la Representacion Grafica de un Documento Fiscal Digital emitido en una modalidad de facturacion en linea.';
        $pdf->MultiCell($width, $lineHeight, Pdf::text($modalidad), 0, 'C');
    }

    private function watermarkCarta(FacturaV3Pdf $pdf, Factura $factura): void
    {
        if ($factura->ambiente_facturacion === 'piloto') {
            $pdf->watermark(43, 157);
        }
    }

    private function lineCount(\FPDF $pdf, string $text, float $width): int
    {
        $lines = 1;
        $current = '';
        $maxWidth = $width - 2;
        foreach (preg_split('/\s+/', $text) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;
            if ($current !== '' && $pdf->GetStringWidth($candidate) > $maxWidth) {
                $lines++;
                $current = $word;
            } else {
                $current = $candidate;
            }
            while ($current !== '' && $pdf->GetStringWidth($current) > $maxWidth) {
                $lines++;
                $current = substr($current, max(1, (int) floor(strlen($current) * $maxWidth / $pdf->GetStringWidth($current))));
            }
        }

        return $lines;
    }

    private function fitText(\FPDF $pdf, string $text, float $width): string
    {
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }

        while ($text !== '' && $pdf->GetStringWidth($text.'...') > $width) {
            $text = substr($text, 0, -1);
        }

        return rtrim($text).'...';
    }

    private function date(Factura $factura): string
    {
        return optional($factura->fecha_emision)?->timezone(config('app.timezone'))->format('d/m/Y H:i:s') ?: '-';
    }

    private function customerName(Factura $factura): string
    {
        return (string) ($factura->cliente?->razon_social ?: $factura->cliente?->nombre ?: '-');
    }

    private function customerCode(Factura $factura): string
    {
        return (string) ($factura->cliente?->codigo ?: $factura->cliente?->nit_ci ?: $factura->cliente_id ?: '-');
    }

    private function itemCode(object $item): string
    {
        return (string) ($item->codigo_producto ?? $item->codigo_producto_sin ?? '-');
    }

    private function itemDescription(object $item): string
    {
        return (string) ($item->descripcion ?: $item->articulo?->nombre ?: 'Articulo');
    }

    private function itemUnit(object $item): string
    {
        return (string) ($item->articulo?->unidadMedida?->nombre ?: 'Unidad '.$item->unidad_medida);
    }

    private function quantity(object $item): string
    {
        return rtrim(rtrim(number_format((float) $item->cantidad, 5, '.', ''), '0'), '.');
    }

    private function subtotal(Factura $factura): float
    {
        return (float) ($factura->subtotal_neto ?? $factura->detalles->sum('subtotal'));
    }

    private function netPrice(Factura $factura): float
    {
        return (float) ($factura->total_precio_neto ?? $factura->monto_sujeto_iva);
    }

    private function iva(Factura $factura): float
    {
        return (float) ($factura->iva ?? round($this->netPrice($factura) * 0.13, 2));
    }
}
