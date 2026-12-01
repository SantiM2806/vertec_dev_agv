# Handoff · Plataforma de viajes en marca blanca

Resumen para retomar el trabajo desde otra sesión u otro computador. Actualizado: 1 de diciembre de 2026.

## 1. Qué es y dónde está

- **Producto:** plataforma multi-agencia en marca blanca ("Viajanto", viajanto.com). Cada agencia tiene sitio con su marca, buscador con precios en línea (LiteAPI), tarifarios propios, cotizador, CRM, correos automáticos y campañas, y su backoffice.
- **Repositorio:** `github.com/SantiM2806/vertec_dev_agv`, rama **`marca-blanca`** (la principal es `main`). Todo el trabajo reciente está en `marca-blanca`.
- **Sitio de AVM (cliente original):** `demo.avolarporelmundo.co`, en el cPanel de AVM. Es otro despliegue; no se toca desde aquí.
- **Servidor de demostración (Google Cloud):**
  - Landing comercial: `https://35-223-90-184.sslip.io/` (también `/agencias` y `/mayoristas`)
  - Agencia demo: `https://demo.35-223-90-184.sslip.io` (backoffice en `/ingresar.php`)
  - Panel del dueño de la plataforma: `https://35-223-90-184.sslip.io/plataforma.php`
  - Código en la VM: `/var/www/plataforma`. Para actualizar: `cd /var/www/plataforma && bash despliegue/oracle/actualizar.sh` (hace `git pull` y recarga Apache).
  - La VM no tiene `cron` y el usuario de OS Login no tiene `sudo`. Pendiente: dar el rol IAM "Compute OS Admin Login" para instalar cron. Alternativa temporal sin sudo:
    `nohup sh -c 'while true; do cd /var/www/plataforma && git pull --ff-only -q; sleep 60; done' >> ~/autoactualizar.log 2>&1 &`

## 2. Cómo está armado el código

- `avm-terminal.html`: **fuente** de la página de cada agencia (HTML + CSS + JS en un solo archivo, todo el JS dentro de una IIFE).
- `herramientas/build.py`: genera `produccion/public_html/index.html` y `datos-iniciales.json`. **Correr después de editar `avm-terminal.html`.**
- `produccion/public_html/index.php`: sirve la agencia con SEO y marca. Sin agencia (dirección principal) muestra la **landing** (`_landing.php`).
- `produccion/public_html/_landing.php`: landing comercial. Planes y precios en `$PLANES` al inicio del archivo.
- `produccion/public_html/api/interesados.php`: recibe el formulario de la landing y guarda en la tabla `avm_interesados`.
- `produccion/public_html/plataforma.php`: panel del dueño: agencias, llaves y la lista "Interesados de la landing" con estado comercial.
- `produccion/avm-config.php` (fuera de `public_html`, ignorado por git): base de datos, `app_secret`, `base_domain`, llaves. Plantilla en `avm-config.example.php`. Claves nuevas opcionales: `ventas_whatsapp`, `ventas_email`, `demo_agencia`.
- Más detalle en `README.md`.

## 3. Lo hecho en las últimas sesiones

1. **Diseño del inicio** (backoffice → Sitio web → Diseño del inicio): 4 modelos de banner (portada, dividida, carrusel, minimalista), secciones que se activan y reordenan, testimonios y guía de tamaño/peso de imágenes.
2. **Buscador en 5 formas:** iconos y cajas, "Escribe o dicta", paso a paso, tablero y pase de abordar.
3. **"Escribe o dicta":** un cuadro de texto con micrófono. El viajero escribe o dicta ("hotel en Cartagena del 12 al 16 de diciembre, somos 2 adultos y 1 niño") y se llenan producto, destino, fechas y personas. El servidor permite el micrófono (`Permissions-Policy: microphone=(self)` en `.htaccess`).
4. **Pie de página igual en todos los modelos**, con canales (WhatsApp, Instagram, Facebook, TikTok, YouTube, LinkedIn, X, Telegram, correo, teléfono) y botón flotante de WhatsApp opcional.
5. **Menú del backoffice en grupos desplegables:** Resumen, Ventas, Marketing, Sitio web, Productos, Tarifarios, Configuración. Recuerda los grupos abiertos; en celular va detrás de un botón "Menú".
6. **Landing comercial** en la dirección principal: inicio (elige agencia o mayorista), `/agencias` y `/mayoristas`, cada una con su mensaje, problemas, solución, pasos, planes, preguntas y formulario. Los interesados se gestionan en `plataforma.php`.

7. **Panel de la plataforma rediseñado** (`plataforma.php`): menú lateral (Resumen, Agencias, Interesados, Nueva agencia), tarjetas por agencia con su marca y solicitudes, interesados por etapa y, en cada agencia, sus dominios con el estado del DNS e instrucciones. Opción "Permitir reservas reales" por agencia.
8. **Reserva en línea de punta a punta** (sin probar todavía en el servidor): hotel → completa tu viaje (vuelo, actividades y traslados con precio) → viajeros y facturación → pago con ePayco (Smart Checkout v2, en la página) → confirmación. El servidor (`api/reserva.php`, `api/_reservas.php`) hace prebook en LiteAPI, recalcula el precio, cobra en COP con la TRM del día y, con el pago aceptado (firma validada), reserva en LiteAPI con `ACC_CREDIT_CARD`. ePayco se configura por agencia en Integraciones; solo reserva de verdad con llave sandbox de LiteAPI, salvo que el panel permita reservas reales. Backoffice → Ventas → Reservas pagadas.

9. **Counter (cotizaciones del equipo)** (sin probar en el servidor): usuarios con rol "agente" ingresan por `/ingresar.php` y cotizan en el mismo sitio, sin dejar datos de contacto. Arman la cotización con precios editables y servicios propios, la guardan (`api/cotizaciones.php`) y la envían por WhatsApp o correo con un enlace privado (`cotizacion.php?id=…`). Esa página tiene la marca de la agencia y se descarga en PDF desde el navegador (A4). Sus cotizaciones quedan en `#counter`. En el backoffice: Configuración → Equipo y accesos (crear agentes) y Ventas → Cotizaciones del equipo.

10. **Trazabilidad del counter** (sin probar en el servidor): cada cotización guarda su historial (creada, enviada por WhatsApp o correo, PDF, cada vez que el cliente la abre, "Quiero reservar" desde la cotización, seguimientos, notas, cambios de estado y la venta con valor, abono, medio de pago y localizadores). "Mis cotizaciones" muestra los indicadores del mes, la lista "Para seguir hoy" y la opción de cotización manual (productos que no están en el buscador). El administrador ve los indicadores por agente.
    Más adelante, para registrar también los chats de WhatsApp sin un BSP: la "coexistencia" de Meta (WhatsApp Business app + Cloud API con Embedded Signup, como Tech Provider) envía al sistema copia de los mensajes.

## 4. Pendientes

- **Probar la reserva con pago en el servidor:** poner las llaves de prueba de ePayco en Integraciones de la agencia demo y hacer una reserva con la tarjeta de prueba 4575623182290326 (12/27, CVV 123). Confirmar que la llave de LiteAPI del servidor es sandbox (`sand_…`). Pendiente: correo de confirmación al viajero y cancelaciones desde el backoffice.
- **Pedir a LiteAPI** que active Experiences (actividades) en la cuenta.
- **Verificar en el servidor** el buscador "Escribe o dicta" con micrófono y la landing (no se pudieron ver en el servidor desde la sesión; se probaron en local).
- **Configurar en el servidor** `ventas_whatsapp` (y opcional `ventas_email`) en `avm-config.php` para que aparezca el WhatsApp de ventas en la landing.
- **Dominio propio** (aún sin definir): poner `base_domain` en `avm-config.php` y apuntar `tudominio.com` y `*.tudominio.com` a la IP del servidor.
- **Política de tratamiento de datos** de la plataforma (Ley 1581) para enlazarla desde el formulario de la landing.
- **Confirmar con Santiago** los compromisos de la landing: "listo en días" y "sin permanencia" en el plan mensual.
- **Plan "Red de agencias" para mayoristas:** aparece como "Próximamente". No existe todavía (dar a cada agencia aliada un sitio con el producto del mayorista); hay que construirlo.
- **Estrategia comercial completa:** a quién contactar primero, mensaje por segmento, guion de demo y metas mensuales.
- Rol IAM / cron en la VM (ver sección 1).

## 5. Modelo de negocio propuesto (para validar)

- Suscripción mensual + implementación única. No vender el código ni hacer desarrollos desde cero; lo a la medida va por bolsa de horas y queda dentro de la plataforma. Sin comisión sobre ventas por ahora (el sitio cotiza, no cobra).
- Agencias: **Esencial** $290.000/mes + $590.000 de implementación; **Pro** $590.000/mes + $990.000.
- Mayoristas: **Operador** desde $1.490.000/mes + implementación desde $2.900.000 (incluye carga de tarifarios). **Red de agencias**: a la medida, próximamente.
- Pago anual con dos meses gratis. Sugerido: precio fundador para los primeros 10 clientes.
- Precios en COP antes de IVA; se editan en `$PLANES` de `_landing.php`.
- Contexto: con AVM se defiende un fee mensual de $1.500.000 por Travel Compositor en lugar de cobro por servicio.

## 6. Reglas de trabajo con Santiago

- Responder en español, corto y concreto, sin tablas.
- Mostrar los cambios en el servidor de Google Cloud, no en localhost.
- Hacer commit y push a `marca-blanca` después de cada cambio.
- **Seguridad:** nunca pedir ni recibir llaves o contraseñas por chat. Las llaves van solo en `avm-config.php` (fuera de `public_html`) o cifradas en `plataforma.php`, y las pone Santiago. No usar las credenciales del Excel de Travel Compositor. Usar solo credenciales de prueba generadas localmente.
- No ejecutar PHP CLI sobre los archivos del repo en Windows: probar sobre una copia en una carpeta temporal con `C:\xampp\php\php.exe -S`.

## 7. Prueba local (Windows, opcional)

- MariaDB de XAMPP con datos en `C:\Users\santi\avm-local\mdb`, puerto 3399, base `avm_test` (ajustar ruta en otro equipo).
- `produccion/avm-config.php` local apunta a ese puerto. En local, `http://<subdominio>.localhost:<puerto>` abre una agencia y `http://localhost:<puerto>/` sin `dev_tenant` abre la landing.
- Instalación desde cero: ver "Puesta en marcha en local" en `README.md`.
