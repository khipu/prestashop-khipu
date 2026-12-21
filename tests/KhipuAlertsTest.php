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

    /** El texto de un método, desde su firma hasta la del siguiente. */
    private static function method($source, $name)
    {
        $start = strpos($source, 'function ' . $name . '(');
        self::assertNotFalse($start, $name);
        $next = strpos($source, "\n    /**", $start);

        return false === $next ? substr($source, $start) : substr($source, $start, $next - $start);
    }

    // --- Qué es un rechazo de la API key ------------------------------------

    public function testRechazoEs403VacioO401()
    {
        $this->assertTrue(KhipuAlertRules::isRejection(403, ''));
        $this->assertTrue(KhipuAlertRules::isRejection(403, "  \n"));
        $this->assertTrue(KhipuAlertRules::isRejection('403', null));
        // 403 con el texto «Forbidden» a secas.
        $this->assertTrue(KhipuAlertRules::isRejection(403, 'Forbidden'));
        $this->assertTrue(KhipuAlertRules::isRejection(403, " forbidden\n"));
        $this->assertTrue(KhipuAlertRules::isRejection(403, 'FORBIDDEN'));
        $this->assertTrue(KhipuAlertRules::isRejection(401, ''));
        $this->assertTrue(KhipuAlertRules::isRejection(401, '{"message":"x"}'));
    }

    public function testNoSonRechazo()
    {
        // Otro 403 con cuerpo no es un rechazo de la API key.
        $this->assertFalse(KhipuAlertRules::isRejection(403, 'Forbidden by policy'));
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

    public function testLaKeySePruebaCada5MinutosLaPrimeraHoraYDespuesCadaHora()
    {
        list($mark) = KhipuAlertRules::mark(null, 403, 'a', 'fp1', self::NOW);
        $this->assertFalse(KhipuAlertRules::recheckDue($mark, self::NOW + 299));
        $this->assertTrue(KhipuAlertRules::recheckDue($mark, self::NOW + 300));
        // Dentro de la primera hora del rechazo: la siguiente, en 5 minutos.
        $soon = KhipuAlertRules::postponeRecheck($mark, self::NOW + 300);
        $this->assertSame(self::NOW + 600, $soon['recheck_at']);
        $last = KhipuAlertRules::postponeRecheck($mark, self::NOW + 3599);
        $this->assertSame(self::NOW + 3599 + 300, $last['recheck_at']);
        // Pasada la primera hora: cada hora.
        $later = KhipuAlertRules::postponeRecheck($mark, self::NOW + 3600);
        $this->assertSame(self::NOW + 7200, $later['recheck_at']);
        $this->assertFalse(KhipuAlertRules::recheckDue($later, self::NOW + 7199));
        $this->assertTrue(KhipuAlertRules::recheckDue($later, self::NOW + 7200));
        // Una marca sin fecha de inicio: cada hora.
        $noTs = KhipuAlertRules::postponeRecheck(array('fp' => 'fp1'), self::NOW);
        $this->assertSame(self::NOW + 3600, $noTs['recheck_at']);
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
        // Orden: forma de la cabecera, pago real, y recién ahí se cuenta.
        $wellFormed = strpos($branch, 'KhipuAlertRules::isWellFormedSignature(');
        $real = strpos($branch, '$this->isNotificationOfPaidPayment($raw_post)');
        $record = strpos($branch, 'KhipuAlerts::recordSignatureMismatch();');
        $this->assertNotFalse($wellFormed);
        $this->assertLessThan($real, $wellFormed);
        $this->assertLessThan($record, $real);

        $check = self::method($postback, 'isNotificationOfPaidPayment');
        $this->assertStringContainsString("'khipupayment' !== (string)\$orders[0]->module", $check);
        $this->assertStringContainsString('KhipuAlertRules::isStoredPaymentId($notified[\'payment_id\'], $stored)', $check);
        $this->assertStringContainsString('KhipuEmbeddedRules::isPaidPaymentOf(', $check);
        // No escribe nada en el pedido.
        $this->assertStringNotContainsString('setCurrentState', $check);
        $this->assertStringNotContainsString('->update(', $check);
    }

    public function testLaConsultaAKhipuVaAlFinalYConTurno()
    {
        $check = self::method(self::src('KhipuPostBack.php'), 'isNotificationOfPaidPayment');
        // Primero lo que se resuelve en la tienda; el turno se toma justo
        // antes de la única llamada a la API.
        $order = array(
            'KhipuAlertRules::notifiedPayment($raw_post)',
            '$this->ordersOfThisShop($notified[\'reference\'])',
            'KhipuAlertRules::isStoredPaymentId(',
            '$this->hasPaidState($orders[0])',
            'if (!KhipuAlerts::claimSignatureLookup()) {',
            'new KhipuApi(',
            '$api->getPayment(',
        );
        $last = -1;
        foreach ($order as $step) {
            $at = strpos($check, $step);
            $this->assertNotFalse($at, $step);
            $this->assertGreaterThan($last, $at, $step);
            $last = $at;
        }
        $this->assertSame(1, substr_count($check, 'new KhipuApi('));
        $this->assertSame(1, substr_count($check, '$api->'));
        // Ninguna otra parte de la rama de firma inválida llama a la API.
        $postback = self::src('KhipuPostBack.php');
        $branch = substr($postback, strpos($postback, 'if (!$this->verifySignature('), 700);
        $this->assertStringNotContainsString('KhipuApi', $branch);
    }

    public function testElTurnoSeGuardaAntesDeConsultarYLoTomaUnSoloRequest()
    {
        $claim = self::method(self::src('classes/KhipuAlerts.php'), 'claimSignatureLookup');
        // La hora se escribe con un UPDATE condicionado y decide Affected_Rows().
        $this->assertStringContainsString("'UPDATE ' . \$table . ' SET `value` = \\'' . (int) \$now", $claim);
        $this->assertStringContainsString("\$where . ' AND ' . KhipuAlertRules::lookupTurnSql(\$now)", $claim);
        $this->assertStringContainsString('return (int) $db->Affected_Rows() > 0;', $claim);
        // No llama a la API ni pasa por la caché de Configuration.
        $this->assertStringNotContainsString('KhipuApi', $claim);
        $this->assertStringNotContainsString('Configuration::', $claim);
        // Un turno por tienda en multitienda.
        $this->assertStringContainsString("'`id_shop` = ' . (int) \$shop->id", $claim);
        // La clave se borra al desinstalar.
        $this->assertStringContainsString('self::SIGNATURE, self::SIGNATURE_LOOKUP);', self::method(self::src('classes/KhipuAlerts.php'), 'configKeys'));
    }

    public function testElTurnoEsUnoPorMinuto()
    {
        $sql = KhipuAlertRules::lookupTurnSql(self::NOW);
        $this->assertSame(
            "(CAST(IFNULL(`value`, '0') AS UNSIGNED) <= " . (self::NOW - 60)
            . " OR CAST(IFNULL(`value`, '0') AS UNSIGNED) > " . self::NOW . ')',
            $sql
        );
        // La misma condición, evaluada: quién tendría el turno según la hora guardada.
        $turn = function ($stored) {
            return (int) $stored <= self::NOW - KhipuAlertRules::SIGNATURE_MIN_INTERVAL || (int) $stored > self::NOW;
        };
        $this->assertTrue($turn(0));
        $this->assertTrue($turn(self::NOW - 60));
        $this->assertFalse($turn(self::NOW - 59));
        $this->assertFalse($turn(self::NOW));
        $this->assertTrue($turn(self::NOW + 10));
        // Una firma que sí se cuenta sigue el mismo intervalo.
        $this->assertNull(KhipuAlertRules::countMismatch(array('count' => 1, 'ts' => self::NOW - 30), self::NOW));
        $this->assertNotNull(KhipuAlertRules::countMismatch(array('count' => 1, 'ts' => self::NOW - 60), self::NOW));
    }

    public function testSoloCuentaUnPagoQueSigueSinRegistrar()
    {
        $check = self::method(self::src('KhipuPostBack.php'), 'isNotificationOfPaidPayment');
        $this->assertSame(1, preg_match('/if \(\$this->hasPaidState\(\$orders\[0\]\)\) \{\s+return false;/', $check));
    }

    // --- Cada tienda, con sus pedidos ----------------------------------------

    public function testElPedidoTieneQueSerDeLaTienda()
    {
        $this->assertTrue(KhipuEmbeddedRules::isOrderOfShop(2, 2));
        $this->assertTrue(KhipuEmbeddedRules::isOrderOfShop('2', 2));
        $this->assertFalse(KhipuEmbeddedRules::isOrderOfShop(1, 2));
        $this->assertFalse(KhipuEmbeddedRules::isOrderOfShop(2, 1));
        $this->assertFalse(KhipuEmbeddedRules::isOrderOfShop(0, 0));
        $this->assertFalse(KhipuEmbeddedRules::isOrderOfShop(null, 1));
        $this->assertFalse(KhipuEmbeddedRules::isOrderOfShop(1, null));
    }

    public function testLaNotificacionSoloVeLosPedidosDeSuTienda()
    {
        $postback = self::src('KhipuPostBack.php');
        // La notificación no busca pedidos por referencia de otra forma.
        $this->assertSame(1, substr_count($postback, 'Order::getByReference($'));
        $own = self::method($postback, 'ordersOfThisShop');
        $this->assertStringContainsString('Order::getByReference($reference)', $own);
        $this->assertStringContainsString('(int)Context::getContext()->shop->id', $own);
        $this->assertStringContainsString('KhipuEmbeddedRules::isOrderOfShop($order->id_shop, $idShop)', $own);

        $handle = self::method($postback, 'handlePOST');
        $find = strpos($handle, '$orders = $this->ordersOfThisShop($reference);');
        $none = strpos($handle, "exit('No order for reference ' . \$reference);");
        $lock = strpos($handle, 'GET_LOCK');
        $this->assertNotFalse($find);
        $this->assertGreaterThan($find, $none);
        $this->assertGreaterThan($none, $lock);
        // El controlador de PrestaShop 9 entra por el mismo código.
        $this->assertStringContainsString('$notify = new KhipuPostback();', self::src('controllers/front/notify.php'));
    }

    public function testElRetornoLaCancelacionYElEmbebidoSoloTocanPedidosDeLaTiendaVisitada()
    {
        $controller = self::src('classes/KhipuCheckoutController.php');
        $belongs = self::method($controller, 'belongsToVisitor');
        $this->assertStringContainsString('(int)$customer->id === (int)$order->id_customer', $belongs);
        $this->assertStringContainsString('KhipuEmbeddedRules::isOrderOfShop($order->id_shop, $context->shop->id)', $belongs);

        // Cada camino del navegador que busca un pedido por referencia pasa por ahí
        // antes de consultar a Khipu o de tocar el pedido.
        $validate = self::src('controllers/front/validate.php');
        $this->assertSame(2, substr_count($validate, 'KhipuCheckoutController::belongsToVisitor('));
        $this->assertLessThan(strpos($validate, 'cancelOpenOrderOutcome('), strpos($validate, 'KhipuCheckoutController::belongsToVisitor($order, $this->context)'));
        $this->assertLessThan(strpos($validate, '$this->redirectToConfirmation($orders[0], $customer, $cart_id);'), strpos($validate, 'KhipuCheckoutController::belongsToVisitor($orders[0], $this->context)'));
        $embedded = self::src('controllers/front/embedded.php');
        $this->assertLessThan(strpos($embedded, 'new KhipuApi('), strpos($embedded, 'KhipuCheckoutController::belongsToVisitor($order, $this->context)'));
        $resume = self::method($controller, 'resumeEmbedded');
        $this->assertLessThan(strpos($resume, 'new KhipuApi('), strpos($resume, 'self::belongsToVisitor($orders[0], $this->context)'));
        // La búsqueda de pedidos vencidos ya filtra por tienda.
        $this->assertStringContainsString("AND o.`id_shop` = ' . (int)Context::getContext()->shop->id", self::src('khipupayment.php'));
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
        $postponed = KhipuAlertRules::postponeRecheck($mark, self::NOW + 4000);
        $this->assertSame(self::NOW + 4000 + 3600, $postponed['recheck_at']);
        $soon = KhipuAlertRules::retrySoon($postponed, self::NOW + 4010);
        $this->assertSame(self::NOW + 4010 + 300, $soon['recheck_at']);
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
