<?php
/**
 * 4.5.3: tabla de medios de pago (KHIPU_METHODS_TABLE), con activo, texto del
 * checkout, descripción y modo por medio.
 *
 * La tabla se arma con la configuración de la 4.5.2 para que la tienda siga
 * ofreciendo lo mismo, con el mismo texto («{Título} - {Medio}»), la misma
 * descripción y el mismo modo (ver KhipuMethodsTable::migrate()). No se llama a
 * Khipu (el upgrade puede correr sin red): las filas salen de los medios que
 * el comercio ya revisó. Los que la cuenta tenga además aparecen después como
 * nuevos, apagados, igual que en la 4.5.2.
 *
 * Sin lista de revisados (la tienda nunca consultó sus medios) no se escribe
 * nada: el módulo arma la tabla con la misma regla la primera vez que tiene la
 * lista de la cuenta (KhipuPayment::getMethodsTable()).
 *
 * Las claves viejas (KHIPU_TITLE, KHIPU_DESCRIPTION, KHIPU_EMBEDDED,
 * KHIPU_ENABLED_METHODS, KHIPU_REVIEWED_METHODS) no se borran, por decisión: se
 * dejan de leer y así se puede volver a la 4.5.x. Se borran al desinstalar.
 *
 * También registra los hooks de los avisos al comercio:
 * KhipuPayment::alertHooks().
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../classes/KhipuMethods.php';
require_once dirname(__FILE__) . '/../classes/KhipuMethodsTable.php';

/**
 * @param KhipuPayment $module
 *
 * @return bool
 */
function upgrade_module_4_5_3($module)
{
    khipu_upgrade_methods_tables();

    // Los cobros creados desde ahora llevan un token en su URL de cancelación;
    // los anteriores se siguen pudiendo cancelar sin él.
    if ((int) Configuration::getGlobalValue('KHIPU_CANCEL_TOKEN_SINCE') <= 0) {
        Configuration::updateGlobalValue('KHIPU_CANCEL_TOKEN_SINCE', time());
    }

    foreach (KhipuPayment::alertHooks() as $hook) {
        if (!$module->isRegisteredInHook($hook) && !$module->registerHook($hook)) {
            return false;
        }
    }

    return true;
}

/**
 * Arma la tabla de medios desde los ajustes anteriores.
 *
 * Sin multitienda hay una sola. Con multitienda se arma la general y, además,
 * una propia para cada tienda que tenga algún ajuste de Khipu distinto del
 * general (credenciales, título, descripción, modo o medios): así cada tienda
 * conserva su checkout, sin importar en qué contexto del admin se actualizó.
 */
function khipu_upgrade_methods_tables()
{
    if (!Shop::isFeatureActive()) {
        $table = khipu_methods_table_from_legacy(
            Configuration::get('KHIPU_METHODS_TABLE'),
            (string) Configuration::get('KHIPU_MERCHANTID'),
            KhipuPayment::legacyMethodSettings()
        );
        if (null !== $table) {
            Configuration::updateValue('KHIPU_METHODS_TABLE', KhipuMethodsTable::encode($table));
        }

        return;
    }

    $legacy = array();
    foreach (khipu_legacy_setting_keys() as $field => $key) {
        $legacy[$field] = Configuration::getGlobalValue($key);
    }
    $table = khipu_methods_table_from_legacy(
        Configuration::getGlobalValue('KHIPU_METHODS_TABLE'),
        (string) Configuration::getGlobalValue('KHIPU_MERCHANTID'),
        $legacy
    );
    if (null !== $table) {
        Configuration::updateGlobalValue('KHIPU_METHODS_TABLE', KhipuMethodsTable::encode($table));
    }

    foreach (Shop::getShops(false) as $shop) {
        $idShop = (int) $shop['id_shop'];
        $idGroup = (int) $shop['id_shop_group'];
        $own = array();
        foreach (array_merge(array('KHIPU_MERCHANTID'), array_values(khipu_legacy_setting_keys())) as $key) {
            $own[$key] = Configuration::hasKey($key, null, null, $idShop)
                || Configuration::hasKey($key, null, $idGroup, null);
        }
        if (!khipu_shop_needs_own_table($own)) {
            continue;
        }
        $legacy = array();
        foreach (khipu_legacy_setting_keys() as $field => $key) {
            $legacy[$field] = Configuration::get($key, null, $idGroup, $idShop);
        }
        // Si el grupo de la tienda ya tiene una tabla, no se le pone otra
        // encima a la tienda.
        if (!Configuration::hasKey('KHIPU_METHODS_TABLE', null, null, $idShop)
            && Configuration::hasKey('KHIPU_METHODS_TABLE', null, $idGroup, null)) {
            continue;
        }
        $saved = Configuration::hasKey('KHIPU_METHODS_TABLE', null, null, $idShop)
            ? Configuration::get('KHIPU_METHODS_TABLE', null, $idGroup, $idShop) : false;
        $table = khipu_methods_table_from_legacy(
            $saved,
            (string) Configuration::get('KHIPU_MERCHANTID', null, $idGroup, $idShop),
            $legacy
        );
        if (null !== $table) {
            Configuration::updateValue('KHIPU_METHODS_TABLE', KhipuMethodsTable::encode($table), false, $idGroup, $idShop);
        }
    }
}

/**
 * Ajustes anteriores de los que sale la tabla: campo de
 * KhipuPayment::legacyMethodSettings() => clave de configuración.
 *
 * @return array
 */
function khipu_legacy_setting_keys()
{
    return array(
        'title' => 'KHIPU_TITLE',
        'description' => 'KHIPU_DESCRIPTION',
        'embedded' => 'KHIPU_EMBEDDED',
        'enabled' => 'KHIPU_ENABLED_METHODS',
        'reviewed' => 'KHIPU_REVIEWED_METHODS',
    );
}

/**
 * ¿La tienda necesita su propia tabla? Sí, cuando tiene un valor propio (de
 * la tienda o de su grupo) en alguno de los ajustes de los que sale.
 *
 * @param array $ownKeys clave => bool
 *
 * @return bool
 */
function khipu_shop_needs_own_table(array $ownKeys)
{
    return in_array(true, $ownKeys, true);
}

/**
 * La tabla que escribe el upgrade, o null si no escribe nada: ya hay una
 * tabla (correr el upgrade dos veces no cambia nada), o no hay lista de
 * revisados de donde sacar las filas. Sin PrestaShop, para probarla.
 *
 * @param mixed  $saved      KHIPU_METHODS_TABLE guardada
 * @param string $merchantId
 * @param array  $legacy     KhipuPayment::legacyMethodSettings()
 *
 * @return array|null
 */
function khipu_methods_table_from_legacy($saved, $merchantId, array $legacy)
{
    if (null !== KhipuMethodsTable::decode($saved)) {
        return null;
    }
    $reviewed = KhipuMethods::reviewedIds(isset($legacy['reviewed']) ? $legacy['reviewed'] : false);
    if (null === $reviewed || '' === trim($merchantId)) {
        return null;
    }
    // Mismo orden que el panel y el checkout.
    $rows = array();
    foreach ($reviewed as $id) {
        $rows[] = array('id' => $id);
    }

    return KhipuMethodsTable::migrate(KhipuMethods::accountMethodIds($rows), $merchantId, $legacy);
}
