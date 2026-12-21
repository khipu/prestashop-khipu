<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @author    khipu <support@khipu.com>
 * @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

require_once dirname(__FILE__) . '/KhipuAlertRules.php';

/**
 * Lógica pura del pago embebido (Khipu Web): qué id se le pasa a KWS y cuándo
 * se puede borrar el pago y cancelar el pedido si el comprador lo abandona.
 *
 * No depende de PrestaShop ni hace red, para poder probarla con PHPUnit.
 */
class KhipuEmbeddedRules
{
    /** Resultado de consultar un pago guardado, ver paymentLookup(). */
    const LOOKUP_FOUND = 'found';
    const LOOKUP_GONE = 'gone';
    const LOOKUP_FOREIGN = 'foreign';
    const LOOKUP_UNKNOWN = 'unknown';

    /** Resultado del DELETE de un pago, ver deleteOutcome(). */
    const DELETE_DONE = 'deleted';
    const DELETE_ASK = 'ask';
    const DELETE_UNKNOWN = 'unknown';

    /** Qué hacer con un pedido en espera cuyo pago no se pudo borrar, ver cancelVerdict(). */
    const CANCEL = 'cancel';
    const CANCEL_UNSEEN = 'cancel_unseen';
    const KEEP = 'keep';
    const KEEP_PAID = 'keep_paid';
    const KEEP_UNKNOWN = 'keep_unknown';
    const KEEP_VERIFYING = 'keep_verifying';

    /** beforeDelete(): el pago sigue pendiente y es del pedido, se puede borrar. */
    const DELETE_NOW = 'delete_now';

    /** Lo que devuelve KhipuPayment::cancelOpenOrderOutcome() además de los KEEP_*. */
    const ORDER_CANCELED = 'canceled';
    const ORDER_NOT_OPEN = 'not_open';

    /** A dónde va el comprador que volvió con return=cancel, ver cancelReturnTarget(). */
    const RETURN_CONFIRMATION = 'confirmation';
    const RETURN_CHECKOUT = 'checkout';
    const RETURN_HOME = 'home';

    /** Segundos que el vencimiento automático espera tras un fallo de Khipu. */
    const SWEEP_PAUSE_SECONDS = 300;

    /**
     * Pedidos seguidos sin respuesta útil de Khipu con que el vencimiento
     * automático da el problema por general y deja el resto del lote.
     */
    const SWEEP_UNKNOWN_LIMIT = 2;

    /**
     * Inicio de la nota privada que saca un pedido del vencimiento automático.
     * La llevan dos notas: la del pago que figura pagado en Khipu sin que la
     * notificación lo marcara (paidUnconfirmedNote) y la del pedido vencido
     * cuyo pago sigue vivo y Khipu no deja borrar (livePaymentNote).
     */
    const REVIEW_NOTE_PREFIX = 'Khipu pedido en revisión: ';

    /**
     * Códigos HTTP de GET /v3/payments/{id} que significan «la cuenta
     * configurada no ve este pago»: es de otra cuenta (el comercio cambió de
     * credenciales) o el id no existe. Confirmado por Khipu: en los dos
     * casos responde siempre 400, sin código de error en el cuerpo (solo
     * `field` y `message`). El texto de `message` no se usa para decidir.
     *
     * 403 no va acá, y es definitivo: Khipu lo responde cuando la API key
     * falta, es inválida o no se puede verificar. Eso habla de la llave, no
     * del pago, que puede seguir siendo de la cuenta y pagable: «no se sabe,
     * no tocar». Khipu no responde 401; si llegara, tampoco se toca nada.
     *
     * @var array
     */
    private static $foreignStatuses = array(400);

    /**
     * Qué dice Khipu de un pago guardado, decidido por el código HTTP antes de
     * mirar el cuerpo.
     *
     * @param int   $status código HTTP de KhipuApi::lookupPayment(); 0 sin respuesta
     * @param mixed $data   cuerpo decodificado
     *
     * @return string LOOKUP_FOUND   2xx con un objeto: el cuerpo es el pago
     *                LOOKUP_GONE    2xx con status "deleted": el pago está borrado
     *                LOOKUP_FOREIGN el pago no es de esta cuenta ($foreignStatuses)
     *                LOOKUP_UNKNOWN sin respuesta, 403, 404, 429, 5xx o cualquier
     *                               otra cosa: no se sabe, no se toca nada
     *
     * Un 404 no dice nada del pago. Confirmado por Khipu: un pago que no
     * existe responde 400 y uno borrado responde 200 con status "deleted".
     * Un 404 puede ser una ruta mal armada o un proxy por delante.
     */
    public static function paymentLookup($status, $data)
    {
        $status = (int) $status;

        if ($status >= 200 && $status < 300) {
            if (!is_array($data) || !$data) {
                return self::LOOKUP_UNKNOWN;
            }

            // Khipu responde 200 con status "deleted" para un pago borrado: ya
            // no se puede pagar, igual que uno que no existe.
            return (isset($data['status']) && 'deleted' === $data['status']) ? self::LOOKUP_GONE : self::LOOKUP_FOUND;
        }

        return in_array($status, self::$foreignStatuses, true) ? self::LOOKUP_FOREIGN : self::LOOKUP_UNKNOWN;
    }

    /**
     * Qué se sabe tras el DELETE de un pago.
     *
     * Un 4xx no dice por qué: Khipu responde 400 para un pago ya pagado, uno
     * ya borrado, un id que no existe (visto en vivo: 400, no 404) y uno de
     * otra cuenta. Nunca se cancela un pedido por ese código solo:
     * hay que consultar el pago (DELETE_ASK) y decidir con cancelVerdict().
     *
     * @param int $status código HTTP de deletePayment(); 0 si no hubo respuesta
     *
     * @return string DELETE_DONE    2xx: el pago dejó de ser pagable
     *                DELETE_ASK     4xx (también 404, que no dice nada del pago):
     *                               consultar el pago antes de decidir
     *                DELETE_UNKNOWN sin respuesta, 408, 429, 5xx u otro: Khipu no
     *                               está para preguntas, no se toca nada
     */
    public static function deleteOutcome($status)
    {
        $status = (int) $status;

        if (self::deleteSucceeded($status)) {
            return self::DELETE_DONE;
        }

        if ($status >= 400 && $status < 500 && 408 !== $status && 429 !== $status) {
            return self::DELETE_ASK;
        }

        return self::DELETE_UNKNOWN;
    }

    /**
     * Qué dice la página de confirmación del pedido.
     *
     * @param bool $paid    el pedido está pagado, o lo estuvo (enviado, entregado)
     * @param bool $waiting el pedido sigue en «Esperando pago Khipu»
     *
     * @return string 'ok' pago recibido | 'waiting' falta la confirmación de
     *                Khipu | 'failed' ni lo uno ni lo otro (cancelado, error)
     */
    public static function confirmationStatus($paid, $waiting)
    {
        if ($paid) {
            return 'ok';
        }

        return $waiting ? 'waiting' : 'failed';
    }

    /**
     * ¿El pedido es de la tienda que atiende la petición? Cada tienda trabaja
     * con sus propias credenciales de Khipu y solo con sus pedidos.
     *
     * @param mixed $orderShopId   id_shop del pedido
     * @param mixed $contextShopId id de la tienda del contexto
     *
     * @return bool
     */
    public static function isOrderOfShop($orderShopId, $contextShopId)
    {
        return (int) $orderShopId > 0 && (int) $orderShopId === (int) $contextShopId;
    }

    /**
     * Token de la URL de cancelación de un pedido: solo quien recibió esa URL
     * (el comprador, desde Khipu) lo conoce.
     *
     * @param string $key       clave privada de la tienda
     * @param string $reference referencia del pedido
     *
     * @return string 32 caracteres hexadecimales
     */
    public static function cancelToken($key, $reference)
    {
        return substr(hash_hmac('sha256', 'khipu-cancel|' . (string) $reference, (string) $key), 0, 32);
    }

    /**
     * ¿Se acepta la vuelta con return=cancel para este pedido? Un pedido
     * creado desde que el módulo pone el token en la URL lo exige. Uno
     * anterior (su cobro se creó sin token) se acepta sin él, para que se
     * pueda cancelar igual.
     *
     * @param mixed  $since        hora (epoch) desde la que los cobros llevan token; 0 o vacío = ninguno todavía
     * @param string $orderDateAdd fecha de creación del pedido ("Y-m-d H:i:s")
     * @param string $expected     cancelToken() del pedido
     * @param mixed  $given        el token que vino en la URL
     *
     * @return bool
     */
    public static function cancelReturnAllowed($since, $orderDateAdd, $expected, $given)
    {
        if (is_string($given) && '' !== $given && hash_equals((string) $expected, $given)) {
            return true;
        }
        $since = (int) $since;
        $created = strtotime((string) $orderDateAdd);

        return $since <= 0 || (false !== $created && $created < $since);
    }

    /**
     * ¿Se devuelve el cupón al cancelar el pedido sin pago? Uno de uso parcial
     * por monto no: al crear el pedido pudo generar otro cupón por el saldo,
     * y devolver el original duplicaría el descuento.
     *
     * @param mixed $partialUse      cart_rule.partial_use
     * @param mixed $reductionAmount cart_rule.reduction_amount
     *
     * @return bool
     */
    public static function couponCanBeReleased($partialUse, $reductionAmount)
    {
        return !((int) $partialUse === 1 && (float) $reductionAmount > 0);
    }

    /**
     * Nota privada del pedido con los cupones devueltos.
     *
     * @param array $names nombres de los cupones
     *
     * @return string
     */
    public static function couponsReleasedNote(array $names)
    {
        $clean = array();
        foreach ($names as $name) {
            $name = trim(preg_replace('/\s+/', ' ', strip_tags((string) $name)));
            $clean[] = '' === $name ? '(sin nombre)' : substr($name, 0, 80);
        }

        return 'Khipu: el pedido se canceló sin pago y sus cupones volvieron a quedar disponibles: ' . implode(', ', $clean) . '.';
    }

    /**
     * Desde cuándo se exige el token cuando lo fija el primer cobro: la hora
     * de su pedido, para que ese pedido (que ya lleva token) también lo exija.
     *
     * @param int    $now
     * @param string $orderDateAdd fecha de creación del pedido del cobro
     *
     * @return int
     */
    public static function cancelTokenSince($now, $orderDateAdd)
    {
        $created = strtotime((string) $orderDateAdd);

        return (false !== $created && $created > 0) ? min((int) $now, $created) : (int) $now;
    }

    /**
     * Si el pago es el de ese pedido y Khipu lo da por pagado.
     *
     * @param string $orderReference
     * @param mixed  $payment cuerpo de un GET 2xx
     *
     * @return bool
     */
    public static function isPaidPaymentOf($orderReference, $payment)
    {
        return is_array($payment) && is_string($orderReference) && '' !== $orderReference
            && isset($payment['transaction_id'], $payment['status'])
            && $payment['transaction_id'] === $orderReference
            && 'done' === $payment['status'];
    }

    /**
     * Qué hacer con un pedido en espera cuyo pago Khipu no aceptó borrar,
     * según lo que dice la consulta del pago.
     *
     * @param string $orderReference
     * @param string $lookup  resultado de paymentLookup()
     * @param mixed  $payment cuerpo de la consulta
     *
     * @return string CANCEL        el pago ya no existe: se cancela
     *                CANCEL_UNSEEN esta cuenta no ve el pago (no existe o es
     *                              de otra cuenta): no se puede borrar ni se va
     *                              a notificar; se cancela y queda una nota
     *                KEEP_PAID     figura pagado: no se cancela, queda para
     *                              revisar a mano
     *                KEEP          el pago existe y sigue vivo: el pedido espera
     *                              (el vencimiento lo marca una vez para revisión,
     *                              ver livePaymentNote())
     *                KEEP_UNKNOWN  no se pudo saber: no se toca nada
     */
    public static function cancelVerdict($orderReference, $lookup, $payment)
    {
        if (self::LOOKUP_GONE === $lookup) {
            return self::CANCEL;
        }

        if (self::LOOKUP_FOREIGN === $lookup) {
            return self::CANCEL_UNSEEN;
        }

        if (self::LOOKUP_FOUND !== $lookup) {
            return self::KEEP_UNKNOWN;
        }

        return self::isPaidPaymentOf($orderReference, $payment) ? self::KEEP_PAID : self::KEEP;
    }

    /**
     * Qué hacer con el pago de un pedido en espera antes de intentar borrarlo,
     * según GET /payments/{id}. Es la regla común: se consulta antes del
     * DELETE.
     *
     * @param string $orderReference
     * @param int    $status  código HTTP de la consulta; 0 sin respuesta
     * @param mixed  $payment cuerpo de la consulta
     *
     * @return string DELETE_NOW     pendiente y de este pedido: borrarlo (y decidir con afterDelete())
     *                CANCEL         ya no existe (borrado): se cancela sin DELETE
     *                CANCEL_UNSEEN  400: la cuenta no lo ve; se cancela con nota
     *                KEEP_PAID      figura pagado: no se toca, queda para revisar
     *                KEEP_VERIFYING Khipu lo está verificando: no se toca ni se cancela
     *                KEEP           existe con algo inesperado (otra referencia u otro estado): no se toca
     *                KEEP_UNKNOWN   sin respuesta útil (0, 403, 404, 429, 5xx…): no se toca
     */
    public static function beforeDelete($orderReference, $status, $payment)
    {
        $lookup = self::paymentLookup($status, $payment);

        if (self::LOOKUP_FOUND !== $lookup) {
            return self::cancelVerdict($orderReference, $lookup, $payment);
        }

        if (self::isPaidPaymentOf($orderReference, $payment)) {
            return self::KEEP_PAID;
        }

        $state = isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';

        if ('verifying' === $state) {
            return self::KEEP_VERIFYING;
        }

        if ('pending' === $state && is_string($orderReference) && '' !== $orderReference
            && isset($payment['transaction_id']) && $payment['transaction_id'] === $orderReference) {
            return self::DELETE_NOW;
        }

        return self::KEEP;
    }

    /**
     * Decisión completa tras intentar borrar el pago de un pedido en espera.
     * El código del DELETE nunca cancela solo: un 4xx obliga a consultar el
     * pago, y sin respuesta útil no se pregunta ni se toca nada.
     *
     * @param string   $orderReference
     * @param int      $deleteStatus código HTTP del DELETE; 0 sin respuesta
     * @param callable $lookup       function (): array('status' => int, 'data' => array),
     *                               el GET del pago; solo se llama si hace falta
     *
     * @return array array('verdict' => CANCEL | CANCEL_UNSEEN | KEEP | KEEP_PAID | KEEP_UNKNOWN,
     *                     'lookup_status' => int código del GET, 0 si no se hizo)
     */
    public static function afterDelete($orderReference, $deleteStatus, $lookup)
    {
        $deleted = self::deleteOutcome($deleteStatus);

        if (self::DELETE_DONE === $deleted) {
            return array('verdict' => self::CANCEL, 'lookup_status' => 0);
        }

        if (self::DELETE_ASK !== $deleted) {
            return array('verdict' => self::KEEP_UNKNOWN, 'lookup_status' => 0);
        }

        $found = call_user_func($lookup);
        $status = (is_array($found) && isset($found['status'])) ? (int) $found['status'] : 0;
        $data = (is_array($found) && isset($found['data'])) ? $found['data'] : null;

        return array(
            'verdict' => self::cancelVerdict($orderReference, self::paymentLookup($status, $data), $data),
            'lookup_status' => $status,
        );
    }

    /**
     * Nota privada del pedido que se canceló sin poder borrar su pago.
     *
     * @param string $paymentId
     * @param int    $status código HTTP de la consulta
     *
     * @return string
     */
    public static function unseenPaymentNote($paymentId, $status)
    {
        return 'Khipu: la cuenta configurada no ve el pago ' . $paymentId . ' (HTTP ' . (int) $status
            . '): no existe o es de otra cuenta. No se borró en Khipu; el pedido se canceló igual.';
    }

    /**
     * Línea del log al cancelar un pedido cuyo pago la cuenta configurada no
     * ve. Sin datos del comprador.
     *
     * @param string $paymentId
     * @param string $orderReference
     * @param int    $status código HTTP de la consulta del pago
     *
     * @return string
     */
    public static function unseenPaymentLog($paymentId, $orderReference, $status)
    {
        return 'Khipu: se canceló el pedido ' . $orderReference . ' porque la cuenta configurada no ve su pago '
            . $paymentId . ' (HTTP ' . (int) $status . '): no existe o es de otra cuenta. No se borró en Khipu.';
    }

    /**
     * Nota privada del pedido que sigue en espera con el pago ya pagado en
     * Khipu. Empieza con REVIEW_NOTE_PREFIX: con ella el vencimiento
     * automático deja de tocar el pedido.
     *
     * @param string $paymentId
     *
     * @return string
     */
    public static function paidUnconfirmedNote($paymentId)
    {
        return self::REVIEW_NOTE_PREFIX . 'el pago ' . $paymentId . ' figura pagado en Khipu y el pedido sigue en espera'
            . ' de pago. El vencimiento automático ya no lo cancela: revísalo a mano.';
    }

    /**
     * Nota privada del pedido vencido cuyo pago sigue vivo en Khipu y que
     * Khipu no deja borrar. Empieza con REVIEW_NOTE_PREFIX: el vencimiento
     * automático deja de tomarlo, en vez de reintentar el borrado en cada
     * pasada para siempre. El pedido no se cancela: su pago se puede pagar.
     *
     * @param string $paymentId
     *
     * @return string
     */
    public static function livePaymentNote($paymentId)
    {
        return self::REVIEW_NOTE_PREFIX . 'el pedido venció, pero Khipu no permitió borrar el pago ' . $paymentId
            . ', que sigue vigente. No se cancela, para no dejar un pago que se puede pagar contra un pedido'
            . ' cancelado. El vencimiento automático ya no lo revisa: revísalo a mano.';
    }

    /**
     * A dónde va el comprador que volvió de Khipu con return=cancel.
     *
     * @param array $outcomes resultados de KhipuPayment::cancelOpenOrderOutcome()
     *                        de los pedidos que estaban en espera
     * @param bool  $paid     si algún pedido de la referencia ya está pagado
     *
     * @return string RETURN_CONFIRMATION hay un pedido pagado (en la tienda, o
     *                                    su pago figura pagado en Khipu): no
     *                                    hay nada que cancelar ni que rehacer
     *                RETURN_HOME         algún pedido sigue en espera: rehacer
     *                                    el carro dejaría comprar dos veces
     *                RETURN_CHECKOUT     nada quedó en espera
     */
    public static function cancelReturnTarget(array $outcomes, $paid)
    {
        if ($paid || in_array(self::KEEP_PAID, $outcomes, true)) {
            return self::RETURN_CONFIRMATION;
        }

        foreach ($outcomes as $outcome) {
            if (self::ORDER_CANCELED !== $outcome) {
                return self::RETURN_HOME;
            }
        }

        return self::RETURN_CHECKOUT;
    }

    /**
     * Si el vencimiento automático deja el resto del lote.
     *
     * Un pedido solo que no se puede resolver se salta: antes cortaba el lote,
     * y como el lote va del más antiguo al más nuevo, ese pedido quedaba
     * primero en cada pasada y nadie detrás llegaba a vencer. Varios seguidos
     * son otra cosa (Khipu caído, API key inválida): el resto daría lo mismo,
     * con una o dos llamadas por pedido, y cada llamada sin respuesta le
     * cuesta hasta 15 segundos al comprador que está cargando el checkout.
     *
     * @param int $unknownInARow pedidos seguidos con KEEP_UNKNOWN, contando el actual
     *
     * @return bool
     */
    public static function sweepStops($unknownInARow)
    {
        return (int) $unknownInARow >= self::SWEEP_UNKNOWN_LIMIT;
    }

    /**
     * Si el vencimiento automático está en pausa.
     *
     * @param mixed $pausedUntil marca de tiempo guardada (o false / null / '')
     * @param int   $now
     *
     * @return bool
     */
    public static function sweepPaused($pausedUntil, $now)
    {
        return (int) $pausedUntil > (int) $now;
    }

    /**
     * Id del pago que KWS necesita para abrir el modal.
     *
     * @return string|null null si la respuesta no trae uno utilizable
     */
    public static function paymentIdFrom(array $data)
    {
        return (isset($data['payment_id']) && is_string($data['payment_id']) && '' !== $data['payment_id'])
            ? $data['payment_id']
            : null;
    }

    /**
     * Nota privada del pedido donde queda el id del pago de Khipu. El pedido
     * no lo guarda hasta que llega la notificación, y sin él no hay cómo
     * borrar el pago al cancelar el pedido.
     *
     * @param string $paymentId
     *
     * @return string
     */
    public static function paymentIdNote($paymentId)
    {
        return 'Khipu payment_id: ' . $paymentId;
    }

    /**
     * @param mixed $note
     *
     * @return string|null el id, o null si el texto no es una nota del módulo
     */
    public static function paymentIdFromNote($note)
    {
        if (is_string($note) && preg_match('/^Khipu payment_id: ([A-Za-z0-9_-]{1,64})$/', trim($note), $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Nombre del candado que serializa la creación del pedido de un carro.
     *
     * @param string $dbName
     * @param string $dbPrefix
     * @param int    $idCart
     *
     * @return string a lo más 64 caracteres (límite de GET_LOCK)
     */
    public static function cartLockName($dbName, $dbPrefix, $idCart)
    {
        return 'khipu_cart_' . substr(md5((string) $dbName . '|' . (string) $dbPrefix), 0, 12) . '_' . (int) $idCart;
    }

    /**
     * Nombre del candado que serializa lo que cambia el estado de un pedido
     * (la notificación y las cancelaciones). Es uno solo para que se esperen.
     *
     * @param string $dbName
     * @param string $dbPrefix
     * @param int    $idOrder
     *
     * @return string
     */
    public static function orderLockName($dbName, $dbPrefix, $idOrder)
    {
        return 'khipu_notify_' . md5($dbName . $dbPrefix) . '_' . (int) $idOrder;
    }

    /**
     * Minutos de espera de un pedido sin pagar. Un valor ausente, cero o
     * negativo no puede ser un plazo: con 0 vencía todo pedido al instante.
     *
     * @param mixed $configured
     *
     * @return int
     */
    public static function waitingMinutes($configured)
    {
        $minutes = (int) $configured;

        return $minutes > 0 ? $minutes : 360;
    }

    /**
     * Qué hacer con una notificación ya firmada, según lo que dice Khipu del
     * pago (GET /payments/{id}). La firma prueba que el aviso es de Khipu, no
     * que el pago esté hecho: Khipu documenta avisos de «cobro generado» y
     * «pago en error» con el mismo objeto, y cada uno marcaría el pedido como
     * pagado sin dinero.
     *
     * @param array|null $payment            lo que devolvió KhipuApi::getPayment()
     * @param string     $orderReference
     *
     * @return string 'paid'   marcar pagado
     *                'ignore' el pago existe y aún no está hecho: no hay nada que
     *                         hacer (llegará otro aviso cuando se pague)
     *                'retry'  no se pudo confirmar: responder 500 para que Khipu reintente
     *                'reject' el pago no es el de este pedido
     */
    public static function notificationVerdict($payment, $orderReference)
    {
        if (!is_array($payment)) {
            return 'retry';
        }

        if (!isset($payment['transaction_id']) || !is_string($payment['transaction_id'])
            || '' === $orderReference || $payment['transaction_id'] !== $orderReference) {
            return 'reject';
        }

        $status = isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';

        if ('done' === $status) {
            return 'paid';
        }

        return 'pending' === $status ? 'ignore' : 'retry';
    }

    /**
     * Si la notificación es del pago guardado en el pedido. Un pedido sin pago
     * guardado (creado antes de que el módulo lo guardara) no tiene con qué
     * compararse: sigue el camino de siempre.
     *
     * @param string      $notifiedPaymentId el payment_id de la notificación
     * @param string|null $storedPaymentId   el de la nota del pedido
     *
     * @return bool
     */
    public static function isStoredPayment($notifiedPaymentId, $storedPaymentId)
    {
        return null === $storedPaymentId || (string) $notifiedPaymentId === (string) $storedPaymentId;
    }

    /**
     * Qué hacer con la notificación firmada de un pago que NO es el guardado
     * en el pedido. Antes bastaba con que su referencia fuera la del pedido.
     *
     * Se acepta solo si Khipu, consultado con las credenciales de la tienda,
     * responde 2xx (el pago es de esta cuenta), el pago está `done`, su
     * referencia es este pedido y monto y moneda son los del pedido. Sin
     * respuesta o con cualquier otro código que no sea 2xx ni 400 (403, 404,
     * 429, 3xx, 5xx) no se puede confirmar ni descartar: se pide reintento,
     * sin tocar el pedido. El 400 y un 2xx que no calza se rechazan.
     *
     * @param int         $status         código HTTP de lookupPayment(); 0 sin respuesta
     * @param mixed       $payment        cuerpo de la respuesta
     * @param string      $orderReference
     * @param float       $orderTotal     total del pedido, ya redondeado
     * @param string      $orderCurrency  código ISO de la moneda del pedido
     * @param int         $precision      decimales, ver KhipuApi::amountPrecision()
     *
     * @return string 'paid' | 'retry' | 'reject'
     */
    public static function otherPaymentVerdict($status, $payment, $orderReference, $orderTotal, $orderCurrency, $precision)
    {
        $status = (int) $status;

        // Solo el 400 dice algo del pago (no existe o es de otra cuenta).
        // 403, 404, 429, 3xx, 5xx o sin respuesta no dicen nada: reintento.
        if (400 === $status) {
            return 'reject';
        }

        if ($status < 200 || $status >= 300) {
            return 'retry';
        }

        if (!is_array($payment)) {
            return 'reject';
        }

        if (!isset($payment['transaction_id']) || !is_string($payment['transaction_id'])
            || '' === (string) $orderReference || $payment['transaction_id'] !== (string) $orderReference) {
            return 'reject';
        }

        if (!isset($payment['status']) || 'done' !== $payment['status']) {
            return 'reject';
        }

        return self::paymentMatchesOrder($payment, $orderTotal, $orderCurrency, $precision) ? 'paid' : 'reject';
    }

    /**
     * Si el pago que informa Khipu (GET /payments/{id}) trae la moneda y el
     * monto del pedido. Se pide antes de marcar cualquier pedido como pagado.
     *
     * @param mixed  $payment       cuerpo de la respuesta
     * @param float  $orderTotal
     * @param string $orderCurrency código ISO de la moneda del pedido
     * @param int    $precision     decimales, ver KhipuApi::amountPrecision()
     *
     * @return bool
     */
    public static function paymentMatchesOrder($payment, $orderTotal, $orderCurrency, $precision)
    {
        if (!is_array($payment)) {
            return false;
        }

        if (!isset($payment['currency']) || !is_string($payment['currency'])
            || '' === trim((string) $orderCurrency)
            || strtoupper(trim($payment['currency'])) !== strtoupper(trim((string) $orderCurrency))) {
            return false;
        }

        return isset($payment['amount']) && is_numeric($payment['amount'])
            && round((float) $payment['amount'], (int) $precision) == round((float) $orderTotal, (int) $precision);
    }

    /**
     * Nota privada del pedido cuando el pago confirmado no trae su monto o su
     * moneda. Solo datos del pago y del pedido.
     *
     * @return string
     */
    public static function paymentMismatchNote($paymentId, $payment, $orderTotal, $orderCurrency, $precision)
    {
        $amount = (is_array($payment) && isset($payment['amount']) && is_numeric($payment['amount']))
            ? number_format((float) $payment['amount'], (int) $precision, '.', '') : '(sin monto)';
        $currency = (is_array($payment) && isset($payment['currency']) && is_string($payment['currency'])
            && preg_match('/^[A-Za-z]{3}$/', trim($payment['currency'])))
            ? strtoupper(trim($payment['currency'])) : '(sin moneda)';
        $id = preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $paymentId) ? (string) $paymentId : '(id no válido)';

        return 'Khipu: el pago ' . $id . ' figura pagado en Khipu por ' . $amount . ' ' . $currency
            . ', y el pedido es por ' . number_format((float) $orderTotal, (int) $precision, '.', '') . ' '
            . strtoupper(trim((string) $orderCurrency)) . '. El pedido no se marcó como pagado; hay que revisarlo a mano.';
    }

    /**
     * Nota privada del pedido que se pagó con un pago de Khipu distinto del
     * último guardado.
     *
     * @param string      $paymentId       el que se pagó
     * @param string|null $storedPaymentId el guardado en el pedido
     * @param bool        $wasPaid         si el pedido ya estaba pagado antes de esta notificación
     *
     * @return string
     */
    public static function paidWithOtherPaymentNote($paymentId, $storedPaymentId, $wasPaid = false)
    {
        $checked = ' Khipu confirmó que ese cobro es de esta cuenta, está pagado y tiene la referencia, el monto y'
            . ' la moneda del pedido.';

        if ($wasPaid) {
            return 'Khipu: el pedido ya estaba pagado y llegó otro pago de Khipu (' . $paymentId . ') distinto del'
                . ' guardado (' . $storedPaymentId . '). Se registró aparte.' . $checked
                . ' Revisa si el comprador pagó dos veces.';
        }

        return 'Khipu: el pedido se pagó con un cobro anterior de Khipu (' . $paymentId . '), no con el último'
            . ' guardado (' . $storedPaymentId . ').' . $checked;
    }

    /**
     * Nota privada del pedido cancelado que después recibe un pago confirmado.
     * El pedido no cambia de estado, no se factura y el stock no se toca: lo
     * resuelve el comercio.
     *
     * @param string    $paymentId
     * @param float|int $amount    el monto que Khipu confirmó
     * @param string    $currency  código ISO
     * @param int       $precision decimales, ver KhipuApi::amountPrecision()
     *
     * @return string
     */
    public static function canceledOrderPaidNote($paymentId, $amount, $currency, $precision)
    {
        return 'Khipu informó que el cobro ' . $paymentId . ' se pagó ('
            . number_format((float) $amount, (int) $precision, '.', '') . ' ' . $currency
            . '), pero este pedido ya estaba cancelado. No se facturó, no cambió de estado y el stock no se tocó.'
            . ' Revisa el caso: entrega lo pagado con un pedido nuevo o devuelve el dinero al comprador.';
    }

    /** Plantilla del correo del pago a un pedido cancelado, en mails/<iso>/ del módulo. */
    const CANCELED_ORDER_PAID_MAIL = 'khipu_paid_canceled';

    /**
     * Correo al comercio cuando llega un pago confirmado a un pedido ya
     * cancelado (lo manda la notificación una sola vez, con la nota). Va al
     * email de la tienda: sin datos del comprador.
     *
     * Las variables van escapadas para HTML: Mail::Send las pega tal cual en
     * la .html y en la .txt (PrestaShop 8, Swift DecoratorPlugin). En la .txt
     * un carácter especial se vería escapado, pero la referencia, el id del
     * cobro y el monto no los traen.
     *
     * @param string $orderReference
     * @param string $paymentId
     * @param mixed  $amount
     * @param string $currency
     * @param int    $precision
     * @param string $langIso  idioma del correo (el de la tienda): 'es…' en español, otro en inglés
     *
     * @return array array('template' => string, 'subject' => string, 'vars' => array)
     */
    public static function canceledOrderPaidMail($orderReference, $paymentId, $amount, $currency, $precision, $langIso)
    {
        $reference = (string) $orderReference;
        $spanish = KhipuAlertRules::isSpanishIso($langIso);
        $subject = $spanish
            ? 'Khipu: el pedido ' . $reference . ' estaba cancelado y recibió un pago'
            : 'Khipu: order ' . $reference . ' was canceled and received a payment';

        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };

        return array(
            'template' => self::CANCELED_ORDER_PAID_MAIL,
            'subject' => $subject,
            'vars' => array(
                '{order_reference}' => $escape($reference),
                '{payment_id}' => $escape($paymentId),
                '{amount}' => $escape(number_format((float) $amount, (int) $precision, '.', '') . ' ' . $currency),
            ),
        );
    }

    /**
     * Qué hacer con el último cobro guardado del pedido después de aceptar el
     * pago de otro cobro (G4): se borra para que no se pague dos veces, con la
     * regla de siempre. Lo decide lo que respondió GET /payments/{id}.
     *
     * @param int    $status         código HTTP de lookupPayment(); 0 sin respuesta
     * @param mixed  $payment        cuerpo de la respuesta
     * @param string $orderReference
     *
     * @return string 'delete'    pendiente y de este pedido: borrarlo
     *                'gone'      ya borrado, no existe o no es de esta cuenta: nada que hacer
     *                'paid'      figura pagado: no se toca
     *                'verifying' Khipu lo está verificando: no se toca
     *                'unknown'   no se pudo saber: no se toca
     */
    public static function storedPaymentAfterOther($status, $payment, $orderReference)
    {
        $lookup = self::paymentLookup($status, $payment);

        if (self::LOOKUP_GONE === $lookup || self::LOOKUP_FOREIGN === $lookup) {
            return 'gone';
        }

        if (self::LOOKUP_FOUND !== $lookup) {
            return 'unknown';
        }

        $state = isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';

        if ('done' === $state) {
            return 'paid';
        }

        if ('verifying' === $state) {
            return 'verifying';
        }

        if ('pending' === $state && isset($payment['transaction_id']) && is_string($payment['transaction_id'])
            && '' !== (string) $orderReference && $payment['transaction_id'] === (string) $orderReference) {
            return 'delete';
        }

        return 'unknown';
    }

    /**
     * Nota privada cuando el último cobro guardado no se pudo borrar tras
     * aceptar el pago de otro cobro.
     *
     * @param string $storedPaymentId
     * @param string $outcome 'paid', 'verifying', 'unknown' o 'delete_failed'
     * @param int    $status  código HTTP de la última llamada a Khipu
     *
     * @return string
     */
    public static function storedPaymentNotDeletedNote($storedPaymentId, $outcome, $status)
    {
        $why = array(
            'paid' => 'figura pagado en Khipu',
            'verifying' => 'Khipu lo está verificando',
            'unknown' => 'Khipu no respondió algo que permita saber su estado',
            'delete_failed' => 'Khipu no permitió borrarlo',
        );
        $reason = isset($why[$outcome]) ? $why[$outcome] : $why['unknown'];

        return 'Khipu: el pedido se pagó con otro cobro y el último cobro guardado (' . $storedPaymentId
            . ') no se borró: ' . $reason . ' (HTTP ' . (int) $status . '). Revísalo en tu cuenta Khipu: si también'
            . ' se paga, el comprador habrá pagado dos veces.';
    }

    /**
     * Si un pago pendiente ya venció según su `expires_date`, comparado con la
     * hora del servidor. Khipu sigue respondiendo `pending` para un pago
     * vencido, y Khipu Web lo abre sin ningún banco para elegir.
     *
     * Un `expires_date` ausente o ilegible no cuenta como vencido: solo se
     * acepta una fecha ISO 8601 completa con zona horaria (la que entrega
     * Khipu, p. ej. 2026-12-01T21:49:00.000Z) y con fecha y hora válidas.
     *
     * @param mixed $payment respuesta de GET /v3/payments/{id}
     * @param int   $now     time() del servidor
     *
     * @return bool
     */
    public static function isExpiredPending($payment, $now)
    {
        if (!is_array($payment) || !isset($payment['status']) || 'pending' !== $payment['status']) {
            return false;
        }

        $expires = self::parseKhipuDate(isset($payment['expires_date']) ? $payment['expires_date'] : null);

        return null !== $expires && $expires <= (int) $now;
    }

    /**
     * @param mixed $value
     *
     * @return int|null timestamp, o null si no es una fecha ISO 8601 válida con zona
     */
    public static function parseKhipuDate($value)
    {
        if (!is_string($value) || !preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})$/',
            $value,
            $m
        )) {
            return null;
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }

        $zone = 'Z' === $m[8] ? '+00:00' : $m[8];
        if (!preg_match('/^[+-](\d{2}):?(\d{2})$/', $zone, $z) || (int) $z[1] > 23 || (int) $z[2] > 59) {
            return null;
        }

        try {
            $date = new DateTimeImmutable($m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5] . ':' . $m[6] . $zone);
        } catch (Exception $e) {
            return null;
        }

        return $date->getTimestamp();
    }

    /**
     * Nota privada del pedido cancelado al retomarlo con el pago vencido.
     *
     * @param string $paymentId
     * @param string $expiresDate el expires_date que informó Khipu
     *
     * @return string
     */
    public static function expiredPaymentNote($paymentId, $expiresDate)
    {
        return 'Khipu: el pago ' . $paymentId . ' venció sin pagarse (expires_date ' . $expiresDate
            . '). Al volver el comprador a pagar se borró en Khipu y el pedido se canceló; el comprador volvió al'
            . ' checkout con su carro.';
    }

    /**
     * Si la URL del medio se puede usar de respaldo en el embebido.
     *
     * Termina en un href y en window.location: el escape de Smarty no impide
     * un `javascript:`, así que solo se acepta https con host.
     *
     * @param mixed $url
     *
     * @return bool
     */
    public static function isHttpsUrl($url)
    {
        if (!is_string($url) || '' === $url) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && isset($parts['scheme'], $parts['host'])
            && 'https' === strtolower($parts['scheme'])
            && '' !== $parts['host'];
    }

    /**
     * Si se puede borrar el pago en Khipu y cancelar el pedido.
     *
     * El payment_id llega desde el navegador, así que no basta con que el
     * pedido sea del visitante: el pago tiene que ser de ESE pedido, o con la
     * referencia propia se podría borrar el pago de otro comprador. Y si Khipu
     * ya lo está verificando o lo dio por pagado, no se toca: lo decide la
     * notificación.
     *
     * @param string     $orderReference referencia del pedido de PrestaShop
     * @param bool       $orderIsOpen    si el pedido sigue en espera de pago
     * @param array|null $payment        respuesta de GET /v3/payments/{id}
     *
     * @return bool
     */
    public static function canCancel($orderReference, $orderIsOpen, $payment)
    {
        if (!$orderIsOpen || !is_string($orderReference) || '' === $orderReference || !is_array($payment)) {
            return false;
        }

        if (!isset($payment['transaction_id']) || !is_string($payment['transaction_id'])
            || $payment['transaction_id'] !== $orderReference) {
            return false;
        }

        // Sin estado en la respuesta se deja decidir al DELETE, que Khipu
        // rechaza para un pago ya pagado.
        return !isset($payment['status']) || 'pending' === $payment['status'];
    }

    /**
     * Si tras el DELETE el pago dejó de ser pagable.
     *
     * Solo un 2xx. Un 404 no cuenta: no dice nada del pago (Khipu responde 400
     * para uno que no existe). Cualquier otra cosa (rechazo, sin respuesta)
     * deja el pedido abierto: cancelarlo con el pago aún pagable
     * permitiría pagar un pedido cancelado. Si nadie paga, cancelExpiredOrders
     * lo cancela al vencer.
     *
     * @param int $status código HTTP de deletePayment(); 0 si no hubo respuesta
     *
     * @return bool
     */
    public static function deleteSucceeded($status)
    {
        $status = (int) $status;

        return $status >= 200 && $status < 300;
    }
}
