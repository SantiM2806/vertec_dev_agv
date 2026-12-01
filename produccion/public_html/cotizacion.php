<?php
/**
 * Cotización para el cliente, con la marca de la agencia. Se comparte con su enlace privado (?id=<token>)
 * y se descarga en PDF desde el navegador (Imprimir → Guardar como PDF; ?imprimir=1 abre ese diálogo solo).
 */
require __DIR__ . '/api/_nucleo.php';
avm_tenant();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$tok = (string) ($_GET['id'] ?? '');
$r = null;
if (preg_match('/^[a-f0-9]{32}$/', $tok)) {
    try { $st = avm_db()->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ? AND token = ?'); $st->execute([avm_tid(), $tok]); $r = $st->fetch() ?: null; } catch (PDOException $x) { $r = null; }
}
if (!$r) { http_response_code(404); exit('<!doctype html><meta charset="utf-8"><title>Cotización no encontrada</title><p style="font:16px system-ui;padding:40px">Esta cotización no existe o el enlace está incompleto.</p>'); }
$d = json_decode((string) $r['data'], true) ?: [];
$b = avm_marca();
$c = (array) ((avm_get('site/content') ?? [])['contact'] ?? []);
$acc = avm_hex((string) $b['accent'], '#BBCF26'); $dark = avm_hex((string) $b['dark'], '#12161B');
$tinta = avm_luz($acc) > 0.5 ? '#14181D' : '#FFFFFF';
$f = AVM_FUENTES[$b['fonts']] ?? AVM_FUENTES['moderna'];
$logo = (string) ($b['logo'] ?? '') !== '' ? 'api/marca.php?img=logo&v=' . substr(md5((string) $b['logo']), 0, 8) : '';
$trm = (float) ($d['trm'] ?? 0); $mon = (string) ($d['moneda'] ?? 'ambas');
$usd = fn($v) => 'USD ' . number_format((float) $v, 0, ',', '.');
$cop = fn($v) => '$' . number_format(round((float) $v * $trm / 1000) * 1000, 0, ',', '.') . ' COP';
$precio = function ($v) use ($mon, $trm, $usd, $cop, $e) {
    if ((float) $v <= 0) return '<span class="pc">Por confirmar</span>';
    if ($mon === 'cop' && $trm > 1000) return '<b>' . $e($cop($v)) . '</b>';
    if ($mon === 'usd' || $trm <= 1000) return '<b>' . $e($usd($v)) . '</b>';
    return '<b>' . $e($usd($v)) . '</b><small>≈ ' . $e($cop($v)) . '</small>';
};
function strftime_es(string $s): string {
    $t = strtotime($s); if (!$t) return '';
    $m = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    return date('j', $t) . ' ' . $m[(int) date('n', $t) - 1] . ' ' . date('Y', $t);
}
$creada = strtotime((string) $r['created']) ?: time();
$vence = date('Y-m-d', $creada + 86400 * max(1, (int) ($d['validez'] ?? 3)));
$items = (array) ($d['items'] ?? []);
$base = array_values(array_filter($items, fn($i) => empty($i['opcional'])));
$opc = array_values(array_filter($items, fn($i) => !empty($i['opcional'])));
$v = (array) ($d['viaje'] ?? []);
$wa = preg_replace('/\D/', '', (string) ($c['waMain'] ?? ''));
$tipoTxt = ['hotel' => 'Alojamiento', 'vuelo' => 'Vuelo', 'actividad' => 'Actividad', 'traslado' => 'Traslado', 'asistencia' => 'Asistencia médica', 'adicional' => 'Adicional', 'manual' => 'Servicio'];
$card = function (array $i) use ($e, $precio, $tipoTxt) {
    return '<article class="it">' . ($i['foto'] ? '<div class="ph"><img src="' . $e($i['foto']) . '" alt="" referrerpolicy="no-referrer"></div>' : '')
        . '<div class="ib"><span class="ey">' . $e($tipoTxt[$i['tipo']] ?? 'Servicio') . '</span><h3>' . $e($i['titulo']) . '</h3>'
        . ($i['detalle'] ? '<p class="dt">' . $e($i['detalle']) . '</p>' : '')
        . ($i['filas'] ? '<dl>' . implode('', array_map(fn($x) => '<dt>' . $e($x[0]) . '</dt><dd>' . $e($x[1]) . '</dd>', $i['filas'])) . '</dl>' : '')
        . '</div><div class="ip">' . $precio($i['total']) . '</div></article>';
};
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= $e($r['numero'] . ' · ' . $r['cliente'] . ' · ' . $b['name']) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=<?= $e($f[2]) ?>&display=swap">
<style>
:root{--acc:<?= $acc ?>;--acc-ink:<?= $tinta ?>;--dark:<?= $dark ?>;--ink:#15191E;--muted:#5E6670;--line:#E3E6E9;--soft:#F4F5F3;--fd:"<?= $e($f[0]) ?>",system-ui,sans-serif;--fb:"<?= $e($f[1]) ?>",system-ui,sans-serif}
*{box-sizing:border-box}html{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:#E9EBEE;color:var(--ink);font:14px/1.5 var(--fb)}
.bar{position:sticky;top:0;z-index:2;display:flex;gap:10px;justify-content:center;flex-wrap:wrap;padding:12px;background:rgba(233,235,238,.92);backdrop-filter:blur(6px)}
.bar a,.bar button{font:600 14px/1 var(--fb);padding:11px 16px;border-radius:999px;border:1px solid #C9CED3;background:#fff;color:var(--ink);text-decoration:none;cursor:pointer}
.bar .pri{background:var(--dark);color:#fff;border-color:var(--dark)}
.doc{width:min(210mm,100%);margin:0 auto 40px;background:#fff;box-shadow:0 10px 40px rgba(0,0,0,.08)}
.hd{background:var(--dark);color:#fff;padding:28px 34px 26px;display:flex;justify-content:space-between;gap:20px;align-items:flex-start}
.hd .lg img{max-height:54px;max-width:220px;display:block;background:#fff;border-radius:10px;padding:6px 10px}
.hd .lg b{font:700 24px/1.1 var(--fd)}.hd .lg small{display:block;opacity:.75;margin-top:4px}
.hd .nm{text-align:right}.hd .nm span{display:inline-block;background:var(--acc);color:var(--acc-ink);font:700 11px/1 var(--fb);letter-spacing:.14em;text-transform:uppercase;padding:6px 10px;border-radius:999px}
.hd .nm b{display:block;font:700 20px/1.2 var(--fd);margin-top:10px}.hd .nm small{opacity:.75;display:block}
.in{padding:26px 34px 10px}
.hi h1{font:700 28px/1.15 var(--fd);margin:0}.hi p{margin:6px 0 0;color:var(--muted)}
.meta{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:20px 0 6px}
.meta div{background:var(--soft);border-radius:12px;padding:10px 12px}.meta span{display:block;font:700 10px/1 var(--fb);letter-spacing:.12em;text-transform:uppercase;color:var(--muted);margin-bottom:6px}.meta b{font-size:14px}
h2{font:700 13px/1 var(--fb);letter-spacing:.14em;text-transform:uppercase;color:var(--muted);margin:24px 0 10px}
.it{display:grid;grid-template-columns:150px minmax(0,1fr) auto;gap:16px;border:1px solid var(--line);border-radius:16px;padding:12px;margin-bottom:10px;break-inside:avoid}
.it:not(:has(.ph)){grid-template-columns:minmax(0,1fr) auto}
.ph{border-radius:10px;overflow:hidden;background:var(--soft);aspect-ratio:4/3}.ph img{width:100%;height:100%;object-fit:cover;display:block}
.ey{font:700 10px/1 var(--fb);letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
.it h3{font:700 17px/1.2 var(--fd);margin:5px 0 3px}.dt{margin:0 0 6px;color:var(--muted);font-size:13px}
.it dl{display:grid;grid-template-columns:auto 1fr;gap:3px 12px;margin:6px 0 0;font-size:12.5px}.it dt{color:var(--muted)}.it dd{margin:0;font-weight:600}
.ip{text-align:right;white-space:nowrap;padding:4px 4px 0}.ip b{font:700 17px/1.2 var(--fd);display:block}.ip small{color:var(--muted);font-size:12px}.ip .pc{color:var(--muted);font-weight:600}
.tot{display:flex;justify-content:space-between;align-items:center;gap:16px;background:color-mix(in srgb,var(--acc) 22%,#fff);border-radius:16px;padding:16px 20px;margin:16px 0 4px;break-inside:avoid}
.tot span{font:700 12px/1.2 var(--fb);letter-spacing:.12em;text-transform:uppercase}.tot b{font:700 26px/1.1 var(--fd);display:block;text-align:right}.tot small{display:block;text-align:right;color:var(--muted)}
.nt{white-space:pre-line;background:var(--soft);border-radius:14px;padding:14px 16px;font-size:13.5px}
.cond{font-size:12px;color:var(--muted);margin:16px 0 0;line-height:1.55}
.ft{margin-top:26px;border-top:1px solid var(--line);padding:18px 34px 26px;display:grid;grid-template-columns:1fr 1fr;gap:16px;font-size:12.5px;color:var(--muted)}
.ft b{color:var(--ink)}.ft .ag{text-align:right}
@media (max-width:640px){.hd{flex-direction:column}.hd .nm{text-align:left}.meta{grid-template-columns:1fr 1fr}.it{grid-template-columns:1fr auto}.it .ph{grid-column:1/-1}.ft{grid-template-columns:1fr}.ft .ag{text-align:left}.in,.hd,.ft{padding-left:20px;padding-right:20px}}
@page{size:A4;margin:0}
@media print{body{background:#fff}.bar{display:none}.doc{box-shadow:none;width:210mm;margin:0}}
</style></head><body>
<nav class="bar"><button class="pri" type="button" onclick="print()">Descargar PDF</button>
  <?php if ($wa): ?><a href="https://wa.me/<?= $e($wa) ?>?text=<?= rawurlencode('Hola, quiero reservar la cotización ' . $r['numero'] . '.') ?>" target="_blank" rel="noopener">Reservar por WhatsApp</a><?php endif; ?></nav>
<main class="doc">
  <header class="hd"><div class="lg"><?= $logo ? '<img src="' . $e($logo) . '" alt="' . $e($b['name']) . '">' : '<b>' . $e($b['name']) . '</b>' ?><small><?= $e($b['tagline']) ?></small></div>
    <div class="nm"><span>Cotización</span><b><?= $e($r['numero']) ?></b><small><?= $e(strftime_es(date('Y-m-d', $creada))) ?></small></div></header>
  <div class="in">
    <div class="hi"><h1>Hola, <?= $e(explode(' ', trim($r['cliente']))[0] ?: $r['cliente']) ?></h1><p>Esta es la propuesta para tu viaje<?= $v['destino'] ? ' a ' . $e($v['destino']) : '' ?>. Los precios incluyen impuestos y cargos, salvo que se indique otra cosa.</p></div>
    <div class="meta">
      <div><span>Cliente</span><b><?= $e($r['cliente']) ?></b></div>
      <div><span>Fechas</span><b><?= $v['d1'] ? $e(strftime_es($v['d1'])) . ($v['d2'] ? ' – ' . $e(strftime_es($v['d2'])) : '') : 'Por definir' ?></b></div>
      <div><span>Viajeros</span><b><?= $e($v['pax'] ?: '—') ?></b></div>
      <div><span>Válida hasta</span><b><?= $e(strftime_es($vence)) ?></b></div>
    </div>
    <h2>Tu viaje</h2>
    <?= implode('', array_map($card, $base)) ?>
    <div class="tot"><span>Total</span><div><?php $t = (float) $r['total_usd']; if ($mon === 'cop' && $trm > 1000): ?><b><?= $e($cop($t)) ?></b><?php elseif ($mon === 'usd' || $trm <= 1000): ?><b><?= $e($usd($t)) ?></b><?php else: ?><b><?= $e($usd($t)) ?></b><small>≈ <?= $e($cop($t)) ?> (TRM <?= $e(number_format($trm, 2, ',', '.')) ?>)</small><?php endif; ?></div></div>
    <?php if ($opc): ?><h2>Opcionales</h2><?= implode('', array_map($card, $opc)) ?><?php endif; ?>
    <?php if (trim((string) ($d['notas'] ?? '')) !== ''): ?><h2>Observaciones</h2><div class="nt"><?= $e($d['notas']) ?></div><?php endif; ?>
    <p class="cond">Precios sujetos a disponibilidad al momento de reservar. Las tarifas en dólares se pagan en pesos colombianos con la TRM del día del pago. Cancelaciones y cambios según las condiciones de cada proveedor. Cotización válida hasta el <?= $e(strftime_es($vence)) ?>.<?= $b['rnt'] ? ' RNT ' . $e($b['rnt']) . '.' : '' ?></p>
  </div>
  <footer class="ft"><div><b><?= $e($b['legal'] ?: $b['name']) ?></b><br><?= $e(implode(' · ', array_filter([$c['email'] ?? '', implode(' · ', (array) ($c['sales'] ?? []))]))) ?>
      <?php foreach (array_slice((array) ($c['sedes'] ?? []), 0, 2) as $s): ?><br><?= $e(implode(': ', array_filter((array) $s))) ?><?php endforeach; ?></div>
    <div class="ag">Te atendió<br><b><?= $e($d['agente']['nombre'] ?? $r['agente_nombre']) ?></b><br><?= $e($d['agente']['email'] ?? '') ?></div></footer>
</main>
<?php if (!empty($_GET['imprimir'])): ?><script>addEventListener("load", () => setTimeout(() => print(), 600));</script><?php endif; ?>
</body></html>
