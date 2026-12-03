<?php

use PHPUnit\Framework\TestCase;

/**
 * Medios revisados: un medio que la cuenta de Khipu gana sin que el comercio
 * lo haya visto en la configuración no se ofrece en el checkout hasta que lo
 * marque y guarde ahí.
 *
 * Simula Configuration con dos variables ($enabled = KHIPU_ENABLED_METHODS,
 * $reviewed = KHIPU_REVIEWED_METHODS) y repite lo que hacen
 * KhipuPayment::getReviewedMethodIds() y el guardado del panel, que dependen
 * de PrestaShop. KhipuCheckoutWiringTest vigila que el módulo los llame así.
 */
class KhipuReviewedMethodsTest extends TestCase
{
    /** @var string|false JSON de KHIPU_ENABLED_METHODS (false = no existe) */
    private $enabled = false;

    /** @var string|false JSON de KHIPU_REVIEWED_METHODS (false = no existe) */
    private $reviewed = false;

    private static function account(array $ids)
    {
        return array_map(function ($id) {
            return array('id' => $id);
        }, $ids);
    }

    /** Lo que hace KhipuPayment::getReviewedMethodIds(). */
    private function reviewedFor($methods)
    {
        $reviewed = KhipuMethods::reviewedIds($this->reviewed);
        if (null !== $reviewed) {
            return $reviewed;
        }
        $ids = KhipuMethods::accountMethodIds($methods);
        if ($ids) {
            $this->reviewed = json_encode($ids);
        }

        return $ids;
    }

    /** Lo que ofrece el checkout (y deja pagar la URL directa). */
    private function checkout($methods)
    {
        return KhipuMethods::visibleMethodIds($methods, $this->enabled, $this->reviewedFor($methods));
    }

    /** Casillas del panel: id => array(checked, nuevo). */
    private function panel($methods)
    {
        $reviewed = $this->reviewedFor($methods);
        $rows = array();
        foreach (KhipuMethods::accountMethodIds($methods) as $id) {
            $new = KhipuMethods::isNew($id, $reviewed);
            $rows[$id] = array(!$new && KhipuMethods::isSelected($id, $this->enabled), $new);
        }

        return $rows;
    }

    /** El comercio guarda el panel: $shown es lo que la página mostró. */
    private function save($methods, $checked, $shown)
    {
        $accountIds = KhipuMethods::accountMethodIds($methods);
        if (!$accountIds) {
            return; // sin lista de la cuenta no se guarda nada
        }
        $reviewed = $this->reviewedFor($methods);
        $this->enabled = json_encode(KhipuMethods::selectionToSave($checked, $shown, $accountIds, $this->enabled, $reviewed));
        $this->reviewed = json_encode(KhipuMethods::mergeReviewed($reviewed, $shown, $accountIds));
    }

    // --- al actualizar -------------------------------------------------------

    public function testTiendaQueNuncaGuardoLaListaSigueOfreciendoLoMismoTrasActualizar()
    {
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));

        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($methods));
        // La primera consulta guarda los revisados: lo que la cuenta tenía.
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), json_decode($this->reviewed, true));
        $this->assertSame(array('LIGOPAY' => array(true, false), 'REGULAR_TRANSFER' => array(true, false)), $this->panel($methods));
    }

    public function testTiendaConSeleccionGuardadaSigueIgualTrasActualizar()
    {
        $this->enabled = '["LIGOPAY"]';
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));

        $this->assertSame(array('LIGOPAY'), $this->checkout($methods));
        // Lo desmarcado no aparece como nuevo: el comercio ya lo había visto.
        $this->assertSame(array('LIGOPAY' => array(true, false), 'REGULAR_TRANSFER' => array(false, false)), $this->panel($methods));
    }

    public function testInstalacionNuevaSinCredencialesNoGuardaRevisados()
    {
        $this->assertSame(array(), $this->checkout(null));
        $this->assertFalse($this->reviewed);
    }

    // --- medio nuevo en la cuenta -------------------------------------------

    public function testUnMedioNuevoNoSeOfreceYEnElPanelApareceNuevoYDesmarcado()
    {
        $this->checkout(self::account(array('LIGOPAY', 'REGULAR_TRANSFER')));

        // Khipu habilita la simplificada (caso «PE prod»).
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($methods));
        $panel = $this->panel($methods);
        $this->assertSame(array(false, true), $panel['SIMPLIFIED_TRANSFER']);
        $this->assertSame(array(true, false), $panel['LIGOPAY']);
        // Revisados no cambia por mirar.
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), json_decode($this->reviewed, true));
    }

    public function testConSeleccionExplicitaElMedioNuevoTambienEsNuevo()
    {
        $this->enabled = '["LIGOPAY","REGULAR_TRANSFER"]';
        $this->checkout(self::account(array('LIGOPAY', 'REGULAR_TRANSFER')));

        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($methods));
        $this->assertSame(array(false, true), $this->panel($methods)['SIMPLIFIED_TRANSFER']);
    }

    public function testAlMarcarloYGuardarSeOfrece()
    {
        $this->checkout(self::account(array('LIGOPAY', 'REGULAR_TRANSFER')));
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));
        $shown = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER');

        $this->save($methods, $shown, $shown);

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($methods));
        $this->assertSame(array(true, false), $this->panel($methods)['SIMPLIFIED_TRANSFER']);
    }

    public function testGuardarSinMarcarloLoDaPorRevisadoYSigueOculto()
    {
        $this->checkout(self::account(array('LIGOPAY', 'REGULAR_TRANSFER')));
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));

        $this->save($methods, array('LIGOPAY', 'REGULAR_TRANSFER'), array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'));

        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($methods));
        $this->assertSame(array(false, false), $this->panel($methods)['SIMPLIFIED_TRANSFER']);
    }

    public function testUnMedioQueLlegoDespuesDeAbrirLaPaginaSigueNuevoAunqueVengaEnElPost()
    {
        $this->checkout(self::account(array('LIGOPAY')));
        $methods = self::account(array('LIGOPAY', 'SIMPLIFIED_TRANSFER'));

        // La página se abrió con solo LigoPay; el POST trae además la
        // simplificada marcada (forjado, o la página no la mostró).
        $this->save($methods, array('LIGOPAY', 'SIMPLIFIED_TRANSFER'), array('LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), $this->checkout($methods));
        $this->assertSame(array(false, true), $this->panel($methods)['SIMPLIFIED_TRANSFER']);
    }

    public function testUnPostSinListaDeMostradosNoCambiaNada()
    {
        // Una página abierta antes de actualizar no manda shownMethods.
        $this->enabled = '["LIGOPAY"]';
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));
        $this->reviewed = '["LIGOPAY","REGULAR_TRANSFER"]';

        $this->save($methods, array('LIGOPAY', 'SIMPLIFIED_TRANSFER'), false); // Tools::getValue() sin el campo

        $this->assertSame(array('LIGOPAY'), json_decode($this->enabled, true));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), json_decode($this->reviewed, true));
    }

    // --- desaparece y vuelve -------------------------------------------------

    public function testUnMedioHabilitadoQueDesapareceYVuelveSigueHabilitado()
    {
        $all = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));
        $this->checkout($all);

        // Desaparece la normal y el comercio guarda mientras tanto.
        $without = self::account(array('LIGOPAY'));
        $this->assertSame(array('LIGOPAY'), $this->checkout($without));
        $this->save($without, array('LIGOPAY'), array('LIGOPAY'));

        // Vuelve: como estaba, sin marca de nuevo.
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($all));
        $this->assertSame(array(true, false), $this->panel($all)['REGULAR_TRANSFER']);
    }

    public function testUnMedioDeshabilitadoQueDesapareceYVuelveSigueDeshabilitado()
    {
        $all = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));
        $this->checkout($all);
        $this->save($all, array('LIGOPAY'), array('LIGOPAY', 'REGULAR_TRANSFER'));

        $without = self::account(array('LIGOPAY'));
        $this->save($without, array('LIGOPAY'), array('LIGOPAY'));

        $this->assertSame(array('LIGOPAY'), $this->checkout($all));
        $this->assertSame(array(false, false), $this->panel($all)['REGULAR_TRANSFER']);
    }

    // --- Khipu no responde ---------------------------------------------------

    public function testSinRespuestaDeKhipuNoSeOlvidaNiSeHabilitaNada()
    {
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));
        $this->checkout($methods);
        $before = $this->reviewed;

        // Sin lista ni último bueno: nada que ofrecer, revisados intactos, y
        // guardar el panel no toca nada.
        $this->assertSame(array(), $this->checkout(null));
        $this->save(null, array(), array());
        $this->assertSame($before, $this->reviewed);

        // Con el último resultado bueno, que ya trae un medio nuevo, ese
        // medio sigue oculto.
        $lastGood = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), $this->checkout($lastGood));
        $this->assertSame($before, $this->reviewed);
    }

    // --- convive con lo que ya existe ---------------------------------------

    public function testElMedioNuevoOcultoConviveConElCorteEnSoles()
    {
        $this->checkout(self::account(array('LIGOPAY', 'REGULAR_TRANSFER')));
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));

        $this->assertSame(array('LIGOPAY'), KhipuMethods::payableMethodIds($this->checkout($methods), 300, 'PEN'));
        $this->assertSame(array('REGULAR_TRANSFER'), KhipuMethods::payableMethodIds($this->checkout($methods), 600, 'PEN'));
    }

    public function testUnMedioSinControladorPuedeSerNuevoPeroNuncaSeOfrece()
    {
        $this->checkout(self::account(array('LIGOPAY')));
        $methods = self::account(array('LIGOPAY', 'ALGUN_MEDIO'));
        $this->assertSame(array(false, true), $this->panel($methods)['ALGUN_MEDIO']);
        $this->save($methods, array('LIGOPAY', 'ALGUN_MEDIO'), array('LIGOPAY', 'ALGUN_MEDIO'));
        $this->assertSame(array('LIGOPAY'), $this->checkout($methods));
    }

    public function testUnMedioDeKhipuWebNoRevisadoNoDesbloqueaElEmbebido()
    {
        // Cuenta solo con transferencia normal: el interruptor queda en Redirección.
        $this->checkout(self::account(array('REGULAR_TRANSFER')));
        $methods = self::account(array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'));

        $this->assertFalse(KhipuMethods::embeddedAvailable($methods, $this->reviewedFor($methods)));
        // Sin filtrar (firma anterior) sí lo desbloquearía.
        $this->assertTrue(KhipuMethods::embeddedAvailable($methods));

        $this->save($methods, array('REGULAR_TRANSFER', 'SIMPLIFIED_TRANSFER'), array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'));
        $this->assertTrue(KhipuMethods::embeddedAvailable($methods, $this->reviewedFor($methods)));
    }

    public function testGuardarSinMarcarElMedioDeKhipuWebIgualDesbloqueaElEmbebido()
    {
        // Revisado aunque esté desmarcado: el interruptor mira la cuenta
        // revisada, no la selección (como antes miraba la cuenta).
        $this->checkout(self::account(array('REGULAR_TRANSFER')));
        $methods = self::account(array('REGULAR_TRANSFER', 'LIGOPAY'));
        $this->save($methods, array('REGULAR_TRANSFER'), array('LIGOPAY', 'REGULAR_TRANSFER'));
        $this->assertTrue(KhipuMethods::embeddedAvailable($methods, $this->reviewedFor($methods)));
    }

    // --- funciones puras ------------------------------------------------------

    public function testReviewedIdsSinListaOCorruptaEsNull()
    {
        $this->assertNull(KhipuMethods::reviewedIds(false));
        $this->assertNull(KhipuMethods::reviewedIds(null));
        $this->assertNull(KhipuMethods::reviewedIds(''));
        $this->assertNull(KhipuMethods::reviewedIds('basura'));
        $this->assertNull(KhipuMethods::reviewedIds('"LIGOPAY"'));
        $this->assertSame(array(), KhipuMethods::reviewedIds('[]'));
        $this->assertSame(array('LIGOPAY'), KhipuMethods::reviewedIds('["LIGOPAY",3,["x"],"LIGOPAY"]'));
    }

    public function testVisibleSinRevisadosNoFiltra()
    {
        // La firma anterior (dos argumentos) sigue sin filtrar por revisión.
        $methods = self::account(array('LIGOPAY', 'REGULAR_TRANSFER'));
        $this->assertSame(array('LIGOPAY', 'REGULAR_TRANSFER'), KhipuMethods::visibleMethodIds($methods, null));
        $this->assertSame(array('LIGOPAY'), KhipuMethods::visibleMethodIds($methods, null, array('LIGOPAY')));
        $this->assertSame(array(), KhipuMethods::visibleMethodIds($methods, null, array()));
    }
}
