<?php

use PHPUnit\Framework\TestCase;

if (!defined('_PS_VERSION_')) {
    // El script de upgrade sale sin esto; la suite no carga PrestaShop.
    define('_PS_VERSION_', 'tests');
}
require_once dirname(__FILE__) . '/../upgrade/upgrade-4.5.3.php';

/**
 * Migración a la tabla de medios (4.5.3): una tienda que actualiza sigue
 * ofreciendo lo mismo, con el mismo texto, la misma descripción y el mismo modo.
 */
class KhipuMethodsMigrationTest extends TestCase
{
    const M = '510942';

    private function legacy(array $values = array())
    {
        return array_merge(array(
            'title' => 'Khipu',
            'description' => 'Paga con tu banco',
            'embedded' => '1',
            'enabled' => false,
            'reviewed' => false,
        ), $values);
    }

    private function methods(array $ids)
    {
        return array_map(function ($id) {
            return array('id' => $id);
        }, $ids);
    }

    // --- texto, descripción y modo -------------------------------------------------

    public function testElTextoDelCheckoutNoCambia()
    {
        $ids = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER');
        foreach (array('Khipu', 'Paga con tu banco', '', false, str_repeat('Título largo ', 8)) as $title) {
            $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('title' => $title)));
            foreach ($ids as $id) {
                // El mismo texto que armaba la 4.5.2, sin recortar aunque pase de 60.
                $this->assertSame(KhipuMethods::composeTitle($title, $id), KhipuMethodsTable::title($table, $id), var_export($title, true));
            }
        }
        $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('title' => 'Pago bancario')));
        $this->assertSame('Pago bancario - Transferencia simplificada', KhipuMethodsTable::title($table, 'SIMPLIFIED_TRANSFER'));
    }

    public function testLaDescripcionGlobalPasaACadaFila()
    {
        $ids = array('SIMPLIFIED_TRANSFER', 'NAVE');

        $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('description' => 'Transfiere desde tu banco')));
        $this->assertSame('Transfiere desde tu banco', KhipuMethodsTable::description($table, 'NAVE'));
        // Sin guardar: la de fábrica. Vacía a propósito: vacía.
        $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('description' => false)));
        $this->assertSame('Paga con tu banco', KhipuMethodsTable::description($table, 'SIMPLIFIED_TRANSFER'));
        $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('description' => '')));
        $this->assertSame('', KhipuMethodsTable::description($table, 'SIMPLIFIED_TRANSFER'));
    }

    public function testElModoSaleDelInterruptorGlobal()
    {
        $ids = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE', 'REGULAR_TRANSFER');

        foreach (array('1' => true, false => true, '' => true, '0' => false) as $value => $embedded) {
            $table = KhipuMethodsTable::migrate($ids, self::M, $this->legacy(array('embedded' => $value)));
            // En la 4.5.2 el interruptor ya cubría la simplificada y los QR.
            foreach (array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE') as $id) {
                $this->assertSame($embedded, KhipuMethodsTable::isEmbedded($table, $id), var_export($value, true) . ' ' . $id);
            }
            $this->assertSame('redirect', $table['methods']['REGULAR_TRANSFER']['mode']);
        }
    }

    // --- qué medios se ofrecen: lo mismo que la 4.5.2 -------------------------------

    /**
     * Para cada configuración vieja, la tabla migrada ofrece exactamente lo que
     * ofrecía KhipuMethods::visibleMethodIds() con esa configuración.
     */
    public function testSeOfrecenLosMismosMediosQueEnLa452()
    {
        $account = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE', 'REGULAR_TRANSFER');
        $enabledCases = array(false, '', '[]', '["SIMPLIFIED_TRANSFER"]', '["LIGOPAY","REGULAR_TRANSFER"]', 'corrupto', json_encode($account));
        $reviewedCases = array(false, '["SIMPLIFIED_TRANSFER","REGULAR_TRANSFER"]', json_encode($account), '["LIGOPAY"]');

        foreach ($enabledCases as $enabled) {
            foreach ($reviewedCases as $reviewed) {
                $before = KhipuMethods::visibleMethodIds(
                    $this->methods($account),
                    false === $enabled ? null : $enabled,
                    null === KhipuMethods::reviewedIds($reviewed) ? $account : KhipuMethods::reviewedIds($reviewed)
                );
                $table = KhipuMethodsTable::migrate($account, self::M, $this->legacy(array('enabled' => $enabled, 'reviewed' => $reviewed)));

                $this->assertSame($before, KhipuMethodsTable::activeIds($table, $account), var_export(array($enabled, $reviewed), true));
            }
        }
    }

    public function testUnMedioNoRevisadoSigueComoNuevo()
    {
        $table = KhipuMethodsTable::migrate(
            array('SIMPLIFIED_TRANSFER', 'LIGOPAY'),
            self::M,
            $this->legacy(array('reviewed' => '["SIMPLIFIED_TRANSFER"]'))
        );

        $this->assertTrue($table['methods']['LIGOPAY']['new']);
        $this->assertFalse($table['methods']['LIGOPAY']['active']);
        $this->assertArrayNotHasKey('new', $table['methods']['SIMPLIFIED_TRANSFER']);
        $this->assertSame(self::M, $table['merchant_id']);
    }

    // --- el script de upgrade ---------------------------------------------------------

    public function testElUpgradeArmaLaTablaConLosRevisadosEnElOrdenDelPanel()
    {
        $table = khipu_methods_table_from_legacy(false, self::M, $this->legacy(array(
            'reviewed' => '["REGULAR_TRANSFER","DIRECT_DEBIT","LIGOPAY","SIMPLIFIED_TRANSFER"]',
            'enabled' => '["SIMPLIFIED_TRANSFER","REGULAR_TRANSFER"]',
            'embedded' => '0',
            'title' => 'Pago',
        )));

        $this->assertSame(array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'), array_keys($table['methods']));
        $this->assertSame(
            array('SIMPLIFIED_TRANSFER', 'REGULAR_TRANSFER'),
            KhipuMethodsTable::activeIds($table, array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'REGULAR_TRANSFER'))
        );
        $this->assertSame('Pago - LigoPay', KhipuMethodsTable::title($table, 'LIGOPAY'));
        $this->assertFalse(KhipuMethodsTable::isEmbedded($table, 'SIMPLIFIED_TRANSFER'));
        // Ninguno queda como nuevo: todos estaban revisados.
        $this->assertFalse(KhipuMethodsTable::hasNew($table, array_keys($table['methods'])));
    }

    public function testElUpgradeNoEscribeSiYaHayTablaOSiNoHayDeDondeSacarla()
    {
        $existing = KhipuMethodsTable::encode(KhipuMethodsTable::firstConnection(array('SIMPLIFIED_TRANSFER'), self::M));
        $legacy = $this->legacy(array('reviewed' => '["LIGOPAY"]'));

        // Correrlo dos veces no cambia nada.
        $this->assertNull(khipu_methods_table_from_legacy($existing, self::M, $legacy));
        // Sin revisados la arma el módulo con la primera lista de la cuenta.
        $this->assertNull(khipu_methods_table_from_legacy(false, self::M, $this->legacy()));
        $this->assertNull(khipu_methods_table_from_legacy(false, '', $legacy));
        // Una tabla guardada que no se puede leer se reemplaza.
        $this->assertNotNull(khipu_methods_table_from_legacy('corrupto', self::M, $legacy));
    }

    public function testElUpgradeNoLlamaAKhipuNiBorraLasClavesViejas()
    {
        $script = file_get_contents(dirname(__FILE__) . '/../upgrade/upgrade-4.5.3.php');

        $this->assertStringContainsString('function upgrade_module_4_5_3($module)', $script);
        $this->assertStringNotContainsString('KhipuApi', $script);
        $this->assertStringNotContainsString('getAccountMethods', $script);
        $this->assertStringNotContainsString('deleteByName', $script);
    }
}
