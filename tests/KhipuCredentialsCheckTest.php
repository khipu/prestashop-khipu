<?php

use PHPUnit\Framework\TestCase;

/**
 * Al guardar otra API Key u otro ID de cobrador, el panel le pregunta a
 * Khipu y avisa si las aceptó, si las rechazó o si no respondió. Se guardan
 * igual. getContent() depende de PrestaShop: su cableado se lee como texto.
 */
class KhipuCredentialsCheckTest extends TestCase
{
    private function fakeTransport(array $response)
    {
        $response = array_merge(array('status' => 200, 'body' => '', 'error' => ''), $response);

        return function ($method, $url, array $headers, $body) use ($response) {
            return $response;
        };
    }

    private function source($path)
    {
        $source = file_get_contents(dirname(__FILE__) . '/../' . $path);
        $this->assertNotFalse($source, $path);

        return $source;
    }

    // --- KhipuApi::lookupPaymentMethods -------------------------------------

    public function testLaConsultaDevuelveElCodigoYLaLista()
    {
        $api = new KhipuApi('KEY', $this->fakeTransport(array('body' => '{"paymentMethods":[{"id":"SIMPLIFIED_TRANSFER"}]}')));

        $lookup = $api->lookupPaymentMethods('12345');

        $this->assertSame(200, $lookup['status']);
        $this->assertSame('SIMPLIFIED_TRANSFER', $lookup['methods'][0]['id']);
    }

    public function testUnaKeyRechazadaDevuelveElCodigoSinLista()
    {
        // Así responde Khipu a una key inventada (comprobado el 2026-12-18).
        $api = new KhipuApi('KEY', $this->fakeTransport(array('status' => 403, 'body' => 'Forbidden')));

        $this->assertSame(array('status' => 403, 'methods' => null), $api->lookupPaymentMethods('12345'));
    }

    public function testSinRespuestaElCodigoEsCero()
    {
        $api = new KhipuApi('KEY', $this->fakeTransport(array('status' => 0, 'error' => 'timeout')));

        $this->assertSame(array('status' => 0, 'methods' => null), $api->lookupPaymentMethods('12345'));
    }

    // --- KhipuCredentials::verificationResult ---------------------------------

    public function testLaListaDeLaCuentaEsOk()
    {
        $this->assertSame('ok', KhipuCredentials::verificationResult(200, array()));
        $this->assertSame('ok', KhipuCredentials::verificationResult(200, array(array('id' => 'SIMPLIFIED_TRANSFER'))));
    }

    public function testUnRechazoDeKhipuEsRejected()
    {
        foreach (array(400, 401, 403, 404) as $status) {
            $this->assertSame('rejected', KhipuCredentials::verificationResult($status, null), (string) $status);
        }
    }

    public function testSinPoderSaberloEsUnreachable()
    {
        // Sin respuesta, límite de llamadas, caída de Khipu o un 200 que no
        // trae la lista (un proxy): las credenciales pueden estar bien.
        foreach (array(0, 429, 500, 502, 503, 504) as $status) {
            $this->assertSame('unreachable', KhipuCredentials::verificationResult($status, null), (string) $status);
        }
        $this->assertSame('unreachable', KhipuCredentials::verificationResult(200, null));
    }

    // --- Cableado del panel ------------------------------------------------------

    public function testElPanelTieneUnSoloBotonQueGuardaYVerifica()
    {
        $tpl = $this->source('views/templates/admin/config.tpl');
        $this->assertStringNotContainsString('khipu_connect', $tpl);
        $this->assertStringNotContainsString('khipu_connect', $this->source('khipupayment.php'));
        $this->assertStringContainsString('aprieta «Guardar» para traer los medios de pago', $tpl);
    }

    public function testSeVerificaAlCambiarLasCredencialesYSeGuardaIgual()
    {
        $source = $this->source('khipupayment.php');

        // preg_match y no assertMatchesRegularExpression(): no existe en PHPUnit 8.5.
        $this->assertSame(1, preg_match(
            '/Configuration::deleteByName\(\'KHIPU_REVIEWED_METHODS\'\);\s*\}\s*(\/\/[^\n]*\n\s*)*'
                . 'if \(\$credentialsChanged\) \{\s*\$credentialsCheck = \$this->verifyCredentials\(\);\s*\}/',
            $source
        ));
        // Se verifica después de guardar, no antes: un rechazo no impide guardar.
        $this->assertLessThan(
            strpos($source, '$credentialsCheck = $this->verifyCredentials();'),
            strpos($source, "Configuration::updateValue('KHIPU_API_KEY', \$credentials['apiKey']);")
        );
        $this->assertStringContainsString("'credentials_check' => \$credentialsCheck,", $source);
    }

    public function testLaVerificacionDejaElResultadoEnLaCacheDeMedios()
    {
        $source = $this->source('khipupayment.php');
        $start = strpos($source, 'private function verifyCredentials()');
        $this->assertNotFalse($start);
        $body = substr($source, $start, 1300);

        $this->assertStringContainsString('KhipuCredentials::verificationResult(', $body);
        $this->assertStringContainsString("md5(\$this->apiKey . '|' . \$this->merchantID)", $body);
        $this->assertStringContainsString("'KHIPU_PAYMENT_METHODS_CACHE', \$fingerprint, \$lookup['methods'], 300", $body);
        // Un fallo conserva el último resultado bueno de la misma cuenta.
        $this->assertStringContainsString("'KHIPU_PAYMENT_METHODS_CACHE', \$fingerprint, null, 60, \$lastGood", $body);
    }

    public function testElPanelMuestraLosTresAvisos()
    {
        $tpl = $this->source('views/templates/admin/config.tpl');

        $this->assertStringContainsString("{if \$credentials_check == 'ok'}", $tpl);
        $this->assertStringContainsString("{elseif \$credentials_check == 'rejected'}", $tpl);
        $this->assertStringContainsString("{elseif \$credentials_check == 'unreachable'}", $tpl);
        $this->assertStringContainsString('alert alert-success', $tpl);
        $this->assertStringContainsString('alert alert-danger', $tpl);
        $this->assertStringContainsString('alert alert-warning', $tpl);
    }
}
