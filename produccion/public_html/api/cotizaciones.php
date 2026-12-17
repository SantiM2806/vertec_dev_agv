<?php
/**
 * Cotizaciones del equipo de la agencia (counter): las arma un agente o administrador desde el sitio,
 * se guardan con un enlace privado (cotizacion.php?id=<token>) para enviarlas por WhatsApp o correo o descargarlas en PDF.
 * Todo lo que pasa queda en su historial: envíos, vistas del cliente, seguimientos, cambios de estado y la venta.
 * GET  ?accion=yo                                  → { usuario } (o null sin sesión)
 * GET  ?accion=lista[&todas=1]                     → cotizaciones del agente (el administrador ve las de todo el equipo con todas=1)
 * GET  ?accion=ver&id=                             → una cotización con su contenido e historial
 * POST { accion: "guardar", id?, cotizacion, origen? } → { id, numero, enlace }
 * POST { accion: "estado", id, estado }            → cambia el estado comercial
 * POST { accion: "evento", id, tipo, texto? }      → registra un envío (whatsapp, correo, pdf), un seguimiento o una nota
 * POST { accion: "seguir", id, dias }              → próxima fecha de seguimiento (0 = sin seguimiento)
 * POST { accion: "venta", id, venta }              → registra la venta (valor, medio de pago, abono, localizadores)
 */
require __DIR__ . '/_nucleo.php';
require_once __DIR__ . '/_cotizaciones.php';
avm_tenant();
$u = avm_usuario();
$accion = (string) ($_GET['accion'] ?? '');
if ($accion === 'yo') { session_write_close(); avm_json(['usuario' => $u]); }
if (!$u) avm_fail(401, 'sesion');
session_write_close();

$pdo = avm_db();
avm_cot_tabla();
$enlace = fn(string $tok) => avm_tenant_url() . '/cotizacion.php?id=' . $tok;
$fila = function (array $r) use ($enlace) {
    $d = json_decode((string) $r['data'], true) ?: [];
    $h = (array) ($d['historial'] ?? []);
    return ['id' => $r['token'], 'numero' => $r['numero'], 'cliente' => $r['cliente'], 'celular' => $r['celular'], 'correo' => $r['correo'],
        'resumen' => $r['resumen'], 'destino' => (string) ($d['viaje']['destino'] ?? ''), 'validez' => (int) ($d['validez'] ?? 3),
        'totalUsd' => (float) $r['total_usd'], 'totalCop' => (int) $r['total_cop'], 'estado' => $r['estado'], 'origen' => $r['origen'],
        'vistas' => (int) $r['vistas'], 'vistaAt' => $r['vista_at'], 'seguir' => $r['seguir'], 'ventaCop' => (int) $r['venta_cop'], 'ventaAt' => $r['venta_at'],
        'venta' => $d['venta'] ?? null, 'ultimo' => $h ? end($h) : null, 'envios' => count(array_filter($h, fn($e) => in_array($e['tipo'] ?? '', ['whatsapp', 'correo', 'seguimiento'], true))),
        'agente' => $r['agente_nombre'], 'creada' => $r['created'], 'actualizada' => $r['updated'], 'enlace' => $enlace($r['token'])];
};

if ($accion === 'lista') {
    $todas = $u['rol'] === 'admin' && !empty($_GET['todas']);
    $st = $pdo->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ?' . ($todas ? '' : ' AND agente = ?') . ' ORDER BY id DESC LIMIT 500');
    $st->execute($todas ? [avm_tid()] : [avm_tid(), $u['id']]);
    avm_json(['cotizaciones' => array_map($fila, $st->fetchAll()), 'estados' => AVM_COT_ESTADOS, 'hoy' => date('Y-m-d')]);
}
$propia = function (string $tok) use ($u): ?array {
    $r = avm_cot_por_token($tok);
    return $r && ($u['rol'] === 'admin' || (int) $r['agente'] === $u['id']) ? $r : null;
};
if ($accion === 'ver') {
    $r = $propia((string) ($_GET['id'] ?? '')); if (!$r) avm_fail(404, 'cotizacion');
    avm_json(['cotizacion' => $fila($r) + ['data' => json_decode((string) $r['data'], true) ?: []]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
$req = json_decode((string) file_get_contents('php://input', false, null, 0, 256 * 1024), true);
if (!is_array($req)) avm_fail(400, 'json');
$txt = fn($v, int $max = 200) => mb_substr(trim(preg_replace('/[ \t]+/', ' ', str_replace("\r", '', (string) $v))), 0, $max);
$num = fn($v) => round(max(0.0, min(1e10, (float) $v)), 2);
$op = (string) ($req['accion'] ?? '');

if (in_array($op, ['estado', 'evento', 'seguir', 'venta'], true)) {
    $r = $propia((string) ($req['id'] ?? '')); if (!$r) avm_fail(404, 'cotizacion');
    if ($op === 'estado') {
        $e = (string) ($req['estado'] ?? ''); if (!isset(AVM_COT_ESTADOS[$e])) avm_fail(400, 'estado');
        $set = ['estado' => $e]; if (!in_array($e, AVM_COT_ABIERTAS, true)) $set['seguir'] = null;
        avm_cot_evento($r, 'estado', 'Estado: ' . AVM_COT_ESTADOS[$e], $u['nombre'], $set);
    } elseif ($op === 'evento') {
        $tipo = (string) ($req['tipo'] ?? '');
        $txts = ['whatsapp' => 'Enviada por WhatsApp', 'correo' => 'Enviada por correo', 'pdf' => 'PDF descargado', 'seguimiento' => 'Seguimiento por WhatsApp', 'nota' => 'Nota'];
        if (!isset($txts[$tipo])) avm_fail(400, 'tipo');
        $nota = $txt($req['texto'] ?? '', 300);
        if ($tipo === 'nota' && $nota === '') avm_fail(400, 'texto');
        $set = [];
        if (in_array($tipo, ['whatsapp', 'correo', 'seguimiento'], true) && in_array($r['estado'], AVM_COT_ABIERTAS, true)) {
            if ($r['estado'] === 'borrador') $set['estado'] = 'enviada';
            $set['seguir'] = avm_cot_seguir($tipo === 'seguimiento' ? 3 : 2); // si no responde, vuelve a la lista de seguimiento
        }
        avm_cot_evento($r, $tipo, $txts[$tipo] . ($nota !== '' ? ': ' . $nota : ''), $u['nombre'], $set);
    } elseif ($op === 'seguir') {
        $dias = max(0, min(60, (int) ($req['dias'] ?? 1)));
        avm_cot_evento($r, 'seguir', $dias ? 'Seguimiento para el ' . avm_cot_seguir($dias) : 'Sin seguimiento', $u['nombre'], ['seguir' => $dias ? avm_cot_seguir($dias) : null]);
    } else {
        $v = (array) ($req['venta'] ?? []);
        $valor = (int) round($num($v['valorCop'] ?? 0));
        if ($valor < 1000) avm_json(['error' => 'datos', 'faltan' => ['el valor vendido en pesos']], 400);
        $venta = ['valorCop' => $valor, 'abonoCop' => (int) round($num($v['abonoCop'] ?? 0)), 'medio' => $txt($v['medio'] ?? '', 40),
            'fecha' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['fecha'] ?? '')) ? $v['fecha'] : date('Y-m-d'),
            'localizadores' => $txt($v['localizadores'] ?? '', 300), 'notas' => $txt($v['notas'] ?? '', 500), 'por' => $u['nombre'], 'registrada' => date('c')];
        $d = json_decode((string) $r['data'], true) ?: []; $d['venta'] = $venta; $r['data'] = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        avm_cot_evento($r, 'venta', 'Venta registrada por $' . number_format($valor, 0, ',', '.') . ' COP' . ($venta['medio'] ? ' · ' . $venta['medio'] : '') . ($venta['abonoCop'] ? ' · abono $' . number_format($venta['abonoCop'], 0, ',', '.') : ''),
            $u['nombre'], ['estado' => 'reservada', 'seguir' => null, 'venta_cop' => $valor, 'venta_at' => $venta['fecha'] . ' ' . date('H:i:s')]);
    }
    avm_json(['ok' => true, 'cotizacion' => $fila(avm_cot_por_token($r['token']))]);
}
if ($op !== 'guardar') avm_fail(400, 'accion');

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
if (!$items) avm_json(['error' => 'datos', 'faltan' => ['al menos un servicio']], 400);
try { avm_update_trm(); } catch (Throwable $e) {}
$trm = (float) ((avm_get('site/content') ?? [])['txt']['trm'] ?? 0);
$v = (array) ($c['viaje'] ?? []);
$data = ['cliente' => $cliente, 'items' => $items, 'notas' => mb_substr(trim(str_replace("\r", '', (string) ($c['notas'] ?? ''))), 0, 3000),
    'validez' => max(1, min(30, (int) ($c['validez'] ?? 3))), 'moneda' => in_array($c['moneda'] ?? '', ['ambas', 'cop', 'usd'], true) ? $c['moneda'] : 'ambas',
    'viaje' => ['destino' => $txt($v['destino'] ?? '', 80), 'd1' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['d1'] ?? '')) ? $v['d1'] : '',
        'd2' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['d2'] ?? '')) ? $v['d2'] : '', 'pax' => $txt($v['pax'] ?? '', 80)],
    'trm' => $trm, 'agente' => ['nombre' => $u['nombre'], 'email' => $u['email'], 'celular' => $u['celular']]];
$totalUsd = round($totalUsd, 2);
$totalCop = $trm > 1000 ? (int) (round($totalUsd * $trm / 1000) * 1000) : 0;
$resumen = mb_substr(implode(' + ', array_map(fn($i) => $i['titulo'], array_slice($items, 0, 3))) . (count($items) > 3 ? ' y más' : ''), 0, 250);

$tok = (string) ($req['id'] ?? '');
if ($tok !== '' && ($r = $propia($tok))) {
    $old = json_decode((string) $r['data'], true) ?: [];
    foreach (['historial', 'venta'] as $k) if (isset($old[$k])) $data[$k] = $old[$k]; // se conservan al editar
    $pdo->prepare('UPDATE avm_cotizaciones SET cliente = ?, celular = ?, correo = ?, resumen = ?, total_usd = ?, total_cop = ?, data = ? WHERE id = ?')
        ->execute([$cliente['nombre'], $cliente['celular'], $cliente['correo'], $resumen, $totalUsd, $totalCop, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $r['id']]);
    avm_cot_evento(avm_cot_por_token($tok), 'editada', 'Cotización editada · total USD ' . number_format($totalUsd, 0, ',', '.'), $u['nombre']);
    $numero = $r['numero'];
} else {
    $tok = bin2hex(random_bytes(16));
    $numero = 'COT-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    $origen = ($req['origen'] ?? '') === 'manual' ? 'manual' : 'counter';
    $data['historial'] = [['t' => date('c'), 'tipo' => 'creada', 'texto' => ($origen === 'manual' ? 'Cotización manual creada' : 'Cotización creada desde el buscador') . ' · total USD ' . number_format($totalUsd, 0, ',', '.'), 'quien' => $u['nombre']]];
    $pdo->prepare('INSERT INTO avm_cotizaciones (tenant, numero, token, agente, agente_nombre, cliente, celular, correo, resumen, total_usd, total_cop, estado, origen, seguir, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([avm_tid(), $numero, $tok, $u['id'], $u['nombre'], $cliente['nombre'], $cliente['celular'], $cliente['correo'], $resumen, $totalUsd, $totalCop, 'borrador', $origen,
            avm_cot_seguir(1), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}
avm_json(['ok' => true, 'id' => $tok, 'numero' => $numero, 'enlace' => $enlace($tok), 'totalUsd' => $totalUsd, 'totalCop' => $totalCop]);
