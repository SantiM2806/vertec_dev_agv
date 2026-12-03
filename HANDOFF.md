# Handoff · Viajanto (plataforma de viajes en marca blanca)

Resumen para retomar el trabajo desde otra sesión u otro computador. **Actualizado: 3 de diciembre de 2026.**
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

## 4. Pendientes (en orden)

**Pedidos del 3 de diciembre:** hechos el 3 y 5 (sin probar aún en la demo): "Cambiar vuelo" base ahora abre la búsqueda de vuelos (`data-chgbase` en `renderExtras`) y "Ver más resultados" tiene margen superior. Faltan 1, 2, 4, 6, 7, 8 y 9. Pistas: checkout en `renderCheckout`/`paintPay` (avm-terminal.html), voucher en `paintReserva`, panel lateral en `paintTrip`/`tripItemsHTML`, recorrido en `renderExtras` (función `stop`), prebook en `api/reserva.php` (acción iniciar) y `_reservas.php`.
1. **Viajeros y pago como Travel Compositor:** primero los datos de cada pasajero (título, nombre, apellidos, documento, número, fecha de nacimiento; el adulto 1 también correo, prefijo y teléfono). Después la **facturación**, con casilla "Usar la información de un pasajero" (elegir cuál) que copia sus datos; país y ciudad de facturación.
2. **Disponibilidad al pagar:** las tarifas (offerId) vencen. Hoy el prebook se hace recién en "Confirmar y pagar" y falla con "ya no hay disponibilidad" (hotel y vuelo). Hacer: refrescar la tarifa antes del prebook (nueva consulta del mismo hotel/vuelo), mostrar un **contador** ("tu precio se mantiene X min") y avisar el cambio de precio. LiteAPI recomienda reverificar si pasan más de 5 minutos.
3. **"Cambiar vuelo"** en el detalle del viaje lleva a la búsqueda de hoteles: debe abrir la búsqueda de vuelos (con el vuelo base, volver a sus resultados de vuelos).
4. **Panel lateral "Tu viaje":** botones para cambiar el hotel y el vuelo (también el vuelo base); **margen** entre la última tarjeta y la caja del total (sigue pegada).
5. **"Ver más resultados"** sin margen superior: separarlo de la lista.
6. **Recorrido:** sin foto de fondo en hotel/actividades vacíos; en su lugar ícono con un **botón "+" visible** sobrepuesto en el borde inferior del círculo.
7. **Portada del viaje:** el precio solo en la portada (algo más grande); el botón "Continuar a viajeros y pago" fuera de la foto (pierde contraste), por ejemplo debajo o en una barra propia.
8. **Pantalla de reserva confirmada:** voucher bonito con el itinerario completo (vuelos, hotel, traslados, actividades), datos de pasajeros y códigos.
9. **Pagos parciales:** reservar con un abono y pagar el saldo después, antes de las fechas de cancelación (sobre todo de hoteles). Mostrar el saldo pendiente en el voucher y permitir pagarlo (nueva sesión de ePayco por el saldo). Definir reglas: % mínimo de abono, fecha límite = antes de la cancelación gratuita del hotel.

**Otros pendientes:**
- Probar una **reserva con vuelo** de punta a punta (ePayco de prueba: tarjeta 4575 6231 8229 0326, 12/27, CVV 123). Si el vuelo falla, ver el historial (método de pago usado y `paymentTypes` de LiteAPI) y, si hace falta, pedir a LiteAPI que confirme ACC_CREDIT_CARD/CREDIT para vuelos en la llave sandbox.
- Reportar a LiteAPI: `/flights/rates/stream` da 404 en sandbox; `/data/flights/airports` y `/flights/bookings` empezaron a exigir barra final (301/307). Medir latencia en producción.
- Pedir a LiteAPI que active **Experiences** (actividades).
- **Resend:** crear la cuenta, verificar `viajanto.com` (registros DNS en Cloudflare con nube gris) y poner `resend_key` y `mail_from` en `avm-config.php` con `sudo sed`.
- **IP estática** en Google Cloud (Red de VPC → Direcciones IP → Promover a estática), si no se hizo.
- Correo de confirmación de reserva al viajero; cancelaciones desde el backoffice.
- Mejoras de rendimiento propuestas: precargar rutas más vendidas, hoteles por partes, vista compacta para el counter.
- Plan "Red de agencias" para mayoristas; política de tratamiento de datos de la plataforma; estrategia comercial.

## 5. Modelo de negocio propuesto (para validar)

- Suscripción mensual + implementación única. Lo a la medida va por bolsa de horas. Sin comisión sobre ventas por ahora.
- Agencias: **Esencial** $290.000/mes + $590.000; **Pro** $590.000/mes + $990.000. Mayoristas: **Operador** desde $1.490.000/mes + desde $2.900.000.
- Pago anual con dos meses gratis; precio fundador para los primeros 10 clientes. Precios en `$PLANES` de `_landing.php`.
- LiteAPI: la API de reservas es gratis; cobra por uso algunos endpoints (`/data/places` del autocompletado, índices de precios) y un margen por reserva. Santiago no paga suscripción.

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
