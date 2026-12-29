<?php

namespace App\Actions\Facturacion;

class FacturaV3Pdf extends \FPDF
{
    public function watermark(float $x, float $y): void
    {
        $this->SetTextColor(220, 220, 220);
        $this->SetFont('Arial', 'BI', 25);
        $angle = 35 * M_PI / 180;
        $cos = cos($angle);
        $sin = sin($angle);
        $this->_out(sprintf(
            'q %.5F %.5F %.5F %.5F %.2F %.2F cm',
            $cos,
            $sin,
            -$sin,
            $cos,
            $x * $this->k,
            ($this->h - $y) * $this->k
        ));
        $this->_out(sprintf('1 0 0 1 %.2F %.2F cm', -$x * $this->k, -($this->h - $y) * $this->k));
        $this->Text($x, $y, 'SIN VALOR LEGAL');
        $this->_out('Q');
        $this->SetTextColor(0, 0, 0);
    }
}
