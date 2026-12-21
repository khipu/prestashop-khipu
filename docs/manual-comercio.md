# Khipu en PrestaShop

Guía para instalar, configurar, operar y actualizar Khipu como medio de pago en PrestaShop.

Este contenido está escrito para publicarse en la sección **Prestashop** de
[docs.khipu.com → Ecommerce](https://docs.khipu.com/payment-solutions/instant-payments/khipu-ecommerce#prestashop).

---

## Antes de empezar

Necesitas:

- Una cuenta habilitada para cobrar en [khipu.com](https://khipu.com/login/auth).
- PrestaShop **1.7 a 8.x**.
- PHP **7.1 o superior**, con la extensión **cURL** habilitada en el servidor.
- La tienda publicada en **HTTPS** y accesible desde Internet: Khipu confirma el pago
  llamando a una URL de tu tienda. Si esa URL no es alcanzable, los pedidos quedan
  esperando pago aunque el cliente haya pagado.
- El archivo `khipupayment.zip` de la
  [última versión publicada](https://github.com/khipu/prestashop-khipu/releases/latest).

De tu cuenta Khipu vas a ocupar tres datos, todos en **Opciones de la cuenta → Para
integrar Khipu a tu sitio web**:

| Dato | Para qué lo usa el módulo |
|---|---|
| **Id de cobrador** | Identifica tu cuenta al pedir los medios de pago y al validar cada notificación de pago. |
| **Llave secreta** | Verifica la firma de las notificaciones que envía Khipu. Sin ella, ningún pago se marca como pagado. |
| **Api Key** | Autentica las llamadas del módulo a la API de Khipu (crear pagos y reversar). Se crea en esa misma sección. |

Los tres son obligatorios. Trátalos como credenciales: no los compartas ni los pegues
en tickets, correos ni capturas de pantalla.

---

## Instalación y configuración

1. Descarga el archivo `khipupayment.zip` desde la
   [última versión publicada](https://github.com/khipu/prestashop-khipu/releases/latest).
2. Abre el administrador de tu tienda PrestaShop e ingresa con tu usuario y contraseña.
3. En el menú, ve a **Módulos → Módulos** (en PrestaShop 8: **Módulos → Administrador de módulos**).
4. Arriba a la derecha, clic en **Añadir nuevo módulo** (o **Subir un módulo**).
5. Selecciona el `khipupayment.zip` que descargaste y súbelo. Si aparece una advertencia
   de origen del módulo, presiona **Seguir con la instalación**.
6. Cuando termine, busca **khipu** en la lista de módulos y presiona **Configurar**.
7. En otra pestaña entra a [tu cuenta de Khipu](https://khipu.com/login/auth), clic en
   **Opciones de la cuenta** y baja hasta **Para integrar Khipu a tu sitio web**. Ahí
   están tu **Id de cobrador** y tu **Llave secreta**, y ahí mismo puedes crear tu **Api Key**.
8. Vuelve a PrestaShop y completa, en **Configuración Básica**:
   - **API Key**
   - **ID Cobrador**
   - **Llave secreta**

   La API Key y la Llave secreta se muestran como `******` una vez guardadas: el panel
   no vuelve a mostrarlas. Para cambiar una, borra los asteriscos y escribe la nueva; si
   guardas sin tocarlas, se mantienen. Si dejas el campo vacío y guardas, esa credencial
   se borra y Khipu deja de funcionar hasta que la vuelvas a ingresar.
   - **Minutos para realizar el pago**: cuánto tiempo esperas el pago antes de cancelar
     el pedido y devolver el stock. Por defecto **360** (6 horas).
9. Presiona **Guardar**. El módulo guarda las credenciales, le pregunta a Khipu si las
   acepta (verás un aviso verde, rojo o amarillo) y trae los medios de pago de tu cuenta.
10. Revisa la tabla **Medios de pago**: una fila por cada medio que tu cuenta tiene
    habilitado (ver [Medios de pago](#medios-de-pago-que-verás-en-el-checkout)), con estas
    columnas:
    - **Activo**: si se ofrece en el checkout. La primera vez que conectas una cuenta,
      todos quedan activos.
    - **Nombre en el checkout**: el texto completo de la fila. Por defecto
      **Khipu - {Medio}** (por ejemplo, «Khipu - Transferencia simplificada»). Hasta 60
      caracteres, sin HTML. Si lo dejas vacío, se conserva el anterior.
    - **Descripción**: el texto que ve el comprador al elegir ese medio. Por defecto
      **Paga con tu banco**. Hasta 255 caracteres; puede quedar vacía.
    - **Modo**: **Embebido** o **Redirección** (ver
      [Modo de pago](#modo-de-pago-embebido-o-redirección)). La transferencia normal dice
      «Siempre redirige».

    Una fila apagada conserva su nombre, su descripción y su modo. Se omiten los medios
    que no sirven para pagar una compra (por ejemplo, el débito directo). Si tu cuenta
    tiene un medio que este módulo todavía no sabe cobrar, verás su fila pero no aparecerá
    en el checkout.
11. Presiona **Guardar**. Listo: Khipu ya aparece como medio de pago en tu tienda.

> **Verifica la instalación con una compra de prueba de monto bajo.** Es la forma más
> rápida de confirmar que el servidor recibe la notificación de Khipu y que el pedido
> pasa a *Pago aceptado*.

### Medios de pago que verás en el checkout

El módulo consulta a Khipu qué medios tiene habilitados tu cuenta y muestra **una fila por
cada uno**, con el nombre y la descripción de su fila en la tabla. Con los nombres por
defecto:

| Fila en el checkout | Ícono |
|---|---|
| **Khipu - Transferencia normal** | El de tu país: Chile, Perú o Argentina |
| **Khipu - Transferencia simplificada** | El de Chile; en Perú y Argentina, el anterior |
| **Khipu - LigoPay** | QR de Perú |
| **Khipu - Pago por QR** | QR de Argentina |

El país del ícono sale de la moneda con que paga el comprador: pesos chilenos → Chile,
soles → Perú, pesos argentinos → Argentina. Con otra moneda se usan los de Chile.

- Una fila aparece solo si **tu cuenta Khipu tiene ese medio habilitado** y su fila está
  **activa** en la tabla **Medios de pago**. Al configurar el módulo por primera vez (o al
  cambiar de cuenta) quedan activos todos los que tu cuenta tiene.

### Medios nuevos en tu cuenta

Si Khipu habilita un medio en tu cuenta después de que configuraste el módulo, **no aparece
solo en el checkout**: nadie lo revisó todavía. Mientras tanto:

- No se ofrece a tus compradores, ni siquiera entrando a la dirección del medio.
- En la tabla **Medios de pago** aparece apagado, con la etiqueta **«Nuevo, sin
  habilitar»**, y arriba de la tabla un aviso dice que Khipu habilitó medios nuevos.
- Para ofrecerlo, actívalo y guarda. Si guardas sin activarlo, queda revisado y apagado, y
  la etiqueta desaparece.
- Si un medio desaparece de tu cuenta y vuelve, queda como lo dejaste: con su nombre, su
  descripción, su modo y activo o no. No vuelve a aparecer como «Nuevo».
- Si Khipu no responde, el módulo no olvida lo que revisaste ni habilita nada nuevo.

- **Orden:** la transferencia simplificada se muestra siempre primero y la transferencia normal siempre al final, tanto en la tabla «Medios de pago» como en el checkout. Los demás medios, si los hay, quedan en medio en el orden en que Khipu los entrega. Son dos reglas independientes: si tu cuenta solo tiene, por ejemplo, simplificada y normal, salen en ese orden.
- El módulo **no aplica reglas por moneda ni por país**: lo único que decide es lo que tu
  cuenta tiene habilitado. Lo que sí sigue valiendo es la restricción de monedas y países
  de **Módulos → Pagos → Preferencias** de PrestaShop, que es de la plataforma.
- **En Perú no hay un botón único.** Cada medio que tenga tu cuenta tiene su propia fila
  (por ejemplo, transferencia normal y LigoPay), igual que en Chile.
- **En Argentina, el QR es su propia fila.** «Khipu - Pago por QR» lleva al comprador a un
  código QR que escanea con la app de su banco o billetera; la transferencia simplificada
  aparece aparte, si tu cuenta la tiene.
- **LigoPay solo se ofrece hasta 500 soles.** Es un tope fijo de Ligo para todos sus QR y
  no se puede modificar: si el total del
  carro lo supera, la fila «Khipu - LigoPay» no aparece y el comprador ve los demás medios.
- **La transferencia normal en soles solo se ofrece sobre 500 soles.** Con 500 soles o
  menos Khipu solo deja pagar con LigoPay, así que la fila «Khipu - Transferencia normal»
  no aparece, tenga o no tu cuenta LigoPay. Por ejemplo, con simplificada y transferencia
  normal y un total de 300 soles, el comprador ve solo la simplificada; con 500,01 ve las
  dos. Con 500,00 exactos se ofrece LigoPay y no la transferencia normal (ese borde está
  confirmado por Khipu). En pesos chilenos y argentinos no cambia nada.
- **Si el comprador llega a pagar con un medio fuera de su rango** (por ejemplo, cambió el
  carro después de elegir), ve un mensaje que le dice hasta cuánto o desde cuánto se acepta
  ese medio y vuelve a elegir. No se crea el pedido.
- **Cada fila cobra solo con su medio.** El pago se crea limitado al medio elegido, así que
  Khipu muestra directo los bancos o el QR, sin ofrecer otro medio. La excepción es la
  transferencia normal: su pago no se limita, y el comprador va a la página de
  transferencia de Khipu.
- Si Khipu no responde un momento, el checkout sigue mostrando los medios del **último
  resultado bueno**, para que tu tienda no se quede sin Khipu por una caída corta. Si
  nunca se pudo consultar (tienda nueva o credenciales recién cambiadas), no se muestra
  ninguna fila.

Si no aparece ninguna fila, revisa las credenciales: con una API Key o un Id de cobrador
incorrectos, la consulta a Khipu falla y el módulo no ofrece ningún medio de pago.

### Modo de pago: Embebido o Redirección

Cada fila de la tabla **Medios de pago** tiene su **Modo**, un interruptor de dos
extremos: **Embebido** a la izquierda (el valor por defecto) y **Redirección** a la
derecha. Así puedes, por ejemplo, abrir la transferencia simplificada dentro de la tienda
y mandar el QR al sitio de Khipu.

- **Embebido** abre Khipu dentro de tu tienda, en una ventana sobre la página de pago.
- **Redirección** lleva al comprador al sitio de Khipu.

Dos cosas que conviene saber:

- **Embebido vale para la transferencia simplificada y para el pago por QR** (LigoPay o
  NAVE). La transferencia normal siempre redirige al sitio de Khipu.
- La fila de la transferencia normal no tiene interruptor: dice «Siempre redirige».

Si el modo embebido no logra cargar en 10 segundos, el comprador pasa al sitio de Khipu. Si
el pago embebido termina en error (incluido el abandono, cuando Khipu Web lo informa
así), la página muestra el motivo que entrega Khipu (por ejemplo, que no hay saldo
disponible) y no cambia sola de página, para que el comprador alcance a leerlo. Mientras
tanto el pedido se cancela, se borra el pago en Khipu y el carro vuelve a quedar armado;
cuando termina, aparece el enlace «Volver a mi carrito» para que lo intente de nuevo.

> **Seguridad y servicios externos.** El módulo se comunica con la API de Khipu
> (`https://payment-api.khipu.com`) desde tu servidor. En modo **Embebido**, además, el
> **navegador del comprador** carga el script `https://js.khipu.com/v1/kws.js`. Si tu
> tienda usa una política de seguridad de contenido (CSP), permite ese dominio.

---

## Cómo avanza un pedido pagado con Khipu

1. El cliente elige Khipu en el checkout. PrestaShop crea el pedido en el estado
   **Esperando pago Khipu** y descuenta el stock.
2. El cliente paga en Khipu: redirigido a su sitio o, en modo embebido con la
   transferencia simplificada o el pago por QR, dentro de tu tienda.
3. Khipu notifica el pago a tu tienda. El módulo verifica la firma, el Id de cobrador y
   el monto; si todo calza, el pedido pasa a **Pago aceptado** y queda registrado el
   identificador del pago de Khipu.
4. El cliente vuelve a la tienda y ve la confirmación del pedido.

Casos que no terminan en pago:

- **El cliente cancela en Khipu** (o el pago embebido termina en error): el pedido pasa a
  **Cancelado** y se le ofrece volver a comprar. En el embebido se le muestra antes el
  motivo del error.
- **El cliente nunca paga**: el pedido queda en *Esperando pago Khipu* hasta superar los
  minutos configurados; entonces pasa a **Cancelado** y se recupera el stock.
- **El cliente vuelve a un pedido embebido cuando su cobro ya venció en Khipu** (los cobros
  vencen a las 24 horas): el módulo borra el cobro, el pedido pasa a **Cancelado** con una
  nota privada, y el cliente vuelve al checkout con su carro y un aviso para pagar de
  nuevo. Si el cobro se está pagando o Khipu no responde, no se toca.

> La cancelación automática de pedidos vencidos se ejecuta cuando algún visitante llega
> al checkout, no con un proceso programado. En tiendas con poco tráfico, un pedido puede
> quedar vencido y aún visible como *Esperando pago Khipu* hasta la siguiente visita al
> checkout. Un pago que llega cuando el pedido ya está cancelado **no** lo marca como
> pagado: el pedido sigue cancelado (sin factura, sin correo y sin tocar el stock) y queda
> una nota privada con el cobro y el monto para que decidas qué hacer (ver
> [Solución de problemas](#solución-de-problemas)). Normalmente no pasa: al cancelar, el
> módulo borra el cobro en Khipu.

**El estado *Pago aceptado* depende de la notificación de Khipu, no del regreso del
cliente a la tienda.** Si un cliente paga y el pedido sigue en *Esperando pago Khipu*,
el problema está en que tu servidor no recibió esa notificación (ver
[Solución de problemas](#solución-de-problemas)).

---

## Reversas (devolución de dinero al cliente)

Desde la versión **4.4.0** puedes devolverle el dinero a un cliente desde la ficha del
pedido, sin salir de PrestaShop.

### Requisitos

- La **billetera de reversas** debe estar habilitada en tu cuenta Khipu. Si no la tienes,
  solicítala a **soporte@khipu.com**.
- La billetera debe tener **saldo**: el dinero que se devuelve sale de ahí, no del pago original.
- El pedido debe haber sido pagado con Khipu por este módulo.
- El empleado que reversa necesita permiso de **edición sobre Pedidos**.

### Cómo reversar

1. Entra al pedido en **Pedidos → Pedidos** y ábrelo.
2. Baja hasta el panel **Reversa Khipu** (queda bajo el bloque de pago).
3. Revisa los dos saldos que muestra el panel —son distintos y conviene no confundirlos:
   - **Saldo reversable de este pedido**: cuánto queda por devolver de ese pago.
   - **Saldo de la billetera de reversas**: cuánto dinero tienes disponible para devolver.
     Desde ahí puedes **Recargar**.
4. Elige el tipo de reversa:
   - **Total**: devuelve todo el saldo reversable del pedido.
   - **Parcial**: devuelve el monto que indiques (usa el punto como separador decimal).
5. Presiona **Reversar** y confirma en el cuadro de diálogo.

Cada reversa queda en el historial del panel, con fecha, tipo, monto devuelto y saldo
restante, y además como nota privada en el pedido.

### Qué esperar después

- **Las reversas se concretan en el ciclo diario de Khipu**, no al instante. El panel te
  lo indica cuando la reversa queda en proceso.
- Puedes hacer **varias reversas parciales** sobre un mismo pedido hasta agotar el saldo.
- **Una reversa no se puede deshacer.**
- Khipu solo permite reversar dentro de los **180 días** siguientes a la conciliación del pago.
- Si la billetera no tiene saldo suficiente, la reversa se solicita igual, pero conviene
  recargarla para que alcance a concretarse: el panel te lo advierte y te ofrece el enlace.

### Cómo se refleja en la contabilidad de PrestaShop

En la configuración del módulo, panel **Billetera de reversas**, eliges qué hace
PrestaShop cuando reversas:

| Opción | Qué hace |
|---|---|
| **Registrar vale y marcar Reembolsado al agotar el saldo** (por defecto) | Genera un vale por el monto devuelto y, cuando el saldo reversable del pedido llega a cero, cambia el pedido a **Reembolsado**. La contabilidad refleja la reversa al solicitarla. |
| **— No cambiar —** | No toca el estado ni la contabilidad. Solo queda el registro en el panel y la nota en el pedido. |

Dos advertencias sobre la opción por defecto:

- La contabilidad refleja la reversa **al solicitarla**, no cuando Khipu la concreta en su
  ciclo diario.
- El estado **Reembolsado** envía correo al cliente si así lo tienes configurado en
  **Estados de pedido**.

El circuito de reembolsos propio de PrestaShop (los botones nativos de la ficha de pedido)
**no** mueve dinero en Khipu: la plata solo vuelve por el panel **Reversa Khipu**.

---

## Actualización del plugin

El módulo no se distribuye por el marketplace de PrestaShop, así que la actualización es
manual: se sube el `.zip` nuevo sobre el módulo instalado.

1. **Respalda** la base de datos y la carpeta `modules/khipupayment/` de tu tienda.
2. Descarga el `khipupayment.zip` de la
   [última versión publicada](https://github.com/khipu/prestashop-khipu/releases/latest).
3. En el administrador, ve a **Módulos → Módulos** y clic en **Añadir nuevo módulo**.
4. Sube el `.zip` nuevo. PrestaShop reemplaza los archivos y ejecuta la actualización.

**No desinstales el módulo para actualizarlo.** Subir el `.zip` encima conserva tus
credenciales, tus ajustes y el historial de reversas; desinstalar borra la configuración.

Después de actualizar:

- Entra a **Configurar** y verifica que tus credenciales sigan ahí.
- **Si vienes de una versión anterior a 4.5.0:** los ajustes nuevos (título, descripción,
  modo de pago y medios marcados) **no se migran**. Vuelve a ingresar el título y la
  descripción si quieres otros distintos de `Khipu` y `Paga con tu banco`, y revisa los
  medios marcados (por defecto se ofrecen todos los de tu cuenta). El modo de pago por
  defecto es Embebido.
- **Al actualizar a la 4.5.3 no tienes que hacer nada:** la tabla **Medios de pago** se
  arma con tu configuración y el checkout queda igual. Cada fila toma el nombre que se
  veía («{tu título} - {Medio}», aunque pase de 60 caracteres), tu descripción y tu modo de
  pago, y quedan activos los mismos medios. Un medio que todavía no habías revisado sigue
  como «Nuevo» y apagado. Desde ahí, cambia lo que quieras fila por fila.
- **Al actualizar a la 4.5.2 no tienes que hacer nada con los medios:** los que tu tienda
  ofrece hoy se siguen ofreciendo. Desde ahí, un medio que Khipu habilite en tu cuenta
  queda oculto hasta que lo marques (ver [Medios nuevos en tu cuenta](#medios-nuevos-en-tu-cuenta)).
- **Si vienes de la 4.5.0 con el modo Embebido:** desde la 4.5.2 el pago por QR (LigoPay o
  NAVE) también se abre dentro de la tienda, igual que la transferencia simplificada.
  **Esto incluye a las tiendas que solo tienen QR** (sin transferencia simplificada): en la
  4.5.0 el interruptor aparecía fijo en Redirección y el QR iba al sitio de Khipu; al
  actualizar, el interruptor queda en Embebido y el QR se abre dentro de la tienda, sin que
  tengas que tocar nada. Si prefieres que el comprador vaya al sitio de Khipu, cambia el
  interruptor a Redirección y guarda.
- **Si vienes de la 4.5.0 con el modo Redirección:** nada cambia.
- **Notas nuevas en los pedidos (desde la 4.5.2):** un pedido que el módulo no puede
  cancelar solo queda con una nota privada que empieza con «Khipu pedido en revisión» y
  sigue en *Esperando pago Khipu* hasta que lo revises. Pasa cuando el pago figura pagado en
  Khipu sin que haya llegado la notificación, o cuando el pedido venció y Khipu no dejó
  borrar un cobro que sigue vigente. También puede aparecer una nota cuando el pedido se
  canceló porque el cliente volvió con el cobro vencido, o cuando se pagó con un cobro
  anterior. Qué hacer en cada caso está en «Solución de problemas».
- **API Key y Llave secreta ocultas (desde la 4.5.2):** en la configuración se ven como
  `******`. No tienes que volver a ingresarlas: las guardadas siguen valiendo.
- Confirma la versión en el panel **Información del Módulo**, arriba en la misma pantalla.
- Si la pantalla queda con estilos rotos o algo no aparece, borra la caché en
  **Parámetros avanzados → Rendimiento → Borrar caché**.

---

## Desinstalación

Al desinstalar el módulo se borran las credenciales y los ajustes.

**El historial de reversas no se borra.** Es el único registro que existe del dinero
devuelto —la API de Khipu no permite reconstruirlo— así que sobrevive a la desinstalación
a propósito. Los pedidos ya pagados tampoco se ven afectados.

---

## Solución de problemas

| Síntoma | Causa más probable | Qué hacer |
|---|---|---|
| Khipu no aparece como medio de pago en el checkout | Credenciales incorrectas, el medio no está habilitado en tu cuenta o está desmarcado en el módulo, o la moneda no está permitida en las *Preferencias de pago* de PrestaShop | Revisa **API Key** e **ID Cobrador**, las casillas de **Medios de pago a mostrar** y las restricciones de moneda en **Módulos → Pagos → Preferencias** |
| **Ningún** medio de pago aparece en el checkout, ni Khipu ni los demás | El país de la dirección del cliente no está habilitado para los módulos de pago. PrestaShop los filtra por país antes de consultarlos | **Módulos → Pagos → Restricciones por país**: marca los países desde los que vendes. Es configuración de la tienda, no del módulo |
| Falta una fila, por ejemplo «Khipu - LigoPay», «Khipu - Pago por QR» o «Khipu - Transferencia simplificada» | Tu cuenta no tiene ese medio habilitado, la casilla está desmarcada en el módulo, o Khipu lo habilitó hace poco y todavía no lo revisaste (casilla «Nuevo»). En soles, además, LigoPay no se ofrece si el total del carro supera 500 soles, y la transferencia normal no se ofrece con 500 soles o menos | Revisa **Medios de pago a mostrar**: si la casilla dice **«Nuevo»**, márcala y guarda; si no aparece, pide a **soporte@khipu.com** que habiliten el medio en tu cuenta |
| El interruptor de **Modo de pago** no se mueve (queda en Redirección) | Tu cuenta solo tiene transferencia normal, y el modo embebido existe para la transferencia simplificada y el pago por QR (LigoPay o NAVE) | Nada que hacer, o pide habilitar uno de esos medios a **soporte@khipu.com** |
| Aviso rojo **«Khipu está deshabilitado en tu checkout»** en el administrador, y un correo con el mismo título | La API de Khipu rechazó tu **API Key** (venció, se revocó o no es de tu cuenta). Mientras tanto Khipu no aparece en el checkout; el módulo sigue habilitado | Crea o revisa la API Key en tu cuenta Khipu, pégala en la configuración del módulo y guarda. Khipu vuelve solo en cuanto la API la acepte (el módulo la vuelve a probar cada 5 minutos durante la primera hora y después cada hora) |
| Aviso amarillo **«Revisa la Llave secreta de Khipu»** en el administrador | Las últimas notificaciones de pago llegaron con una firma que no coincide con tu **Llave secreta**. Los pedidos pagados pueden quedar en *Esperando pago Khipu* | Copia de nuevo la Llave secreta de tu cuenta de cobrador de Khipu (sin espacios) y guarda. No es la API Key: son dos datos distintos |
| El cliente pagó pero el pedido sigue en *Esperando pago Khipu* | Tu servidor no recibió o no validó la notificación de Khipu | Verifica que la tienda sea alcanzable por HTTPS desde Internet y que la **Llave secreta** sea exactamente la de tu cuenta (sin espacios) |
| «Error de conexión con khipu» al ir a pagar | cURL deshabilitado, salida a Internet bloqueada, o API Key inválida | Habilita cURL, permite la salida hacia `payment-api.khipu.com` y revisa la API Key |
| Pedidos vencidos que no se cancelan solos | La cancelación corre cuando alguien llega al checkout. Si Khipu no responde por un pedido, ese pedido se salta, los demás se siguen revisando y la revisión se pausa 5 minutos | Espera a la siguiente visita al checkout, o cancela el pedido a mano |
| Un pedido tiene la nota «Khipu pedido en revisión: el pago … figura pagado» y sigue en *Esperando pago Khipu* | El pago figura pagado en Khipu, pero la notificación no llegó a marcar el pedido. El módulo no lo cancela ni lo marca pagado solo | Comprueba el pago en tu cuenta Khipu y cambia el estado del pedido a mano |
| Un pedido tiene la nota «Khipu pedido en revisión: el pedido venció, pero Khipu no permitió borrar el pago…» y sigue en *Esperando pago Khipu* | El pedido venció, pero su cobro sigue vigente en Khipu y Khipu no dejó borrarlo. El módulo no cancela un pedido cuyo cobro todavía se puede pagar, y deja de revisarlo solo | Revisa el cobro en tu cuenta Khipu. Si ya no se va a pagar, cancela el pedido a mano; si se paga, el pedido pasa a pagado solo |
| Un pedido cancelado tiene la nota «Khipu: el pago … venció sin pagarse» | El cliente volvió a pagar un pedido cuyo cobro ya había vencido en Khipu. El módulo borró el cobro, canceló el pedido y le devolvió el carro para pagar con un cobro nuevo | Nada: el cliente hace un pedido nuevo |
| Un pedido cancelado tiene la nota «Khipu informó que el cobro … se pagó (…), pero este pedido ya estaba cancelado» | El cliente pagó un cobro de un pedido que ya estaba cancelado (por ejemplo, lo cancelaste a mano con el cobro aún vivo). El módulo no lo revive: no lo factura, no le cambia el estado, no toca el stock ni manda correo | Revisa el pago en tu cuenta Khipu y decide: entrega lo pagado con un pedido nuevo o devuelve el dinero al cliente |
| Un pedido tiene la nota «Khipu: el pedido se pagó con un cobro anterior de Khipu (…)» | Llegó la notificación de un cobro distinto del último guardado en el pedido. El módulo lo aceptó solo después de confirmar con Khipu que es de tu cuenta, está pagado y tiene la referencia, el monto y la moneda del pedido, y borró en Khipu el último cobro guardado para que no se pague dos veces | Nada. Si la nota dice que el pedido ya estaba pagado, revisa en tu cuenta Khipu si el cliente pagó dos veces |
| Un pedido tiene la nota «Khipu: el pedido se pagó con otro cobro y el último cobro guardado (…) no se borró» | El pedido se pagó con un cobro anterior y el último cobro guardado no se pudo borrar: figura pagado, Khipu lo está verificando o no respondió | Revisa ese cobro en tu cuenta Khipu: si también se paga, devuelve el dinero de uno de los dos |
| En **Registros**: «Khipu: se rechazó una notificación del pago …» | Llegó la notificación de un cobro distinto del guardado y Khipu no confirmó que sea de tu cuenta, esté pagado y calce con el pedido. El pedido no se tocó | Revisa ese cobro en tu cuenta Khipu. Si de verdad se pagó, cambia el estado del pedido a mano |
| Un pedido cancelado tiene la nota «la cuenta configurada no ve el pago…» | Cambiaste las credenciales de Khipu con ese pedido en espera, o el pago ya no existe. El módulo canceló el pedido sin poder borrar el pago | Si era de tu cuenta anterior, revisa ahí que nadie lo haya pagado |
| El panel **Reversa Khipu** no aparece en el pedido | El pedido no se pagó con Khipu, o no tiene identificador de pago registrado | Solo se puede reversar un pago hecho con Khipu y confirmado por notificación |
| «La billetera de reversas no está habilitada en tu cuenta Khipu» | Tu cuenta no tiene el permiso de reversas | Solicítalo a **soporte@khipu.com** |
| «…no es reembolsable» al reversar | El pago ya fue reversado por completo, se reversó por otro medio, o pasaron más de 180 días desde su conciliación | El mensaje del panel indica cuál de los tres casos es |
| «Reversa de RESULTADO DESCONOCIDO» | Khipu no respondió, o respondió algo que el módulo no pudo interpretar | **No reintentes de inmediato.** El panel te dice si Khipu ya registró reversas en ese pago; si no lo puede confirmar, escribe a soporte@khipu.com con el ID de pago que quedó en la nota del pedido |

Si el problema persiste, revisa **Parámetros avanzados → Registros** en PrestaShop: el
módulo deja ahí el detalle de lo ocurrido con cada reversa.

---

## Soporte

- Correo: **soporte@khipu.com**
- Código fuente e historial de versiones: <https://github.com/khipu/prestashop-khipu>
- Para PrestaShop 1.5 y 1.6 (sin soporte): <https://github.com/khipu/prestashop1.6-khipu>

Al escribir a soporte, incluye la versión del módulo y de PrestaShop (ambas visibles en la
pantalla de configuración del módulo), el número de pedido y, si es una reversa, el ID de
pago que aparece en la nota del pedido. **No envíes tu Llave secreta ni tu API Key.**
