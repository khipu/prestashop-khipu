<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    khipu <support@khipu.com>
 * @copyright 2007-2020 khipu SpA
 * @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
use PrestaShop\PrestaShop\Adapter\StockManager;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/KhipuVersion.php';
require_once dirname(__FILE__) . '/classes/KhipuApi.php';
require_once dirname(__FILE__) . '/classes/KhipuMethods.php';
require_once dirname(__FILE__) . '/classes/KhipuCredentials.php';
require_once dirname(__FILE__) . '/classes/KhipuEmbeddedRules.php';
require_once dirname(__FILE__) . '/classes/KhipuRefundRules.php';
require_once dirname(__FILE__) . '/classes/KhipuRefundService.php';
require_once dirname(__FILE__) . '/classes/KhipuRefund.php';

class KhipuPayment extends PaymentModule
{

    // Fuente única en KhipuVersion: la comparten con KhipuRefundService, que
    // no puede ver esta clase porque se prueba fuera de PrestaShop.
    const PLUGIN_VERSION = KhipuVersion::PLUGIN;
    const API_VERSION = KhipuVersion::API;

    public $details;
    public $owner;
    public $address;
    public $extra_mail_vars;

    // Declaradas, no dinámicas: PHP 8.2 deprecó crear propiedades al vuelo y
    // PrestaShop 8.1 corre sobre 8.2. Cada `$this->apiKey = …` del constructor
    // dejaba una deprecación en el log de la tienda.
    /** @var string */
    public $apiVersion;
    /** @var string */
    public $merchantID;
    /** @var string */
    public $apiKey;
    /** @var string */
    public $secretCode;
    /** @var int */
    public $minutesTimeout;

    protected $_html = '';
    protected $_postErrors = array();

    public function __construct()
    {
        $this->name = 'khipupayment';
        $this->tab = 'payments_gateways';
        $this->version = self::PLUGIN_VERSION;
        $this->apiVersion = self::API_VERSION;
        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
        $this->author = 'Khipu SpA';
        $this->controllers = array('validate');
        $this->is_eu_compatible = 1;

        $this->currencies = true;
        $this->currencies_mode = 'checkbox';

        $this->bootstrap = true;
        parent::__construct();

        $this->displayName = $this->l('Khipu');
        $this->description = $this->l('Paga usando Khipu');

        if (!count(Currency::checkPaymentCurrencies($this->id))) {
            $this->warning = $this->l('No currency has been set for this module.');
        }
        $this->merchantID = Configuration::get('KHIPU_MERCHANTID');
        $this->apiKey = Configuration::get('KHIPU_API_KEY');
        $this->secretCode = Configuration::get('KHIPU_SECRETCODE');
        $this->minutesTimeout = (Configuration::get('KHIPU_MINUTES_TIMEOUT') ? Configuration::get('KHIPU_MINUTES_TIMEOUT') : 360);
    }

    public function install()
    {
        if (!parent::install()
            || !$this->registerHook('paymentOptions')
            || !$this->registerHook('paymentReturn')
            || !$this->registerHook('displayAdminOrder')
            || !$this->registerHook('displayAdminOrderMainBottom')
        ) {
            return false;
        }

        if (!KhipuRefund::installTable() || !$this->installRefundTab()) {
            return false;
        }

        // Por defecto la reversa se refleja en la contabilidad.
        Configuration::updateValue('KHIPU_REFUND_ORDER_STATE', 'refund');

        // Ajustes del checkout. KHIPU_ENABLED_METHODS no se fija: ausente
        // significa "todos los medios revisados". KHIPU_REVIEWED_METHODS
        // tampoco: se llena con los medios de la cuenta la primera vez que se
        // consultan (ver getReviewedMethodIds()).
        Configuration::updateValue('KHIPU_TITLE', 'Khipu');
        Configuration::updateValue('KHIPU_DESCRIPTION', 'Paga con tu banco');
        Configuration::updateValue('KHIPU_EMBEDDED', '1');

        $this->addOrderStates();

        return true;
    }

    /**
     * Tab oculto (id_parent = -1) que da entidad al controlador de admin de la
     * reversa. Sin tab, PrestaShop no genera token ni resuelve permisos.
     */
    private function installRefundTab()
    {
        if ((int) Tab::getIdFromClassName('AdminKhipuRefund') > 0) {
            return true;
        }

        $tab = new Tab();
        $tab->class_name = 'AdminKhipuRefund';
        $tab->module = $this->name;
        $tab->id_parent = -1;
        $tab->active = 1;

        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[(int) $lang['id_lang']] = 'Reversa Khipu';
        }

        return (bool) $tab->add();
    }

    private function addOrderStates()
    {
        $khipuOpenOrderStateId = (int) Configuration::get('PS_OS_KHIPU_OPEN');

        if ($khipuOpenOrderStateId > 0) {
            return;
        }

        $orderStateData = array(
            'name' => array(),
            'color' => '#4169e1',
            'send_email' => false,
            'unremovable' => true,
            'hidden' => false,
            'logable' => false,
            'delivery' => false,
            'shipped' => false,
            'paid' => false,
            'deleted' => false,
            'template' => 'order_changed',
            'module_name' => 'khipupayment'
        );

        foreach (Language::getLanguages() as $language) {
            $orderStateData['name'][(int)$language['id_lang']] = 'Esperando pago Khipu';
        }

        $orderState = new OrderState();
        $orderState->hydrate($orderStateData);
        $orderState->add();
        Configuration::updateValue('PS_OS_KHIPU_OPEN', (int) $orderState->id);
    }

    public function uninstall()
    {
        try {
            $success = Configuration::deleteByName('KHIPU_API_KEY')
                && Configuration::deleteByName('KHIPU_SECRETCODE')
                && Configuration::deleteByName('KHIPU_MERCHANTID')
                && Configuration::deleteByName('KHIPU_MINUTES_TIMEOUT')
                && Configuration::deleteByName('KHIPU_REFUND_ORDER_STATE')
                && Configuration::deleteByName('KHIPU_WALLET_CACHE')
                && Configuration::deleteByName('KHIPU_PAYMENT_METHODS_CACHE')
                && Configuration::deleteByName('KHIPU_TITLE')
                && Configuration::deleteByName('KHIPU_DESCRIPTION')
                && Configuration::deleteByName('KHIPU_EMBEDDED')
                && Configuration::deleteByName('KHIPU_ENABLED_METHODS')
                && Configuration::deleteByName('KHIPU_REVIEWED_METHODS')
                && Configuration::deleteByName('KHIPU_UNKNOWN_REF_LOGGED_AT')
                && Configuration::deleteByName('KHIPU_EXPIRY_PAUSED_UNTIL')
                && $this->unregisterHook('paymentOptions')
                && $this->unregisterHook('paymentReturn')
                && $this->unregisterHook('displayAdminOrder')
                && $this->unregisterHook('displayAdminOrderMainBottom');

            // Los nonces son una fila por empleado y no tienen nombre fijo.
            Db::getInstance()->execute(
                'DELETE FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` LIKE "KHIPU_REFUND_NONCE_%"'
            );

            $idTab = (int) Tab::getIdFromClassName('AdminKhipuRefund');
            if ($idTab > 0) {
                $tab = new Tab($idTab);
                $tab->delete();
            }

            // La tabla khipu_refund NO se borra: es el único registro que existe
            // de las reversas hechas, y la API de Khipu no permite reconstruirlo.

            if (!$success) {
                throw new Exception('Error during uninstallation: not all actions were successful.');
            }

            return parent::uninstall();
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Error during uninstallation: ' . $e->getMessage(), 3, null, 'Module', (int) $this->id, true);

            return false;
        }
    }

    /**
     * Estado de la billetera de reversas, cacheado 30 segundos en Configuration.
     *
     * Sin caché sería una llamada HTTP a Khipu en cada carga de una ficha de
     * pedido.
     *
     * Son cuatro estados y hay que distinguirlos: `configured` separa "todavía
     * no pusiste las credenciales" de "tu cuenta no tiene el flag". Colapsarlos
     * manda al comercio a pedirle a soporte una billetera que quizá ya tiene.
     *
     * @param bool $force ignora la caché
     *
     * @return array
     */
    public function getWalletState($force = false)
    {
        // 30 s: la pantalla de configuración se recarga seguido y no conviene una
        // llamada HTTP por render.
        //
        // El estado "flag apagado" SÍ entra en la caché, a diferencia de lo que
        // pide el estándar de textos. Ese estándar prohíbe cachearlo para que el
        // comercio lo vea cambiar apenas Khipu le dé el flag — objetivo que acá
        // ya se cumple por otra vía: getContent() consulta con $force = true, así
        // que la pantalla donde vive el panel de billetera nunca lee la caché.
        // Dejarlo sin cachear solo lograría una llamada HTTP sincrónica a Khipu
        // en cada carga de ficha de pedido, con su timeout de 10 s colgando del
        // render, justo en las tiendas que tienen el flag apagado.
        //
        // Una caché de otra credencial no sirve: al cambiar de cuenta la ficha
        // de pedido mostraría la billetera de la anterior, y con ella el
        // formulario de reversa abierto o escondido al revés. El guardado de
        // ajustes ya la borra; la huella cubre los cambios que no pasan por ahí
        // (base de datos, multitienda). El saldo depende solo de la API Key.
        $fingerprint = $this->apiKey ? md5($this->apiKey) : '';

        if (!$force) {
            $hit = $this->readConfigCache('KHIPU_WALLET_CACHE', $fingerprint);
            if (null !== $hit) {
                return $hit['value'];
            }
        }

        $state = array(
            'configured' => (bool) $this->apiKey,
            'enabled' => false,
            'reachable' => false,
            'balance' => null,
            'currency' => '',
            'add_funds_url' => '',
        );

        if (!$this->apiKey) {
            return $state;
        }

        $service = new KhipuRefundService($this->apiKey);
        $result = $service->getWalletBalance();

        if ($result['ok']) {
            // Responder con saldo, aunque sea 0, significa habilitada.
            $state['enabled'] = true;
            $state['reachable'] = true;
            $state['balance'] = isset($result['data']['balance']) ? (float) $result['data']['balance'] : 0.0;
            $state['currency'] = isset($result['data']['currency']) ? (string) $result['data']['currency'] : '';
            $addFundsUrl = isset($result['data']['add_funds_url']) ? (string) $result['data']['add_funds_url'] : '';
            // Solo https: escapar el HTML no impediría un `javascript:` en el href.
            $state['add_funds_url'] = (0 === strpos($addFundsUrl, 'https://')) ? $addFundsUrl : '';
        } elseif (KhipuRefundRules::isWalletDisabled($result['errors'])) {
            // Flag apagado: es el ÚNICO caso que esconde la reversa.
            $state['enabled'] = false;
            $state['reachable'] = true;
        } else {
            // Red caída, timeout, 5xx… No se esconde el panel: un problema
            // transitorio dejaría al admin sin entender por qué desapareció.
            $state['enabled'] = true;
            $state['reachable'] = false;
        }

        $this->writeConfigCache('KHIPU_WALLET_CACHE', $fingerprint, $state, 30);

        return $state;
    }

    /**
     * Lee una caché que escribió writeConfigCache().
     *
     * La billetera y los medios de pago se cachean igual —JSON en
     * Configuration, con la huella de la credencial y un vencimiento— y cada
     * uno tenía su propia copia de esta lógica, con esquemas distintos.
     *
     * @param string $name        clave de Configuration
     * @param string $fingerprint huella de la credencial vigente
     *
     * @param bool   $ignoreExpiry devuelve la entrada aunque haya vencido (se
     *                             sigue exigiendo la misma credencial); para
     *                             recuperar el `last_good`
     *
     * @return array|null array('value' => lo guardado, 'last_good' => el último
     *                    valor bueno o null) si hay una entrada vigente de esta
     *                    credencial; null si no. El valor guardado puede ser
     *                    null (un fallo cacheado), por eso va envuelto.
     */
    private function readConfigCache($name, $fingerprint, $ignoreExpiry = false)
    {
        $cached = json_decode((string) Configuration::get($name), true);

        if (!is_array($cached) || !array_key_exists('value', $cached) || !isset($cached['key'], $cached['expires_at'])) {
            return null;
        }

        if ($cached['key'] !== $fingerprint) {
            return null;
        }
        if (!$ignoreExpiry && time() >= (int) $cached['expires_at']) {
            return null;
        }

        return array(
            'value' => $cached['value'],
            'last_good' => (isset($cached['last_good']) && is_array($cached['last_good'])) ? $cached['last_good'] : null,
        );
    }

    /**
     * @param string $name        clave de Configuration
     * @param string $fingerprint huella de la credencial (no la expone: las
     *                            credenciales están en claro en la misma tabla;
     *                            solo detecta el cambio)
     * @param mixed  $value       lo que se guarda, serializable a JSON
     * @param int    $ttl         segundos de vigencia
     * @param array|null $lastGood último valor bueno, si la caché lo lleva
     */
    private function writeConfigCache($name, $fingerprint, $value, $ttl, $lastGood = null)
    {
        $entry = array(
            'key' => $fingerprint,
            'value' => $value,
            'expires_at' => time() + (int) $ttl,
        );
        if (null !== $lastGood) {
            $entry['last_good'] = $lastGood;
        }
        Configuration::updateValue($name, json_encode($entry));
    }

    /**
     * Clases CSS del panel según el tema del back-office.
     *
     * La ficha de pedido se migró a Symfony en 1.7.7 y con ella a Bootstrap 4
     * (`card`, `float-right`, `form-text`). Antes era la página legacy con
     * Bootstrap 3 (`panel`, `pull-right`, `help-block`). Son juegos de nombres
     * disjuntos: usar los de una versión en la otra no rompe nada, solo deja el
     * bloque sin estilo, que es peor que feo — un panel que mueve dinero y
     * parece a medio cargar no inspira confianza.
     *
     * Va en el módulo y no en la plantilla para que el marcado quede en un solo
     * sitio. Si algún día el mínimo soportado sube a 1.7.7, esto se borra y las
     * clases vuelven a la plantilla.
     *
     * @return array
     */
    public static function adminOrderClasses()
    {
        if (version_compare(_PS_VERSION_, '1.7.7.0', '<')) {
            return array(
                'card' => 'panel',
                'header' => 'panel-heading',
                'body' => 'panel-body',
                'footer' => 'panel-footer',
                'right' => 'pull-right',
                'help' => 'help-block',
                'btn_secondary' => 'btn-default',
            );
        }

        return array(
            'card' => 'card mt-2',
            'header' => 'card-header',
            'body' => 'card-body',
            'footer' => 'card-footer',
            'right' => 'float-right',
            'help' => 'form-text text-muted',
            'btn_secondary' => 'btn-outline-secondary',
        );
    }

    /**
     * Respaldo para 1.7.0–1.7.6, donde displayAdminOrderMainBottom no existe.
     *
     * En 1.7.7+ los dos hooks están registrados y este devuelve vacío, o el
     * panel saldría dos veces en la misma ficha.
     *
     * @return string
     */
    public function hookDisplayAdminOrder($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7.0', '>=')) {
            return '';
        }

        return $this->hookDisplayAdminOrderMainBottom($params);
    }

    /**
     * Nonce de un solo uso para el formulario de reversa.
     *
     * Se genera solo si no hay uno vigente: rotarlo en cada render invalidaría
     * el formulario ya abierto en otra pestaña. El controlador lo consume al
     * usarlo, y el render siguiente crea uno nuevo.
     *
     * @return string
     */
    public function getRefundNonce()
    {
        $name = self::refundNonceName((int) $this->context->employee->id);
        $nonce = (string) Configuration::get($name);

        if ('' === $nonce) {
            $nonce = md5(uniqid((string) rand(), true));
            Configuration::updateValue($name, $nonce);
        }

        return $nonce;
    }

    /**
     * Dónde vive el nonce de reversa de un empleado.
     *
     * En Configuration y no en la cookie: la cookie se lee de la petición, así
     * que dos envíos simultáneos traen el mismo valor y los dos lo dan por
     * bueno — borrarla sólo afecta a peticiones posteriores. Con una fila en
     * base de datos el consumo es un DELETE condicionado por valor, que MySQL
     * serializa: de dos peticiones a la vez, exactamente una afecta una fila.
     *
     * Importa porque Khipu no deduplica: dos envíos que pasan son dos
     * devoluciones de dinero.
     *
     * @param int $idEmployee
     *
     * @return string
     */
    public static function refundNonceName($idEmployee)
    {
        return 'KHIPU_REFUND_NONCE_' . (int) $idEmployee;
    }

    /**
     * Panel de reversa en la ficha del pedido del back-office.
     *
     * Se cuelga de displayAdminOrderMainBottom, que cae en la columna principal
     * justo después del bloque «Pago» y antes de «Fuentes». El genérico
     * displayAdminOrder se pinta al final de la página, suelto bajo todo.
     *
     * Ese hook llegó en 1.7.7 y el módulo declara soportar desde 1.7.0, así que
     * los dos quedan registrados y hookDisplayAdminOrder() actúa de respaldo.
     * Registrar uno inexistente no rompe la instalación: Hook::registerHook()
     * crea la fila si le falta, y en las versiones viejas queda huérfana.
     *
     * Este hook SOLO lee y dibuja. No muta nada.
     *
     * @return string
     */
    public function hookDisplayAdminOrderMainBottom($params)
    {
        if (!$this->active || !isset($params['id_order'])) {
            return '';
        }

        $order = new Order((int) $params['id_order']);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }

        $paymentRow = KhipuRefund::getPaymentRowForOrder($order);
        if (!$paymentRow) {
            return ''; // sin payment_id de Khipu no hay nada que reversar
        }

        $wallet = $this->getWalletState();

        if (!$wallet['enabled']) {
            // La plantilla lee $khipu_wallet en su primer {if}: hay que asignarlo
            // también en esta rama, o Smarty se encuentra la variable sin definir.
            $this->context->smarty->assign(array(
                'khipu_wallet' => $wallet,
                'khipu_notice' => $this->pullRefundNotice(),
                'khipu_cls' => self::adminOrderClasses(),
            ));

            return $this->display(__FILE__, 'views/templates/admin/order_refund_panel.tpl');
        }

        $remaining = KhipuRefund::getRemainingForOrder((int) $order->id, $paymentRow['amount']);
        $currency = new Currency((int) $order->id_currency);

        $history = array();
        foreach (KhipuRefund::getHistoryForOrder((int) $order->id) as $row) {
            $history[] = array(
                'date_add' => $row['date_add'],
                'type' => ($row['type'] === KhipuRefundRules::TYPE_FULL) ? $this->l('Total') : $this->l('Parcial'),
                'refunded_amount' => Tools::displayPrice((float) $row['refunded_amount'], $currency),
                'remaining' => Tools::displayPrice((float) $row['remaining'], $currency),
            );
        }

        $this->context->smarty->assign(array(
            'khipu_wallet' => $wallet,
            'khipu_wallet_balance_display' => (null === $wallet['balance'])
                ? '' : Tools::displayPrice((float) $wallet['balance'], $currency),
            'khipu_remaining' => $remaining,
            'khipu_remaining_display' => Tools::displayPrice($remaining, $currency),
            // Para el texto del diálogo de confirmación, donde el monto lo
            // escribe el operador y hay que darle formato en el navegador.
            'khipu_currency_sign' => $currency->sign,
            'khipu_cls' => self::adminOrderClasses(),
            'khipu_can_refund' => ($remaining > 0),
            'khipu_history' => $history,
            'khipu_id_order' => (int) $order->id,
            'khipu_action_url' => $this->context->link->getAdminLink('AdminKhipuRefund'),
            'khipu_notice' => $this->pullRefundNotice(),
            'khipu_nonce' => $this->getRefundNonce(),
        ));

        return $this->display(__FILE__, 'views/templates/admin/order_refund_panel.tpl');
    }

    /**
     * Lee y consume el aviso que dejó el controlador antes de redirigir.
     *
     * Viaja en la cookie del empleado y no en la URL: los mensajes de error de
     * Khipu son texto libre y no tienen por qué quedar en el historial del navegador.
     *
     * @return array|false array('status' => 'success'|'error', 'text' => string, 'recharge_url' => string)
     */
    private function pullRefundNotice()
    {
        $raw = $this->context->cookie->__isset('khipu_refund_notice')
            ? (string) $this->context->cookie->__get('khipu_refund_notice')
            : '';

        if ('' === $raw) {
            return false;
        }

        $this->context->cookie->__set('khipu_refund_notice', '');
        $this->context->cookie->write();

        $notice = json_decode($raw, true);

        return is_array($notice) ? $notice : false;
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return;
        }

        if (isset($params['order']) && Validate::isLoadedObject($params['order'])) {
            $order = $params['order'];
            $orderStatus = $order->getCurrentState();

            if ($orderStatus == Configuration::get('PS_OS_PAYMENT') || $orderStatus == Configuration::get('PS_OS_KHIPU_OPEN')) {
                $cartContent = array();
                $products = $order->getProducts();
                foreach ($products as $product) {
                    $cartContent[] = array(
                        'name' => $product['product_name'],
                        'quantity' => $product['product_quantity'],
                        'price' => Tools::displayPrice($product['product_price'], (int) $order->id_currency),
                    );
                }

                $customerData = array(
                    'first_name' => $order->getCustomer()->firstname,
                    'last_name' => $order->getCustomer()->lastname,
                    'email' => $order->getCustomer()->email,
                );

                $this->context->smarty->assign(array(
                    'status' => 'ok',
                    'id_order' => $order->reference,
                    'total_to_pay' => Tools::displayPrice($order->total_paid, (int) $order->id_currency),
                    'cart_content' => $cartContent,
                    'customer_data' => $customerData,
                ));

                return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
            }
        }

        $this->context->smarty->assign('status', 'failed');
        return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
    }

    /**
     * Si validateOrder() va a partir este carro en varios pedidos.
     *
     * Pasa cuando los productos no caben en un solo paquete (transportistas,
     * direcciones o almacenes distintos): sale un pedido por paquete, todos con
     * la misma referencia. Khipu no puede cobrar eso: un pago lleva una sola
     * referencia y un solo monto, y la notificación rechaza una referencia que
     * calza con más de un pedido.
     *
     * @return bool
     */
    public function cartSplitsIntoSeveralOrders(Cart $cart)
    {
        $packages = 0;
        foreach ($cart->getPackageList() as $packagesByAddress) {
            $packages += count($packagesByAddress);
        }

        return $packages > 1;
    }

    /**
     * Rehace el carro de un pedido que no se llegó a pagar y lo deja en la
     * sesión, para que el comprador vuelva al checkout con sus productos.
     *
     * Es lo mismo que hace el submitReorder del core, pero sin su condición de
     * Customer::isLogged(), que deja fuera a los invitados: con el enlace del
     * core, a un invitado se le vaciaba el carro y volvía a un checkout sin
     * nada. Quien llama tiene que haber comprobado que el pedido es del
     * visitante.
     *
     * @return bool
     */
    public function restoreCartOf(Order $order)
    {
        $oldCart = new Cart((int) $order->id_cart);

        // Un fallo acá no puede tumbar la página que lo llama: es la de error
        // del pago o el retorno desde Khipu, y el pedido ya quedó cancelado.
        try {
            $duplication = $oldCart->duplicate();
        } catch (Exception $e) {
            return false;
        }

        if (!$duplication || !Validate::isLoadedObject($duplication['cart']) || !$duplication['success']) {
            return false;
        }

        $this->context->cookie->id_cart = (int) $duplication['cart']->id;
        $this->context->cart = $duplication['cart'];
        CartRule::autoAddToCart($this->context);
        $this->context->cookie->write();

        return true;
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return array();
        }
        $this->cancelExpiredOrders();
        // El carro viene en los parámetros del hook; el del contexto es el
        // respaldo. Sin carro (quien llame al hook fuera del checkout) no hay
        // nada que dividir, y pasarle null a cartSplitsIntoSeveralOrders() era
        // un TypeError.
        $cart = (isset($params['cart']) && $params['cart'] instanceof Cart) ? $params['cart'] : $this->context->cart;
        if ($cart instanceof Cart && $this->cartSplitsIntoSeveralOrders($cart)) {
            return [];
        }
        // La disponibilidad sale solo de la cuenta y de las casillas del panel;
        // la moneda y el país los filtra «Preferencias de pago» de PrestaShop.
        $payment_options = array();
        // El monto, en soles, saca a LigoPay sobre su tope y a la transferencia
        // normal bajo el corte (ver KhipuMethods::LIGOPAY_MAX_PEN).
        $methodIds = ($cart instanceof Cart) ? $this->getCheckoutMethodIds($cart) : $this->getVisibleMethodIds();
        foreach ($methodIds as $methodId) {
            $payment_options[] = $this->getPaymentOptionFor($methodId);
        }

        return $payment_options;
    }

    /**
     * Fila del checkout para un medio: «{Título} - {Medio}», con la descripción
     * configurada. LigoPay y el QR (Nave) van sin logo: no hay imagen propia
     * para ellos.
     *
     * @param string $methodId
     *
     * @return PaymentOption
     */
    public function getPaymentOptionFor($methodId)
    {
        $controllers = array(
            'REGULAR_TRANSFER' => 'manual',
            'SIMPLIFIED_TRANSFER' => 'simplified',
            'LIGOPAY' => 'ligopay',
            'NAVE' => 'nave',
        );
        $logos = array(
            'REGULAR_TRANSFER' => 'khipu-transferencia-normal.png',
            'SIMPLIFIED_TRANSFER' => 'khipu-transferencia-simplificada.png',
        );

        $this->context->smarty->assign('khipu_description', $this->getDescription());

        $option = new PaymentOption();
        $option->setCallToActionText(KhipuMethods::composeTitle($this->getTitle(), $methodId))
            ->setAction($this->context->link->getModuleLink($this->name, $controllers[$methodId], array(), true))
            ->setAdditionalInformation(
                $this->context->smarty->fetch('module:khipupayment/views/templates/hook/info.tpl')
            );

        if (isset($logos[$methodId])) {
            $option->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/' . $logos[$methodId]));
        }

        return $option;
    }

    /**
     * Medios de pago habilitados en la cuenta, o null si no se pudo preguntar
     * y tampoco hay un resultado bueno anterior.
     *
     * Esta llamada ocurre en cada render del checkout. Con el cURL a mano que
     * había antes —sin timeout— una API lenta colgaba la página de pago hasta
     * el max_execution_time del servidor; KhipuApi la corta a los 15 segundos.
     *
     * Aun así, 15 segundos por render es mucho, así que se cachea en
     * Configuration: la respuesta buena 5 minutos (los medios de una cuenta
     * cambian muy de vez en cuando) y el fallo 1 minuto, para que mientras
     * Khipu no responde no se cuelgue cada comprador que llega al pago.
     *
     * Ante un fallo se sirve el último resultado bueno de esta misma cuenta
     * (queda guardado como `last_good` junto a la caché): un corte de Khipu de
     * unos minutos no debería vaciar el checkout de una tienda que hace un
     * momento ofrecía sus medios. Si no hay ninguno, null. Un cambio de
     * credenciales lo descarta, igual que a la caché.
     *
     * @return array|null
     */
    public function getAccountMethods()
    {
        // Sin credenciales no hay nada que preguntar. Antes la llamada salía
        // igual, con la key vacía, en cada render.
        if (!$this->apiKey || !$this->merchantID) {
            return null;
        }

        // Misma idea que en getWalletState(): la caché de una cuenta no se le
        // sirve a otra. Acá la respuesta depende también del id de cobrador.
        $fingerprint = md5($this->apiKey . '|' . $this->merchantID);

        $hit = $this->readConfigCache('KHIPU_PAYMENT_METHODS_CACHE', $fingerprint);
        if (null !== $hit) {
            return (null === $hit['value']) ? $hit['last_good'] : $hit['value'];
        }

        // La entrada vencida de esta misma cuenta aún guarda el último bueno.
        $stale = $this->readConfigCache('KHIPU_PAYMENT_METHODS_CACHE', $fingerprint, true);
        $lastGood = (null !== $stale) ? $stale['last_good'] : null;
        if (null !== $stale && is_array($stale['value'])) {
            $lastGood = $stale['value'];
        }

        $api = new KhipuApi($this->apiKey);
        $methods = $api->getPaymentMethods($this->merchantID);

        if (null === $methods) {
            // El fallo se cachea 60 s; el último bueno viaja en la misma entrada.
            $this->writeConfigCache('KHIPU_PAYMENT_METHODS_CACHE', $fingerprint, null, 60, $lastGood);

            return $lastGood;
        }

        $this->writeConfigCache('KHIPU_PAYMENT_METHODS_CACHE', $fingerprint, $methods, 300, $methods);

        return $methods;
    }

    /**
     * Título de la fila del checkout; en blanco o sin guardar cae a "Khipu".
     *
     * @return string
     */
    public function getTitle()
    {
        $title = trim((string) Configuration::get('KHIPU_TITLE'));

        return ('' === $title) ? 'Khipu' : $title;
    }

    /**
     * Descripción bajo la fila. Sin valor guardado (false/null) usa la de
     * fábrica; un texto vacío guardado a propósito se respeta.
     *
     * @return string
     */
    public function getDescription()
    {
        $description = Configuration::get('KHIPU_DESCRIPTION');
        if (false === $description || null === $description) {
            return 'Paga con tu banco';
        }

        return (string) $description;
    }

    /**
     * Preferencia del comercio por el modo embebido. Ausente = activado.
     *
     * @return bool
     */
    public function isEmbeddedEnabled()
    {
        $value = Configuration::get('KHIPU_EMBEDDED');
        if (false === $value || null === $value || '' === $value) {
            return true;
        }

        return '0' !== (string) $value;
    }

    /**
     * Medios de la cuenta que el comercio dejó marcados.
     *
     * @return array
     */
    public function getVisibleMethodIds()
    {
        $accountMethods = $this->getAccountMethods();

        return KhipuMethods::visibleMethodIds(
            $accountMethods,
            Configuration::get('KHIPU_ENABLED_METHODS'),
            $this->getReviewedMethodIds($accountMethods)
        );
    }

    /**
     * Medios que el comercio ya revisó en la configuración. Un medio que la
     * cuenta gana después no se ofrece hasta que lo marque y guarde ahí.
     *
     * Sin lista guardada (tienda que viene de una versión anterior, o
     * instalación nueva antes de la primera consulta) se guarda la de los
     * medios que la cuenta tiene ahora: son los que la tienda ya ofrecía
     * («ausente = todos») y siguen ofreciéndose sin que el comercio haga nada.
     * Sin lista de la cuenta (Khipu no responde y no hay un resultado bueno
     * anterior) no se guarda nada: no hay medios que ofrecer igual.
     *
     * @param array|null $accountMethods lista de getAccountMethods()
     *
     * @return array
     */
    public function getReviewedMethodIds($accountMethods)
    {
        $reviewed = KhipuMethods::reviewedIds(Configuration::get('KHIPU_REVIEWED_METHODS'));
        if (null !== $reviewed) {
            return $reviewed;
        }
        $ids = KhipuMethods::accountMethodIds($accountMethods);
        if ($ids) {
            Configuration::updateValue('KHIPU_REVIEWED_METHODS', json_encode($ids));
        }

        return $ids;
    }

    /**
     * Medios que se ofrecen para ese carro: los visibles que además sirven para
     * su monto (en soles, LigoPay hasta su tope y la transferencia normal sobre
     * el corte; ver KhipuMethods::LIGOPAY_MAX_PEN y REGULAR_MIN_PEN). Lo usan
     * el hook del checkout y los controladores de pago, para que la URL directa
     * de un medio oculto tampoco cree el pago.
     *
     * @return array
     */
    public function getCheckoutMethodIds(Cart $cart)
    {
        $isoCode = (string)Currency::getCurrencyInstance((int)$cart->id_currency)->iso_code;

        return KhipuMethods::payableMethodIds(
            $this->getVisibleMethodIds(),
            Tools::ps_round((float)$cart->getOrderTotal(), KhipuApi::amountPrecision($isoCode)),
            $isoCode
        );
    }

    /**
     * Si la cuenta soporta el modo embebido: tiene al menos un medio revisado
     * que se abre en Khipu Web (transferencia simplificada, LigoPay o NAVE).
     *
     * @return bool
     */
    public function isEmbeddedAvailable()
    {
        $accountMethods = $this->getAccountMethods();

        return KhipuMethods::embeddedAvailable($accountMethods, $this->getReviewedMethodIds($accountMethods));
    }

    /**
     * Modo embebido efectivo: lo quiere el comercio y la cuenta lo permite.
     *
     * @return bool
     */
    public function isEmbeddedActive()
    {
        return $this->isEmbeddedEnabled() && $this->isEmbeddedAvailable();
    }


    /** Pedidos que una visita al checkout cancela como máximo: cada uno puede costar una llamada a Khipu. */
    const EXPIRED_BATCH = 25;

    public function cancelExpiredOrders()
    {
        // Antes, sin KHIPU_MINUTES_TIMEOUT guardado el plazo era 0 y la visita
        // de cualquier comprador cancelaba todos los pedidos en espera.
        $waiting_period = KhipuEmbeddedRules::waitingMinutes(Configuration::get('KHIPU_MINUTES_TIMEOUT'));
        $expiration_date = date('Y-m-d H:i:00', strtotime("-$waiting_period minutes"));

        // Khipu falló hace poco (sin respuesta, 429, 5xx): no se insiste en
        // cada carga del checkout.
        if (KhipuEmbeddedRules::sweepPaused(Configuration::get('KHIPU_EXPIRY_PAUSED_UNTIL'), time())) {
            return;
        }

        // Fuera quedan los pedidos marcados para revisión (su pago figura
        // pagado en Khipu, o sigue vivo y Khipu no deja borrarlo): acá no se
        // van a cancelar nunca y ocuparían el lote.
        $result = Db::getInstance()->executeS(
            'SELECT o.`id_order` 
        FROM `' . _DB_PREFIX_ . 'orders` o 
        WHERE o.`date_add` < \'' . pSQL($expiration_date) . '\' 
        AND o.`module` = \'' . pSQL($this->name) . '\' 
        AND o.`id_shop` = ' . (int)Context::getContext()->shop->id . ' 
        AND o.`current_state` = ' . (int)Configuration::get('PS_OS_KHIPU_OPEN') . ' 
        AND NOT EXISTS (
            SELECT 1 FROM `' . _DB_PREFIX_ . 'message` m 
            WHERE m.`id_order` = o.`id_order` AND m.`private` = 1 
            AND m.`message` LIKE \'' . pSQL(KhipuEmbeddedRules::REVIEW_NOTE_PREFIX) . '%\'
        ) 
        ORDER BY o.`date_add` ASC 
        LIMIT ' . (int)self::EXPIRED_BATCH
        );

        if ($result) {
            $unknownInARow = 0;
            $sawUnknown = false;

            foreach ($result as $order_data) {
                $order = new Order((int)$order_data['id_order']);
                $outcome = $this->cancelOpenOrderOutcome($order);

                // El pago sigue vivo y Khipu no deja borrarlo: el pedido no se
                // cancela, pero tampoco se reintenta en cada pasada para
                // siempre. Queda marcado una vez y sale del vencimiento.
                if (KhipuEmbeddedRules::KEEP === $outcome) {
                    $this->markLivePaymentForReview($order);
                }

                // Khipu no dijo nada que sirva de este pedido: se salta y se
                // sigue con el resto, para que uno solo no frene a los que
                // vienen detrás. Varios seguidos son un problema general
                // (Khipu caído, API key inválida): ahí se deja el lote.
                if (KhipuEmbeddedRules::KEEP_UNKNOWN === $outcome) {
                    $sawUnknown = true;

                    if (KhipuEmbeddedRules::sweepStops(++$unknownInARow)) {
                        break;
                    }

                    continue;
                }

                $unknownInARow = 0;
            }

            // Con cualquier pedido sin resolver, la próxima pasada espera: ni
            // el pedido saltado ni un Khipu caído se reintentan en cada carga
            // del checkout.
            if ($sawUnknown) {
                Configuration::updateValue(
                    'KHIPU_EXPIRY_PAUSED_UNTIL',
                    time() + KhipuEmbeddedRules::SWEEP_PAUSE_SECONDS
                );
            }
        }
    }

    /**
     * Guarda el id del pago como nota privada del pedido, para poder borrarlo
     * si el pedido se cancela. Sin esto un pago tardío revivía el pedido.
     */
    public function rememberPaymentId(Order $order, $paymentId)
    {
        if (null === $paymentId || null === KhipuEmbeddedRules::paymentIdFromNote(KhipuEmbeddedRules::paymentIdNote($paymentId))) {
            return;
        }

        $this->addPrivateNote($order, KhipuEmbeddedRules::paymentIdNote($paymentId));
    }

    /**
     * Nota privada del pedido (solo la ve el comercio). La usa también la
     * notificación (KhipuPostBack).
     *
     * @param string $text
     */
    public function addPrivateNote(Order $order, $text)
    {
        // Una nota que no se pudo guardar no puede tumbar el checkout ni una
        // cancelación a medio hacer: se deja en el log y se sigue.
        try {
            $message = new Message();
            $message->message = $text;
            $message->id_order = (int)$order->id;
            $message->id_cart = (int)$order->id_cart;
            $message->id_customer = (int)$order->id_customer;
            $message->private = 1;
            $message->add();
        } catch (Exception $e) {
            PrestaShopLogger::addLog(
                'Khipu: no se pudo guardar la nota del pedido ' . $order->reference . ': ' . $text,
                2, null, 'Order', (int)$order->id, true
            );
        }
    }

    /**
     * Marca para revisión el pedido vencido cuyo pago sigue vivo en Khipu y
     * no se pudo borrar. Solo la usa el vencimiento: una cancelación del
     * comprador con el pago en verificación no saca el pedido del lote.
     */
    private function markLivePaymentForReview(Order $order)
    {
        $paymentId = $this->rememberedPaymentId($order);

        if (null === $paymentId) {
            return;
        }

        $this->markForReview(
            $order,
            KhipuEmbeddedRules::livePaymentNote($paymentId),
            'Khipu: el pedido ' . $order->reference . ' venció, pero su pago sigue vigente en Khipu y no se pudo'
                . ' borrar. No se cancela y el vencimiento automático ya no lo revisa; hay que revisarlo a mano.'
        );
    }

    /**
     * Deja el pedido marcado para revisión (una sola vez), con una nota que
     * empieza con REVIEW_NOTE_PREFIX. Con la marca, cancelExpiredOrders() ya
     * no lo toma.
     *
     * @param string $note nota privada del pedido
     * @param string $log  línea para el log de PrestaShop
     */
    private function markForReview(Order $order, $note, $log)
    {
        $already = Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'message` 
            WHERE `id_order` = ' . (int)$order->id . ' AND `private` = 1 
            AND `message` LIKE \'' . pSQL(KhipuEmbeddedRules::REVIEW_NOTE_PREFIX) . '%\'',
            false
        );

        if ($already) {
            return;
        }

        $this->addPrivateNote($order, $note);
        PrestaShopLogger::addLog($log, 3, null, 'Order', (int)$order->id, true);
    }

    /**
     * Cancela un pedido en espera cuyo pago ya no se puede pagar con esta
     * cuenta: Khipu dijo que está borrado o que la cuenta configurada no lo
     * ve. No se intenta borrar nada. Quien llama consultó el pago
     * guardado en el pedido, no uno que venga del navegador.
     *
     * @param string $paymentId id guardado en el pedido
     * @param string $lookup    KhipuEmbeddedRules::LOOKUP_GONE o LOOKUP_FOREIGN
     * @param int    $status    código HTTP de la consulta
     *
     * @return bool true si el pedido quedó cancelado por esta llamada
     */
    public function cancelOrderOfUnseenPayment(Order $order, $paymentId, $lookup, $status)
    {
        if (KhipuEmbeddedRules::LOOKUP_GONE !== $lookup && KhipuEmbeddedRules::LOOKUP_FOREIGN !== $lookup) {
            return false;
        }

        if (!$this->cancelOpenOrder($order, false)) {
            return false;
        }

        if (KhipuEmbeddedRules::LOOKUP_FOREIGN === $lookup) {
            $this->addPrivateNote($order, KhipuEmbeddedRules::unseenPaymentNote($paymentId, $status));
            $this->logUnseenPayment($order, $paymentId, $status);
        }

        return true;
    }

    /**
     * Línea en el log cuando se cancela un pedido cuyo pago la cuenta
     * configurada no ve (no existe o es de otra cuenta). Solo el id del pago,
     * la referencia del pedido y el código HTTP: nada del comprador. Se llama
     * junto con la nota, una vez por pedido (solo quien lo cancela llega acá).
     *
     * @param string $paymentId
     * @param int    $status código HTTP de la consulta del pago
     */
    private function logUnseenPayment(Order $order, $paymentId, $status)
    {
        PrestaShopLogger::addLog(
            KhipuEmbeddedRules::unseenPaymentLog($paymentId, $order->reference, $status),
            2, null, 'Order', (int)$order->id, true
        );
    }

    /**
     * @return string|null null si el pedido no tiene el id guardado (pedidos
     *                     anteriores a esta versión)
     */
    public function rememberedPaymentId(Order $order)
    {
        $note = Db::getInstance()->getValue(
            'SELECT `message` FROM `' . _DB_PREFIX_ . 'message` 
            WHERE `id_order` = ' . (int)$order->id . ' AND `private` = 1 
            AND `message` LIKE \'Khipu payment\\\\_id: %\' 
            ORDER BY `id_message` DESC',
            false
        );

        return KhipuEmbeddedRules::paymentIdFromNote($note);
    }

    /**
     * Cancela un pedido que sigue en espera de pago sin dejar el pago pagable.
     *
     * Con el candado que usa la notificación: si el pago llegó mientras tanto,
     * el pedido ya no está en espera y no se toca. Antes se cancelaba sin
     * candado y desde una copia vieja del pedido, y la notificación podía
     * perder contra la cancelación.
     *
     * @param Order $order
     * @param bool  $deletePayment false si quien llama ya borró el pago
     *
     * @return bool true si el pedido quedó cancelado por esta llamada; false si
     *              ya no estaba en espera o el pago sigue vivo o no se pudo
     *              saber (en ese caso sigue en espera: la notificación o el
     *              vencimiento deciden)
     */
    public function cancelOpenOrder(Order $order, $deletePayment = true)
    {
        return KhipuEmbeddedRules::ORDER_CANCELED === $this->cancelOpenOrderOutcome($order, $deletePayment);
    }

    /**
     * Lo mismo que cancelOpenOrder(), diciendo por qué no se canceló.
     *
     * Si Khipu no acepta borrar el pago, el código del DELETE no alcanza para
     * decidir (un 400 es tanto «ya está pagado» como «no es de esta cuenta»):
     * se consulta el pago y decide KhipuEmbeddedRules::cancelVerdict().
     *
     * @param Order $order
     * @param bool  $deletePayment false si quien llama ya resolvió el pago
     *
     * @return string KhipuEmbeddedRules::ORDER_CANCELED se canceló acá
     *                KhipuEmbeddedRules::ORDER_NOT_OPEN ya no estaba en espera (o no se obtuvo el candado)
     *                KhipuEmbeddedRules::KEEP           el pago sigue vivo en Khipu
     *                KhipuEmbeddedRules::KEEP_VERIFYING Khipu lo está verificando: no se toca; el vencimiento lo vuelve a mirar
     *                KhipuEmbeddedRules::KEEP_PAID      el pago figura pagado: queda marcado para revisión
     *                KhipuEmbeddedRules::KEEP_UNKNOWN   Khipu no respondió algo que sirva: no se tocó nada
     */
    public function cancelOpenOrderOutcome(Order $order, $deletePayment = true)
    {
        $db = Db::getInstance();
        $lock = KhipuEmbeddedRules::orderLockName(_DB_NAME_, _DB_PREFIX_, (int)$order->id);

        if (1 !== (int)$db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 5)', false)) {
            return KhipuEmbeddedRules::ORDER_NOT_OPEN;
        }

        try {
            $open = (int)Configuration::get('PS_OS_KHIPU_OPEN');
            $state = (int)$db->getValue(
                'SELECT `current_state` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int)$order->id,
                false
            );

            if ($state !== $open) {
                return KhipuEmbeddedRules::ORDER_NOT_OPEN;
            }

            $paymentId = $deletePayment ? $this->rememberedPaymentId($order) : null;

            if (null !== $paymentId) {
                $api = new KhipuApi(Configuration::get('KHIPU_API_KEY'));

                // Primero se consulta el pago: uno pagado o en verificación no
                // se borra ni se cancela su pedido (el comprador puede estar a
                // mitad de pago), uno borrado o que la cuenta no ve no necesita
                // DELETE, y sin respuesta útil no se toca nada. Antes se
                // borraba primero y se consultaba solo si el DELETE fallaba.
                $found = $api->lookupPayment($paymentId);
                $status = (int)$found['status'];
                $first = KhipuEmbeddedRules::beforeDelete($order->reference, $found['status'], $found['data']);

                if (KhipuEmbeddedRules::DELETE_NOW === $first) {
                    $status = $api->deletePayment($paymentId);

                    // Un 4xx del DELETE no dice si el pago se pagó o se borró
                    // entre medio, o si no es de esta cuenta: afterDelete()
                    // vuelve a consultarlo, y sin respuesta útil no toca nada.
                    $decision = KhipuEmbeddedRules::afterDelete(
                        $order->reference,
                        $status,
                        function () use ($api, $paymentId) {
                            return $api->lookupPayment($paymentId);
                        }
                    );
                } else {
                    $decision = array('verdict' => $first, 'lookup_status' => $status);
                }
                $verdict = $decision['verdict'];

                if (KhipuEmbeddedRules::CANCEL_UNSEEN === $verdict) {
                    $this->addPrivateNote(
                        $order,
                        KhipuEmbeddedRules::unseenPaymentNote($paymentId, $decision['lookup_status'])
                    );
                    $this->logUnseenPayment($order, $paymentId, $decision['lookup_status']);
                } elseif (KhipuEmbeddedRules::CANCEL !== $verdict) {
                    if (KhipuEmbeddedRules::KEEP_PAID === $verdict) {
                        $this->markForReview(
                            $order,
                            KhipuEmbeddedRules::paidUnconfirmedNote($paymentId),
                            'Khipu: el pago del pedido ' . $order->reference . ' figura pagado en Khipu y el pedido'
                                . ' sigue en espera de pago. No se cancela; hay que revisarlo a mano.'
                        );
                    } elseif (KhipuEmbeddedRules::KEEP_VERIFYING !== $verdict) {
                        // En verificación es parte del pago: sin aviso, o el
                        // vencimiento lo repetiría en cada pasada.
                        PrestaShopLogger::addLog(
                            'Khipu: no se pudo borrar el pago del pedido ' . $order->reference
                                . ' (HTTP ' . (int)$status . '). El pedido sigue en espera de pago.',
                            2, null, 'Order', (int)$order->id, true
                        );
                    }

                    return $verdict;
                }
            }

            Cache::clean('objectmodel_Order_' . (int)$order->id . '_*');
            $canceledState = (int)Configuration::get('PS_OS_CANCELED');
            $this->setCurrentOrderState(new Order((int)$order->id), $canceledState);

            // Quien llama sigue usando su objeto (validate.php decide con su
            // current_state si rehace el carro): sin esto veía el estado viejo
            // y el comprador volvía a un carro vacío.
            $order->current_state = $canceledState;

            return KhipuEmbeddedRules::ORDER_CANCELED;
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')', false);
        }
    }

    public function getContent()
    {
        if (Tools::isSubmit('khipu_updateSettings')) {
            // Los ajustes están partidos en dos paneles y cada formulario manda
            // solo sus propios campos. Hay que comprobar presencia antes de
            // escribir: Tools::getValue() devuelve false para un campo ausente y
            // trim(false) es '', así que guardar un panel borraría el otro.
            // Se compara con lo guardado ANTES de actualizar: la selección de
            // medios que viene en este POST es de la cuenta anterior si cambió.
            // La API Key y la llave secreta llegan enmascaradas si el comercio
            // no las tocó: valen las guardadas y eso no es un cambio de cuenta
            // (ver KhipuCredentials).
            $credentials = KhipuCredentials::resolveSubmitted(
                Tools::getIsset('apiKey') ? Tools::getValue('apiKey') : null,
                Tools::getIsset('secretCode') ? Tools::getValue('secretCode') : null,
                Tools::getIsset('merchantID') ? Tools::getValue('merchantID') : null,
                Configuration::get('KHIPU_API_KEY'),
                Configuration::get('KHIPU_SECRETCODE'),
                Configuration::get('KHIPU_MERCHANTID')
            );
            $credentialsChanged = $credentials['changed'];
            if (null !== $credentials['merchantID']) {
                Configuration::updateValue('KHIPU_MERCHANTID', $credentials['merchantID']);
            }
            if (null !== $credentials['apiKey']) {
                Configuration::updateValue('KHIPU_API_KEY', $credentials['apiKey']);
            }
            if (null !== $credentials['secretCode']) {
                Configuration::updateValue('KHIPU_SECRETCODE', $credentials['secretCode']);
            }
            if ((int) Tools::getValue('minutesTimeout') > 0) {
                Configuration::updateValue('KHIPU_MINUTES_TIMEOUT', (int) Tools::getValue('minutesTimeout'));
            }
            if (Tools::getIsset('refundOrderState')) {
                Configuration::updateValue(
                    'KHIPU_REFUND_ORDER_STATE',
                    (Tools::getValue('refundOrderState') === 'refund') ? 'refund' : ''
                );
            }
            // is_string: un `title[]=` malicioso llegaría como array y trim() lo
            // rechazaría con TypeError en PHP 8.
            if (is_string(Tools::getValue('title'))) {
                Configuration::updateValue('KHIPU_TITLE', trim(Tools::getValue('title')));
            }
            if (is_string(Tools::getValue('description'))) {
                Configuration::updateValue('KHIPU_DESCRIPTION', trim(Tools::getValue('description')));
            }
            // Una casilla desmarcada no viaja en el POST: embedded_present dice
            // que el formulario sí la mostró, y entonces su ausencia es un "no".
            // Con el interruptor bloqueado (la cuenta no tiene ningún medio que
            // se abra en Khipu Web) no viene, y el ajuste guardado no se pisa.
            if (Tools::getIsset('embedded_present')) {
                Configuration::updateValue('KHIPU_EMBEDDED', Tools::getIsset('embedded') ? '1' : '0');
            }
            // La caché de la billetera es de la credencial anterior.
            // La de medios de pago NO se borra: guarda el último resultado bueno
            // y guardar un panel cualquiera lo perdería justo cuando Khipu esté
            // caído. Su huella (apiKey|merchantID) ya la descarta si cambian las
            // credenciales.
            Configuration::deleteByName('KHIPU_WALLET_CACHE');

            $this->merchantID = Configuration::get('KHIPU_MERCHANTID');
            $this->apiKey = Configuration::get('KHIPU_API_KEY');
            $this->secretCode = Configuration::get('KHIPU_SECRETCODE');
            $this->minutesTimeout = Configuration::get('KHIPU_MINUTES_TIMEOUT');

            // Va después de refrescar las credenciales: la lista de medios se
            // consulta con las vigentes. Igual que `embedded`, una lista vacía
            // (todas desmarcadas) solo se guarda si el campo se mostró.
            // Sin lista de la cuenta (Khipu no respondió) no se guarda nada:
            // normalizarla contra una lista vacía borraría la selección.
            //
            // Con otra cuenta la selección enviada no vale: se descartan la
            // guardada y los revisados. La página que se abre al guardar muestra
            // los medios de la cuenta nueva, que pasan a revisados y habilitados
            // (ver getReviewedMethodIds()).
            if ($credentialsChanged) {
                Configuration::deleteByName('KHIPU_ENABLED_METHODS');
                Configuration::deleteByName('KHIPU_REVIEWED_METHODS');
            }
            $accountMethods = $this->getAccountMethods();
            $accountIds = KhipuMethods::accountMethodIds($accountMethods);
            if (!$credentialsChanged && Tools::getIsset('enabledMethods_present') && count($accountIds) > 0) {
                // Solo cuenta como revisado lo que el formulario mostró
                // (shownMethods): un medio que llegó a la cuenta después de
                // abrir la página sigue como nuevo.
                $reviewed = $this->getReviewedMethodIds($accountMethods);
                Configuration::updateValue(
                    'KHIPU_ENABLED_METHODS',
                    json_encode(KhipuMethods::selectionToSave(
                        Tools::getValue('enabledMethods'),
                        Tools::getValue('shownMethods'),
                        $accountIds,
                        Configuration::get('KHIPU_ENABLED_METHODS'),
                        $reviewed
                    ))
                );
                Configuration::updateValue(
                    'KHIPU_REVIEWED_METHODS',
                    json_encode(KhipuMethods::mergeReviewed($reviewed, Tools::getValue('shownMethods'), $accountIds))
                );
            }
        }

        $shopDomainSsl = Tools::getShopDomainSsl(true, true);

        $wallet = $this->getWalletState(true);
        $walletBalanceDisplay = '';
        if (null !== $wallet['balance']) {
            $idCurrency = ('' !== $wallet['currency'])
                ? (int) Currency::getIdByIsoCode($wallet['currency'])
                : 0;
            if (!$idCurrency) {
                $idCurrency = (int) Configuration::get('PS_CURRENCY_DEFAULT');
            }
            $walletBalanceDisplay = Tools::displayPrice((float) $wallet['balance'], new Currency($idCurrency));
        }

        $accountMethods = $this->getAccountMethods();
        $savedMethods = Configuration::get('KHIPU_ENABLED_METHODS');
        $reviewedMethods = $this->getReviewedMethodIds($accountMethods);
        $accountMethodsList = array();
        foreach (KhipuMethods::accountMethodIds($accountMethods) as $methodId) {
            $isNew = KhipuMethods::isNew($methodId, $reviewedMethods);
            $accountMethodsList[] = array(
                'id' => $methodId,
                'label' => KhipuMethods::label($methodId),
                // Un medio nuevo nunca viene marcado: se habilita a mano.
                'checked' => !$isNew && KhipuMethods::isSelected($methodId, $savedMethods),
                'is_new' => $isNew,
            );
        }

        $params = array(
            'post_url' => $_SERVER['REQUEST_URI'],
            'data_merchantid' => $this->merchantID,
            // La API Key y la llave secreta nunca viajan a la página: el campo
            // muestra la máscara (o vacío si no hay una guardada).
            'data_apikey_display' => KhipuCredentials::display($this->apiKey),
            'data_secretcode_display' => KhipuCredentials::display($this->secretCode),
            'data_apikey_set' => '' !== trim((string) $this->apiKey),
            'data_minutesTimeout' => $this->minutesTimeout,
            'data_refundOrderState' => Configuration::get('KHIPU_REFUND_ORDER_STATE'),
            'data_title' => $this->getTitle(),
            'data_description' => $this->getDescription(),
            'data_embedded' => $this->isEmbeddedEnabled(),
            'embedded_available' => KhipuMethods::embeddedAvailable($accountMethods, $reviewedMethods),
            'account_methods' => $accountMethodsList,
            // Hay credenciales pero no hay lista (ni buena anterior): la
            // plantilla avisa en vez de mostrar una lista vacía sin explicar.
            'account_methods_error' => (null === $accountMethods) && $this->apiKey && $this->merchantID ? true : false,
            'wallet' => $wallet,
            'wallet_balance_display' => $walletBalanceDisplay,
            'version' => $this->version,
            'api_version' => $this->apiVersion,
            'img_header' => $shopDomainSsl . __PS_BASE_URI__ . "modules/{$this->name}/logo.png"
        );

        $this->context->smarty->assign($params);

        return $this->display($this->name, 'views/templates/admin/config.tpl');
    }

    /**
     * Validate an order in database
     * Function called from a payment module
     *
     * @param int $id_cart
     * @param int $id_order_state
     * @param float $amount_paid Amount really paid by customer (in the default currency)
     * @param string $payment_method Payment method (eg. 'Credit card')
     * @param null $message Message to attach to order
     * @param array $extra_vars
     * @param null $currency_special
     * @param bool $dont_touch_amount
     * @param bool $secure_key
     * @param Shop $shop
     *
     * @return bool
     * @throws PrestaShopException
     */
    public function validateOrder($id_cart, $id_order_state, $amount_paid, $payment_method = 'Unknown',
                                  $message = null, $extra_vars = array(), $currency_special = null, $dont_touch_amount = false,
                                  $secure_key = false, Shop $shop = null, ?string $order_reference = null)
    {
        if (self::DEBUG_MODE) {
            PrestaShopLogger::addLog('PaymentModule::validateOrder - Function called', 1, null, 'Cart', (int)$id_cart, true);
        }

        if (!isset($this->context)) {
            $this->context = Context::getContext();
        }
        $this->context->cart = new Cart((int)$id_cart);
        $this->context->customer = new Customer((int)$this->context->cart->id_customer);
        // The tax cart is loaded before the customer so re-cache the tax calculation method
        $this->context->cart->setTaxCalculationMethod();

        $this->context->language = new Language((int)$this->context->cart->id_lang);
        $this->context->shop = ($shop ? $shop : new Shop((int)$this->context->cart->id_shop));
        ShopUrl::resetMainDomainCache();
        $id_currency = $currency_special ? (int)$currency_special : (int)$this->context->cart->id_currency;
        $this->context->currency = new Currency((int)$id_currency, null, (int)$this->context->shop->id);
        if (Configuration::get('PS_TAX_ADDRESS_TYPE') == 'id_address_delivery') {
            $context_country = $this->context->country;
        }

        $order_status = new OrderState((int)$id_order_state, (int)$this->context->language->id);
        if (!Validate::isLoadedObject($order_status)) {
            PrestaShopLogger::addLog('PaymentModule::validateOrder - Order Status cannot be loaded', 3, null, 'Cart', (int)$id_cart, true);
            throw new PrestaShopException('Can\'t load Order status');
        }

        if (!$this->active) {
            PrestaShopLogger::addLog('PaymentModule::validateOrder - Module is not active', 3, null, 'Cart', (int)$id_cart, true);
            die(Tools::displayError());
        }

        // Does order already exists ?
        if (Validate::isLoadedObject($this->context->cart) && $this->context->cart->OrderExists() == false) {
            if ($secure_key !== false && $secure_key != $this->context->cart->secure_key) {
                PrestaShopLogger::addLog('PaymentModule::validateOrder - Secure key does not match', 3, null, 'Cart', (int)$id_cart, true);
                die(Tools::displayError());
            }

            // For each package, generate an order
            $delivery_option_list = $this->context->cart->getDeliveryOptionList();
            $package_list = $this->context->cart->getPackageList();
            $cart_delivery_option = $this->context->cart->getDeliveryOption();

            // If some delivery options are not defined, or not valid, use the first valid option
            foreach ($delivery_option_list as $id_address => $package) {
                if (!isset($cart_delivery_option[$id_address]) || !array_key_exists($cart_delivery_option[$id_address], $package)) {
                    foreach ($package as $key => $val) {
                        $cart_delivery_option[$id_address] = $key;
                        break;
                    }
                }
            }

            $order_list = array();
            $order_detail_list = array();

            do {
                $reference = Order::generateReference();
            } while (Order::getByReference($reference)->count());

            $this->currentOrderReference = $reference;

            $cart_total_paid = (float)Tools::ps_round((float)$this->context->cart->getOrderTotal(true, Cart::BOTH), 2);

            foreach ($cart_delivery_option as $id_address => $key_carriers) {
                foreach ($delivery_option_list[$id_address][$key_carriers]['carrier_list'] as $id_carrier => $data) {
                    foreach ($data['package_list'] as $id_package) {
                        // Rewrite the id_warehouse
                        $package_list[$id_address][$id_package]['id_warehouse'] = (int)$this->context->cart->getPackageIdWarehouse($package_list[$id_address][$id_package], (int)$id_carrier);
                        $package_list[$id_address][$id_package]['id_carrier'] = $id_carrier;
                    }
                }
            }
            // Make sure CartRule caches are empty
            CartRule::cleanCache();
            $cart_rules = $this->context->cart->getCartRules();
            foreach ($cart_rules as $cart_rule) {
                if (($rule = new CartRule((int)$cart_rule['obj']->id)) && Validate::isLoadedObject($rule)) {
                    if ($error = $rule->checkValidity($this->context, true, true)) {
                        $this->context->cart->removeCartRule((int)$rule->id);
                        if (isset($this->context->cookie) && isset($this->context->cookie->id_customer) && $this->context->cookie->id_customer && !empty($rule->code)) {
                            Tools::redirect('index.php?controller=order&submitAddDiscount=1&discount_name=' . urlencode($rule->code));
                        } else {
                            $rule_name = isset($rule->name[(int)$this->context->cart->id_lang]) ? $rule->name[(int)$this->context->cart->id_lang] : $rule->code;
                            $error = $this->trans('The cart rule named "%1s" (ID %2s) used in this cart is not valid and has been withdrawn from cart', array($rule_name, (int)$rule->id), 'Admin.Payment.Notification');
                            PrestaShopLogger::addLog($error, 3, '0000002', 'Cart', (int)$this->context->cart->id);
                        }
                    }
                }
            }

            foreach ($package_list as $id_address => $packageByAddress) {
                foreach ($packageByAddress as $id_package => $package) {
                    /** @var Order $order */
                    $order = new Order();
                    $order->product_list = $package['product_list'];

                    if (Configuration::get('PS_TAX_ADDRESS_TYPE') == 'id_address_delivery') {
                        $address = new Address((int)$id_address);
                        $this->context->country = new Country((int)$address->id_country, (int)$this->context->cart->id_lang);
                        if (!$this->context->country->active) {
                            throw new PrestaShopException('The delivery address country is not active.');
                        }
                    }

                    $carrier = null;
                    if (!$this->context->cart->isVirtualCart() && isset($package['id_carrier'])) {
                        $carrier = new Carrier((int)$package['id_carrier'], (int)$this->context->cart->id_lang);
                        $order->id_carrier = (int)$carrier->id;
                        $id_carrier = (int)$carrier->id;
                    } else {
                        $order->id_carrier = 0;
                        $id_carrier = 0;
                    }

                    $order->id_customer = (int)$this->context->cart->id_customer;
                    $order->id_address_invoice = (int)$this->context->cart->id_address_invoice;
                    $order->id_address_delivery = (int)$id_address;
                    $order->id_currency = $this->context->currency->id;
                    $order->id_lang = (int)$this->context->cart->id_lang;
                    $order->id_cart = (int)$this->context->cart->id;
                    $order->reference = $reference;
                    $order->id_shop = (int)$this->context->shop->id;
                    $order->id_shop_group = (int)$this->context->shop->id_shop_group;

                    $order->secure_key = ($secure_key ? pSQL($secure_key) : pSQL($this->context->customer->secure_key));
                    $order->payment = $payment_method;
                    if (isset($this->name)) {
                        $order->module = $this->name;
                    }
                    $order->recyclable = $this->context->cart->recyclable;
                    $order->gift = (int)$this->context->cart->gift;
                    $order->gift_message = $this->context->cart->gift_message;
                    $order->mobile_theme = $this->context->cart->mobile_theme;
                    $order->conversion_rate = $this->context->currency->conversion_rate;
                    $amount_paid = !$dont_touch_amount ? Tools::ps_round((float)$amount_paid, 2) : $amount_paid;
                    $order->total_paid_real = 0;

                    $order->total_products = (float)$this->context->cart->getOrderTotal(false, Cart::ONLY_PRODUCTS, $order->product_list, $id_carrier);
                    $order->total_products_wt = (float)$this->context->cart->getOrderTotal(true, Cart::ONLY_PRODUCTS, $order->product_list, $id_carrier);
                    $order->total_discounts_tax_excl = (float)abs($this->context->cart->getOrderTotal(false, Cart::ONLY_DISCOUNTS, $order->product_list, $id_carrier));
                    $order->total_discounts_tax_incl = (float)abs($this->context->cart->getOrderTotal(true, Cart::ONLY_DISCOUNTS, $order->product_list, $id_carrier));
                    $order->total_discounts = $order->total_discounts_tax_incl;

                    $order->total_shipping_tax_excl = (float)$this->context->cart->getPackageShippingCost((int)$id_carrier, false, null, $order->product_list);
                    $order->total_shipping_tax_incl = (float)$this->context->cart->getPackageShippingCost((int)$id_carrier, true, null, $order->product_list);
                    $order->total_shipping = $order->total_shipping_tax_incl;

                    if (!is_null($carrier) && Validate::isLoadedObject($carrier)) {
                        $order->carrier_tax_rate = $carrier->getTaxesRate(new Address((int)$this->context->cart->{Configuration::get('PS_TAX_ADDRESS_TYPE')}));
                    }

                    $order->total_wrapping_tax_excl = (float)abs($this->context->cart->getOrderTotal(false, Cart::ONLY_WRAPPING, $order->product_list, $id_carrier));
                    $order->total_wrapping_tax_incl = (float)abs($this->context->cart->getOrderTotal(true, Cart::ONLY_WRAPPING, $order->product_list, $id_carrier));
                    $order->total_wrapping = $order->total_wrapping_tax_incl;

                    $order->total_paid_tax_excl = (float)Tools::ps_round((float)$this->context->cart->getOrderTotal(false, Cart::BOTH, $order->product_list, $id_carrier), _PS_PRICE_COMPUTE_PRECISION_);
                    $order->total_paid_tax_incl = (float)Tools::ps_round((float)$this->context->cart->getOrderTotal(true, Cart::BOTH, $order->product_list, $id_carrier), _PS_PRICE_COMPUTE_PRECISION_);
                    $order->total_paid = $order->total_paid_tax_incl;
                    $order->round_mode = Configuration::get('PS_PRICE_ROUND_MODE');
                    $order->round_type = Configuration::get('PS_ROUND_TYPE');

                    $order->invoice_date = '0000-00-00 00:00:00';
                    $order->delivery_date = '0000-00-00 00:00:00';

                    if (self::DEBUG_MODE) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - Order is about to be added', 1, null, 'Cart', (int)$id_cart, true);
                    }

                    // Creating order
                    $result = $order->add();

                    if (!$result) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - Order cannot be created', 3, null, 'Cart', (int)$id_cart, true);
                        throw new PrestaShopException('Can\'t save Order');
                    }

                    // Amount paid by customer is not the right one -> Status = payment error
                    // We don't use the following condition to avoid the float precision issues : http://www.php.net/manual/en/language.types.float.php
                    // if ($order->total_paid != $order->total_paid_real)
                    // We use number_format in order to compare two string
                    if ($order_status->logable && number_format($cart_total_paid, _PS_PRICE_COMPUTE_PRECISION_) != number_format($amount_paid, _PS_PRICE_COMPUTE_PRECISION_)) {
                        $id_order_state = Configuration::get('PS_OS_ERROR');
                    }

                    $order_list[] = $order;

                    if (self::DEBUG_MODE) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - OrderDetail is about to be added', 1, null, 'Cart', (int)$id_cart, true);
                    }

                    // Insert new Order detail list using cart for the current order
                    $order_detail = new OrderDetail(null, null, $this->context);
                    $order_detail->createList($order, $this->context->cart, $id_order_state, $order->product_list, 0, true, $package_list[$id_address][$id_package]['id_warehouse']);
                    $order_detail_list[] = $order_detail;

                    if (self::DEBUG_MODE) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - OrderCarrier is about to be added', 1, null, 'Cart', (int)$id_cart, true);
                    }

                    // Adding an entry in order_carrier table
                    if (!is_null($carrier)) {
                        $order_carrier = new OrderCarrier();
                        $order_carrier->id_order = (int)$order->id;
                        $order_carrier->id_carrier = (int)$id_carrier;
                        $order_carrier->weight = (float)$order->getTotalWeight();
                        $order_carrier->shipping_cost_tax_excl = (float)$order->total_shipping_tax_excl;
                        $order_carrier->shipping_cost_tax_incl = (float)$order->total_shipping_tax_incl;
                        $order_carrier->add();
                    }
                }
            }

            // The country can only change if the address used for the calculation is the delivery address, and if multi-shipping is activated
            if (Configuration::get('PS_TAX_ADDRESS_TYPE') == 'id_address_delivery') {
                $this->context->country = $context_country;
            }

            if (!$this->context->country->active) {
                PrestaShopLogger::addLog('PaymentModule::validateOrder - Country is not active', 3, null, 'Cart', (int)$id_cart, true);
                throw new PrestaShopException('The order address country is not active.');
            }

            if (self::DEBUG_MODE) {
                PrestaShopLogger::addLog('PaymentModule::validateOrder - Payment is about to be added', 1, null, 'Cart', (int)$id_cart, true);
            }

            // Register Payment only if the order status validate the order
            if ($order_status->logable) {
                // $order is the last order loop in the foreach
                // The method addOrderPayment of the class Order make a create a paymentOrder
                // linked to the order reference and not to the order id
                if (isset($extra_vars['transaction_id'])) {
                    $transaction_id = $extra_vars['transaction_id'];
                } else {
                    $transaction_id = null;
                }

                if (!$order->addOrderPayment($amount_paid, null, $transaction_id)) {
                    PrestaShopLogger::addLog('PaymentModule::validateOrder - Cannot save Order Payment', 3, null, 'Cart', (int)$id_cart, true);
                    throw new PrestaShopException('Can\'t save Order Payment');
                }
            }

            // Next !
            $only_one_gift = false;
            $cart_rule_used = array();
            $products = $this->context->cart->getProducts();

            // Make sure CartRule caches are empty
            CartRule::cleanCache();
            foreach ($order_detail_list as $key => $order_detail) {
                /** @var OrderDetail $order_detail */

                $order = $order_list[$key];
                if (isset($order->id)) {
                    if (!$secure_key) {
                        $message .= '<br />' . $this->trans('Warning: the secure key is empty, check your payment account before validation', array(), 'Admin.Payment.Notification');
                    }
                    // Optional message to attach to this order
                    if (isset($message) & !empty($message)) {
                        $msg = new Message();
                        $message = strip_tags($message, '<br>');
                        if (Validate::isCleanHtml($message)) {
                            if (self::DEBUG_MODE) {
                                PrestaShopLogger::addLog('PaymentModule::validateOrder - Message is about to be added', 1, null, 'Cart', (int)$id_cart, true);
                            }
                            $msg->message = $message;
                            $msg->id_cart = (int)$id_cart;
                            $msg->id_customer = (int)($order->id_customer);
                            $msg->id_order = (int)$order->id;
                            $msg->private = 1;
                            $msg->add();
                        }
                    }

                    // Insert new Order detail list using cart for the current order
                    //$orderDetail = new OrderDetail(null, null, $this->context);
                    //$orderDetail->createList($order, $this->context->cart, $id_order_state);

                    // Construct order detail table for the email
                    $products_list = '';
                    $virtual_product = true;

                    $product_var_tpl_list = array();
                    foreach ($order->product_list as $product) {
                        $price = Product::getPriceStatic((int)$product['id_product'], false, ($product['id_product_attribute'] ? (int)$product['id_product_attribute'] : null), 6, null, false, true, $product['cart_quantity'], false, (int)$order->id_customer, (int)$order->id_cart, (int)$order->{Configuration::get('PS_TAX_ADDRESS_TYPE')}, $specific_price, true, true, null, true, $product['id_customization']);
                        $price_wt = Product::getPriceStatic((int)$product['id_product'], true, ($product['id_product_attribute'] ? (int)$product['id_product_attribute'] : null), 2, null, false, true, $product['cart_quantity'], false, (int)$order->id_customer, (int)$order->id_cart, (int)$order->{Configuration::get('PS_TAX_ADDRESS_TYPE')}, $specific_price, true, true, null, true, $product['id_customization']);

                        $product_price = Product::getTaxCalculationMethod() == PS_TAX_EXC ? Tools::ps_round($price, 2) : $price_wt;

                        $product_var_tpl = array(
                            'id_product' => $product['id_product'],
                            'reference' => $product['reference'],
                            'name' => $product['name'] . (isset($product['attributes']) ? ' - ' . $product['attributes'] : ''),
                            'price' => Tools::displayPrice($product_price * $product['quantity'], $this->context->currency, false),
                            'quantity' => $product['quantity'],
                            'customization' => array()
                        );

                        if (isset($product['price']) && $product['price']) {
                            $product_var_tpl['unit_price'] = Tools::displayPrice($product['price'], $this->context->currency, false);
                            $product_var_tpl['unit_price_full'] = Tools::displayPrice($product['price'], $this->context->currency, false)
                                . ' ' . $product['unity'];
                        } else {
                            $product_var_tpl['unit_price'] = $product_var_tpl['unit_price_full'] = '';
                        }

                        $customized_datas = Product::getAllCustomizedDatas((int)$order->id_cart, null, true, null, (int)$product['id_customization']);
                        if (isset($customized_datas[$product['id_product']][$product['id_product_attribute']])) {
                            $product_var_tpl['customization'] = array();
                            foreach ($customized_datas[$product['id_product']][$product['id_product_attribute']][$order->id_address_delivery] as $customization) {
                                $customization_text = '';
                                if (isset($customization['datas'][Product::CUSTOMIZE_TEXTFIELD])) {
                                    foreach ($customization['datas'][Product::CUSTOMIZE_TEXTFIELD] as $text) {
                                        $customization_text .= '<strong>' . $text['name'] . '</strong>: ' . $text['value'] . '<br />';
                                    }
                                }

                                if (isset($customization['datas'][Product::CUSTOMIZE_FILE])) {
                                    $customization_text .= $this->trans('%d image(s)', array(count($customization['datas'][Product::CUSTOMIZE_FILE])), 'Admin.Payment.Notification') . '<br />';
                                }

                                $customization_quantity = (int)$customization['quantity'];

                                $product_var_tpl['customization'][] = array(
                                    'customization_text' => $customization_text,
                                    'customization_quantity' => $customization_quantity,
                                    'quantity' => Tools::displayPrice($customization_quantity * $product_price, $this->context->currency, false)
                                );
                            }
                        }

                        $product_var_tpl_list[] = $product_var_tpl;
                        // Check if is not a virutal product for the displaying of shipping
                        if (!$product['is_virtual']) {
                            $virtual_product &= false;
                        }
                    } // end foreach ($products)

                    $product_list_txt = '';
                    $product_list_html = '';
                    if (count($product_var_tpl_list) > 0) {
                        $product_list_txt = $this->getEmailTemplateContent('order_conf_product_list.txt', Mail::TYPE_TEXT, $product_var_tpl_list);
                        $product_list_html = $this->getEmailTemplateContent('order_conf_product_list.tpl', Mail::TYPE_HTML, $product_var_tpl_list);
                    }

                    $cart_rules_list = array();
                    $total_reduction_value_ti = 0;
                    $total_reduction_value_tex = 0;
                    foreach ($cart_rules as $cart_rule) {
                        $package = array('id_carrier' => $order->id_carrier, 'id_address' => $order->id_address_delivery, 'products' => $order->product_list);
                        $values = array(
                            'tax_incl' => $cart_rule['obj']->getContextualValue(true, $this->context, CartRule::FILTER_ACTION_ALL_NOCAP, $package),
                            'tax_excl' => $cart_rule['obj']->getContextualValue(false, $this->context, CartRule::FILTER_ACTION_ALL_NOCAP, $package)
                        );

                        // If the reduction is not applicable to this order, then continue with the next one
                        if (!$values['tax_excl']) {
                            continue;
                        }

                        // IF
                        //  This is not multi-shipping
                        //  The value of the voucher is greater than the total of the order
                        //  Partial use is allowed
                        //  This is an "amount" reduction, not a reduction in % or a gift
                        // THEN
                        //  The voucher is cloned with a new value corresponding to the remainder
                        if (count($order_list) == 1 && $values['tax_incl'] > ($order->total_products_wt - $total_reduction_value_ti) && $cart_rule['obj']->partial_use == 1 && $cart_rule['obj']->reduction_amount > 0) {
                            // Create a new voucher from the original
                            $voucher = new CartRule((int)$cart_rule['obj']->id); // We need to instantiate the CartRule without lang parameter to allow saving it
                            unset($voucher->id);

                            // Set a new voucher code
                            $voucher->code = empty($voucher->code) ? substr(md5($order->id . '-' . $order->id_customer . '-' . $cart_rule['obj']->id), 0, 16) : $voucher->code . '-2';
                            if (preg_match('/\-([0-9]{1,2})\-([0-9]{1,2})$/', $voucher->code, $matches) && $matches[1] == $matches[2]) {
                                $voucher->code = preg_replace('/' . $matches[0] . '$/', '-' . (intval($matches[1]) + 1), $voucher->code);
                            }

                            // Set the new voucher value
                            if ($voucher->reduction_tax) {
                                $voucher->reduction_amount = ($total_reduction_value_ti + $values['tax_incl']) - $order->total_products_wt;

                                // Add total shipping amout only if reduction amount > total shipping
                                if ($voucher->free_shipping == 1 && $voucher->reduction_amount >= $order->total_shipping_tax_incl) {
                                    $voucher->reduction_amount -= $order->total_shipping_tax_incl;
                                }
                            } else {
                                $voucher->reduction_amount = ($total_reduction_value_tex + $values['tax_excl']) - $order->total_products;

                                // Add total shipping amout only if reduction amount > total shipping
                                if ($voucher->free_shipping == 1 && $voucher->reduction_amount >= $order->total_shipping_tax_excl) {
                                    $voucher->reduction_amount -= $order->total_shipping_tax_excl;
                                }
                            }
                            if ($voucher->reduction_amount <= 0) {
                                continue;
                            }

                            if ($this->context->customer->isGuest()) {
                                $voucher->id_customer = 0;
                            } else {
                                $voucher->id_customer = $order->id_customer;
                            }

                            $voucher->quantity = 1;
                            $voucher->reduction_currency = $order->id_currency;
                            $voucher->quantity_per_user = 1;
                            $voucher->free_shipping = 0;
                            if ($voucher->add()) {
                                // If the voucher has conditions, they are now copied to the new voucher
                                CartRule::copyConditions($cart_rule['obj']->id, $voucher->id);
                                $orderLanguage = new Language((int)$order->id_lang);

                                $params = array(
                                    '{voucher_amount}' => Tools::displayPrice($voucher->reduction_amount, $this->context->currency, false),
                                    '{voucher_num}' => $voucher->code,
                                    '{firstname}' => $this->context->customer->firstname,
                                    '{lastname}' => $this->context->customer->lastname,
                                    '{id_order}' => $order->reference,
                                    '{order_name}' => $order->getUniqReference()
                                );
                                Mail::Send(
                                    (int)$order->id_lang,
                                    'voucher',
                                    Context::getContext()->getTranslator()->trans(
                                        'New voucher for your order %s',
                                        array($order->reference),
                                        'Emails.Subject',
                                        $orderLanguage->locale
                                    ),
                                    $params,
                                    $this->context->customer->email,
                                    $this->context->customer->firstname . ' ' . $this->context->customer->lastname,
                                    null, null, null, null, _PS_MAIL_DIR_, false, (int)$order->id_shop
                                );
                            }

                            $values['tax_incl'] = $order->total_products_wt - $total_reduction_value_ti;
                            $values['tax_excl'] = $order->total_products - $total_reduction_value_tex;
                        }
                        $total_reduction_value_ti += $values['tax_incl'];
                        $total_reduction_value_tex += $values['tax_excl'];

                        $order->addCartRule($cart_rule['obj']->id, $cart_rule['obj']->name, $values, 0, $cart_rule['obj']->free_shipping);

                        if ($id_order_state != Configuration::get('PS_OS_ERROR') && $id_order_state != Configuration::get('PS_OS_CANCELED') && !in_array($cart_rule['obj']->id, $cart_rule_used)) {
                            $cart_rule_used[] = $cart_rule['obj']->id;

                            // Create a new instance of Cart Rule without id_lang, in order to update its quantity
                            $cart_rule_to_update = new CartRule((int)$cart_rule['obj']->id);
                            $cart_rule_to_update->quantity = max(0, $cart_rule_to_update->quantity - 1);
                            $cart_rule_to_update->update();
                        }

                        $cart_rules_list[] = array(
                            'voucher_name' => $cart_rule['obj']->name,
                            'voucher_reduction' => ($values['tax_incl'] != 0.00 ? '-' : '') . Tools::displayPrice($values['tax_incl'], $this->context->currency, false)
                        );
                    }

                    $cart_rules_list_txt = '';
                    $cart_rules_list_html = '';
                    if (count($cart_rules_list) > 0) {
                        $cart_rules_list_txt = $this->getEmailTemplateContent('order_conf_cart_rules.txt', Mail::TYPE_TEXT, $cart_rules_list);
                        $cart_rules_list_html = $this->getEmailTemplateContent('order_conf_cart_rules.tpl', Mail::TYPE_HTML, $cart_rules_list);
                    }

                    // Specify order id for message
                    $old_message = Message::getMessageByCartId((int)$this->context->cart->id);
                    if ($old_message && !$old_message['private']) {
                        $update_message = new Message((int)$old_message['id_message']);
                        $update_message->id_order = (int)$order->id;
                        $update_message->update();

                        // Add this message in the customer thread
                        $customer_thread = new CustomerThread();
                        $customer_thread->id_contact = 0;
                        $customer_thread->id_customer = (int)$order->id_customer;
                        $customer_thread->id_shop = (int)$this->context->shop->id;
                        $customer_thread->id_order = (int)$order->id;
                        $customer_thread->id_lang = (int)$this->context->language->id;
                        $customer_thread->email = $this->context->customer->email;
                        $customer_thread->status = 'open';
                        $customer_thread->token = Tools::passwdGen(12);
                        $customer_thread->add();

                        $customer_message = new CustomerMessage();
                        $customer_message->id_customer_thread = $customer_thread->id;
                        $customer_message->id_employee = 0;
                        $customer_message->message = $update_message->message;
                        $customer_message->private = 1;

                        if (!$customer_message->add()) {
                            $this->errors[] = $this->trans('An error occurred while saving message', array(), 'Admin.Payment.Notification');
                        }
                    }

                    if (self::DEBUG_MODE) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - Hook validateOrder is about to be called', 1, null, 'Cart', (int)$id_cart, true);
                    }

                    // Hook validate order
                    Hook::exec('actionValidateOrder', array(
                        'cart' => $this->context->cart,
                        'order' => $order,
                        'customer' => $this->context->customer,
                        'currency' => $this->context->currency,
                        'orderStatus' => $order_status
                    ));

                    foreach ($this->context->cart->getProducts() as $product) {
                        if ($order_status->logable) {
                            ProductSale::addProductSale((int)$product['id_product'], (int)$product['cart_quantity']);
                        }
                    }

                    if (self::DEBUG_MODE) {
                        PrestaShopLogger::addLog('PaymentModule::validateOrder - Order Status is about to be added', 1, null, 'Cart', (int)$id_cart, true);
                    }

                    // Set the order status
                    $new_history = new OrderHistory();
                    $new_history->id_order = (int)$order->id;
                    $new_history->changeIdOrderState((int)$id_order_state, $order, true);
                    $new_history->addWithemail(true, $extra_vars);

                    unset($order_detail);

                    // Order is reloaded because the status just changed
                    $order = new Order((int)$order->id);

                    // Send an e-mail to customer (one order = one email)
                    if ($id_order_state != Configuration::get('PS_OS_ERROR') && $id_order_state != Configuration::get('PS_OS_CANCELED') && $this->context->customer->id) {
                        $invoice = new Address((int)$order->id_address_invoice);
                        $delivery = new Address((int)$order->id_address_delivery);
                        $delivery_state = $delivery->id_state ? new State((int)$delivery->id_state) : false;
                        $invoice_state = $invoice->id_state ? new State((int)$invoice->id_state) : false;

                        $data = array(
                            '{firstname}' => $this->context->customer->firstname,
                            '{lastname}' => $this->context->customer->lastname,
                            '{email}' => $this->context->customer->email,
                            '{delivery_block_txt}' => $this->_getFormatedAddress($delivery, "\n"),
                            '{invoice_block_txt}' => $this->_getFormatedAddress($invoice, "\n"),
                            '{delivery_block_html}' => $this->_getFormatedAddress($delivery, '<br />', array(
                                'firstname' => '<span style="font-weight:bold;">%s</span>',
                                'lastname' => '<span style="font-weight:bold;">%s</span>'
                            )),
                            '{invoice_block_html}' => $this->_getFormatedAddress($invoice, '<br />', array(
                                'firstname' => '<span style="font-weight:bold;">%s</span>',
                                'lastname' => '<span style="font-weight:bold;">%s</span>'
                            )),
                            '{delivery_company}' => $delivery->company,
                            '{delivery_firstname}' => $delivery->firstname,
                            '{delivery_lastname}' => $delivery->lastname,
                            '{delivery_address1}' => $delivery->address1,
                            '{delivery_address2}' => $delivery->address2,
                            '{delivery_city}' => $delivery->city,
                            '{delivery_postal_code}' => $delivery->postcode,
                            '{delivery_country}' => $delivery->country,
                            '{delivery_state}' => $delivery->id_state ? $delivery_state->name : '',
                            '{delivery_phone}' => ($delivery->phone) ? $delivery->phone : $delivery->phone_mobile,
                            '{delivery_other}' => $delivery->other,
                            '{invoice_company}' => $invoice->company,
                            '{invoice_vat_number}' => $invoice->vat_number,
                            '{invoice_firstname}' => $invoice->firstname,
                            '{invoice_lastname}' => $invoice->lastname,
                            '{invoice_address2}' => $invoice->address2,
                            '{invoice_address1}' => $invoice->address1,
                            '{invoice_city}' => $invoice->city,
                            '{invoice_postal_code}' => $invoice->postcode,
                            '{invoice_country}' => $invoice->country,
                            '{invoice_state}' => $invoice->id_state ? $invoice_state->name : '',
                            '{invoice_phone}' => ($invoice->phone) ? $invoice->phone : $invoice->phone_mobile,
                            '{invoice_other}' => $invoice->other,
                            '{order_name}' => $order->getUniqReference(),
                            '{date}' => Tools::displayDate(date('Y-m-d H:i:s'), null, 1),
                            '{carrier}' => ($virtual_product || !isset($carrier->name)) ? $this->trans('No carrier', array(), 'Admin.Payment.Notification') : $carrier->name,
                            '{payment}' => Tools::substr($order->payment, 0, 255),
                            '{products}' => $product_list_html,
                            '{products_txt}' => $product_list_txt,
                            '{discounts}' => $cart_rules_list_html,
                            '{discounts_txt}' => $cart_rules_list_txt,
                            '{total_paid}' => Tools::displayPrice($order->total_paid, $this->context->currency, false),
                            '{total_products}' => Tools::displayPrice(Product::getTaxCalculationMethod() == PS_TAX_EXC ? $order->total_products : $order->total_products_wt, $this->context->currency, false),
                            '{total_discounts}' => Tools::displayPrice($order->total_discounts, $this->context->currency, false),
                            '{total_shipping}' => Tools::displayPrice($order->total_shipping, $this->context->currency, false),
                            '{total_wrapping}' => Tools::displayPrice($order->total_wrapping, $this->context->currency, false),
                            '{total_tax_paid}' => Tools::displayPrice(($order->total_products_wt - $order->total_products) + ($order->total_shipping_tax_incl - $order->total_shipping_tax_excl), $this->context->currency, false));

                        if (is_array($extra_vars)) {
                            $data = array_merge($data, $extra_vars);
                        }

                        // Join PDF invoice
                        if ((int)Configuration::get('PS_INVOICE') && $order_status->invoice && $order->invoice_number) {
                            $order_invoice_list = $order->getInvoicesCollection();
                            Hook::exec('actionPDFInvoiceRender', array('order_invoice_list' => $order_invoice_list));
                            $pdf = new PDF($order_invoice_list, PDF::TEMPLATE_INVOICE, $this->context->smarty);
                            $file_attachement['content'] = $pdf->render(false);
                            $file_attachement['name'] = Configuration::get('PS_INVOICE_PREFIX', (int)$order->id_lang, null, $order->id_shop) . sprintf('%06d', $order->invoice_number) . '.pdf';
                            $file_attachement['mime'] = 'application/pdf';
                        } else {
                            $file_attachement = null;
                        }

                        if (self::DEBUG_MODE) {
                            PrestaShopLogger::addLog('PaymentModule::validateOrder - Mail is about to be sent', 1, null, 'Cart', (int)$id_cart, true);
                        }

                        $orderLanguage = new Language((int)$order->id_lang);

                        if ($order_status->send_email && Validate::isEmail($this->context->customer->email)) {
                            Mail::Send(
                                (int)$order->id_lang,
                                'order_conf',
                                Context::getContext()->getTranslator()->trans(
                                    'Order confirmation',
                                    array(),
                                    'Emails.Subject',
                                    $orderLanguage->locale
                                ),
                                $data,
                                $this->context->customer->email,
                                $this->context->customer->firstname . ' ' . $this->context->customer->lastname,
                                null,
                                null,
                                $file_attachement,
                                null, _PS_MAIL_DIR_, false, (int)$order->id_shop
                            );
                        }
                    }

                    // updates stock in shops
                    if (Configuration::get('PS_ADVANCED_STOCK_MANAGEMENT')) {
                        $product_list = $order->getProducts();
                        foreach ($product_list as $product) {
                            // if the available quantities depends on the physical stock
                            if (StockAvailable::dependsOnStock($product['product_id'])) {
                                // synchronizes
                                StockAvailable::synchronize($product['product_id'], $order->id_shop);
                            }
                        }
                    }

                    $order->updateOrderDetailTax();

                    // sync all stock
                    (new StockManager())->updatePhysicalProductQuantity(
                        (int)$order->id_shop,
                        (int)Configuration::get('PS_OS_ERROR'),
                        (int)Configuration::get('PS_OS_CANCELED'),
                        null,
                        (int)$order->id
                    );
                } else {
                    $error = $this->trans('Order creation failed', array(), 'Admin.Payment.Notification');
                    PrestaShopLogger::addLog($error, 4, '0000002', 'Cart', intval($order->id_cart));
                    die($error);
                }
            } // End foreach $order_detail_list

            // Use the last order as currentOrder
            if (isset($order) && $order->id) {
                $this->currentOrder = (int)$order->id;
            }

            if (self::DEBUG_MODE) {
                PrestaShopLogger::addLog('PaymentModule::validateOrder - End of validateOrder', 1, null, 'Cart', (int)$id_cart, true);
            }

            return true;
        } else {
            $error = $this->trans('Cart cannot be loaded or an order has already been placed using this cart', array(), 'Admin.Payment.Notification');
            PrestaShopLogger::addLog($error, 4, '0000001', 'Cart', intval($this->context->cart->id));
            die($error);
        }
    }


    public function setCurrentOrderState($order, $id_order_state)
    {
        $history = new OrderHistory();
        $history->id_order = (int)$order->id;
        $history->changeIdOrderState((int)$id_order_state, $order);
        $res = Db::getInstance()->getRow('SELECT `invoice_number`, `invoice_date`, `delivery_number`, `delivery_date` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int)$order->id);
        $order->invoice_date = $res['invoice_date'];
        $order->invoice_number = $res['invoice_number'];
        $order->delivery_date = $res['delivery_date'];
        $order->delivery_number = $res['delivery_number'];
        $order->update();

        $history->add();
    }
}
