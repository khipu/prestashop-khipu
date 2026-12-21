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
        // El modo sale de la fila del medio en la tabla (4.5.3), no de un
        // interruptor global.
        $this->assertStringContainsString(
            'return KhipuMethods::opensInKhipuWeb($this->getMethodId()) && $this->module->isEmbeddedFor($this->getMethodId());',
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
        // Sigue siendo el modal: `modal: false` queda para más adelante.
        $this->assertStringContainsString('modal: true', $js);
    }

    public function testElPanelYaNoDiceQueElEmbebidoEsSoloParaLaSimplificada()
    {
        $tpl = $this->source('views/templates/admin/config.tpl');

        $this->assertStringNotContainsString('Embebido solo es efectivo', $tpl);
        $this->assertStringContainsString(
            'Embebido no funciona para «Transferencia normal»: ese medio de pago siempre va por redirección.',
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

    public function testElCheckoutYLaUrlDirectaSoloOfrecenMediosActivos()
    {
        $module = $this->source('khipupayment.php');
        $visible = substr($module, strpos($module, 'public function getVisibleMethodIds()'), 500);
        $this->assertStringContainsString('KhipuMethodsTable::activeIds(', $visible);
        $this->assertStringContainsString('$this->getMethodsTable($accountMethods)', $visible);
        // Solo medios con controlador generan fila.
        $this->assertStringContainsString('null !== KhipuMethods::urlKey($id)', $visible);
        // La guarda de la URL directa pasa por la misma lista.
        $this->assertStringContainsString(
            '$this->module->getVisibleMethodIds()',
            $this->source('classes/KhipuCheckoutController.php')
        );
    }

    public function testLaTablaSoloSeArmaSolaConUnaListaDeLaCuenta()
    {
        $module = $this->source('khipupayment.php');
        $fn = substr($module, strpos($module, 'public function getMethodsTable('), 1700);
        $this->assertStringContainsString("KhipuMethodsTable::decode(Configuration::get('KHIPU_METHODS_TABLE'))", $fn);
        $this->assertStringContainsString("if (!\$ids) {\n            return \$saved;", $fn);
        // Sin tabla, la de la 4.5.2; con tabla de otra cuenta, primera conexión.
        $this->assertStringContainsString('KhipuMethodsTable::migrate($ids, $this->merchantID, self::legacyMethodSettings())', $fn);
        $this->assertStringContainsString('KhipuMethodsTable::firstConnection($ids, $this->merchantID)', $fn);
        // Los medios nuevos de una tabla vigente no se guardan solos.
        $this->assertStringContainsString("return KhipuMethodsTable::merge(\$saved, \$ids, \$this->merchantID);", $fn);
        $this->assertSame(1, substr_count($fn, "Configuration::updateValue('KHIPU_METHODS_TABLE'"));
    }

    public function testElPanelGuardaLaTablaConLoMostradoYNoConOtraCuenta()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString(
            "KhipuMethodsTable::applyEdits(\$table, Tools::getValue('methods'), Tools::getValue('shownMethods'))",
            $module
        );
        $changed = substr($module, strpos($module, 'if ($credentialsChanged) {'), 250);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_ENABLED_METHODS');", $changed);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_REVIEWED_METHODS');", $changed);
        // Se guarda solo con lista de la cuenta, si la tabla se mostró y sin cambio de cuenta.
        $this->assertStringContainsString(
            "if (!\$credentialsChanged && Tools::getIsset('methods_present')\n                && count(KhipuMethods::accountMethodIds(\$accountMethods)) > 0) {",
            $module
        );
        // Desinstalar borra la tabla y las claves viejas.
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_METHODS_TABLE')\n", $module);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_REVIEWED_METHODS')\n", $module);
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_EMBEDDED')\n", $module);
    }

    public function testElPanelMarcaElMedioNuevoYNoLoActiva()
    {
        $module = $this->source('khipupayment.php');
        $this->assertStringContainsString("'active' => \$row['active'] && empty(\$row['new']),", $module);
        $this->assertStringContainsString("'is_new' => !empty(\$row['new']),", $module);

        $tpl = $this->source('views/templates/admin/config.tpl');
        $this->assertStringContainsString('<input type="hidden" name="shownMethods[]"', $tpl);
        $this->assertStringContainsString("{if \$method.is_new}", $tpl);
        $this->assertStringContainsString("{l s='Nuevo, sin habilitar' mod='khipupayment'}", $tpl);
        $this->assertStringContainsString(
            'No se muestran en el checkout hasta que los actives aquí y guardes.',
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

    public function testElEmbebidoDeUnaFilaExigeQueLaCuentaTengaElMedio()
    {
        $module = $this->source('khipupayment.php');
        $fn = substr($module, strpos($module, 'public function isEmbeddedFor('), 500);
        $this->assertStringContainsString('in_array($methodId, KhipuMethods::accountMethodIds($accountMethods), true)', $fn);
        $this->assertStringContainsString('KhipuMethodsTable::isEmbedded($this->getMethodsTable($accountMethods), $methodId)', $fn);
        // El interruptor global ya no existe.
        $this->assertStringNotContainsString('isEmbeddedEnabled', $module);
        $this->assertStringNotContainsString("Configuration::updateValue('KHIPU_EMBEDDED'", $module);
    }

    private static function file($path)
    {
        return file_get_contents(dirname(__FILE__) . '/../' . $path);
    }

    // --- Token de la URL de cancelación --------------------------------------

    public function testElTokenDeCancelacionEsDelPedidoYDeLaTienda()
    {
        $t = KhipuEmbeddedRules::cancelToken('clave-tienda', 'ABCDEFGHI');
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $t));
        $this->assertSame($t, KhipuEmbeddedRules::cancelToken('clave-tienda', 'ABCDEFGHI'));
        $this->assertNotSame($t, KhipuEmbeddedRules::cancelToken('clave-tienda', 'ABCDEFGHJ'));
        $this->assertNotSame($t, KhipuEmbeddedRules::cancelToken('otra-clave', 'ABCDEFGHI'));
    }

    public function testUnPedidoNuevoExigeElTokenYUnoAnteriorALaActualizacionNo()
    {
        $since = strtotime('2026-12-20 12:00:00');
        $token = KhipuEmbeddedRules::cancelToken('k', 'REF');

        // Pedido creado después: sin token, o con otro, no se cancela.
        $new = '2026-12-20 12:00:05';
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed($since, $new, $token, $token));
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, $new, $token, false));
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, $new, $token, ''));
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, $new, $token, str_repeat('0', 32)));
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, $new, $token, array($token)));
        // Creado en el mismo segundo: también lo exige.
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, '2026-12-20 12:00:00', $token, false));

        // Pedido cuyo cobro se creó antes de la actualización: su URL no trae
        // token y se puede cancelar igual.
        $old = '2026-12-20 11:59:59';
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed($since, $old, $token, false));
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed($since, $old, $token, 'cualquiera'));

        // Sin la hora guardada (el módulo aún no creó un cobro con token), no se exige.
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed(false, $new, $token, false));
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed('0', $new, $token, false));
        // Una fecha de pedido ilegible con la hora guardada: se exige.
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, 'x', $token, false));
    }

    public function testLaUrlDeCancelacionLlevaElTokenYElRetornoLoComprueba()
    {
        $controller = self::file('classes/KhipuCheckoutController.php');
        $this->assertStringContainsString("'cancel_token' => KhipuEmbeddedRules::cancelToken(_COOKIE_KEY_, (string)\$order->reference),", $controller);
        $this->assertStringContainsString('KhipuEmbeddedRules::cancelTokenSince(time(), $order->date_add)', $controller);
        // Si lo fija el primer cobro, su pedido también exige el token.
        $first = '2026-12-20 12:00:05';
        $since = KhipuEmbeddedRules::cancelTokenSince(strtotime($first) + 2, $first);
        $this->assertSame(strtotime($first), $since);
        $this->assertFalse(KhipuEmbeddedRules::cancelReturnAllowed($since, $first, 'esperado', false));
        $this->assertTrue(KhipuEmbeddedRules::cancelReturnAllowed($since, '2026-12-20 12:00:04', 'esperado', false));
        $this->assertSame(100, KhipuEmbeddedRules::cancelTokenSince(100, 'x'));
        $this->assertStringContainsString("\$params['cancel_token'] = KhipuEmbeddedRules::cancelToken(_COOKIE_KEY_, (string)\$reference);", self::file('controllers/front/embedded.php'));

        $validate = self::file('controllers/front/validate.php');
        $check = strpos($validate, 'KhipuEmbeddedRules::cancelReturnAllowed(');
        $this->assertStringContainsString("Tools::getValue('cancel_token')", $validate);
        $this->assertNotFalse($check);
        // Antes de cancelar nada.
        $this->assertLessThan(strpos($validate, '$this->module->cancelOpenOrderOutcome($order)'), $check);
        // La hora desde la que se exige la fijan la instalación y la actualización.
        $this->assertStringContainsString("Configuration::updateGlobalValue('KHIPU_CANCEL_TOKEN_SINCE', time());", self::file('khipupayment.php'));
        $this->assertStringContainsString("Configuration::updateGlobalValue('KHIPU_CANCEL_TOKEN_SINCE', time());", self::file('upgrade/upgrade-4.5.3.php'));
        $this->assertStringContainsString("Configuration::deleteByName('KHIPU_CANCEL_TOKEN_SINCE')", self::file('khipupayment.php'));
        // Sin `return` conocido, vuelve al inicio.
        $this->assertStringContainsString("// Sin `return` (o con otro valor) no hay nada que mostrar.\n            Tools::redirect(", $validate);
    }

    // --- Creación del pedido y del pago --------------------------------------

    public function testDosEnviosDelMismoCarroNoCreanDosPedidos()
    {
        $this->assertSame(KhipuEmbeddedRules::cartLockName('db', 'ps_', 7), KhipuEmbeddedRules::cartLockName('db', 'ps_', 7));
        $this->assertNotSame(KhipuEmbeddedRules::cartLockName('db', 'ps_', 7), KhipuEmbeddedRules::cartLockName('db', 'ps_', 8));
        $this->assertNotSame(KhipuEmbeddedRules::cartLockName('db', 'ps_', 7), KhipuEmbeddedRules::cartLockName('db2', 'ps_', 7));
        $this->assertLessThanOrEqual(64, strlen(KhipuEmbeddedRules::cartLockName('db', 'ps_', 2147483647)));
        $this->assertNotSame(KhipuEmbeddedRules::cartLockName('db', 'ps_', 7), KhipuEmbeddedRules::orderLockName('db', 'ps_', 7));

        $controller = self::file('classes/KhipuCheckoutController.php');
        $lock = strpos($controller, 'KhipuEmbeddedRules::cartLockName(');
        $exists = strpos($controller, 'if (!$locked || $cart->orderExists()) {');
        $create = strpos($controller, '$this->module->validateOrder(');
        $this->assertNotFalse($lock);
        $this->assertLessThan($exists, $lock);
        $this->assertLessThan($create, $exists);
        $this->assertStringContainsString("} finally {\n            \$db->getValue('SELECT RELEASE_LOCK(", $controller);
    }

    public function testElControladorDePagoNoCreaPedidoConLaKeyRechazada()
    {
        $controller = self::file('classes/KhipuCheckoutController.php');
        $this->assertLessThan(strpos($controller, '$this->module->validateOrder('), strpos($controller, '|| KhipuAlerts::isApiKeyRejected()'));
    }

    public function testLaUrlDelMedioTieneQueSerHttpsEnLosDosModos()
    {
        $controller = self::file('classes/KhipuCheckoutController.php');
        $this->assertStringContainsString('if ($redirectUrl && !KhipuEmbeddedRules::isHttpsUrl($redirectUrl)) {', $controller);
    }

    public function testAsuntoYDetalleVanRecortadosAlMaximoDeLaApi()
    {
        $this->assertSame(255, KhipuApi::SUBJECT_MAX);
        $this->assertSame(5120, KhipuApi::BODY_MAX);
        $this->assertSame('abc', KhipuApi::limitText('abc', 255));
        $this->assertSame(str_repeat('ñ', 255), KhipuApi::limitText(str_repeat('ñ', 300), 255));
        $this->assertSame(5120, strlen(KhipuApi::limitText(str_repeat("1 x Producto\n", 1000), 5120)));
        $this->assertSame('', KhipuApi::limitText(null, 10));
        // UTF-8 inválido: se corta por bytes, no queda vacío.
        $this->assertSame(3, strlen(KhipuApi::limitText("\xff\xfe\xfd\xfc", 3)));

        $controller = self::file('classes/KhipuCheckoutController.php');
        $this->assertStringContainsString("'body' => KhipuApi::limitText(\$this->getCartProductDetails(\$cart), KhipuApi::BODY_MAX),", $controller);
        $this->assertStringContainsString('KhipuApi::SUBJECT_MAX),', $controller);
    }

    public function testLaConfirmacionNoDicePagadoConElPedidoEnEspera()
    {
        $this->assertSame('ok', KhipuEmbeddedRules::confirmationStatus(true, false));
        $this->assertSame('ok', KhipuEmbeddedRules::confirmationStatus(true, true));
        $this->assertSame('waiting', KhipuEmbeddedRules::confirmationStatus(false, true));
        $this->assertSame('failed', KhipuEmbeddedRules::confirmationStatus(false, false));

        $tpl = self::file('views/templates/hook/payment_return.tpl');
        $this->assertStringContainsString("{elseif isset(\$status) && \$status == 'waiting'}", $tpl);
        $this->assertStringContainsString("'status' => \$status,", self::file('khipupayment.php'));
    }

    // --- Vencimiento de pedidos ----------------------------------------------

    public function testElCheckoutRevisaPocosPedidosVencidosYElCronElLote()
    {
        $module = self::file('khipupayment.php');
        $this->assertStringContainsString('const EXPIRED_CHECKOUT_BATCH = 3;', $module);
        $hook = substr($module, strpos($module, 'public function hookPaymentOptions'), 900);
        $this->assertStringContainsString('$this->cancelExpiredOrders(self::EXPIRED_CHECKOUT_BATCH);', $hook);
        $cron = substr($module, strpos($module, 'public function hookActionCronJob'), 500);
        $this->assertStringContainsString('$this->cancelExpiredOrders();', $cron);
        $this->assertStringContainsString("LIMIT ' . max(1, min((int)\$limit, (int)self::EXPIRED_BATCH))", $module);
    }

    public function testUnPedidoQueNoSePuedeCancelarNoTumbaElCheckout()
    {
        $module = self::file('khipupayment.php');
        $sweep = substr($module, strpos($module, 'public function cancelExpiredOrders('), 4200);
        $this->assertStringContainsString('} catch (Throwable $e) {', $sweep);
        $this->assertStringContainsString('$outcome = $this->expiredOrderFailed((int)$order_data[\'id_order\'], $e);', $sweep);
        $this->assertStringContainsString('return KhipuEmbeddedRules::KEEP_UNKNOWN;', substr($module, strpos($module, 'private function expiredOrderFailed('), 700));
    }

    // --- Panel y reversas ----------------------------------------------------

    public function testGuardarConKhipuCaidoConservaElUltimoResultadoBueno()
    {
        $module = self::file('khipupayment.php');
        $verify = substr($module, strpos($module, 'private function verifyCredentials('), 1300);
        $this->assertStringContainsString("\$stale = \$this->readConfigCache('KHIPU_PAYMENT_METHODS_CACHE', \$fingerprint, true);", $verify);
        $this->assertStringContainsString("\$this->writeConfigCache('KHIPU_PAYMENT_METHODS_CACHE', \$fingerprint, null, 60, \$lastGood);", $verify);
    }

    public function testUnaCredencialPegadaSobreLaMascaraSeGuardaSinLaMascara()
    {
        $this->assertSame('nueva-key', KhipuCredentials::effective('******nueva-key', 'vieja'));
        $this->assertSame('nueva-key', KhipuCredentials::effective('  ******nueva-key ', 'vieja'));
        // Solo la máscara: se conserva la guardada. Vacío: se borra.
        $this->assertSame('vieja', KhipuCredentials::effective('******', 'vieja'));
        $this->assertSame('', KhipuCredentials::effective('', 'vieja'));
        $this->assertSame('otra', KhipuCredentials::effective('otra', 'vieja'));
        $this->assertNull(KhipuCredentials::effective(null, 'vieja'));
    }

    public function testLaReversaEsSoloDePedidosDelModuloYConLaKeyDeSuTienda()
    {
        $controller = self::file('controllers/admin/AdminKhipuRefundController.php');
        $module = strpos($controller, "if ('khipupayment' !== (string) \$order->module) {");
        $this->assertNotFalse($module);
        $this->assertLessThan(strpos($controller, '$this->claimNonce($sentNonce)'), $module);
        $this->assertSame(3, substr_count($controller, 'new KhipuRefundService(self::apiKeyOf($order))'));
        $this->assertStringNotContainsString("new KhipuRefundService(Configuration::get('KHIPU_API_KEY'))", $controller);
        $this->assertStringContainsString("Configuration::get('KHIPU_API_KEY', null, null, (int) \$order->id_shop)", $controller);
        // El monto que se envía es el que se validó.
        $this->assertStringContainsString('$amount = is_string($amount) ? trim($amount) : $amount;', $controller);
        $this->assertStringContainsString('$claimed = ((int) $db->Affected_Rows() > 0);', $controller);
        // El aviso es del pedido que lo originó.
        $this->assertStringContainsString("'id_order' => (int) \$idOrder,", $controller);
        $this->assertStringContainsString("(int) \$notice['id_order'] !== (int) \$idOrder", self::file('khipupayment.php'));
        $this->assertStringContainsString('$nonce = bin2hex(random_bytes(16));', self::file('khipupayment.php'));
    }

    // --- Correos en español regional y empaquetado ---------------------------

    public function testLosCorreosSalenEnEspanolParaLosIdiomasRegionales()
    {
        foreach (array('es', 'ag', 'cb', 'mx', 'pe', 've', 'MX') as $iso) {
            $this->assertTrue(KhipuAlertRules::isSpanishIso($iso), $iso);
            $mail = KhipuAlertRules::apiKeyRejectedMail(403, $iso);
            $this->assertSame('Khipu está deshabilitado en tu checkout', $mail['subject'], $iso);
        }
        foreach (array('en', 'pt', 'br', 'fr', '', 'esx') as $iso) {
            $this->assertFalse(KhipuAlertRules::isSpanishIso($iso), $iso);
        }

        // Mail::Send busca la plantilla en la carpeta del iso: cada uno tiene la suya, igual a la de «es».
        $mails = dirname(__FILE__) . '/../mails/';
        $files = array_values(array_diff(scandir($mails . 'es'), array('.', '..')));
        $this->assertGreaterThanOrEqual(5, count($files));
        foreach (explode(',', KhipuAlertRules::SPANISH_ISOS) as $iso) {
            foreach ($files as $file) {
                $this->assertFileEquals($mails . 'es/' . $file, $mails . $iso . '/' . $file, $iso . '/' . $file);
            }
        }
    }

    public function testElEmpaquetadoSeNiegaConArchivosSinVersionar()
    {
        $script = self::file('package.sh');
        $check = strpos($script, 'git ls-files --others --exclude-standard');
        $this->assertNotFalse($check);
        $this->assertLessThan(strpos($script, 'git archive HEAD --prefix'), $check);
    }

    // --- Cupones de un pedido cancelado sin pago -----------------------------

    public function testAlCancelarSinPagoElCuponVuelveYSeReponeEnElCarro()
    {
        $this->assertTrue(KhipuEmbeddedRules::couponCanBeReleased(0, 0));
        $this->assertTrue(KhipuEmbeddedRules::couponCanBeReleased('0', '5000.00'));
        $this->assertTrue(KhipuEmbeddedRules::couponCanBeReleased(1, 0)); // porcentaje
        // Uso parcial por monto: pudo generar un cupón por el saldo.
        $this->assertFalse(KhipuEmbeddedRules::couponCanBeReleased('1', '5000.00'));

        $note = KhipuEmbeddedRules::couponsReleasedNote(array("Bienvenida\n10%", '<b>x</b>', ''));
        $this->assertStringContainsString('Bienvenida 10%, x, (sin nombre).', $note);
        $this->assertStringNotContainsString('<', $note);

        $module = self::file('khipupayment.php');
        // Solo en la cancelación del propio módulo, después de cambiar el estado.
        $this->assertSame(1, substr_count($module, '$this->releaseCartRulesOf($order);'));
        $cancel = substr($module, strpos($module, 'public function cancelOpenOrderOutcome('));
        $cancel = substr($cancel, 0, strpos($cancel, 'public function hookDisplayAdminAfterHeader'));
        $this->assertLessThan(strpos($cancel, '$this->releaseCartRulesOf($order);'), strpos($cancel, '$this->setCurrentOrderState('));
        // No hay hook de cambio de estado: las cancelaciones del comercio no pasan por acá.
        $this->assertStringNotContainsString('hookActionOrderStatusUpdate', $module);
        $this->assertStringNotContainsString('hookActionOrderStatusPostUpdate', $module);

        $release = substr($module, strpos($module, 'private function releaseCartRulesOf('), 2600);
        $this->assertStringContainsString("SET `quantity` = `quantity` + 1", $release);
        $this->assertStringContainsString("SET `deleted` = 1", $release);
        $this->assertStringContainsString('KhipuEmbeddedRules::couponCanBeReleased($rule->partial_use, $rule->reduction_amount)', $release);
        $this->assertStringContainsString('} catch (Throwable $e) {', $release);

        // El carro rehecho recupera los cupones, validados por el core.
        $restore = substr($module, strpos($module, 'public function restoreCartOf('), 1100);
        $this->assertStringContainsString("\$this->reapplyCartRulesOf(\$order, \$duplication['cart']);", $restore);
        $reapply = substr($module, strpos($module, 'private function reapplyCartRulesOf('), 1300);
        $this->assertStringContainsString('$rule->checkValidity($this->context, false, false)', $reapply);
        $this->assertStringContainsString('$cart->addCartRule((int) $rule->id);', $reapply);
    }

    // --- Compatibilidad con PrestaShop 1.7.0, 1.7.1 y 9 ----------------------

    public function testElPedidoSeCreaAunqueElCoreNoTengaLaSincronizacionDeStock()
    {
        $module = self::file('khipupayment.php');
        $this->assertStringContainsString("if (method_exists(\$stockManager, 'updatePhysicalProductQuantity')) {", $module);
        $this->assertStringNotContainsString('(new StockManager())->updatePhysicalProductQuantity(', $module);
    }

    public function testEnPrestaShop9LosAvisosSalenUnaVezPorPagina()
    {
        $module = self::file('khipupayment.php');
        // Las páginas heredadas del admin de la 9 no ejecutan
        // displayAdminAfterHeader; sí displayDashboardTop.
        $hook = substr($module, strpos($module, 'public function hookDisplayDashboardTop'), 400);
        $this->assertStringContainsString("if (version_compare(_PS_VERSION_, '9.0.0', '<')) {", $hook);
        $this->assertStringContainsString('return $this->renderAlertsOnce();', $hook);
        $once = substr($module, strpos($module, 'private function renderAlertsOnce'), 300);
        $this->assertStringContainsString('if (self::$alertsRendered) {', $once);
        // Sin propiedades dinámicas ni parámetros anulables implícitos (PHP 8.4).
        $this->assertStringContainsString('public $is_eu_compatible;', $module);
        $this->assertStringContainsString('?Shop $shop = null', $module);
    }

    public function testNadaLlamaDirectoALoQuePrestaShop9Quito()
    {
        foreach (array('khipupayment.php', 'KhipuPostBack.php', 'classes/KhipuCheckoutController.php',
            'controllers/front/validate.php', 'controllers/admin/AdminKhipuRefundController.php') as $file) {
            $source = self::file($file);
            $this->assertStringNotContainsString('Tools::displayPrice(', $source, $file);
            $this->assertStringNotContainsString('_PS_PRICE_COMPUTE_PRECISION_', $source, $file);
            $this->assertStringNotContainsString('Tools::displayDate(', $source, $file);
            $this->assertStringNotContainsString('display_column_left', $source, $file);
        }
        $this->assertStringContainsString("if (method_exists('StockAvailable', 'dependsOnStock')", self::file('khipupayment.php'));
    }

    public function testCompatElegirLaPrecisionYElFormatoSegunLoQueTengaElCore()
    {
        $compat = self::file('classes/KhipuCompat.php');
        $this->assertStringContainsString("if (defined('_PS_PRICE_COMPUTE_PRECISION_')) {", $compat);
        $this->assertStringContainsString("if (method_exists(\$context, 'getComputingPrecision')) {", $compat);
        $this->assertStringContainsString("if (method_exists('Tools', 'displayPrice')) {", $compat);
        $this->assertStringContainsString('Tools::getContextLocale($context)->formatPrice((float) $price, $iso)', $compat);
        $this->assertStringContainsString("'id_lang' === \$parameters[1]->getName()", $compat);
    }

    public function testCompatFunciones()
    {
        if (!defined('_PS_VERSION_')) {
            define('_PS_VERSION_', '8.1.7');
        }
        require_once dirname(__FILE__) . '/../classes/KhipuCompat.php';
        $this->assertSame('1500 CLP', KhipuCompat::plainAmount(1500, 'CLP'));
        $this->assertSame('10.5 PEN', KhipuCompat::plainAmount('10.50', 'PEN'));
        $this->assertSame('0 CLP', KhipuCompat::plainAmount(0, 'CLP'));
        $this->assertFalse(KhipuCompat::notifiesThroughController('1.7.0.6'));
        $this->assertFalse(KhipuCompat::notifiesThroughController('8.2.1'));
        $this->assertTrue(KhipuCompat::notifiesThroughController('9.0.0'));
        $this->assertTrue(KhipuCompat::notifiesThroughController('9.2.2'));
        $legacy = new class { public $display_column_left = true; public $display_column_right = true; };
        KhipuCompat::hideColumns($legacy);
        $this->assertFalse($legacy->display_column_left);
        $this->assertFalse($legacy->display_column_right);
        $modern = new stdClass();
        KhipuCompat::hideColumns($modern);
        $this->assertSame(array(), get_object_vars($modern));
    }

    public function testEnPrestaShop9LaNotificacionEntraPorUnControlador()
    {
        $checkout = self::file('classes/KhipuCheckoutController.php');
        $this->assertStringContainsString("'notify_url' => \$this->notifyUrl(),", $checkout);
        $this->assertStringContainsString("if (KhipuCompat::notifiesThroughController(_PS_VERSION_)) {", $checkout);
        $this->assertStringContainsString("getModuleLink(\$this->module->name, 'notify', array(), true)", $checkout);
        $this->assertStringContainsString("'modules/' . \$this->module->name . '/validate.php'", $checkout);
        $notify = self::file('controllers/front/notify.php');
        $this->assertStringContainsString('class KhipuPaymentNotifyModuleFrontController extends ModuleFrontController', $notify);
        $this->assertStringContainsString('$notify->init();', $notify);
        $this->assertStringContainsString("array('validate', 'notify')", self::file('khipupayment.php'));
        $this->assertStringContainsString("if (!defined('_PS_ADMIN_DIR_')) {", self::file('KhipuPostBack.php'));
    }

    public function testElCorreoDeApiKeyRechazadaSaleConLosDatosDeSuTienda()
    {
        $alerts = self::file('classes/KhipuAlerts.php');
        $this->assertStringContainsString('$idShop = Shop::getContextShopID(true);', $alerts);
        foreach (array('PS_SHOP_EMAIL', 'PS_LANG_DEFAULT', 'PS_SHOP_NAME') as $key) {
            $this->assertStringContainsString("Configuration::get('" . $key . "', null, null, \$idShop)", $alerts);
        }
        $mail = substr($alerts, strpos($alerts, 'private static function mailApiKeyRejected'), 1200);
        $this->assertStringContainsString("\$target['id_shop']", $mail);
    }

    public function testLaActualizacionDejaUnaTablaPorTiendaConAjustesPropios()
    {
        require_once dirname(__FILE__) . '/../upgrade/upgrade-4.5.3.php';
        $this->assertFalse(khipu_shop_needs_own_table(array('KHIPU_MERCHANTID' => false, 'KHIPU_TITLE' => false)));
        $this->assertTrue(khipu_shop_needs_own_table(array('KHIPU_MERCHANTID' => false, 'KHIPU_TITLE' => true)));
        $this->assertTrue(khipu_shop_needs_own_table(array('KHIPU_MERCHANTID' => true)));
        $this->assertSame(
            array('title', 'description', 'embedded', 'enabled', 'reviewed'),
            array_keys(khipu_legacy_setting_keys())
        );
        $script = self::file('upgrade/upgrade-4.5.3.php');
        $this->assertStringContainsString('if (!Shop::isFeatureActive()) {', $script);
        $this->assertStringContainsString('foreach (Shop::getShops(false) as $shop) {', $script);
        $this->assertStringContainsString("Configuration::updateValue('KHIPU_METHODS_TABLE', KhipuMethodsTable::encode(\$table), false, \$idGroup, \$idShop);", $script);
        $this->assertStringContainsString("Configuration::updateGlobalValue('KHIPU_METHODS_TABLE', KhipuMethodsTable::encode(\$table));", $script);
    }

    /** Vale igual en PHPUnit 8.5 y en las versiones siguientes. */
    private function assertMatches($pattern, $subject)
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'No calza ' . $pattern);
    }

    public function testLaNotificacionPorControladorNoLaFrenaElMantenimiento()
    {
        $notify = self::file('controllers/front/notify.php');
        $this->assertMatches('/protected function displayMaintenancePage\(\)\s*\{\s*\}/', $notify);
        $this->assertMatches('/protected function displayRestrictedCountryPage\(\)\s*\{\s*\}/', $notify);
    }

    public function testLaActualizacionRespetaLaTablaDelGrupoDeTiendas()
    {
        $script = self::file('upgrade/upgrade-4.5.3.php');
        $this->assertMatches(
            "/if \\(!Configuration::hasKey\\('KHIPU_METHODS_TABLE', null, null, \\\$idShop\\)\\s+&& Configuration::hasKey\\('KHIPU_METHODS_TABLE', null, \\\$idGroup, null\\)\\) \\{\\s+continue;/",
            $script
        );
        $this->assertStringContainsString('} catch (Throwable $e) {', self::file('classes/KhipuCompat.php'));
    }

    public function testElIconoDelMedioQuedaEnLaLineaDelTitulo()
    {
        $tpl = self::file('views/templates/hook/info.tpl');
        $label = 'label:has(> img[src*="/khipupayment/views/img/"])';
        $img = 'label > img[src*="/khipupayment/views/img/"]';
        $this->assertMatches('/' . preg_quote($label, '/') . ' \{\s+display: flex !important;/', $tpl);
        $this->assertMatches('/' . preg_quote($label, '/') . ' > span \{\s+min-width: 0;/', $tpl);
        $this->assertMatches('/' . preg_quote($img, '/') . ' \{[^}]*flex: 0 0 auto;[^}]*height: 36px !important;/', $tpl);
        $this->assertMatches('/@media \(max-width: 575px\) \{\s+' . preg_quote($img, '/') . ' \{\s+height: 28px !important;/', $tpl);
        $this->assertStringContainsString('{literal}', $tpl);
        // En el tema classic el radio flota: la fila entera pasa a flex para que el título no baje.
        $this->assertStringContainsString('.payment-option:has(> .custom-radio):has(> label > img[src*="/khipupayment/views/img/"]) {', $tpl);
        // Ninguna regla toca filas de otros medios de pago.
        preg_match_all('/^([^\s@{}][^{}]*)\{/m', substr($tpl, strpos($tpl, '<style>') + 7, strpos($tpl, '</style>') - strpos($tpl, '<style>') - 7), $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $selector) {
            $this->assertStringContainsString('/khipupayment/views/img/', $selector);
        }
    }
}
