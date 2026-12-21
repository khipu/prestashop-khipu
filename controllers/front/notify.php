<?php
/**
 * Punto de entrada de la notificación de pago de Khipu como controlador del
 * módulo. PrestaShop 9 no sirve los .php sueltos de la carpeta de módulos,
 * así que ahí la notificación entra por esta URL; la lógica es la misma de
 * KhipuPostBack.php.
 *
 * @autor khipu     <support@khipu.com>
 * @copyright       2007-2024 khipu SpA
 * @license         http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'khipupayment/KhipuPostBack.php';

class KhipuPaymentNotifyModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        $notify = new KhipuPostback();
        $notify->init();
        exit;
    }

    /**
     * La notificación es de servidor a servidor: se procesa aunque la tienda
     * esté en mantenimiento, para que un pago hecho antes quede registrado.
     * La firma se verifica igual.
     */
    protected function displayMaintenancePage()
    {
    }

    /**
     * La restricción por país es para visitantes; quien notifica es Khipu.
     */
    protected function displayRestrictedCountryPage()
    {
    }
}
