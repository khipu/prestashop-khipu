<?php
/**
 * 4.5.2 no trae cambios de esquema, hooks ni ajustes que migrar. El ajuste
 * nuevo KHIPU_EXPIRY_PAUSED_UNTIL (pausa del vencimiento automático) lo
 * escribe el módulo cuando hace falta; mientras no exista, no hay pausa.
 *
 * Tampoco se toca KHIPU_EMBEDDED, por decisión: una tienda que tenía Embebido
 * pasa a embeber todo lo que ahora se puede (transferencia simplificada y
 * QR), también si su cuenta solo tiene QR. No se conserva la redirección en
 * ningún caso especial.
 *
 * El archivo existe igual porque KhipuVersionTest exige uno por versión.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param KhipuPayment $module
 *
 * @return bool
 */
function upgrade_module_4_5_2($module)
{
    return true;
}
