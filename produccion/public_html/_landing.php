<?php
/**
 * Landing comercial de la plataforma (dirección principal, sin agencia).
 *   /            → inicio: elige el camino (agencias o mayoristas)
 *   /agencias    → agencias de viajes minoristas
 *   /mayoristas  → mayoristas y operadores
 * Se incluye desde index.php. Los planes y precios se editan en $PLANES, abajo.
 * En avm-config.php (opcionales): 'ventas_whatsapp' => '573001234567', 'ventas_email' => 'ventas@tudominio.com',
 * 'demo_agencia' => 'demo' (subdominio de la agencia de demostración).
 */
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$cfgL = avm_config();
$np = avm_plataforma_nombre();
$vista = in_array($_GET['ruta'] ?? '', ['agencias', 'mayoristas'], true) ? $_GET['ruta'] : 'inicio';
$https = avm_https() || ($cfgL['base_http'] ?? 'https') === 'https';
$origen = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
// Contacto comercial de la plataforma (avm-config.php puede cambiarlo: ventas_whatsapp, ventas_email, ventas_nombre, ventas_cargo)
$wa = preg_replace('/\D/', '', (string) ($cfgL['ventas_whatsapp'] ?? '')) ?: '573004594727';
$vMail = trim((string) ($cfgL['ventas_email'] ?? '')) ?: 'vertec.colombia@gmail.com';
$vNombre = trim((string) ($cfgL['ventas_nombre'] ?? '')) ?: 'Santiago Martínez';
$vCargo = trim((string) ($cfgL['ventas_cargo'] ?? '')) ?: 'CEO Vertec';
$vTel = strlen($wa) === 12 && str_starts_with($wa, '57') ? '+57 ' . substr($wa, 2, 3) . ' ' . substr($wa, 5, 3) . ' ' . substr($wa, 8) : '+' . $wa;
$waLink = fn(string $txt) => $wa ? 'https://wa.me/' . $wa . '?text=' . rawurlencode($txt) : '#contacto';
$demoUrl = '';
try { $dt = avm_tenant_fila('slug', (string) ($cfgL['demo_agencia'] ?? 'demo')); if ($dt && $dt['estado'] === 'activa') $demoUrl = avm_tenant_url($dt); } catch (Throwable $x) {}

/* ---------- Planes (precios en pesos colombianos, antes de IVA) ---------- */
$PLANES = [
  'agencias' => [
    ['nombre' => 'Esencial', 'para' => 'Para empezar a vender en línea', 'precio' => '290.000', 'periodo' => '/mes', 'setup' => 'Implementación única: $590.000',
     'items' => ['Sitio con tu marca y tu dominio', 'Tus paquetes, tours, salidas grupales y traslados', 'Cotizador con adicionales', 'Solicitudes y prospectos en el CRM', 'Aviso de cada solicitud a tu correo', '2 usuarios']],
    ['nombre' => 'Pro', 'para' => 'Para competir con las grandes', 'precio' => '590.000', 'periodo' => '/mes', 'setup' => 'Implementación única: $990.000', 'destacado' => true,
     'items' => ['Todo lo del plan Esencial', 'Hoteles con precio en línea y tu margen', 'Buscador “Escribe o dicta” por voz', 'Correos automáticos y campañas', 'Listas de marketing y automatizaciones', '5 usuarios y soporte prioritario']],
  ],
  'mayoristas' => [
    ['nombre' => 'Operador', 'para' => 'Tu producto en un canal propio', 'precio' => '1.490.000', 'periodo' => '/mes', 'pre' => 'Desde', 'setup' => 'Implementación desde $2.900.000, con la carga inicial de tus tarifarios',
     'items' => ['Tarifarios de alojamientos, actividades, transportes y circuitos', 'Temporadas, netos, margen y fees', 'Buscador y cotizador con tu producto y proveedores en línea', 'CRM de solicitudes y desglose de ganancia', 'Campañas a tu red de agencias', 'Usuarios ilimitados para tu equipo'], 'destacado' => true],
    ['nombre' => 'Red de agencias', 'para' => 'Cada aliada con su sitio y tu producto', 'precio' => 'A la medida', 'periodo' => '', 'setup' => 'Se cotiza según el número de agencias aliadas', 'pronto' => true,
     'items' => ['Todo lo del plan Operador', 'Un sitio con la marca de cada agencia aliada', 'Tu producto y tus tarifas dentro de cada sitio', 'Tú controlas netos y márgenes', 'Tablero de ventas por agencia']],
  ],
];

/* ---------- Contenido por audiencia ---------- */
$V = [
  'inicio' => [
    'title' => "$np · Plataforma de viajes en marca blanca para agencias y mayoristas",
    'desc' => 'Sitio web, buscador con precios en línea, cotizador, CRM y campañas con la marca de tu agencia. Para agencias de viajes minoristas, mayoristas y operadores.',
    'eyebrow' => 'Plataforma de viajes en marca blanca',
    'h1' => 'La tecnología de una agencia en línea, <em>con tu marca.</em>',
    'lead' => 'Sitio web, buscador con precios en línea, cotizador, CRM y campañas en una sola plataforma. Sin programadores y sin pagar un desarrollo desde cero.',
  ],
  'agencias' => [
    'title' => "Sitio web y cotizador para agencias de viajes · $np",
    'desc' => 'Tu agencia cotizando sola las 24 horas: sitio con tu marca, hoteles con precio en línea, tus paquetes y cada solicitud lista para cerrar por WhatsApp.',
    'eyebrow' => 'Para agencias de viajes',
    'h1' => 'Que tu agencia cotice sola <em>mientras tú vendes.</em>',
    'lead' => 'Un sitio con tu marca, hoteles con precio en línea y tus propios paquetes. Cada cotización te llega con los datos del viajero, lista para cerrar por WhatsApp.',
    'cta' => 'Quiero mi sitio',
    'dolor_t' => '¿Te suena?',
    'dolor' => [
      ['Todo el día en WhatsApp', 'Respondes las mismas preguntas una y otra vez: “¿cuánto vale?”, “¿qué incluye?”, “¿hay para diciembre?”.'],
      ['Cotizar toma demasiado', 'Entre páginas de proveedores, Excel y capturas de pantalla, una cotización se lleva media hora.'],
      ['Tus redes atraen, pero no convierten', 'Instagram trae interesados, pero no tienes un lugar donde vean precios y te dejen sus datos.'],
      ['Se te escapan los clientes', 'El que cotizó y no compró nunca vuelve a saber de ti, porque nadie le hace seguimiento.'],
    ],
    'sol_t' => 'Todo lo que tu agencia necesita para vender en línea',
    'sol' => [
      ['sitio', 'Tu sitio, tu marca', 'Logo, colores, tipografía y tu dominio. Eliges entre varios modelos de portada y formas de buscador, y los cambias tú mismo.'],
      ['hotel', 'Hoteles con precio en línea', 'Miles de hoteles con tarifa en tiempo real y tu margen ya aplicado. Junto a tus paquetes, tours, salidas grupales y traslados.'],
      ['voz', 'Escribe o dicta', 'El viajero cuenta su viaje con sus palabras o con la voz, “hotel en Cartagena del 12 al 16 de diciembre, somos dos”, y la cotización se llena sola.'],
      ['cotiza', 'Cotización completa', 'Suma actividades, traslados y asistencia médica. El viajero ve el total y tú recibes todo el detalle.'],
      ['crm', 'Ningún cliente se pierde', 'Cada solicitud entra al CRM con sus datos y te avisa por correo. Lo contactas por WhatsApp con un clic.'],
      ['correo', 'Seguimiento automático', 'Correos automáticos al recibir una solicitud y campañas a tus listas cuando tienes una promoción.'],
    ],
    'pasos' => [['Demo de 30 minutos', 'Te mostramos la plataforma funcionando con un caso como el tuyo.'], ['Configuramos tu agencia', 'Tu marca, tu dominio, tus destinos y tus paquetes. Tú nos das el material, nosotros lo montamos.'], ['Sales al aire', 'Te capacitamos para que tu equipo maneje el backoffice desde el primer día.']],
    'faq' => [
      ['¿Necesito saber de tecnología?', 'No. Todo se maneja desde un backoffice en español, como quien llena un formulario. Te capacitamos y te acompañamos.'],
      ['¿Puedo usar mi propio dominio?', 'Sí. Tu sitio puede estar en tu dominio (www.tuagencia.com). Mientras lo conectas, funciona en una dirección de la plataforma.'],
      ['¿Los precios de los hoteles son reales?', 'Sí, salen en línea del proveedor en el momento de la búsqueda, con el margen que tú defines. El viajero cotiza y tú confirmas la reserva.'],
      ['¿Puedo cobrar en línea?', 'Hoy el sitio cotiza y tu equipo cierra la venta. Los pagos en línea están en la hoja de ruta de la plataforma.'],
      ['¿Hay cláusula de permanencia?', 'El plan mensual no tiene permanencia. Si pagas el año completo, te regalamos dos meses.'],
      ['¿De quién son los datos?', 'Tuyos. Tus clientes, tus solicitudes y tu contenido son de tu agencia y los puedes exportar.'],
    ],
  ],
  'mayoristas' => [
    'title' => "Tarifarios en línea y cotizador para mayoristas y operadores · $np",
    'desc' => 'Carga tus netos por temporada una vez y deja que tus agencias y clientes coticen en línea con tu margen aplicado. CRM, campañas y proveedores en línea en una sola plataforma.',
    'eyebrow' => 'Para mayoristas y operadores',
    'h1' => 'Tus tarifarios, convertidos en un canal de ventas <em>que trabaja solo.</em>',
    'lead' => 'Carga tus netos por temporada una vez. Tus agencias y clientes cotizan en línea con tu margen aplicado, y tu equipo de reservas se dedica a confirmar, no a responder precios.',
    'cta' => 'Agendar una reunión',
    'dolor_t' => 'Lo que frena a tu operación',
    'dolor' => [
      ['Tarifarios que circulan desactualizados', 'PDF y Excel que cambian cada temporada y que tus agencias siguen usando con precios viejos.'],
      ['Un equipo que solo responde precios', 'Decenas de agencias preguntando lo mismo por WhatsApp y correo. Tu equipo cotiza en lugar de vender.'],
      ['Sin visibilidad de la demanda', 'No sabes qué agencias cotizan, qué destinos piden ni cuántas solicitudes se quedan sin respuesta.'],
      ['Promociones que dependen de hacerlo a mano', 'Cada oferta hay que armarla y enviarla una por una a tu base de agencias.'],
    ],
    'sol_t' => 'Una plataforma pensada para quien opera el producto',
    'sol' => [
      ['tarifa', 'Tarifarios propios', 'Alojamientos, actividades, transportes y circuitos con temporadas y precios netos, más sus PDF. Se cargan una vez y se actualizan en un solo lugar.'],
      ['margen', 'Tu margen bajo control', 'Margen y fees por producto. Cada solicitud trae el desglose interno: neto, ganancia y precio de venta.'],
      ['hotel', 'Tu producto y el mundo', 'Tu producto aparece en el buscador junto a proveedores en línea: hoteles con tarifa en tiempo real y nuevas integraciones en camino.'],
      ['crm', 'Cada cotización, registrada', 'Origen, destino, fechas, pasajeros y estado de cada solicitud. Sabes qué se pide y qué se cierra.'],
      ['correo', 'Campañas a tu red', 'Listas de agencias y clientes, correos automáticos y campañas con tus salidas y promociones.'],
      ['equipo', 'Todo tu equipo adentro', 'Usuarios para reservas, comercial y mercadeo, con un backoffice que no necesita programadores.'],
    ],
    'red' => true,
    'pasos' => [['Reunión de diagnóstico', 'Revisamos tu producto, tus tarifarios y cómo cotiza hoy tu equipo.'], ['Migramos tus tarifarios', 'Cargamos tus alojamientos, actividades, transportes y circuitos con sus temporadas.'], ['Abres el canal', 'Capacitamos a tu equipo y lanzamos el sitio a tu red de agencias.']],
    'faq' => [
      ['¿Quién carga los tarifarios?', 'La implementación incluye la carga inicial. Después tu equipo los actualiza desde el backoffice, sin depender de nosotros.'],
      ['¿Mis agencias ven mis netos?', 'No. El buscador muestra el precio con tu margen aplicado. El neto y la ganancia solo los ve tu equipo.'],
      ['¿Se conecta con mis proveedores?', 'Hoy trae hoteles en línea. Estamos integrando más proveedores; si trabajas con uno en particular, lo evaluamos contigo.'],
      ['¿Puedo darle un sitio a cada agencia aliada?', 'Es el plan Red de agencias, que estamos abriendo con los primeros mayoristas. Cuéntanos tu caso y lo diseñamos contigo.'],
      ['¿Cómo se cobra?', 'Una implementación única y una mensualidad. Sin comisiones sobre tus ventas.'],
    ],
  ],
];
$C = $V[$vista];
$canon = $origen . ($vista === 'inicio' ? '/' : '/' . $vista);

/* ---------- Íconos ---------- */
$ICO = [
  'sitio' => 'M3 4h14v12H3zM3 8h14M6 6h.01M8 6h.01',
  'hotel' => 'M3 17V8l7-5 7 5v9M7 17v-5h6v5',
  'voz' => 'M10 3a2.5 2.5 0 0 1 2.5 2.5v4a2.5 2.5 0 0 1-5 0v-4A2.5 2.5 0 0 1 10 3zM5 9.5a5 5 0 0 0 10 0M10 14.5V17',
  'cotiza' => 'M5 3h10v14H5zM8 7h4M8 10h4M8 13h2',
  'crm' => 'M10 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm-6 8a6 6 0 0 1 12 0',
  'correo' => 'M3 5h14v10H3zm0 0 7 6 7-6',
  'tarifa' => 'M4 4h12v12H4zM4 8h12M8 8v8',
  'margen' => 'M4 16 16 4M6 7a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm8 9a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z',
  'equipo' => 'M7 9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zm6 0a2.5 2.5 0 1 0 0-5M2 16a5 5 0 0 1 10 0m1-5a5 5 0 0 1 5 5',
];
$svg = fn($k) => '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $ICO[$k] . '"/></svg>';
$waIco = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8s-.4-.1-.6.1-.7.8-.8 1-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6a2.7 2.7 0 0 0 1.8-1.2 2.2 2.2 0 0 0 .1-1.3c0-.1-.2-.2-.5-.3z"/></svg>';
$tipoDef = $vista === 'mayoristas' ? 'mayorista' : ($vista === 'agencias' ? 'minorista' : '');
$waTxt = $vista === 'mayoristas' ? "Hola, soy mayorista/operador y quiero conocer $np." : "Hola, tengo una agencia de viajes y quiero conocer $np.";
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $e($C['title']) ?></title>
<meta name="description" content="<?= $e($C['desc']) ?>">
<link rel="canonical" href="<?= $e($canon) ?>">
<meta property="og:type" content="website"><meta property="og:title" content="<?= $e($C['title']) ?>"><meta property="og:description" content="<?= $e($C['desc']) ?>"><meta property="og:url" content="<?= $e($canon) ?>"><meta property="og:locale" content="es_CO">
<meta name="theme-color" content="#12161B">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&family=Hanken+Grotesk:wght@400;500;600;700&display=swap">
<style>
:root{--ink:#12161B;--paper:#F3F4F1;--card:#FFFFFF;--soft:#E8EAE5;--line:#DADDD6;--muted:#5B636B;--signal:#BBCF26;--signal-ink:#12161B;--deep:#12161B;--deep-ink:#F3F4F1;--deep-soft:#A9B0B6;--ok:#1F8A55;--danger:#B4372B;
  --f-display:"Outfit","Segoe UI",system-ui,sans-serif;--f-body:"Hanken Grotesk","Segoe UI",system-ui,sans-serif;--r:22px;--wrap:1160px}
@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){--ink:#EEF0F2;--paper:#0E1114;--card:#161B20;--soft:#1C2228;--line:#2A3138;--muted:#A3ABB3;--deep:#0A0D10;--ok:#4CC08A;--danger:#E06A5C}}
*{box-sizing:border-box}html{scroll-behavior:smooth;-webkit-text-size-adjust:100%}
@media (prefers-reduced-motion:reduce){html{scroll-behavior:auto}*{animation:none!important;transition:none!important}}
body{margin:0;background:var(--paper);color:var(--ink);font:400 17px/1.6 var(--f-body);overflow-x:hidden}
img,svg{display:block}a{color:inherit}
h1,h2,h3{font-family:var(--f-display);font-weight:600;letter-spacing:-.02em;margin:0;line-height:1.08}
p{margin:0}
.wrap{width:min(var(--wrap),100% - 32px);margin-inline:auto}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.skip{position:absolute;left:-999px;top:8px;background:var(--signal);color:var(--signal-ink);padding:10px 14px;border-radius:10px;z-index:50}.skip:focus{left:16px}
:focus-visible{outline:2px solid var(--signal);outline-offset:3px;border-radius:6px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:9px;padding:15px 22px;border-radius:999px;font:600 16px/1 var(--f-body);text-decoration:none;border:1.5px solid transparent;cursor:pointer;white-space:nowrap;transition:transform .15s,background .15s,border-color .15s}
.btn:hover{transform:translateY(-1px)}
.btn svg{width:18px;height:18px}
.btn.pri{background:var(--signal);color:var(--signal-ink)}
.btn.sec{border-color:currentColor;background:transparent}
.btn.ink{background:var(--ink);color:var(--paper)}
.eyebrow{display:inline-flex;align-items:center;gap:8px;font:600 13px/1 var(--f-body);letter-spacing:.08em;text-transform:uppercase;color:var(--muted)}
.eyebrow::before{content:"";width:8px;height:8px;border-radius:50%;background:var(--signal)}

/* Barra superior */
.top{position:sticky;top:0;z-index:20;background:color-mix(in srgb,var(--paper) 88%,transparent);backdrop-filter:saturate(1.4) blur(12px);border-bottom:1px solid transparent;transition:border-color .2s}
.top.scrolled{border-color:var(--line)}
.top .wrap{display:flex;align-items:center;justify-content:space-between;gap:16px;height:70px}
.logo{display:flex;align-items:center;gap:10px;text-decoration:none;font:700 19px/1 var(--f-display);letter-spacing:-.01em}
.logo i{width:30px;height:30px;border-radius:9px;background:var(--ink);display:grid;place-items:center}
.logo i::after{content:"";width:12px;height:12px;border-radius:50%;background:var(--signal)}
.menu{display:flex;align-items:center;gap:6px}
.menu a:not(.btn){text-decoration:none;font-weight:500;font-size:15px;padding:9px 13px;border-radius:999px;color:var(--muted)}
.menu a:not(.btn):hover,.menu a[aria-current="page"]{color:var(--ink);background:var(--soft)}
.menu .btn{padding:11px 18px;font-size:15px}
@media (max-width:820px){.menu a.hide-m{display:none}}
@media (max-width:520px){.menu a:not(.btn){display:none}.top .wrap{height:62px}}

/* Portada */
.hero{padding:clamp(48px,8vw,96px) 0 clamp(40px,6vw,72px)}
.hero .wrap{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:clamp(28px,5vw,64px);align-items:center}
.hero h1{font-size:clamp(40px,6.2vw,72px);margin:18px 0 20px}
.hero h1 em{font-style:normal;color:var(--muted)}
.hero .lead{font-size:clamp(18px,1.7vw,20.5px);color:var(--muted);max-width:560px}
.ctas{display:flex;flex-wrap:wrap;gap:12px;margin-top:30px}
.trust{display:flex;flex-wrap:wrap;gap:8px 20px;margin-top:26px;font-size:14.5px;color:var(--muted)}
.trust span{display:flex;align-items:center;gap:7px}.trust span::before{content:"";width:16px;height:16px;border-radius:50%;background:color-mix(in srgb,var(--ok) 18%,transparent) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='m4.5 8.2 2.3 2.3 4.7-4.8' fill='none' stroke='%231F8A55' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/12px no-repeat}
.dark .hero,.hero.dark{background:var(--deep);color:var(--deep-ink)}
.hero.dark .lead,.hero.dark h1 em,.hero.dark .trust,.hero.dark .eyebrow{color:var(--deep-soft)}
.hero.dark .btn.sec{color:var(--deep-ink)}
@media (max-width:900px){.hero .wrap{grid-template-columns:1fr}}

/* Maqueta del producto */
.mock{position:relative;padding:0 0 28px 0}
.browser{background:var(--card);border:1px solid var(--line);border-radius:20px;box-shadow:0 30px 80px -30px rgba(18,22,27,.35);overflow:hidden;color:var(--ink)}
.bbar{display:flex;align-items:center;gap:6px;padding:11px 14px;border-bottom:1px solid var(--line);background:var(--soft)}
.bbar i{width:9px;height:9px;border-radius:50%;background:var(--line)}
.bbar span{margin-left:10px;flex:1;background:var(--card);border-radius:999px;padding:5px 12px;font-size:12px;color:var(--muted);overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.bhero{padding:22px 20px 18px;background:linear-gradient(135deg,#1C3B47,#2E6B6A 55%,#C9A86A);color:#fff}
.bhero b{display:block;font:600 22px/1.15 var(--f-display);max-width:260px}
.bhero small{opacity:.85;font-size:12.5px}
.bsearch{margin:-14px 16px 0;position:relative;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:12px;display:grid;grid-template-columns:1fr auto;gap:10px;align-items:center;box-shadow:0 10px 30px -14px rgba(0,0,0,.3)}
.bsearch p{font:500 14px/1.4 var(--f-display)}
.bsearch p span{color:var(--muted)}
.bsearch .mic{width:36px;height:36px;border-radius:50%;background:var(--signal);display:grid;place-items:center;color:var(--signal-ink)}
.bsearch .mic svg{width:18px;height:18px}
.bres{display:grid;gap:8px;padding:14px 16px 18px}
.bres div{display:grid;grid-template-columns:44px 1fr auto;gap:12px;align-items:center;padding:8px;border:1px solid var(--line);border-radius:12px;font-size:13px}
.bres div i{width:44px;height:36px;border-radius:8px;background:linear-gradient(135deg,#86B6B0,#2E6B6A)}
.bres div:nth-child(2) i{background:linear-gradient(135deg,#E3C38C,#B07A3B)}
.bres div b{display:block;font-size:13.5px}.bres div small{color:var(--muted)}
.bres div strong{font:700 14px/1 var(--f-display)}
.notif{position:absolute;right:-8px;bottom:0;width:min(290px,80%);background:var(--card);color:var(--ink);border:1px solid var(--line);border-radius:16px;padding:12px 14px;display:grid;grid-template-columns:34px 1fr;gap:10px;box-shadow:0 20px 50px -20px rgba(18,22,27,.45);animation:pop .6s .8s both}
.notif .ic{width:34px;height:34px;border-radius:10px;background:#25D366;color:#fff;display:grid;place-items:center}.notif .ic svg{width:20px;height:20px}
.notif b{font-size:13.5px;display:block}.notif small{font-size:12.5px;color:var(--muted);line-height:1.35;display:block}
@keyframes pop{from{opacity:0;transform:translateY(12px) scale(.97)}}
@media (max-width:520px){.notif{right:0}}

/* Maqueta tarifario (mayoristas) */
.tarif{padding:16px;display:grid;gap:10px}
.tarif .th{display:flex;justify-content:space-between;align-items:center;gap:8px}
.tarif .th b{font:600 16px/1.2 var(--f-display)}
.tag{font:600 11.5px/1 var(--f-body);padding:6px 9px;border-radius:999px;background:var(--soft);color:var(--muted)}
.tag.ok{background:color-mix(in srgb,var(--ok) 15%,transparent);color:var(--ok)}
.tgrid{width:100%;border-collapse:collapse;font-size:13px}
.tgrid th{text-align:left;font-weight:600;color:var(--muted);font-size:11.5px;padding:6px 8px;border-bottom:1px solid var(--line)}
.tgrid td{padding:8px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums}
.tgrid td:last-child{font-weight:700}
.tgrid .gan{color:var(--ok)}
.tfoot{display:flex;justify-content:space-between;gap:10px;font-size:12.5px;color:var(--muted);padding-top:2px}

/* Secciones */
section{scroll-margin-top:80px}
.block{padding:clamp(56px,8vw,104px) 0}
.block.alt{background:var(--card);border-block:1px solid var(--line)}
.shead{max-width:720px;margin-bottom:clamp(28px,4vw,48px)}
.shead h2{font-size:clamp(30px,4vw,48px);margin-top:14px}
.shead p{color:var(--muted);margin-top:14px;font-size:18px}

/* Caminos (inicio) */
.paths{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
.path{position:relative;display:grid;gap:16px;align-content:start;padding:clamp(24px,3vw,36px);border-radius:var(--r);border:1px solid var(--line);background:var(--card);text-decoration:none;transition:transform .2s,border-color .2s,box-shadow .2s;min-height:320px}
.path:hover{transform:translateY(-3px);border-color:var(--ink);box-shadow:0 24px 50px -30px rgba(18,22,27,.4)}
.path.deep{background:var(--deep);color:var(--deep-ink);border-color:var(--deep)}
.path .k{font:600 13px/1 var(--f-body);letter-spacing:.08em;text-transform:uppercase;color:var(--muted)}
.path.deep .k,.path.deep p{color:var(--deep-soft)}
.path h3{font-size:clamp(26px,2.8vw,34px)}
.path p{color:var(--muted)}
.path ul{list-style:none;padding:0;margin:0;display:grid;gap:8px;font-size:15.5px}
.path li{display:flex;gap:10px}.path li::before{content:"";flex:none;width:7px;height:7px;border-radius:50%;background:var(--signal);margin-top:9px}
.path .go{margin-top:auto;display:inline-flex;align-items:center;gap:8px;font-weight:600}
.path .go svg{width:18px;height:18px;transition:transform .2s}.path:hover .go svg{transform:translateX(4px)}
@media (max-width:760px){.paths{grid-template-columns:1fr}.path{min-height:0}}

/* Dolores */
.pains{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.pain{padding:22px;border-radius:18px;background:var(--paper);border:1px solid var(--line)}
.pain b{display:block;font:600 18px/1.25 var(--f-display);margin-bottom:8px}
.pain p{color:var(--muted);font-size:15.5px}
.pain .n{font:600 13px/1 var(--f-body);color:var(--muted);display:block;margin-bottom:14px}
@media (max-width:980px){.pains{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:560px){.pains{grid-template-columns:1fr}}

/* Funciones */
.feats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.feat{padding:26px;border-radius:var(--r);background:var(--card);border:1px solid var(--line);display:grid;gap:10px;align-content:start}
.block.alt .feat{background:var(--paper)}
.feat .ico{width:46px;height:46px;border-radius:14px;background:var(--ink);color:var(--signal);display:grid;place-items:center;margin-bottom:6px}
.feat .ico svg{width:22px;height:22px}
.feat h3{font-size:21px}
.feat p{color:var(--muted);font-size:15.5px}
@media (max-width:980px){.feats{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:620px){.feats{grid-template-columns:1fr}}

/* Red de agencias */
.red{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:clamp(24px,4vw,56px);align-items:center;background:var(--deep);color:var(--deep-ink);border-radius:28px;padding:clamp(28px,5vw,60px)}
.red h2{font-size:clamp(28px,3.6vw,44px);margin:14px 0}
.red p{color:var(--deep-soft)}
.red .eyebrow{color:var(--deep-soft)}
.nodes{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;position:relative}
.nodes div{border:1px solid #FFFFFF22;border-radius:14px;padding:14px 12px;font-size:13px;color:var(--deep-soft);display:grid;gap:6px}
.nodes div b{color:var(--deep-ink);font:600 14px/1.2 var(--f-display)}
.nodes div i{height:6px;border-radius:999px;background:var(--c,#FFFFFF33);width:60%}
.nodes .hub{grid-column:1/-1;background:var(--signal);color:var(--signal-ink);border:0;text-align:center}
.nodes .hub b{color:var(--signal-ink);font-size:16px}
@media (max-width:860px){.red{grid-template-columns:1fr}}

/* Pasos */
.steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;counter-reset:p}
.step{padding:26px;border-top:2px solid var(--ink);display:grid;gap:8px}
.step::before{counter-increment:p;content:"0" counter(p);font:600 15px/1 var(--f-display);color:var(--muted);margin-bottom:10px}
.step b{font:600 21px/1.2 var(--f-display)}
.step p{color:var(--muted);font-size:15.5px}
@media (max-width:760px){.steps{grid-template-columns:1fr}.step{padding:20px 0}}

/* Planes */
.plans{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;max-width:920px}
.plan{position:relative;padding:clamp(24px,3vw,34px);border-radius:var(--r);border:1px solid var(--line);background:var(--card);display:grid;gap:14px;align-content:start}
.block.alt .plan{background:var(--paper)}
.plan.top-pick{border:2px solid var(--ink)}
.plan .badge{position:absolute;top:-13px;left:24px;background:var(--signal);color:var(--signal-ink);font:700 12px/1 var(--f-body);letter-spacing:.06em;text-transform:uppercase;padding:7px 11px;border-radius:999px}
.plan .badge.soon{background:var(--ink);color:var(--paper)}
.plan h3{font-size:26px}
.plan .para{color:var(--muted);font-size:15.5px;margin-top:-6px}
.price{display:flex;align-items:baseline;gap:6px;flex-wrap:wrap}
.price small{font-size:14px;color:var(--muted)}
.price b{font:700 clamp(34px,4vw,44px)/1 var(--f-display);letter-spacing:-.02em}
.price b.txt{font-size:30px}
.setup{font-size:14px;color:var(--muted);padding-bottom:14px;border-bottom:1px solid var(--line)}
.plan ul{list-style:none;padding:0;margin:0;display:grid;gap:10px;font-size:15.5px}
.plan li{display:grid;grid-template-columns:18px 1fr;gap:10px}
.plan li::before{content:"";width:18px;height:18px;margin-top:3px;border-radius:50%;background:color-mix(in srgb,var(--ok) 16%,transparent) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='m4.5 8.2 2.3 2.3 4.7-4.8' fill='none' stroke='%231F8A55' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/13px no-repeat}
.plan .btn{margin-top:8px;justify-self:start}
.pnote{margin-top:20px;font-size:14.5px;color:var(--muted);max-width:760px}
@media (max-width:760px){.plans{grid-template-columns:1fr}}

/* Preguntas */
.faq{display:grid;gap:10px;max-width:820px}
.faq details{border:1px solid var(--line);border-radius:16px;background:var(--card);padding:0 20px}
.block.alt .faq details{background:var(--paper)}
.faq summary{list-style:none;cursor:pointer;display:flex;justify-content:space-between;gap:16px;align-items:center;padding:18px 0;font:600 17.5px/1.35 var(--f-display)}
.faq summary::-webkit-details-marker{display:none}
.faq summary::after{content:"+";font:400 26px/1 var(--f-body);color:var(--muted);transition:transform .2s}
.faq details[open] summary::after{transform:rotate(45deg)}
.faq details p{color:var(--muted);padding:0 0 18px;margin-top:-4px}

/* Contacto */
.contact{display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr);gap:clamp(24px,5vw,64px);align-items:start}
.contact h2{font-size:clamp(30px,4vw,48px);margin:14px 0}
.contact .side p{color:var(--muted);font-size:18px}
.contact .side .btn{margin-top:24px}
.form{background:var(--card);border:1px solid var(--line);border-radius:24px;padding:clamp(20px,3vw,32px);display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.form .full{grid-column:1/-1}
.form label{display:grid;gap:6px;font-size:14px;font-weight:600}
.form input,.form select,.form textarea{width:100%;font:400 16px/1.4 var(--f-body);color:var(--ink);background:var(--paper);border:1.5px solid var(--line);border-radius:12px;padding:12px 14px}
.form textarea{resize:vertical;min-height:90px}
.form input:focus,.form select:focus,.form textarea:focus{outline:none;border-color:var(--ink)}
.form .chk{display:flex;gap:10px;align-items:flex-start;font-weight:400;font-size:14px;color:var(--muted)}
.form .chk input{width:18px;height:18px;margin-top:2px;flex:none;accent-color:var(--ink)}
.form .hp{position:absolute;left:-9999px}
.form .msg{font-size:15px}.form .msg.ok{color:var(--ok);font-weight:600}.form .msg.err{color:var(--danger)}
.form button{justify-self:start}
.form.done>:not(.msg){display:none}.form.done .msg{grid-column:1/-1;font-size:18px;padding:30px 0}
@media (max-width:860px){.contact{grid-template-columns:1fr}}
@media (max-width:520px){.form{grid-template-columns:1fr}}

/* Cierre */
.closing{text-align:center;display:grid;justify-items:center;gap:18px}
.closing h2{font-size:clamp(30px,4.6vw,56px);max-width:820px}
.closing p{color:var(--muted);max-width:620px;font-size:18px}

footer{border-top:1px solid var(--line);padding:30px 0 40px;font-size:14px;color:var(--muted)}
footer .wrap{display:flex;flex-wrap:wrap;gap:12px 24px;justify-content:space-between;align-items:center}
footer .fcontact{display:flex;flex-wrap:wrap;gap:4px 14px;align-items:baseline;flex-basis:100%;padding-bottom:12px;border-bottom:1px solid var(--line);margin-bottom:4px}
footer .fcontact b{color:var(--ink);font-weight:600}footer .fcontact a{color:var(--ink);text-decoration:underline;text-underline-offset:3px}
footer nav{display:flex;flex-wrap:wrap;gap:6px 18px}footer a{text-decoration:none}footer a:hover{color:var(--ink)}
.wafab{position:fixed;right:18px;bottom:18px;width:56px;height:56px;border-radius:50%;background:#25D366;color:#fff;display:grid;place-items:center;box-shadow:0 10px 30px -10px rgba(0,0,0,.45);z-index:30}
.wafab svg{width:28px;height:28px}
.reveal{opacity:0;transform:translateY(16px);transition:opacity .6s,transform .6s}.reveal.in{opacity:1;transform:none}
</style>
</head>
<body>
<a class="skip" href="#main">Saltar al contenido</a>
<header class="top" id="top"><div class="wrap">
  <a class="logo" href="/"><i></i><?= $e($np) ?></a>
  <nav class="menu" aria-label="Principal">
    <a href="/agencias"<?= $vista === 'agencias' ? ' aria-current="page"' : '' ?>>Agencias</a>
    <a href="/mayoristas"<?= $vista === 'mayoristas' ? ' aria-current="page"' : '' ?>>Mayoristas</a>
    <?php if ($vista !== 'inicio'): ?><a class="hide-m" href="#planes">Planes</a><?php endif; ?>
    <?php if ($demoUrl): ?><a class="hide-m" href="<?= $e($demoUrl) ?>" target="_blank" rel="noopener">Ver demo</a><?php endif; ?>
    <a class="btn ink" href="#contacto">Hablemos</a>
  </nav>
</div></header>

<main id="main">
<section class="hero<?= $vista === 'mayoristas' ? ' dark' : '' ?>"><div class="wrap">
  <div>
    <span class="eyebrow"><?= $e($C['eyebrow']) ?></span>
    <h1><?= $C['h1'] ?></h1>
    <p class="lead"><?= $e($C['lead']) ?></p>
    <div class="ctas">
      <?php if ($vista === 'inicio'): ?>
        <a class="btn pri" href="#caminos">Elige tu tipo de negocio</a>
        <?php if ($demoUrl): ?><a class="btn sec" href="<?= $e($demoUrl) ?>" target="_blank" rel="noopener">Ver la demo en vivo</a><?php endif; ?>
      <?php else: ?>
        <a class="btn pri" href="#contacto"><?= $e($C['cta']) ?></a>
        <?php if ($demoUrl): ?><a class="btn sec" href="<?= $e($demoUrl) ?>" target="_blank" rel="noopener">Ver la demo en vivo</a><?php endif; ?>
      <?php endif; ?>
    </div>
    <div class="trust"><span>Sin programadores</span><span>Tu marca y tu dominio</span><span><?= $vista === 'mayoristas' ? 'Sin comisiones sobre tus ventas' : 'Listo en días, no en meses' ?></span></div>
  </div>
  <div class="mock" aria-hidden="true">
    <?php if ($vista === 'mayoristas'): ?>
    <div class="browser">
      <div class="bbar"><i></i><i></i><i></i><span>tuoperador.com/backoffice · Tarifarios</span></div>
      <div class="tarif">
        <div class="th"><b>Hotel Playa Blanca · Cartagena</b><span class="tag ok">Publicado</span></div>
        <table class="tgrid"><thead><tr><th>Temporada</th><th>Neto</th><th>Margen</th><th>Venta</th></tr></thead><tbody>
          <tr><td>Alta · 15 dic – 15 ene</td><td>$412.000</td><td class="gan">+18%</td><td>$486.160</td></tr>
          <tr><td>Media · 16 ene – 31 mar</td><td>$338.000</td><td class="gan">+18%</td><td>$398.840</td></tr>
          <tr><td>Baja · 1 abr – 14 jun</td><td>$296.000</td><td class="gan">+18%</td><td>$349.280</td></tr>
        </tbody></table>
        <div class="tfoot"><span>Por noche · habitación doble</span><span>Tarifario 2027.pdf</span></div>
      </div>
    </div>
    <div class="notif"><div class="ic" style="background:var(--signal);color:var(--signal-ink)"><?= $svg('crm') ?></div><div><b>Nueva solicitud · Viajes Andinos</b><small>Cartagena · 16–20 ene · 2 adultos · Ganancia $242.000</small></div></div>
    <?php else: ?>
    <div class="browser">
      <div class="bbar"><i></i><i></i><i></i><span>www.tuagencia.com</span></div>
      <div class="bhero"><small>Viajes Tu Agencia</small><b>Tu próximo viaje empieza aquí</b></div>
      <div class="bsearch"><p>Hotel en Cartagena del 12 al 16 de diciembre, <span>somos 2 adultos y 1 niño</span></p><span class="mic"><?= $svg('voz') ?></span></div>
      <div class="bres">
        <div><i></i><span><b>Hotel Bahía Real</b><small>4 noches · desayuno incluido</small></span><strong>$2.480.000</strong></div>
        <div><i></i><span><b>Paquete Islas del Rosario</b><small>Tour + traslados</small></span><strong>$690.000</strong></div>
      </div>
    </div>
    <div class="notif"><div class="ic"><?= $waIco ?></div><div><b>Nueva cotización</b><small>Laura M. · Cartagena · 12–16 dic · 2 adultos, 1 niño</small></div></div>
    <?php endif; ?>
  </div>
</div></section>

<?php if ($vista === 'inicio'): ?>
<section class="block" id="caminos"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">Hecha para tu tipo de negocio</span><h2>Una plataforma, dos formas de crecer.</h2><p>Escoge tu camino y te mostramos cómo funciona para ti.</p></div>
  <div class="paths">
    <a class="path reveal" href="/agencias">
      <span class="k">Agencias de viajes</span>
      <h3>Convierte tus redes y tu WhatsApp en ventas.</h3>
      <p>Un sitio con tu marca que cotiza solo y te entrega clientes listos para cerrar.</p>
      <ul><li>Hoteles con precio en línea y tus paquetes</li><li>El viajero escribe o dicta su viaje</li><li>Cada solicitud en tu CRM</li></ul>
      <span class="go">Ver para agencias <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 10h12M11 5l5 5-5 5"/></svg></span>
    </a>
    <a class="path deep reveal" href="/mayoristas">
      <span class="k">Mayoristas y operadores</span>
      <h3>Pon tus tarifarios a vender por ti.</h3>
      <p>Tus agencias cotizan solas con tu margen aplicado y tu equipo deja de responder lo mismo.</p>
      <ul><li>Netos por temporada, margen y fees</li><li>Tu producto junto a proveedores en línea</li><li>Campañas a tu red de agencias</li></ul>
      <span class="go">Ver para mayoristas <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 10h12M11 5l5 5-5 5"/></svg></span>
    </a>
  </div>
</div></section>
<section class="block alt"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">Qué incluye</span><h2>Todo en un solo lugar, administrado por ti.</h2></div>
  <div class="feats">
    <?php foreach ([['sitio', 'Sitio con tu marca', 'Logo, colores, tipografía y dominio propio. Varios modelos de portada y de buscador.'], ['hotel', 'Precios en línea', 'Hoteles con tarifa en tiempo real y tu margen aplicado, junto a tu propio producto.'], ['tarifa', 'Tarifarios propios', 'Alojamientos, actividades, transportes y circuitos con temporadas y netos.'], ['cotiza', 'Cotizador', 'Adicionales, totales y una solicitud completa para tu equipo.'], ['crm', 'CRM de solicitudes', 'Prospectos sin duplicados, estados y contacto por WhatsApp en un clic.'], ['correo', 'Correos y campañas', 'Automatizaciones y campañas a tus listas de clientes o agencias.']] as $f): ?>
    <div class="feat reveal"><span class="ico"><?= $svg($f[0]) ?></span><h3><?= $e($f[1]) ?></h3><p><?= $e($f[2]) ?></p></div>
    <?php endforeach; ?>
  </div>
</div></section>
<?php else: ?>

<section class="block alt"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">El problema</span><h2><?= $e($C['dolor_t']) ?></h2></div>
  <div class="pains">
    <?php foreach ($C['dolor'] as $i => $d): ?><div class="pain reveal"><span class="n">0<?= $i + 1 ?></span><b><?= $e($d[0]) ?></b><p><?= $e($d[1]) ?></p></div><?php endforeach; ?>
  </div>
</div></section>

<section class="block" id="funciones"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">La solución</span><h2><?= $e($C['sol_t']) ?></h2></div>
  <div class="feats">
    <?php foreach ($C['sol'] as $f): ?><div class="feat reveal"><span class="ico"><?= $svg($f[0]) ?></span><h3><?= $e($f[1]) ?></h3><p><?= $e($f[2]) ?></p></div><?php endforeach; ?>
  </div>
</div></section>

<?php if (!empty($C['red'])): ?>
<section class="block" style="padding-top:0"><div class="wrap">
  <div class="red reveal">
    <div><span class="eyebrow">Próximamente · Red de agencias</span><h2>Dale a cada agencia aliada su propio sitio, con tu producto adentro.</h2>
      <p>Cada agencia vende con su marca y tu tarifario. Tú controlas netos y márgenes, y ves qué vende cada una. Lo estamos abriendo con los primeros mayoristas.</p></div>
    <div class="nodes" aria-hidden="true">
      <div class="hub"><b>Tu tarifario</b>Netos · temporadas · margen</div>
      <div style="--c:#7FB8B0"><b>Viajes Andinos</b>su marca<i></i></div>
      <div style="--c:#E3B66E"><b>Sol y Mar</b>su marca<i></i></div>
      <div style="--c:#B79BD8"><b>Rutas del Sur</b>su marca<i></i></div>
    </div>
  </div>
</div></section>
<?php endif; ?>

<section class="block alt"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">Cómo empezamos</span><h2>De la primera llamada a vender en línea.</h2></div>
  <div class="steps"><?php foreach ($C['pasos'] as $p): ?><div class="step reveal"><b><?= $e($p[0]) ?></b><p><?= $e($p[1]) ?></p></div><?php endforeach; ?></div>
</div></section>

<section class="block" id="planes"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">Planes</span><h2><?= $vista === 'mayoristas' ? 'Una inversión que se paga con el tiempo que libera tu equipo.' : 'Menos de lo que cuesta un asesor medio tiempo.' ?></h2>
    <p><?= $vista === 'mayoristas' ? 'Implementación única y mensualidad fija. Sin comisiones sobre tus ventas.' : 'Implementación única y mensualidad fija. Sin comisiones sobre tus ventas y sin permanencia.' ?></p></div>
  <div class="plans">
    <?php foreach ($PLANES[$vista] as $p): ?>
    <div class="plan reveal<?= !empty($p['destacado']) ? ' top-pick' : '' ?>">
      <?php if (!empty($p['pronto'])): ?><span class="badge soon">Próximamente</span><?php elseif (!empty($p['destacado'])): ?><span class="badge">Recomendado</span><?php endif; ?>
      <h3><?= $e($p['nombre']) ?></h3><p class="para"><?= $e($p['para']) ?></p>
      <div class="price"><?php if (!empty($p['pre'])): ?><small><?= $e($p['pre']) ?></small><?php endif; ?>
        <?php if (is_numeric(str_replace('.', '', $p['precio']))): ?><b>$<?= $e($p['precio']) ?></b><small><?= $e($p['periodo']) ?> + IVA</small><?php else: ?><b class="txt"><?= $e($p['precio']) ?></b><?php endif; ?></div>
      <p class="setup"><?= $e($p['setup']) ?></p>
      <ul><?php foreach ($p['items'] as $it): ?><li><?= $e($it) ?></li><?php endforeach; ?></ul>
      <a class="btn <?= !empty($p['destacado']) ? 'pri' : 'sec' ?>" href="#contacto" data-plan="<?= $e($p['nombre']) ?>"><?= !empty($p['pronto']) ? 'Quiero ser de los primeros' : 'Elegir ' . $e($p['nombre']) ?></a>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="pnote reveal">Pago anual: dos meses gratis. <?= $vista === 'agencias' ? 'Las tarifas de los proveedores en línea se pagan directamente al proveedor según su modelo. ' : '' ?>¿Necesitas algo a la medida? Lo cotizamos por bolsa de horas y queda dentro de la plataforma.</p>
</div></section>

<section class="block alt"><div class="wrap">
  <div class="shead reveal"><span class="eyebrow">Preguntas frecuentes</span><h2>Lo que nos suelen preguntar.</h2></div>
  <div class="faq"><?php foreach ($C['faq'] as $q): ?><details class="reveal"><summary><?= $e($q[0]) ?></summary><p><?= $e($q[1]) ?></p></details><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<section class="block" id="contacto"><div class="wrap contact">
  <div class="side reveal">
    <span class="eyebrow">Hablemos</span>
    <h2><?= $vista === 'mayoristas' ? 'Veamos cómo se vería tu producto en línea.' : ($vista === 'agencias' ? 'Tu agencia puede estar vendiendo en línea este mes.' : 'Cuéntanos de tu negocio.') ?></h2>
    <p><?= $vista === 'mayoristas' ? 'Déjanos tus datos y agendamos una reunión de diagnóstico con tu equipo. Sin compromiso.' : 'Déjanos tus datos y te mostramos la plataforma en una demo de 30 minutos. Sin compromiso.' ?></p>
    <?php if ($wa): ?><a class="btn sec" href="<?= $e($waLink($waTxt)) ?>" target="_blank" rel="noopener"><?= $waIco ?> Escríbenos por WhatsApp</a><?php endif; ?>
  </div>
  <form class="form reveal" id="leadForm" novalidate>
    <label>Tu nombre<input name="nombre" autocomplete="name" required maxlength="120"></label>
    <label>Agencia o empresa<input name="agencia" autocomplete="organization" required maxlength="160"></label>
    <label>Tipo de negocio<select name="tipo" required>
      <option value="">Elige una opción</option>
      <option value="minorista"<?= $tipoDef === 'minorista' ? ' selected' : '' ?>>Agencia de viajes (minorista)</option>
      <option value="mayorista"<?= $tipoDef === 'mayorista' ? ' selected' : '' ?>>Mayorista u operador</option>
      <option value="otro">Otro</option></select></label>
    <label>Ciudad<input name="ciudad" autocomplete="address-level2" maxlength="80"></label>
    <label>WhatsApp<input name="whatsapp" type="tel" autocomplete="tel" inputmode="tel" required maxlength="30" placeholder="300 123 4567"></label>
    <label>Correo<input name="correo" type="email" autocomplete="email" required maxlength="160"></label>
    <label class="full">¿Qué te gustaría resolver? <span style="font-weight:400;color:var(--muted)">(opcional)</span><textarea name="mensaje" maxlength="1500"></textarea></label>
    <input class="hp" name="web" tabindex="-1" autocomplete="off" aria-hidden="true">
    <input type="hidden" name="plan" value="">
    <label class="chk full"><input type="checkbox" name="acepta" value="1" required> <span>Autorizo el tratamiento de mis datos para que me contacten sobre <?= $e($np) ?>, según la Ley 1581 de 2012. Puedo pedir que los borren cuando quiera.</span></label>
    <button class="btn pri" type="submit">Quiero que me contacten</button>
    <p class="msg full" id="leadMsg" role="status" aria-live="polite"></p>
  </form>
</div></section>
</main>

<footer><div class="wrap">
  <div class="fcontact" id="contacto-directo"><b><?= $e($vNombre) ?></b><span><?= $e($vCargo) ?></span>
    <a href="<?= $e($waLink('Hola ' . $vNombre . ', quiero conocer ' . $np . '.')) ?>" target="_blank" rel="noopener">WhatsApp <?= $e($vTel) ?></a>
    <a href="mailto:<?= $e($vMail) ?>"><?= $e($vMail) ?></a></div>
  <span>© <?= date('Y') ?> <?= $e($np) ?> · Plataforma de viajes en marca blanca</span>
  <nav aria-label="Pie de página"><a href="/agencias">Agencias</a><a href="/mayoristas">Mayoristas</a><?php if ($demoUrl): ?><a href="<?= $e($demoUrl) ?>" target="_blank" rel="noopener">Demo</a><?php endif; ?><a href="#contacto">Contacto</a></nav>
</div></footer>
<?php if ($wa): ?><a class="wafab" href="<?= $e($waLink($waTxt)) ?>" target="_blank" rel="noopener" aria-label="Escríbenos por WhatsApp"><?= $waIco ?></a><?php endif; ?>

<script>
(() => {
  const top = document.getElementById("top");
  addEventListener("scroll", () => top.classList.toggle("scrolled", scrollY > 8), { passive: true });
  const io = "IntersectionObserver" in window ? new IntersectionObserver(es => es.forEach(x => { if (x.isIntersecting) { x.target.classList.add("in"); io.unobserve(x.target); } }), { rootMargin: "0px 0px -8% 0px" }) : null;
  document.querySelectorAll(".reveal").forEach(el => io ? io.observe(el) : el.classList.add("in"));
  const f = document.getElementById("leadForm"), msg = document.getElementById("leadMsg");
  document.querySelectorAll("[data-plan]").forEach(a => a.addEventListener("click", () => { f.plan.value = a.dataset.plan; }));
  const q = new URLSearchParams(location.search), utm = ["utm_source", "utm_medium", "utm_campaign"].map(k => q.get(k) || "").join("|");
  f.addEventListener("submit", async ev => {
    ev.preventDefault();
    msg.className = "msg full";
    const bad = [...f.querySelectorAll("[required]")].find(x => x.type === "checkbox" ? !x.checked : !x.value.trim() || (x.type === "email" && !x.checkValidity()));
    if (bad) { msg.classList.add("err"); msg.textContent = bad.type === "checkbox" ? "Para contactarte necesitamos tu autorización de datos." : bad.type === "email" && bad.value ? "Revisa el correo." : "Completa los campos que faltan."; bad.focus(); return; }
    const btn = f.querySelector("button"); btn.disabled = true; msg.textContent = "Enviando…";
    const data = Object.fromEntries(new FormData(f)); data.pagina = <?= json_encode($vista) ?>; data.utm = utm;
    try {
      const r = await fetch("/api/interesados.php", { method: "POST", headers: { "Content-Type": "application/json", "X-AVM": "1" }, body: JSON.stringify(data) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || "error");
      f.classList.add("done"); msg.classList.add("ok"); msg.textContent = "¡Listo, " + data.nombre.split(" ")[0] + "! Te escribiremos muy pronto para agendar la demo.";
    } catch (x) {
      btn.disabled = false; msg.classList.add("err");
      msg.textContent = x.message === "limite" ? "Recibimos varios envíos seguidos. Espera unos minutos e intenta de nuevo." : "No pudimos enviar tus datos. Intenta de nuevo<?= $wa ? ' o escríbenos por WhatsApp' : '' ?>.";
    }
  });
})();
</script>
</body>
</html>
