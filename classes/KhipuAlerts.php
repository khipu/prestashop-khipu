<?php

require_once dirname(__FILE__) . '/KhipuAlertRules.php';
require_once dirname(__FILE__) . '/KhipuApi.php';

/**
 * Avisos al comercio sobre la configuración de la tienda . Las reglas están en KhipuAlertRules; esta clase las guarda en
 * la configuración global de PrestaShop.
 *
 * Todo se guarda por huella de credenciales, así que en multitienda cada
 * tienda con credenciales propias lleva sus avisos por separado, y dos tiendas
 * con las mismas credenciales los comparten.
 *
 * - KHIPU_API_KEY_REJECTED: marcas de API key rechazada (JSON, mapa huella =>
 *   marca, ver KhipuAlertRules::mark()). Cada una vale solo para las
 *   credenciales con que se puso.
 * - KHIPU_API_KEY_REJECTED_MAIL: huellas de las credenciales por las que ya
 *   salió el correo (",huella,huella"). Se toma con un UPDATE condicional, que
 *   es atómico: dos requests que ven el rechazo a la vez no mandan dos correos.
 * - KHIPU_SIGNATURE_MISMATCH: notificaciones seguidas cuya firma no calza con
 *   la Llave (JSON, mapa huella del cobrador y la Llave => {count, ts}).
 */
class KhipuAlerts
{
    const REJECTED = 'KHIPU_API_KEY_REJECTED';
    const REJECTED_MAIL = 'KHIPU_API_KEY_REJECTED_MAIL';
    const SIGNATURE = 'KHIPU_SIGNATURE_MISMATCH';
    const SIGNATURE_LOOKUP = 'KHIPU_SIGNATURE_LOOKUP';

    /** La llamada en curso es la que confirma un rechazo. */
    private static $confirming = false;
    /** Si la llamada de confirmación también fue un rechazo. */
    private static $confirmed = false;
    /** Si la última respuesta observada fue un rechazo (null: ninguna). */
    private static $lastRejected = null;

    /** Registra el observador de KhipuApi. */
    public static function register()
    {
        KhipuApi::setObserver(array('KhipuAlerts', 'onApiResponse'));
    }

    /** @return string */
    public static function currentFingerprint()
    {
        return KhipuAlertRules::fingerprint(Configuration::get('KHIPU_MERCHANTID'), Configuration::get('KHIPU_API_KEY'));
    }

    /** @return string */
    public static function currentSecretFingerprint()
    {
        return KhipuAlertRules::secretFingerprint(Configuration::get('KHIPU_MERCHANTID'), Configuration::get('KHIPU_SECRETCODE'));
    }

    /**
     * Marca vigente para las credenciales del contexto, o null. Las marcas de
     * otras credenciales (otra tienda) no se tocan.
     *
     * @return array|null
     */
    public static function apiKeyRejection()
    {
        return KhipuAlertRules::activeRejection(
            KhipuAlertRules::decode(Configuration::getGlobalValue(self::REJECTED)),
            self::currentFingerprint()
        );
    }

    /**
     * Guarda (o quita, con null) la marca de esas credenciales.
     *
     * @param string     $fp
     * @param array|null $mark
     */
    private static function saveRejection($fp, $mark)
    {
        $map = KhipuAlertRules::withRejection(
            KhipuAlertRules::rejections(KhipuAlertRules::decode(Configuration::getGlobalValue(self::REJECTED))),
            $fp,
            $mark,
            time()
        );
        if ($map) {
            Configuration::updateGlobalValue(self::REJECTED, json_encode($map));
        } elseif (false !== Configuration::getGlobalValue(self::REJECTED)) {
            Configuration::deleteByName(self::REJECTED);
        }
    }

    /** @return bool */
    public static function isApiKeyRejected()
    {
        return null !== self::apiKeyRejection();
    }

    /**
     * Observador de cada respuesta de la API. Solo cuentan las llamadas hechas
     * con la API key configurada ahora: una respuesta tardía de credenciales
     * viejas no marca ni limpia nada.
     */
    public static function onApiResponse($apiKey, $method, $path, $status, $body)
    {
        $configured = trim((string) Configuration::get('KHIPU_API_KEY'));
        if ('' === $configured || !hash_equals($configured, trim((string) $apiKey))) {
            return;
        }
        $status = (int) $status;
        $rejected = KhipuAlertRules::isRejection($status, $body);
        if (self::$confirming) {
            self::$confirmed = $rejected;

            return;
        }
        self::$lastRejected = $rejected;
        if ($rejected) {
            // Un rechazo aislado no saca a Khipu del checkout: se confirma con
            // una segunda consulta, salvo que estas credenciales ya estén marcadas.
            $stored = KhipuAlertRules::decode(Configuration::getGlobalValue(self::REJECTED));
            if (KhipuAlertRules::needsConfirmation($stored, self::currentFingerprint()) && !self::confirmRejection($configured)) {
                PrestaShopLogger::addLog(
                    sprintf('Khipu: la API respondió HTTP %d en %s, pero la consulta de confirmación no fue un rechazo; Khipu se sigue ofreciendo.', $status, KhipuAlertRules::endpoint($method, $path)),
                    2, null, 'Module', 0, true
                );

                return;
            }
            self::markApiKeyRejected($status, KhipuAlertRules::endpoint($method, $path));
        } elseif ($status >= 200 && $status < 300 && false !== Configuration::getGlobalValue(self::REJECTED)) {
            self::clearApiKeyRejection();
        }
    }

    /**
     * Segunda consulta, inmediata, con la misma key: medios de pago de la
     * cuenta. Solo si también es un rechazo se marca la key.
     *
     * @param string $apiKey
     *
     * @return bool
     */
    private static function confirmRejection($apiKey)
    {
        self::$confirming = true;
        self::$confirmed = false;
        try {
            $api = new KhipuApi($apiKey);
            $api->lookupPaymentMethods(Configuration::get('KHIPU_MERCHANTID'));
        } finally {
            self::$confirming = false;
        }

        return self::$confirmed;
    }

    /**
     * @param int    $code
     * @param string $endpoint
     */
    public static function markApiKeyRejected($code, $endpoint)
    {
        $fp = self::currentFingerprint();
        list($mark, $isNew) = KhipuAlertRules::mark(self::apiKeyRejection(), $code, $endpoint, $fp, time());
        self::saveRejection($fp, $mark);

        if ($isNew) {
            PrestaShopLogger::addLog(
                sprintf('Khipu: la API respondió HTTP %d en %s; Khipu deja de ofrecerse en el checkout hasta que la API acepte la API key.', (int) $code, $endpoint),
                3, null, 'Module', 0, true
            );
        }
        if (self::claimMail($fp)) {
            self::mailApiKeyRejected((int) $code);
        }
    }

    public static function clearApiKeyRejection()
    {
        $fp = self::currentFingerprint();
        $had = null !== self::apiKeyRejection();
        if ($had) {
            self::saveRejection($fp, null);
        }
        // La huella sale del registro del correo con SQL, igual que entra: la
        // caché de Configuration puede no ver lo que escribió claimMail().
        Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'configuration` SET `value` = REPLACE(`value`, \',' . pSQL($fp) . '\', \'\'), `date_upd` = NOW()'
            . ' WHERE `name` = \'' . pSQL(self::REJECTED_MAIL) . '\' AND `id_shop` IS NULL AND `id_shop_group` IS NULL'
            . ' AND `value` LIKE \'%,' . pSQL($fp) . '%\''
        );
        if ($had) {
            PrestaShopLogger::addLog('Khipu: la API volvió a aceptar la API key (o cambió); Khipu vuelve a ofrecerse.', 1, null, 'Module', 0, true);
        }
    }

    /**
     * Vuelve a probar la key si toca (o siempre, con $force). Una sola
     * llamada; la respuesta marca o limpia por el observador.
     *
     * @param bool $force
     *
     * @return bool si probó
     */
    public static function recheckApiKey($force = false)
    {
        $rejection = self::apiKeyRejection();
        if (null === $rejection || (!$force && !KhipuAlertRules::recheckDue($rejection, time()))) {
            return false;
        }
        self::saveRejection(self::currentFingerprint(), KhipuAlertRules::postponeRecheck($rejection, time()));

        self::$lastRejected = null;
        $api = new KhipuApi(Configuration::get('KHIPU_API_KEY'));
        $api->lookupPaymentMethods(Configuration::get('KHIPU_MERCHANTID'));

        // Sin respuesta, o con una que no acepta ni rechaza la key (5xx, 429):
        // no se espera una hora, se prueba de nuevo en 5 minutos.
        if (true !== self::$lastRejected) {
            $still = self::apiKeyRejection();
            if (null !== $still) {
                self::saveRejection(self::currentFingerprint(), KhipuAlertRules::retrySoon($still, time()));
            }
        }

        return true;
    }

    /**
     * Toma el turno de mandar el correo de estas credenciales. Solo el request
     * cuyo UPDATE cambia la fila lo manda.
     *
     * @param string $fp
     *
     * @return bool
     */
    private static function claimMail($fp)
    {
        if (false === Configuration::getGlobalValue(self::REJECTED_MAIL)) {
            Configuration::updateGlobalValue(self::REJECTED_MAIL, '');
        }
        $db = Db::getInstance();
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'configuration` SET `value` = CONCAT(IFNULL(`value`, \'\'), \',' . pSQL($fp) . '\'), `date_upd` = NOW()'
            . ' WHERE `name` = \'' . pSQL(self::REJECTED_MAIL) . '\' AND `id_shop` IS NULL AND `id_shop_group` IS NULL'
            . ' AND (`value` IS NULL OR `value` NOT LIKE \'%,' . pSQL($fp) . '%\')'
        );

        // Más de una fila con ese nombre también cuenta: el UPDATE es uno solo.
        return (int) $db->Affected_Rows() > 0;
    }

    /**
     * Tienda a la que pertenecen las credenciales en uso: la del contexto,
     * o null cuando el contexto no es una tienda sola (sin multitienda, o el
     * admin en «todas las tiendas»), y entonces valen los ajustes generales.
     *
     * @return int|null
     */
    private static function mailShopId()
    {
        $idShop = Shop::getContextShopID(true);

        return (null === $idShop) ? null : (int) $idShop;
    }

    /**
     * Destinatario, idioma y nombre de la tienda para el correo.
     *
     * @param int|null $idShop
     *
     * @return array array('to' => string, 'id_lang' => int, 'shop_name' => string, 'id_shop' => int|null)
     */
    private static function mailTarget($idShop)
    {
        return array(
            'to' => (string) Configuration::get('PS_SHOP_EMAIL', null, null, $idShop),
            'id_lang' => (int) Configuration::get('PS_LANG_DEFAULT', null, null, $idShop),
            'shop_name' => (string) Configuration::get('PS_SHOP_NAME', null, null, $idShop),
            'id_shop' => $idShop,
        );
    }

    /**
     * Correo al email de la tienda cuya API key se rechazó, con su idioma y
     * su nombre. Un fallo solo queda en el log.
     *
     * @param int $code
     */
    private static function mailApiKeyRejected($code)
    {
        try {
            $target = self::mailTarget(self::mailShopId());
            $to = $target['to'];
            if (!Validate::isEmail($to)) {
                throw new Exception('la tienda no tiene un email válido');
            }
            $idLang = $target['id_lang'];
            $mail = KhipuAlertRules::apiKeyRejectedMail($code, (string) Language::getIsoById($idLang));
            $sent = Mail::Send(
                $idLang,
                $mail['template'],
                $mail['subject'],
                $mail['vars'],
                $to,
                $target['shop_name'],
                null, null, null, null,
                _PS_MODULE_DIR_ . 'khipupayment/mails/',
                false,
                $target['id_shop']
            );
            if (!$sent) {
                throw new Exception('Mail::Send devolvió false');
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Khipu: no se pudo enviar el correo de API key rechazada: ' . $e->getMessage(), 2, null, 'Module', 0, true);
        }
    }

    /**
     * Toma el turno de consultar a Khipu por una notificación cuya firma no
     * calzó: uno por minuto por tienda. La hora queda guardada antes de la
     * consulta, y solo el request cuyo UPDATE cambia la fila tiene el turno.
     *
     * @return bool
     */
    public static function claimSignatureLookup()
    {
        $db = Db::getInstance();
        $table = '`' . _DB_PREFIX_ . 'configuration`';
        $shop = Context::getContext()->shop;
        $multishop = Shop::isFeatureActive();
        $where = ' WHERE `name` = \'' . pSQL(self::SIGNATURE_LOOKUP) . '\' AND '
            . ($multishop ? '`id_shop` = ' . (int) $shop->id : '`id_shop` IS NULL AND `id_shop_group` IS NULL');

        if (!(int) $db->getValue('SELECT COUNT(*) FROM ' . $table . $where, false)) {
            $db->execute(
                'INSERT INTO ' . $table . ' (`id_shop_group`, `id_shop`, `name`, `value`, `date_add`, `date_upd`) VALUES ('
                . ($multishop ? (int) $shop->id_shop_group . ', ' . (int) $shop->id : 'NULL, NULL')
                . ', \'' . pSQL(self::SIGNATURE_LOOKUP) . '\', \'0\', NOW(), NOW())'
            );
        }
        $now = time();
        $db->execute(
            'UPDATE ' . $table . ' SET `value` = \'' . (int) $now . '\', `date_upd` = NOW()'
            . $where . ' AND ' . KhipuAlertRules::lookupTurnSql($now)
        );

        return (int) $db->Affected_Rows() > 0;
    }

    /**
     * Una notificación de un pago real de la tienda llegó con una firma que
     * no calza con la Llave.
     */
    public static function recordSignatureMismatch()
    {
        $next = KhipuAlertRules::countMismatch(self::signatureEntry(), time());
        if (null === $next) {
            return;
        }
        self::saveSignatureEntry($next);
        PrestaShopLogger::addLog(
            sprintf('Khipu: la firma de la notificación no coincide con la Llave configurada (%d seguidas).', $next['count']),
            2, null, 'Module', 0, true
        );
    }

    /** Una notificación con la firma correcta, o se guardó el panel. */
    public static function recordSignatureMatch()
    {
        if (null !== self::signatureEntry()) {
            self::saveSignatureEntry(null);
        }
    }

    /**
     * La cuenta de firmas que no calzan del cobrador y la Llave del contexto.
     *
     * @return array|null
     */
    private static function signatureEntry()
    {
        return KhipuAlertRules::signatureEntry(
            KhipuAlertRules::decode(Configuration::getGlobalValue(self::SIGNATURE)),
            self::currentSecretFingerprint()
        );
    }

    /** @param array|null $entry */
    private static function saveSignatureEntry($entry)
    {
        $map = KhipuAlertRules::withSignatureEntry(
            KhipuAlertRules::decode(Configuration::getGlobalValue(self::SIGNATURE)),
            self::currentSecretFingerprint(),
            $entry,
            time()
        );
        if ($map) {
            Configuration::updateGlobalValue(self::SIGNATURE, json_encode($map));
        } else {
            Configuration::deleteByName(self::SIGNATURE);
        }
    }

    /** @return array|null */
    public static function signatureWarning()
    {
        return KhipuAlertRules::signatureWarning(self::signatureEntry(), time());
    }

    /** Claves que se borran al desinstalar. */
    public static function configKeys()
    {
        return array(self::REJECTED, self::REJECTED_MAIL, self::SIGNATURE, self::SIGNATURE_LOOKUP);
    }
}
