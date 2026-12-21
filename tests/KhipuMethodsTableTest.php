<?php

use PHPUnit\Framework\TestCase;

/**
 * Tabla de medios de pago (4.5.3): lógica pura de KhipuMethodsTable.
 */
class KhipuMethodsTableTest extends TestCase
{
    const M = '510942';

    private function ids()
    {
        return array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER');
    }

    // --- leer y guardar -----------------------------------------------------------

    public function testSinTablaOConJsonInvalidoEsComoNoTenerla()
    {
        foreach (array(false, null, '', 'no json', '[]', '{"merchant_id":"1"}', '{"methods":"x"}') as $raw) {
            $this->assertNull(KhipuMethodsTable::decode($raw), var_export($raw, true));
        }
    }

    public function testAlLeerSeCompletaYSeCorrigeCadaFila()
    {
        $table = KhipuMethodsTable::decode(json_encode(array(
            'merchant_id' => 510942,
            'methods' => array(
                'SIMPLIFIED_TRANSFER' => array('active' => true, 'title' => '', 'mode' => 'embedded'),
                // La transferencia normal no se abre en Khipu Web: redirección aunque diga otra cosa.
                'REGULAR_TRANSFER' => array('active' => 'yes', 'title' => 'Normal', 'mode' => 'embedded', 'new' => false),
                'LIGOPAY' => array('active' => false, 'mode' => 'otro', 'new' => true, 'description' => ''),
                'MALO' => 'no es fila',
            ),
        )));

        $this->assertSame('510942', $table['merchant_id']);
        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER', 'LIGOPAY'), array_keys($table['methods']));
        $this->assertSame(array(
            'active' => true,
            'title' => 'Khipu - Transferencia simplificada',
            'description' => 'Paga con tu banco',
            'mode' => 'embedded',
        ), $table['methods']['SIMPLIFIED_TRANSFER']);
        // Solo true es activo; `new` solo existe si es true.
        $this->assertFalse($table['methods']['REGULAR_TRANSFER']['active']);
        $this->assertSame('redirect', $table['methods']['REGULAR_TRANSFER']['mode']);
        $this->assertArrayNotHasKey('new', $table['methods']['REGULAR_TRANSFER']);
        // Un modo inválido queda en redirección; una descripción vacía se respeta.
        $this->assertSame('redirect', $table['methods']['LIGOPAY']['mode']);
        $this->assertSame('', $table['methods']['LIGOPAY']['description']);
        $this->assertTrue($table['methods']['LIGOPAY']['new']);
    }

    public function testGuardarYLeerDevuelveLaMismaTabla()
    {
        $table = KhipuMethodsTable::merge(
            KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M),
            $this->ids(),
            self::M
        );

        $this->assertSame($table, KhipuMethodsTable::decode(KhipuMethodsTable::encode($table)));
        // Una tabla sin filas se guarda como objeto, no como lista.
        $this->assertSame('{"merchant_id":"1","methods":{}}', KhipuMethodsTable::encode(array('merchant_id' => '1', 'methods' => array())));
    }

    public function testLaTablaEsDeLaCuentaSiCoincideElMerchantSinEspacios()
    {
        $table = KhipuMethodsTable::firstConnection(array(), ' 510942 ');

        $this->assertTrue(KhipuMethodsTable::isFor($table, '510942 '));
        $this->assertFalse(KhipuMethodsTable::isFor($table, '510943'));
        $this->assertFalse(KhipuMethodsTable::isFor($table, ''));
        $this->assertFalse(KhipuMethodsTable::isFor(null, '510942'));
    }

    // --- primera conexión y fusión con la cuenta ---------------------------------

    public function testPrimeraConexionTodoActivoSinMarcaYConLosValoresPorDefecto()
    {
        $table = KhipuMethodsTable::firstConnection($this->ids(), self::M);

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'), KhipuMethodsTable::activeIds($table, $this->ids()));
        $this->assertFalse(KhipuMethodsTable::hasNew($table, $this->ids()));
        $this->assertSame('Khipu - Transferencia simplificada', KhipuMethodsTable::title($table, 'SIMPLIFIED_TRANSFER'));
        $this->assertSame('Khipu - LigoPay', KhipuMethodsTable::title($table, 'LIGOPAY'));
        $this->assertSame('Khipu - Transferencia normal', KhipuMethodsTable::title($table, 'REGULAR_TRANSFER'));
        $this->assertSame('Paga con tu banco', KhipuMethodsTable::description($table, 'LIGOPAY'));
        $this->assertTrue(KhipuMethodsTable::isEmbedded($table, 'SIMPLIFIED_TRANSFER'));
        $this->assertTrue(KhipuMethodsTable::isEmbedded($table, 'LIGOPAY'));
        $this->assertFalse(KhipuMethodsTable::isEmbedded($table, 'REGULAR_TRANSFER'));
    }

    public function testConTablaDeOtraCuentaSeEmpiezaDeCero()
    {
        $old = KhipuMethodsTable::applyEdits(
            KhipuMethodsTable::firstConnection($this->ids(), '111'),
            array('LIGOPAY' => array('active' => '0')),
            array('LIGOPAY')
        );

        $table = KhipuMethodsTable::merge($old, $this->ids(), self::M);

        $this->assertSame(self::M, $table['merchant_id']);
        $this->assertSame($this->ids(), KhipuMethodsTable::activeIds($table, $this->ids()));
    }

    public function testUnMedioNuevoEntraApagadoYMarcadoSinTocarLoConfigurado()
    {
        $saved = KhipuMethodsTable::applyEdits(
            KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M),
            array('SIMPLIFIED_TRANSFER' => array('active' => '1', 'title' => 'Paga con tu banco', 'mode' => 'redirect')),
            array('SIMPLIFIED_TRANSFER')
        );

        $table = KhipuMethodsTable::merge($saved, $this->ids(), self::M);

        $this->assertSame(array('SIMPLIFIED_TRANSFER'), KhipuMethodsTable::activeIds($table, $this->ids()));
        $this->assertTrue(KhipuMethodsTable::hasNew($table, $this->ids()));
        $this->assertSame('Paga con tu banco', KhipuMethodsTable::title($table, 'SIMPLIFIED_TRANSFER'));
        $this->assertFalse(KhipuMethodsTable::isEmbedded($table, 'SIMPLIFIED_TRANSFER'));
        // El QR nuevo nace embebido aunque la simplificada esté en redirección.
        $this->assertTrue($table['methods']['LIGOPAY']['new']);
        $this->assertSame('embedded', $table['methods']['LIGOPAY']['mode']);
        $this->assertSame('redirect', $table['methods']['REGULAR_TRANSFER']['mode']);
    }

    public function testUnMedioQueDesapareceYVuelveConservaSuFila()
    {
        $saved = KhipuMethodsTable::applyEdits(
            KhipuMethodsTable::firstConnection($this->ids(), self::M),
            array('LIGOPAY' => array('active' => '1', 'title' => 'QR Ligo', 'mode' => 'redirect')),
            array('LIGOPAY')
        );

        // La cuenta deja de informar LigoPay: no se ofrece, pero la fila queda.
        $without = KhipuMethodsTable::merge($saved, array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), self::M);
        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'), KhipuMethodsTable::activeIds($without, array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER')));
        $this->assertArrayHasKey('LIGOPAY', $without['methods']);

        // Vuelve como estaba, no como nuevo.
        $back = KhipuMethodsTable::merge($without, $this->ids(), self::M);
        $this->assertSame($this->ids(), KhipuMethodsTable::activeIds($back, $this->ids()));
        $this->assertSame('QR Ligo', KhipuMethodsTable::title($back, 'LIGOPAY'));
        $this->assertFalse(KhipuMethodsTable::isEmbedded($back, 'LIGOPAY'));
    }

    // --- ediciones del panel ------------------------------------------------------

    public function testSoloUnoEsActivoYGuardarQuitaLaMarcaDeLoMostrado()
    {
        $table = KhipuMethodsTable::merge(
            KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M),
            $this->ids(),
            self::M
        );

        $edited = KhipuMethodsTable::applyEdits($table, array(
            'SIMPLIFIED_TRANSFER' => array('active' => '0'),
            'LIGOPAY' => array('active' => '1'),
        ), array('SIMPLIFIED_TRANSFER', 'LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), KhipuMethodsTable::activeIds($edited, $this->ids()));
        $this->assertArrayNotHasKey('new', $edited['methods']['LIGOPAY']);
        // La normal no se mostró (llegó después de abrir la página): sigue nueva.
        $this->assertTrue($edited['methods']['REGULAR_TRANSFER']['new']);

        // Guardar sin activar también quita la marca: queda apagado.
        $kept = KhipuMethodsTable::applyEdits($table, array('LIGOPAY' => array('active' => '0')), array('LIGOPAY'));
        $this->assertFalse($kept['methods']['LIGOPAY']['active']);
        $this->assertArrayNotHasKey('new', $kept['methods']['LIGOPAY']);

        foreach (array('true', 'on', 1, true, '') as $value) {
            $other = KhipuMethodsTable::applyEdits($table, array('SIMPLIFIED_TRANSFER' => array('active' => $value)), array('SIMPLIFIED_TRANSFER'));
            $this->assertFalse($other['methods']['SIMPLIFIED_TRANSFER']['active'], var_export($value, true));
        }
    }

    public function testElNombreVaSinHtmlRecortadoYVacioConservaElGuardado()
    {
        $table = KhipuMethodsTable::firstConnection($this->ids(), self::M);
        $edit = function ($title) use ($table) {
            $t = KhipuMethodsTable::applyEdits($table, array('LIGOPAY' => array('active' => '1', 'title' => $title)), array('LIGOPAY'));

            return KhipuMethodsTable::title($t, 'LIGOPAY');
        };

        $this->assertSame('Paga con QR', $edit('  Paga   con <b>QR</b> '));
        $this->assertSame('Khipu - LigoPay', $edit('   '));
        $this->assertSame('Khipu - LigoPay', $edit('<script></script>'));
        // 120 caracteres, contando letras con tilde como una.
        $long = str_repeat('á', 130);
        $this->assertSame(str_repeat('á', 120), $edit($long));
        $this->assertSame(120, KhipuMethodsTable::TITLE_MAX);
        // Sin el campo (fila apagada) queda lo guardado.
        $t = KhipuMethodsTable::applyEdits($table, array('LIGOPAY' => array('active' => '0')), array('LIGOPAY'));
        $this->assertSame('Khipu - LigoPay', KhipuMethodsTable::title($t, 'LIGOPAY'));
    }

    public function testLaDescripcionVaciaSeGuardaYAusenteSeConserva()
    {
        $table = KhipuMethodsTable::firstConnection($this->ids(), self::M);

        $empty = KhipuMethodsTable::applyEdits($table, array('LIGOPAY' => array('active' => '1', 'description' => ' ')), array('LIGOPAY'));
        $this->assertSame('', KhipuMethodsTable::description($empty, 'LIGOPAY'));

        $other = KhipuMethodsTable::applyEdits($table, array('LIGOPAY' => array('active' => '1', 'description' => 'Paga con <i>Yape</i>')), array('LIGOPAY'));
        $this->assertSame('Paga con Yape', KhipuMethodsTable::description($other, 'LIGOPAY'));

        $absent = KhipuMethodsTable::applyEdits($other, array('LIGOPAY' => array('active' => '0')), array('LIGOPAY'));
        $this->assertSame('Paga con Yape', KhipuMethodsTable::description($absent, 'LIGOPAY'));
    }

    public function testElModoSoloSeEligeEnLosMediosDeKhipuWeb()
    {
        $table = KhipuMethodsTable::firstConnection($this->ids(), self::M);

        $t = KhipuMethodsTable::applyEdits($table, array(
            'SIMPLIFIED_TRANSFER' => array('active' => '1', 'mode' => 'redirect'),
            'LIGOPAY' => array('active' => '1', 'mode' => 'raro'),
            'REGULAR_TRANSFER' => array('active' => '1', 'mode' => 'embedded'),
        ), $this->ids());

        $this->assertFalse(KhipuMethodsTable::isEmbedded($t, 'SIMPLIFIED_TRANSFER'));
        // Un modo inválido conserva el guardado.
        $this->assertTrue(KhipuMethodsTable::isEmbedded($t, 'LIGOPAY'));
        $this->assertSame('redirect', $t['methods']['REGULAR_TRANSFER']['mode']);

        // Sin el campo (fila apagada) también se conserva.
        $back = KhipuMethodsTable::applyEdits($t, array('SIMPLIFIED_TRANSFER' => array('active' => '0')), array('SIMPLIFIED_TRANSFER'));
        $this->assertSame('redirect', $back['methods']['SIMPLIFIED_TRANSFER']['mode']);
    }

    public function testNoSeInventanFilasNiSeAceptaBasura()
    {
        $table = KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M);

        $this->assertSame($table, KhipuMethodsTable::applyEdits($table, array('OTRO' => array('active' => '1')), array('OTRO')));
        $this->assertSame($table, KhipuMethodsTable::applyEdits($table, 'x', 'y'));
        $this->assertSame($table, KhipuMethodsTable::applyEdits($table, array('SIMPLIFIED_TRANSFER' => array('active' => '0')), array()));
        // Un campo que llega como arreglo no se toma.
        $t = KhipuMethodsTable::applyEdits($table, array('SIMPLIFIED_TRANSFER' => array(
            'active' => '1', 'title' => array('x'), 'description' => array('y'), 'mode' => array('redirect'),
        )), array('SIMPLIFIED_TRANSFER'));
        $this->assertSame($table, $t);
    }

    // --- lo que ve el checkout ----------------------------------------------------

    public function testSeOfrecenLosActivosEnElOrdenDeLaCuenta()
    {
        $table = KhipuMethodsTable::firstConnection(array('REGULAR_TRANSFER', 'NAVE', 'SIMPLIFIED_TRANSFER'), self::M);

        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'NAVE', 'REGULAR_TRANSFER'),
            KhipuMethodsTable::activeIds($table, array('SIMPLIFIED_TRANSFER', 'NAVE', 'REGULAR_TRANSFER'))
        );
        // Todo apagado: Khipu no aparece.
        $off = KhipuMethodsTable::applyEdits($table, array(), array('REGULAR_TRANSFER', 'NAVE', 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(array(), KhipuMethodsTable::activeIds($off, array('SIMPLIFIED_TRANSFER', 'NAVE', 'REGULAR_TRANSFER')));
        $this->assertSame(array(), KhipuMethodsTable::activeIds(null, array('SIMPLIFIED_TRANSFER')));
    }

    public function testSinFilaSeUsanLosValoresPorDefecto()
    {
        $this->assertSame('Khipu - Pago por QR', KhipuMethodsTable::title(null, 'NAVE'));
        $this->assertSame('Paga con tu banco', KhipuMethodsTable::description(null, 'NAVE'));
        $this->assertFalse(KhipuMethodsTable::isEmbedded(null, 'NAVE'));
    }

    public function testElTextoMigradoLargoNoSeRecortaAlLeerloNiAlGuardarElPanel()
    {
        // «{Título} - {Medio}» de una tienda 4.5.2 con título largo: 130 caracteres.
        $legacy = array('title' => str_repeat('Paga con Khipu ', 7) . 'ya', 'description' => str_repeat('d', 300), 'enabled' => '["SIMPLIFIED_TRANSFER"]');
        $migrated = KhipuMethodsTable::migrate(array('SIMPLIFIED_TRANSFER'), self::M, $legacy);
        $title = KhipuMethodsTable::title($migrated, 'SIMPLIFIED_TRANSFER');
        $this->assertGreaterThan(KhipuMethodsTable::TITLE_MAX, strlen($title));

        // Guardada y vuelta a leer (lo que hace cada carga del checkout).
        $read = KhipuMethodsTable::decode(KhipuMethodsTable::encode($migrated));
        $this->assertSame($title, KhipuMethodsTable::title($read, 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(str_repeat('d', 300), $read['methods']['SIMPLIFIED_TRANSFER']['description']);

        // El panel reenvía el texto tal cual: se conserva entero.
        $row = $read['methods']['SIMPLIFIED_TRANSFER'];
        $saved = KhipuMethodsTable::applyEdits(
            $read,
            array('SIMPLIFIED_TRANSFER' => array('active' => '1', 'title' => $row['title'], 'description' => $row['description'])),
            array('SIMPLIFIED_TRANSFER')
        );
        $again = KhipuMethodsTable::decode(KhipuMethodsTable::encode($saved));
        $this->assertSame($title, KhipuMethodsTable::title($again, 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(str_repeat('d', 300), $again['methods']['SIMPLIFIED_TRANSFER']['description']);

        // Si el comercio lo cambia, vale el límite del panel.
        $edited = KhipuMethodsTable::applyEdits(
            $read,
            array('SIMPLIFIED_TRANSFER' => array('active' => '1', 'title' => $row['title'] . ' x')),
            array('SIMPLIFIED_TRANSFER')
        );
        $this->assertSame(KhipuMethodsTable::TITLE_MAX, strlen(KhipuMethodsTable::title($edited, 'SIMPLIFIED_TRANSFER')));
    }

    public function testLoGuardadoSeLeeSinHtmlAunqueNoSeRecorte()
    {
        $json = json_encode(array('merchant_id' => self::M, 'methods' => array('LIGOPAY' => array('active' => true, 'title' => '<b>QR</b>  uno', 'description' => 'x', 'mode' => 'redirect'))));
        $this->assertSame('QR uno', KhipuMethodsTable::title(KhipuMethodsTable::decode($json), 'LIGOPAY'));
    }

    public function testUnaTablaHeredadaDeOtraCuentaNoEsLaDeLaTienda()
    {
        $other = KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), 'otra-cuenta');
        $mine = KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M);

        // Multitienda: heredada y de otro cobrador → la tienda arma la suya (migración).
        $this->assertNull(KhipuMethodsTable::ownTable($other, self::M, true));
        // Tienda única, o fila propia: otra cuenta sigue siendo «primera conexión».
        $this->assertSame($other, KhipuMethodsTable::ownTable($other, self::M, false));
        // Heredada pero de la misma cuenta: vale.
        $this->assertSame($mine, KhipuMethodsTable::ownTable($mine, self::M, true));
        $this->assertNull(KhipuMethodsTable::ownTable(null, self::M, true));

        $module = file_get_contents(dirname(__FILE__) . '/../khipupayment.php');
        $this->assertStringContainsString('$this->inheritsMethodsTable()', $module);
        $this->assertStringContainsString("!Configuration::hasKey('KHIPU_METHODS_TABLE', null, null, (int) Shop::getContextShopID())", $module);
    }

    public function testUnMedioConIdSoloDeDigitosNoSePierdeAlLeer()
    {
        $json = json_encode(array('merchant_id' => self::M, 'methods' => array('123' => array('active' => true, 'title' => 'Medio', 'description' => '', 'mode' => 'redirect'))));
        $table = KhipuMethodsTable::decode($json);
        $this->assertSame('Medio', KhipuMethodsTable::title($table, '123'));
    }
}
