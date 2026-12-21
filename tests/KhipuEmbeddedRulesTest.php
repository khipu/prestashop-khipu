<?php

use PHPUnit\Framework\TestCase;

class KhipuEmbeddedRulesTest extends TestCase
{
    // --- canCancel: cuándo se puede borrar el pago y cancelar el pedido -----

    public function testPedidoAbiertoYPagoDelPedidoSePuedeCancelar()
    {
        $payment = array('payment_id' => 'p1', 'transaction_id' => 'ABCDEF', 'status' => 'pending');

        $this->assertTrue(KhipuEmbeddedRules::canCancel('ABCDEF', true, $payment));
    }

    public function testSinEstadoEnLaRespuestaBastaConQueCoincidaLaReferencia()
    {
        $this->assertTrue(KhipuEmbeddedRules::canCancel('ABCDEF', true, array('transaction_id' => 'ABCDEF')));
    }

    public function testPagoDeOtroPedidoNoSeCancela()
    {
        // El payment_id llega desde el navegador: sin esto, con la referencia
        // propia se podía borrar el pago de otro comprador.
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, array('transaction_id' => 'ZZZZZZ')));
    }

    public function testPedidoQueYaNoEstaAbiertoNoSeCancela()
    {
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', false, array('transaction_id' => 'ABCDEF')));
    }

    public function testSinPagoNoSeCancela()
    {
        // getPayment() devuelve null si Khipu no respondió: ante la duda no se toca.
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, null));
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, array()));
    }

    public function testReferenciaVaciaNoCoincideConTransactionIdVacio()
    {
        $this->assertFalse(KhipuEmbeddedRules::canCancel('', true, array('transaction_id' => '')));
    }

    public function testTransactionIdQueNoEsTextoNoCoincide()
    {
        $this->assertFalse(KhipuEmbeddedRules::canCancel('123', true, array('transaction_id' => 123)));
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, array('transaction_id' => array('ABCDEF'))));
    }

    public function testPagoQueKhipuYaEstaVerificandoOPagadoNoSeCancela()
    {
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, array('transaction_id' => 'ABCDEF', 'status' => 'verifying')));
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, array('transaction_id' => 'ABCDEF', 'status' => 'done')));
    }

    // --- deleteSucceeded: si el pago dejó de ser pagable ----------------------

    public function testSoloUnBorradoAceptadoCuentaComoBorrado()
    {
        $this->assertTrue(KhipuEmbeddedRules::deleteSucceeded(200));
        $this->assertTrue(KhipuEmbeddedRules::deleteSucceeded(204));
    }

    public function testUn404NoDiceNadaDelPago()
    {
        // Confirmado por Khipu: inexistente = 400, borrado = 200 "deleted".
        // Un 404 puede ser una ruta o un proxy: no se toca nada.
        $this->assertFalse(KhipuEmbeddedRules::deleteSucceeded(404));
        $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(404, array('message' => 'not found')));
        $this->assertSame('ask', KhipuEmbeddedRules::deleteOutcome(404));

        // DELETE 404 y GET 404: nada que decidir.
        $decision = $this->afterDelete(404, 404, array(), $asked);
        $this->assertSame('keep_unknown', $decision['verdict']);
        $this->assertSame(1, $asked);

        // DELETE 404, pero el GET sí responde: decide el GET.
        $decision = $this->afterDelete(404, 200, array('transaction_id' => 'ABCDEF', 'status' => 'deleted'), $asked);
        $this->assertSame('cancel', $decision['verdict']);
        $decision = $this->afterDelete(404, 200, array('transaction_id' => 'ABCDEF', 'status' => 'pending'), $asked);
        $this->assertSame('keep', $decision['verdict']);
    }

    public function testBorradoRechazadoOSinRespuestaNoCuenta()
    {
        $this->assertFalse(KhipuEmbeddedRules::deleteSucceeded(0));
        $this->assertFalse(KhipuEmbeddedRules::deleteSucceeded(400));
        $this->assertFalse(KhipuEmbeddedRules::deleteSucceeded(403));
        $this->assertFalse(KhipuEmbeddedRules::deleteSucceeded(500));
    }

    // --- paymentIdFrom: el id que necesita KWS ---------------------------------

    public function testPaymentIdDeLaRespuesta()
    {
        $this->assertSame('abc123', KhipuEmbeddedRules::paymentIdFrom(array('payment_id' => 'abc123')));
    }

    public function testSinPaymentIdUtilizableEsNull()
    {
        $this->assertNull(KhipuEmbeddedRules::paymentIdFrom(array()));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFrom(array('payment_id' => '')));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFrom(array('payment_id' => array('x'))));
    }

    // --- isHttpsUrl: la URL de respaldo que va al href y a location ------------

    public function testUrlHttpsEsValida()
    {
        $this->assertTrue(KhipuEmbeddedRules::isHttpsUrl('https://khipu.com/payment/simplified/abc'));
        $this->assertTrue(KhipuEmbeddedRules::isHttpsUrl('HTTPS://khipu.com/x'));
    }

    public function testUrlQueNoEsHttpsNoSirve()
    {
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl('http://khipu.com/x'));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl('javascript:alert(1)'));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl('//khipu.com/x'));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl('https://'));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl(''));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl(null));
        $this->assertFalse(KhipuEmbeddedRules::isHttpsUrl(array('https://khipu.com')));
    }

    // --- nota con el id del pago: base para borrarlo al cancelar el pedido ---

    public function testLaNotaDelPagoSeLeeDeVuelta()
    {
        $note = KhipuEmbeddedRules::paymentIdNote('aB3dE5-gH_7');

        $this->assertSame('aB3dE5-gH_7', KhipuEmbeddedRules::paymentIdFromNote($note));
    }

    public function testUnaNotaAjenaONoTextoNoDaIdDePago()
    {
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote('El cliente pidió envío rápido'));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote('Khipu payment_id: ../../x'));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote('Khipu payment_id: '));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote(null));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote(array('Khipu payment_id: abc')));
    }

    // --- waitingMinutes: sin plazo guardado no se cancela todo al instante ---

    public function testSinPlazoGuardadoSeUsanLos360MinutosPorDefecto()
    {
        $this->assertSame(360, KhipuEmbeddedRules::waitingMinutes(false));
        $this->assertSame(360, KhipuEmbeddedRules::waitingMinutes(null));
        $this->assertSame(360, KhipuEmbeddedRules::waitingMinutes(''));
        $this->assertSame(360, KhipuEmbeddedRules::waitingMinutes('0'));
        $this->assertSame(360, KhipuEmbeddedRules::waitingMinutes(-5));
    }

    public function testUnPlazoValidoSeRespeta()
    {
        $this->assertSame(30, KhipuEmbeddedRules::waitingMinutes('30'));
        $this->assertSame(1440, KhipuEmbeddedRules::waitingMinutes(1440));
    }

    // --- orderLockName: notificación y cancelaciones esperan el mismo candado

    public function testElCandadoEsElMismoParaElMismoPedidoYDistintoEntrePedidos()
    {
        $a = KhipuEmbeddedRules::orderLockName('db', 'ps_', 7);

        $this->assertSame($a, KhipuEmbeddedRules::orderLockName('db', 'ps_', '7'));
        $this->assertNotSame($a, KhipuEmbeddedRules::orderLockName('db', 'ps_', 8));
        $this->assertNotSame($a, KhipuEmbeddedRules::orderLockName('otra', 'ps_', 7));
        $this->assertLessThanOrEqual(64, strlen($a));
    }

    // --- notificationVerdict: el aviso firmado no prueba que el pago esté hecho

    public function testSoloUnPagoDoneDelPedidoSeMarcaPagado()
    {
        $payment = array('transaction_id' => 'ABCDEF', 'status' => 'done');

        $this->assertSame('paid', KhipuEmbeddedRules::notificationVerdict($payment, 'ABCDEF'));
    }

    public function testUnPagoPendienteSeIgnoraSinReintento()
    {
        $payment = array('transaction_id' => 'ABCDEF', 'status' => 'pending');

        $this->assertSame('ignore', KhipuEmbeddedRules::notificationVerdict($payment, 'ABCDEF'));
    }

    public function testSinRespuestaDeKhipuOConEstadoDesconocidoSePideReintento()
    {
        $this->assertSame('retry', KhipuEmbeddedRules::notificationVerdict(null, 'ABCDEF'));
        $this->assertSame('retry', KhipuEmbeddedRules::notificationVerdict('x', 'ABCDEF'));
        $this->assertSame('retry', KhipuEmbeddedRules::notificationVerdict(array('transaction_id' => 'ABCDEF'), 'ABCDEF'));
        $this->assertSame('retry', KhipuEmbeddedRules::notificationVerdict(
            array('transaction_id' => 'ABCDEF', 'status' => 'verifying'), 'ABCDEF'));
    }

    public function testUnPagoDeOtroPedidoSeRechaza()
    {
        $payment = array('transaction_id' => 'OTRO', 'status' => 'done');

        $this->assertSame('reject', KhipuEmbeddedRules::notificationVerdict($payment, 'ABCDEF'));
        $this->assertSame('reject', KhipuEmbeddedRules::notificationVerdict(array('status' => 'done'), 'ABCDEF'));
        $this->assertSame('reject', KhipuEmbeddedRules::notificationVerdict($payment, ''));
    }

    // --- pago guardado: primero el código HTTP --------------------------------

    public function testLaConsultaDeUnPagoSeDecidePorElCodigoHttp()
    {
        $payment = array('payment_id' => 'p1', 'transaction_id' => 'ABCDEF', 'status' => 'pending');

        $this->assertSame('found', KhipuEmbeddedRules::paymentLookup(200, $payment));
        $this->assertSame('gone', KhipuEmbeddedRules::paymentLookup(200, array('payment_id' => 'p1', 'status' => 'deleted')));
        $this->assertSame('foreign', KhipuEmbeddedRules::paymentLookup(400, array('status' => 400, 'message' => 'Error de validación')));
        foreach (array(0, 404, 408, 429, 500, 502, 503, 301) as $status) {
            $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup($status, array('status' => $status)), (string) $status);
        }
        // Un 2xx sin objeto no es un pago.
        $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(200, array()));
        $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(200, null));
    }

    public function testUnPagoBorradoQueRespondeDoscientosCuentaComoInexistente()
    {
        $this->assertSame('gone', KhipuEmbeddedRules::paymentLookup(200, array('transaction_id' => 'ABCDEF', 'status' => 'deleted')));
    }

    public function testElCuerpoDeUnErrorNuncaSeLeeComoEstadoDelPago()
    {
        // Un 400 con {"status":400,...} no puede tomarse por «en curso».
        $body = array('status' => 400, 'message' => 'Error de validación');

        $this->assertNotSame('found', KhipuEmbeddedRules::paymentLookup(400, $body));
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, $body));
        $this->assertFalse(KhipuEmbeddedRules::isPaidPaymentOf('ABCDEF', $body));
        $this->assertSame('reject', KhipuEmbeddedRules::notificationVerdict($body, 'ABCDEF'));
        // Aun con la referencia correcta, un estado numérico no es pendiente ni pagado.
        $odd = array('transaction_id' => 'ABCDEF', 'status' => 400);
        $this->assertFalse(KhipuEmbeddedRules::canCancel('ABCDEF', true, $odd));
        $this->assertSame('retry', KhipuEmbeddedRules::notificationVerdict($odd, 'ABCDEF'));
    }

    public function testCuatrocientosUnoYTresNoSeTocanSalvoQueSeCambieLaLista()
    {
        // Confirmado por Khipu: pago ajeno o inexistente es siempre 400; 403 es
        // API key ausente o inválida (no hay 401). Con la llave mala no se toca nada.
        $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(401, array()));
        $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(403, array()));

        $list = new ReflectionProperty('KhipuEmbeddedRules', 'foreignStatuses');
        $list->setAccessible(true);
        $before = $list->getValue();
        $this->assertSame(array(400), $before);

        // La lista es lo único que decide qué código cuenta como pago ajeno.
        $list->setValue(null, array(400, 401, 403));
        try {
            $this->assertSame('foreign', KhipuEmbeddedRules::paymentLookup(401, array()));
            $this->assertSame('foreign', KhipuEmbeddedRules::paymentLookup(403, array()));
            $this->assertSame('unknown', KhipuEmbeddedRules::paymentLookup(429, array()));
        } finally {
            $list->setValue(null, $before);
        }
    }

    public function testElDeleteSoloNoAlcanzaParaCancelar()
    {
        $this->assertSame('deleted', KhipuEmbeddedRules::deleteOutcome(200));
        $this->assertSame('deleted', KhipuEmbeddedRules::deleteOutcome(204));
        // 400 es pagado, borrado, inexistente o de otra cuenta: hay que preguntar.
        foreach (array(400, 401, 403, 404, 409, 422) as $status) {
            $this->assertSame('ask', KhipuEmbeddedRules::deleteOutcome($status), (string) $status);
        }
        foreach (array(0, 408, 429, 500, 503) as $status) {
            $this->assertSame('unknown', KhipuEmbeddedRules::deleteOutcome($status), (string) $status);
        }
    }

    public function testQueHacerConElPedidoSegunLaConsultaDelPago()
    {
        $r = 'ABCDEF';
        $cases = array(
            array(404, array(), 'keep_unknown'),
            array(200, array('transaction_id' => $r, 'status' => 'deleted'), 'cancel'),
            array(400, array('status' => 400), 'cancel_unseen'),
            array(200, array('transaction_id' => $r, 'status' => 'done'), 'keep_paid'),
            array(200, array('transaction_id' => $r, 'status' => 'pending'), 'keep'),
            array(200, array('transaction_id' => $r, 'status' => 'verifying'), 'keep'),
            // Pagado, pero de otro pedido: no es prueba de nada de este.
            array(200, array('transaction_id' => 'OTRO', 'status' => 'done'), 'keep'),
            array(401, array(), 'keep_unknown'),
            array(403, array(), 'keep_unknown'),
            array(429, array(), 'keep_unknown'),
            array(500, array('status' => 500), 'keep_unknown'),
            array(0, array(), 'keep_unknown'),
        );
        foreach ($cases as $case) {
            $this->assertSame(
                $case[2],
                KhipuEmbeddedRules::cancelVerdict($r, KhipuEmbeddedRules::paymentLookup($case[0], $case[1]), $case[1]),
                'HTTP ' . $case[0] . ' ' . json_encode($case[1])
            );
        }
    }

    public function testLaPausaDelVencimiento()
    {
        $this->assertTrue(KhipuEmbeddedRules::sweepPaused('1000', 999));
        $this->assertFalse(KhipuEmbeddedRules::sweepPaused('1000', 1000));
        $this->assertFalse(KhipuEmbeddedRules::sweepPaused(false, 5));
        $this->assertFalse(KhipuEmbeddedRules::sweepPaused('', 5));
        $this->assertSame(300, KhipuEmbeddedRules::SWEEP_PAUSE_SECONDS);
    }

    public function testLasNotasDelPedido()
    {
        $this->assertStringStartsWith(KhipuEmbeddedRules::REVIEW_NOTE_PREFIX, KhipuEmbeddedRules::paidUnconfirmedNote('p1'));
        $this->assertStringContainsString('p1', KhipuEmbeddedRules::unseenPaymentNote('p1', 400));
        $this->assertStringContainsString('HTTP 400', KhipuEmbeddedRules::unseenPaymentNote('p1', 400));
        // Ninguna se confunde con la nota que guarda el id del pago.
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote(KhipuEmbeddedRules::paidUnconfirmedNote('p1')));
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote(KhipuEmbeddedRules::unseenPaymentNote('p1', 400)));
    }

    // --- afterDelete: la decisión completa, con el GET de mentira ------------

    private function afterDelete($deleteStatus, $getStatus, array $getData, &$asked)
    {
        $asked = 0;

        return KhipuEmbeddedRules::afterDelete('ABCDEF', $deleteStatus, function () use ($getStatus, $getData, &$asked) {
            $asked++;

            return array('status' => $getStatus, 'data' => $getData);
        });
    }

    public function testUnDeleteAceptadoCancelaSinConsultar()
    {
        foreach (array(200, 204) as $status) {
            $decision = $this->afterDelete($status, 200, array('transaction_id' => 'ABCDEF', 'status' => 'done'), $asked);
            $this->assertSame('cancel', $decision['verdict'], (string) $status);
            $this->assertSame(0, $asked, 'no hace falta el GET');
        }
    }

    public function testSiKhipuNoRespondeAlDeleteNoSePreguntaNiSeToca()
    {
        foreach (array(0, 408, 429, 500, 503) as $status) {
            $decision = $this->afterDelete($status, 404, array(), $asked);
            $this->assertSame('keep_unknown', $decision['verdict'], (string) $status);
            $this->assertSame(0, $asked, 'sin segunda llamada con Khipu caído');
        }
    }

    public function testUnDeleteCuatrocientosNuncaCancelaSolo()
    {
        // Ya pagado: el pedido NO se cancela.
        $decision = $this->afterDelete(400, 200, array('transaction_id' => 'ABCDEF', 'status' => 'done'), $asked);
        $this->assertSame('keep_paid', $decision['verdict']);
        $this->assertSame(1, $asked);

        // Sigue vivo (pendiente o en verificación): espera.
        foreach (array('pending', 'verifying') as $state) {
            $decision = $this->afterDelete(400, 200, array('transaction_id' => 'ABCDEF', 'status' => $state), $asked);
            $this->assertSame('keep', $decision['verdict'], $state);
        }

        // Ya borrado (Khipu: DELETE 400, GET 200 "deleted"): se cancela.
        $decision = $this->afterDelete(400, 200, array('transaction_id' => 'ABCDEF', 'status' => 'deleted'), $asked);
        $this->assertSame('cancel', $decision['verdict']);

        // La cuenta no lo ve (otra cuenta o id inexistente: GET 400): se cancela con nota.
        $decision = $this->afterDelete(400, 400, array('status' => 400, 'message' => 'Error de validación'), $asked);
        $this->assertSame('cancel_unseen', $decision['verdict']);
        $this->assertSame(400, $decision['lookup_status']);

        // El GET tampoco responde algo útil: no se toca.
        foreach (array(0, 401, 403, 429, 500) as $getStatus) {
            $decision = $this->afterDelete(400, $getStatus, array('status' => $getStatus), $asked);
            $this->assertSame('keep_unknown', $decision['verdict'], (string) $getStatus);
        }
    }

    public function testLlaveRechazadaEnElDeleteYEnElGetNoCancelaNada()
    {
        foreach (array(401, 403) as $status) {
            $decision = $this->afterDelete($status, $status, array('message' => 'unauthorized'), $asked);
            $this->assertSame('keep_unknown', $decision['verdict'], (string) $status);
            $this->assertSame(1, $asked);
        }
    }

    public function testUnGetQueNoDevuelveNadaUtilNoCancela()
    {
        $decision = KhipuEmbeddedRules::afterDelete('ABCDEF', 400, function () {
            return null;
        });
        $this->assertSame('keep_unknown', $decision['verdict']);
        $this->assertSame(0, $decision['lookup_status']);
    }

    public function testLaNotaDelPagoQueLaCuentaNoVeCubreLosDosCasos()
    {
        $note = KhipuEmbeddedRules::unseenPaymentNote('p1', 400);
        $this->assertStringContainsString('no existe o es de otra cuenta', $note);
        $this->assertLessThan(1600, strlen($note));
        $this->assertLessThan(1600, strlen(KhipuEmbeddedRules::paidUnconfirmedNote(str_repeat('x', 64))));
    }

    // --- pedido vencido con el pago vivo que Khipu no deja borrar ------------

    public function testLaNotaDelPagoVivoSacaElPedidoDelVencimiento()
    {
        $note = KhipuEmbeddedRules::livePaymentNote('p1');

        // El mismo prefijo que excluye del lote a los pedidos en revisión.
        $this->assertStringStartsWith(KhipuEmbeddedRules::REVIEW_NOTE_PREFIX, $note);
        $this->assertStringContainsString('p1', $note);
        $this->assertNotSame(KhipuEmbeddedRules::paidUnconfirmedNote('p1'), $note);
        // No se confunde con la nota que guarda el id del pago.
        $this->assertNull(KhipuEmbeddedRules::paymentIdFromNote($note));
        $this->assertLessThan(1600, strlen(KhipuEmbeddedRules::livePaymentNote(str_repeat('x', 64))));
    }

    // --- retorno con return=cancel: a dónde va el comprador ------------------

    public function testVolverCancelandoUnPedidoPagadoLlevaALaConfirmacion()
    {
        // El pago figura pagado en Khipu y la notificación aún no llegó.
        $this->assertSame('confirmation', KhipuEmbeddedRules::cancelReturnTarget(array('keep_paid'), false));
        // La notificación ya lo marcó: no estaba en espera, no hubo intento.
        $this->assertSame('confirmation', KhipuEmbeddedRules::cancelReturnTarget(array(), true));
        // Llegó mientras se intentaba cancelar.
        $this->assertSame('confirmation', KhipuEmbeddedRules::cancelReturnTarget(array('not_open'), true));
        // Pagado gana aunque otro pedido de la referencia se haya cancelado.
        $this->assertSame('confirmation', KhipuEmbeddedRules::cancelReturnTarget(array('canceled', 'keep_paid'), false));
    }

    public function testVolverCancelandoConElPedidoAunEnEsperaLlevaAlInicio()
    {
        foreach (array('keep', 'keep_unknown', 'not_open') as $outcome) {
            $this->assertSame('home', KhipuEmbeddedRules::cancelReturnTarget(array($outcome), false), $outcome);
            $this->assertSame('home', KhipuEmbeddedRules::cancelReturnTarget(array('canceled', $outcome), false), $outcome);
        }
    }

    public function testVolverCancelandoSinNadaEnEsperaLlevaAlCheckout()
    {
        $this->assertSame('checkout', KhipuEmbeddedRules::cancelReturnTarget(array('canceled'), false));
        $this->assertSame('checkout', KhipuEmbeddedRules::cancelReturnTarget(array('canceled', 'canceled'), false));
        // Ya estaba cancelado (por el vencimiento): se rehace el carro.
        $this->assertSame('checkout', KhipuEmbeddedRules::cancelReturnTarget(array(), false));
    }

    // --- vencimiento: un pedido sin resolver no frena al resto ---------------

    public function testElVencimientoSaltaUnPedidoSinResolverYCortaSiSonVariosSeguidos()
    {
        $this->assertSame(2, KhipuEmbeddedRules::SWEEP_UNKNOWN_LIMIT);
        $this->assertFalse(KhipuEmbeddedRules::sweepStops(0));
        $this->assertFalse(KhipuEmbeddedRules::sweepStops(1));
        $this->assertTrue(KhipuEmbeddedRules::sweepStops(2));
        $this->assertTrue(KhipuEmbeddedRules::sweepStops(3));
    }

    /**
     * El mismo recorrido que hace cancelExpiredOrders() con sus resultados.
     *
     * @return array array(pedidos procesados, si queda en pausa)
     */
    private function sweep(array $outcomes)
    {
        $unknownInARow = 0;
        $sawUnknown = false;
        $processed = 0;

        foreach ($outcomes as $outcome) {
            $processed++;

            if (KhipuEmbeddedRules::KEEP_UNKNOWN === $outcome) {
                $sawUnknown = true;

                if (KhipuEmbeddedRules::sweepStops(++$unknownInARow)) {
                    break;
                }

                continue;
            }

            $unknownInARow = 0;
        }

        return array($processed, $sawUnknown);
    }

    public function testUnPedidoAtascadoNoBloqueaALosQueVienenDetras()
    {
        // El más antiguo no se puede resolver; los otros cuatro sí se procesan.
        $this->assertSame(array(5, true), $this->sweep(array('keep_unknown', 'canceled', 'canceled', 'keep', 'canceled')));
        // Dos atascados separados tampoco cortan.
        $this->assertSame(array(5, true), $this->sweep(array('keep_unknown', 'canceled', 'keep_unknown', 'keep', 'canceled')));
    }

    public function testConKhipuCaidoElLoteSeDejaAlSegundoPedido()
    {
        $this->assertSame(array(2, true), $this->sweep(array_fill(0, 25, 'keep_unknown')));
        // También si el problema general empieza a mitad del lote.
        $this->assertSame(array(4, true), $this->sweep(array('canceled', 'canceled', 'keep_unknown', 'keep_unknown', 'canceled')));
    }

    public function testSinPedidosSinResolverNoHayPausa()
    {
        $this->assertSame(array(4, false), $this->sweep(array('canceled', 'keep', 'keep_paid', 'not_open')));
    }

    // --- El pago confirmado tiene que traer el monto y la moneda del pedido ---

    public function testElPagoConfirmadoTieneQueCalzarConElPedido()
    {
        $p = array('transaction_id' => 'ABCDEF', 'status' => 'done', 'amount' => '15000.0000', 'currency' => 'CLP');
        $this->assertTrue(KhipuEmbeddedRules::paymentMatchesOrder($p, 15000.0, 'CLP', 0));
        $this->assertTrue(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => 10.5, 'currency' => 'pen'), 10.50, 'PEN', 2));
        // Otro monto, otra moneda, o sin el dato: no calza.
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '1.0000', 'currency' => 'CLP'), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '15000', 'currency' => 'PEN'), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '15000'), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('currency' => 'CLP'), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => 'x', 'currency' => 'CLP'), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '15000', 'currency' => array('CLP')), 15000.0, 'CLP', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '15000', 'currency' => ''), 15000.0, '', 0));
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(null, 15000.0, 'CLP', 0));
        // Con decimales, la diferencia de un céntimo cuenta.
        $this->assertFalse(KhipuEmbeddedRules::paymentMatchesOrder(array('amount' => '10.49', 'currency' => 'PEN'), 10.50, 'PEN', 2));

        // El otro camino usa la misma regla.
        $this->assertSame('paid', KhipuEmbeddedRules::otherPaymentVerdict(200, $p, 'ABCDEF', 15000.0, 'CLP', 0));
        $this->assertSame('reject', KhipuEmbeddedRules::otherPaymentVerdict(200, array('amount' => '1') + $p, 'ABCDEF', 15000.0, 'CLP', 0));
    }

    public function testLaNotaDelPagoQueNoCalzaSoloLlevaDatosDelPagoYDelPedido()
    {
        $note = KhipuEmbeddedRules::paymentMismatchNote('abc123', array('amount' => '1.0000', 'currency' => 'clp'), 15000.0, 'CLP', 0);
        $this->assertSame('Khipu: el pago abc123 figura pagado en Khipu por 1 CLP, y el pedido es por 15000 CLP. El pedido no se marcó como pagado; hay que revisarlo a mano.', $note);
        $bad = KhipuEmbeddedRules::paymentMismatchNote('<b>', array('amount' => 'x', 'currency' => '<script>'), 10.5, 'PEN', 2);
        $this->assertStringNotContainsString('<', $bad);
        $this->assertStringContainsString('(sin monto) (sin moneda)', $bad);
        $this->assertStringContainsString('10.50 PEN', $bad);
    }

    public function testLaNotificacionComparaMontoYMonedaAntesDeMarcar()
    {
        $postback = file_get_contents(dirname(__FILE__) . '/../KhipuPostBack.php');
        $check = strpos($postback, "!KhipuEmbeddedRules::paymentMatchesOrder(\$payment, \$orderTotal, (string)\$currency->iso_code, \$precision)");
        $this->assertNotFalse($check);
        // Antes de tocar el estado del pedido.
        $this->assertLessThan(strpos($postback, "\$order->setCurrentState((int)Configuration::get('PS_OS_PAYMENT'))"), $check);
        $reject = substr($postback, strpos($postback, 'private function rejectMismatch('), 900);
        $this->assertStringContainsString('if ($module && !$this->hasNote($order, $note)) {', $reject);
        $this->assertStringContainsString("return array(400, 'Notification rejected [Payment amount or currency does not match order '", $reject);
        $this->assertStringNotContainsString('setCurrentState', $reject);
    }
}
