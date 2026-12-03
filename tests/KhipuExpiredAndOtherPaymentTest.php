<?php

use PHPUnit\Framework\TestCase;

/**
 * F2: retomar un pedido cuyo pago venció. G4: notificación de un pago que no
 * es el guardado en el pedido. Reglas puras y su cableado (el controlador y
 * la notificación dependen de PrestaShop y se leen como texto).
 */
class KhipuExpiredAndOtherPaymentTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(dirname(__FILE__) . '/../' . $path);
        $this->assertNotFalse($source, $path);

        return $source;
    }

    // --- F2: vencimiento con la hora del servidor --------------------------------

    public function testUnPagoPendienteConExpiresDatePasadoEstaVencido()
    {
        $now = strtotime('2026-12-02T12:00:00Z');
        $payment = array('status' => 'pending', 'expires_date' => '2026-12-02T11:59:59.000Z');

        $this->assertTrue(KhipuEmbeddedRules::isExpiredPending($payment, $now));
        // Justo en la hora de vencimiento ya no se puede pagar.
        $payment['expires_date'] = '2026-12-02T12:00:00Z';
        $this->assertTrue(KhipuEmbeddedRules::isExpiredPending($payment, $now));
    }

    public function testUnPagoQueVenceDespuesNoEstaVencido()
    {
        $now = strtotime('2026-12-02T12:00:00Z');

        $this->assertFalse(KhipuEmbeddedRules::isExpiredPending(
            array('status' => 'pending', 'expires_date' => '2026-12-02T12:00:01.000Z'), $now));
    }

    public function testLaZonaHorariaDeKhipuSeRespeta()
    {
        $now = strtotime('2026-12-02T12:00:00Z');
        // 08:30-03:00 = 11:30Z: vencido. 09:30-03:00 = 12:30Z: vigente.
        $this->assertTrue(KhipuEmbeddedRules::isExpiredPending(
            array('status' => 'pending', 'expires_date' => '2026-12-02T08:30:00-03:00'), $now));
        $this->assertFalse(KhipuEmbeddedRules::isExpiredPending(
            array('status' => 'pending', 'expires_date' => '2026-12-02T09:30:00-0300'), $now));
    }

    public function testUnExpiresDateIlegibleNoCuentaComoVencido()
    {
        $now = strtotime('2026-12-02T12:00:00Z');
        $bad = array(null, '', 'now', 'yesterday', '2026-12-02', '2026-12-02 11:00:00', '2026-12-02T11:00:00',
            '2026-13-01T00:00:00Z', '2026-02-30T00:00:00Z', '2026-12-02T24:00:00Z', '2026-12-02T11:00:00+25:00',
            1733140000, array('2026-12-01T00:00:00Z'), '2026-12-01T00:00:00Z junk');

        foreach ($bad as $value) {
            $this->assertFalse(
                KhipuEmbeddedRules::isExpiredPending(array('status' => 'pending', 'expires_date' => $value), $now),
                var_export($value, true)
            );
        }
        $this->assertFalse(KhipuEmbeddedRules::isExpiredPending(array('status' => 'pending'), $now));
    }

    public function testSoloUnPagoPendienteCuentaComoVencido()
    {
        $now = strtotime('2026-12-02T12:00:00Z');

        foreach (array('verifying', 'done', 'deleted', '', null, 400) as $status) {
            $this->assertFalse(KhipuEmbeddedRules::isExpiredPending(
                array('status' => $status, 'expires_date' => '2026-12-01T00:00:00Z'), $now), var_export($status, true));
        }
        $this->assertFalse(KhipuEmbeddedRules::isExpiredPending(null, $now));
    }

    public function testRetomarUnPagoVencidoLoBorraCancelaYVuelveAlCheckout()
    {
        $source = $this->source('classes/KhipuCheckoutController.php');

        // Con la hora del servidor, después de comprobar que el pago es del pedido y sigue pendiente.
        $this->assertStringContainsString('KhipuEmbeddedRules::isExpiredPending($payment, time())', $source);
        $this->assertLessThan(
            strpos($source, 'KhipuEmbeddedRules::isExpiredPending($payment, time())'),
            strpos($source, 'KhipuEmbeddedRules::canCancel($order->reference, true, $payment)')
        );
        $this->assertLessThan(
            strpos($source, '$this->displayEmbedded(' . "\n" . '            $order,'),
            strpos($source, 'KhipuEmbeddedRules::isExpiredPending($payment, time())')
        );

        $restart = substr($source, strpos($source, 'private function restartExpiredPayment'));
        $restart = substr($restart, 0, strpos($restart, 'public function initContent'));
        // Borra con la regla de siempre (DELETE y, si Khipu no deja, GET: pagado o en verificación no se toca).
        $this->assertStringContainsString('$this->module->cancelOpenOrderOutcome($order)', $restart);
        $this->assertStringContainsString('KhipuEmbeddedRules::ORDER_CANCELED !== $outcome', $restart);
        $this->assertStringContainsString('KhipuEmbeddedRules::expiredPaymentNote(', $restart);
        $this->assertStringContainsString('$this->module->restoreCartOf($order)', $restart);
        $this->assertStringContainsString('$this->redirectWithNotifications($checkout)', $restart);
        $this->assertStringContainsString('Khipu venció', $restart);
    }

    // --- G4: notificación de otro pago --------------------------------------------

    public function testLaNotificacionDelPagoGuardadoSigueElCaminoNormal()
    {
        $this->assertTrue(KhipuEmbeddedRules::isStoredPayment('abc', 'abc'));
        // Pedidos sin pago guardado (anteriores): no hay con qué comparar.
        $this->assertTrue(KhipuEmbeddedRules::isStoredPayment('abc', null));
        $this->assertFalse(KhipuEmbeddedRules::isStoredPayment('otro', 'abc'));
    }

    private function donePayment(array $override = array())
    {
        return array_merge(array(
            'payment_id' => 'otro',
            'transaction_id' => 'ABCDEF',
            'status' => 'done',
            'amount' => '600.00',
            'currency' => 'PEN',
        ), $override);
    }

    public function testOtroPagoSeAceptaSoloSiKhipuConfirmaTodo()
    {
        $this->assertSame('paid', KhipuEmbeddedRules::otherPaymentVerdict(200, $this->donePayment(), 'ABCDEF', 600.0, 'PEN', 2));
        // Monto numérico y redondeo a la precisión de la moneda.
        $this->assertSame('paid', KhipuEmbeddedRules::otherPaymentVerdict(200, $this->donePayment(array('amount' => 600)), 'ABCDEF', 600.0, 'PEN', 2));
        $this->assertSame('paid', KhipuEmbeddedRules::otherPaymentVerdict(200,
            $this->donePayment(array('amount' => 11901, 'currency' => 'CLP')), 'ABCDEF', 11901.0, 'CLP', 0));
    }

    public function testOtroPagoQueNoEsDeLaCuentaSeRechaza()
    {
        // Khipu responde 400 a un pago de otra cuenta o inexistente: solo ese código dice algo del pago.
        $this->assertSame('reject', KhipuEmbeddedRules::otherPaymentVerdict(400, $this->donePayment(), 'ABCDEF', 600.0, 'PEN', 2));
        $this->assertSame('reject', KhipuEmbeddedRules::otherPaymentVerdict(200, null, 'ABCDEF', 600.0, 'PEN', 2));
    }

    public function testOtroPagoSinRespuestaUtilDeKhipuSePideReintentoSinTocarNada()
    {
        // 403 es la llave, 404/429/3xx no dicen nada del pago, 5xx o sin respuesta: reintento.
        foreach (array(0, 301, 401, 403, 404, 408, 429, 500, 502, 503) as $status) {
            $this->assertSame('retry', KhipuEmbeddedRules::otherPaymentVerdict($status, array(), 'ABCDEF', 600.0, 'PEN', 2), (string) $status);
        }
    }

    public function testOtroPagoConCualquierDiferenciaSeRechaza()
    {
        $cases = array(
            'otra referencia' => array('transaction_id' => 'OTRO'),
            'sin referencia' => array('transaction_id' => null),
            'pendiente' => array('status' => 'pending'),
            'verificando' => array('status' => 'verifying'),
            'borrado' => array('status' => 'deleted'),
            'otro monto' => array('amount' => '599.99'),
            'monto raro' => array('amount' => 'seiscientos'),
            'otra moneda' => array('currency' => 'CLP'),
            'sin moneda' => array('currency' => null),
        );

        foreach ($cases as $label => $override) {
            $this->assertSame('reject', KhipuEmbeddedRules::otherPaymentVerdict(200, $this->donePayment($override), 'ABCDEF', 600.0, 'PEN', 2), $label);
        }
        $this->assertSame('reject', KhipuEmbeddedRules::otherPaymentVerdict(200, $this->donePayment(), '', 600.0, 'PEN', 2));
    }

    public function testLaNotaDiceConQueCobroSePago()
    {
        $note = KhipuEmbeddedRules::paidWithOtherPaymentNote('otro', 'guardado');
        $this->assertStringContainsString('cobro anterior de Khipu (otro)', $note);
        $this->assertStringContainsString('guardado (guardado)', $note);

        $twice = KhipuEmbeddedRules::paidWithOtherPaymentNote('otro', 'guardado', true);
        $this->assertStringContainsString('pagó dos veces', $twice);
    }

    public function testLaNotificacionComparaElPagoConElGuardado()
    {
        $source = $this->source('KhipuPostBack.php');

        $this->assertStringContainsString('$module->rememberedPaymentId($order)', $source);
        $this->assertStringContainsString('KhipuEmbeddedRules::isStoredPayment($paymentId, $storedPaymentId)', $source);
        // El otro pago se consulta con el código HTTP (lookupPayment), no con getPayment.
        $this->assertStringContainsString('$found = $api->lookupPayment($paymentId);', $source);
        $this->assertStringContainsString('KhipuEmbeddedRules::otherPaymentVerdict(', $source);
        // El rechazo se registra y responde antes de tocar el pedido.
        $reject = strpos($source, "if ('reject' === \$verdict) {\n                PrestaShopLogger::addLog(");
        $this->assertNotFalse($reject);
        $this->assertLessThan(strpos($source, "setCurrentState((int)Configuration::get('PS_OS_PAYMENT'))"), $reject);
        $this->assertStringContainsString('KhipuEmbeddedRules::paidWithOtherPaymentNote($paymentId, $storedPaymentId, $wasPaid)', $source);
        $this->assertStringContainsString('public function addPrivateNote(', $this->source('khipupayment.php'));
    }

    // --- pedido cancelado que recibe un pago confirmado -----------------------------

    public function testLaNotaDelPedidoCanceladoExplicaElPago()
    {
        $this->assertSame(
            'Khipu informó que el cobro abc123 se pagó (600.00 PEN), pero este pedido ya estaba cancelado. No se facturó,'
                . ' no cambió de estado y el stock no se tocó. Revisa el caso: entrega lo pagado con un pedido nuevo o'
                . ' devuelve el dinero al comprador.',
            KhipuEmbeddedRules::canceledOrderPaidNote('abc123', '600', 'PEN', 2)
        );
        $this->assertStringContainsString('(11901 CLP)', KhipuEmbeddedRules::canceledOrderPaidNote('x', 11901.0, 'CLP', 0));
        // El mismo pago da siempre la misma nota: así se detecta la repetida.
        $this->assertSame(
            KhipuEmbeddedRules::canceledOrderPaidNote('x', '10.0000', 'PEN', 2),
            KhipuEmbeddedRules::canceledOrderPaidNote('x', 10, 'PEN', 2)
        );
    }

    public function testUnPedidoCanceladoNoSeMarcaPagado()
    {
        $source = $this->source('KhipuPostBack.php');

        $canceled = strpos($source, "(int)\$order->current_state === (int)Configuration::get('PS_OS_CANCELED')");
        $this->assertNotFalse($canceled);
        // Después de confirmar el pago con Khipu y antes de cambiar el estado.
        $this->assertLessThan($canceled, strpos($source, "if ('ignore' === \$verdict) {"));
        $this->assertLessThan(strpos($source, "setCurrentState((int)Configuration::get('PS_OS_PAYMENT'))"), $canceled);
        // Un pago ya registrado (cancelado después de pagado) sigue el camino de siempre.
        $this->assertStringContainsString("&& !\$this->hasPaymentRow(\$order, \$paymentId)) {\n                return \$this->keepCanceledOrder(", $source);

        $keep = substr($source, strpos($source, 'private function keepCanceledOrder'));
        $keep = substr($keep, 0, strpos($keep, 'private function hasNote'));
        $this->assertStringContainsString('KhipuEmbeddedRules::canceledOrderPaidNote(', $keep);
        $this->assertStringContainsString('if ($this->hasNote($order, $note)) {', $keep);
        $this->assertStringContainsString("return array(200, 'Order already canceled, payment noted');", $keep);
        $this->assertStringNotContainsString('setCurrentState', $keep);
        $this->assertStringNotContainsString('addOrderPayment', $keep);
        // El log no lleva datos del comprador.
        $this->assertStringNotContainsString('getCustomer', $keep);
        $this->assertStringNotContainsString('email', $keep);
    }

    // --- el último cobro guardado se borra tras pagar con otro --------------------------

    public function testElCobroGuardadoSoloSeBorraSiSiguePendienteYEsDelPedido()
    {
        $pending = array('payment_id' => 'p1', 'transaction_id' => 'ABCDEF', 'status' => 'pending');

        $this->assertSame('delete', KhipuEmbeddedRules::storedPaymentAfterOther(200, $pending, 'ABCDEF'));
        $this->assertSame('paid', KhipuEmbeddedRules::storedPaymentAfterOther(200, array_merge($pending, array('status' => 'done')), 'ABCDEF'));
        $this->assertSame('verifying', KhipuEmbeddedRules::storedPaymentAfterOther(200, array_merge($pending, array('status' => 'verifying')), 'ABCDEF'));
        $this->assertSame('gone', KhipuEmbeddedRules::storedPaymentAfterOther(200, array_merge($pending, array('status' => 'deleted')), 'ABCDEF'));
        $this->assertSame('gone', KhipuEmbeddedRules::storedPaymentAfterOther(400, array('status' => 400), 'ABCDEF'));
        foreach (array(0, 403, 429, 500, 503) as $status) {
            $this->assertSame('unknown', KhipuEmbeddedRules::storedPaymentAfterOther($status, array(), 'ABCDEF'), (string) $status);
        }
        $this->assertSame('unknown', KhipuEmbeddedRules::storedPaymentAfterOther(200, array_merge($pending, array('transaction_id' => 'OTRO')), 'ABCDEF'));
        $this->assertSame('unknown', KhipuEmbeddedRules::storedPaymentAfterOther(200, array_merge($pending, array('status' => 'raro')), 'ABCDEF'));
    }

    public function testSiNoSePuedeBorrarQuedaNotaParaElComercio()
    {
        $note = KhipuEmbeddedRules::storedPaymentNotDeletedNote('p1', 'verifying', 200);
        $this->assertStringContainsString('(p1)', $note);
        $this->assertStringContainsString('Khipu lo está verificando (HTTP 200)', $note);
        $this->assertStringContainsString('no permitió borrarlo (HTTP 400)', KhipuEmbeddedRules::storedPaymentNotDeletedNote('p1', 'delete_failed', 400));

        $source = $this->source('KhipuPostBack.php');
        $this->assertStringContainsString("\$this->deleteStoredPayment(\$order, \$module, \$api, \$storedPaymentId);", $source);
        $delete = substr($source, strpos($source, 'private function deleteStoredPayment'));
        $delete = substr($delete, 0, strpos($delete, 'private function hasPaymentRow'));
        // GET antes del DELETE.
        $this->assertLessThan(strpos($delete, '$api->deletePayment('), strpos($delete, '$api->lookupPayment('));
        $this->assertStringContainsString('KhipuEmbeddedRules::storedPaymentNotDeletedNote(', $delete);
    }

    // --- log al cancelar un pedido cuyo pago la cuenta no ve -------------------------

    public function testElLogDelCobroQueLaCuentaNoVeLlevaSoloCobroPedidoYCodigo()
    {
        $this->assertSame(
            'Khipu: se canceló el pedido ABCDEF porque la cuenta configurada no ve su pago dpsvcn7x533y (HTTP 400):'
                . ' no existe o es de otra cuenta. No se borró en Khipu.',
            KhipuEmbeddedRules::unseenPaymentLog('dpsvcn7x533y', 'ABCDEF', 400)
        );
    }

    public function testCadaNotaDeCobroNoVistoVaConSuLineaDeLog()
    {
        $source = $this->source('khipupayment.php');

        // Las dos ramas que cancelan por un pago que la cuenta no ve: la de
        // cancelOpenOrderOutcome() (vencimiento, como el pedido 142) y la de retomar.
        $this->assertSame(2, substr_count($source, 'KhipuEmbeddedRules::unseenPaymentNote('));
        $this->assertSame(2, substr_count($source, '$this->logUnseenPayment($order, $paymentId, '));
        $log = substr($source, strpos($source, 'private function logUnseenPayment'));
        $log = substr($log, 0, strpos($log, "\n    }\n"));
        $this->assertStringContainsString('KhipuEmbeddedRules::unseenPaymentLog($paymentId, $order->reference, $status)', $log);
        $this->assertStringNotContainsString('getCustomer', $log);
    }

    // --- el vencimiento consulta antes de borrar --------------------------------------

    public function testAntesDeBorrarSeConsultaElPago()
    {
        $p = array('payment_id' => 'p1', 'transaction_id' => 'ABCDEF', 'status' => 'pending');

        $this->assertSame(KhipuEmbeddedRules::DELETE_NOW, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, $p));
        $this->assertSame(KhipuEmbeddedRules::KEEP_PAID, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, array_merge($p, array('status' => 'done'))));
        $this->assertSame(KhipuEmbeddedRules::KEEP_VERIFYING, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, array_merge($p, array('status' => 'verifying'))));
        $this->assertSame(KhipuEmbeddedRules::CANCEL, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, array_merge($p, array('status' => 'deleted'))));
        $this->assertSame(KhipuEmbeddedRules::CANCEL_UNSEEN, KhipuEmbeddedRules::beforeDelete('ABCDEF', 400, array('status' => 400)));
        foreach (array(0, 401, 403, 404, 408, 429, 500, 503) as $status) {
            $this->assertSame(KhipuEmbeddedRules::KEEP_UNKNOWN, KhipuEmbeddedRules::beforeDelete('ABCDEF', $status, array()), (string) $status);
        }
        // Otra referencia u otro estado: no se borra.
        $this->assertSame(KhipuEmbeddedRules::KEEP, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, array_merge($p, array('transaction_id' => 'OTRO'))));
        $this->assertSame(KhipuEmbeddedRules::KEEP, KhipuEmbeddedRules::beforeDelete('ABCDEF', 200, array_merge($p, array('status' => 'raro'))));
        $this->assertSame(KhipuEmbeddedRules::KEEP, KhipuEmbeddedRules::beforeDelete('', 200, $p));
    }

    public function testElVencimientoConsultaAntesDelDeleteYNoTocaUnPagoEnVerificacion()
    {
        $source = $this->source('khipupayment.php');
        $cancel = substr($source, strpos($source, 'public function cancelOpenOrderOutcome'));
        $cancel = substr($cancel, 0, strpos($cancel, 'public function getContent'));

        $this->assertLessThan(strpos($cancel, '$api->deletePayment($paymentId)'), strpos($cancel, '$found = $api->lookupPayment($paymentId);'));
        $this->assertStringContainsString('if (KhipuEmbeddedRules::DELETE_NOW === $first) {', $cancel);
        $this->assertStringContainsString('KhipuEmbeddedRules::KEEP_VERIFYING !== $verdict', $cancel);
        // En el lote: verificación no se marca para revisión ni pausa el vencimiento.
        $sweep = substr($source, strpos($source, 'public function cancelExpiredOrders'));
        $sweep = substr($sweep, 0, strpos($sweep, 'public function rememberPaymentId'));
        $this->assertStringNotContainsString('KEEP_VERIFYING', $sweep);
        $this->assertStringContainsString('if (KhipuEmbeddedRules::KEEP === $outcome) {', $sweep);
        $this->assertStringContainsString('if (KhipuEmbeddedRules::KEEP_UNKNOWN === $outcome) {', $sweep);
    }
}
