<?php

/**
 * API Key y llave secreta en el panel: se muestran enmascaradas.
 *
 * La página del panel nunca lleva la credencial real: el campo muestra
 * MASK si hay una guardada. Al guardar:
 *
 * - Solo asteriscos: el comercio no tocó el campo; vale la guardada.
 * - Un valor nuevo: se guarda sin espacios sobrantes.
 * - Vacío: se guarda vacío, es decir, borra la credencial (es la única
 *   forma de quitarla desde el panel).
 *
 * No depende de PrestaShop.
 */
class KhipuCredentials
{
    const MASK = '******';

    /**
     * @param mixed $value
     *
     * @return bool
     */
    public static function isMasked($value)
    {
        return is_string($value) && 1 === preg_match('/^\*+$/', $value);
    }

    /**
     * Valor que vale para un campo de credencial enviado. null si el campo no
     * vino en el POST (lo manda el otro panel) o no es texto: no se toca.
     *
     * @param mixed $posted
     * @param mixed $saved
     *
     * @return string|null
     */
    public static function effective($posted, $saved)
    {
        if (!is_string($posted)) {
            return null;
        }
        if (self::isMasked(trim($posted))) {
            return trim((string) $saved);
        }

        return trim($posted);
    }

    /**
     * Lo que muestra el campo: la máscara si hay una credencial guardada, o
     * vacío.
     *
     * @param mixed $saved
     *
     * @return string
     */
    public static function display($saved)
    {
        return '' === trim((string) $saved) ? '' : self::MASK;
    }

    /**
     * Resuelve los campos de credenciales de un guardado del panel.
     *
     * Cada valor `posted*` es lo que trajo el POST, o null si el campo no vino.
     * `changed` dice si cambió la cuenta (API Key o ID de cobrador efectivos
     * distintos de los guardados): un guardado con la máscara no cuenta.
     *
     * @return array{apiKey: string|null, secretCode: string|null, merchantID: string|null, changed: bool}
     */
    public static function resolveSubmitted($postedApiKey, $postedSecret, $postedMerchantId, $savedApiKey, $savedSecret, $savedMerchantId)
    {
        $apiKey = self::effective($postedApiKey, $savedApiKey);
        $secret = self::effective($postedSecret, $savedSecret);
        $merchantId = is_string($postedMerchantId) ? trim($postedMerchantId) : null;

        return array(
            'apiKey' => $apiKey,
            'secretCode' => $secret,
            'merchantID' => $merchantId,
            // Se compara con lo guardado sin espacios sobrantes: una credencial
            // guardada con espacios (base editada a mano, versión vieja) y un
            // guardado con la máscara no cuentan como cambio de cuenta.
            'changed' => KhipuMethods::credentialsChanged(
                trim((string) $savedApiKey),
                trim((string) $savedMerchantId),
                $apiKey,
                $merchantId
            ),
        );
    }
}
