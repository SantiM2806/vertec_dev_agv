<?php
/**
 * Reservas en línea con pago (ver _reservas.php).
 * GET  ?accion=config                       → { activo, pruebas, motivo } (¿el sitio puede reservar y cobrar?)
 * POST { accion: "iniciar", ... }           → prebook, total en COP y sesión de pago de ePayco
 * GET  ?accion=estado&id=<token>[&ref_payco] → estado de la reserva (si vuelve del pago, consulta la transacción)
 * GET|POST ?accion=confirmar&id=<token>     → URL de confirmación de ePayco (firma obligatoria)
 * GET  ?accion=lista                        → reservas de la agencia (administradores)
 */
require __DIR__ . '/_nucleo.php';
require_once __DIR__ . '/_reservas.php';
avm_tenant();
$accion = (string) ($_GET['accion'] ?? '');
$txt = fn($v, int $max = 120) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $v)), 0, $max);

/* ---------- Configuración pública ---------- */
if ($accion === 'config') { session_write_close(); avm_json(avm_res_config()); }

/* ---------- Confirmación de ePayco (servidor a servidor) ---------- */
if ($accion === 'confirmar') {
    session_write_close();
    $x = array_merge($_GET, $_POST);
    $r = avm_res_por_token((string) ($_GET['id'] ?? $x['x_extra1'] ?? ''));
    if (!$r) { http_response_code(404); exit('reserva'); }
    if (!avm_res_firma_ok($x)) { http_response_code(400); exit('firma'); }
    if (!str_starts_with((string) ($x['x_id_invoice'] ?? $r['numero']), $r['numero'])) { http_response_code(400); exit('factura'); }
    avm_res_procesar($r, $x, 'confirmacion');
    exit('ok');
}

/* ---------- Estado (página de resultado) ---------- */
if ($accion === 'estado') {
    session_write_close();
    $r = avm_res_por_token((string) ($_GET['id'] ?? ''));
    if (!$r) avm_fail(404, 'reserva');
    $ref = (string) ($_GET['ref_payco'] ?? $r['ref_payco']);
    // Si la confirmación no ha llegado, se consulta la transacción en ePayco (y se valida su firma)
    $saldoEnCurso = ($r['data']['cobro']['tipo'] ?? '') === 'saldo' && !in_array($ref, array_column((array) ($r['data']['pagos'] ?? []), 'ref'), true);
    if ($ref !== '' && (in_array($r['estado'], ['pendiente_pago', 'pago_pendiente'], true) || $saldoEnCurso)) {
        $x = avm_res_epayco_consultar($ref);
        if ($x && avm_res_firma_ok($x) && str_starts_with((string) ($x['x_id_invoice'] ?? ''), $r['numero'])) $r = avm_res_procesar($r, $x, 'consulta');
    }
    avm_json(avm_res_publica($r));
}

/* ---------- Lista para el backoffice ---------- */
if ($accion === 'lista') {
    if (!avm_is_admin()) avm_fail(401, 'sesion');
    session_write_close();
    avm_res_tabla();
    $st = avm_db()->prepare('SELECT * FROM avm_reservas WHERE tenant = ? ORDER BY id DESC LIMIT 200'); $st->execute([avm_tid()]);
    $out = [];
    foreach ($st as $r) {
        $r['data'] = json_decode((string) $r['data'], true) ?: [];
        $p = avm_res_publica($r);
        $d = $r['data'];
        $p['titular'] = $d['titular'] ?? []; $p['huespedes'] = $d['huespedes'] ?? []; $p['pasajeros'] = $d['pasajeros'] ?? [];
        $p['pago'] = $d['pago'] ?? null; $p['log'] = $d['log'] ?? [];
        $p['pagos'] = array_values((array) ($d['pagos'] ?? [])); $p['recordatorios'] = array_values((array) ($d['recordatorios'] ?? [])); $p['hotelCancelada'] = $d['hotel']['cancelada'] ?? null;
        $p['cobros'] = array_map(fn($c) => ['tipo' => $c['tipo'] ?? '', 'monto' => (int) ($c['monto'] ?? 0), 'cobrado' => (int) ($c['cobrado'] ?? ($c['monto'] ?? 0)), 'factura' => $c['factura'] ?? ''], array_values((array) ($d['cobros'] ?? [])));
        $p['neto'] = round((float) ($d['hotel']['neto'] ?? 0) + (float) ($d['vuelo']['neto'] ?? 0), 2);
        $p['id'] = $r['token'];
        $p['hotelId'] = $d['hotel']['booking']['id'] ?? ''; $p['vueloId'] = $d['vuelo']['booking']['id'] ?? '';
        $p['hotelError'] = $d['hotel']['error'] ?? ''; $p['vueloError'] = $d['vuelo']['error'] ?? '';
        $out[] = $p;
    }
    avm_json(['reservas' => $out, 'estados' => AVM_RES_ESTADOS, 'config' => avm_res_config()]);
}

/* ---------- Iniciar: prebook + total + sesión de pago ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
session_write_close();
$req = json_decode((string) file_get_contents('php://input', false, null, 0, 64 * 1024), true);
// Reintentar lo que no quedó reservado (administradores; no vuelve a cobrar)
if (is_array($req) && ($req['accion'] ?? '') === 'reintentar') {
    if (!avm_is_admin()) avm_fail(401, 'sesion');
    $r = avm_res_por_token((string) ($req['id'] ?? ''));
    if (!$r) avm_fail(404, 'reserva');
    if ($r['estado'] !== 'error_reserva') avm_json(['ok' => false, 'error' => 'estado', 'estado' => $r['estado']], 409);
    $r = avm_res_reintentar($r, 'backoffice');
    avm_json(['ok' => $r['estado'] === 'confirmada', 'estado' => $r['estado'], 'reserva' => avm_res_publica($r)]);
}
// Backoffice: cancelar la reserva del hotel en LiteAPI (el vuelo emitido no se cancela aquí: se gestiona con la aerolínea)
if (is_array($req) && ($req['accion'] ?? '') === 'cancelar') {
    if (!avm_is_admin()) avm_fail(401, 'sesion');
    $r = avm_res_por_token((string) ($req['id'] ?? ''));
    if (!$r) avm_fail(404, 'reserva');
    if (!in_array($r['estado'], ['confirmada', 'revisar', 'error_reserva'], true) || empty($r['data']['hotel']['booking']['id'])) avm_json(['ok' => false, 'error' => 'estado', 'estado' => $r['estado']], 409);
    $ok = avm_res_cancelar_hotel($r);
    if ($ok) {
        $nuevo = !empty($r['data']['vuelo']['booking']) ? 'revisar' : 'cancelada';
        avm_res_log($r, 'Reserva cancelada desde el backoffice' . ($nuevo === 'revisar' ? '. El vuelo sigue emitido.' : '.'));
        $r['estado'] = $nuevo;
    }
    avm_res_guardar($r, $ok ? $r['estado'] : null);
    avm_json(['ok' => $ok, 'estado' => $r['estado'], 'cancelacion' => $r['data']['hotel']['cancelada'] ?? null, 'log' => end($r['data']['log'])[1] ?? '']);
}
// Pago simulado (solo agencias demo con LiteAPI sandbox): aprueba o rechaza el cobro en curso sin ePayco
if (is_array($req) && ($req['accion'] ?? '') === 'simular') {
    if (!avm_res_simulado()) avm_fail(403, 'simulado');
    $r = avm_res_por_token((string) ($req['id'] ?? ''));
    if (!$r || empty($r['data']['cobro'])) avm_fail(404, 'reserva');
    $ok = ($req['resultado'] ?? 'aceptada') === 'aceptada';
    $x = ['x_ref_payco' => 'SIM-' . strtoupper(bin2hex(random_bytes(4))), 'x_transaction_id' => 'SIM' . time(), 'x_amount' => (string) $r['data']['cobro']['cobrado'], 'x_currency_code' => 'COP',
        'x_cod_response' => $ok ? 1 : 2, 'x_response' => $ok ? 'Aceptada' : 'Rechazada', 'x_franchise' => 'Pago de prueba', 'x_approval_code' => $ok ? 'SIM' : '',
        'x_response_reason_text' => $ok ? 'Aprobada (simulada)' : 'Pago de prueba rechazado', 'x_test_request' => 'TRUE', 'x_id_invoice' => $r['data']['cobro']['factura'] ?? $r['numero']];
    $r = avm_res_procesar($r, $x, 'simulado');
    avm_json(['ok' => true, 'estado' => $r['estado'], 'reserva' => avm_res_publica($r)]);
}
// Nueva sesión de pago: total o abono (antes de pagar) o el saldo (reserva confirmada)
if (is_array($req) && ($req['accion'] ?? '') === 'cobro') {
    $r = avm_res_por_token((string) ($req['id'] ?? ''));
    if (!$r) avm_fail(404, 'reserva');
    $tipo = (string) ($req['tipo'] ?? 'total'); $plan = (array) ($r['data']['plan'] ?? []); $tot = (int) $r['total_cop'];
    if ($tipo === 'saldo') {
        $monto = avm_res_saldo($r);
        if (!in_array($r['estado'], ['confirmada', 'error_reserva', 'revisar'], true) || $monto <= 0) avm_json(['ok' => false, 'error' => 'sin_saldo'], 409);
    } else {
        if (!in_array($r['estado'], ['pendiente_pago', 'rechazada', 'vencida'], true)) avm_json(['ok' => false, 'error' => 'estado'], 409);
        $monto = $tot;
        if ($tipo === 'abono') {
            if (empty($plan['parcial'])) avm_json(['ok' => false, 'error' => 'sin_abono'], 409);
            $monto = (int) ceil(max((int) $plan['minimo'], min($tot, (int) ($req['monto'] ?? 0))) / 100) * 100;
            if ($monto >= $tot) $tipo = 'total';
        } else $tipo = 'total';
    }
    $ses = avm_res_cobrar($r, $tipo, $monto, avm_tenant_url());
    if (!$ses['ok']) avm_json(['ok' => false, 'error' => 'pasarela', 'detalle' => $ses['error']], 502);
    avm_json(['ok' => true, 'sessionId' => $ses['sessionId'], 'pruebas' => $ses['pruebas'], 'simulado' => !empty($ses['simulado']), 'tipo' => $tipo, 'monto' => $monto, 'cobroCop' => (int) $r['data']['cobro']['cobrado']]);
}
// Refrescar las tarifas (botón "Actualizar precio" del contador): nueva consulta del mismo hotel y vuelo, sin reservar
if (is_array($req) && ($req['accion'] ?? '') === 'refrescar') {
    $out = ['ok' => true];
    if (!empty($req['hotel']['ref'])) $out['hotel'] = avm_res_refrescar_hotel((array) $req['hotel']['ref']);
    if (!empty($req['vuelo']['ref'])) $out['vuelo'] = avm_res_refrescar_vuelo((array) $req['vuelo']['ref']);
    avm_json($out);
}
if (!is_array($req) || ($req['accion'] ?? '') !== 'iniciar') avm_fail(400, 'accion');
$cfg = avm_res_config();
if (empty($cfg['activo'])) avm_json(['error' => 'no_disponible', 'motivo' => $cfg['motivo'] ?? ''], 409);

// Límite: 12 intentos por visitante cada 15 minutos
$pdo = avm_db();
$pdo->exec('CREATE TABLE IF NOT EXISTS avm_rate (k VARCHAR(80) NOT NULL, t INT NOT NULL, KEY kt (k, t)) ENGINE=InnoDB');
$rk = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|reserva|' . avm_tid()), 0, 40);
$pdo->prepare('DELETE FROM avm_rate WHERE t < ?')->execute([time() - 900]);
$n = $pdo->prepare('SELECT COUNT(*) FROM avm_rate WHERE k = ? AND t > ?'); $n->execute([$rk, time() - 900]);
if ((int) $n->fetchColumn() >= 12) avm_json(['error' => 'limite'], 429);
$pdo->prepare('INSERT INTO avm_rate (k, t) VALUES (?, ?)')->execute([$rk, time()]);

// Titular (también es quien paga y factura)
$t = (array) ($req['titular'] ?? []);
$titular = ['nombre' => $txt($t['nombre'] ?? '', 60), 'apellido' => $txt($t['apellido'] ?? '', 60), 'tipoDoc' => in_array($t['tipoDoc'] ?? '', ['CC', 'CE', 'NIT', 'PP', 'TI', 'DNI'], true) ? $t['tipoDoc'] : 'CC',
    'doc' => preg_replace('/[^0-9A-Za-z-]/', '', (string) ($t['doc'] ?? '')), 'correo' => strtolower($txt($t['correo'] ?? '', 120)),
    'celular' => preg_replace('/\D/', '', (string) ($t['celular'] ?? '')), 'direccion' => $txt($t['direccion'] ?? '', 120), 'ciudad' => $txt($t['ciudad'] ?? '', 60),
    'pais' => preg_match('/^[A-Z]{2}$/', (string) ($t['pais'] ?? '')) ? $t['pais'] : 'CO'];
// Contacto del viaje: el pasajero 1 (correo y celular con prefijo); si no viene, el de facturación
$c = (array) ($req['contacto'] ?? []);
$contactoViaje = ['nombre' => $txt($c['nombre'] ?? '', 60) ?: $titular['nombre'], 'apellido' => $txt($c['apellido'] ?? '', 60) ?: $titular['apellido'],
    'correo' => filter_var(strtolower(trim((string) ($c['correo'] ?? ''))), FILTER_VALIDATE_EMAIL) ?: $titular['correo'],
    'prefijo' => preg_match('/^\d{1,4}$/', (string) ($c['prefijo'] ?? '')) ? (string) $c['prefijo'] : '57',
    'celular' => preg_replace('/\D/', '', (string) ($c['celular'] ?? '')) ?: $titular['celular']];
// Pasajeros (para el voucher y el vuelo)
$pasajeros = [];
foreach (array_slice((array) ($req['pasajeros'] ?? []), 0, 12) as $p) {
    $p = (array) $p; $td = strtoupper((string) ($p['tipoDoc'] ?? ''));
    $pasajeros[] = ['tipo' => ($p['tipo'] ?? '') === 'nino' ? 'nino' : 'adulto', 'nombre' => $txt($p['nombre'] ?? '', 60), 'apellido' => $txt($p['apellido'] ?? '', 60),
        'nacimiento' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['nacimiento'] ?? '')) ? $p['nacimiento'] : '', 'genero' => in_array($p['genero'] ?? '', ['M', 'F'], true) ? $p['genero'] : '',
        'nacionalidad' => preg_match('/^[A-Z]{2}$/', (string) ($p['nacionalidad'] ?? '')) ? $p['nacionalidad'] : 'CO',
        'tipoDoc' => in_array($td, ['CC', 'CE', 'TI', 'RC', 'PP'], true) ? $td : ($td === 'PASSPORT' ? 'PP' : 'CC'),
        'doc' => preg_replace('/[^0-9A-Za-z]/', '', (string) ($p['doc'] ?? '')), 'venceDoc' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['venceDoc'] ?? '')) ? $p['venceDoc'] : ''];
}
$faltan = [];
if ($titular['nombre'] === '' || $titular['apellido'] === '') $faltan[] = 'nombre y apellido';
if (strlen($titular['doc']) < 5) $faltan[] = 'documento';
if (!filter_var($titular['correo'], FILTER_VALIDATE_EMAIL)) $faltan[] = 'correo';
if (strlen($titular['celular']) < 7) $faltan[] = 'celular';
if (empty($req['acepta'])) $faltan[] = 'aceptar las condiciones';
if ($faltan) avm_json(['error' => 'datos', 'faltan' => $faltan], 400);

$viaje = (array) ($req['viaje'] ?? []);
$dest = $txt($viaje['destino'] ?? '', 80); $d1 = (string) ($viaje['d1'] ?? ''); $pax = max(1, min(20, (int) ($viaje['pax'] ?? 2)));
$data = ['titular' => $titular, 'contacto' => $contactoViaje, 'huespedes' => [], 'pasajeros' => $pasajeros, 'extras' => [], 'viaje' => ['destino' => $dest, 'd1' => $d1, 'd2' => (string) ($viaje['d2'] ?? ''), 'pax' => $pax],
    'pruebas' => avm_res_epayco()['pruebas'], 'sandbox' => avm_res_lite_sandbox(), 'log' => []];
$avisos = []; $totalUsd = 0.0;

// Hotel
$h = (array) ($req['hotel'] ?? []);
if (!empty($h['offerId'])) {
    $rooms = max(1, min(8, (int) ($h['rooms'] ?? 1)));
    foreach (array_slice((array) ($req['huespedes'] ?? []), 0, $rooms) as $g) {
        $g = (array) $g; $nom = $txt($g['nombre'] ?? '', 60); $ape = $txt($g['apellido'] ?? '', 60);
        $data['huespedes'][] = ['nombre' => $nom ?: $titular['nombre'], 'apellido' => $ape ?: $titular['apellido']];
    }
    while (count($data['huespedes']) < $rooms) $data['huespedes'][] = ['nombre' => $titular['nombre'], 'apellido' => $titular['apellido']];
    $hRef = (array) ($h['ref'] ?? []); $edad = (int) ($req['edad'] ?? 0);
    if ($hRef && $edad > 300) { $rf = avm_res_refrescar_hotel($hRef); if ($rf['ok']) $h['offerId'] = $rf['offerId']; }
    $pb = avm_res_prebook_hotel((string) $h['offerId']);
    if (!$pb['ok'] && $hRef) { $rf = avm_res_refrescar_hotel($hRef); if ($rf['ok'] && $rf['offerId'] !== $h['offerId']) { $h['offerId'] = $rf['offerId']; $pb = avm_res_prebook_hotel($rf['offerId']); } }
    if (!$pb['ok']) {
        $code = (string) ($pb['error']['code'] ?? '');
        avm_json(['error' => in_array($code, ['2001', '4040', '4012'], true) || (int) ($pb['status'] ?? 0) === 408 ? 'hotel_agotado' : 'hotel', 'detalle' => avm_res_err_txt($pb)], 409);
    }
    $antes = (float) ($h['total'] ?? 0);
    if ($antes > 0 && abs($pb['total'] - $antes) > max(1, $antes * 0.01)) $avisos[] = ['tipo' => 'precio', 'que' => 'hotel', 'antes' => $antes, 'ahora' => $pb['total']];
    $data['hotel'] = ['titulo' => $txt($h['titulo'] ?? 'Hotel', 120), 'detalle' => $txt($h['detalle'] ?? '', 200), 'offerId' => (string) $h['offerId'], 'prebookId' => $pb['prebookId'],
        'total' => $pb['total'], 'neto' => $pb['neto'], 'liq' => $pb['liq'], 'habitacion' => $pb['habitacion'], 'regimen' => $pb['regimen'], 'reembolsable' => $pb['reembolsable'],
        'cancelacion' => $pb['cancelacion'], 'checkin' => $pb['checkin'], 'checkout' => $pb['checkout'], 'hotelId' => $pb['hotelId'],
        'foto' => preg_match('#^https://#', (string) ($h['foto'] ?? '')) ? substr((string) $h['foto'], 0, 400) : '', 'estrellas' => max(0, min(5, (int) ($h['estrellas'] ?? 0)))];
    $totalUsd += $pb['total'];
}

// Vuelo
$v = (array) ($req['vuelo'] ?? []);
if (!empty($v['offerId'])) {
    $pas = array_slice($pasajeros, 0, 9);
    foreach ($pas as $x) if ($x['nombre'] === '' || $x['apellido'] === '' || $x['nacimiento'] === '' || $x['genero'] === '') avm_json(['error' => 'datos', 'faltan' => ['los datos de cada pasajero del vuelo']], 400);
    foreach ($pas as $x) if ($x['tipoDoc'] === 'PP' && $x['venceDoc'] === '') avm_json(['error' => 'datos', 'faltan' => ['el vencimiento del pasaporte']], 400);
    if (!$pas) avm_json(['error' => 'datos', 'faltan' => ['los pasajeros del vuelo']], 400);
    $lp = array_map(fn($p) => array_filter(['passengerType' => $p['tipo'] === 'nino' ? 1 : 0, 'firstName' => $p['nombre'], 'lastName' => $p['apellido'], 'birthday' => $p['nacimiento'],
        'gender' => $p['genero'], 'nationality' => $p['nacionalidad']]
        // LiteAPI pide el documento completo (tipo, número, país y vencimiento) o nada: sin vencimiento (cédula) no se envía
        + ($p['doc'] !== '' && $p['venceDoc'] !== '' ? ['documentType' => $p['tipoDoc'] === 'PP' ? 'passport' : 'id', 'documentNumber' => $p['doc'], 'documentIssueCountry' => $p['nacionalidad'], 'documentExpiry' => $p['venceDoc']] : []),
        fn($z) => $z !== ''), $pas);
    $contacto = ['firstName' => $contactoViaje['nombre'], 'lastName' => $contactoViaje['apellido'], 'email' => $contactoViaje['correo'], 'phoneCountryCode' => $contactoViaje['prefijo'], 'phoneNumber' => $contactoViaje['celular']];
    $vRef = (array) ($v['ref'] ?? []); $edad = (int) ($req['edad'] ?? 0);
    if ($vRef && $edad > 300) { $rf = avm_res_refrescar_vuelo($vRef); if ($rf['ok']) $v['offerId'] = $rf['offerId']; }
    $pv = avm_res_prebook_vuelo((string) $v['offerId'], $contacto, $lp);
    if (!$pv['ok'] && $vRef) { $rf = avm_res_refrescar_vuelo($vRef); if ($rf['ok'] && $rf['offerId'] !== $v['offerId']) { $v['offerId'] = $rf['offerId']; $pv = avm_res_prebook_vuelo($rf['offerId'], $contacto, $lp); } }
    if (!$pv['ok']) avm_json(['error' => 'vuelo', 'detalle' => avm_res_err_txt($pv)], 409);
    $antes = (float) ($v['total'] ?? 0);
    if ($antes > 0 && abs($pv['total'] - $antes) > max(1, $antes * 0.01)) $avisos[] = ['tipo' => 'precio', 'que' => 'vuelo', 'antes' => $antes, 'ahora' => $pv['total']];
    $legs = [];
    foreach (['ida', 'reg'] as $k) if (!empty($v['legs'][$k]) && is_array($v['legs'][$k])) { $l = $v['legs'][$k];
        $legs[$k] = ['from' => $txt($l['from'] ?? '', 8), 'to' => $txt($l['to'] ?? '', 8), 'dep' => $txt($l['dep'] ?? '', 25), 'arr' => $txt($l['arr'] ?? '', 25), 'num' => $txt($l['num'] ?? '', 60),
            'logo' => preg_match('#^https://#', (string) ($l['logo'] ?? '')) ? substr((string) $l['logo'], 0, 300) : '']; }
    $data['vuelo'] = ['titulo' => $txt($v['titulo'] ?? 'Vuelo', 120), 'detalle' => $txt($v['detalle'] ?? '', 240), 'offerId' => (string) $v['offerId'], 'prebookId' => $pv['prebookId'], 'legs' => $legs, 'aerolinea' => $txt($v['airline'] ?? '', 80),
        'total' => $pv['total'], 'neto' => $pv['neto'], 'metodo' => $pv['metodo'], 'metodos' => $pv['metodos'], 'sdk' => $pv['sdk']];
    $data['log'][] = [date('c'), 'Prebook de vuelo ' . $pv['prebookId'] . ': se pagará con ' . $pv['metodo'] . ' (LiteAPI acepta: ' . (implode(', ', $pv['metodos']) ?: 'sin dato') . ($pv['sdk'] ? '; con SDK de pago' : '') . ')'];
    $totalUsd += $pv['total'];
}
if (empty($data['hotel']) && empty($data['vuelo'])) avm_fail(400, 'items');

// Adicionales: los que tienen precio en los tarifarios se cobran (el precio se recalcula aquí); los demás quedan por cotizar
$acts = null; $trs = [];
foreach (array_slice((array) ($req['extras'] ?? []), 0, 12) as $x) {
    $x = (array) $x; $key = (string) ($x['key'] ?? ''); $nombre = $txt($x['nombre'] ?? '', 200); $tot = 0.0;
    if (str_starts_with($key, 'own:')) {
        $acts ??= avm_prop_buscar_actividades($dest, $d1, $pax);
        foreach ($acts as $a) if ('own:' . $a['id'] === $key) { $tot = (float) $a['total']; $nombre = $a['title'] . ", $pax " . ($pax === 1 ? 'persona' : 'personas'); }
    } elseif ($key === 'traslado' && !empty($x['opt'])) {
        $rt = ($x['trip'] ?? 'RT') !== 'OW';
        $trs[(int) $rt] ??= avm_prop_traslados($dest, $d1, $pax, $rt);
        foreach ($trs[(int) $rt] as $o) if ($o['id'] === $x['opt']) { $tot = (float) $o['total']; $nombre = "Traslado {$o['servicio']} {$o['name']}" . ($rt ? ' (ida y regreso)' : ' (solo llegada)') . ", $pax " . ($pax === 1 ? 'persona' : 'personas'); }
    }
    if ($nombre === '') continue;
    // Horario del traslado (llegada del vuelo y recogida para el regreso), para el proveedor
    $hor = $key === 'traslado' ? $txt($x['horario'] ?? '', 160) : '';
    if ($hor !== '' && !str_contains($nombre, $hor)) $nombre = preg_replace('/ · [^·]*$/u', '', $nombre) . ' — ' . $hor;
    $data['extras'][] =['key' => $key, 'nombre' => $nombre, 'total' => round($tot, 2)];
    $totalUsd += $tot;
}

// Total en pesos con la TRM del día
try { avm_update_trm(); } catch (Throwable $e) {}
$trm = (float) ((avm_get('site/content') ?? [])['txt']['trm'] ?? 0);
if ($trm < 1000) avm_json(['error' => 'trm'], 503);
$totalUsd = round($totalUsd, 2);
$totalCop = (int) ceil($totalUsd * $trm / 100) * 100; // redondeado a la centena

avm_res_tabla();
$token = bin2hex(random_bytes(16));
$numero = 'RES-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
$resumen = implode(' + ', array_filter([$data['hotel']['titulo'] ?? '', isset($data['vuelo']) ? 'vuelo' : '', $data['extras'] ? count($data['extras']) . ' adicionales' : '']));
$data['log'][] = [date('c'), 'Reserva creada, total ' . $totalUsd . ' USD = ' . $totalCop . ' COP (TRM ' . $trm . ')'];
// En modo de pruebas ePayco solo acepta cobros entre $5.000 y $200.000: se cobra ese tope de prueba y la reserva guarda el total real
$data['cancelDias'] = avm_cancel_dias(); // se guarda: si la agencia cambia los días después, esta reserva conserva sus fechas
$data['plan'] = avm_res_plan($data, $totalCop, $trm);
$data['pagado'] = 0;
$pdo->prepare('INSERT INTO avm_reservas (tenant, numero, token, estado, total_usd, total_cop, trm, correo, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([avm_tid(), $numero, $token, 'pendiente_pago', $totalUsd, $totalCop, $trm, $titular['correo'], json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

$base = avm_tenant_url();
$r = avm_res_por_token($token);
$ses = avm_res_cobrar($r, 'total', $totalCop, $base);
if (!$ses['ok']) avm_json(['error' => 'pasarela', 'detalle' => $ses['error']], 502);
$cobro = (int) $r['data']['cobro']['cobrado'];

avm_json(['ok' => true, 'id' => $token, 'numero' => $numero, 'sessionId' => $ses['sessionId'], 'pruebas' => $ses['pruebas'], 'simulado' => !empty($ses['simulado']),
    'totalUsd' => $totalUsd, 'totalCop' => $totalCop, 'cobroCop' => $cobro, 'trm' => $trm, 'avisos' => $avisos, 'plan' => $data['plan'],
    'hotel' => isset($data['hotel']) ? ['total' => $data['hotel']['total'], 'reembolsable' => $data['hotel']['reembolsable'], 'cancelacion' => $data['hotel']['cancelacion']] : null,
    'vuelo' => isset($data['vuelo']) ? ['total' => $data['vuelo']['total']] : null, 'extras' => $data['extras']]);
