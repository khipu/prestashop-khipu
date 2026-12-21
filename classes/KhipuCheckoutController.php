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

require_once dirname(__FILE__) . '/KhipuCompat.php';
require_once dirname(__FILE__) . '/KhipuApi.php';
require_once dirname(__FILE__) . '/KhipuEmbeddedRules.php';
require_once dirname(__FILE__) . '/KhipuAlerts.php';

/**
 * Tronco común del checkout de Khipu.
 *
 * Todos los medios de pago hacen lo mismo: crean el pedido en espera de pago,
 * le piden a Khipu un pago de ese medio (limitado con `mandatory_payment_method`) y
 * mandan al pagador a pagarlo: dentro de la tienda, en el modal de Khipu Web,
 * si el modo es Embebido y el medio se abre en Khipu Web (transferencia
 * simplificada, LigoPay, NAVE); si no, redirigido a la URL propia del medio.
 * La transferencia normal siempre redirige, y su pago se crea sin limitar el
 * medio (ver KhipuMethods::mandatoryPaymentMethod()).
 * Lo único que declara cada controlador es su medio.
 */
abstract class KhipuCheckoutController extends ModuleFrontController
{
    /** Hora (epoch) desde la que la URL de cancelación de cada cobro lleva token. */
    const CANCEL_TOKEN_SINCE = 'KHIPU_CANCEL_TOKEN_SINCE';

    /** Segundos que un envío espera a que termine otro del mismo carro. */
    const CART_LOCK_TIMEOUT = 15;

    /**
     * Clave de la respuesta de Khipu con la URL del medio en el sitio de
     * Khipu: a ella se redirige, y en el embebido es el respaldo si Khipu Web
     * no carga.
     *
     * @return string
     */
    protected function getPaymentUrlKey()
    {
        return (string)KhipuMethods::urlKey($this->getMethodId());
    }

    /**
     * Id del medio en la API de Khipu (REGULAR_TRANSFER, SIMPLIFIED_TRANSFER,
     * LIGOPAY o NAVE). La URL del controlador es pública: con esto se comprueba que la
     * cuenta y el panel ofrezcan este medio antes de crear nada.
     *
     * @return string
     */
    abstract protected function getMethodId();

    /**
     * Si el pago se abre embebido en la tienda (modal de Khipu Web) en vez de
     * redirigir al pagador: el comercio dejó el modo en Embebido y el medio se
     * abre en Khipu Web (transferencia simplificada, LigoPay o NAVE). La
     * transferencia normal siempre redirige.
     *
     * Que la cuenta tenga el medio ya lo comprobó initContent() antes de crear
     * nada.
     *
     * @return bool
     */
    protected function usesEmbedded(): bool
    {
        return KhipuMethods::opensInKhipuWeb($this->getMethodId()) && $this->module->isEmbeddedFor($this->getMethodId());
    }

    /**
     * Si el pedido es del cliente con sesión abierta (también cuenta el de
     * invitado, que PrestaShop deja en la sesión al terminar la compra) y de
     * la tienda que se está visitando.
     *
     * Lo usan el retorno desde Khipu (validate), la cancelación y el embebido.
     *
     * @return bool
     */
    public static function belongsToVisitor(Order $order, Context $context)
    {
        $customer = $context->customer;

        return Validate::isLoadedObject($customer) && (int)$customer->id === (int)$order->id_customer
            && KhipuEmbeddedRules::isOrderOfShop($order->id_shop, $context->shop->id);
    }

    /**
     * Solo el controlador `resume` retoma un pedido ya creado en vez de crear
     * uno nuevo con el carro.
     */
    protected function resumesOrder(): bool
    {
        return false;
    }

    /**
     * Vuelve a abrir el modal de un pedido embebido que sigue esperando pago.
     *
     * Recargar (F5) o volver con «Atrás» llevaba a un checkout con el carro
     * vacío —el carro ya tiene pedido y el core lo descarta—, con el pedido
     * abierto y el pago vivo sin forma de retomarlo. La página del embebido
     * reemplaza su dirección por esta (history.replaceState), que se identifica
     * por el pedido y no por el carro.
     */
    private function resumeEmbedded()
    {
        $link = $this->context->link;
        $checkout = $link->getPageLink('order', true, null, 'step=1');
        $reference = Tools::getValue('reference');
        // Solo un texto: un arreglo se convertiría en un IN (...).
        $orders = (is_string($reference) && '' !== $reference) ? Order::getByReference($reference) : array();

        if (1 !== count($orders) || !self::belongsToVisitor($orders[0], $this->context)) {
            Tools::redirect($checkout);

            return;
        }

        $order = $orders[0];
        $canceled = (int)Configuration::get('PS_OS_CANCELED');

        if ((int)$order->current_state !== (int)Configuration::get('PS_OS_KHIPU_OPEN')) {
            // Ya pagado (o en otro estado): el retorno normal decide qué mostrar.
            // Cancelado: no hay nada que retomar.
            Tools::redirect($canceled === (int)$order->current_state
                ? $checkout
                : $link->getModuleLink($this->module->name, 'validate', array(
                    'return' => 'ok',
                    'reference' => $order->reference,
                    'cartId' => (int)$order->id_cart,
                ), true));

            return;
        }

        $paymentId = $this->module->rememberedPaymentId($order);
        $api = new KhipuApi(Configuration::get('KHIPU_API_KEY'));
        // Primero el código HTTP: el cuerpo de un error no es un pago.
        $found = (null !== $paymentId && $this->usesEmbedded())
            ? $api->lookupPayment($paymentId)
            : array('status' => 0, 'data' => array());
        $lookup = KhipuEmbeddedRules::paymentLookup($found['status'], $found['data']);
        $payment = (KhipuEmbeddedRules::LOOKUP_FOUND === $lookup) ? $found['data'] : null;
        $validate = $link->getModuleLink($this->module->name, 'validate', array(
            'return' => 'ok',
            'reference' => $order->reference,
            'cartId' => (int)$order->id_cart,
        ), true);

        // El pago ya no existe o no es de la cuenta configurada (el comercio
        // cambió de credenciales): acá no se puede pagar ni borrar. Se cancela
        // el pedido y el comprador vuelve al checkout con su carro, a pagar de
        // nuevo.
        if (KhipuEmbeddedRules::LOOKUP_GONE === $lookup || KhipuEmbeddedRules::LOOKUP_FOREIGN === $lookup) {
            if (!$this->module->cancelOrderOfUnseenPayment($order, $paymentId, $lookup, (int)$found['status'])) {
                // Otra petición lo cambió mientras tanto: decide el retorno normal.
                Tools::redirect($validate);

                return;
            }

            // No se le pisa a la sesión un carro propio con productos.
            $sessionCart = $this->context->cart;
            $sessionCartIsUsable = Validate::isLoadedObject($sessionCart)
                && $sessionCart->nbProducts() && !$sessionCart->orderExists();

            if (!$sessionCartIsUsable && !$this->module->restoreCartOf($order)) {
                $this->displayKhipuError(
                    'El pago de este pedido ya no está disponible y el pedido se canceló. No se pudo recuperar el carro, quizás porque algún producto ya no está disponible: vuelve a agregar los productos.'
                );

                return;
            }

            Tools::redirect($checkout);

            return;
        }

        // Ya está pagado en Khipu: el retorno normal muestra el pedido.
        if (KhipuEmbeddedRules::isPaidPaymentOf($order->reference, $payment)) {
            Tools::redirect($validate);

            return;
        }

        // Mismo criterio que la cancelación: el pago es de este pedido y sigue
        // pendiente.
        if (!KhipuEmbeddedRules::canCancel($order->reference, true, $payment)) {
            $this->displayKhipuError(
                'No se pudo retomar el pago de este pedido. Si ya pagaste, la confirmación llegará a tu correo; si no, vuelve a intentarlo desde el carro.',
                array(),
                $checkout
            );

            return;
        }

        // Vencido: Khipu lo sigue dando por `pending`, pero Khipu Web lo abre
        // sin ningún banco y el comprador quedaba atascado. Se borra en Khipu
        // (la regla de siempre: si ya se está pagando o no se sabe, no se
        // toca), se cancela el pedido y el comprador vuelve al checkout con su
        // carro, a pagar con un cobro nuevo.
        if (KhipuEmbeddedRules::isExpiredPending($payment, time())) {
            $this->restartExpiredPayment($order, $paymentId, $payment, $checkout, $validate);

            return;
        }

        // El respaldo es la URL del medio con que se creó el pago (el medio
        // viaja en la dirección de `resume`, ver displayEmbedded()).
        $urlKey = $this->getPaymentUrlKey();
        $fallback = isset($payment[$urlKey]) ? $payment[$urlKey] : '';
        $this->displayEmbedded(
            $order,
            $paymentId,
            KhipuEmbeddedRules::isHttpsUrl($fallback)
                ? $fallback
                : $link->getModuleLink($this->module->name, 'validate', array(
                    'return' => 'ok',
                    'reference' => $order->reference,
                    'cartId' => (int)$order->id_cart,
                ), true)
        );
    }

    /**
     * Retomar un pedido cuyo pago venció sin pagarse: borra el pago, cancela
     * el pedido, rehace el carro y vuelve al checkout con un aviso.
     *
     * @param string $paymentId el guardado en el pedido
     * @param array  $payment   lo que Khipu respondió de ese pago (pending y vencido)
     * @param string $checkout  dirección del checkout
     * @param string $validate  retorno normal del pedido
     */
    private function restartExpiredPayment(Order $order, $paymentId, array $payment, $checkout, $validate)
    {
        // cancelOpenOrderOutcome() borra el pago y, si Khipu no lo deja, lo
        // vuelve a consultar: pagado o en verificación queda como está.
        $outcome = $this->module->cancelOpenOrderOutcome($order);

        if (KhipuEmbeddedRules::ORDER_CANCELED !== $outcome) {
            // Se pagó mientras tanto, otra petición lo cambió, o figura pagado:
            // decide el retorno normal.
            if (KhipuEmbeddedRules::ORDER_NOT_OPEN === $outcome || KhipuEmbeddedRules::KEEP_PAID === $outcome) {
                Tools::redirect($validate);

                return;
            }

            $this->displayKhipuError(
                'No se pudo retomar el pago de este pedido. Si ya pagaste, la confirmación llegará a tu correo; si no, vuelve a intentarlo más tarde desde el carro.',
                array(),
                $checkout
            );

            return;
        }

        $this->module->addPrivateNote(
            $order,
            KhipuEmbeddedRules::expiredPaymentNote($paymentId, (string)$payment['expires_date'])
        );

        // No se le pisa a la sesión un carro propio con productos.
        $sessionCart = $this->context->cart;
        $sessionCartIsUsable = Validate::isLoadedObject($sessionCart)
            && $sessionCart->nbProducts() && !$sessionCart->orderExists();

        if (!$sessionCartIsUsable && !$this->module->restoreCartOf($order)) {
            $this->displayKhipuError(
                'El plazo para pagar este pedido con Khipu venció y el pedido se canceló. No se pudo recuperar el carro, quizás porque algún producto ya no está disponible: vuelve a agregar los productos.'
            );

            return;
        }

        $this->warning[] = 'El plazo para pagar tu pedido con Khipu venció y el pedido se canceló. Tu carro sigue aquí: vuelve a elegir un medio de pago para pagarlo.';
        $this->redirectWithNotifications($checkout);
    }

    public function initContent()
    {
        KhipuCompat::hideColumns($this);

        parent::initContent();

        if ($this->resumesOrder()) {
            $this->resumeEmbedded();

            return;
        }

        $cart = $this->context->cart;

        // Un medio que la cuenta no tiene o el comercio desmarcó no se paga por
        // la URL directa: se corta antes de crear el pedido, igual que si el
        // carro no se pudiera pagar.
        // Tampoco con la API key rechazada: el checkout ya no ofrece Khipu, y
        // crear el pedido solo para cancelarlo le mandaría correos al comprador.
        if (!Validate::isLoadedObject($cart)
            || KhipuAlerts::isApiKeyRejected()
            || !in_array($this->getMethodId(), $this->module->getVisibleMethodIds(), true)
            || !$this->canPayCart($cart)) {
            Tools::redirect($this->context->link->getPageLink('order', true, null, 'step=1'));

            return;
        }

        // Tampoco uno que no sirve para el monto del carro (en soles: LigoPay
        // sobre su tope, transferencia normal bajo el corte; ver KhipuMethods).
        // LigoPay quedaría sin cómo pagarse y la transferencia normal abriría
        // LigoPay en Khipu. El comprador ve por qué y vuelve a elegir.
        if (!in_array($this->getMethodId(), $this->module->getCheckoutMethodIds($cart), true)) {
            $message = KhipuMethods::amountOutOfRangeMessage($this->getMethodId());
            if (null === $message) {
                Tools::redirect($this->context->link->getPageLink('order', true, null, 'step=1'));

                return;
            }
            $this->displayKhipuError($message, array(), $this->context->link->getPageLink('order', true));

            return;
        }

        // hookPaymentOptions() ya no ofrece Khipu para estos carros; esto cubre
        // a quien llegue a la URL igual. Se corta antes de crear nada: con
        // varios pedidos, el monto de uno solo le cobraría al comprador una
        // parte del carro, y la notificación no reconciliaría ninguno.
        if ($this->module->cartSplitsIntoSeveralOrders($cart)) {
            $this->displayKhipuError(
                'Khipu no puede cobrar este carro porque se divide en varios pedidos. Elige otro medio de pago o separa la compra.',
                array(),
                $this->context->link->getPageLink('order', true)
            );

            return;
        }

        // Dos envíos simultáneos del mismo carro (doble clic mientras Khipu
        // responde) no crean dos pedidos: el segundo espera al primero y, al
        // ver que el carro ya tiene pedido, vuelve al checkout.
        $db = Db::getInstance();
        $cartLock = KhipuEmbeddedRules::cartLockName(_DB_NAME_, _DB_PREFIX_, (int)$cart->id);
        $locked = 1 === (int)$db->getValue('SELECT GET_LOCK(\'' . pSQL($cartLock) . '\', ' . self::CART_LOCK_TIMEOUT . ')', false);

        if (!$locked || $cart->orderExists()) {
            if ($locked) {
                $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($cartLock) . '\')', false);
            }
            Tools::redirect($this->context->link->getPageLink('order', true, null, 'step=1'));

            return;
        }

        try {
            $this->module->validateOrder(
                (int)$cart->id,
                (int)Configuration::get('PS_OS_KHIPU_OPEN'),
                (float)$cart->getOrderTotal(),
                $this->module->displayName,
                null,
                array(),
                null,
                false,
                $cart->secure_key
            );
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($cartLock) . '\')', false);
        }

        $order = new Order((int)$this->module->currentOrder);

        // Sin pedido no hay `transaction_id`, y un pago creado con una
        // referencia vacía no lo puede reconciliar nunca la notificación: el
        // pagador pagaría y el pedido no existiría para recibirlo.
        if (!Validate::isLoadedObject($order)) {
            PrestaShopLogger::addLog(
                'Khipu: no se pudo obtener el pedido del carro ' . (int)$cart->id . ' para crear el pago.',
                3, null, 'Cart', (int)$cart->id, true
            );

            $this->displayKhipuError('No se pudo crear el pedido para este carro.');

            return;
        }

        $api = new KhipuApi(Configuration::get('KHIPU_API_KEY'));
        $response = $api->createPayment($this->buildPayload($cart, $order));
        $urlKey = $this->getPaymentUrlKey();

        $redirectUrl = $response['ok'] && is_array($response['data'])
            ? KhipuApi::selectRedirectUrl(
                $response['data'],
                $urlKey
            )
            : null;

        // La URL del medio va a un href y a window.location en el embebido, y
        // a una redirección en el otro modo: si no es https no se usa, y se
        // sigue el camino de error de siempre.
        if ($redirectUrl && !KhipuEmbeddedRules::isHttpsUrl($redirectUrl)) {
            $redirectUrl = null;
        }

        // Se guarda antes de cualquier otra cosa: es lo que permite borrar el
        // pago si el pedido se cancela. Una respuesta sin éxito no trae pago.
        if ($response['ok']) {
            $this->module->rememberPaymentId($order, KhipuEmbeddedRules::paymentIdFrom($response['data']));
        }

        if ($redirectUrl) {
            $paymentId = KhipuEmbeddedRules::paymentIdFrom($response['data']);

            // Sin payment_id KWS no puede abrir el pago, pero la URL del medio
            // sí sirve: se redirige como siempre.
            if ($this->usesEmbedded() && null !== $paymentId) {
                $this->displayEmbedded($order, $paymentId, $redirectUrl);

                return;
            }

            Tools::redirect($redirectUrl);

            return;
        }

        // El pedido ya existe y el carro ya se consumió: si se deja abierto, el
        // stock queda reservado hasta que cancelExpiredOrders lo libere y el
        // comprador vuelve a un carro vacío, sin forma de reintentar. Se cancela
        // y el carro se rehace acá mismo, igual que cuando cancela en Khipu: el
        // botón solo lleva de vuelta al checkout. (El submitReorder del core no
        // sirve: no atiende a invitados.)
        //
        // Si Khipu llegó a crear el pago pero no devolvió la URL del medio, se
        // borra: pagable y sin pedido abierto, pasaba a «Pago aceptado» un
        // pedido cancelado.
        $this->module->cancelOpenOrder($order);
        $this->logApiFailure($order, $response, $urlKey);

        $message = $response['ok'] ? 'Respuesta no válida de la API de Khipu.' : 'No se pudo procesar el pago con Khipu.';
        $errors = $response['ok'] ? $this->errorItems($response) : array();

        // Si el carro no se pudo rehacer (un producto que se agotó o se
        // desactivó mientras tanto), «Volver a intentar» llevaba a un checkout
        // vacío. Se dice qué pasó y no se ofrece el botón.
        if (!$this->module->restoreCartOf($order)) {
            $this->displayKhipuError(
                $message . ' Tampoco se pudo recuperar el carro, quizás porque algún producto ya no está disponible: vuelve a agregar los productos.',
                $errors
            );

            return;
        }

        $this->displayKhipuError($message, $errors, $this->context->link->getPageLink('order', true));
    }

    /**
     * Página del módulo que abre Khipu Web (KWS) en un modal dentro de la
     * tienda. El pedido y el pago ya están creados; khipu-embedded.js lee los
     * data-* del ancla y decide a dónde va el comprador según el resultado.
     *
     * @param string $paymentId
     * @param string $fallbackUrl URL del medio, por si KWS no carga
     */
    private function displayEmbedded(Order $order, $paymentId, $fallbackUrl)
    {
        $link = $this->context->link;

        $this->registerJavascript(
            'modules-khipupayment-embedded',
            'modules/' . $this->module->name . '/views/js/khipu-embedded.js',
            array('position' => 'bottom', 'priority' => 200, 'version' => KhipuVersion::PLUGIN)
        );

        $this->context->smarty->assign(array(
            'payment_id' => $paymentId,
            // La misma URL de retorno que se le dio a Khipu al crear el pago.
            'return_url' => $link->getModuleLink($this->module->name, 'validate', array(
                'return' => 'ok',
                'reference' => $order->reference,
                'cartId' => (int)$order->id_cart,
            )),
            // Lleva el medio: al retomar, el respaldo es la URL de ese medio.
            'resume_url' => $link->getModuleLink($this->module->name, 'resume', array(
                'reference' => $order->reference,
                'method' => $this->getMethodId(),
            ), true),
            'fallback_url' => $fallbackUrl,
            'cancel_url' => $link->getModuleLink($this->module->name, 'embedded', array(), true),
            'reference' => $order->reference,
            // No se llama `token`: pisaría el `token` global de PrestaShop.
            'khipu_token' => Tools::getToken(false),
            'kws_url' => 'https://js.khipu.com/v1/kws.js',
        ));
        $this->setTemplate('module:khipupayment/views/templates/front/embedded.tpl');
    }

    /**
     * Los mismos resguardos que los controladores de pago del core.
     *
     * Sin ellos, cualquiera que llegara a la URL creaba un pedido, y volver a
     * abrirla con el pedido ya hecho terminaba en el die() de validateOrder: una
     * página en blanco con un mensaje en inglés.
     *
     * @return bool
     */
    private function canPayCart(Cart $cart)
    {
        if (!$this->module->active || !Validate::isLoadedObject($cart) || $cart->orderExists()) {
            return false;
        }

        if (!$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice || !$cart->nbProducts()) {
            return false;
        }

        if (!Validate::isLoadedObject(new Customer((int)$cart->id_customer))) {
            return false;
        }

        // Respeta las restricciones de «Preferencias de pago» del back office.
        // Module::getPaymentModules() cubre país y grupo de clientes...
        $authorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == $this->module->name) {
                $authorized = true;
                break;
            }
        }

        // ...pero no la moneda: esa la filtra el hook, y por la URL directa se
        // podía pagar en una moneda que el comercio desmarcó para Khipu. Es la
        // misma comprobación que checkCurrency() de ps_wirepayment.
        return $authorized && $this->moduleAcceptsCurrency((int)$cart->id_currency);
    }

    /**
     * Si la moneda está marcada para el módulo en «Preferencias de pago».
     *
     * @param int $idCurrency
     *
     * @return bool
     */
    private function moduleAcceptsCurrency($idCurrency)
    {
        $currencies = $this->module->getCurrency($idCurrency);

        if (!is_array($currencies)) {
            return false;
        }

        foreach ($currencies as $currency) {
            if ((int)$currency['id_currency'] === (int)$idCurrency) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deja en el log el motivo que dio Khipu al rechazar el pago.
     *
     * Al pagador se le sigue mostrando un texto genérico: los errores de
     * validación hablan de la configuración de la tienda —el notify_url, la
     * cuenta de cobro— y no son asunto suyo. Pero el comercio necesita el
     * detalle para poder arreglarlo. Sin esto, de un rechazo perfectamente
     * explicado por Khipu no queda más rastro que «No se pudo procesar el pago».
     *
     * @param string $urlKey
     */
    private function logApiFailure(Order $order, array $response, $urlKey)
    {
        $detail = array();

        // Timeout, DNS, TLS: sin esto el log decía solo «HTTP 0».
        if ('' !== $response['error']) {
            $detail[] = $response['error'];
        }

        foreach ($this->errorItems($response) as $error) {
            $detail[] = ('' !== $error['field'] ? $error['field'] . ': ' : '') . $error['message'];
        }

        if (!$detail && isset($response['data']['message']) && is_scalar($response['data']['message'])) {
            $detail[] = (string)$response['data']['message'];
        }

        $what = $response['ok']
            ? 'la respuesta al crear el pago del pedido ' . $order->reference . ' no trae ' . $urlKey
            : 'no se pudo crear el pago del pedido ' . $order->reference;

        PrestaShopLogger::addLog(
            'Khipu: ' . $what
                . ' (HTTP ' . (int)$response['status'] . ')'
                . ($detail ? ': ' . implode(' | ', $detail) : '')
                . '. El pedido quedó cancelado.',
            3, null, 'Order', (int)$order->id, true
        );
    }

    /**
     * Errores de validación de la respuesta, como lista de
     * array('field', 'message').
     *
     * `errors` viene de afuera: si un intermediario lo manda como texto u
     * objeto, pasarlo tal cual al parámetro tipado de displayKhipuError() era un
     * TypeError, un 500 en vez de la página de error.
     *
     * @return array
     */
    private function errorItems(array $response)
    {
        $items = array();
        $errors = isset($response['data']['errors']) ? $response['data']['errors'] : array();

        foreach ((array)$errors as $error) {
            if (!is_array($error) || !isset($error['message']) || !is_scalar($error['message'])) {
                continue;
            }
            $items[] = array(
                'field' => (isset($error['field']) && is_scalar($error['field'])) ? (string)$error['field'] : '',
                'message' => (string)$error['message'],
            );
        }

        return $items;
    }

    /**
     * Cuerpo del POST /v3/payments.
     *
     * @return array
     */
    private function buildPayload(Cart $cart, Order $order)
    {
        $link = $this->context->link;
        // Desde cuándo los cobros llevan el token de cancelación. Lo fija la
        // instalación o la actualización; si faltara, se fija con el primer
        // cobro, a la hora de su pedido: ese pedido ya lleva token.
        if ((int)Configuration::getGlobalValue(self::CANCEL_TOKEN_SINCE) <= 0) {
            Configuration::updateGlobalValue(
                self::CANCEL_TOKEN_SINCE,
                KhipuEmbeddedRules::cancelTokenSince(time(), $order->date_add)
            );
        }
        $isoCode = Currency::getCurrencyInstance((int)$order->id_currency)->iso_code;

        $payload = array(
            // `subject` y `body` van recortados al máximo de la API: un carro
            // con muchas líneas no puede dejar el pago sin crear.
            'subject' => KhipuApi::limitText(Configuration::get('PS_SHOP_NAME') . ' Carro #' . $cart->id, KhipuApi::SUBJECT_MAX),
            'currency' => $isoCode,
            // Exactamente el número con que KhipuPostBack compara al recibir la
            // notificación: el total del pedido, con la misma precisión. Es el
            // total del carro entero porque initContent() no deja pasar carros
            // que se dividen en varios pedidos.
            'amount' => Tools::ps_round((float)$order->total_paid_tax_incl, KhipuApi::amountPrecision($isoCode)),
            // La referencia del pedido es la llave con la que la notificación
            // de Khipu vuelve a encontrarlo.
            'transaction_id' => $order->reference,
            'custom' => (string)$order->id,
            'return_url' => $link->getModuleLink($this->module->name, 'validate', array(
                'return' => 'ok',
                'reference' => $order->reference,
                'cartId' => $cart->id,
            )),
            'cancel_url' => $link->getModuleLink($this->module->name, 'validate', array(
                'return' => 'cancel',
                'reference' => $order->reference,
                'cancel_token' => KhipuEmbeddedRules::cancelToken(_COOKIE_KEY_, (string)$order->reference),
            )),
            'notify_url' => $this->notifyUrl(),
            'body' => KhipuApi::limitText($this->getCartProductDetails($cart), KhipuApi::BODY_MAX),
            'payer_email' => $this->context->customer->email,
            'notify_api_version' => '3.0',
        );

        // El pago se limita al medio de la fila que eligió el comprador, en
        // Embebido y en Redirección: Khipu Web va directo a los bancos o al QR
        // sin ofrecer otro medio. Va uno solo; la API no acepta combinaciones.
        // Qué medios lo mandan se decide solo en mandatoryPaymentMethod(): la
        // transferencia normal no.
        $mandatory = KhipuMethods::mandatoryPaymentMethod($this->getMethodId());
        if (null !== $mandatory) {
            $payload['mandatory_payment_method'] = $mandatory;
        }

        return $payload;
    }

    /**
     * Detalle de productos que Khipu muestra al pagador.
     *
     * @return string
     */
    private function getCartProductDetails(Cart $cart)
    {
        $detail = '';

        foreach ($cart->getProducts() as $product) {
            $detail .= $product['cart_quantity'] . ' x ' . $product['name'] . "\n";
        }

        return $detail;
    }

    /**
     * @param string $message
     * @param array  $errors   lista de array('field', 'message'), ver errorItems()
     * @param string $retryUrl a dónde mandar al pagador para rehacer el carro
     */
    private function displayKhipuError($message, array $errors = array(), $retryUrl = '')
    {
        $error = array(
            'status' => 'Error',
            'message' => $message,
        );

        if ($errors) {
            $error['errors'] = $errors;
        }

        if ('' !== $retryUrl) {
            $error['retry_url'] = $retryUrl;
        }

        $this->context->smarty->assign('error', $error);
        $this->setTemplate('module:khipupayment/views/templates/front/khipu_error.tpl');
    }

    /**
     * URL a la que Khipu notifica el pago.
     *
     * Hasta PrestaShop 8 es el validate.php del módulo. PrestaShop 9 no sirve
     * los .php sueltos de la carpeta de módulos, así que ahí la notificación
     * entra por el controlador `notify`.
     *
     * @return string
     */
    protected function notifyUrl()
    {
        if (KhipuCompat::notifiesThroughController(_PS_VERSION_)) {
            return $this->context->link->getModuleLink($this->module->name, 'notify', array(), true);
        }

        return Tools::getShopDomainSsl(true, true) . __PS_BASE_URI__
            . 'modules/' . $this->module->name . '/validate.php';
    }
}
