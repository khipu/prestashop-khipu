<?php
/**
 * Diferencias del core entre PrestaShop 1.7.0 y 9 que el módulo necesita
 * salvar: la precisión de cálculo de precios y el formato de un precio.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class KhipuCompat
{
    /**
     * Decimales con los que el core calcula precios.
     *
     * Hasta PrestaShop 8 es la constante _PS_PRICE_COMPUTE_PRECISION_;
     * PrestaShop 9 la quitó y la entrega el contexto, según la moneda.
     *
     * @return int
     */
    public static function computePrecision()
    {
        if (defined('_PS_PRICE_COMPUTE_PRECISION_')) {
            return (int) constant('_PS_PRICE_COMPUTE_PRECISION_');
        }
        $context = Context::getContext();
        if (method_exists($context, 'getComputingPrecision')) {
            return (int) $context->getComputingPrecision();
        }

        return 2;
    }

    /**
     * Precio con formato de moneda.
     *
     * Tools::displayPrice() existe hasta PrestaShop 8; PrestaShop 9 lo quitó
     * y formatea con el locale del contexto. Si ninguno responde, devuelve el
     * monto con el código de la moneda antes que dejar el texto vacío.
     *
     * @param float|int|string $price
     * @param Currency|array|int|null $currency Moneda, su id, o null para la del contexto
     * @param Context|null $context
     *
     * @return string
     */
    public static function displayPrice($price, $currency = null, $context = null)
    {
        if (method_exists('Tools', 'displayPrice')) {
            return Tools::displayPrice($price, $currency, false, $context);
        }
        if (!$context) {
            $context = Context::getContext();
        }
        $iso = self::currencyIso($currency, $context);
        try {
            return (string) Tools::getContextLocale($context)->formatPrice((float) $price, $iso);
        } catch (Throwable $e) {
            return self::plainAmount($price, $iso);
        }
    }

    /**
     * Fecha y hora con el formato del idioma.
     *
     * Tools::displayDate() recibía el idioma como segundo argumento hasta
     * PrestaShop 1.7 y después solo la bandera de «fecha completa».
     *
     * @param string $date
     *
     * @return string
     */
    public static function displayFullDate($date)
    {
        $method = new ReflectionMethod('Tools', 'displayDate');
        $parameters = $method->getParameters();
        if (isset($parameters[1]) && 'id_lang' === $parameters[1]->getName()) {
            return (string) Tools::displayDate($date, null, true);
        }

        return (string) Tools::displayDate($date, true);
    }

    /**
     * Si la notificación de pago entra por el controlador `notify` y no por
     * el validate.php del módulo.
     *
     * @param string $psVersion
     *
     * @return bool
     */
    public static function notifiesThroughController($psVersion)
    {
        return version_compare((string) $psVersion, '9.0.0', '>=');
    }

    /**
     * Oculta las columnas laterales de una página del front.
     *
     * PrestaShop 9 quitó estas propiedades del controlador; ahí el tema ya
     * decide el diseño y no hay nada que ocultar.
     *
     * @param object $controller
     */
    public static function hideColumns($controller)
    {
        foreach (array('display_column_left', 'display_column_right') as $property) {
            if (property_exists($controller, $property)) {
                $controller->$property = false;
            }
        }
    }

    /**
     * @param Currency|array|int|null $currency
     * @param Context $context
     *
     * @return string
     */
    private static function currencyIso($currency, $context)
    {
        if (is_object($currency) && !empty($currency->iso_code)) {
            return (string) $currency->iso_code;
        }
        if (is_array($currency) && !empty($currency['iso_code'])) {
            return (string) $currency['iso_code'];
        }
        if (is_numeric($currency) && (int) $currency > 0) {
            return (string) Currency::getIsoCodeById((int) $currency);
        }

        return (string) $context->currency->iso_code;
    }

    /**
     * Monto sin ceros sobrantes, seguido del código de la moneda.
     *
     * @param float|int|string $price
     * @param string $iso
     *
     * @return string
     */
    public static function plainAmount($price, $iso)
    {
        $amount = number_format((float) $price, 4, '.', '');
        if (false !== strpos($amount, '.')) {
            $amount = rtrim(rtrim($amount, '0'), '.');
        }

        return trim($amount . ' ' . $iso);
    }
}
