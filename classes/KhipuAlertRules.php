<?php

/**
 * Reglas de los avisos al comercio, sin PrestaShop.
 * KhipuAlerts las aplica sobre la configuración de la tienda.
 *
 * API key rechazada. Khipu responde 403 con cuerpo vacío cuando la API key
 * falta, es falsa, está revocada o venció.
 * Una key vigente nunca recibe 403: un pago o una cuenta ajenos dan 400 con
 * JSON. Un rechazo aislado no marca: se confirma en el momento con una
 * consulta de medios de pago, y solo si esa también es un rechazo queda la
 * marca. Mientras dure, Khipu no se ofrece en el checkout y se vuelve a
 * probar la key: cada 5 minutos durante la primera hora y después cada
 * hora. Vuelve sola cuando una
 * llamada con esa key recibe 2xx: la prueba del admin o del módulo «Tareas
 * cron», guardar el panel o una notificación de pago.
 *
 * Llave que no calza. Una notificación con forma de Khipu (t de
 * 13 dígitos reciente, s en base64 de 44 caracteres) cuya firma no coincide
 * con la Llave cuenta solo si es de un pago real de la tienda que sigue sin
 * registrar: nombra un pedido de Khipu de esa tienda que aún no está pagado,
 * trae el payment_id guardado en ese pedido y Khipu confirma que ese pago
 * está pagado. Esa consulta a Khipu se hace como mucho una vez por minuto por
 * tienda. Con 3 seguidas se avisa.
 * Una firma correcta o guardar el panel lo borran; caduca a los 7 días.
 */
class KhipuAlertRules
{
    const RECHECK_FIRST_INTERVAL = 300;
    const RECHECK_INTERVAL = 3600;
    /** Durante este tiempo desde el rechazo, la key se prueba cada 5 minutos. */
    const RECHECK_FAST_WINDOW = 3600;

    const SIGNATURE_THRESHOLD = 3;
    const SIGNATURE_MIN_INTERVAL = 60;
    const SIGNATURE_WARNING_TTL = 604800;

    /** Cuántas huellas se guardan a la vez, y por cuánto sin renovarse. */
    const MAX_ENTRIES = 20;
    const ENTRY_TTL = 2592000;

    /**
     * ¿La respuesta rechaza la API key? 403 con cuerpo vacío o exactamente
     * «Forbidden» (sin distinguir mayúsculas). Otro 403 con cuerpo no cuenta.
     * 401 vacío o con JSON. Cualquier otro código no.
     *
     * @param int   $code
     * @param mixed $body
     *
     * @return bool
     */
    public static function isRejection($code, $body = '')
    {
        $code = (int) $code;
        $body = is_string($body) ? trim($body) : '';
        if (403 === $code) {
            return '' === $body || 'forbidden' === strtolower($body);
        }
        if (401 === $code) {
            return '' === $body || '{' === $body[0] || '[' === $body[0];
        }

        return false;
    }

    /**
     * Huella de un par de credenciales. No guarda la API key.
     *
     * @return string
     */
    public static function fingerprint($merchantId, $apiKey)
    {
        return substr(hash('sha256', trim((string) $merchantId) . '|' . trim((string) $apiKey)), 0, 16);
    }

    /**
     * Ruta de la llamada sin ids (para el aviso y el log):
     * "GET /merchants/{id}/paymentMethods", "POST /payments".
     *
     * @return string
     */
    public static function endpoint($method, $path)
    {
        $path = preg_replace('#^/(merchants|payments)/[^/]+#', '/$1/{id}', (string) $path);

        return strtoupper((string) $method) . ' ' . $path;
    }

    /**
     * @param mixed $json valor guardado
     *
     * @return array|null
     */
    public static function decode($json)
    {
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : null;
    }

    /**
     * Las marcas guardadas, una por huella de credenciales: en multitienda
     * cada tienda puede tener las suyas, y la marca de una no toca la de otra.
     *
     * @param array|null $stored valor guardado (un mapa huella => marca)
     *
     * @return array mapa huella => marca
     */
    public static function rejections($stored)
    {
        if (!is_array($stored)) {
            return array();
        }
        // Una sola marca suelta (con su `fp`) también se entiende.
        if (isset($stored['fp'])) {
            $stored = array($stored);
        }
        $map = array();
        foreach ($stored as $mark) {
            if (is_array($mark) && !empty($mark['fp']) && is_string($mark['fp'])) {
                $map[$mark['fp']] = $mark;
            }
        }

        return $map;
    }

    /**
     * El mapa con la marca puesta (o quitada, con null). Se sueltan las
     * marcas sin renovar hace más de 30 días y, si pasan de 20, las más viejas.
     *
     * @param array      $map
     * @param string     $fp
     * @param array|null $mark
     *
     * @return array
     */
    public static function withRejection(array $map, $fp, $mark, $now)
    {
        unset($map[(string) $fp]);
        if (is_array($mark)) {
            $map[(string) $fp] = $mark;
        }

        return self::prune($map, 'last_ts', $now);
    }

    /**
     * @param array  $map   mapa clave => entrada
     * @param string $field campo con la hora de la última renovación
     *
     * @return array
     */
    private static function prune(array $map, $field, $now)
    {
        foreach ($map as $key => $entry) {
            $ts = isset($entry[$field]) ? (int) $entry[$field] : 0;
            if ((int) $now - $ts > self::ENTRY_TTL) {
                unset($map[$key]);
            }
        }
        if (count($map) > self::MAX_ENTRIES) {
            uasort($map, function ($a, $b) use ($field) {
                return (isset($b[$field]) ? (int) $b[$field] : 0) - (isset($a[$field]) ? (int) $a[$field] : 0);
            });
            $map = array_slice($map, 0, self::MAX_ENTRIES, true);
        }

        return $map;
    }

    /**
     * La marca vale solo para las credenciales con que se puso.
     *
     * @param array|null $stored valor guardado
     * @param string     $currentFp
     *
     * @return array|null
     */
    public static function activeRejection($stored, $currentFp)
    {
        $map = self::rejections($stored);

        return isset($map[(string) $currentFp]) ? $map[(string) $currentFp] : null;
    }

    /**
     * Huella del cobrador y su Llave, para llevar la cuenta de firmas que no
     * calzan por separado en cada tienda. No guarda la Llave.
     *
     * @return string
     */
    public static function secretFingerprint($merchantId, $secret)
    {
        return substr(hash('sha256', 'firma|' . trim((string) $merchantId) . '|' . (string) $secret), 0, 16);
    }

    /**
     * La cuenta de firmas que no calzan de esa huella, o null.
     *
     * @param array|null $stored valor guardado (mapa huella => {count, ts})
     * @param string     $fp
     *
     * @return array|null
     */
    public static function signatureEntry($stored, $fp)
    {
        return (is_array($stored) && isset($stored[(string) $fp]) && is_array($stored[(string) $fp])) ? $stored[(string) $fp] : null;
    }

    /**
     * El mapa con la cuenta de esa huella puesta (o quitada, con null).
     *
     * @param array|null $stored
     * @param string     $fp
     * @param array|null $entry
     *
     * @return array
     */
    public static function withSignatureEntry($stored, $fp, $entry, $now)
    {
        $map = array();
        foreach (is_array($stored) ? $stored : array() as $key => $value) {
            if (is_array($value) && isset($value['count'], $value['ts'])) {
                $map[(string) $key] = $value;
            }
        }
        unset($map[(string) $fp]);
        if (is_array($entry)) {
            $map[(string) $fp] = $entry;
        }

        return self::prune($map, 'ts', $now);
    }

    /**
     * ¿Hay que confirmar el rechazo antes de marcar? Sí, salvo que estas
     * credenciales ya estén marcadas.
     *
     * @param array|null $stored
     * @param string     $currentFp
     *
     * @return bool
     */
    public static function needsConfirmation($stored, $currentFp)
    {
        return null === self::activeRejection($stored, $currentFp);
    }

    /**
     * La marca con la próxima prueba en 5 minutos: la prueba no tuvo una
     * respuesta de Khipu que aceptara ni rechazara la key.
     *
     * @return array
     */
    public static function retrySoon(array $rejection, $now)
    {
        $rejection['recheck_at'] = (int) $now + self::RECHECK_FIRST_INTERVAL;

        return $rejection;
    }

    /**
     * Marca nueva o renovada. Conserva desde cuándo dura el rechazo si es de
     * las mismas credenciales.
     *
     * @param array|null $previous
     *
     * @return array{0: array, 1: bool} la marca y si es nueva (otra huella o no había)
     */
    public static function mark($previous, $code, $endpoint, $fp, $now)
    {
        $same = is_array($previous) && isset($previous['fp']) && $previous['fp'] === $fp;

        return array(
            array(
                'fp' => (string) $fp,
                'ts' => $same && !empty($previous['ts']) ? (int) $previous['ts'] : (int) $now,
                'last_ts' => (int) $now,
                'code' => (int) $code,
                'endpoint' => (string) $endpoint,
                // Un rechazo más de las mismas credenciales no corre la próxima
                // prueba ya programada (si no, un 403 cada tanto la postergaría
                // para siempre).
                'recheck_at' => ($same && !empty($previous['recheck_at']))
                    ? (int) $previous['recheck_at']
                    : (int) $now + self::RECHECK_FIRST_INTERVAL,
            ),
            !$same,
        );
    }

    /**
     * La marca con la próxima prueba programada (se llama justo antes de
     * probar, para que dos requests no prueben a la vez): en 5 minutos durante
     * la primera hora del rechazo, y después en una hora.
     *
     * @return array
     */
    public static function postponeRecheck(array $rejection, $now)
    {
        $since = !empty($rejection['ts']) ? (int) $rejection['ts'] : 0;
        $recent = $since > 0 && ((int) $now - $since) < self::RECHECK_FAST_WINDOW;
        $rejection['recheck_at'] = (int) $now + ($recent ? self::RECHECK_FIRST_INTERVAL : self::RECHECK_INTERVAL);

        return $rejection;
    }

    /**
     * ¿Toca volver a probar la key?
     *
     * @return bool
     */
    public static function recheckDue($rejection, $now)
    {
        return is_array($rejection) && (empty($rejection['recheck_at']) || (int) $now >= (int) $rejection['recheck_at']);
    }

    /**
     * Separa la cabecera X-Khipu-Signature ("t=…,s=…").
     *
     * @return array{t: string, s: string}
     */
    public static function signatureParts($header)
    {
        $parts = array('t' => '', 's' => '');
        foreach (explode(',', (string) $header) as $part) {
            $pair = explode('=', $part, 2);
            if (2 === count($pair) && isset($parts[trim($pair[0])]) && '' === $parts[trim($pair[0])]) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }

        return $parts;
    }

    /**
     * ¿Tiene la cabecera la forma de una firma de Khipu? `t` en milisegundos,
     * no del futuro (más de 5 min) ni de hace más de 7 días (Khipu reintenta),
     * y `s` un HMAC-SHA256 en base64.
     *
     * @return bool
     */
    public static function isWellFormedSignature($header, $now)
    {
        $p = self::signatureParts($header);
        if (!preg_match('/^\d{13}$/', $p['t']) || !preg_match('#^[A-Za-z0-9+/]{43}=$#', $p['s'])) {
            return false;
        }
        // Los 10 primeros dígitos son los segundos (13 no caben en 32 bits).
        $seconds = (int) substr($p['t'], 0, 10);

        return $seconds <= (int) $now + 300 && $seconds >= (int) $now - self::SIGNATURE_WARNING_TTL;
    }

    /**
     * El pedido y el pago que nombra el cuerpo de una notificación, o null si
     * no es un JSON con los dos como texto con la forma esperada.
     *
     * @param mixed $rawBody
     *
     * @return array{reference: string, payment_id: string}|null
     */
    public static function notifiedPayment($rawBody)
    {
        $data = is_string($rawBody) ? json_decode($rawBody, true) : null;
        if (!is_array($data) || !isset($data['transaction_id'], $data['payment_id'])
            || !is_string($data['transaction_id']) || !is_string($data['payment_id'])
            || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $data['transaction_id'])
            || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $data['payment_id'])
        ) {
            return null;
        }

        return array('reference' => $data['transaction_id'], 'payment_id' => $data['payment_id']);
    }

    /**
     * ¿Es el payment_id guardado en el pedido? Sin uno guardado, no.
     *
     * @param mixed $notified
     * @param mixed $stored
     *
     * @return bool
     */
    public static function isStoredPaymentId($notified, $stored)
    {
        return is_string($notified) && is_string($stored) && '' !== $stored && hash_equals($stored, $notified);
    }

    /**
     * Condición SQL (sobre la columna `value`, que guarda la hora de la última
     * consulta) que deja tomar el turno de consultar a Khipu: pasó el intervalo
     * mínimo, o la hora guardada es del futuro.
     *
     * @return string
     */
    public static function lookupTurnSql($now)
    {
        $now = (int) $now;

        return '(CAST(IFNULL(`value`, \'0\') AS UNSIGNED) <= ' . ($now - self::SIGNATURE_MIN_INTERVAL)
            . ' OR CAST(IFNULL(`value`, \'0\') AS UNSIGNED) > ' . $now . ')';
    }

    /**
     * Cuenta una firma que no calza. null si no hay que escribir nada (ya se
     * contó una hace menos de un minuto).
     *
     * @param array|null $stored
     *
     * @return array|null
     */
    public static function countMismatch($stored, $now)
    {
        $count = is_array($stored) && isset($stored['count']) ? (int) $stored['count'] : 0;
        $ts = is_array($stored) && isset($stored['ts']) ? (int) $stored['ts'] : 0;
        if ($ts > 0 && ((int) $now - $ts) < self::SIGNATURE_MIN_INTERVAL) {
            return null;
        }
        // Una racha vieja (caducada) empieza de nuevo.
        if ($ts > 0 && ((int) $now - $ts) > self::SIGNATURE_WARNING_TTL) {
            $count = 0;
        }

        return array('count' => $count + 1, 'ts' => (int) $now);
    }

    /**
     * @param array|null $stored
     *
     * @return array|null array('count', 'ts') si hay que avisar
     */
    public static function signatureWarning($stored, $now)
    {
        if (!is_array($stored) || !isset($stored['count']) || (int) $stored['count'] < self::SIGNATURE_THRESHOLD) {
            return null;
        }
        if (empty($stored['ts']) || ((int) $now - (int) $stored['ts']) > self::SIGNATURE_WARNING_TTL) {
            return null;
        }

        return $stored;
    }

    /**
     * Códigos de idioma de PrestaShop que son español: España y los regionales
     * (Argentina, Colombia, México, Perú, Venezuela). Cada uno tiene su carpeta
     * de plantillas en mails/.
     */
    const SPANISH_ISOS = 'es,ag,cb,mx,pe,ve';

    /**
     * @param mixed $langIso iso del idioma en PrestaShop
     *
     * @return bool
     */
    public static function isSpanishIso($langIso)
    {
        return in_array(strtolower(trim((string) $langIso)), explode(',', self::SPANISH_ISOS), true);
    }

    /**
     * Correo al comercio por la API key rechazada.
     *
     * @return array{template: string, subject: string, vars: array}
     */
    public static function apiKeyRejectedMail($code, $langIso)
    {
        $es = self::isSpanishIso($langIso);
        // Mail::Send ya antepone «[nombre de la tienda]» al asunto.
        $subject = $es ? 'Khipu está deshabilitado en tu checkout' : 'Khipu is disabled in your checkout';

        return array(
            'template' => 'khipu_api_key_rejected',
            'subject' => $subject,
            'vars' => array('{http_code}' => (string) (int) $code),
        );
    }
}
