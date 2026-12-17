# Handoff · Viajanto (plataforma de viajes en marca blanca)

Resumen para retomar el trabajo desde otra sesión u otro computador. **Actualizado: 4 de diciembre de 2026.**
Al empezar una sesión nueva: leer este archivo completo y `README.md`, y seguir la sección 6 (reglas).

## 1. Qué es y dónde está

- **Producto:** plataforma multi-agencia en marca blanca **Viajanto** (viajanto.com). Cada agencia tiene su sitio con su marca: buscador con precios en línea (LiteAPI: hoteles, vuelos; actividades aún no habilitadas), tarifarios propios, armador de viaje, reserva con pago (ePayco), cotizador del equipo (counter), CRM, correos y campañas, y su backoffice.
- **Repositorio:** `github.com/SantiM2806/vertec_dev_agv`, rama **`marca-blanca`** (la principal es `main`). Todo el trabajo está en `marca-blanca`. El push a GitHub a veces pide iniciar sesión otra vez (ventana del administrador de credenciales en el PC de Santiago).
- **Servidor (Google Cloud, IP 35.223.90.184, se debe dejar estática):**
  - Landing de la plataforma: `https://viajanto.com` · panel del dueño: `https://viajanto.com/plataforma.php`
  - Agencia demo ("Vertec Demo"): `https://demo.viajanto.com` · backoffice: `/ingresar.php`
  - DNS en Cloudflare: registros A `@` y `*` → 35.223.90.184 con nube gris. Caddy saca los certificados solo (on-demand TLS).
  - Código en la VM: `/var/www/plataforma`. **Se actualiza solo** (git pull cada minuto) tras cada push a `marca-blanca`.
  - `avm-config.php` del servidor: `base_domain=viajanto.com`, `site_url=https://viajanto.com`, `platform_name=Viajanto`. Se edita con `sudo sed` (no hay nano).
  - **Recuperar el acceso** (backoffice o panel de dueño) desde la consola de la VM: `sudo php /var/www/plataforma/herramientas/acceso.php` lista los usuarios; con el número del usuario al final pide una contraseña nueva. Con `demo CORREO` crea o renueva ese acceso en la agencia demo, muestra una contraseña temporal en la consola y prueba el ingreso. La escribe Santiago, nunca por chat.
  - **Copias de seguridad** (`api/_copias.php`): `produccion/avm-copias/<agencia>/avm-FECHA-completa.json.gz`, se renueva cada hora y se guarda 14 días; incluye contenido, solicitudes, cotizaciones, reservas, usuarios y configuración. Desde la VM: `sudo php /var/www/plataforma/herramientas/copias.php` (lista), `comprobar` (ensayo sin cambiar datos), `faltantes AGENCIA FECHA` y `reemplazar AGENCIA FECHA`. No incluye `avm-config.php` ni las imágenes de `avm-archivos`, y queda en el mismo servidor: faltan las instantáneas del disco en Google Cloud.
- **AVM** (cliente original, `demo.avolarporelmundo.co`) es otro despliegue; no se toca desde aquí.

## 2. Cómo está armado el código

- `avm-terminal.html`: **fuente** de la página de cada agencia (HTML + CSS + JS en una IIFE). Después de editarlo: `python herramientas/build.py` (genera `produccion/public_html/index.html` y `datos-iniciales.json` desde `datos/`). Verificar el JS con `node --check` sobre el script extraído.
- No hay PHP en el PC de Santiago: el PHP se prueba en el servidor (llamando a los endpoints con curl).
- Archivos clave del servidor (`produccion/public_html/api/`):
  - `_liteapi.php`: llamadas a LiteAPI (GET/POST con caché), **registro de llamadas** (`avm_lite_log` → `produccion/avm-logs/liteapi-AAAA-MM-DD.jsonl`), lugares (solo ciudades/regiones/países/hoteles, sin calles), aeropuertos (`/data/flights/airports/` con barra final), hoteles, **vuelos** (`avm_lite_vuelos_body/leer/variados/buscar`, y **por partes** `avm_lite_vuelos_partes` con `Accept: text/event-stream` y `showCheapestOfferOnly`), `avm_lite_hotel_de_lugar` (resuelve un lugar de Google al hotel exacto con `/data/hotels?placeId=` y nombre estricto).
  - `buscar.php`: buscador (`tipo=vuelos&partes=1` responde una línea JSON por tanda).
  - `_reservas.php` / `reserva.php`: reserva con pago (prebook, sesión ePayco, confirmación firmada, book en LiteAPI, **reintentar**).
  - `_cotizaciones.php` / `cotizaciones.php` / `cotizacion.php`: counter y trazabilidad.
- `produccion/public_html/plataforma.php`: panel del dueño (agencias, interesados, dominios, **Diagnóstico LiteAPI** con CSV, botón "Cargar contenido de ejemplo").
- `datos/productos/*.json`: actividades y traslados de ejemplo para la demo (Cartagena, San Andrés, Santa Marta, Medellín, Punta Cana, Cancún).

## 3. Lo hecho (resumen)

Sesiones anteriores: diseño del inicio y buscador en 5 formas, "Escribe o dicta", landing comercial, panel de la plataforma, counter con trazabilidad, reserva con pago.

Diciembre 2026:
1. **Dominio viajanto.com** (Cloudflare) y nombre **Viajanto** en la plataforma; contacto de Santiago en el pie de viajanto.com.
2. **TRM diaria** también al abrir el sitio (no depende del cron).
3. **ePayco en pruebas:** solo acepta cobros entre $5.000 y $200.000 COP; en modo pruebas se cobra un tope de prueba y la reserva guarda el total real.
4. **Vuelos:** resultados por partes (primeros en 2–4 s, indicador girando, la lista no salta, "Ver N vuelos nuevos"), hasta 300 opciones variadas (todas las aerolíneas, directos, rápidos), filtros (escalas, aerolíneas, equipaje y tarifa, precio, horarios, duración), pestañas Recomendado / Más económico / Más rápido, **ida y regreso por separado** (la ida elegida queda arriba resaltada), íconos de equipaje con tooltip en tarjeta.
5. **Hoteles:** búsqueda por nombre de hotel (sale primero "El hotel que buscaste"; si no tiene tarifa, hoteles cercanos), servicios de la ficha con destacados con ícono y categorías plegables.
6. **Armador "Tu viaje":** portada con foto del destino, **recorrido** en orden (vuelo ida → traslado al hotel → hotel → actividades → traslado al aeropuerto → vuelo regreso) con paradas para agregar, asistencia como franja, "Vive [destino]", detalle con Cambiar/Eliminar, **panel lateral** para agregar (vuelo/hotel abren la búsqueda completa con aviso "Estás agregando…"), traslado con horarios del vuelo, carrito "Tu viaje" en el header y panel lateral.
7. **Header** (barra superior con ayuda por WhatsApp, "Equipo de la agencia", interruptor claro/oscuro; menú; carrito; menú del celular) y **footer** con el color oscuro de la marca.
8. **Colores de marca con contraste automático** (texto de barras y sidebar según el color oscuro, color de marca legible como texto).
9. **Diagnóstico LiteAPI** y registro de llamadas (sin llaves ni datos de viajeros).
10. **Reserva de vuelos:** dirección `/flights/bookings/` y redirecciones seguidas; método de pago según `paymentTypes` del prebook; botón **Reintentar reserva** en el backoffice (Reservas pagadas).
11. **Paquetes propios** (16 de diciembre; backoffice → Productos → Paquetes propios, `admPaquetes`): colección pública `paquetes/<id>` con precio final de venta por persona (sin markup; por eso no guarda costos ni proveedor), en COP o USD, con salidas fijas con cupos o rango de fechas, itinerario, incluye/no incluye, condiciones y hasta 6 fotos. Sección "Nuestros paquetes" en el inicio (antes de "Paquetes por destino"; solo si hay alguno visible con fechas vigentes), página `/paquete/<id>` con cotizador que crea la solicitud, y correo propio. No se paga en línea ni descuenta cupos solo.
12. **Menú y perfil del equipo** (17 de diciembre; reemplaza la barra negra "Counter"): botón con foto, nombre y cargo en el encabezado del sitio y del backoffice (`[data-me]`, `paintMe`, `menuHtml`). Espacio personal con cuatro pestañas: `#perfil` (resumen), `#counter` (cotizaciones), `#perfil-datos` (foto, nombre, cargo, celular) y `#perfil-ajustes` (qué abrir al ingresar, tema, contraseña). Guarda con `api/perfil.php` (cada quien solo lo suyo); columnas `perfil` y `foto` en `avm_users`, que se agregan solas en la primera sesión. El celular del agente sale en las cotizaciones nuevas. Probado con servidor simulado; falta probarlo en la demo con el usuario de Santiago.

## 4. Pendientes (en orden)

**4 de diciembre (tarde):** Santiago probó ePayco real en modo pruebas (cobro de prueba de $200.000, reserva RES-261204-FF927 confirmada). Hechos después: lista de aeropuertos propia en el popup "Buscar vuelo"; logos de aerolínea en Detalle del viaje y en el resumen de Viajeros y pago; botones del pie del voucher separados; backoffice → detalle de reserva en bloques (`resBody`: pago con total/pagado/pendiente y lista de pagos, servicios, titular, pasajeros, historial plegable); nuevo **Ventas → Pagos pendientes** (`admPendientes`: reservas con saldo, fecha límite, aviso de vencimiento y botón de WhatsApp). La lista de reservas ahora trae `pagos` y `cobros`. **Cancelación:** cada habitación muestra su política (`cancel` en avm_lite_tarifas) y el voucher también (`itinerario.hotel.politica`, `avm_res_politica`). En Tarifas y buscador está "Días de anticipación" (`system/tarifas.cancel_dias`, por defecto 2): adelanta la cancelación gratis que ve el cliente y el vencimiento del saldo (`avm_cancel_dias`). Cada reserva guarda `cancelDias` y el voucher lo usa. **Saldos automáticos** (`avm_res_saldos`, en tareas.php cada 5 min): correo al viajero 7 y 2 días antes y el día límite (outbox tipo `reserva`, plantilla en _correo.php con botón a la reserva); al vencer (fin del día límite y nunca después de 1 h antes del cobro del hotel) cancela el hotel con `PUT /bookings/{id}` en book.liteapi.travel y pasa la reserva a `cancelada` (o `revisar` si tiene vuelo emitido o si falla). Se apaga con `system/tarifas.cancel_auto` (Tarifas y buscador). **Sin probar todavía:** el endpoint de cancelación de LiteAPI y el envío real de los correos (necesita Resend). Probado con ePayco real (modo pruebas): abono de $65.000 en RES-261204-B2AB6 (hotel reembolsable, saldo $149.600 hasta el 14 de ene). PDF del voucher: al imprimir se copia el voucher a `#vchPrintBox` (eventos beforeprint/afterprint) y se imprime solo, A4 sin márgenes del navegador, sin cortar bloques.

**Pedidos del 3 de diciembre: los 9 están hechos, subidos y probados en la demo** (4 de diciembre). La prueba completa se hizo con el **pago simulado**: hotel reembolsable, abono de $150.000, voucher con saldo pendiente y pago del saldo. También se probó **un vuelo de punta a punta** (BOG→CTG 13–16 ene, Nuitée Air, USD 166): prebook, pago simulado, reserva confirmada en LiteAPI con PNR y voucher RES-261204-28458. Para que funcionara, el documento del pasajero se manda a LiteAPI solo si está completo (con vencimiento); si no, error 43002. Con pasaporte el vencimiento es obligatorio en el formulario. Ojo: el sandbox de LiteAPI a veces responde 2001 "no availability" en el prebook de algunos hoteles, incluso con la tarifa refrescada.
- **Pago simulado (demo):** `avm_res_simulado()` = plan "demo" + LiteAPI sandbox + Modo de ePayco distinto de "produccion" y de "epayco". No usa ePayco: el botón "Aprobar pago de prueba" (o "Simular pago rechazado") llama `accion: simular`, que pasa por `avm_res_procesar` como si fuera ePayco y reserva en el sandbox. Sirve también para el abono y el saldo. Para volver al checkout de ePayco en una demo: Integraciones → ePayco → Modo `epayco`. La cuenta de ePayco de Santiago está suspendida (403); él piensa crear otra solo para pruebas.
- **1 Viajeros y pago** (`renderCheckout`): primero los pasajeros (título Sr./Sra./Niño/Niña, que define el género; nombres, apellidos, nacimiento, tipo y número de documento; con vuelo también nacionalidad y vencimiento; el pasajero 1 deja correo y celular con prefijo). El huésped de cada habitación se asigna solo (un adulto por habitación). Diseño del 4 de diciembre: cada pasajero es una tarjeta numerada que se pliega con un resumen al completarse, con campos compactos y secciones numeradas. La facturación tiene la casilla "Usar la información de un pasajero" con un selector: copia los datos y se pueden editar; incluye país y ciudad. Servidor: `titular` = facturación, `contacto` = pasajero 1 (contacto del vuelo en LiteAPI), `pasajeros` se guardan siempre.
- **2 Tarifas** (`rateRefs`, `HOLD_MIN`=10): contador "Tu precio se mantiene X min"; al vencer, botón "Actualizar precio" (`accion: refrescar`). Al confirmar, el servidor vuelve a consultar el mismo hotel (misma habitación, régimen y cancelación) o el mismo vuelo (mismos números de vuelo) si la tarifa tiene más de 5 min o si el prebook falla, y reintenta con la offerId nueva (`avm_res_refrescar_hotel/vuelo`, `avm_lite_tarifas(..., fresco)`, `avm_lite_buscar_vuelos(..., fresco)`). El cambio de precio sale en la pantalla de pago.
- **3, 4** `changeItem(kind)`: el hotel o vuelo base vuelve a sus resultados; el agregado abre el popup para buscar otro. Botón "Cambiar" en el panel lateral (`data-tchg`).
- **6, 7** Paradas vacías sin foto, con un "+" en el borde (`.rs-plus`). La portada solo muestra el precio (más grande, sin caja) y el botón de continuar está en una barra propia debajo (`.rv-go`).
- **8 Voucher** (`paintReserva`, cuando la reserva está pagada): marca, número, estado, portada del destino, itinerario en orden (vuelo ida, traslados, hotel con fechas, habitación, huéspedes, cancelación y código, actividades, vuelo regreso con PNR), pasajeros (documento enmascarado), pago (total, pagado, saldo, referencia), e imprimir o guardar PDF. El servidor guarda los tramos del vuelo y la foto del hotel (`avm_res_publica` → `itinerario`).
- **9 Pagos parciales** (`avm_res_plan`, `avm_res_cobrar`, `accion: cobro`): solo con hotel reembolsable. Abono mínimo = vuelo completo + 30 % del resto (`AVM_RES_ABONO_MIN`). El saldo vence 2 días antes de que el hotel empiece a cobrar la cancelación (`AVM_RES_SALDO_DIAS`). En la pantalla de pago se elige total o abono (con valor editable). En el voucher aparece "Pagar saldo" (nueva sesión de ePayco con factura `NUMERO-S#`). En el backoffice se muestra el saldo y su fecha límite. **Pendiente:** cancelar en LiteAPI si el saldo no se paga a tiempo (hoy es manual) y avisar por correo antes del vencimiento.

**Otros pendientes:**
- **ePayco: cuenta suspendida** (403 al crear la sesión). Mientras tanto la demo usa el pago simulado. Con una cuenta nueva solo de pruebas: llaves en Integraciones → ePayco y Modo `epayco`.
- Probar una **reserva con vuelo** de punta a punta (ePayco de prueba: tarjeta 4575 6231 8229 0326, 12/27, CVV 123). Si el vuelo falla, ver el historial (método de pago usado y `paymentTypes` de LiteAPI) y, si hace falta, pedir a LiteAPI que confirme ACC_CREDIT_CARD/CREDIT para vuelos en la llave sandbox.
- Reportar a LiteAPI: `/flights/rates/stream` da 404 en sandbox; `/data/flights/airports` y `/flights/bookings` empezaron a exigir barra final (301/307). Medir latencia en producción.
- Pedir a LiteAPI que active **Experiences** (actividades).
- **Resend:** crear la cuenta, verificar `viajanto.com` (registros DNS en Cloudflare con nube gris) y poner `resend_key` y `mail_from` en `avm-config.php` con `sudo sed`.
- **IP estática** en Google Cloud (Red de VPC → Direcciones IP → Promover a estática), si no se hizo.
- Correo de confirmación de reserva al viajero; (la cancelación del hotel desde el backoffice ya está: botón Cancelar reserva; falta probarla con LiteAPI). Reservas pagadas ya tiene buscador y filtro por estado.
- Mejoras de rendimiento propuestas: precargar rutas más vendidas, hoteles por partes, vista compacta para el counter.
- **Tarifas propias + LiteAPI sin hoteles repetidos** (propuesto el 16 de diciembre; Santiago dijo "aún no"): unir el hotel propio con el de LiteAPI (automático si es seguro, "¿es este?" si hay duda), una sola ficha con ambas tarifas, carga por Excel y luego PDF con IA.
- Plan "Red de agencias" para mayoristas; política de tratamiento de datos de la plataforma; estrategia comercial.

## 5. Modelo de negocio propuesto (para validar)

- Suscripción mensual + implementación única. Lo a la medida va por bolsa de horas. Sin comisión sobre ventas por ahora.
- Agencias: **Esencial** $290.000/mes + $590.000; **Pro** $590.000/mes + $990.000. Mayoristas: **Operador** desde $1.490.000/mes + desde $2.900.000.
- Pago anual con dos meses gratis; precio fundador para los primeros 10 clientes. Precios en `$PLANES` de `_landing.php`.
- LiteAPI: la API de reservas es gratis; cobra por uso algunos endpoints (`/data/places` del autocompletado, índices de precios) y un margen por reserva. Santiago no paga suscripción.

**Idea en validación (16 de diciembre): comparador de mayoristas**, producto independiente de Viajanto con la misma base por dentro. La minorista busca una vez y compara el mismo hotel entre mayoristas (gratis); el mayorista paga por su propio Viajanto, que reúne su producto (proveedores por API, tarifarios, correos de promociones leídos por IA) y lo entrega por una API propia al comparador. Santiago no quiere dar trabajo operativo al mayorista. Demo con datos inventados: `propuesta/comparador-demo/index.html`, publicada en privado en https://claude.ai/artifact/SfKbD8F4AuEBvx2yYTgtYp. Nada de esto está construido en el servidor.

## 6. Reglas de trabajo con Santiago

- Responder en español, corto y concreto, sin tablas.
- Mostrar y probar los cambios en el servidor (demo.viajanto.com), no en localhost.
- Commit y push a `marca-blanca` después de cada cambio (el servidor se actualiza solo).
- **Seguridad:** nunca pedir ni recibir llaves, contraseñas ni datos de tarjeta por chat. Las llaves van en `avm-config.php` (fuera de `public_html`) o cifradas en Integraciones/plataforma.php, y las pone Santiago. No usar las credenciales del Excel de Travel Compositor.
- No hacer pagos ni compras por Santiago (dominio, tarjetas de prueba en ePayco: las ingresa él).
- **Cuando se vaya a agotar el contexto de la conversación:** actualizar este HANDOFF.md con el estado, lo hecho y los pendientes, hacer commit y push, y avisarle a Santiago.
- Diseño: no copiar Travel Compositor; buen UX, aspiracional (fotos), botones claros, márgenes entre tarjetas, contraste.

## 7. Prueba local (Windows, opcional)

- MariaDB de XAMPP en `C:\Users\santi\avm-local\mdb`, puerto 3399, base `avm_test`. Ver "Puesta en marcha en local" en `README.md`.
