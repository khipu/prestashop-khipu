<?php

use PHPUnit\Framework\TestCase;

/**
 * El checkout depende de PrestaShop y no corre en esta suite. Estas pruebas
 * leen el código para que no se pierda el cableado de las reglas puras
 * (KhipuMethods) hacia los controladores, el JS y el panel.
 */
class KhipuCheckoutWiringTest extends TestCase
{
    private function source($path)
    {
        $source = file_get_contents(dirname(__FILE__) . '/../' . $path);
        $this->assertNotFalse($source, $path);

        return $source;
    }

    public function testElPagoSeCreaConElMedioObligatorioDeLaFila()
    {
        $source = $this->source('classes/KhipuCheckoutController.php');

        $this->assertStringContainsString(
            "\$payload['mandatory_payment_method'] = \$mandatory;",
            $source
        );
        $this->assertStringContainsString('KhipuMethods::mandatoryPaymentMethod($this->getMethodId())', $source);
        // No se usa bank_id: el pagador elige su banco en Khipu Web.
        $this->assertStringNotContainsString('bank_id', $source);
    }

    public function testElEmbebidoLoDecideElTroncoParaTodosLosMedios()
    {
        $this->assertStringContainsString(
            'return KhipuMethods::opensInKhipuWeb($this->getMethodId()) && $this->module->isEmbeddedEnabled();',
            $this->source('classes/KhipuCheckoutController.php')
        );

        // Ningún controlador de medio lo redefine: antes solo la simplificada
        // lo encendía y LigoPay / NAVE siempre redirigían. Que la transferencia
        // normal redirija siempre sale de KhipuMethods::opensInKhipuWeb().
        foreach (array('simplified', 'ligopay', 'nave', 'manual', 'resume') as $controller) {
            $this->assertStringNotContainsString(
                'usesEmbedded',
                $this->source('controllers/front/' . $controller . '.php'),
                $controller
            );
        }
    }

    public function testCadaControladorDeclaraUnMedioConUrlPropia()
    {
        $expected = array(
            'simplified' => 'SIMPLIFIED_TRANSFER',
            'ligopay' => 'LIGOPAY',
            'nave' => 'NAVE',
            'manual' => 'REGULAR_TRANSFER',
        );

        foreach ($expected as $controller => $methodId) {
            $source = $this->source('controllers/front/' . $controller . '.php');

            $this->assertStringContainsString("return '" . $methodId . "';", $source, $controller);
            // La clave de la URL sale de KhipuMethods::urlKey(), no del controlador.
            $this->assertStringNotContainsString('getPaymentUrlKey', $source, $controller);
            $this->assertNotNull(KhipuMethods::urlKey($methodId), $methodId);
        }
    }

    public function testRetomarNoAsumeLaSimplificada()
    {
        $this->assertStringNotContainsString(
            'simplified_transfer_url',
            $this->source('classes/KhipuCheckoutController.php')
        );
        $this->assertStringNotContainsString('simplified_transfer_url', $this->source('controllers/front/resume.php'));
        $this->assertStringContainsString("'method' => \$this->getMethodId()", $this->source('classes/KhipuCheckoutController.php'));
    }

    public function testLosRangosPorMontoSeAplicanEnElHookYEnLaUrlDirecta()
    {
        $controller = $this->source('classes/KhipuCheckoutController.php');
        $this->assertStringContainsString('$this->module->getCheckoutMethodIds($cart)', $controller);
        // Fuera de rango, el comprador ve el porqué en vez de volver al checkout sin aviso.
        $guard = substr($controller, strpos($controller, '$this->module->getCheckoutMethodIds($cart)'), 600);
        $this->assertStringContainsString('KhipuMethods::amountOutOfRangeMessage($this->getMethodId())', $guard);
        $this->assertStringContainsString('$this->displayKhipuError($message', $guard);
        // Y se corta antes de crear el pedido.
        $this->assertLessThan(
            strpos($controller, '$this->module->validateOrder('),
            strpos($controller, '$this->module->getCheckoutMethodIds($cart)')
        );

        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString('$this->getCheckoutMethodIds($cart)', $module);
        $this->assertStringContainsString('KhipuMethods::payableMethodIds(', $module);
    }

    public function testElCallbackDeKhipuWebSoloSeAtiendeUnaVez()
    {
        $js = $this->source('views/js/khipu-embedded.js');

        $this->assertStringContainsString('if (settled) { return; }', $js);
        $this->assertStringContainsString('settled = true;', $js);
        // Sigue siendo el modal: `modal: false` queda en el backlog (PS-11).
        $this->assertStringContainsString('modal: true', $js);
    }

    public function testElPanelYaNoDiceQueElEmbebidoEsSoloParaLaSimplificada()
    {
        $tpl = $this->source('views/templates/admin/config.tpl');

        $this->assertStringNotContainsString('Embebido solo es efectivo', $tpl);
        $this->assertStringContainsString(
            "<p class=\"help-block\">{l s='Embebido no funciona para «Transferencia normal»: "
                . "ese medio de pago siempre va por redirección.' mod='khipupayment'}</p>",
            $tpl
        );
        // El nombre es el de la fila tal como la muestra el módulo.
        $this->assertSame('Transferencia normal', KhipuMethods::label('REGULAR_TRANSFER'));
        // Una sola idea: nada sobre a qué medios sí aplica.
        $this->assertStringNotContainsString('Embebido aplica', $tpl);
    }

    public function testElMedioObligatorioSeDecideEnUnSoloLugar()
    {
        // El controlador nunca arma el valor por su cuenta: una sola asignación
        // y siempre con lo que diga KhipuMethods::mandatoryPaymentMethod().
        $source = $this->source('classes/KhipuCheckoutController.php');
        $this->assertSame(1, substr_count($source, "['mandatory_payment_method']"));
        foreach (array('simplified', 'ligopay', 'nave', 'manual', 'resume') as $controller) {
            $this->assertStringNotContainsString(
                'mandatory_payment_method',
                $this->source('controllers/front/' . $controller . '.php'),
                $controller
            );
        }
    }

    public function testNoQuedaNadaDelModalDeLaTransferenciaNormal()
    {
        $sources = $this->source('classes/KhipuCheckoutController.php')
            . $this->source('classes/KhipuMethods.php')
            . $this->source('views/templates/front/embedded.tpl')
            . $this->source('views/js/khipu-embedded.js');

        foreach (array('redirect_on_error', 'redirect-on-error', 'redirectOnError', 'redirectsOnWebError', 'khipuWebUnconfirmed', 'Pagar en el sitio de Khipu') as $gone) {
            $this->assertStringNotContainsString($gone, $sources, $gone);
        }

        // Lo que sirve a los demás medios se queda: el respaldo si Khipu Web
        // no carga y la dirección de `resume` con el medio.
        $js = $this->source('views/js/khipu-embedded.js');
        $this->assertStringContainsString('loadKws(function (ok) { if (ok) { start(); } else { fallback(); } });', $js);
        $this->assertStringContainsString(
            'return KhipuMethods::opensInKhipuWeb($method) ? $method : KhipuMethods::SIMPLIFIED;',
            $this->source('controllers/front/resume.php')
        );
    }

    public function testUnDeleteRechazadoConsultaElPagoAntesDeDecidir()
    {
        $module = $this->source('khipupayment.php');

        $this->assertStringContainsString('KhipuEmbeddedRules::afterDelete(', $module);
        $this->assertStringContainsString('return $api->lookupPayment($paymentId);', $module);
        // cancelOpenOrder() ya no decide con el código del DELETE.
        $this->assertStringNotContainsString('if (!KhipuEmbeddedRules::deleteSucceeded($status))', $module);
    }

    public function testElVencimientoSePausaSiKhipuNoRespondeYSaltaLosPedidosEnRevision()
    {
        $module = $this->source('khipupayment.php');

        $this->assertStringContainsString("KhipuEmbeddedRules::sweepPaused(Configuration::get('KHIPU_EXPIRY_PAUSED_UNTIL'), time())", $module);
        $this->assertStringContainsString('if (KhipuEmbeddedRules::KEEP_UNKNOWN === $outcome) {', $module);
        $this->assertStringContainsString('pSQL(KhipuEmbeddedRules::REVIEW_NOTE_PREFIX)', $module);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_EXPIRY_PAUSED_UNTIL')", $module);
    }

    public function testLaCancelacionDelModalSoloAceptaElPagoGuardadoEnElPedido()
    {
        $source = $this->source('controllers/front/embedded.php');

        $this->assertStringContainsString('$stored = $this->module->rememberedPaymentId($order);', $source);
        $this->assertStringContainsString('if (null !== $stored && !hash_equals($stored, $paymentId)) {', $source);
        // El pago ajeno o inexistente se cancela con el id guardado, no con el del navegador.
        $this->assertStringContainsString('cancelOrderOfUnseenPayment($order, $stored, $lookup,', $source);
        $this->assertStringContainsString('KhipuEmbeddedRules::paymentLookup($found[\'status\'], $found[\'data\'])', $source);
    }

    public function testRetomarDecidePorElCodigoHttp()
    {
        $source = $this->source('classes/KhipuCheckoutController.php');

        $this->assertStringContainsString('$api->lookupPayment($paymentId)', $source);
        $this->assertStringContainsString('cancelOrderOfUnseenPayment($order, $paymentId, $lookup,', $source);
        $this->assertStringContainsString('KhipuEmbeddedRules::isPaidPaymentOf($order->reference, $payment)', $source);
    }

    public function testVolverCancelandoUnPedidoPagadoVaALaConfirmacion()
    {
        $source = $this->source('controllers/front/validate.php');

        $this->assertStringContainsString('$outcome = $this->module->cancelOpenOrderOutcome($order);', $source);
        $this->assertStringContainsString(
            '$target = KhipuEmbeddedRules::cancelReturnTarget($outcomes, null !== $paidOrder);',
            $source
        );
        $this->assertStringContainsString(
            "if (KhipuEmbeddedRules::RETURN_CONFIRMATION === \$target) {\n                \$this->redirectToConfirmation(\$paidOrder, \$customer, \$cart_id);",
            $source
        );
        // La cancelación sigue exigiendo la sesión del cliente antes de todo esto.
        $this->assertLessThan(
            strpos($source, 'cancelOpenOrderOutcome($order)'),
            strpos($source, 'KhipuCheckoutController::belongsToVisitor($order, $this->context)')
        );
    }

    public function testElVencimientoMarcaUnaVezElPedidoConPagoVivo()
    {
        $module = $this->source('khipupayment.php');

        $this->assertStringContainsString(
            "if (KhipuEmbeddedRules::KEEP === \$outcome) {\n                    \$this->markLivePaymentForReview(\$order);",
            $module
        );
        $this->assertStringContainsString('KhipuEmbeddedRules::livePaymentNote($paymentId)', $module);
        // Solo el vencimiento marca: una cancelación del comprador no saca el pedido del lote.
        $this->assertSame(2, substr_count($module, 'markLivePaymentForReview('));
    }

    public function testElVencimientoSaltaElPedidoSinResolverYPausaAlFinal()
    {
        $module = $this->source('khipupayment.php');

        // El mismo recorrido que prueba KhipuEmbeddedRulesTest::sweep().
        $this->assertStringContainsString(
            "if (KhipuEmbeddedRules::sweepStops(++\$unknownInARow)) {\n                        break;\n                    }\n\n                    continue;",
            $module
        );
        $this->assertStringContainsString('$unknownInARow = 0;' . "\n            }", $module);
        $this->assertStringContainsString(
            "if (\$sawUnknown) {\n                Configuration::updateValue(\n                    'KHIPU_EXPIRY_PAUSED_UNTIL',",
            $module
        );
        // La pausa se escribe en un solo lugar.
        $this->assertSame(1, substr_count($module, "Configuration::updateValue(\n                    'KHIPU_EXPIRY_PAUSED_UNTIL'"));
    }

    // --- medios revisados ----------------------------------------------------

    public function testElCheckoutYLaUrlDirectaSoloOfrecenMediosRevisados()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString('$this->getReviewedMethodIds($accountMethods)', $module);
        $visible = substr($module, strpos($module, 'public function getVisibleMethodIds()'), 400);
        $this->assertStringContainsString('KhipuMethods::visibleMethodIds(', $visible);
        $this->assertStringContainsString('$this->getReviewedMethodIds($accountMethods)', $visible);
        // La guarda de la URL directa pasa por la misma lista.
        $this->assertStringContainsString(
            '$this->module->getVisibleMethodIds()',
            $this->source('classes/KhipuCheckoutController.php')
        );
    }

    public function testLosRevisadosSoloSeLlenanSolosConUnaListaDeLaCuenta()
    {
        $module = $this->source('khipupayment.php');
        $fn = substr($module, strpos($module, 'public function getReviewedMethodIds('), 700);
        $this->assertStringContainsString("KhipuMethods::reviewedIds(Configuration::get('KHIPU_REVIEWED_METHODS'))", $fn);
        $this->assertStringContainsString('if ($ids) {', $fn);
        $this->assertSame(1, substr_count($fn, "Configuration::updateValue('KHIPU_REVIEWED_METHODS'"));
    }

    public function testElPanelGuardaRevisadosConLoMostradoYSeBorranAlCambiarDeCuenta()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString("KhipuMethods::selectionToSave(", $module);
        $this->assertStringContainsString("KhipuMethods::mergeReviewed(\$reviewed, Tools::getValue('shownMethods'), \$accountIds)", $module);
        $changed = substr($module, strpos($module, 'if ($credentialsChanged) {'), 250);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_ENABLED_METHODS');", $changed);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_REVIEWED_METHODS');", $changed);
        // Se guarda solo con lista de la cuenta y si el campo se mostró.
        $this->assertStringContainsString(
            "if (!\$credentialsChanged && Tools::getIsset('enabledMethods_present') && count(\$accountIds) > 0) {",
            $module
        );
        // Desinstalar la borra.
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_REVIEWED_METHODS')\n", $module);
    }

    public function testElPanelMarcaElMedioNuevoYNoLoMarca()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString("'checked' => !\$isNew && KhipuMethods::isSelected(\$methodId, \$savedMethods),", $module);
        $this->assertStringContainsString("'is_new' => \$isNew,", $module);

        $tpl = $this->source('views/templates/admin/config.tpl');
        $this->assertStringContainsString('<input type="hidden" name="shownMethods[]"', $tpl);
        $this->assertStringContainsString("{if \$method.is_new}", $tpl);
        $this->assertStringContainsString("{l s='Nuevo' mod='khipupayment'}", $tpl);
        $this->assertStringContainsString(
            'No se ofrece en el checkout hasta que lo marques y guardes.',
            $tpl
        );
    }

    public function testNoHaceFaltaScriptDeActualizacion()
    {
        // Los revisados se llenan solos en la primera consulta: el script de
        // 4.5.2 sigue sin hacer nada (por decisión, sin migrar).
        $script = $this->source('upgrade/upgrade-4.5.2.php');
        $this->assertStringNotContainsString('KHIPU_REVIEWED_METHODS', $script);
        $this->assertStringNotContainsString('Configuration::', $script);
    }

    public function testElInterruptorEmbebidoSoloCuentaMediosRevisados()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString(
            'KhipuMethods::embeddedAvailable($accountMethods, $this->getReviewedMethodIds($accountMethods))',
            $module
        );
        $this->assertStringContainsString("'embedded_available' => KhipuMethods::embeddedAvailable(\$accountMethods, \$reviewedMethods),", $module);
        $this->assertSame(0, substr_count($module, 'KhipuMethods::embeddedAvailable($accountMethods)'));
        $this->assertSame(0, substr_count($module, 'KhipuMethods::embeddedAvailable($this->getAccountMethods())'));
    }
}
