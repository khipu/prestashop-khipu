<?php

use PHPUnit\Framework\TestCase;

/**
 * API key rechazada, código HTTP de la notificación y firmas que no calzan
 * con la Llave.
 */
class KhipuAlertsTest extends TestCase
{
    const NOW = 1797000000;

    protected function tearDown(): void
    {
        KhipuApi::setObserver(null);
    }

    private static function src($file)
    {
        return file_get_contents(dirname(__FILE__) . '/../' . $file);
    }

    // --- Qué es un rechazo de la API key ------------------------------------

    public function testRechazoEs403VacioO401()
    {
        $this->assertTrue(KhipuAlertRules::isRejection(403, ''));
        $this->assertTrue(KhipuAlertRules::isRejection(403, "  \n"));
        $this->assertTrue(KhipuAlertRules::isRejection('403', null));
        // Key mal formada ("zzz"): Cloudflare responde 403 «Forbidden».
        $this->assertTrue(KhipuAlertRules::isRejection(403, 'Forbidden'));
        $this->assertTrue(KhipuAlertRules::isRejection(403, " forbidden\n"));
        $this->assertTrue(KhipuAlertRules::isRejection(403, 'FORBIDDEN'));
        $this->assertTrue(KhipuAlertRules::isRejection(401, ''));
        $this->assertTrue(KhipuAlertRules::isRejection(401, '{"message":"x"}'));
    }

    public function testNoSonRechazo()
    {
        // Otro 403 con cuerpo: otra capa (un firewall), no la API key.
        $this->assertFalse(KhipuAlertRules::isRejection(403, 'Forbidden by WAF'));
        $this->assertFalse(KhipuAlertRules::isRejection(403, '<html>Forbidden</html>'));
        $this->assertFalse(KhipuAlertRules::isRejection(403, '{"message":"Forbidden"}'));
        $this->assertFalse(KhipuAlertRules::isRejection(401, '<html>'));
        foreach (array(0, 200, 400, 404, 429, 500, 502, 503) as $code) {
            $this->assertFalse(KhipuAlertRules::isRejection($code, ''), (string) $code);
        }
    }

    public function testLaHuellaNoGuardaLaKeyYCambiaConLasCredenciales()
    {
        $fp = KhipuAlertRules::fingerprint('12345', 'key-secreta');
        $this->assertSame(16, strlen($fp));
        $this->assertStringNotContainsString('key-secreta', $fp);
        $this->assertSame($fp, KhipuAlertRules::fingerprint(' 12345 ', ' key-secreta '));
        $this->assertNotSame($fp, KhipuAlertRules::fingerprint('12345', 'otra'));
        $this->assertNotSame($fp, KhipuAlertRules::fingerprint('99999', 'key-secreta'));
    }

    public function testLaRutaSeGuardaSinIds()
    {
        $this->assertSame('GET /merchants/{id}/paymentMethods', KhipuAlertRules::endpoint('get', '/merchants/12345/paymentMethods'));
        $this->assertSame('GET /payments/{id}', KhipuAlertRules::endpoint('GET', '/payments/abc123'));
        $this->assertSame('POST /payments', KhipuAlertRules::endpoint('POST', '/payments'));
    }

    // --- La marca -----------------------------------------------------------

    public function testLaMarcaValeSoloParaSusCredenciales()
    {
        $this->assertNull(KhipuAlertRules::activeRejection(null, 'abc'));
        $this->assertNull(KhipuAlertRules::activeRejection(array('ts' => 1), 'abc'));
        $this->assertNull(KhipuAlertRules::activeRejection(array('fp' => 'otra'), 'abc'));
        $this->assertSame(array('fp' => 'abc'), KhipuAlertRules::activeRejection(array('fp' => 'abc'), 'abc'));
    }

    public function testMarcaNuevaPruebaALos5Minutos()
    {
        list($mark, $isNew) = KhipuAlertRules::mark(null, 403, 'GET /merchants/{id}/paymentMethods', 'fp1', self::NOW);
        $this->assertTrue($isNew);
        $this->assertSame('fp1', $mark['fp']);
        $this->assertSame(self::NOW, $mark['ts']);
        $this->assertSame(403, $mark['code']);
        $this->assertSame(self::NOW + 300, $mark['recheck_at']);
    }

    public function testOtroRechazoDeLasMismasCredencialesNoPostergaLaPrueba()
    {
        list($first) = KhipuAlertRules::mark(null, 403, 'a', 'fp1', self::NOW);
        list($again, $isNew) = KhipuAlertRules::mark($first, 401, 'b', 'fp1', self::NOW + 200);
        $this->assertFalse($isNew);
        $this->assertSame(self::NOW, $again['ts'], 'desde cuándo');
        $this->assertSame(self::NOW + 200, $again['last_ts']);
        $this->assertSame(self::NOW + 300, $again['recheck_at']);
        // Otras credenciales: marca nueva.
        list($other, $isNew) = KhipuAlertRules::mark($first, 403, 'a', 'fp2', self::NOW + 200);
        $this->assertTrue($isNew);
        $this->assertSame(self::NOW + 200, $other['ts']);
    }

    public function testDespuesDeProbarLaSiguienteEsEnUnaHora()
    {
        list($mark) = KhipuAlertRules::mark(null, 403, 'a', 'fp1', self::NOW);
        $this->assertFalse(KhipuAlertRules::recheckDue($mark, self::NOW + 299));
        $this->assertTrue(KhipuAlertRules::recheckDue($mark, self::NOW + 300));
        $later = KhipuAlertRules::postponeRecheck($mark, self::NOW + 300);
        $this->assertSame(self::NOW + 3900, $later['recheck_at']);
        $this->assertFalse(KhipuAlertRules::recheckDue($later, self::NOW + 3899));
        $this->assertTrue(KhipuAlertRules::recheckDue($later, self::NOW + 3900));
        $this->assertFalse(KhipuAlertRules::recheckDue(null, self::NOW));
    }

    // --- Firmas -------------------------------------------------------------

    private static function header($tSeconds, $s = null)
    {
        return 't=' . $tSeconds . '123,s=' . (null === $s ? base64_encode(str_repeat('x', 32)) : $s);
    }

    public function testFirmaBienFormada()
    {
        $this->assertTrue(KhipuAlertRules::isWellFormedSignature(self::header(self::NOW), self::NOW));
        $this->assertTrue(KhipuAlertRules::isWellFormedSignature(self::header(self::NOW - 6 * 86400), self::NOW));
        $this->assertSame(array('t' => '1', 's' => 'a=b'), KhipuAlertRules::signatureParts('t=1,s=a=b'));
    }

    public function testNoCuentanSondasNiBasura()
    {
        foreach (array('', 'basura', 't=123,s=abc', self::header(self::NOW, 'corta='),
            self::header(self::NOW + 600), self::header(self::NOW - 8 * 86400)) as $h) {
            $this->assertFalse(KhipuAlertRules::isWellFormedSignature($h, self::NOW), $h);
        }
    }

    public function testComoMuchoUnaPorMinutoYAvisaConTres()
    {
        $v = KhipuAlertRules::countMismatch(null, self::NOW);
        $this->assertSame(array('count' => 1, 'ts' => self::NOW), $v);
        $this->assertNull(KhipuAlertRules::countMismatch($v, self::NOW + 59));
        $v = KhipuAlertRules::countMismatch($v, self::NOW + 60);
        $this->assertNull(KhipuAlertRules::signatureWarning($v, self::NOW + 60));
        $v = KhipuAlertRules::countMismatch($v, self::NOW + 120);
        $this->assertSame(3, $v['count']);
        $this->assertSame($v, KhipuAlertRules::signatureWarning($v, self::NOW + 120));
    }

    public function testElAvisoCaducaALos7Dias()
    {
        $v = array('count' => 5, 'ts' => self::NOW);
        $this->assertNotNull(KhipuAlertRules::signatureWarning($v, self::NOW + 604800));
        $this->assertNull(KhipuAlertRules::signatureWarning($v, self::NOW + 604801));
        // Una racha caducada vuelve a empezar.
        $this->assertSame(1, KhipuAlertRules::countMismatch($v, self::NOW + 604801)['count']);
    }

    // --- Correo -------------------------------------------------------------

    public function testCorreoEnElIdiomaDeLaTienda()
    {
        $es = KhipuAlertRules::apiKeyRejectedMail(403, 'es');
        $this->assertSame('khipu_api_key_rejected', $es['template']);
        $this->assertSame('Khipu está deshabilitado en tu checkout', $es['subject']);
        $this->assertSame(array('{http_code}' => '403'), $es['vars']);
        $this->assertSame('Khipu is disabled in your checkout', KhipuAlertRules::apiKeyRejectedMail(403, 'en')['subject']);
        foreach (array('es', 'en') as $lang) {
            foreach (array('html', 'txt') as $ext) {
                $tpl = self::src('mails/' . $lang . '/khipu_api_key_rejected.' . $ext);
                $this->assertStringContainsString('{http_code}', $tpl, $lang . ' ' . $ext);
                $this->assertStringContainsString('API Key', $tpl);
            }
        }
    }

    // --- Código HTTP de la notificación ----------------------------------------------

    public function testLineaDeEstado()
    {
        $this->assertSame('HTTP/1.1 503 Service Unavailable', KhipuHttp::statusLine('HTTP/1.1', 503));
        $this->assertSame('HTTP/2 400 Bad Request', KhipuHttp::statusLine('HTTP/2', 400));
        $this->assertSame('HTTP/1.1 401 Unauthorized', KhipuHttp::statusLine('', 401));
        $this->assertSame('HTTP/1.1 418', KhipuHttp::statusLine("HTTP/1.1\r\nX: y", 418));
    }

    public function testLaNotificacionFijaElCodigoConLaLineaDeEstado()
    {
        foreach (array('KhipuPostBack.php', 'controllers/front/embedded.php') as $file) {
            $this->assertStringNotContainsString('http_response_code(', self::src($file), $file);
        }
        $postback = self::src('KhipuPostBack.php');
        $this->assertStringContainsString('KhipuHttp::sendStatus(400);', $postback);
        $this->assertStringContainsString('KhipuHttp::sendStatus($code);', $postback);
        $this->assertStringContainsString("header(self::statusLine(\$protocol, \$code), true, (int) \$code);", self::src('classes/KhipuHttp.php'));
    }

    // --- Observador de la API -----------------------------------------------

    public function testCadaRespuestaPasaPorElObservador()
    {
        $calls = array();
        KhipuApi::setObserver(function () use (&$calls) {
            $calls[] = func_get_args();
        });
        $api = new KhipuApi('k1', function () {
            return array('status' => 403, 'body' => '', 'error' => '');
        });
        $this->assertNull($api->getPaymentMethods('12345'));
        $api->createPayment(array('amount' => 1));
        $this->assertSame(array('k1', 'GET', '/merchants/12345/paymentMethods', 403, ''), $calls[0]);
        $this->assertSame(array('k1', 'POST', '/payments', 403, ''), $calls[1]);
    }

    public function testUnObservadorQueFallaNoRompeLaLlamada()
    {
        KhipuApi::setObserver(function () {
            throw new RuntimeException('falla');
        });
        $api = new KhipuApi('k1', function () {
            return array('status' => 200, 'body' => '{"paymentMethods":[]}', 'error' => '');
        });
        $this->assertSame(array(), $api->getPaymentMethods('1'));
    }

    // --- Cableado en el módulo ----------------------------------------------

    public function testElCheckoutNoOfreceKhipuConLaKeyRechazada()
    {
        $module = self::src('khipupayment.php');
        $hook = substr($module, strpos($module, 'public function hookPaymentOptions'));
        $gate = strpos($hook, 'if (KhipuAlerts::isApiKeyRejected()) {');
        $this->assertNotFalse($gate);
        $this->assertLessThan(strpos($hook, '$this->cancelExpiredOrders();'), $gate);
        $methods = substr($module, strpos($module, 'public function getAccountMethods'));
        $this->assertLessThan(strpos($methods, 'new KhipuApi('), strpos($methods, 'KhipuAlerts::isApiKeyRejected()'));
        $this->assertStringContainsString('KhipuAlerts::register();', $module);
        $this->assertStringContainsString('KhipuAlerts::register();', self::src('KhipuPostBack.php'));
    }

    public function testHooksDeLosAvisos()
    {
        $module = self::src('khipupayment.php');
        $this->assertStringContainsString("return array('displayAdminAfterHeader', 'displayDashboardTop', 'displayBackOfficeHeader', 'actionCronJob');", $module);
        $this->assertStringContainsString("|| !\$this->registerHook(self::alertHooks())", $module);
        $this->assertStringContainsString('foreach (KhipuPayment::alertHooks() as $hook)', self::src('upgrade/upgrade-4.5.3.php'));
        foreach (array('REJECTED', 'REJECTED_MAIL', 'SIGNATURE') as $key) {
            $this->assertStringContainsString('Configuration::deleteByName(KhipuAlerts::' . $key . ')', $module);
        }
        // La reprueba nunca va en el checkout.
        $checkout = substr($module, strpos($module, 'public function hookPaymentOptions'), 3000);
        $this->assertStringNotContainsString('recheckApiKey', $checkout);
    }

    public function testGuardarElPanelReintentaYBorraElAvisoDeLaLlave()
    {
        $module = self::src('khipupayment.php');
        $this->assertStringContainsString('KhipuAlerts::recheckApiKey(true);', $module);
        $this->assertStringContainsString('KhipuAlerts::recordSignatureMatch();', $module);
    }

    public function testSoloCuentanLasFirmasConFormaDeKhipu()
    {
        $postback = self::src('KhipuPostBack.php');
        $this->assertStringContainsString("if ('' !== (string)\$secret && KhipuAlertRules::isWellFormedSignature(\$signature, time())\n", $postback);
        $this->assertLessThan(
            strpos($postback, "exit('Invalid signature');"),
            strpos($postback, 'KhipuAlerts::recordSignatureMismatch();')
        );
        // Firma inválida → 401.
        $this->assertStringContainsString("KhipuHttp::sendStatus(401);\n            exit('Invalid signature');", $postback);
    }

    // --- Una firma que no calza cuenta solo si es de un pago real ------------

    public function testElCuerpoTieneQueNombrarUnPedidoYUnPago()
    {
        $this->assertSame(
            array('reference' => 'ABCDEFGHI', 'payment_id' => 'abc123def456'),
            KhipuAlertRules::notifiedPayment('{"transaction_id":"ABCDEFGHI","payment_id":"abc123def456","amount":"1"}')
        );
        foreach (array(
            '', 'no es json', '[]', '{"transaction_id":"ABCDEFGHI"}', '{"payment_id":"abc"}',
            '{"transaction_id":["A"],"payment_id":"abc"}', '{"transaction_id":"A","payment_id":123}',
            '{"transaction_id":"A B","payment_id":"abc"}', '{"transaction_id":"A","payment_id":"a/b"}',
            '{"transaction_id":"","payment_id":"abc"}',
        ) as $body) {
            $this->assertNull(KhipuAlertRules::notifiedPayment($body), $body);
        }
        $this->assertNull(KhipuAlertRules::notifiedPayment(null));
    }

    public function testElPagoTieneQueSerElGuardadoEnElPedido()
    {
        $this->assertTrue(KhipuAlertRules::isStoredPaymentId('abc123', 'abc123'));
        $this->assertFalse(KhipuAlertRules::isStoredPaymentId('abc123', 'abc124'));
        // Un pedido sin pago guardado no cuenta.
        $this->assertFalse(KhipuAlertRules::isStoredPaymentId('abc123', null));
        $this->assertFalse(KhipuAlertRules::isStoredPaymentId('', ''));
    }

    public function testLaFirmaQueNoCalzaSeCuentaSoloTrasConfirmarElPago()
    {
        $postback = self::src('KhipuPostBack.php');
        $branch = substr($postback, strpos($postback, 'if (!$this->verifySignature('), 900);
        // Orden: forma de la cabecera, límite de una por minuto, pago real, y recién ahí se cuenta.
        $wellFormed = strpos($branch, 'KhipuAlertRules::isWellFormedSignature(');
        $canCount = strpos($branch, 'KhipuAlerts::canCountSignatureMismatch()');
        $real = strpos($branch, '$this->isNotificationOfPaidPayment($raw_post)');
        $record = strpos($branch, 'KhipuAlerts::recordSignatureMismatch();');
        $this->assertNotFalse($wellFormed);
        $this->assertLessThan($canCount, $wellFormed);
        $this->assertLessThan($real, $canCount);
        $this->assertLessThan($record, $real);

        $check = substr($postback, strpos($postback, 'private function isNotificationOfPaidPayment('), 1400);
        $this->assertStringContainsString("'khipupayment' !== (string)\$orders[0]->module", $check);
        $this->assertStringContainsString('KhipuAlertRules::isStoredPaymentId($notified[\'payment_id\'], $stored)', $check);
        $this->assertStringContainsString('KhipuEmbeddedRules::isPaidPaymentOf(', $check);
        // No escribe nada en el pedido.
        $this->assertStringNotContainsString('setCurrentState', $check);
        $this->assertStringNotContainsString('->update(', $check);
    }

    public function testElLimiteDeUnaPorMinutoSeMiraAntesDeConsultar()
    {
        $alerts = self::src('classes/KhipuAlerts.php');
        $this->assertStringContainsString('public static function canCountSignatureMismatch()', $alerts);
        $this->assertNull(KhipuAlertRules::countMismatch(array('count' => 1, 'ts' => self::NOW - 30), self::NOW));
        $this->assertNotNull(KhipuAlertRules::countMismatch(array('count' => 1, 'ts' => self::NOW - 60), self::NOW));
    }

    // --- Un rechazo aislado de la API key no marca ---------------------------

    public function testUnRechazoSeConfirmaSalvoQueEsasCredencialesYaEstenMarcadas()
    {
        $fp = KhipuAlertRules::fingerprint('1', 'k');
        $this->assertTrue(KhipuAlertRules::needsConfirmation(null, $fp));
        $this->assertTrue(KhipuAlertRules::needsConfirmation(array('fp' => 'otra'), $fp));
        list($mark) = KhipuAlertRules::mark(null, 403, 'GET /x', $fp, self::NOW);
        $this->assertFalse(KhipuAlertRules::needsConfirmation($mark, $fp));
    }

    public function testSoloSeMarcaSiLaConfirmacionTambienEsUnRechazo()
    {
        $alerts = self::src('classes/KhipuAlerts.php');
        $observer = substr($alerts, strpos($alerts, 'public static function onApiResponse('), 1900);
        $confirm = strpos($observer, 'KhipuAlertRules::needsConfirmation($stored, self::currentFingerprint()) && !self::confirmRejection($configured)');
        $this->assertNotFalse($confirm);
        $this->assertLessThan(strpos($observer, 'self::markApiKeyRejected('), $confirm);
        // La respuesta de la confirmación solo se anota: no marca ni limpia por su cuenta.
        $this->assertStringContainsString("if (self::\$confirming) {\n            self::\$confirmed = \$rejected;\n\n            return;", $observer);
        $this->assertStringContainsString('$api->lookupPaymentMethods(Configuration::get(\'KHIPU_MERCHANTID\'));', substr($alerts, strpos($alerts, 'private static function confirmRejection(')));
    }

    public function testUnaPruebaSinRespuestaDeKhipuSeRepiteALos5Minutos()
    {
        $fp = KhipuAlertRules::fingerprint('1', 'k');
        list($mark) = KhipuAlertRules::mark(null, 403, 'GET /x', $fp, self::NOW);
        $postponed = KhipuAlertRules::postponeRecheck($mark, self::NOW + 300);
        $this->assertSame(self::NOW + 300 + 3600, $postponed['recheck_at']);
        $soon = KhipuAlertRules::retrySoon($postponed, self::NOW + 310);
        $this->assertSame(self::NOW + 310 + 300, $soon['recheck_at']);
        $this->assertSame($mark['ts'], $soon['ts']);

        $alerts = self::src('classes/KhipuAlerts.php');
        $recheck = substr($alerts, strpos($alerts, 'public static function recheckApiKey('));
        $this->assertStringContainsString('if (true !== self::$lastRejected) {', $recheck);
        $this->assertStringContainsString('KhipuAlertRules::retrySoon($still, time())', $recheck);
    }

    // --- Avisos por credenciales (multitienda) -------------------------------

    public function testCadaJuegoDeCredencialesTieneSuMarca()
    {
        $a = KhipuAlertRules::fingerprint('1', 'key-a');
        $b = KhipuAlertRules::fingerprint('2', 'key-b');
        list($markA) = KhipuAlertRules::mark(null, 403, 'GET /x', $a, self::NOW);
        $map = KhipuAlertRules::withRejection(array(), $a, $markA, self::NOW);

        // La tienda B no ve la marca de A ni la borra al leer.
        $this->assertNull(KhipuAlertRules::activeRejection($map, $b));
        $this->assertSame($markA, KhipuAlertRules::activeRejection($map, $a));
        $this->assertTrue(KhipuAlertRules::needsConfirmation($map, $b));
        $this->assertFalse(KhipuAlertRules::needsConfirmation($map, $a));

        // B se marca y después se limpia: la de A sigue.
        list($markB) = KhipuAlertRules::mark(null, 403, 'GET /x', $b, self::NOW + 10);
        $both = KhipuAlertRules::withRejection($map, $b, $markB, self::NOW + 10);
        $this->assertCount(2, $both);
        $onlyA = KhipuAlertRules::withRejection($both, $b, null, self::NOW + 20);
        $this->assertSame(array($a => $markA), $onlyA);
        $this->assertSame(array(), KhipuAlertRules::withRejection($onlyA, $a, null, self::NOW + 30));

        // Pasa por JSON sin perder nada.
        $this->assertSame($markA, KhipuAlertRules::activeRejection(KhipuAlertRules::decode(json_encode($both)), $a));
        // Una marca suelta también se entiende.
        $this->assertSame($markA, KhipuAlertRules::activeRejection($markA, $a));
    }

    public function testLasMarcasViejasSeSueltan()
    {
        $map = array();
        for ($i = 0; $i < 25; ++$i) {
            $fp = KhipuAlertRules::fingerprint((string) $i, 'k');
            list($mark) = KhipuAlertRules::mark(null, 403, 'GET /x', $fp, self::NOW + $i);
            $map = KhipuAlertRules::withRejection($map, $fp, $mark, self::NOW + $i);
        }
        $this->assertCount(KhipuAlertRules::MAX_ENTRIES, $map);
        $this->assertArrayHasKey(KhipuAlertRules::fingerprint('24', 'k'), $map);
        $this->assertArrayNotHasKey(KhipuAlertRules::fingerprint('0', 'k'), $map);
        // Sin renovarse en más de 30 días, fuera.
        $this->assertSame(array(), KhipuAlertRules::withRejection($map, 'x', null, self::NOW + 25 + KhipuAlertRules::ENTRY_TTL + 1));
    }

    public function testLaCuentaDeFirmasEsPorCobradorYLlave()
    {
        $a = KhipuAlertRules::secretFingerprint('1', 'llave-a');
        $b = KhipuAlertRules::secretFingerprint('2', 'llave-b');
        $this->assertSame(16, strlen($a));
        $this->assertStringNotContainsString('llave-a', $a);
        $this->assertNotSame($a, $b);
        $this->assertNotSame($a, KhipuAlertRules::secretFingerprint('1', 'otra'));
        // No es la huella de la API key.
        $this->assertNotSame($a, KhipuAlertRules::fingerprint('1', 'llave-a'));

        $map = KhipuAlertRules::withSignatureEntry(null, $a, array('count' => 3, 'ts' => self::NOW), self::NOW);
        $this->assertNull(KhipuAlertRules::signatureEntry($map, $b));
        $this->assertNotNull(KhipuAlertRules::signatureWarning(KhipuAlertRules::signatureEntry($map, $a), self::NOW));
        // Una firma válida en la tienda B no borra la racha de A.
        $afterB = KhipuAlertRules::withSignatureEntry($map, $b, null, self::NOW + 5);
        $this->assertSame(3, KhipuAlertRules::signatureEntry($afterB, $a)['count']);
        $this->assertSame(array(), KhipuAlertRules::withSignatureEntry($afterB, $a, null, self::NOW + 6));
        // Un valor con otra forma se descarta.
        $this->assertSame(array(), KhipuAlertRules::withSignatureEntry(array('count' => 2, 'ts' => self::NOW), $a, null, self::NOW));
    }

    public function testElTurnoDelCorreoEsPorHuellaYValeConMasDeUnaFila()
    {
        $alerts = self::src('classes/KhipuAlerts.php');
        $claim = substr($alerts, strpos($alerts, 'private static function claimMail('), 1100);
        $this->assertStringContainsString('CONCAT(IFNULL(`value`, \\\'\\\'), \\\',\' . pSQL($fp)', $claim);
        $this->assertStringContainsString('return (int) $db->Affected_Rows() > 0;', $claim);
        // Leer la marca ya no borra nada.
        $read = substr($alerts, strpos($alerts, 'public static function apiKeyRejection('), 400);
        $this->assertStringNotContainsString('clearApiKeyRejection', $read);
    }

    // --- Notificación: errores y cabecera -------------------------------------

    public function testUnErrorAlRegistrarElPagoResponde500()
    {
        $postback = self::src('KhipuPostBack.php');
        $call = substr($postback, strpos($postback, 'list($code, $body) = $this->processNotification('), 700);
        $this->assertStringContainsString('} catch (Throwable $e) {', $call);
        $this->assertStringContainsString('$this->processingFailed($idOrder, $e);', $call);
        $this->assertStringContainsString('} finally {', $call);
        $failed = substr($postback, strpos($postback, 'private function processingFailed('), 700);
        // El código se fija antes del log.
        $this->assertLessThan(strpos($failed, 'PrestaShopLogger::addLog('), strpos($failed, 'KhipuHttp::sendStatus(500);'));
        $this->assertStringContainsString("return array(500, 'Could not record payment');", $failed);
    }

    public function testLaCabeceraSeLeeIgualParaVerificarYParaContar()
    {
        $postback = self::src('KhipuPostBack.php');
        $verify = substr($postback, strpos($postback, 'private function verifySignature('));
        $this->assertStringContainsString('KhipuAlertRules::signatureParts($signature)', $verify);
        $this->assertStringNotContainsString("explode(',', (string)\$signature, 2)", $verify);
        $this->assertSame(array('t' => '123', 's' => 'abc='), KhipuAlertRules::signatureParts('t=123, s=abc=,v=1'));
    }
}
