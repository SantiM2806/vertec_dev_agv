<?php
/**
 * Cotizaciones del equipo de la agencia (counter): las arma un agente o administrador desde el sitio,
 * se guardan con un enlace privado (cotizacion.php?id=<token>) para enviarlas por WhatsApp o correo o descargarlas en PDF.
 * GET  ?accion=yo                         → { usuario } (o null sin sesión)
 * GET  ?accion=lista[&todas=1]            → cotizaciones del agente (el administrador ve las de todo el equipo con todas=1)
 * POST { accion: "guardar", id?, cotizacion } → { id, numero, enlace }
 * POST { accion: "estado", id, estado }   → cambia el estado comercial
 */
require __DIR__ . '/_nucleo.php';
avm_tenant();
$u = avm_usuario();
$accion = (string) ($_GET['accion'] ?? '');
if ($accion === 'yo') { session_write_close(); avm_json(['usuario' => $u]); }
if (!$u) avm_fail(401, 'sesion');
session_write_close();

const AVM_COT_ESTADOS = ['borrador' => 'Borrador', 'enviada' => 'Enviada', 'aceptada' => 'Aceptada', 'reservada' => 'Reservada', 'perdida' => 'Perdida'];
$pdo = avm_db();
$pdo->exec("CREATE TABLE IF NOT EXISTS avm_cotizaciones (
    id INT AUTO_INCREMENT PRIMARY KEY, tenant INT NOT NULL, numero VARCHAR(24) NOT NULL, token CHAR(32) NOT NULL UNIQUE, agente INT NOT NULL DEFAULT 0,
    agente_nombre VARCHAR(120) NOT NULL DEFAULT '', cliente VARCHAR(160) NOT NULL DEFAULT '', celular VARCHAR(30) NOT NULL DEFAULT '', correo VARCHAR(190) NOT NULL DEFAULT '',
    resumen VARCHAR(255) NOT NULL DEFAULT '', total_usd DECIMAL(12,2) NOT NULL DEFAULT 0, total_cop BIGINT NOT NULL DEFAULT 0, estado VARCHAR(20) NOT NULL DEFAULT 'enviada',
    data LONGTEXT NULL, created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY tn (tenant, numero), KEY ta (tenant, agente)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$enlace = fn(string $tok) => avm_tenant_url() . '/cotizacion.php?id=' . $tok;
$fila = fn(array $r) => ['id' => $r['token'], 'numero' => $r['numero'], 'cliente' => $r['cliente'], 'celular' => $r['celular'], 'correo' => $r['correo'],
    'resumen' => $r['resumen'], 'totalUsd' => (float) $r['total_usd'], 'totalCop' => (int) $r['total_cop'], 'estado' => $r['estado'],
    'agente' => $r['agente_nombre'], 'creada' => $r['created'], 'actualizada' => $r['updated'], 'enlace' => $enlace($r['token'])];

if ($accion === 'lista') {
    $todas = $u['rol'] === 'admin' && !empty($_GET['todas']);
    $st = $pdo->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ?' . ($todas ? '' : ' AND agente = ?') . ' ORDER BY id DESC LIMIT 300');
    $st->execute($todas ? [avm_tid()] : [avm_tid(), $u['id']]);
    avm_json(['cotizaciones' => array_map($fila, $st->fetchAll()), 'estados' => AVM_COT_ESTADOS]);
}
if ($accion === 'ver') {
    $st = $pdo->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ? AND token = ?'); $st->execute([avm_tid(), (string) ($_GET['id'] ?? '')]);
    $r = $st->fetch(); if (!$r || ($u['rol'] !== 'admin' && (int) $r['agente'] !== $u['id'])) avm_fail(404, 'cotizacion');
    avm_json(['cotizacion' => $fila($r) + ['data' => json_decode((string) $r['data'], true) ?: []]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
$req = json_decode((string) file_get_contents('php://input', false, null, 0, 256 * 1024), true);
if (!is_array($req)) avm_fail(400, 'json');
$txt = fn($v, int $max = 200) => mb_substr(trim(preg_replace('/[ \t]+/', ' ', str_replace("\r", '', (string) $v))), 0, $max);
$num = fn($v) => round(max(0.0, min(1e7, (float) $v)), 2);
$propia = function (string $tok) use ($pdo, $u): ?array {
    $st = $pdo->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ? AND token = ?'); $st->execute([avm_tid(), $tok]);
    $r = $st->fetch();
    return $r && ($u['rol'] === 'admin' || (int) $r['agente'] === $u['id']) ? $r : null;
};

if (($req['accion'] ?? '') === 'estado') {
    $r = $propia((string) ($req['id'] ?? '')); if (!$r) avm_fail(404, 'cotizacion');
    $e = (string) ($req['estado'] ?? ''); if (!isset(AVM_COT_ESTADOS[$e])) avm_fail(400, 'estado');
    $pdo->prepare('UPDATE avm_cotizaciones SET estado = ? WHERE id = ?')->execute([$e, $r['id']]);
    avm_json(['ok' => true]);
}
if (($req['accion'] ?? '') !== 'guardar') avm_fail(400, 'accion');

// Contenido de la cotización (lo arma el agente: se guarda tal cual, limpio)
$c = (array) ($req['cotizacion'] ?? []);
$cli = (array) ($c['cliente'] ?? []);
$cliente = ['nombre' => $txt($cli['nombre'] ?? '', 120), 'celular' => preg_replace('/[^\d+]/', '', (string) ($cli['celular'] ?? '')), 'correo' => strtolower($txt($cli['correo'] ?? '', 160))];
if ($cliente['nombre'] === '') avm_json(['error' => 'datos', 'faltan' => ['el nombre del cliente']], 400);
if ($cliente['correo'] !== '' && !filter_var($cliente['correo'], FILTER_VALIDATE_EMAIL)) avm_json(['error' => 'datos', 'faltan' => ['un correo válido']], 400);
$tipos = ['hotel', 'vuelo', 'actividad', 'traslado', 'asistencia', 'adicional', 'manual'];
$items = []; $totalUsd = 0.0;
foreach (array_slice((array) ($c['items'] ?? []), 0, 30) as $it) {
    $it = (array) $it; $tit = $txt($it['titulo'] ?? '', 160); if ($tit === '') continue;
    $filas = [];
    foreach (array_slice((array) ($it['filas'] ?? []), 0, 10) as $f) { $f = array_values((array) $f); $k = $txt($f[0] ?? '', 40); $v = $txt($f[1] ?? '', 240); if ($k !== '' && $v !== '') $filas[] = [$k, $v]; }
    $foto = (string) ($it['foto'] ?? ''); if (!preg_match('#^https://[^\s"<>]{8,600}$#', $foto)) $foto = '';
    $tot = $num($it['total'] ?? 0);
    $items[] = ['tipo' => in_array($it['tipo'] ?? '', $tipos, true) ? $it['tipo'] : 'adicional', 'titulo' => $tit, 'detalle' => $txt($it['detalle'] ?? '', 300),
        'filas' => $filas, 'foto' => $foto, 'total' => $tot, 'opcional' => !empty($it['opcional'])];
    if (empty($it['opcional'])) $totalUsd += $tot; // los opcionales se muestran aparte y no suman al total
}
if (!$items) avm_json(['error' => 'datos', 'faltan' => ['al menos un producto']], 400);
try { avm_update_trm(); } catch (Throwable $e) {}
$trm = (float) ((avm_get('site/content') ?? [])['txt']['trm'] ?? 0);
$v = (array) ($c['viaje'] ?? []);
$data = ['cliente' => $cliente, 'items' => $items, 'notas' => mb_substr(trim(str_replace("\r", '', (string) ($c['notas'] ?? ''))), 0, 3000),
    'validez' => max(1, min(30, (int) ($c['validez'] ?? 3))), 'moneda' => in_array($c['moneda'] ?? '', ['ambas', 'cop', 'usd'], true) ? $c['moneda'] : 'ambas',
    'viaje' => ['destino' => $txt($v['destino'] ?? '', 80), 'd1' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['d1'] ?? '')) ? $v['d1'] : '',
        'd2' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['d2'] ?? '')) ? $v['d2'] : '', 'pax' => $txt($v['pax'] ?? '', 80)],
    'trm' => $trm, 'agente' => ['nombre' => $u['nombre'], 'email' => $u['email']]];
$totalUsd = round($totalUsd, 2);
$totalCop = $trm > 1000 ? (int) (round($totalUsd * $trm / 1000) * 1000) : 0;
$resumen = mb_substr(implode(' + ', array_map(fn($i) => $i['titulo'], array_slice($items, 0, 3))) . (count($items) > 3 ? ' y más' : ''), 0, 250);
$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$tok = (string) ($req['id'] ?? '');
if ($tok !== '' && ($r = $propia($tok))) {
    $pdo->prepare('UPDATE avm_cotizaciones SET cliente = ?, celular = ?, correo = ?, resumen = ?, total_usd = ?, total_cop = ?, data = ? WHERE id = ?')
        ->execute([$cliente['nombre'], $cliente['celular'], $cliente['correo'], $resumen, $totalUsd, $totalCop, $json, $r['id']]);
    $numero = $r['numero'];
} else {
    $tok = bin2hex(random_bytes(16));
    $numero = 'COT-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    $pdo->prepare('INSERT INTO avm_cotizaciones (tenant, numero, token, agente, agente_nombre, cliente, celular, correo, resumen, total_usd, total_cop, estado, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([avm_tid(), $numero, $tok, $u['id'], $u['nombre'], $cliente['nombre'], $cliente['celular'], $cliente['correo'], $resumen, $totalUsd, $totalCop, 'enviada', $json]);
}
avm_json(['ok' => true, 'id' => $tok, 'numero' => $numero, 'enlace' => $enlace($tok), 'totalUsd' => $totalUsd, 'totalCop' => $totalCop]);
