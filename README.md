# Khipu para PrestaShop

Módulo oficial de [Khipu](https://khipu.com) para recibir pagos por transferencia en
PrestaShop, con soporte de reversas (devolución de dinero) desde la ficha del pedido.

- **Módulo:** `khipupayment` · **Versión:** 4.5.2 · **API de Khipu:** v3
- **Compatibilidad:** PrestaShop 1.7 – 8.x, PHP con extensión cURL habilitada

## Documentación

| Para | Documento |
|---|---|
| Instalar, configurar, operar, reversar y actualizar | [docs/manual-comercio.md](docs/manual-comercio.md) |
| Arquitectura, flujos, API, desarrollo y empaquetado | [docs/manual-tecnico.md](docs/manual-tecnico.md) |
| Manual publicado | [docs.khipu.com → Ecommerce → Prestashop](https://docs.khipu.com/payment-solutions/instant-payments/khipu-ecommerce#prestashop) |

## Instalación rápida

1. Descarga `khipupayment.zip` desde la
   [última versión publicada](https://github.com/khipu/prestashop-khipu/releases/latest).
2. En el back-office: **Módulos → Añadir nuevo módulo**, sube el zip e instala.
3. **Configurar** el módulo y completar **API Key**, **ID Cobrador** y **Llave secreta**
   (los tres están en tu cuenta Khipu, en *Opciones de la cuenta → Para integrar Khipu a
   tu sitio web*).
4. Ajustar el **título** (defecto: `Khipu`), la **descripción** (defecto: `Paga con tu
   banco`), el **modo de pago**, los **medios** que quieres ofrecer y los **minutos** de
   espera antes de cancelar un pedido impago (defecto: 360), y guardar.

Requiere que la tienda sea alcanzable por HTTPS desde Internet: Khipu confirma cada pago
mediante una notificación a `https://<tu-tienda>/modules/khipupayment/validate.php`.

## Medios de pago

El checkout muestra **una fila por medio de pago**, con el nombre `{Título} - {Medio}`
(por defecto, `Khipu - Transferencia normal`):

| Medio | Imagen |
|---|---|
| **Transferencia normal** | Sí |
| **Transferencia simplificada** | Sí |
| **LigoPay** | No |
| **Pago por QR** (Argentina) | No |

Una fila aparece cuando **tu cuenta Khipu tiene ese medio habilitado** (el módulo lo
consulta en `paymentMethods`) **y** lo dejaste marcado en el panel de configuración. El
módulo no aplica reglas por moneda ni por país: lo que decide es tu cuenta. La restricción
de monedas y países de **Preferencias de pago** de PrestaShop sigue valiendo, porque es de
la plataforma. En Perú no hay botón único: cada medio que tenga tu cuenta (por ejemplo,
transferencia normal y LigoPay) tiene su propia fila; en Argentina, el pago por QR y la
transferencia simplificada también.

Si Khipu no responde un momento, el checkout sigue mostrando los medios del último
resultado bueno.

## Modo de pago: Embebido o Redirección

Un interruptor en el panel (Embebido a la izquierda, por defecto; Redirección a la derecha):

- **Embebido** abre Khipu Web dentro de la tienda. Aplica a la **transferencia
  simplificada** y al **pago por QR** (LigoPay o NAVE); la transferencia normal siempre
  redirige al sitio de Khipu.
- **Redirección** lleva al comprador al sitio de Khipu.

El interruptor se puede mover si tu cuenta tiene al menos uno de esos medios (transferencia
simplificada, LigoPay o NAVE); con solo transferencia normal queda fijo en Redirección. En
los dos modos el pago se crea limitado al medio que eligió el comprador: Khipu le muestra
directo los bancos o el QR, sin ofrecerle otro medio. La excepción es la transferencia
normal: su pago se crea sin limitar el medio y el comprador va a la página de transferencia
de Khipu. En soles, LigoPay y la transferencia normal se reparten por monto: la fila de
LigoPay se muestra hasta 500 soles (tope fijo de Ligo para todos sus QR, no se puede
modificar) y la de transferencia normal solo sobre 500 soles, como hace Khipu. Si Khipu Web no carga en 10 segundos, se redirige al sitio de
Khipu. Si el pago embebido termina en error (incluido el abandono, cuando Khipu Web lo informa así), se muestra el motivo, el pedido se cancela y el carro se rehace en segundo plano, y el comprador vuelve con un enlace cuando termina de leerlo (la página no cambia sola).

> **Seguridad y servicios externos:** el módulo llama a la API de Khipu
> (`https://payment-api.khipu.com`). En modo embebido, además, el navegador del comprador
> carga `https://js.khipu.com/v1/kws.js`.

## Cambios en 4.5.2

- **Embebido también para el pago por QR.** Con el modo Embebido, LigoPay y NAVE se abren
  en Khipu Web dentro de la tienda, igual que la transferencia simplificada. La
  transferencia normal siempre va por redirección.
- **Cada pago se crea limitado al medio elegido.** Khipu muestra directo los bancos o el
  QR. La excepción es la transferencia normal, que se crea sin limitar el medio.
- **LigoPay se ofrece hasta 500 soles.** Sobre ese total la fila no aparece.
- **La transferencia normal en soles se ofrece solo sobre 500 soles.** Con 500 o menos la
  fila no aparece, tenga o no la cuenta LigoPay: bajo ese monto Khipu solo deja LigoPay, y
  un pedido hecho con transferencia normal terminaba abriendo LigoPay. Con 500,00 exactos
  la fila es de LigoPay; ese borde está confirmado por Khipu. CLP y ARS no
  cambian. Si alguien llega a pagar con un medio fuera de su rango, ve un mensaje que lo
  explica y vuelve a elegir, sin que se cree el pedido.
- **Pedidos que ya no quedan en espera para siempre.** Si el pago de un pedido ya no existe
  en Khipu, o la cuenta configurada no lo ve, el pedido se cancela (con una nota privada en
  el segundo caso). Un pago que Khipu da por pagado sin que haya llegado la notificación no
  se cancela: el pedido queda con la nota «Khipu pedido en revisión».
- **Pedido vencido con el cobro aún vigente.** Si Khipu no deja borrar un cobro que sigue
  vigente, el pedido no se cancela (nunca se cancela un pedido cuyo cobro se puede pagar).
  Queda una sola vez con la nota «Khipu pedido en revisión» y sale del vencimiento
  automático, en vez de reintentarse en cada visita al checkout.
- **Cancelar dentro del modal vuelve a la tienda.** Si el comprador cancela o el pago
  falla en Khipu Web, el modal se cierra y la página de pago muestra el motivo con el
  enlace «Volver a mi carrito», sin pasar por la pantalla final de Khipu.
- **Volver de Khipu cancelando un pedido que ya está pagado** lleva a la confirmación del
  pedido. Antes llevaba al inicio de la tienda.
- **Se consulta el cobro antes de borrarlo.** Al cancelar un pedido (vencimiento, el
  comprador que cancela, retomar con el cobro vencido) el módulo primero pregunta a Khipu
  por el cobro: uno pagado o en verificación no se borra y el pedido no se cancela. Antes
  se borraba primero y se preguntaba solo si Khipu no dejaba borrarlo.
- **Vencimiento automático más cuidadoso.** Si Khipu no responde, la revisión de pedidos
  vencidos se pausa 5 minutos en vez de reintentar en cada visita al checkout. Un pedido
  que no se puede resolver se salta y los demás se siguen revisando.
- **Un medio nuevo en tu cuenta Khipu no aparece solo en el checkout.** Si Khipu habilita
  un medio que no revisaste en la configuración del módulo, no se ofrece a los compradores
  (ni por la dirección directa del medio) hasta que lo marques en **Medios de pago a
  mostrar** y guardes. En la configuración aparece desmarcado y con la etiqueta «Nuevo».
- **API Key y Llave secreta ocultas en la configuración.** Los dos campos se muestran como
  `******` y la página ya no trae la credencial guardada. Para cambiarla, borra los
  asteriscos y escribe la nueva; si guardas sin tocarlos, se mantiene la que estaba (y la
  selección de medios no se pierde). Un campo vacío al guardar borra esa credencial. El ID de
  cobrador sigue visible.
  Un medio que desaparece de tu cuenta y vuelve queda como lo dejaste.
- **Retomar un pedido con el cobro vencido.** Si el comprador vuelve a un pedido Embebido
  cuyo cobro ya venció en Khipu (Khipu lo sigue dando por pendiente, pero lo abría sin
  ningún banco para elegir), el módulo borra el cobro, cancela el pedido con una nota
  privada, rehace el carro y lleva al checkout con un aviso para pagar de nuevo. Se usa la
  hora del servidor; un vencimiento ilegible no cuenta como vencido, y un cobro que se está
  pagando o del que Khipu no responde no se toca.
- **Notificación de un cobro distinto del guardado.** Antes bastaba con que el cobro
  tuviera la referencia del pedido. Ahora, si no es el cobro guardado en el pedido, solo
  se acepta si Khipu confirma con las credenciales de la tienda que es de esta cuenta, está
  pagado y tiene la referencia, el monto y la moneda del pedido; queda una nota privada
  con el cobro con que se pagó, y el último cobro guardado se borra en Khipu para que no se
  pague dos veces (si está pagado, en verificación o no se puede borrar, queda otra nota).
  Si no, se rechaza sin tocar el pedido y se registra en el log. Si Khipu no responde, se
  pide a Khipu que reintente.
- **Un pedido cancelado ya no revive con un pago tardío.** Si Khipu confirma el pago de un
  pedido que ya estaba cancelado, el pedido no cambia de estado, no se factura, el stock no
  se toca y no se manda correo. Queda una nota privada para el comercio con el cobro y el
  monto (una sola, aunque la notificación se repita) y una línea en el log. Antes pasaba a
  «Pago aceptado», se facturaba y volvía a descontar el stock.
- Sin cambios de base de datos ni ajustes que migrar.

**Al actualizar desde 4.5.0:** el modo guardado se respeta tal cual. Si la tienda tenía
Embebido, todo lo que se puede abrir dentro de la tienda pasa a hacerlo: la transferencia
simplificada y el pago por QR. Eso incluye a las tiendas que solo tienen QR (LigoPay o
NAVE, sin simplificada): en 4.5.0 su interruptor estaba fijo en Redirección y ahora el QR
se abre dentro de la tienda. Para volver al sitio de Khipu, cambia el interruptor a
Redirección. Las tiendas en Redirección no cambian.

Los medios que la tienda ofrece hoy se siguen ofreciendo sin hacer nada: la primera vez
que el módulo consulta los medios de la cuenta tras actualizar, los toma como revisados.
Desde ahí, solo un medio que Khipu habilite después queda oculto hasta revisarlo.

## Actualizar a 4.5.0

Los ajustes nuevos no se migran. Tras actualizar, el título y la descripción vuelven a sus
valores por defecto: vuelve a ingresarlos si quieres otros, y revisa los medios marcados
(por defecto se ofrecen todos los de tu cuenta). El modo por defecto es Embebido.

## Desarrollo

```bash
composer install       # PHPUnit (dependencia solo de desarrollo)
./vendor/bin/phpunit   # tests de la lógica pura (sin PrestaShop ni red)
./package.sh           # genera dist/khipupayment.zip
```

Tienda de pruebas con Docker (PrestaShop + MySQL, módulo montado desde el
repositorio):

```bash
cd dev && docker compose up -d      # http://localhost:8080/admin-khipu
```

Instrucciones completas —incluido cómo simular la notificación de pago de Khipu
sin exponer la tienda a Internet— en [dev/README.md](dev/README.md).

Detalles de arquitectura, versionado y checklist de release en
[docs/manual-tecnico.md](docs/manual-tecnico.md).

## Soporte

**soporte@khipu.com** — indica versión del módulo y de PrestaShop, número de pedido y, en
reversas, el ID de pago que queda en la nota del pedido. Nunca envíes tu Llave secreta ni
tu API Key.

Para PrestaShop 1.5 y 1.6 (sin soporte): <https://github.com/khipu/prestashop1.6-khipu>
