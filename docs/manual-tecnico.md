# Manual técnico — módulo Khipu para PrestaShop

Documentación de la implementación: cómo se integra con PrestaShop, qué llama a la API de
Khipu, qué persiste y cómo se desarrolla y empaqueta.

Para instalar y operar el módulo, ver [manual-comercio.md](manual-comercio.md).

- **Módulo:** `khipupayment`
- **Versión:** 4.5.3 (fuente única: `classes/KhipuVersion.php`)
- **API de Khipu:** v3 (`https://payment-api.khipu.com/v3`)
- **Compatibilidad:** PrestaShop 1.7 – 8.x, PHP 7.1 o superior (7.x y 8.x), extensión cURL obligatoria

---

## 1. Cómo se engancha con PrestaShop

Un módulo de pago de PrestaShop es una clase que extiende `PaymentModule`, se registra en
hooks y aporta controladores propios. Este módulo usa cuatro piezas de la plataforma:

| Pieza de PrestaShop | Qué hace aquí |
|---|---|
| **Hooks** | `paymentOptions` (ofrecer medios de pago), `paymentReturn` (página de confirmación), `displayAdminOrderMainBottom` + `displayAdminOrder` (panel de reversa) |
| **Front controllers** | `controllers/front/{simplified,manual,ligopay,nave,resume,embedded,validate}.php`, accesibles vía `getModuleLink()` |
| **Admin controller** | `controllers/admin/AdminKhipuRefundController.php`, ejecuta la reversa |
| **`Configuration`** | Almacén clave-valor donde viven credenciales, ajustes (la tabla de medios) y las cachés |

Fuera de ese marco hay **un punto de entrada directo**: `validate.php` en la raíz del
módulo, que recibe la notificación de pago de Khipu. No es un controlador de PrestaShop
—hace `require` de `config.inc.php` e `init.php` a mano— porque debe responder a un POST
de servidor a servidor sin pasar por el front office. En PrestaShop 9 la notificación
entra por el controlador `controllers/front/notify.php`, que ejecuta la misma lógica.

### Mapa de archivos

```
khipupayment.php                      Clase del módulo: install/uninstall, hooks, configuración
validate.php                          Punto de entrada del webhook de Khipu (URL pública)
KhipuPostBack.php                     Lógica del webhook: firma, validación, cambio de estado
config.xml / config_es.xml            Metadatos del módulo (versión declarada a PrestaShop)

classes/
  KhipuVersion.php                    Versión del plugin y de la API; arma el User-Agent
  KhipuHttp.php                       Transporte cURL compartido (aquí viven los timeouts)
  KhipuApi.php                        Cliente de los endpoints de pago (checkout)
  KhipuMethods.php                    Lógica pura de medios: etiquetas, orden, título compuesto, embebido
  KhipuMethodsTable.php               Lógica pura de la tabla de medios (KHIPU_METHODS_TABLE)
  KhipuCredentials.php                Lógica pura de las credenciales enmascaradas del panel
  KhipuAlertRules.php                 Lógica pura de los avisos: API Key rechazada, firmas que no calzan
  KhipuAlerts.php                     Avisos guardados en Configuration, observador de KhipuApi, correo
  KhipuEmbeddedRules.php              Lógica pura del embebido: payment_id, URL https, cuándo se puede cancelar
  KhipuCheckoutController.php         Tronco común de los controladores de checkout
  KhipuRefund.php                     ObjectModel de la tabla khipu_refund + consultas
  KhipuRefundRules.php                Lógica pura de reversa (sin PrestaShop, sin red)
  KhipuRefundService.php              Cliente HTTP de los endpoints de reversa

controllers/front/
  simplified.php                      Medio SIMPLIFIED_TRANSFER (`simplified_transfer_url`)
  manual.php                          Medio REGULAR_TRANSFER (`transfer_url`)
  ligopay.php                         Medio LIGOPAY (`ligopay_url`)
  nave.php                            Medio NAVE, QR bancario de Argentina (`nave_url`)
  embedded.php                        Cancelación del pago embebido (POST JSON)
  validate.php                        Retorno del cliente: confirmación o cancelación

controllers/admin/
  AdminKhipuRefundController.php      Recibe el POST del panel y orquesta la reversa

views/templates/
  admin/config.tpl                    Pantalla de configuración del módulo
  admin/order_refund_panel.tpl        Panel de reversa en la ficha del pedido
  hook/info.tpl                       Descripción compartida bajo cada fila del checkout
  hook/payment_return.tpl             Bloque de la página de confirmación
  front/khipu_error.tpl               Error de comunicación con Khipu
  front/khipu_message.tpl             Avisos al volver de Khipu (pago recibido, carro perdido)
  front/embedded.tpl                  Página con el ancla #khipu-web-root del pago embebido
  front/validation.tpl                Plantilla heredada, sin uso en el flujo actual

upgrade/upgrade-4.4.0.php             Migración para tiendas ya instaladas
upgrade/upgrade-4.4.1.php             Sin cambios de esquema (existe porque se exige uno por versión)
upgrade/upgrade-4.5.0.php             Sin cambios de esquema ni de hooks; los ajustes nuevos no se migran
upgrade/upgrade-4.5.2.php             Sin cambios de esquema, hooks ni ajustes
upgrade/upgrade-4.5.3.php             Arma la tabla de medios con la configuración anterior y registra los hooks de los avisos
views/js/khipu-embedded.js            Cliente de Khipu Web (KWS) del pago embebido
views/img/                            Íconos del checkout por medio y país (khipu-tef-*-{cl,pe,ar}.svg, khipu-qr-{pe,ar}.svg) y los anteriores (khipu-transferencia-*.png)
tests/                                PHPUnit sobre la lógica pura (no se empaqueta)
package.sh                            Genera dist/khipupayment.zip
```

`composer.json` solo declara dependencias de **desarrollo** (PHPUnit). El módulo no usa
autoloader ni librerías en tiempo de ejecución: todas las llamadas son cURL a través de
`KhipuHttp`.

---

## 2. Flujo de pago

```
Checkout                         Módulo                            Khipu
   │                                │                                │
   │ elige Khipu ──────────────────►│                                │
   │                                │ validateOrder()                │
   │                                │ → pedido en "Esperando pago"   │
   │                                │ POST /v3/payments ────────────►│
   │                                │◄──── simplified_transfer_url / transfer_url / ligopay_url / nave_url
   │◄─ redirect a Khipu (o página embebida, ver 2.5)                 │
   │                                                                 │
   │ paga en su banco ──────────────────────────────────────────────►│
   │                                │◄── POST notify_url (webhook) ──│
   │                                │ verifica firma + receiver + monto
   │                                │ → pedido en "Pago aceptado"    │
   │◄─ redirect a return_url ───────│                                │
   │  → order-confirmation          │                                │
```

### 2.1 Selección del medio de pago — `hookPaymentOptions()`

1. Llama a `cancelExpiredOrders()` (ver §6).
2. Si `cartSplitsIntoSeveralOrders()` dice que el carro se va a partir en varios pedidos
   (productos que no caben en un solo paquete: transportistas, direcciones o almacenes
   distintos), no ofrece Khipu. Un pago lleva una sola referencia y un solo monto, y el
   webhook rechaza una referencia con más de un pedido.
3. `getVisibleMethodIds()` cruza dos cosas y nada más:
   - los medios de la cuenta: `KhipuApi::getPaymentMethods()` →
     `GET /v3/merchants/{KHIPU_MERCHANTID}/paymentMethods`. `KhipuMethods::accountMethodIds()`
     devuelve todos sus ids, sin repetir y en el orden de Khipu, **menos los excluidos**
     (lista fija en `KhipuMethods`, hoy solo `DIRECT_DEBIT`, que no sirve para pagar una
     compra). **Orden de visualización** (`KhipuMethods::sortForDisplay()`): `SIMPLIFIED_TRANSFER` primero, `REGULAR_TRANSFER` al final y el resto en medio, en el orden de Khipu; son dos reglas independientes. Esa lista es la del panel: un medio que el módulo no conoce aparece como
     fila. Para el checkout, `getVisibleMethodIds()` se queda además solo con los que
     tienen controlador (`REGULAR_TRANSFER`, `SIMPLIFIED_TRANSFER`, `LIGOPAY`, `NAVE`): un medio sin
     controlador puede estar activo y no genera ninguna fila ni rompe nada;
   - la tabla de medios (`KHIPU_METHODS_TABLE`, ver abajo y §4): fila activa y sin la marca
     «nuevo» (`KhipuMethodsTable::activeIds()`).

   **Tabla de medios (desde 4.5.3).** Una fila por medio, guardada por id: `active`, `title`
   (el texto completo de la fila del checkout), `description`, `mode` (`embedded` o
   `redirect`) y `new` (solo cuando es `true`). Lleva el `merchant_id` de la cuenta. La lista
   de medios sigue viva (consulta a Khipu con caché): la tabla no define qué medios hay ni su
   orden, solo lo que configuró el comercio. Reglas (`KhipuMethodsTable` y
   `KhipuPayment::getMethodsTable()`):
   - **Sin tabla** (tienda que viene de 4.5.2 o antes sin pasar por el upgrade): la primera
     vez que `getAccountMethods()` devuelve una lista se arma con la configuración vieja
     (`KhipuMethodsTable::migrate()`, ver §5) y se guarda.
   - **Tabla de otro `merchant_id`** (cambio de cuenta): primera conexión
     (`firstConnection()`): todo activo, nombre `Khipu - {Medio}`, descripción
     `Paga con tu banco`, embebido donde se puede. Se guarda.
   - **Medio nuevo** (en la cuenta y sin fila): `merge()` le agrega una fila apagada y con
     `new`, solo en memoria; no se ofrece (ni en el hook ni por la URL directa: la guarda de
     `KhipuCheckoutController` usa la misma `getVisibleMethodIds()`). Se guarda cuando el
     comercio guarda el panel con la fila a la vista.
   - **Guardar el panel** (`applyEdits()`): solo las filas que el formulario mostró
     (`shownMethods[]`); un medio que llegó después de abrir la página sigue nuevo. `active`
     solo vale `'1'` (hidden `0` antes de la casilla); guardar quita `new`, se active o no.
     Nombre: sin HTML, recortado a 120 (lo ya guardado no se recorta), vacío o ausente conserva el guardado. Descripción:
     sin HTML, recortada a 255; vacía se guarda vacía, ausente se conserva (una fila apagada
     no manda sus campos). Modo: solo en los medios de Khipu Web; ausente o inválido
     conserva el guardado.
   - **Desaparece y vuelve**: la fila se conserva; vuelve como estaba, no como nueva.
   - **Khipu no responde**: con `last_good` se usa esa lista; sin lista se devuelve la tabla
     guardada sin tocarla y no hay medios que ofrecer.
4. Por cada id visible, `getPaymentOptionFor()` arma una fila `PaymentOption`:

   | Medio | Controlador | Clave de la URL | Ícono (CL / PE / AR) |
   |---|---|---|---|
   | `REGULAR_TRANSFER` | `manual` | `transfer_url` | `khipu-tef-manual-cl.svg` / `-pe.svg` / `-ar.svg` |
   | `SIMPLIFIED_TRANSFER` | `simplified` | `simplified_transfer_url` | `khipu-tef-simplificada-cl.svg` / `khipu-transferencia-simplificada-24.svg` / `khipu-transferencia-simplificada-24.svg` |
   | `LIGOPAY` | `ligopay` | `ligopay_url` | `khipu-qr-pe.svg` (cualquier país) |
   | `NAVE` | `nave` | `nave_url` | `khipu-qr-ar.svg` (cualquier país) |

   El ícono lo elige `KhipuMethods::icon($methodId, $currencyIso)` con la moneda del carro
   (`checkoutCurrencyIso()`): CLP → cl, PEN → pe, ARS → ar; otra moneda → cl (supuesto). Un
   medio o país sin ícono nuevo cae al anterior (`$legacyIcons`): la simplificada en Perú y
   Argentina usa el anterior. Los
   SVG (80x24) envuelven un PNG de 320x96 en base64: no son vectoriales, pero se ven nítidos
   hasta 4x (a 36 px de alto, hasta una pantalla de densidad 2,6). El ícono anterior de la simplificada va como `khipu-transferencia-simplificada-24.svg`: el PNG de 150x50 incrustado en un SVG de 72x24, para que tenga la misma altura (24 px) que los nuevos; el tema muestra el logo a su tamaño natural y el módulo no carga CSS en el checkout. Los PNG anteriores quedan en el repo; `khipu-transferencia-normal.png` ya no se usa.

   El nombre de la fila es el `title` de su fila en la tabla (por defecto
   `Khipu - {Medio}`, con `Transferencia normal`, `Transferencia simplificada`, `LigoPay`,
   `Pago por QR`). Bajo la fila va `hook/info.tpl` con su `description`.

**El módulo no decide por moneda ni por país.** No hay ningún `if` por moneda o país: una
fila existe si la cuenta tiene el medio y su fila está activa. Sigue valiendo la restricción de
monedas, países y grupos de *Preferencias de pago*, que es de PrestaShop (y que los
controladores vuelven a comprobar, ver §2.2). Perú ya no tiene botón único: cada medio de
la cuenta tiene su fila. Lo mismo en Argentina: una cuenta AR trae `NAVE` (el QR de
Transferencias 3.0; Nave es el proveedor) y `SIMPLIFIED_TRANSFER`, y cada uno es una fila.

**Caché y tolerancia a fallos.** `getAccountMethods()` guarda la lista en
`KHIPU_PAYMENT_METHODS_CACHE`: 5 minutos si la respuesta fue buena, 1 minuto si falló (para
no colgar a cada comprador mientras Khipu no responde), con una huella MD5 de API Key + id
de cobrador. Junto a la entrada se guarda el **último resultado bueno** (`last_good`) de esa
misma cuenta: si Khipu falla después de un éxito, el checkout sigue ofreciendo los medios
que ya conocía. Sin éxito previo (tienda nueva, credenciales nuevas: el cambio de
credenciales descarta la caché y el último bueno) un fallo devuelve `null` y no hay filas.
Sin credenciales configuradas no se llama a Khipu. Cuando sí se llama, el techo es de 15 s.

### 2.2 Creación del pago — `KhipuCheckoutController`

El flujo vive entero en `classes/KhipuCheckoutController.php`. Los controladores
`simplified.php`, `manual.php`, `ligopay.php` y `nave.php` solo declaran su medio (`getMethodId()`).
De él salen la clave de la respuesta de Khipu con la URL de pago (`KhipuMethods::urlKey()`),
el `mandatory_payment_method` del pago y si va embebido (`usesEmbedded()`, §2.5).

El cuerpo de `POST /v3/payments` lleva `mandatory_payment_method` con el id del medio de la
fila (`KhipuMethods::mandatoryPaymentMethod()`), en Embebido y en Redirección: Khipu ofrece
solo ese medio (directo a los bancos o al QR). Va un solo medio; no se usa `bank_id`.
La excepción es `REGULAR_TRANSFER`, que no lo manda (lista `$withoutMandatory` de
`KhipuMethods`): con el parámetro, un cobro de 500 PEN o menos quedaba sin medios en la
cuenta de Perú. Su fila redirige igual a `transfer_url`.

**Rangos por monto en soles (LigoPay y transferencia normal).** `KhipuPayment::getCheckoutMethodIds($cart)`
quita de los medios visibles los que no sirven para el monto del carro
(`KhipuMethods::payableMethodIds()` → `acceptsAmount()`). Solo en `PEN`:

- `LIGOPAY` hasta `KhipuMethods::LIGOPAY_MAX_PEN` (500), inclusive
  (`LIGOPAY_MAX_PEN_INCLUSIVE = true`). Confirmado por Khipu: 500 PEN es un límite fijo que
  Ligo aplica a todos sus QR y no es modificable.
- `REGULAR_TRANSFER` solo sobre `KhipuMethods::REGULAR_MIN_PEN` (500), exclusivo
  (`REGULAR_MIN_PEN_INCLUSIVE = false`). Khipu segrega por monto antes de la página de pago
  (el servicio «bill», que no vemos): bajo el corte deja solo LigoPay, y como queda un
  único medio, la página abre LigoPay aunque el pedido sea de transferencia normal (visto en
  vivo en las tres tiendas con una cuenta LIGOPAY + REGULAR_TRANSFER). Por decisión, la
  regla no depende de que la cuenta tenga LigoPay: con simplificada + normal y 300 PEN
  se ofrece solo la simplificada.

**El borde está confirmado por Khipu**: 500,00 exactos van a LigoPay; la transferencia
normal va solo sobre 500. Las dos constantes están juntas en
`KhipuMethods`, una línea por medio con su valor y si el borde es inclusivo; cambiarlo es
tocar esas dos líneas. `testLasDosConstantesNoDejanHuecoNiSolapeEnElBorde` exige que entre
las dos cubran cada monto con exactamente uno de los dos medios. CLP, ARS y los demás medios
no tienen rango.

Lo usan el hook (la fila no se dibuja) y el controlador, antes de crear el pedido: un medio
que la cuenta tiene y el comercio dejó marcado, pero que no sirve para el monto, muestra la
página de error de Khipu con `KhipuMethods::amountOutOfRangeMessage()` («LigoPay solo acepta
pagos de hasta S/ 500,00…», «La transferencia normal solo está disponible para compras de más
de S/ 500,00…») y un enlace de vuelta al checkout. Un medio no visible sigue volviendo al
checkout sin mensaje.

Secuencia:

0. Resguardos, los mismos de los controladores de pago del core: módulo activo, carro con
   cliente, direcciones y productos, carro sin pedido previo, módulo autorizado en
   *Preferencias de pago* (país y grupo con `Module::getPaymentModules()`; la moneda
   aparte, con `getCurrency()` del módulo, porque ese método no la mira y el hook sí) y
   medio visible: el `getMethodId()` del controlador tiene que estar en
   `getVisibleMethodIds()` (cuenta + casilla), porque la URL del controlador es pública.
   No hay comprobación de moneda propia del módulo. Si alguno falla, redirige al paso 1 del checkout sin
   crear nada. Si el carro se divide en varios pedidos, muestra `khipu_error.tpl` con la
   explicación, también sin crear nada.
1. `validateOrder(id_cart, PS_OS_KHIPU_OPEN, total, …)` — crea el pedido **antes** de
   redirigir, en el estado *Esperando pago Khipu*. El stock se descuenta aquí. El pedido se
   toma de `$module->currentOrder`. Si no queda cargado, el flujo se corta ahí: un pago con
   `transaction_id` vacío no lo podría reconciliar nunca la notificación.
2. `POST /v3/payments` con:

   | Campo | Valor |
   |---|---|
   | `subject` | `{nombre de la tienda} Carro #{id_cart}` |
   | `currency` | ISO de la moneda del carro |
   | `amount` | `total_paid_tax_incl` del pedido, redondeado con `KhipuApi::amountPrecision()` (0 para CLP, 2 para el resto): el mismo número que compara el webhook |
   | `transaction_id` | **Referencia del pedido** (`$order->reference`) — la clave con la que el webhook lo encuentra |
   | `custom` | `id_order` |
   | `return_url` / `cancel_url` | Front controller `validate` con `return=ok` / `return=cancel` |
   | `notify_url` | `https://{dominio SSL}{base}/modules/khipupayment/validate.php`; en PrestaShop 9, la URL del controlador `notify` (`KhipuCheckoutController::notifyUrl()`) |
   | `body` | Detalle de productos (`cantidad x nombre` por línea) |
   | `payer_email` | Correo del cliente |
   | `notify_api_version` | `3.0` |

3. Si la respuesta no es 200, o no trae la URL de su propio medio
   (`KhipuApi::selectRedirectUrl()`: ninguna otra URL la reemplaza), **el pedido se cancela** (libera
   el stock), se registra el motivo en el log —incluido el error de transporte si hubo
   timeout, DNS o TLS—, el carro se rehace en la sesión (`KhipuPayment::restoreCartOf()`)
   y se renderiza `front/khipu_error.tpl` con un botón *Volver a intentar* que lleva al
   checkout. No se usa el `submitReorder` del core porque solo atiende a clientes con
   cuenta: a un invitado lo dejaba con el carro vacío. Si el carro no se puede rehacer
   (un producto que se agotó o se desactivó), la página lo dice y no muestra el botón,
   que llevaría a un checkout vacío.
4. Con la URL, `Tools::redirect()` al portal de Khipu; salvo en el modo embebido (§2.5).

> `notify_url` se construye con `Tools::getShopDomainSsl()`. Si el dominio SSL de la tienda
> está mal configurado en PrestaShop, la notificación se dirige a una URL equivocada y
> ningún pago se confirma.

### 2.3 Regreso del cliente — `controllers/front/validate.php`

La referencia viene en la URL, así que las dos ramas exigen que el pedido sea del cliente
con sesión abierta (el invitado también cuenta: PrestaShop lo deja en la sesión al
terminar la compra). Solo se acepta como texto: `Tools::getValue()` devuelve arreglos tal
cual y `Order::getByReference()` convierte `reference[]=A&reference[]=B` en un `IN (...)`,
así que un cliente con un pedido propio podía traerse pedidos ajenos. Por lo mismo,
`return=cancel` comprueba el dueño de **cada** pedido de la colección.

- `return=cancel`: los pedidos de esa referencia que sigan en *Esperando pago Khipu* pasan
  a `PS_OS_CANCELED` y se redirige al checkout. Si el pedido resulta pagado —la
  notificación llegó mientras el comprador volvía, o Khipu ya da el pago por pagado
  (`keep_paid`)— no se cancela nada y se redirige a `order-confirmation`, igual que con
  `return=ok`. Si el pedido sigue en espera (pago vivo, o no se pudo saber), se redirige al
  inicio. Decide la función pura `KhipuEmbeddedRules::cancelReturnTarget()`. El carro se rehace con `restoreCartOf()`
  (también para invitados) si el pedido quedó cancelado —ahora o antes, por
  `cancelExpiredOrders()` si el comprador se demoró en Khipu— y la sesión no tiene ya un
  carro con productos (un segundo clic, o uno nuevo, no se pisa). Un pedido ya pagado no
  se rehace: sería invitar a comprarlo dos veces. Si el carro no se puede rehacer, se
  muestra `front/khipu_message.tpl` con la explicación. Sin la sesión del cliente, redirige
  al inicio sin cancelar; el pedido lo cancela `cancelExpiredOrders()` al vencer.
- `return=ok`: redirige a `order-confirmation` con `id_cart`, `id_module`, `id_order` y
  `secure_key`. Sin la sesión del cliente, muestra `front/khipu_message.tpl` («Gracias por
  tu pago», sin datos del pedido) y no entrega la clave: en PrestaShop 8 la `secure_key`
  basta para ver la confirmación y, en pedidos de invitado, ponerle contraseña a la
  cuenta. No se manda al historial: pide iniciar sesión, y un invitado que pagó en la app
  del banco y volvió en otro navegador no tiene con qué.
- Referencia inexistente: una entrada fija en el log, a lo más una por hora y sin la
  referencia (para que un escáner no llene la tabla con texto suyo), y redirige al
  inicio. El límite es propio: el `allow_duplicate = false` de `PrestaShopLogger` no
  detecta duplicados en contexto de tienda (compara `id_shop_group = 0` contra `NULL`).
  La hora del último aviso vive en `KHIPU_UNKNOWN_REF_LOGGED_AT` y no se busca en
  `ps_log`: esa tabla no tiene índice sobre `message` ni `date_add`, y cada petición de un
  escáner la recorría entera.

Este controlador **no** marca el pedido como pagado: eso lo hace solo el webhook.

### 2.4 Confirmación del pago — webhook

`validate.php` → `KhipuPostBack::init()` → `handlePOST()`:

1. Responde `400` por defecto; solo el camino feliz lo cambia a `200`. Los campos
   obligatorios tienen que ser escalares (un arreglo en `transaction_id` llegaría como
   `IN (...)` a `getByReference()`).
2. Verifica la cabecera **`X-Khipu-Signature`**, de la forma `t=<timestamp>,s=<firma>`:

   ```
   firma_esperada = base64( HMAC-SHA256( "<t>.<cuerpo crudo>", KHIPU_SECRETCODE ) )
   ```

   Se compara con `hash_equals()`. Si no calza: `401 Invalid signature` (antes de 4.5.3, 400). Una cabecera
   ausente, a medias o sin llave secreta configurada cae en esa misma rama: esta URL es
   pública y un 500 le diría a quien sondea que llegó más lejos que el resto.
3. Exige que el cuerpo traiga `transaction_id`, `receiver_id`, `amount` y `payment_id`.
4. Busca el pedido por `Order::getByReference($payload['transaction_id'])`. Cero o más de
   una coincidencia aborta. Desde acá hasta la respuesta corre con un candado MySQL por
   pedido (`GET_LOCK`, hasta 10 s de espera; si no se consigue, `500` para que Khipu
   reintente), y el pedido se relee ya con el candado tomado. Khipu reintenta mientras no
   recibe respuesta, así que dos notificaciones del mismo pago pueden llegar juntas; sin
   candado, las dos veían que faltaba el pago y lo registraban dos veces.
5. Valida que `receiver_id` sea igual a `KHIPU_MERCHANTID` **y** que el monto coincida con
   `total_paid_tax_incl` redondeado con `KhipuApi::amountPrecision()` (precisión **0 para
   CLP**, 2 para el resto; la misma que usa el checkout).
5b. Confirma el pago con Khipu. Si el `payment_id` es el guardado en el pedido
   (`rememberedPaymentId()`, la última nota «Khipu payment_id: …»), o el pedido no tiene
   ninguno guardado (pedidos anteriores), `GET /payments/{id}` y `notificationVerdict()`:
   `done` con la referencia del pedido sigue; `pending`, `200` sin hacer nada; sin respuesta
   o estado desconocido, `500`; otra referencia, `400`. Si es **otro** `payment_id`,
   `lookupPayment()` y `otherPaymentVerdict()`: solo con 2xx (el pago es de esta cuenta),
   `done`, la referencia del pedido y monto y moneda iguales a los del pedido sigue, y al
   registrarlo deja la nota privada «Khipu: el pedido se pagó con un cobro anterior de Khipu
   (…), no con el último guardado (…)» (o, si el pedido ya estaba pagado, una que pide
   revisar si se cobró dos veces), una sola vez. Después `deleteStoredPayment()` borra el
   último cobro guardado con la regla de siempre (`storedPaymentAfterOther()`: GET antes;
   solo `pending` con la referencia del pedido se borra; `deleted` o 400 no hace nada;
   `done`, `verifying` o sin respuesta no se toca) y, si no se borra, deja la nota «Khipu: el
   pedido se pagó con otro cobro y el último cobro guardado (…) no se borró: …» y un aviso en
   el log. Con un código que no sea 2xx ni 400 (sin respuesta, 3xx, 401, 403, 404, 429,
   5xx), `500` para que Khipu reintente, sin tocar el pedido: no dice nada del cobro. Un 400
   o un 2xx que no calza, `400` sin tocar el pedido y un aviso
   en el log («Khipu: se rechazó una notificación del pago …»).
5c. Con el pago ya confirmado, si el pedido está en `PS_OS_CANCELED` y no tiene una fila de
   pago con ese `payment_id`, `keepCanceledOrder()` no lo cambia: ni estado, ni factura,
   ni stock, ni correo. Deja la nota privada `canceledOrderPaidNote()` («Khipu informó que
   el cobro … se pagó (… PEN), pero este pedido ya estaba cancelado…») si no existe ya
   idéntica, un aviso de severidad 3 en el log (solo cobro y
   referencia del pedido) y responde `200 Order already canceled, payment noted`. Si la
   nota no quedó guardada, `500`. Antes el pedido pasaba a `PS_OS_PAYMENT`: PrestaShop lo
   facturaba, mandaba el correo y, por venir de cancelado, volvía a descontar el stock
   (`OrderHistory::changeIdOrderState()`). Un pedido pagado y cancelado después por el
   comercio, con el pago ya registrado, sigue el camino de siempre (no cambia de estado).
6. Si el pedido **nunca estuvo pagado** (ni historial con un estado `paid` ni estado actual
   `paid`, leído de la base; el estado actual cuenta porque `setCurrentState()` lo cambia
   antes de escribir el historial, y si eso último falla el reintento quedaba trabado),
   lo cambia a `PS_OS_PAYMENT` y comprueba que haya quedado pagado: `setCurrentState()`
   no avisa si no hizo nada (por ejemplo con `PS_OS_PAYMENT` vacío), y un 200 en ese caso
   dejaba un pedido pagado en espera hasta que `cancelExpiredOrders()` lo cancelara. Si no
   quedó pagado, es un fallo del paso 8 (`500`).
7. En toda notificación válida, registra el `payment_id` en `order_payment.transaction_id`
   si no está ya en alguna fila. Solo reutiliza una fila **sin identificador, de Khipu y con
   el mismo monto** que cobró Khipu (la que crea PrestaShop al pasar el pedido a pagado).
   «De Khipu» es que su medio de pago sea el del pedido o el nombre actual del módulo, sin
   distinguir mayúsculas, como compara MySQL: una fila de otro medio no se reutiliza aunque
   calce el monto. Al reutilizarla le deja el medio del pedido, que es el que busca
   `getPaymentRowForOrder()`, y el monto exacto de Khipu (con precisión de cálculo 2, PrestaShop
   anota 11900.50 y Khipu cobra 11901, y la reversa calcula el saldo con el monto de esa
   fila). Después cuadra `total_paid_real` con la suma de los pagos del pedido, que es la
   regla con que lo lleva PrestaShop; con pagos en otra moneda no lo toca. Nunca pisa el identificador de
   otro pago. Si no hay fila reutilizable, crea una con
   `addOrderPayment()` y el monto de Khipu, y si el pedido ya tenía otros pagos deja un
   aviso en el log: puede ser el mismo dinero anotado dos veces. Sin ese identificador el
   panel de reversa nunca aparece; `KhipuRefund::getPaymentRowForOrder()` solo considera
   filas de Khipu (`khipuPaymentMethodNames()`: el medio del pedido o «khipu», sin
   distinguir mayúsculas), así que un pago manual de otro medio nunca llega a la API de
   reversas. Sin fila de Khipu no hay panel.
8. `200 Notification received correctly`. Si los pasos 6 o 7 fallan —devuelven `false` o
   lanzan, como hace PrestaShop 8 ante un error de base de datos— responde **`500 Could
   not record payment`** y deja el motivo en el log, para que Khipu reintente. El reintento
   no vuelve a cambiar el estado y solo intenta de nuevo guardar el `payment_id`. Si lo
   encuentra ya guardado —la fila se escribió pero el total del pedido no—, antes de
   responder `200` cuadra `total_paid_real`: guardar la fila y el total no es atómico, y
   sin esto el reintento daba el pago por registrado con el total desactualizado.

La idempotencia viene de los pasos 6 y 7: una notificación repetida sobre un pedido que ya
pasó por un estado pagado —aunque ahora esté enviado, entregado o reembolsado— responde
`200` sin volver a cambiar el estado ni reenviar el correo, y el `payment_id` solo se
escribe si falta.

### 2.5 Pago embebido (Khipu Web)

Lo tienen los medios que se abren en Khipu Web: `SIMPLIFIED_TRANSFER`, `LIGOPAY` y `NAVE`
(`KhipuMethods::opensInKhipuWeb()`). `REGULAR_TRANSFER` no está en Khipu Web embebido
(confirmado por Khipu) y siempre redirige a `transfer_url`. `KhipuCheckoutController::usesEmbedded()`
es uno solo para todos los controladores: el medio se abre en Khipu Web **y** su fila de la
tabla está en `embedded` (`KhipuPayment::isEmbeddedFor()`, que además exige que la cuenta
tenga el medio). Desde 4.5.3 el modo es por fila; antes era un interruptor global
(`KHIPU_EMBEDDED`). La fila de `REGULAR_TRANSFER` no tiene interruptor en el panel. «Embebido» es el **modal** de kws.js (`modal: true`),
no el embebido en página.

Como el pago se crea con `mandatory_payment_method`, el modal va directo a los bancos
(simplificada) o al QR (LigoPay, NAVE), sin selector de medio. Qué medios mandan el
parámetro se decide en un solo lugar, `KhipuMethods::mandatoryPaymentMethod()`: todos menos
los de la lista `$withoutMandatory`, hoy `REGULAR_TRANSFER`. Con el parámetro, un cobro de
transferencia normal de 500 PEN o menos quedaba sin medios en la cuenta de Perú; sin él,
avanza desde `transfer_url`.

Con el modo activo, tras crear el pedido y el pago, en vez de redirigir el controlador
muestra `front/embedded.tpl`:

- Solo se usa si la URL del medio es `https` con host (`KhipuEmbeddedRules::isHttpsUrl()`):
  termina en un `href` y en `window.location`. Si no, se sigue el camino de error de
  siempre. Si la respuesta no trae un `payment_id` utilizable, se redirige a la URL del
  medio como si no hubiera embebido.
- La plantilla pone el ancla `#khipu-web-root` con `data-*` (`payment-id`, `return-url`,
  `fallback-url`, `cancel-url`, `reference`, `token`, `kws-url`) y registra
  `views/js/khipu-embedded.js`. El token es `Tools::getToken(false)`; no se llama `token`
  en Smarty para no pisar el global de PrestaShop.
- El JS carga `https://js.khipu.com/v1/kws.js` **en el navegador del comprador** y abre el
  modal (`startOperation`, color `#8347AD`). **Seguridad y servicios externos:** ese
  dominio es el único origen extra que carga el navegador en el modo embebido; con
  Redirección no se carga.
- `OK`, `WARNING`, `CONTINUE` y cualquier resultado que no sea `ERROR` llevan a
  `validate` con `return=ok`; el estado del pedido lo decide la notificación, no esta
  página.
- Si KWS no carga en 10 s o lanza una excepción, redirige a la URL del medio
  (`simplified_transfer_url`, `ligopay_url` o `nave_url`). Al retomar el pago (`resume`)
  el medio viaja en la dirección (`method`) para elegir esa misma URL; sin él, o con un
  valor que no se abre en Khipu Web, se usa la de la simplificada.
- Khipu Web puede llamar al callback más de una vez (con `FORM_TIMEOUT` llegó dos veces):
  el JS atiende solo el primer resultado. El endpoint de cancelación ya era idempotente.
- `ERROR` muestra bajo el modal «El pago no se completó: <motivo>» (`exitMessage` o
  `failureReason` del resultado, escritos como texto) y llama al endpoint de cancelación **en
  segundo plano**: la página no navega sola, para que el comprador alcance a leer el motivo;
  cuando el endpoint responde se agrega el enlace «Volver a mi carrito» (o «Ver mi pedido» si
  no se canceló nada). El abandono del comprador se trata así cuando Khipu Web lo informa como
  `ERROR`; cualquier otro resultado va al retorno normal.
- `startOperation` se llama con `skipExitPage: true`: el modal se cierra apenas llega el error y
  el comprador ve el motivo y el enlace «Volver a mi carrito» en la página de la tienda. Con la
  página de salida de Khipu, su botón «Finalizar y volver» llegaba al cobro que la cancelación ya
  había borrado y dejaba al comprador en khipu.com en vez de volver a la tienda.

**Endpoint de cancelación — `controllers/front/embedded.php`.** POST con `reference`,
`payment_id` y `token`. Responde siempre JSON `{"ok": bool, "redirect": url}` (`Cache-Control:
no-store`); los rechazos van con HTTP 403 y el mismo cuerpo, que el JS lee igual. Comprobaciones,
en orden:

1. Método POST, `token` igual a `Tools::getToken(false)` (`hash_equals`), `payment_id` no
   vacío, y los tres valores deben ser texto (no arreglos).
2. La referencia resuelve **un solo** pedido (`Order::getByReference()`) y es del visitante
   con sesión (`KhipuCheckoutController::belongsToVisitor()`). Si algo de esto falla no se
   devuelve nada del pedido: solo el inicio de la tienda.
3. El pedido sigue en *Esperando pago Khipu*. Si no, no se pregunta a Khipu y se manda al
   retorno normal.
4. El `payment_id` viene del navegador: tiene que ser el que el pedido tiene guardado
   (`rememberedPaymentId()`, comparado con `hash_equals`). Un pedido sin id guardado sigue
   solo con la comprobación del punto siguiente.
5. `GET /v3/payments/{id}`, decidido por el código HTTP (`paymentLookup()`, ver «Pagos
   guardados» más abajo):
   - el pago ya no existe o no es de la cuenta configurada: no se borra nada, el pedido se
     cancela y sigue en el punto 8;
   - sin respuesta útil (red, 429, 5xx): no se toca nada;
   - el pago existe: `KhipuEmbeddedRules::canCancel()` exige un `transaction_id` igual a la
     referencia del pedido y estado `pending` (o sin estado).
6. `DELETE /v3/payments/{id}`; solo un 2xx cuenta (`deleteSucceeded()`). Cualquier otra
   cosa deja el pedido abierto y lo registra en el log: cancelarlo con el pago pagable
   permitiría pagar un pedido cancelado; si nadie paga, lo resuelve `cancelExpiredOrders()`.
7. Se relee el estado del pedido de la base (sin caché). Si ya no está abierto, no se
   cancela otra vez.
8. Se cancela (`PS_OS_CANCELED`) y se rehace el carro con `restoreCartOf()` (sin pisar un
   carro propio con productos), y se redirige al paso 1 del checkout. Si el carro no se
   puede rehacer, al retorno con `return=cancel`, que muestra el aviso.

Un pedido por clic: PrestaShop crea un pedido nuevo en cada intento, así que no hay lógica
de reutilizar pagos.

**Pagos guardados: primero el código HTTP.** Todo lo que consulta o borra el pago guardado
de un pedido decide por el código HTTP antes de leer el cuerpo: un 400 de Khipu trae un
JSON con su propio campo `status` (el número 400), que no es el estado de ningún pago.

`KhipuEmbeddedRules::paymentLookup()` clasifica el `GET /v3/payments/{id}`
(`KhipuApi::lookupPayment()`):

| Respuesta | Resultado | Qué significa |
|---|---|---|
| 2xx con un objeto | `found` | El cuerpo es el pago; recién ahí se lee su `status` |
| 2xx con `status: "deleted"` | `gone` | El pago está borrado |
| 400 | `foreign` | La cuenta configurada no ve el pago: es de otra cuenta (cambio de credenciales) o el id no existe. Confirmado por Khipu: responde siempre 400 en los dos casos, sin código de error en el cuerpo (solo `field` y `message`); el texto de `message` no se usa para decidir |
| Sin respuesta, 401, 403, 404, 408, 429, 5xx, otro | `unknown` | No se sabe: no se toca nada |

403 es `unknown` a propósito: Khipu lo responde cuando la API key falta, es inválida o no
se puede verificar, así que habla de la llave y no del pago, que puede seguir siendo
pagable. Khipu no responde 401. La lista de códigos que cuentan como pago ajeno es
`KhipuEmbeddedRules::$foreignStatuses` (solo 400).

404 es `unknown` a propósito: no dice nada del pago. Confirmado por Khipu: un pago que no
existe responde 400 y uno borrado responde 200 con `status: "deleted"`; un 404 puede venir
de una ruta mal armada o de un proxy.

**Cobro expirado** (medido en sandbox de Perú, hasta 5 min 45 s después de `expires_date`):
el `GET` responde 200 con `status: "pending"`, igual que uno vivo; solo lo distingue
comparar `expires_date` con la hora. El `DELETE` responde 200 y después el `GET` da
`status: "deleted"`. Para el vencimiento es el camino normal: se borra y el pedido se
cancela. El módulo no manda `expires_date` al crear el pago, así que rige el plazo por
defecto de Khipu. Sin observar: si Khipu lo pasa más tarde a otro estado y si un cobro
expirado todavía se puede pagar. Al retomar (`resume`) un cobro `pending` con
`expires_date` ya pasado no se reutiliza (Khipu Web lo abría sin ningún banco): ver más abajo.

**Primero se consulta, después se borra.** `cancelOpenOrderOutcome()` (el vencimiento, el
retorno con `return=cancel`, el fallo al crear el pago y retomar con el cobro vencido) hace
`GET` antes del `DELETE` y decide con la función pura `KhipuEmbeddedRules::beforeDelete()`:

- `pending` con la referencia del pedido: se borra (sigue abajo).
- `done` del pedido: no se borra ni se cancela (`keep_paid`, nota «Khipu pedido en revisión…»).
- `verifying`: no se borra ni se cancela (`keep_verifying`), sin nota ni aviso; el
  vencimiento lo vuelve a mirar en la pasada siguiente. No se sabe si Khipu acepta borrar un
  cobro en verificación, y el comprador puede estar a mitad de pago.
- `deleted`: se cancela sin `DELETE`. Un 400: la rama `foreign` de abajo, sin `DELETE`.
- Sin respuesta útil (0, 403, 404, 429, 5xx…): no se toca nada (`keep_unknown`).
- Otra referencia u otro estado: no se toca (`keep`).

Hasta la 4.5.1 se borraba primero y se consultaba solo si el `DELETE` fallaba.

El `DELETE` nunca decide solo. Khipu responde 400 para un pago ya pagado, uno ya borrado,
un id inexistente y uno de otra cuenta, y sus mensajes no los distinguen (confirmado por
Khipu: «no existe» y «ajeno» comparten uno; «ya borrado» y «ya pagado», otro). Si entre el
`GET` y el `DELETE` el pago cambió, decide la función pura `KhipuEmbeddedRules::afterDelete()`:

1. `DELETE` 2xx: se cancela el pedido.
2. `DELETE` sin respuesta, 408, 429 o 5xx: no se toca nada (`keep_unknown`).
3. Un 4xx (también 404): se consulta el pago y decide `cancelVerdict()`:
   - `gone`: se cancela;
   - `foreign`: se cancela y queda una nota privada en el pedido («la cuenta configurada
     no ve el pago …: no existe o es de otra cuenta») y una línea de severidad 2 en el log
     (`unseenPaymentLog()`: «Khipu: se canceló el pedido … porque la cuenta configurada no ve su
     pago … (HTTP …)…», solo cobro, referencia y código, sin datos del comprador; una vez por
     pedido, porque solo la escribe quien lo cancela). El pago no se pudo borrar: si alguien lo paga, el
     dinero va a la otra cuenta y esta tienda no recibe notificación válida;
   - pagado (`done`, mismo `transaction_id`): no se cancela. El pedido queda con la nota
     «Khipu pedido en revisión: …» y un aviso en el log, una sola vez, y el vencimiento
     deja de tomarlo. Hay que revisarlo a mano; no se marca pagado solo;
   - vivo (`pending` u otro estado): sigue en espera, con el aviso «no se pudo borrar el
     pago» en el log. Nunca se cancela un pedido con el pago vivo. Si quien preguntaba era
     el vencimiento, el pedido queda además con la nota «Khipu pedido en revisión: el pedido
     venció, pero Khipu no permitió borrar el pago …» (`livePaymentNote()`), una sola vez,
     y sale del lote: sin eso el borrado se reintentaba en cada pasada para siempre. Una
     cancelación del comprador no lo marca (su pago puede estar en verificación). La
     notificación sigue funcionando: si el pago se paga después, el pedido pasa a pagado;
   - `unknown`: no se toca nada.

Al retomar (`resume`): `gone` o `foreign` cancelan el pedido, rehacen el carro y llevan al
checkout a pagar de nuevo (`foreign` con la misma nota y la misma línea de log); un pago ya `done` va al retorno normal; `unknown` muestra «No se
pudo retomar el pago de este pedido…». Un pago del pedido `pending` cuyo `expires_date` ya
pasó (`KhipuEmbeddedRules::isExpiredPending()`, con `time()` del servidor; solo una fecha
ISO 8601 completa, con zona y válida: ausente o ilegible no cuenta como vencido) pasa por
`restartExpiredPayment()`: `cancelOpenOrderOutcome()` lo borra con las reglas de arriba; si
el pedido quedó cancelado, deja la nota privada «Khipu: el pago … venció sin pagarse
(expires_date …)», rehace el carro (si la sesión no tiene uno propio con productos) y vuelve
al checkout con un aviso (`redirectWithNotifications()`). Si no se canceló: `not_open` o
`keep_paid` van al retorno normal; `keep` y `keep_unknown` muestran «No se pudo retomar el
pago…» y el pedido sigue en espera.

---

## 3. Reversas (API v3)

Añadidas en 4.4.0. La feature está partida en cuatro piezas con responsabilidades
separadas, para que la lógica delicada se pueda probar sin levantar PrestaShop:

| Clase | Responsabilidad | Depende de |
|---|---|---|
| `KhipuRefundRules` | Validar montos, parsear errores de Khipu, clasificar desenlaces | Nada (PHP puro) |
| `KhipuRefundService` | Hablar HTTP con la API v3 | `KhipuRefundRules`, `KhipuVersion` |
| `KhipuRefund` | Persistir y consultar el historial | PrestaShop (`ObjectModel`) |
| `AdminKhipuRefundController` | Orquestar: validar → llamar → interpretar → persistir → reflejar → avisar | Todas |

El render del panel vive en `KhipuPayment::hookDisplayAdminOrderMainBottom()` y **solo
lee**: ninguna mutación ocurre en un hook de display.

### 3.1 Endpoints usados

| Endpoint | Uso | Campos obligatorios en el 200 |
|---|---|---|
| `GET /v3/refund-wallet/balance` | Saldo de la billetera y si la cuenta tiene el flag | `balance` |
| `POST /v3/refunds` | Ejecutar la reversa (`type`: `full` \| `partial`; `amount` **solo** en parcial, con los decimales de `KhipuApi::amountPrecision()`: en CLP, ninguno) | `id`, `payment_id`, `refunded_amount`, `total_refunded`, `remaining` |
| `GET /v3/payments/{id}` | Resolver un desenlace ambiguo vía `status_detail` | `transaction_id` |

Timeouts: 10 s de conexión, 20 s total —más largos que los del checkout (5/15) porque
aquí quien espera es un administrador, no un comprador frente a una página. El transporte
se inyecta por constructor (`KhipuRefundService::__construct($apiKey, $transport)`) para
poder testear sin red.

Un `200` que no traiga los campos obligatorios **no cuenta como éxito**: se trata como
resultado desconocido. Es la defensa contra un proxy o WAF que responda
`200 {"message": "..."}` sin haber hablado con Khipu.

### 3.2 Clasificación del desenlace

`KhipuRefundRules::classifyOutcome()` reduce cada respuesta a tres casos, y de ahí sale
todo el comportamiento:

| Desenlace | Cuándo | Qué hace el módulo |
|---|---|---|
| `ok` | 200 con cuerpo completo | Persiste, deja nota, refleja en contabilidad, avisa éxito |
| `rejected` | 4xx | **No muta nada.** Nota privada con el motivo y aviso al admin |
| `unknown` | 5xx, timeout, error de transporte, o 200 ilegible | **No muta nada.** Consulta `GET /v3/payments/{id}` para decirle al admin si puede reintentar |

La distinción importa: en QA se observó a Khipu responder 500 **habiendo procesado la
reversa**. Afirmar "falló" ahí llevaría al comerciante a reintentar y devolver el dinero
dos veces.

### 3.3 Estado de la billetera — `getWalletState()`

Devuelve cuatro señales que no deben colapsarse:

| Campo | Significado |
|---|---|
| `configured` | Hay API Key guardada |
| `enabled` | La cuenta tiene el flag de billetera (`false` **solo** ante un error identificado como flag apagado) |
| `reachable` | Se pudo consultar a Khipu |
| `balance` / `currency` / `add_funds_url` | Saldo y enlace de recarga (solo se acepta `https://`) |

Se cachea 30 s en `KHIPU_WALLET_CACHE`, con una huella MD5 de la API Key para que la caché
de una cuenta no se le sirva a otra. Usa los mismos `readConfigCache()` /
`writeConfigCache()` que la caché de medios de pago: JSON `{key, value, expires_at}` en
`Configuration`. Una entrada con el formato anterior cuenta como vencida. `getContent()` (pantalla de configuración) consulta
siempre con `$force = true`.

Un fallo de red **no** esconde el panel: solo lo hace `enabled === false`, que se
determina por `field === 'receiver_id'` en el error de Khipu, con el texto del mensaje
como refuerzo secundario (`KhipuRefundRules::WALLET_DISABLED_NEEDLE`).

### 3.4 Saldo reversable

La API de Khipu no expone ningún GET para consultar el saldo reversable de un pago: solo
llega en la respuesta del POST. Por eso se deriva localmente:

```
remaining = MIN(khipu_refund.remaining) del pedido   ← si hay reversas
          = order_payment.amount                     ← si no hay ninguna
```

Se toma el **mínimo**, no la fila más reciente: con dos reversas concurrentes la última
insertada puede traer un `remaining` mayor e inflar el saldo local.

### 3.5 Protección contra doble envío

Un nonce de un solo uso por empleado, guardado en `Configuration` con el nombre
`KHIPU_REFUND_NONCE_{id_employee}`:

- Se genera en el render del panel, y solo si no hay uno vigente (rotarlo en cada render
  invalidaría un formulario abierto en otra pestaña).
- Se consume con un `DELETE ... WHERE name = ? AND value = ?` crudo y se comprueba
  `Affected_Rows() === 1`. MySQL serializa ese DELETE, así que de dos peticiones
  simultáneas exactamente una gana.

Va en base de datos y no en la cookie justamente por eso: dos envíos simultáneos leen la
misma cookie y ambos la darían por válida. **Khipu no deduplica reversas**: dos envíos que
pasan son dos devoluciones de dinero.

Además: permiso `ROLE_MOD_TAB_ADMINORDERS_UPDATE`, `payment_id` leído del servidor (nunca
del formulario), confirmación en modal con respaldo a `confirm()`, y botón que se
deshabilita al enviar.

### 3.6 Reflejo contable

Controlado por `KHIPU_REFUND_ORDER_STATE` (`'refund'` por defecto, `''` para no tocar nada):

1. `OrderSlip` construido a mano por el monto reversado —no se usa
   `OrderSlip::createPartialOrderSlip()` porque en PS 8.1.7 no rellena los totales que su
   propio `$definition` declara requeridos y `add()` lanza. La parte sin impuesto se
   prorratea con la razón `total_paid_tax_excl / total_paid_tax_incl` del pedido.
2. Si el saldo reversable llega a 0, el pedido pasa a `PS_OS_REFUND`.

El circuito de reembolso nativo de PrestaShop nunca llama a la pasarela, así que registrar
el vale es puramente contable: no hay riesgo de doble devolución.

En la rama de éxito **ningún paso puede lanzar**: el dinero ya se movió en Khipu y un 500
en cara del admin lo llevaría a reintentar. Cada paso va en su propio `try/catch` y
degrada a nota en el pedido o a `PrestaShopLogger`.

### 3.7 Tabla `khipu_refund`

Una fila por reversa aceptada por Khipu.

| Columna | Contenido |
|---|---|
| `id_order`, `id_shop` | Pedido y tienda |
| `khipu_refund_id`, `payment_id` | Identificadores de Khipu |
| `type` | `full` \| `partial` |
| `refunded_amount`, `total_refunded`, `remaining` | Montos de la respuesta de Khipu |
| `currency`, `message` | Moneda y mensaje de Khipu (vacío = concretada de inmediato) |
| `id_employee`, `date_add` | Quién y cuándo |

**`uninstall()` no la borra**, a propósito: es el único registro que existe de la plata
devuelta y la API de Khipu no permite reconstruirlo.

---

## 4. Configuración persistida

| Clave (`Configuration`) | Contenido | Se borra al desinstalar |
|---|---|---|
| `KHIPU_API_KEY` | API Key v3 | Sí |
| `KHIPU_MERCHANTID` | Id de cobrador | Sí |
| `KHIPU_SECRETCODE` | Llave secreta (firma del webhook) | Sí |
| `KHIPU_MINUTES_TIMEOUT` | Minutos antes de cancelar un pedido impago (defecto 360) | Sí |
| `KHIPU_REFUND_ORDER_STATE` | `'refund'` o `''` | Sí |
| `KHIPU_WALLET_CACHE` | Caché JSON del estado de billetera (30 s) | Sí |
| `KHIPU_METHODS_TABLE` | JSON de la tabla de medios: `merchant_id` y una fila por id (`active`, `title`, `description`, `mode`, `new`). Ausente = se arma con la primera lista de la cuenta (ver §2.1) | Sí |
| `KHIPU_TITLE`, `KHIPU_DESCRIPTION`, `KHIPU_EMBEDDED`, `KHIPU_ENABLED_METHODS`, `KHIPU_REVIEWED_METHODS` | Ajustes del checkout de 4.5.2 y anteriores. Desde 4.5.3 solo se leen para armar la primera tabla; no se borran al actualizar | Sí |
| `KHIPU_PAYMENT_METHODS_CACHE` | Caché JSON de los medios de pago de la cuenta (5 min; 1 min si falló) más el último resultado bueno | Sí |
| `KHIPU_UNKNOWN_REF_LOGGED_AT` | Hora (Unix) del último aviso de retorno con referencia desconocida | Sí |
| `KHIPU_EXPIRY_PAUSED_UNTIL` | Hora (Unix) hasta la que el vencimiento automático está en pausa tras un fallo de Khipu | Sí |
| `KHIPU_CANCEL_TOKEN_SINCE` | Hora (Unix) desde la que la URL de cancelación de un cobro lleva `cancel_token`. La fijan la instalación y la actualización a 4.5.3 (o el primer cobro, si faltara) | Sí |
| `KHIPU_REFUND_NONCE_{id_employee}` | Nonce del formulario de reversa | Sí (por `LIKE`) |
| `KHIPU_API_KEY_REJECTED` | JSON de la marca de API Key rechazada: `fp` (huella `sha256(merchantID\|apiKey)`, 16 caracteres), `ts`, `last_ts`, `code`, `endpoint`, `recheck_at`. Global | Sí |
| `KHIPU_API_KEY_REJECTED_MAIL` | Huella por la que ya salió el correo (`''` si ninguna). Global | Sí |
| `KHIPU_SIGNATURE_MISMATCH` | JSON `{count, ts}` de notificaciones seguidas con firma que no calza con la Llave. Global | Sí |
| `KHIPU_SIGNATURE_LOOKUP` | Hora (Unix) de la última consulta a Khipu por una notificación cuya firma no calzó. Por tienda en multitienda | Sí |
| `PS_OS_KHIPU_OPEN` | Id del estado *Esperando pago Khipu* | **No** |

`getContent()` guarda solo los campos presentes en el POST: los ajustes están repartidos
en dos formularios (*Configuración Básica*, que lleva credenciales, minutos y la tabla de
medios, y *Billetera de reversas*) y `Tools::getValue()` devuelve `false` para un campo
ausente, así que escribir a ciegas borraría el otro panel. La tabla manda un marcador
(`methods_present`) cuando se muestra; sin él, o sin lista de medios de la cuenta, la tabla
no se toca. **Guardar** (`khipu_updateSettings`) guarda todo y, si cambiaron las credenciales, llama a
`verifyCredentials()` (consulta a Khipu sin caché, deja la lista fresca en
`KHIPU_PAYMENT_METHODS_CACHE` si responde bien y muestra el aviso verde, rojo o
amarillo). Al guardar se invalida `KHIPU_WALLET_CACHE`;
`KHIPU_PAYMENT_METHODS_CACHE` no se borra a propósito, porque guarda el último resultado
bueno (`last_good`) y borrarla lo perdería justo si Khipu está caído. Su huella
`md5(apiKey|merchantID)` la descarta sola si cambian las credenciales. Además, si en el
mismo POST cambian `apiKey` o `merchantID`, las filas enviadas son de la cuenta anterior:
no se aplican, y la tabla guardada (de otro `merchant_id`) da paso a una primera conexión.
También se borran `KHIPU_ENABLED_METHODS` y `KHIPU_REVIEWED_METHODS`, para que no se usen
para armar la tabla de la cuenta nueva.

**API Key y llave secreta enmascaradas (desde 4.5.2).** `config.tpl` las dibuja como
`<input type="password" autocomplete="new-password">` con el valor `******` si hay una
guardada (vacío si no); `getContent()` nunca asigna a Smarty la credencial real, solo
`data_apikey_display`, `data_secretcode_display` y `data_apikey_set`. Al guardar,
`KhipuCredentials::resolveSubmitted()` resuelve el valor efectivo de cada campo: solo
asteriscos (`/^\*+$/`) = el guardado; otro valor = ese valor sin espacios sobrantes;
vacío = se guarda vacío (borra la credencial). La comparación de `credentialsChanged`
usa esos valores efectivos, así que un guardado con la máscara no cuenta como cambio de
cuenta. Una llave secreta nueva no cuenta
como cambio de cuenta (como antes).

### Otros comportamientos desde 4.5.3

- **Avisos por credenciales (multitienda).** `KHIPU_API_KEY_REJECTED` es un mapa JSON
  huella → marca, `KHIPU_API_KEY_REJECTED_MAIL` una lista de huellas (`,huella,huella`) y
  `KHIPU_SIGNATURE_MISMATCH` un mapa huella del cobrador y la Llave → `{count, ts}`. Las tres
  son filas globales; cada tienda lee y escribe solo la entrada de sus credenciales, y dos
  tiendas con las mismas credenciales la comparten. Se guardan hasta 20 entradas y se
  sueltan las que llevan 30 días sin renovarse (`KhipuAlertRules::MAX_ENTRIES`, `ENTRY_TTL`).
- **Tabla de medios por tienda.** En el contexto de una tienda, si `KHIPU_METHODS_TABLE` no
  tiene fila propia de esa tienda y la heredada es de otro cobrador, la tabla se arma con
  los ajustes anteriores de la tienda (`KhipuMethodsTable::ownTable()` + `migrate()`) y se
  guarda en su fila. En tienda única no cambia nada.
- **URL de cancelación.** `cancel_url` lleva `cancel_token`, un HMAC-SHA256 de la
  referencia del pedido con `_COOKIE_KEY_` (`KhipuEmbeddedRules::cancelToken()`).
  `validate` con `return=cancel` lo exige para los pedidos creados desde
  `KHIPU_CANCEL_TOKEN_SINCE`. Sin `return` reconocido, `validate` redirige al inicio.
- **Un pedido por carro.** `KhipuCheckoutController` toma `GET_LOCK` con
  `KhipuEmbeddedRules::cartLockName()` (15 s) alrededor de `validateOrder()`; el segundo
  envío, al ver que el carro ya tiene pedido, vuelve al checkout. Tampoco crea el pedido
  con la API Key marcada como rechazada.
- **Cupones al cancelar.** `cancelOpenOrderOutcome()` (el único lugar donde el módulo
  cancela un pedido en espera) llama a `releaseCartRulesOf()`: suma una unidad a
  `cart_rule.quantity` por cupón, marca `order_cart_rule.deleted = 1` (la columna existe
  desde PrestaShop 1.7.7; sin ella solo vuelve la cantidad) y deja una nota privada.
  `restoreCartOf()` vuelve a agregar al carro los cupones del pedido que pasan
  `CartRule::checkValidity()`. Un cupón con `partial_use = 1` y `reduction_amount > 0` no
  se devuelve (`KhipuEmbeddedRules::couponCanBeReleased()`). No hay hook de cambio de
  estado: las cancelaciones hechas desde el administrador no pasan por acá.
- **Monto y moneda del pago.** En la notificación, con el pago confirmado como `done`,
  `KhipuEmbeddedRules::paymentMatchesOrder()` compara `amount` y `currency` de
  `GET /payments/{id}` con el total y la moneda del pedido. Si no coinciden, responde 400,
  no cambia el estado y deja una nota privada y una línea en el log (una sola vez).
- **Errores al registrar el pago.** Cualquier `Throwable` al procesar la notificación
  responde 500 (`processingFailed()`), para que Khipu la reintente.
- **Vencimiento.** `cancelExpiredOrders($limit)`: el checkout pasa
  `EXPIRED_CHECKOUT_BATCH` (3) y `hookActionCronJob()` corre el lote completo
  (`EXPIRED_BATCH`, 25). Un pedido que lanza una excepción al cancelarse se salta, queda
  en el log y la próxima pasada espera.
- **Reversas.** El controlador solo acepta pedidos con `module = khipupayment`, usa la API
  Key de la tienda del pedido y envía el monto ya normalizado. El aviso de resultado va
  atado al pedido que lo originó.
- **Correos.** `mails/` tiene carpeta para `es`, `ag`, `cb`, `mx`, `pe`, `ve` (iguales a
  `es`) y `en`; `KhipuAlertRules::isSpanishIso()` decide el idioma del asunto.
- **Asunto y detalle.** `KhipuApi::limitText()` recorta `subject` a 255 y `body` a 5.120
  caracteres, los máximos del OpenAPI de la API v3.

### Avisos al comercio (desde 4.5.3)

**API Key rechazada.** `KhipuApi::request()` pasa cada respuesta a un observador estático
(`KhipuApi::setObserver()`); el módulo registra `KhipuAlerts::onApiResponse()` en su
constructor y `KhipuPostBack` en su `init()` (el webhook no carga el módulo). Solo cuentan
las llamadas hechas con la API Key configurada ahora (una respuesta tardía de credenciales
viejas no marca ni limpia).

- **Qué es un rechazo:** `KhipuAlertRules::isRejection()`: `403` con cuerpo vacío o
  exactamente `Forbidden` (trim, sin distinguir mayúsculas), o `401` vacío o con JSON. Es lo
  que responde Khipu a una key falsa, revocada o vencida. Otro 403 con cuerpo, un 5xx o un
  timeout no marcan nada.
- **La marca:** se guarda en `KHIPU_API_KEY_REJECTED` con la huella de las credenciales.
  Mientras dure:
  - `hookPaymentOptions()` devuelve `[]` (antes incluso de `cancelExpiredOrders()`);
  - `getAccountMethods()` devuelve el último bueno sin llamar a la API;
  - «Habilitado» no se toca.
- **Avisos:**
  - `hookDisplayAdminAfterHeader()` muestra el aviso rojo, con enlace a la configuración, en
    todas las páginas del admin, a quien puede ver `AdminModulesSf` (o `AdminModules`);
  - `PrestaShopLogger` registra el rechazo la primera vez;
  - va un correo (`mails/{es,en}/khipu_api_key_rejected`) al `PS_SHOP_EMAIL`, una sola vez
    por huella: el turno se toma con un `UPDATE … WHERE value <> fp` sobre
    `KHIPU_API_KEY_REJECTED_MAIL`, que es atómico.
- **Confirmación antes de marcar:** en `KhipuAlerts::onApiResponse()`, un rechazo de unas
  credenciales que no están marcadas (`KhipuAlertRules::needsConfirmation()`) se confirma en
  el momento con una consulta de medios de pago (`confirmRejection()`). Solo si esa también
  es un rechazo se marca; si no, queda una línea en el log y Khipu se sigue ofreciendo. Con
  la marca ya puesta, otro rechazo no vuelve a confirmar.
- **Reprueba:** `KhipuAlerts::recheckApiKey()` hace una sola consulta de medios: cada 5 min
  durante la primera hora del rechazo (`KhipuAlertRules::RECHECK_FAST_WINDOW`) y después
  cada hora (`recheck_at`; un rechazo repetido no la posterga). Si la
  consulta no trae un rechazo ni un 2xx (sin respuesta, 5xx, 429), la siguiente es a los
  5 min (`KhipuAlertRules::retrySoon()`). La disparan:
  - `hookActionCronJob()`, del módulo «Tareas cron» (`cronjobs`), con `getCronFrequency()`
    cada hora;
  - `hookDisplayBackOfficeHeader()`, cuando ya toca, como respaldo sin ese módulo;
  - guardar el panel (`recheckApiKey(true)`);
  - nunca el checkout.
- **Se limpia** (marca y registro del correo):
  - con cualquier 2xx de la API con las credenciales de ahora;
  - cuando cambian las credenciales (la huella ya no calza y la marca se borra al leerla);
  - cuando el guardado de credenciales recibe la lista.

**Firmas que no calzan con la Llave.** En `KhipuPostBack::handlePOST()`, una firma inválida
cuenta solo si hay Llave configurada y tiene forma de Khipu
(`KhipuAlertRules::isWellFormedSignature()`: `t` de 13 dígitos entre −7 días y +5 min, `s` en
base64 de 44 caracteres) y la notificación es de un pago real de la tienda
(`isNotificationOfPaidPayment()`) que sigue sin registrar: el cuerpo nombra un pedido del
módulo, de la tienda que recibe la notificación y que aún no pasó por un estado pagado, trae
el `payment_id` guardado en ese pedido (comparado con `hash_equals()`) y Khipu, consultado
con la API Key de la tienda, dice que ese pago está pagado. La consulta a Khipu va al final y
con turno: `KhipuAlerts::claimSignatureLookup()` guarda la hora en `KHIPU_SIGNATURE_LOOKUP`
con un `UPDATE` condicionado antes de llamar a la API, y solo el request que cambia la fila
consulta; es una consulta por minuto por tienda como máximo. Con 3 seguidas,
`hookDisplayAdminAfterHeader()` muestra el aviso amarillo. Lo borran una firma válida o
guardar el panel; caduca a los 7 días. La respuesta es 401.

**Código HTTP de la notificación.** `KhipuPostBack` y `controllers/front/embedded.php` fijan el
código con `KhipuHttp::sendStatus()`, que manda `header('HTTP/1.1 503 Service Unavailable',
true, 503)`, no `http_response_code()`. Con PHP-FPM o CGI, `http_response_code()` no
reemplaza una línea de estado ya enviada (a Khipu le llegaría 200), y desde
PHP 8.5 además avisa. Si la salida ya empezó, queda en el log.

---

## 5. Instalación, actualización y desinstalación

`install()`:

1. Registra `paymentOptions`, `paymentReturn`, `displayAdminOrder`, `displayAdminOrderMainBottom`
   y los hooks de los avisos (`KhipuPayment::alertHooks()`: `displayAdminAfterHeader`,
   `displayBackOfficeHeader`, `actionCronJob`). `upgrade-4.5.3.php` registra los de los avisos
   en las tiendas que actualizan.
2. Crea la tabla `khipu_refund`.
3. Crea el tab oculto `AdminKhipuRefund` (`id_parent = -1`): sin tab, PrestaShop no genera
   token ni resuelve permisos para el controlador de admin.
4. `KHIPU_REFUND_ORDER_STATE = 'refund'`.
5. Crea el estado de pedido **Esperando pago Khipu** (`PS_OS_KHIPU_OPEN`), color `#4169e1`,
   no `logable`, sin correo.
6. No fija ajustes del checkout: `KHIPU_METHODS_TABLE` se arma con la primera lista de la
   cuenta (primera conexión, todo activo).

`upgrade/upgrade-4.4.0.php` entrega lo mismo a las tiendas ya instaladas (tabla, hooks,
tab, ajuste por defecto), todo idempotente. `upgrade-4.4.1.php`, `upgrade-4.5.0.php` y
`upgrade-4.5.2.php` no hacen nada: existen porque `KhipuVersionTest` exige un archivo por versión. En 4.5.0 no se
migran los ajustes nuevos: mientras no existan, el módulo usa sus valores por defecto
(título `Khipu`, descripción `Paga con tu banco`, Embebido y todos los medios de la cuenta).
Una tienda que actualiza conserva credenciales, pero debe volver a ingresar título y
descripción si quiere otros, y revisar los medios marcados.

**4.5.3 migra los ajustes del checkout a la tabla de medios.** `upgrade-4.5.3.php`
(`khipu_methods_table_from_legacy()`) arma la tabla sin llamar a Khipu, con los medios de
`KHIPU_REVIEWED_METHODS` en el orden del panel, y solo si no hay ya una tabla legible (correrlo
dos veces no cambia nada). Sin revisados no escribe: la arma `getMethodsTable()` con la misma
regla la primera vez que hay lista de la cuenta. La regla (`KhipuMethodsTable::migrate()`)
deja el checkout igual: activo = `KhipuMethods::isSelected()` con `KHIPU_ENABLED_METHODS`; un
medio fuera de los revisados entra con `new` y apagado; nombre =
`KhipuMethods::composeTitle(KHIPU_TITLE, id)` **sin recortar**; descripción =
`KHIPU_DESCRIPTION` (ausente = `Paga con tu banco`, vacía se respeta, sin recortar); modo =
`KHIPU_EMBEDDED` (ausente o distinto de `0` = Embebido) para los medios de Khipu Web.
`KhipuMethodsMigrationTest` compara, para varias configuraciones viejas, lo que ofrece la
tabla con lo que ofrecía `KhipuMethods::visibleMethodIds()`. Las claves viejas no se borran
(se puede volver a 4.5.x); se borran al desinstalar.

**4.5.2 no migra el modo de pago, por decisión.** `KHIPU_EMBEDDED` se lee tal como está
(ausente o distinto de `0` = Embebido), y lo que cambió es qué medios se abren en Khipu Web:
ahora `SIMPLIFIED_TRANSFER`, `LIGOPAY` y `NAVE`. Una tienda que tenía Embebido pasa a
embeber todo lo que se puede, sin casos especiales. Eso incluye a las cuentas solo con QR:
en 4.5.0 el interruptor estaba bloqueado en Redirección por no tener simplificada, pero el
valor guardado seguía siendo Embebido (el formulario no lo podía cambiar), así que al
actualizar su QR pasa al modal. Una tienda con `KHIPU_EMBEDDED = 0` no cambia.

> PrestaShop decide si ejecuta un upgrade comparando la versión instalada con la de
> `config.xml`. Al subir de versión hay que tocar **cuatro** lugares:
> `classes/KhipuVersion.php::PLUGIN`, `config.xml`, `config_es.xml` y el nombre del archivo
> en `upgrade/`.

`uninstall()` borra las claves de `Configuration` (incluidas `KHIPU_METHODS_TABLE` y las de título, descripción, modo y medios de 4.5.2), desregistra los hooks y elimina el tab.
Conserva la tabla `khipu_refund` y el estado de pedido.

---

## 6. Puntos a tener presentes

**`cancelExpiredOrders()` no es un cron.** Corre dentro de `hookPaymentOptions()`, es
decir cuando alguien llega al checkout. En tiendas con poco tráfico, los pedidos vencidos
pueden quedar en *Esperando pago Khipu* más allá del plazo. Cancela por `date_add` del
pedido, no por la fecha de creación del pago en Khipu. Si Khipu no responde algo útil para
un pedido (red, 401/403, 404, 429, 5xx), ese pedido se salta y el lote sigue con el resto:
uno solo que no se puede resolver no frena a los que vienen detrás (el lote va del más
antiguo al más nuevo, y antes ese pedido cortaba cada pasada). Si son
`KhipuEmbeddedRules::SWEEP_UNKNOWN_LIMIT` (2) seguidos, el problema se da por general
—Khipu caído, API key inválida— y se deja el resto del lote (`sweepStops()`). En los dos
casos, al terminar la pasada el vencimiento queda en pausa 5 minutos
(`KHIPU_EXPIRY_PAUSED_UNTIL`), para no repetir las llamadas en cada carga del checkout.
Límite conocido: dos o más pedidos sin resolver seguidos a la cabeza del lote sí frenan a
los de atrás. El número es bajo a propósito: cada llamada sin respuesta puede tardar hasta
15 segundos, y las paga la carga del checkout de un comprador. Los pedidos con la nota «Khipu pedido en revisión» no entran al lote: son los
que tienen el pago pagado sin notificación y los vencidos cuyo pago sigue vivo y Khipu no
deja borrar. Quedan en *Esperando pago Khipu* hasta que el comercio los resuelva a mano o
llegue la notificación.

**`validateOrder()` está sobrescrito.** `khipupayment.php` reimplementa el método de
`PaymentModule` (~700 líneas copiadas del core, con el ajuste de stock vía `StockManager`).
Es deuda asumida: cada subida de versión mayor de PrestaShop exige revisar que el método
siga alineado con el core.

**Dos vocabularios en los errores de Khipu.** El mensaje del flag de billetera cambió de
"reversas" a "devoluciones" entre agosto y septiembre de 2026. Por eso la detección se
apoya en `field === 'receiver_id'` y el texto es solo refuerzo, recortado antes del
sustantivo.

**Clases CSS según versión.** La ficha de pedido migró a Symfony/Bootstrap 4 en 1.7.7.
`KhipuPayment::adminOrderClasses()` devuelve el juego correcto (`panel`/`card`,
`pull-right`/`float-right`…). Cuando el mínimo soportado suba a 1.7.7, ese método se borra
y las clases vuelven a la plantilla.

**`logs/log.txt` no se usa.** Es un residuo; el módulo registra vía `PrestaShopLogger`
(**Parámetros avanzados → Registros**).

---

## 7. Desarrollo

### Tests

Cubren la lógica pura, sin PrestaShop ni red:

```bash
composer install       # instala PHPUnit (dependencia solo de desarrollo)
./vendor/bin/phpunit
```

Sin PHP en la máquina, sirve un contenedor:

```bash
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" composer:2 install
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" php:8.2-cli php vendor/bin/phpunit
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" php:7.2-cli php vendor/bin/phpunit
```

La suite usa **PHPUnit 8.5** a propósito: es el último que instala en PHP 7.2 y sigue
corriendo en 8.x, así que los tests se pueden correr en las dos puntas del rango
soportado. `composer.json` fija `config.platform.php` en `7.2.5` para que el
`composer.lock` resuelva siempre a versiones que instalan en el runtime más viejo, se
actualice desde donde se actualice. `phpunit.xml` no usa esquema ni opciones de una
versión en particular. PHP 7.1 (PrestaShop 1.7.0–1.7.6) queda fuera: ningún PHPUnit que
instale ahí corre también en PHP 8.

- `KhipuRefundRulesTest` — validación de montos, parseo de errores, clasificación de desenlaces
- `KhipuRefundServiceTest` — interpretación de respuestas con transporte inyectado
- `KhipuApiTest` — medios de pago y creación del pago, también con transporte inyectado
- `KhipuMethodsTest` — etiquetas, título compuesto, selección, disponibilidad, medios que se abren en Khipu Web, medio obligatorio y rangos por monto en soles (LigoPay y transferencia normal)
- `KhipuAlertsTest` — API Key rechazada (qué es rechazo, huella, marca, confirmación antes de marcar, reprueba cada 5 min la primera hora y después cada hora), firmas que no calzan (forma, pago real de la tienda sin registrar, turno de una consulta por minuto, umbral 3, caducidad), correo, línea de estado HTTP, observador de `KhipuApi` y cableado en el módulo y la notificación
- `KhipuIconsTest` — ícono por medio y país según la moneda (CLP, PEN, ARS, otra → Chile), ícono anterior de la simplificada en PE/AR, que cada archivo exista y que los SVG no tengan scripts ni referencias externas
- `KhipuMethodsTableTest` — tabla de medios: leer y guardar, primera conexión, medio nuevo, desaparece y vuelve, ediciones del panel (activo, nombre, descripción, modo), lo que ve el checkout
- `KhipuMethodsMigrationTest` — migración a la tabla: mismo texto, descripción y modo que la 4.5.2, mismos medios ofrecidos y el script `upgrade-4.5.3.php`
- `KhipuReviewedMethodsTest` — (reglas de 4.5.2, que la migración reutiliza) medios revisados: llenado inicial al actualizar, medio nuevo oculto y marcado en el panel, guardar, desaparece y vuelve, Khipu sin responder, interruptor Embebido
- `KhipuCheckoutWiringTest` — lee el código: que el checkout, el JS y el panel usen esas reglas
- `KhipuEmbeddedRulesTest` — `payment_id`, URL https, cuándo se puede cancelar el embebido y qué hacer con un pago guardado según el código HTTP
- `KhipuExpiredAndOtherPaymentTest` — retomar con el cobro vencido (`expires_date` con la hora del servidor, fechas ilegibles) y notificación de un cobro distinto del guardado (y borrado del último guardado), pedido cancelado que recibe un pago, más su cableado
- `KhipuVersionTest` — coherencia de versiones
- `KhipuCredentialsTest` — credenciales enmascaradas: máscara, guardado y la página del panel. El
  render real de `config.tpl` usa el Smarty de la tienda: se busca en `KHIPU_SMARTY_DIR` (la
  carpeta `vendor/smarty/smarty` de PrestaShop) o en `/var/www/html/vendor/smarty/smarty`; sin él,
  ese test se salta

Toda lógica nueva debería poder probarse igual: si necesita red, va en una clase con
transporte inyectable (`KhipuApi`, `KhipuRefundService`); si es una decisión, va en
`KhipuRefundRules`. Lo que queda dentro de un controlador de PrestaShop no se puede
probar sin levantar la tienda.

Comprobación de sintaxis en las dos puntas del rango soportado:

```bash
docker run --rm -v "$PWD":/app -w /app php:7.4-cli \
  bash -c 'find . -name "*.php" -not -path "./vendor/*" | xargs -n1 php -l'
```

### Empaquetado

```bash
./package.sh     # genera dist/khipupayment.zip
```

Copia el repo a `../prestashop-khipu-release/khipupayment/`, elimina lo que es del
repositorio y no del módulo (`.git`, `tests/`, `phpunit.xml`, `package.sh`, `composer.*`,
`vendor/`, `docs/`, archivos de IDE) y comprime. **El directorio dentro del zip debe
llamarse `khipupayment`**: PrestaShop identifica el módulo por ese nombre.

`vendor/` se excluye explícitamente: después de un `composer install` ahí vive PHPUnit, y
no tiene nada que hacer dentro de una tienda en producción.

### Publicación

El zip se publica como asset de un release en
<https://github.com/khipu/prestashop-khipu/releases>, y la documentación de
docs.khipu.com enlaza a ese archivo. Al publicar una versión nueva hay que actualizar ese
enlace en la documentación.

### Checklist para subir de versión

1. `classes/KhipuVersion.php` → `PLUGIN`
2. `config.xml` y `config_es.xml` → `<version>`
3. `upgrade/upgrade-{x_y_z}.php` si hay cambios de esquema, hooks o ajustes nuevos
4. Tests en verde
5. `./package.sh` y probar el zip sobre una instalación previa (no sobre una limpia: lo que
   se rompe es la ruta de actualización)
6. Release en GitHub + actualizar el enlace en docs.khipu.com
