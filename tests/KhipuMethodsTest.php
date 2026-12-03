<?php

use PHPUnit\Framework\TestCase;

class KhipuMethodsTest extends TestCase
{
    // --- label / composeTitle ----------------------------------------------

    public function testEtiquetaDeCadaMedioConocido()
    {
        $this->assertSame('Transferencia normal', KhipuMethods::label('REGULAR_TRANSFER'));
        $this->assertSame('Transferencia simplificada', KhipuMethods::label('SIMPLIFIED_TRANSFER'));
        $this->assertSame('LigoPay', KhipuMethods::label('LIGOPAY'));
        $this->assertSame('Pago por QR', KhipuMethods::label('NAVE'));
    }

    public function testEtiquetaDeUnIdDesconocidoEsElIdLegible()
    {
        $this->assertSame('X', KhipuMethods::label('X'));
        $this->assertSame('Algun medio nuevo', KhipuMethods::label('ALGUN_MEDIO_NUEVO'));
    }

    public function testTituloCompuestoUsaTituloYEtiqueta()
    {
        $this->assertSame('Khipu - LigoPay', KhipuMethods::composeTitle('Khipu', 'LIGOPAY'));
        $this->assertSame('Mi tienda - LigoPay', KhipuMethods::composeTitle('Mi tienda', 'LIGOPAY'));
        $this->assertSame('Khipu - Pago por QR', KhipuMethods::composeTitle('Khipu', 'NAVE'));
    }

    public function testTituloEnBlancoUsaKhipu()
    {
        $this->assertSame('Khipu - Transferencia normal', KhipuMethods::composeTitle('  ', 'REGULAR_TRANSFER'));
        $this->assertSame('Khipu - Transferencia normal', KhipuMethods::composeTitle('', 'REGULAR_TRANSFER'));
    }

    // --- accountMethodIds --------------------------------------------------

    public function testIdsDeLaCuentaSonUnicosEnOrdenYIncluyenLosDesconocidos()
    {
        $methods = array(
            array('id' => 'LIGOPAY'),
            array('id' => 'REGULAR_TRANSFER'),
            array('id' => 'LIGOPAY'),
            array('id' => 'OTRO'),
        );

        $this->assertSame(array('LIGOPAY', 'OTRO', 'REGULAR_TRANSFER'), KhipuMethods::accountMethodIds($methods));
    }

    public function testDirectDebitSeOmiteDeLosIdsDeLaCuenta()
    {
        // Respuesta real de una cuenta con débito directo activado.
        $methods = array(
            array('id' => 'REGULAR_TRANSFER', 'name' => 'REGULAR_TRANSFER', 'logo_url' => 'https://s3.amazonaws.com/x.png'),
            array('id' => 'DIRECT_DEBIT', 'name' => 'DIRECT_DEBIT', 'logo_url' => ''),
            array('id' => 'SIMPLIFIED_TRANSFER', 'name' => 'SIMPLIFIED_TRANSFER', 'logo_url' => 'https://s3.amazonaws.com/y.png'),
        );

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), KhipuMethods::accountMethodIds($methods));
        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), KhipuMethods::visibleMethodIds($methods, null));
    }

    public function testElementosSinIdOMalFormadosSeIgnoran()
    {
        $methods = array('x', array('nombre' => 'sin id'), array('id' => ''), array('id' => array('a')), array('id' => 'LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), KhipuMethods::accountMethodIds($methods));
    }

    public function testIdsDeLaCuentaConNullOVacioSonVacios()
    {
        $this->assertSame(array(), KhipuMethods::accountMethodIds(null));
        $this->assertSame(array(), KhipuMethods::accountMethodIds(array()));
    }

    // --- isSelected --------------------------------------------------------

    public function testSinSeleccionGuardadaSeOfreceTodo()
    {
        $this->assertTrue(KhipuMethods::isSelected('LIGOPAY', null));
        $this->assertTrue(KhipuMethods::isSelected('LIGOPAY', ''));
        $this->assertTrue(KhipuMethods::isSelected('LIGOPAY', 'basura'));
    }

    public function testSeleccionExplicitaEsPertenencia()
    {
        $this->assertFalse(KhipuMethods::isSelected('LIGOPAY', '[]'));
        $this->assertFalse(KhipuMethods::isSelected('LIGOPAY', '["REGULAR_TRANSFER"]'));
        $this->assertTrue(KhipuMethods::isSelected('LIGOPAY', '["LIGOPAY"]'));
    }

    // --- normalizeSelection ------------------------------------------------

    public function testNormalizarDejaSoloIdsDeLaCuentaSinDuplicados()
    {
        $this->assertSame(
            array('LIGOPAY'),
            KhipuMethods::normalizeSelection(array('LIGOPAY', 'HACK', 'LIGOPAY'), array('LIGOPAY', 'REGULAR_TRANSFER'))
        );
    }

    public function testNormalizarUnValorQueNoEsListaDaVacio()
    {
        $this->assertSame(array(), KhipuMethods::normalizeSelection('x', array('LIGOPAY')));
        $this->assertSame(array(), KhipuMethods::normalizeSelection(null, array('LIGOPAY')));
    }

    // --- embeddedAvailable -------------------------------------------------

    public function testEmbebidoDisponibleConAlMenosUnMedioDeKhipuWeb()
    {
        $this->assertTrue(KhipuMethods::embeddedAvailable(array(array('id' => 'SIMPLIFIED_TRANSFER'))));
        // Perú: LigoPay sin simplificada. Argentina: NAVE.
        $this->assertTrue(KhipuMethods::embeddedAvailable(array(array('id' => 'LIGOPAY'))));
        $this->assertTrue(KhipuMethods::embeddedAvailable(array(array('id' => 'NAVE'))));
        $this->assertTrue(KhipuMethods::embeddedAvailable(array(array('id' => 'REGULAR_TRANSFER'), array('id' => 'LIGOPAY'))));
    }

    public function testEmbebidoNoDisponibleConSoloTransferenciaNormal()
    {
        $this->assertFalse(KhipuMethods::embeddedAvailable(array(array('id' => 'REGULAR_TRANSFER'))));
        // El débito directo no se ofrece y un medio desconocido no está en Khipu Web.
        $this->assertFalse(KhipuMethods::embeddedAvailable(array(array('id' => 'REGULAR_TRANSFER'), array('id' => 'DIRECT_DEBIT'), array('id' => 'OTRO'))));
        $this->assertFalse(KhipuMethods::embeddedAvailable(array()));
        $this->assertFalse(KhipuMethods::embeddedAvailable(null));
    }

    // --- opensInKhipuWeb ---------------------------------------------------

    public function testSimplificadaLigoPayYNaveSeAbrenEnKhipuWeb()
    {
        $this->assertTrue(KhipuMethods::opensInKhipuWeb('SIMPLIFIED_TRANSFER'));
        $this->assertTrue(KhipuMethods::opensInKhipuWeb('LIGOPAY'));
        $this->assertTrue(KhipuMethods::opensInKhipuWeb('NAVE'));
    }

    public function testLaTransferenciaNormalSiempreRedirige()
    {
        // Khipu confirmó que no está en Khipu Web embebido.
        $this->assertFalse(KhipuMethods::opensInKhipuWeb('REGULAR_TRANSFER'));
    }

    public function testUnValorQueNoEsUnMedioConocidoNoSeAbreEnKhipuWeb()
    {
        // `method` llega por la URL de resume: puede ser cualquier cosa.
        $this->assertFalse(KhipuMethods::opensInKhipuWeb('OTRO'));
        $this->assertFalse(KhipuMethods::opensInKhipuWeb('ligopay'));
        $this->assertFalse(KhipuMethods::opensInKhipuWeb(''));
        $this->assertFalse(KhipuMethods::opensInKhipuWeb(false));
        $this->assertFalse(KhipuMethods::opensInKhipuWeb(null));
        $this->assertFalse(KhipuMethods::opensInKhipuWeb(array('LIGOPAY')));
    }

    // --- urlKey ------------------------------------------------------------

    public function testCadaMedioTieneSuUrlPropia()
    {
        $this->assertSame('transfer_url', KhipuMethods::urlKey('REGULAR_TRANSFER'));
        $this->assertSame('simplified_transfer_url', KhipuMethods::urlKey('SIMPLIFIED_TRANSFER'));
        $this->assertSame('ligopay_url', KhipuMethods::urlKey('LIGOPAY'));
        $this->assertSame('nave_url', KhipuMethods::urlKey('NAVE'));
    }

    public function testUnMedioSinControladorNoTieneUrl()
    {
        $this->assertNull(KhipuMethods::urlKey('OTRO'));
        $this->assertNull(KhipuMethods::urlKey(null));
        $this->assertNull(KhipuMethods::urlKey(array('LIGOPAY')));
    }

    public function testTodoMedioConFilaTieneUrlPropia()
    {
        foreach (array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE') as $id) {
            $this->assertSame(array($id), KhipuMethods::visibleMethodIds(array(array('id' => $id)), null));
            $this->assertNotNull(KhipuMethods::urlKey($id), $id);
        }

        // La URL de LigoPay no es la de la simplificada.
        $payment = array('simplified_transfer_url' => 'https://khipu.com/s', 'ligopay_url' => 'https://khipu.com/l');
        $this->assertSame('https://khipu.com/l', KhipuApi::selectRedirectUrl($payment, KhipuMethods::urlKey('LIGOPAY')));
    }

    // --- mandatoryPaymentMethod --------------------------------------------

    public function testElMedioObligatorioEsElDeLaFilaElegida()
    {
        $this->assertSame('SIMPLIFIED_TRANSFER', KhipuMethods::mandatoryPaymentMethod('SIMPLIFIED_TRANSFER'));
        $this->assertSame('LIGOPAY', KhipuMethods::mandatoryPaymentMethod('LIGOPAY'));
        $this->assertSame('NAVE', KhipuMethods::mandatoryPaymentMethod('NAVE'));
    }

    public function testLaTransferenciaNormalNoMandaMedioObligatorio()
    {
        // Con el parámetro, en Perú un cobro de 500 PEN o menos quedaba sin
        // medios; sin él avanza.
        $this->assertNull(KhipuMethods::mandatoryPaymentMethod('REGULAR_TRANSFER'));
    }

    public function testQueMediosNoMandanElMedioObligatorioEsUnaSolaLista()
    {
        $list = new ReflectionProperty('KhipuMethods', 'withoutMandatory');
        $list->setAccessible(true);
        $before = $list->getValue();
        $this->assertSame(array('REGULAR_TRANSFER'), $before);

        // Volver a mandarlo es vaciar la lista.
        $list->setValue(null, array());
        try {
            $this->assertSame('REGULAR_TRANSFER', KhipuMethods::mandatoryPaymentMethod('REGULAR_TRANSFER'));
            // El resto no cambia.
            $this->assertSame('LIGOPAY', KhipuMethods::mandatoryPaymentMethod('LIGOPAY'));
        } finally {
            $list->setValue(null, $before);
        }
    }

    public function testSinMedioConocidoNoSeMandaMedioObligatorio()
    {
        $this->assertNull(KhipuMethods::mandatoryPaymentMethod('OTRO'));
        $this->assertNull(KhipuMethods::mandatoryPaymentMethod(''));
        $this->assertNull(KhipuMethods::mandatoryPaymentMethod(null));
        // Un solo medio: nunca una lista.
        $this->assertNull(KhipuMethods::mandatoryPaymentMethod(array('LIGOPAY', 'REGULAR_TRANSFER')));
    }

    // --- tope de LigoPay ---------------------------------------------------

    public function testElTopeDeLigoPayEsDe500Soles()
    {
        $this->assertSame(500, KhipuMethods::LIGOPAY_MAX_PEN);
    }

    public function testLigoPaySeOfreceHastaElTope()
    {
        $this->assertTrue(KhipuMethods::acceptsAmount('LIGOPAY', 1, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('LIGOPAY', 499.99, 'PEN'));
        // El borde no está confirmado con Khipu: 500,00 exactos se permiten.
        $this->assertTrue(KhipuMethods::acceptsAmount('LIGOPAY', 500, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('LIGOPAY', '500.00', 'PEN'));
    }

    public function testLigoPayNoSeOfreceSobreElTope()
    {
        $this->assertFalse(KhipuMethods::acceptsAmount('LIGOPAY', 500.01, 'PEN'));
        $this->assertFalse(KhipuMethods::acceptsAmount('LIGOPAY', 501, 'PEN'));
        $this->assertFalse(KhipuMethods::acceptsAmount('LIGOPAY', '1200.50', 'pen'));
    }

    public function testLosRangosPorMontoSoloAplicanALigoPayYALaNormalEnSoles()
    {
        $this->assertTrue(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', 100000, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('SIMPLIFIED_TRANSFER', 100000, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('SIMPLIFIED_TRANSFER', 1, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('NAVE', 100000, 'ARS'));
        // Los montos están dados en soles: en otra moneda no se inventa una conversión.
        $this->assertTrue(KhipuMethods::acceptsAmount('LIGOPAY', 100000, 'USD'));
    }

    public function testSobreElTopeLaFilaDeLigoPayDesapareceYElRestoQueda()
    {
        $visible = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER');

        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY'),
            KhipuMethods::payableMethodIds($visible, 500, 'PEN')
        );
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'),
            KhipuMethods::payableMethodIds($visible, 500.01, 'PEN')
        );
        // Una cuenta con solo LigoPay se queda sin filas de Khipu para ese carro.
        $this->assertSame(array(), KhipuMethods::payableMethodIds(array('LIGOPAY'), 900, 'PEN'));
        $this->assertSame(array(), KhipuMethods::payableMethodIds(array(), 900, 'PEN'));
    }

    // --- corte de la transferencia normal en soles ---------------------------

    public function testElCorteDeLaNormalEsDe500SolesYNoIncluyeElBorde()
    {
        $this->assertSame(500, KhipuMethods::REGULAR_MIN_PEN);
        $this->assertFalse(KhipuMethods::REGULAR_MIN_PEN_INCLUSIVE);
        $this->assertTrue(KhipuMethods::LIGOPAY_MAX_PEN_INCLUSIVE);
    }

    public function testLaNormalEnSolesSoloSeOfreceSobre500()
    {
        $this->assertFalse(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', 1, 'PEN'));
        $this->assertFalse(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', 499.99, 'PEN'));
        // Borde confirmado por Khipu: 500,00 exactos no.
        $this->assertFalse(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', 500, 'PEN'));
        $this->assertFalse(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', '500.00', 'pen'));
        $this->assertTrue(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', 500.01, 'PEN'));
        $this->assertTrue(KhipuMethods::acceptsAmount('REGULAR_TRANSFER', '1200.50', 'PEN'));
    }

    public function testEn499_500Y500_01QuedaExactamenteUnoDeLosDosMedios()
    {
        $cases = array(
            '499.99' => array('LIGOPAY'),
            '500.00' => array('LIGOPAY'),
            '500.01' => array('REGULAR_TRANSFER'),
        );
        foreach ($cases as $amount => $expected) {
            $this->assertSame(
                $expected,
                KhipuMethods::payableMethodIds(array('LIGOPAY', 'REGULAR_TRANSFER'), $amount, 'PEN'),
                'PEN ' . $amount
            );
        }
    }

    public function testLasDosConstantesNoDejanHuecoNiSolapeEnElBorde()
    {
        // Khipu deja un solo medio de los dos para cada monto: cambiar el borde
        // tiene que mover las dos líneas juntas.
        $this->assertSame(KhipuMethods::LIGOPAY_MAX_PEN, KhipuMethods::REGULAR_MIN_PEN);
        $this->assertNotSame(KhipuMethods::LIGOPAY_MAX_PEN_INCLUSIVE, KhipuMethods::REGULAR_MIN_PEN_INCLUSIVE);
        foreach (array(0.01, 499.99, 500, 500.01, 10000) as $amount) {
            $this->assertNotSame(
                KhipuMethods::acceptsAmount('LIGOPAY', $amount, 'PEN'),
                KhipuMethods::acceptsAmount('REGULAR_TRANSFER', $amount, 'PEN'),
                'PEN ' . $amount
            );
        }
    }

    public function testEnPesosChilenosYArgentinosNadaCambiaPorMonto()
    {
        foreach (array('CLP', 'ARS') as $currency) {
            foreach (array(1, 499.99, 500, 500.01, 1000000) as $amount) {
                foreach (array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE') as $id) {
                    $this->assertTrue(KhipuMethods::acceptsAmount($id, $amount, $currency), "$id $currency $amount");
                }
            }
        }
        $all = array('SIMPLIFIED_TRANSFER', 'NAVE', 'REGULAR_TRANSFER');
        $this->assertSame($all, KhipuMethods::payableMethodIds($all, 500, 'CLP'));
        $this->assertSame($all, KhipuMethods::payableMethodIds($all, 300, 'ARS'));
    }

    public function testUnaCuentaSimplificadaMasNormalEnSolesPierdeLaNormalHasta500()
    {
        // El corte no depende de que la cuenta tenga LigoPay.
        // Cuenta peruana con simplificada y normal, 300 soles: solo la simplificada.
        $visible = array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER');
        $this->assertSame(array('SIMPLIFIED_TRANSFER'), KhipuMethods::payableMethodIds($visible, 300, 'PEN'));
        $this->assertSame(array('SIMPLIFIED_TRANSFER'), KhipuMethods::payableMethodIds($visible, 500, 'PEN'));
        $this->assertSame($visible, KhipuMethods::payableMethodIds($visible, 500.01, 'PEN'));
        // Con solo transferencia normal, hasta 500 no queda ninguna fila de Khipu.
        $this->assertSame(array(), KhipuMethods::payableMethodIds(array('REGULAR_TRANSFER'), 499.99, 'PEN'));
    }

    // --- mensaje de la guarda -----------------------------------------------

    public function testElMensajeDeLaGuardaDiceElRangoDeCadaMedio()
    {
        $this->assertSame(
            'LigoPay solo acepta pagos de hasta S/ 500,00. Para el total de tu compra, elige otro medio de pago.',
            KhipuMethods::amountOutOfRangeMessage('LIGOPAY')
        );
        $this->assertSame(
            'La transferencia normal solo está disponible para compras de más de S/ 500,00. '
                . 'Para el total de tu compra, elige otro medio de pago.',
            KhipuMethods::amountOutOfRangeMessage('REGULAR_TRANSFER')
        );
        $this->assertNull(KhipuMethods::amountOutOfRangeMessage('SIMPLIFIED_TRANSFER'));
        $this->assertNull(KhipuMethods::amountOutOfRangeMessage('NAVE'));
        $this->assertNull(KhipuMethods::amountOutOfRangeMessage(null));
    }

    // --- orden de visualización ---------------------------------------------

    private function ids(array $ids)
    {
        return array_map(function ($id) {
            return array('id' => $id);
        }, $ids);
    }

    public function testConSoloSimplificadaYNormalLaSimplificadaVaPrimero()
    {
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER')))
        );
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER')))
        );
    }

    public function testLosDemasMediosQuedanEnMedioEnElOrdenDeKhipu()
    {
        // "x simplificada manual" -> "simplificada x manual"
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('LIGOPAY', 'SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER')))
        );
        // La normal primero y la simplificada última en la respuesta: se invierten sin tocar el medio del centro.
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('REGULAR_TRANSFER', 'LIGOPAY', 'SIMPLIFIED_TRANSFER')))
        );
        // Varios en el centro conservan su orden relativo.
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'B', 'LIGOPAY', 'A', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('B', 'REGULAR_TRANSFER', 'LIGOPAY', 'SIMPLIFIED_TRANSFER', 'A')))
        );
    }

    public function testLasDosReglasSonIndependientes()
    {
        // Sin simplificada: la normal igual va al final.
        $this->assertSame(
            array('LIGOPAY', 'REGULAR_TRANSFER'),
            KhipuMethods::accountMethodIds($this->ids(array('REGULAR_TRANSFER', 'LIGOPAY')))
        );
        // Sin normal: la simplificada igual va primero.
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY'),
            KhipuMethods::accountMethodIds($this->ids(array('LIGOPAY', 'SIMPLIFIED_TRANSFER')))
        );
        // Un solo medio.
        $this->assertSame(array('REGULAR_TRANSFER'), KhipuMethods::accountMethodIds($this->ids(array('REGULAR_TRANSFER'))));
    }

    public function testElOrdenTambienSeAplicaALasFilasDelCheckout()
    {
        $methods = $this->ids(array('REGULAR_TRANSFER', 'LIGOPAY', 'SIMPLIFIED_TRANSFER', 'DIRECT_DEBIT'));

        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'),
            KhipuMethods::visibleMethodIds($methods, null)
        );
        // Con una selección guardada el orden es el mismo, solo con los marcados.
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'),
            KhipuMethods::visibleMethodIds($methods, '["REGULAR_TRANSFER","SIMPLIFIED_TRANSFER"]')
        );
    }

    // --- visibleMethodIds --------------------------------------------------

    public function testUnMedioSinControladorMarcadoNoGeneraFila()
    {
        $methods = array(array('id' => 'REGULAR_TRANSFER'), array('id' => 'ALGUN_MEDIO_NUEVO'));

        $this->assertSame(array('ALGUN_MEDIO_NUEVO', 'REGULAR_TRANSFER'), KhipuMethods::accountMethodIds($methods));
        $this->assertSame(array('REGULAR_TRANSFER'), KhipuMethods::visibleMethodIds($methods, null));
        $this->assertSame(array('REGULAR_TRANSFER'), KhipuMethods::visibleMethodIds($methods, '["REGULAR_TRANSFER","ALGUN_MEDIO_NUEVO"]'));
    }


    public function testVisiblesSonLosDeLaCuentaQueEstanSeleccionados()
    {
        $methods = array(array('id' => 'REGULAR_TRANSFER'), array('id' => 'LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), KhipuMethods::visibleMethodIds($methods, '["LIGOPAY"]'));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), KhipuMethods::visibleMethodIds($methods, null));
        $this->assertSame(array(), KhipuMethods::visibleMethodIds($methods, '[]'));
    }

    public function testElQrDeArgentinaTieneFilaJuntoALaSimplificada()
    {
        $methods = array(array('id' => 'NAVE'), array('id' => 'SIMPLIFIED_TRANSFER'));

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'NAVE'), KhipuMethods::visibleMethodIds($methods, null));
        $this->assertSame(array('NAVE'), KhipuMethods::visibleMethodIds($methods, '["NAVE"]'));
    }

    // --- credentialsChanged ------------------------------------------------

    public function testCredencialesIgualesNoCuentanComoCambio()
    {
        $this->assertFalse(KhipuMethods::credentialsChanged('k', 'm', 'k', 'm'));
        $this->assertFalse(KhipuMethods::credentialsChanged('k', 'm', ' k ', 'm '));
        $this->assertFalse(KhipuMethods::credentialsChanged(false, false, '', ''));
    }

    public function testCambiarApiKeyOCobradorEsCambio()
    {
        $this->assertTrue(KhipuMethods::credentialsChanged('k', 'm', 'k2', 'm'));
        $this->assertTrue(KhipuMethods::credentialsChanged('k', 'm', 'k', 'm2'));
        $this->assertTrue(KhipuMethods::credentialsChanged(false, false, 'k', 'm'));
    }

    public function testUnCampoAusenteNoCuentaComoCambio()
    {
        $this->assertFalse(KhipuMethods::credentialsChanged('k', 'm', null, null));
        $this->assertFalse(KhipuMethods::credentialsChanged('k', 'm', 'k', null));
        $this->assertTrue(KhipuMethods::credentialsChanged('k', 'm', null, 'm2'));
    }
}
