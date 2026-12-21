<?php

/**
 * Lógica pura de los medios de pago de Khipu: etiqueta de cada medio, título
 * compuesto de la fila del checkout y selección del panel (qué medios de la
 * cuenta se ofrecen).
 *
 * No depende de PrestaShop: recibe la lista de KhipuApi::getPaymentMethods()
 * y el JSON guardado en KHIPU_ENABLED_METHODS, y devuelve datos simples.
 */
class KhipuMethods
{
    const REGULAR = 'REGULAR_TRANSFER';
    const SIMPLIFIED = 'SIMPLIFIED_TRANSFER';
    const LIGOPAY = 'LIGOPAY';
    const NAVE = 'NAVE';

    /**
     * Etiquetas visibles. Sus claves son además los medios que tienen controlador
     * (y por lo tanto fila en el checkout).
     *
     * @var array
     */
    private static $labels = array(
        'REGULAR_TRANSFER' => 'Transferencia normal',
        'SIMPLIFIED_TRANSFER' => 'Transferencia simplificada',
        'LIGOPAY' => 'LigoPay',
        'NAVE' => 'Pago por QR',
    );

    /**
     * Medios que la cuenta puede tener habilitados pero que no sirven para pagar
     * una compra: nunca se muestran. Sumar uno acá es todo lo que hace falta.
     *
     * @var array
     */
    private static $excluded = array('DIRECT_DEBIT');

    /**
     * Corte por monto en soles entre LigoPay y la transferencia normal.
     *
     * LigoPay: Khipu no lo ofrece sobre su tope, y un cobro creado con
     * `mandatory_payment_method: LIGOPAY` queda sin medios para pagar.
     * Confirmado por Khipu: 500 PEN es un límite fijo que Ligo aplica a todos
     * sus QR y no es modificable (no depende de la cuenta ni del comercio).
     *
     * Transferencia normal: Khipu la segrega por monto en un servicio previo a
     * la página de pago («bill»): bajo el corte solo deja LigoPay, y como queda
     * un único medio, la página abre LigoPay aunque el pedido se haya hecho
     * con transferencia normal (visto en vivo en las tres tiendas con una
     * cuenta LIGOPAY + REGULAR_TRANSFER). Por eso esa fila tampoco se ofrece
     * bajo el corte, tenga o no la cuenta LigoPay (con simplificada + normal
     * y 300 soles se ofrece solo la simplificada).
     *
     * Borde confirmado por Khipu: LigoPay hasta 500 inclusive (monto <= 500)
     * y transferencia normal solo con más de 500 (monto > 500). Un test exige
     * que entre las dos líneas cubran cada monto con exactamente uno de los
     * dos medios.
     */
    const LIGOPAY_MAX_PEN = 500, LIGOPAY_MAX_PEN_INCLUSIVE = true;
    const REGULAR_MIN_PEN = 500, REGULAR_MIN_PEN_INCLUSIVE = false;

    /**
     * Medios que en modo Embebido se abren en el modal de Khipu Web (kws.js).
     * La transferencia normal no está: Khipu confirmó que no existe en Khipu
     * Web embebido, así que siempre redirige al sitio de Khipu.
     *
     * @var array
     */
    private static $khipuWeb = array('SIMPLIFIED_TRANSFER', 'LIGOPAY', 'NAVE');

    /**
     * Medios cuyo pago se crea SIN `mandatory_payment_method`: la transferencia
     * normal. Con el parámetro, en la cuenta de Perú un cobro de 500 PEN o
     * menos queda sin medios («No hay medios de pago disponibles para este
     * cobro»; 500,01 sí funciona); sin él, el cobro avanza desde
     * `transfer_url` (visto en vivo).
     *
     * Para volver a mandarlo basta sacar 'REGULAR_TRANSFER' de esta lista.
     *
     * @var array
     */
    private static $withoutMandatory = array('REGULAR_TRANSFER');

    /**
     * Clave de la respuesta de Khipu con la URL propia de cada medio.
     *
     * @var array
     */
    private static $urlKeys = array(
        'REGULAR_TRANSFER' => 'transfer_url',
        'SIMPLIFIED_TRANSFER' => 'simplified_transfer_url',
        'LIGOPAY' => 'ligopay_url',
        'NAVE' => 'nave_url',
    );

    /**
     * País de los íconos por moneda (ver iconCountry()).
     *
     * @var array
     */
    private static $iconCountries = array(
        'CLP' => 'cl',
        'PEN' => 'pe',
        'ARS' => 'ar',
    );

    /**
     * Íconos del checkout por medio y país (diseño, 2026-12; SVG de 80x24).
     * '*' vale para cualquier país.
     *
     * @var array
     */
    private static $icons = array(
        'SIMPLIFIED_TRANSFER' => array(
            'cl' => 'khipu-tef-simplificada-cl.svg',
        ),
        'REGULAR_TRANSFER' => array(
            'cl' => 'khipu-tef-manual-cl.svg',
            'pe' => 'khipu-tef-manual-pe.svg',
            'ar' => 'khipu-tef-manual-ar.svg',
        ),
        'LIGOPAY' => array('*' => 'khipu-qr-pe.svg'),
        'NAVE' => array('*' => 'khipu-qr-ar.svg'),
    );

    /**
     * Íconos anteriores, para un medio o país sin ícono nuevo. El de la
     * simplificada es khipu-transferencia-simplificada.png (150x50) dentro de un
     * SVG de 72x24: la misma altura que los nuevos (24 px), ancho proporcional.
     * El tema muestra el logo a su tamaño natural y el módulo no carga CSS en
     * el checkout.
     *
     * @var array
     */
    private static $legacyIcons = array(
        'SIMPLIFIED_TRANSFER' => 'khipu-transferencia-simplificada-24.svg',
    );

    /**
     * Etiqueta del medio. Un id que el módulo no conoce se muestra con el id
     * legible ("ALGUN_MEDIO" -> "Algun medio"), para que aparezca en el panel.
     *
     * @param string $methodId
     *
     * @return string
     */
    public static function label($methodId)
    {
        $methodId = (string) $methodId;
        if (isset(self::$labels[$methodId])) {
            return self::$labels[$methodId];
        }

        return ucfirst(strtolower(str_replace('_', ' ', $methodId)));
    }

    /**
     * Título de la fila del checkout: "{Título} - {Medio}". Un título vacío
     * o en blanco cae a "Khipu" para que la fila nunca quede sin nombre.
     *
     * @param string $title
     * @param string $methodId
     *
     * @return string
     */
    public static function composeTitle($title, $methodId)
    {
        $title = trim((string) $title);
        if ($title === '') {
            $title = 'Khipu';
        }

        return $title . ' - ' . self::label($methodId);
    }

    /**
     * Ids únicos de la cuenta, sin los excluidos, en el orden de visualización
     * (ver sortForDisplay(): simplificada primero, normal al final, el resto en el
     * orden en que Khipu los devuelve). Un medio que el módulo no conoce se incluye
     * igual (aparece en el panel); si no tiene controlador, no genera ninguna fila en el checkout
     * (ver visibleMethodIds()).
     *
     * @param array|null $methods lista de KhipuApi::getPaymentMethods()
     *
     * @return array
     */
    public static function accountMethodIds($methods)
    {
        $ids = array();
        if (!is_array($methods)) {
            return $ids;
        }
        foreach ($methods as $method) {
            if (!is_array($method) || !isset($method['id']) || !is_scalar($method['id'])) {
                continue;
            }
            $id = (string) $method['id'];
            if ($id === '' || in_array($id, self::$excluded, true) || in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
        }

        return self::sortForDisplay($ids);
    }

    /**
     * Orden en que se muestran los medios, tanto en las casillas del panel como
     * en las filas del checkout: la transferencia simplificada primero y la
     * transferencia normal (manual) siempre al final. Son dos reglas
     * independientes: si la cuenta solo tiene esas dos, queda simplificada y
     * normal; si tiene otros, quedan en medio en el orden en que Khipu los
     * devuelve. Orden estable: no se reordena nada más.
     *
     * @param array $ids
     *
     * @return array
     */
    private static function sortForDisplay(array $ids)
    {
        $first = array();
        $middle = array();
        $last = array();
        foreach ($ids as $id) {
            if ($id === self::SIMPLIFIED) {
                $first[] = $id;
            } elseif ($id === self::REGULAR) {
                $last[] = $id;
            } else {
                $middle[] = $id;
            }
        }

        return array_merge($first, $middle, $last);
    }

    /**
     * Si el comercio marcó el medio. Sin JSON de lista (nunca guardó, o el
     * valor está corrupto) se ofrecen todos; una lista, aun vacía, es una
     * selección explícita.
     *
     * @param string $methodId
     * @param string|null $saved JSON guardado en KHIPU_ENABLED_METHODS
     *
     * @return bool
     */
    public static function isSelected($methodId, $saved)
    {
        if ($saved === null || $saved === '') {
            return true;
        }
        $list = json_decode($saved, true);
        if (!is_array($list)) {
            return true;
        }

        return in_array($methodId, $list, true);
    }

    /**
     * Selección enviada por el formulario, limitada a los ids de la cuenta y
     * sin duplicados: lo que llega por POST no es de fiar.
     *
     * @param mixed $posted
     * @param array $accountIds
     *
     * @return array
     */
    public static function normalizeSelection($posted, array $accountIds)
    {
        $selected = array();
        if (!is_array($posted)) {
            return $selected;
        }
        foreach ($posted as $id) {
            if (is_string($id) && in_array($id, $accountIds, true) && !in_array($id, $selected, true)) {
                $selected[] = $id;
            }
        }

        return $selected;
    }

    /**
     * Si el POST cambia las credenciales respecto de las guardadas. Un valor
     * null es un campo que no vino en el POST (el otro panel) y no cuenta
     * como cambio. Se comparan ya sin espacios sobrantes.
     *
     * @param mixed $savedApiKey
     * @param mixed $savedMerchantId
     * @param string|null $postedApiKey
     * @param string|null $postedMerchantId
     *
     * @return bool
     */
    public static function credentialsChanged($savedApiKey, $savedMerchantId, $postedApiKey, $postedMerchantId)
    {
        if (null !== $postedApiKey && (string) $savedApiKey !== trim((string) $postedApiKey)) {
            return true;
        }

        return null !== $postedMerchantId && (string) $savedMerchantId !== trim((string) $postedMerchantId);
    }

    /**
     * El modo embebido (Khipu Web) existe si la cuenta tiene al menos un medio
     * que se abre en Khipu Web: transferencia simplificada o QR (LigoPay,
     * NAVE). Con solo transferencia normal no hay nada que embeber.
     *
     * Con $reviewed solo cuentan los medios revisados: uno que la cuenta ganó
     * y el comercio no revisó no desbloquea el interruptor del panel.
     *
     * @param array|null $methods
     * @param array|null $reviewed ids revisados; null no filtra
     *
     * @return bool
     */
    public static function embeddedAvailable($methods, $reviewed = null)
    {
        $ids = self::accountMethodIds($methods);
        if (null !== $reviewed) {
            $ids = array_intersect($ids, $reviewed);
        }

        return count(array_intersect(self::$khipuWeb, $ids)) > 0;
    }

    /**
     * Si el medio se abre en el modal de Khipu Web (kws.js) en modo Embebido.
     * La transferencia normal no: siempre redirige.
     *
     * @param mixed $methodId
     *
     * @return bool
     */
    public static function opensInKhipuWeb($methodId)
    {
        return is_string($methodId) && in_array($methodId, self::$khipuWeb, true);
    }

    /**
     * País de los íconos del checkout según la moneda del carro: CLP→cl,
     * PEN→pe, ARS→ar. Otra moneda (o ninguna) usa los de Chile: es un supuesto,
     * no una regla de Khipu.
     *
     * @param mixed $currencyIso
     *
     * @return string
     */
    public static function iconCountry($currencyIso)
    {
        $iso = is_string($currencyIso) ? strtoupper(trim($currencyIso)) : '';

        return isset(self::$iconCountries[$iso]) ? self::$iconCountries[$iso] : 'cl';
    }

    /**
     * Ícono de la fila del checkout (archivo de views/img/), por medio y país
     * (ver iconCountry()). Un medio o un país sin ícono propio en $icons cae al
     * ícono antiguo del medio, si tiene ($legacyIcons); si no, null (sin ícono).
     * La transferencia simplificada solo tiene ícono propio en Chile; en Perú
     * y Argentina usa el anterior.
     *
     * @param mixed $methodId
     * @param mixed $currencyIso moneda del carro
     *
     * @return string|null
     */
    public static function icon($methodId, $currencyIso)
    {
        if (!is_string($methodId)) {
            return null;
        }
        $country = self::iconCountry($currencyIso);
        if (isset(self::$icons[$methodId][$country])) {
            return self::$icons[$methodId][$country];
        }
        if (isset(self::$icons[$methodId]['*'])) {
            return self::$icons[$methodId]['*'];
        }

        return isset(self::$legacyIcons[$methodId]) ? self::$legacyIcons[$methodId] : null;
    }

    /**
     * Clave de la respuesta de POST /v3/payments (y de GET /v3/payments/{id})
     * con la URL propia del medio en el sitio de Khipu.
     *
     * @param mixed $methodId
     *
     * @return string|null null para un medio sin controlador
     */
    public static function urlKey($methodId)
    {
        return (is_string($methodId) && isset(self::$urlKeys[$methodId])) ? self::$urlKeys[$methodId] : null;
    }

    /**
     * Valor de `mandatory_payment_method` al crear el pago: el id del medio de
     * la fila elegida, para que Khipu ofrezca solo ese. Va un solo medio.
     *
     * Es el único lugar que decide si un medio lo manda: ver $withoutMandatory
     * (la transferencia normal no lo manda).
     *
     * @param mixed $methodId
     *
     * @return string|null null si el medio no tiene fila en el checkout o está
     *                     en $withoutMandatory
     */
    public static function mandatoryPaymentMethod($methodId)
    {
        if (!is_string($methodId) || !isset(self::$labels[$methodId])) {
            return null;
        }

        return in_array($methodId, self::$withoutMandatory, true) ? null : $methodId;
    }

    /**
     * Si el medio sirve para pagar ese monto. Solo en soles: LigoPay hasta su
     * tope y la transferencia normal sobre el corte (ver LIGOPAY_MAX_PEN y
     * REGULAR_MIN_PEN). El resto de los medios y las demás monedas pasan
     * siempre: los montos están dados en soles y no se inventa una conversión.
     *
     * @param string $methodId
     * @param float|int|string $amount total a cobrar
     * @param string $currency código ISO de la moneda del carro
     *
     * @return bool
     */
    public static function acceptsAmount($methodId, $amount, $currency)
    {
        if ('PEN' !== strtoupper((string) $currency)) {
            return true;
        }
        $amount = (float) $amount;
        if (self::LIGOPAY === $methodId) {
            return self::LIGOPAY_MAX_PEN_INCLUSIVE ? $amount <= self::LIGOPAY_MAX_PEN : $amount < self::LIGOPAY_MAX_PEN;
        }
        if (self::REGULAR === $methodId) {
            return self::REGULAR_MIN_PEN_INCLUSIVE ? $amount >= self::REGULAR_MIN_PEN : $amount > self::REGULAR_MIN_PEN;
        }

        return true;
    }

    /**
     * Mensaje para el comprador que llega a crear el pago de un medio con un
     * total fuera de su rango (por la URL directa del medio, o con un carro que
     * cambió después de ver las opciones). Sale de las mismas constantes que
     * acceptsAmount(), así que sigue al borde si se cambia.
     *
     * @param mixed $methodId
     *
     * @return string|null null para un medio sin rango de monto
     */
    public static function amountOutOfRangeMessage($methodId)
    {
        if (self::LIGOPAY === $methodId) {
            return sprintf(
                'LigoPay solo acepta pagos %s S/ %s. Para el total de tu compra, elige otro medio de pago.',
                self::LIGOPAY_MAX_PEN_INCLUSIVE ? 'de hasta' : 'de menos de',
                self::formatPen(self::LIGOPAY_MAX_PEN)
            );
        }
        if (self::REGULAR === $methodId) {
            return sprintf(
                'La transferencia normal solo está disponible para compras %s S/ %s. Para el total de tu compra, elige otro medio de pago.',
                self::REGULAR_MIN_PEN_INCLUSIVE ? 'desde' : 'de más de',
                self::formatPen(self::REGULAR_MIN_PEN)
            );
        }

        return null;
    }

    /**
     * Monto en soles con coma decimal: 500 -> "500,00".
     *
     * @param float|int $amount
     *
     * @return string
     */
    private static function formatPen($amount)
    {
        return number_format((float) $amount, 2, ',', '.');
    }

    /**
     * De una lista de medios, los que sirven para pagar ese monto, en el mismo
     * orden.
     *
     * @param array $methodIds
     * @param float|int|string $amount
     * @param string $currency
     *
     * @return array
     */
    public static function payableMethodIds(array $methodIds, $amount, $currency)
    {
        $payable = array();
        foreach ($methodIds as $id) {
            if (self::acceptsAmount($id, $amount, $currency)) {
                $payable[] = $id;
            }
        }

        return $payable;
    }

    /**
     * Medios que se ofrecen en el checkout: los de la cuenta (en su orden) que
     * el comercio ya revisó en la configuración, dejó marcados y que además
     * tienen controlador. Un medio sin controlador puede estar marcado en el
     * panel sin que pase nada acá.
     *
     * @param array|null $methods
     * @param string|null $saved JSON de KHIPU_ENABLED_METHODS
     * @param array|null $reviewed ids revisados (ver reviewedIds()); null no
     *                             filtra (solo para la lógica sin revisión)
     *
     * @return array
     */
    public static function visibleMethodIds($methods, $saved, $reviewed = null)
    {
        $visible = array();
        foreach (self::accountMethodIds($methods) as $id) {
            if (isset(self::$labels[$id]) && self::isSelected($id, $saved)
                && (null === $reviewed || in_array($id, $reviewed, true))) {
                $visible[] = $id;
            }
        }

        return $visible;
    }

    // --- medios revisados (KHIPU_REVIEWED_METHODS) ---------------------------
    //
    // Un medio que la cuenta de Khipu gana sin que el comercio lo haya visto en
    // la configuración no se ofrece hasta que lo marque y guarde ahí. La lista
    // de revisados guarda todo medio que el comercio tuvo a la vista al guardar
    // la configuración, y nunca se achica: un medio que desaparece de la cuenta
    // y vuelve no cuenta como nuevo.

    /**
     * Ids revisados guardados. null si nunca se guardó la lista (o el valor
     * está corrupto): el módulo la llena entonces con los medios que la cuenta
     * tiene en ese momento, que son los que la tienda ya ofrecía.
     *
     * @param mixed $saved JSON de KHIPU_REVIEWED_METHODS (Configuration::get
     *                     devuelve false si no existe)
     *
     * @return array|null
     */
    public static function reviewedIds($saved)
    {
        if (!is_string($saved) || '' === $saved) {
            return null;
        }
        $list = json_decode($saved, true);
        if (!is_array($list)) {
            return null;
        }

        return array_values(array_unique(array_filter($list, 'is_string')));
    }

    /**
     * Si el medio es nuevo para el comercio: la cuenta lo tiene y nunca lo
     * revisó en la configuración.
     *
     * @param string $methodId
     * @param array $reviewed
     *
     * @return bool
     */
    public static function isNew($methodId, array $reviewed)
    {
        return !in_array($methodId, $reviewed, true);
    }

    /**
     * Revisados tras guardar la configuración: los de antes más los que el
     * formulario mostró (limitados a la cuenta). No se quita ninguno.
     *
     * @param array $reviewed
     * @param mixed $shown ids que el formulario mostró (POST, no es de fiar)
     * @param array $accountIds
     *
     * @return array
     */
    public static function mergeReviewed(array $reviewed, $shown, array $accountIds)
    {
        foreach (self::normalizeSelection($shown, $accountIds) as $id) {
            if (!in_array($id, $reviewed, true)) {
                $reviewed[] = $id;
            }
        }

        return $reviewed;
    }

    /**
     * Selección a guardar en KHIPU_ENABLED_METHODS: lo marcado entre lo que el
     * formulario mostró, más lo que ya estaba habilitado y el formulario no
     * mostró (un medio que hoy no está en la cuenta, o que llegó después de
     * abrir la página). Así un medio que desaparece y vuelve queda como el
     * comercio lo dejó, y uno que nadie vio no se habilita por guardar.
     *
     * Sin lista guardada (o corrupta) lo habilitado eran todos los revisados.
     *
     * @param mixed $posted ids marcados (POST)
     * @param mixed $shown ids que el formulario mostró (POST)
     * @param array $accountIds
     * @param mixed $saved JSON de KHIPU_ENABLED_METHODS
     * @param array $reviewed
     *
     * @return array
     */
    public static function selectionToSave($posted, $shown, array $accountIds, $saved, array $reviewed)
    {
        $shownIds = self::normalizeSelection($shown, $accountIds);
        $selection = self::normalizeSelection($posted, $shownIds);

        $list = is_string($saved) && '' !== $saved ? json_decode($saved, true) : null;
        $before = is_array($list) ? array_filter($list, 'is_string') : $reviewed;
        foreach ($before as $id) {
            if (!in_array($id, $shownIds, true) && !in_array($id, $selection, true)) {
                $selection[] = $id;
            }
        }

        return $selection;
    }
}
