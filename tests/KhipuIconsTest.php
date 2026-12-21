<?php

use PHPUnit\Framework\TestCase;

/**
 * Íconos del checkout por medio y país; el país sale de la moneda del carro.
 */
class KhipuIconsTest extends TestCase
{
    public function testElPaisSaleDeLaMoneda()
    {
        $this->assertSame('cl', KhipuMethods::iconCountry('CLP'));
        $this->assertSame('pe', KhipuMethods::iconCountry('PEN'));
        $this->assertSame('ar', KhipuMethods::iconCountry('ARS'));
        $this->assertSame('pe', KhipuMethods::iconCountry(' pen '));
        // Otra moneda o ninguna: los de Chile (supuesto).
        foreach (array('USD', 'EUR', '', null, array('PEN')) as $iso) {
            $this->assertSame('cl', KhipuMethods::iconCountry($iso), var_export($iso, true));
        }
    }

    public function testChile()
    {
        $this->assertSame('khipu-tef-simplificada-cl.svg', KhipuMethods::icon('SIMPLIFIED_TRANSFER', 'CLP'));
        $this->assertSame('khipu-tef-manual-cl.svg', KhipuMethods::icon('REGULAR_TRANSFER', 'CLP'));
    }

    public function testPeruUsaElIconoAntiguoDeLaSimplificada()
    {
        $this->assertSame('khipu-transferencia-simplificada-24.svg', KhipuMethods::icon('SIMPLIFIED_TRANSFER', 'PEN'));
        $this->assertSame('khipu-tef-manual-pe.svg', KhipuMethods::icon('REGULAR_TRANSFER', 'PEN'));
        $this->assertSame('khipu-qr-pe.svg', KhipuMethods::icon('LIGOPAY', 'PEN'));
    }

    public function testArgentinaUsaElIconoAntiguoDeLaSimplificada()
    {
        $this->assertSame('khipu-transferencia-simplificada-24.svg', KhipuMethods::icon('SIMPLIFIED_TRANSFER', 'ARS'));
        $this->assertSame('khipu-tef-manual-ar.svg', KhipuMethods::icon('REGULAR_TRANSFER', 'ARS'));
        $this->assertSame('khipu-qr-ar.svg', KhipuMethods::icon('NAVE', 'ARS'));
    }

    public function testLosQrNoDependenDeLaMoneda()
    {
        foreach (array('CLP', 'PEN', 'ARS', 'USD') as $iso) {
            $this->assertSame('khipu-qr-pe.svg', KhipuMethods::icon('LIGOPAY', $iso));
            $this->assertSame('khipu-qr-ar.svg', KhipuMethods::icon('NAVE', $iso));
        }
    }

    public function testOtraMonedaUsaLosDeChile()
    {
        $this->assertSame('khipu-tef-simplificada-cl.svg', KhipuMethods::icon('SIMPLIFIED_TRANSFER', 'USD'));
        $this->assertSame('khipu-tef-manual-cl.svg', KhipuMethods::icon('REGULAR_TRANSFER', null));
    }

    public function testUnMedioSinIconoNoLleva()
    {
        $this->assertNull(KhipuMethods::icon('OTRO_MEDIO', 'CLP'));
        $this->assertNull(KhipuMethods::icon(null, 'CLP'));
    }

    public function testCadaIconoExisteEnElModuloYLosSvgSonSeguros()
    {
        $dir = dirname(__FILE__) . '/../views/img/';
        foreach (array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER', 'LIGOPAY', 'NAVE') as $id) {
            foreach (array('CLP', 'PEN', 'ARS', 'USD') as $iso) {
                $file = KhipuMethods::icon($id, $iso);
                $this->assertFileExists($dir . $file, $id . ' ' . $iso);
                if ('.svg' === substr($file, -4)) {
                    $svg = file_get_contents($dir . $file);
                    $this->assertStringNotContainsString('<script', $svg, $file);
                    $this->assertSame(0, preg_match('/(?:xlink:)?href="(?!data:)/', $svg), $file . ': referencia externa');
                    // Todos a 24 px de alto: los nuevos miden 80x24 y el anterior de la
                    // simplificada, 72x24.
                    $this->assertSame(1, preg_match('/<svg[^>]+width="(\d+)" height="24"/', $svg, $m), $file . ': alto 24');
                    $this->assertSame('khipu-transferencia-simplificada-24.svg' === $file ? '72' : '80', $m[1], $file . ': ancho');
                }
            }
        }
        // Los antiguos se quedan: Perú y Argentina usan el de la simplificada.
        $this->assertFileExists($dir . 'khipu-transferencia-simplificada.png');
        // El SVG de 24 px lleva dentro exactamente ese PNG.
        $this->assertStringContainsString(
            base64_encode(file_get_contents($dir . 'khipu-transferencia-simplificada.png')),
            file_get_contents($dir . 'khipu-transferencia-simplificada-24.svg')
        );
        $this->assertFileExists($dir . 'khipu-transferencia-normal.png');
    }

    public function testElCheckoutEligeElIconoConLaMonedaDelCarro()
    {
        $module = file_get_contents(dirname(__FILE__) . '/../khipupayment.php');
        $this->assertStringContainsString('$currencyIso = $this->checkoutCurrencyIso($cart);', $module);
        $this->assertStringContainsString('$this->getPaymentOptionFor($methodId, $currencyIso)', $module);
        $this->assertStringContainsString('KhipuMethods::icon($methodId,', $module);
        $this->assertStringContainsString('(int) $cart->id_currency', $module);
        $this->assertStringNotContainsString("'REGULAR_TRANSFER' => 'khipu-transferencia-normal.png'", $module);
    }
}
