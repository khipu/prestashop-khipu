<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 *  @author    khipu<support@khipu.com>
 *  @copyright 2007-2020 khipu SpA
 *  @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

/**
 * Tabla de medios de pago del panel: una fila por medio de la cuenta, con
 * activo, texto del checkout, descripción y modo (embebido o redirección).
 * Reglas:
 * - La lista de medios sigue viva (consulta a Khipu con caché): la tabla
 *   guarda solo lo que configuró el comercio, por id. El orden sale de la
 *   cuenta (KhipuMethods::accountMethodIds()).
 * - El título es el texto completo de la fila del checkout, sin prefijo.
 * - Un medio que desaparece de la cuenta conserva su fila; si vuelve, vuelve
 *   como estaba.
 *
 * Guardada en KHIPU_METHODS_TABLE:
 *   {"merchant_id": "…", "methods": {"ID": {"active": bool, "title": "…",
 *    "description": "…", "mode": "embedded|redirect", "new": true}}}
 * `new` solo existe con true: «Nuevo, sin habilitar» hasta que el comercio
 * guarda el panel con la fila a la vista.
 *
 * No depende de PrestaShop.
 */
class KhipuMethodsTable
{
    const EMBEDDED = 'embedded';
    const REDIRECT = 'redirect';

    /** Largo máximo del texto de la fila y de la descripción. */
    // Límites de lo que se escribe en el panel. Lo ya guardado no se recorta
    // al leerlo: el texto que venía de la 4.5.2 se muestra completo.
    const TITLE_MAX = 120;
    const DESCRIPTION_MAX = 255;

    const DEFAULT_PREFIX = 'Khipu';
    const DEFAULT_DESCRIPTION = 'Paga con tu banco';

    /**
     * Lee la tabla guardada. null si no hay o no se puede leer (no es JSON,
     * no trae `methods`): se trata como si no hubiera tabla.
     *
     * @param mixed $json
     *
     * @return array|null
     */
    public static function decode($json)
    {
        if (!is_string($json) || '' === $json) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['methods']) || !is_array($data['methods'])) {
            return null;
        }

        $methods = array();
        foreach ($data['methods'] as $id => $row) {
            // json_decode deja como entero una clave solo de dígitos.
            $id = is_int($id) ? (string) $id : $id;
            if (!is_string($id) || '' === $id || !is_array($row)) {
                continue;
            }
            $methods[$id] = self::row(
                $id,
                isset($row['active']) && true === $row['active'],
                isset($row['title']) ? $row['title'] : '',
                array_key_exists('description', $row) ? $row['description'] : null,
                isset($row['mode']) ? $row['mode'] : '',
                isset($row['new']) && true === $row['new'],
                false
            );
        }

        return array(
            'merchant_id' => isset($data['merchant_id']) && is_scalar($data['merchant_id']) ? (string) $data['merchant_id'] : '',
            'methods' => $methods,
        );
    }

    /**
     * La tabla que vale como propia de la tienda: una tabla heredada de otra
     * cuenta (multitienda) se trata como si no hubiera tabla, para que la
     * tienda arme la suya desde sus ajustes anteriores.
     *
     * @param array|null $saved      la de decode()
     * @param string     $merchantId cobrador de la tienda
     * @param bool       $inherited  si la tabla leída no es una fila propia de la tienda
     *
     * @return array|null
     */
    public static function ownTable($saved, $merchantId, $inherited)
    {
        return (null !== $saved && $inherited && !self::isFor($saved, $merchantId)) ? null : $saved;
    }

    /**
     * @return string JSON para KHIPU_METHODS_TABLE
     */
    public static function encode(array $table)
    {
        return json_encode(array(
            'merchant_id' => (string) $table['merchant_id'],
            'methods' => (object) $table['methods'],
        ));
    }

    /**
     * Si la tabla es de esa cuenta. Se compara sin espacios sobrantes.
     *
     * @param array|null $table
     * @param string     $merchantId
     *
     * @return bool
     */
    public static function isFor($table, $merchantId)
    {
        return is_array($table) && '' !== trim((string) $merchantId)
            && trim((string) $table['merchant_id']) === trim((string) $merchantId);
    }

    /**
     * Texto por defecto de la fila del checkout: «Khipu - Transferencia simplificada».
     *
     * @param string $methodId
     *
     * @return string
     */
    public static function defaultTitle($methodId)
    {
        return self::DEFAULT_PREFIX . ' - ' . KhipuMethods::label($methodId);
    }

    /**
     * Primera conexión de una cuenta (sin tabla, o tabla de otro Merchant_ID):
     * todas las filas activas, sin marca, con los textos por defecto y
     * embebidas si el medio lo admite.
     *
     * @param array  $accountIds KhipuMethods::accountMethodIds()
     * @param string $merchantId
     *
     * @return array
     */
    public static function firstConnection(array $accountIds, $merchantId)
    {
        $methods = array();
        foreach ($accountIds as $id) {
            $methods[$id] = self::row($id, true, '', null, self::EMBEDDED, false);
        }

        return array('merchant_id' => trim((string) $merchantId), 'methods' => $methods);
    }

    /**
     * Tabla inicial de una tienda que viene de la 4.5.2 o anterior, armada con
     * su configuración para que siga ofreciendo lo mismo, con el mismo texto y
     * en el mismo modo:
     * - activo: la selección de siempre (KhipuMethods::isSelected(): sin lista
     *   guardada, todos);
     * - con lista de revisados, un medio que no está en ella entra nuevo y
     *   apagado, como hoy; sin lista, todos cuentan como revisados;
     * - texto: «{Título} - {Medio}» (KhipuMethods::composeTitle(), sin recortar);
     * - descripción: la global;
     * - modo: el del interruptor global para los medios que se abren en Khipu
     *   Web (en la 4.5.2 ya cubría la simplificada y los QR).
     *
     * @param array      $ids         medios a incluir, en orden
     * @param string     $merchantId
     * @param array      $legacy      claves viejas tal como las devuelve
     *                                Configuration::get() (false si no existen):
     *                                title, description, embedded, enabled, reviewed
     *
     * @return array
     */
    public static function migrate(array $ids, $merchantId, array $legacy)
    {
        $get = function ($key) use ($legacy) {
            return array_key_exists($key, $legacy) ? $legacy[$key] : false;
        };

        $title = trim((string) $get('title'));
        $description = $get('description');
        $description = (false === $description || null === $description) ? self::DEFAULT_DESCRIPTION : (string) $description;
        $embedded = $get('embedded');
        $embedded = (false === $embedded || null === $embedded || '' === $embedded) ? true : '0' !== (string) $embedded;
        $enabled = $get('enabled');
        $enabled = is_string($enabled) ? $enabled : null;
        $reviewed = KhipuMethods::reviewedIds($get('reviewed'));

        $methods = array();
        foreach ($ids as $id) {
            if (!is_string($id) || '' === $id || isset($methods[$id])) {
                continue;
            }
            $isNew = null !== $reviewed && !in_array($id, $reviewed, true);
            $methods[$id] = self::row(
                $id,
                !$isNew && KhipuMethods::isSelected($id, $enabled),
                KhipuMethods::composeTitle($title, $id),
                $description,
                $embedded ? self::EMBEDDED : self::REDIRECT,
                $isNew,
                false
            );
        }

        return array('merchant_id' => trim((string) $merchantId), 'methods' => $methods);
    }

    /**
     * La tabla que vale para la cuenta de ahora: la guardada más una fila
     * nueva (apagada y marcada) por cada medio de la cuenta que no tiene fila.
     * Las filas de medios que la cuenta ya no tiene se conservan. Sin tabla de
     * esta cuenta, primera conexión.
     *
     * @param array|null $table
     * @param array      $accountIds
     * @param string     $merchantId
     *
     * @return array
     */
    public static function merge($table, array $accountIds, $merchantId)
    {
        if (!self::isFor($table, $merchantId)) {
            return self::firstConnection($accountIds, $merchantId);
        }
        foreach ($accountIds as $id) {
            if (!isset($table['methods'][$id])) {
                $table['methods'][$id] = self::row($id, false, '', null, self::EMBEDDED, true);
            }
        }

        return $table;
    }

    /**
     * Ediciones del panel sobre las filas que el formulario mostró:
     * - active: solo '1' es activo (el formulario manda un hidden '0' antes de
     *   la casilla);
     * - title: sin HTML, recortado a TITLE_MAX; vacío o ausente conserva el
     *   guardado (una fila apagada no manda sus campos);
     * - description: sin HTML, recortada a DESCRIPTION_MAX; vacía se guarda
     *   vacía, ausente conserva la guardada;
     * - un título o una descripción que llegan igual a lo guardado no se
     *   recortan, aunque pasen del límite (el formulario los reenvía enteros);
     * - mode: solo en los medios que admiten embebido; ausente o inválido
     *   conserva el guardado. Los demás quedan en redirección;
     * - la marca «nuevo» se quita, se haya activado o no.
     * Un id que no está en la tabla (ni mostrado) se ignora: no se inventan filas.
     *
     * @param array $table  la de merge()
     * @param mixed $posted Tools::getValue('methods')
     * @param mixed $shown  Tools::getValue('shownMethods')
     *
     * @return array
     */
    public static function applyEdits(array $table, $posted, $shown)
    {
        $posted = is_array($posted) ? $posted : array();
        $shownIds = is_array($shown) ? array_filter($shown, 'is_string') : array();

        foreach ($shownIds as $id) {
            if (!isset($table['methods'][$id])) {
                continue;
            }
            $row = $table['methods'][$id];
            $edit = (isset($posted[$id]) && is_array($posted[$id])) ? $posted[$id] : array();

            $row['active'] = isset($edit['active']) && '1' === $edit['active'];
            unset($row['new']);

            if (isset($edit['title']) && is_string($edit['title'])) {
                $title = self::clean($edit['title'], 0);
                if ('' !== $title && $title !== $row['title']) {
                    $row['title'] = self::clean($title, self::TITLE_MAX);
                }
            }
            if (isset($edit['description']) && is_string($edit['description'])) {
                $description = self::clean($edit['description'], 0);
                if ($description !== $row['description']) {
                    $row['description'] = self::clean($description, self::DESCRIPTION_MAX);
                }
            }
            if (!KhipuMethods::opensInKhipuWeb($id)) {
                $row['mode'] = self::REDIRECT;
            } elseif (isset($edit['mode']) && in_array($edit['mode'], array(self::EMBEDDED, self::REDIRECT), true)) {
                $row['mode'] = $edit['mode'];
            }

            $table['methods'][$id] = $row;
        }

        return $table;
    }

    /**
     * Medios que se ofrecen: los de la cuenta, en su orden, con fila activa y
     * sin la marca «nuevo».
     *
     * @param array|null $table
     * @param array      $accountIds
     *
     * @return array
     */
    public static function activeIds($table, array $accountIds)
    {
        $ids = array();
        if (!is_array($table)) {
            return $ids;
        }
        foreach ($accountIds as $id) {
            $row = isset($table['methods'][$id]) ? $table['methods'][$id] : null;
            if ($row && $row['active'] && empty($row['new'])) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Si alguna fila de la cuenta está marcada como nueva.
     *
     * @return bool
     */
    public static function hasNew($table, array $accountIds)
    {
        foreach ($accountIds as $id) {
            if (is_array($table) && !empty($table['methods'][$id]['new'])) {
                return true;
            }
        }

        return false;
    }

    /** @return string texto de la fila del checkout */
    public static function title($table, $methodId)
    {
        return isset($table['methods'][$methodId]) ? $table['methods'][$methodId]['title'] : self::defaultTitle($methodId);
    }

    /** @return string descripción bajo la fila */
    public static function description($table, $methodId)
    {
        return isset($table['methods'][$methodId]) ? $table['methods'][$methodId]['description'] : self::DEFAULT_DESCRIPTION;
    }

    /**
     * Si el medio se abre embebido: lo admite y su fila está en embebido.
     *
     * @return bool
     */
    public static function isEmbedded($table, $methodId)
    {
        return KhipuMethods::opensInKhipuWeb($methodId)
            && isset($table['methods'][$methodId])
            && self::EMBEDDED === $table['methods'][$methodId]['mode'];
    }

    /**
     * Fila normalizada. Título vacío = el por defecto; descripción null = la
     * por defecto; modo inválido = redirección; un medio que no se abre en
     * Khipu Web, siempre redirección.
     *
     * @param bool $limit si el título y la descripción se recortan (ni la
     *                    migración ni la lectura de lo guardado recortan: el
     *                    texto de la tienda no puede cambiar)
     *
     * @return array
     */
    private static function row($id, $active, $title, $description, $mode, $new, $limit = true)
    {
        $title = is_string($title) ? self::clean($title, $limit ? self::TITLE_MAX : 0) : '';
        $row = array(
            'active' => (bool) $active,
            'title' => '' !== $title ? $title : self::defaultTitle($id),
            'description' => null === $description || !is_string($description)
                ? self::DEFAULT_DESCRIPTION
                : self::clean($description, $limit ? self::DESCRIPTION_MAX : 0),
            'mode' => KhipuMethods::opensInKhipuWeb($id) && self::EMBEDDED === $mode ? self::EMBEDDED : self::REDIRECT,
        );
        if ($new) {
            $row['new'] = true;
        }

        return $row;
    }

    /**
     * Sin HTML ni espacios sobrantes, y a lo más $max caracteres (UTF-8, sin
     * depender de mbstring). $max 0 = sin recorte.
     *
     * @param string $value
     * @param int    $max
     *
     * @return string
     */
    private static function clean($value, $max)
    {
        // Con UTF-8 inválido preg_replace devuelve null: queda vacío.
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
        if ($max > 0 && preg_match('/^.{0,' . (int) $max . '}/su', $value, $m)) {
            $value = rtrim($m[0]);
        }

        return $value;
    }
}
