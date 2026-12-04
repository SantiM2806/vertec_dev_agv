<?php
/**
 * Reservas en línea con pago: LiteAPI (hoteles y vuelos) + ePayco (DaviPay) como pasarela.
 *
 * Flujo:
 *  1. iniciar   → prebook en LiteAPI (hotel y vuelo), precio final con el markup de la agencia, total en COP
 *                 con la TRM del día, fila en avm_reservas y sesión de pago de ePayco (Smart Checkout v2).
 *  2. pago      → el viajero paga en el checkout de ePayco (en la misma página).
 *  3. confirmar → ePayco avisa al servidor (URL de confirmación, con firma) o el navegador vuelve con ref_payco
 *                 y el servidor consulta la transacción. Si el pago es aceptado y el monto coincide, se reserva
 *                 en LiteAPI con la tarjeta de la cuenta de la agencia (ACC_CREDIT_CARD).
 *
 * La agencia es el comercio: cobra con su ePayco y LiteAPI le cobra el neto a su cuenta.
 * Seguridad: solo se reserva de verdad con una llave sandbox de LiteAPI, salvo que el dueño de la plataforma
 * active "reservas reales" para la agencia (plataforma.php).
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_reservas.php') { http_response_code(404); exit; }

const AVM_RES_ESTADOS = [
    'pendiente_pago' => 'Esperando el pago', 'pago_pendiente' => 'Pago en verificación', 'rechazada' => 'Pago rechazado',
    'reservando' => 'Confirmando con el proveedor', 'confirmada' => 'Confirmada', 'error_reserva' => 'Pagada, por confirmar con un asesor',
    'revisar' => 'Por revisar', 'vencida' => 'Vencida', 'cancelada' => 'Cancelada',
];

function avm_res_tabla(): void {
    static $ok = false; if ($ok) return;
    avm_db()->exec("CREATE TABLE IF NOT EXISTS avm_reservas (
        id INT AUTO_INCREMENT PRIMARY KEY, tenant INT NOT NULL, numero VARCHAR(24) NOT NULL, token CHAR(32) NOT NULL UNIQUE,
        estado VARCHAR(20) NOT NULL DEFAULT 'pendiente_pago', total_usd DECIMAL(12,2) NOT NULL DEFAULT 0, total_cop BIGINT NOT NULL DEFAULT 0,
        trm DECIMAL(10,2) NOT NULL DEFAULT 0, ref_payco VARCHAR(64) NOT NULL DEFAULT '', correo VARCHAR(190) NOT NULL DEFAULT '', data LONGTEXT NULL,
        created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY tn (tenant, numero), KEY te (tenant, estado)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ok = true;
}

/* ---------- ¿Puede la agencia vender en línea? ---------- */
function avm_res_epayco(): array {
    return ['public' => trim((string) avm_cfg('epayco_public', '')), 'private' => trim((string) avm_cfg('epayco_private', '')),
        'cust' => trim((string) avm_cfg('epayco_cust', '')), 'pkey' => trim((string) avm_cfg('epayco_pkey', '')),
        'pruebas' => strtolower(trim((string) avm_cfg('epayco_modo', 'pruebas'))) !== 'produccion'];
}
/** LiteAPI en modo sandbox: la llave empieza por "sand_" o se usa el simulador local. */
function avm_res_lite_sandbox(): bool {
    $k = (string) avm_cfg('liteapi_key', '');
    return str_starts_with($k, 'sand_') || $k === 'clave-de-prueba-local';
}
/**
 * Pago simulado: solo en agencias de demostración (plan demo) con LiteAPI en sandbox. No usa ePayco ni cobra nada:
 * un botón "Aprobar pago de prueba" marca el cobro como pagado y se reserva en el sandbox de LiteAPI.
 * Para probar el checkout real de ePayco en una demo, en Integraciones → ePayco se escribe Modo "epayco".
 */
function avm_res_simulado(): bool {
    $t = avm_tenant(); $modo = strtolower(trim((string) avm_cfg('epayco_modo', 'pruebas')));
    return ($t['plan'] ?? '') === 'demo' && avm_res_lite_sandbox() && !in_array($modo, ['produccion', 'epayco'], true);
}
function avm_res_config(): array {
    $e = avm_res_epayco(); $t = avm_tenant();
    if (($t['config']['prov_epayco'] ?? true) === false) return ['activo' => false, 'motivo' => 'apagado'];
    if (avm_res_simulado() && (string) avm_cfg('liteapi_key', '') !== '') return ['activo' => true, 'pruebas' => true, 'sandbox' => true, 'simulado' => true];
    if ($e['public'] === '' || $e['private'] === '' || $e['cust'] === '' || $e['pkey'] === '') return ['activo' => false, 'motivo' => 'sin_pasarela'];
    if ((string) avm_cfg('liteapi_key', '') === '') return ['activo' => false, 'motivo' => 'sin_liteapi'];
    $reales = !empty($t['config']['reservas_reales']);
    if (!avm_res_lite_sandbox() && !$reales) return ['activo' => false, 'motivo' => 'reservas_reales_apagadas'];
    return ['activo' => true, 'pruebas' => $e['pruebas'], 'sandbox' => avm_res_lite_sandbox()];
}

/* ---------- LiteAPI: llamadas sin caché (prebook y book) ---------- */
function avm_res_lite(string $metodo, string $host, string $path, ?array $body = null, int $timeout = 60): array {
    $key = (string) avm_cfg('liteapi_key', '');
    if ($key === '') return ['ok' => false, 'status' => 503, 'error' => ['message' => 'Sin llave de LiteAPI']];
    $base = (string) avm_cfg('liteapi_base', '');
    // Producción: prebook/book de hoteles en book.liteapi.travel y vuelos en api.liteapi.travel. Con simulador, todo va a su dirección.
    $url = ($base !== '' && !str_contains($base, 'liteapi.travel') ? rtrim($base, '/') : 'https://' . $host . '/v3.0') . $path;
    $ch = curl_init($url); $hd = []; $t0 = microtime(true);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HEADERFUNCTION => avm_lite_hdrs($hd),
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_POSTREDIR => 7, // si LiteAPI cambia una dirección (301/302/303/307/308) se sigue sin perder el POST
        CURLOPT_HTTPHEADER => ['X-API-Key: ' . $key, 'Accept: application/json', 'Content-Type: application/json']];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    curl_setopt_array($ch, $opt);
    $resp = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
    $j = json_decode((string) $resp, true);
    // Prebook y reserva: se registra el endpoint y el resultado, nunca los datos de los viajeros
    avm_lite_log(['metodo' => $metodo, 'endpoint' => preg_replace('#/[A-Za-z0-9_-]{16,}#', '/{id}', $path), 'host' => $host, 'http' => $status, 'ms' => (int) round((microtime(true) - $t0) * 1000),
        'bytes' => strlen((string) $resp), 'req_id' => implode(' ', $hd)] + ($status >= 200 && $status < 300 && is_array($j) && !isset($j['error']) ? [] : avm_lite_err(is_array($j) ? $j : null, (string) $resp, $cerr)));
    if ($resp === false) return ['ok' => false, 'status' => 0, 'error' => ['message' => 'Sin respuesta de LiteAPI: ' . $cerr]];
    if ($status < 200 || $status >= 300 || !is_array($j) || isset($j['error'])) {
        $err = is_array($j['error'] ?? null) ? $j['error'] : ['message' => is_string($j['error'] ?? null) ? $j['error'] : substr((string) $resp, 0, 300)];
        return ['ok' => false, 'status' => $status, 'error' => $err];
    }
    $d = $j['data'] ?? $j;
    if (is_array($d) && array_is_list($d)) $d = $d[0] ?? [];
    return ['ok' => true, 'status' => $status, 'data' => (array) $d, 'sandbox' => !empty($j['sandbox'])];
}
function avm_res_err_txt(array $r): string {
    $e = (array) ($r['error'] ?? []);
    return trim(($e['code'] ?? '') . ' ' . ($e['message'] ?? '') . ' ' . ($e['description'] ?? '')) ?: 'Error ' . ($r['status'] ?? '');
}

/** Prebook de un hotel y su precio al cliente (con el markup y los fees de la agencia). */
function avm_res_prebook_hotel(string $offerId): array {
    $r = avm_res_lite('POST', 'book.liteapi.travel', '/rates/prebook', ['offerId' => $offerId, 'usePaymentSdk' => false]);
    if (!$r['ok']) return $r;
    $d = $r['data']; $tot = 0.0; $px = ['com' => 0.0, 'taxOut' => 0.0, 'ssp' => 0.0]; $hab = ''; $reg = ''; $reemb = true; $cancel = [];
    foreach ((array) ($d['roomTypes'] ?? []) as $rt) foreach ((array) ($rt['rates'] ?? []) as $rate) {
        $tot += (float) ($rate['retailRate']['total'][0]['amount'] ?? 0); $px = avm_lite_px($px, $rate);
        $hab = $hab ?: (string) ($rate['name'] ?? ''); $reg = $reg ?: (string) ($rate['boardName'] ?? '');
        if (($rate['cancellationPolicies']['refundableTag'] ?? '') !== 'RFN') $reemb = false;
        foreach ((array) ($rate['cancellationPolicies']['cancelPolicyInfos'] ?? []) as $c) $cancel[] = ['desde' => (string) ($c['cancelTime'] ?? ''), 'monto' => (float) ($c['amount'] ?? 0), 'moneda' => (string) ($c['currency'] ?? '')];
    }
    if ($tot <= 0) $tot = (float) ($d['price'] ?? 0);
    if (empty($d['prebookId']) || $tot <= 0) return ['ok' => false, 'status' => 502, 'error' => ['message' => 'Prebook sin precio']];
    $liq = avm_liq_hotel($tot, $px);
    return ['ok' => true, 'prebookId' => (string) $d['prebookId'], 'neto' => (float) ($d['price'] ?? $tot), 'moneda' => (string) ($d['currency'] ?? 'USD'),
        'total' => $liq['total'], 'liq' => $liq, 'habitacion' => $hab, 'regimen' => $reg, 'reembolsable' => $reemb, 'cancelacion' => $cancel,
        'checkin' => (string) ($d['checkin'] ?? ''), 'checkout' => (string) ($d['checkout'] ?? ''), 'hotelId' => (string) ($d['hotelId'] ?? ''),
        'cambio' => (bool) (($d['cancellationChanged'] ?? false) || ($d['boardChanged'] ?? false)), 'terminos' => (string) ($d['termsAndConditions'] ?? '')];
}

/** Prebook de un vuelo con los pasajeros y el contacto (LiteAPI los pide en este paso). */
function avm_res_prebook_vuelo(string $offerId, array $contacto, array $pasajeros): array {
    $body = ['offerId' => $offerId, 'usePaymentSdk' => false, 'travelPurpose' => 'LEISURE', 'contact' => $contacto, 'passengers' => $pasajeros];
    $r = avm_res_lite('POST', 'api.liteapi.travel', '/flights/prebooks', $body);
    // Sin "payment bypass", LiteAPI exige el SDK de pago en el prebook; igual se reserva con la tarjeta de la cuenta.
    if (!$r['ok'] && in_array((int) ($r['status'] ?? 0), [400, 422], true)) { $body['usePaymentSdk'] = true; $r = avm_res_lite('POST', 'api.liteapi.travel', '/flights/prebooks', $body); }
    if (!$r['ok']) return $r;
    $d = $r['data']; $neto = (float) ($d['price'] ?? 0);
    if (empty($d['prebookId']) || $neto <= 0) return ['ok' => false, 'status' => 502, 'error' => ['message' => 'Prebook de vuelo sin precio']];
    // Métodos de pago que LiteAPI acepta para ESTE prebook. Se reserva con la tarjeta de la cuenta (ACC_CREDIT_CARD) o la línea de crédito (CREDIT);
    // si no acepta ninguno de los dos, no se cobra al viajero: el vuelo no se podría reservar después del pago.
    $metodos = array_values(array_filter(array_map('strval', (array) ($d['paymentTypes'] ?? []))));
    $metodo = !$metodos || in_array('ACC_CREDIT_CARD', $metodos, true) ? 'ACC_CREDIT_CARD' : (in_array('CREDIT', $metodos, true) ? 'CREDIT' : '');
    if ($metodo === '') return ['ok' => false, 'status' => 409, 'error' => ['code' => 'metodo', 'message' => 'LiteAPI no permite pagar este vuelo con la tarjeta ni con el crédito de la cuenta (acepta: ' . implode(', ', $metodos) . ')']];
    return ['ok' => true, 'prebookId' => (string) $d['prebookId'], 'neto' => $neto, 'moneda' => (string) ($d['currency'] ?? 'USD'), 'total' => avm_precio($neto, 'vuelos'),
        'transactionId' => (string) ($d['transactionId'] ?? ''), 'metodo' => $metodo, 'metodos' => $metodos, 'sdk' => (bool) $body['usePaymentSdk']];
}

/* ---------- Refrescar tarifas: las offerId vencen; antes del prebook se consulta otra vez el mismo hotel o vuelo ---------- */
/** Mismo hotel, fechas y ocupación: la tarifa con la misma habitación, régimen y cancelación (o la más parecida). */
function avm_res_refrescar_hotel(array $h): array {
    $id = (string) ($h['hotelId'] ?? ''); $kids = array_fill(0, max(0, min(6, (int) ($h['kids'] ?? 0))), 8);
    if ($id === '') return ['ok' => false, 'error' => 'sin_datos'];
    $r = avm_lite_tarifas([$id], (string) ($h['d1'] ?? ''), (string) ($h['d2'] ?? ''), (int) ($h['rooms'] ?? 1), (int) ($h['adults'] ?? 2), $kids, 20, true);
    $ops = $r['ok'] ? (array) ($r['rates'][$id]['options'] ?? []) : [];
    if (!$ops) return ['ok' => false, 'error' => 'agotado'];
    $n = fn($x) => mb_strtolower(trim((string) $x));
    $room = $n($h['room'] ?? ''); $board = $n($h['board'] ?? ''); $reemb = !empty($h['refundable']);
    $pick = null;
    foreach ([fn($o) => $n($o['room']) === $room && $n($o['board']) === $board && $o['refundable'] === $reemb, fn($o) => $n($o['room']) === $room && $n($o['board']) === $board,
        fn($o) => $n($o['room']) === $room, fn($o) => $n($o['board']) === $board && $o['refundable'] === $reemb] as $f) {
        foreach ($ops as $o) if ($f($o) && $o['offerId'] !== '') { $pick = $o; break 2; }
    }
    if (!$pick) return ['ok' => false, 'error' => 'agotado'];
    return ['ok' => true, 'offerId' => $pick['offerId'], 'total' => (float) $pick['total'], 'room' => $pick['room'], 'board' => $pick['board'], 'refundable' => $pick['refundable'], 'igual' => $n($pick['room']) === $room];
}
/** Misma ruta, fechas y pasajeros: el mismo vuelo (mismos números de vuelo en cada tramo). */
function avm_res_refrescar_vuelo(array $v): array {
    $from = (string) ($v['from'] ?? ''); $to = (string) ($v['to'] ?? '');
    if ($from === '' || $to === '' || empty($v['d1'])) return ['ok' => false, 'error' => 'sin_datos'];
    $kids = array_fill(0, max(0, min(6, (int) ($v['kids'] ?? 0))), 8);
    $r = avm_lite_buscar_vuelos($from, $to, (string) $v['d1'], (string) ($v['d2'] ?? ''), (int) ($v['adults'] ?? 1), $kids, (string) ($v['cabin'] ?? 'ECONOMY'), true);
    if (!$r['ok']) return ['ok' => false, 'error' => 'busqueda'];
    $norm = fn($s) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $s));
    $want = [$norm($v['ida'] ?? ''), $norm($v['reg'] ?? '')];
    $best = null;
    foreach ((array) $r['flights'] as $f) {
        $got = ['', ''];
        foreach ($f['legs'] as $l) $got[$l['dir'] === 'INBOUND' ? 1 : 0] = $norm(implode('', $l['flights']));
        if ($got === $want && ($best === null || $f['total'] < $best['total'])) $best = $f;
    }
    if (!$best) return ['ok' => false, 'error' => 'agotado'];
    return ['ok' => true, 'offerId' => (string) $best['offerId'], 'total' => (float) $best['total']];
}

/* ---------- Pagos parciales: abono al reservar y saldo antes de la cancelación gratuita del hotel ---------- */
const AVM_RES_ABONO_MIN = 0.30;   // abono mínimo: 30 % de lo que no es vuelo (el vuelo se paga completo: el tiquete se emite al reservar)
// El saldo vence el día en que termina la cancelación gratuita que ve el cliente: la del hotel menos los días de anticipación de la agencia (avm_cancel_dias)
/** Política de cancelación del hotel como la ve el cliente: fechas adelantadas por la agencia y cargos en su precio (USD y pesos). */
/** Días de anticipación con que se hizo la reserva (guardados; en reservas viejas se deducen de la fecha límite del saldo). */
function avm_res_dias(array $d): int {
    if (isset($d['cancelDias'])) return (int) $d['cancelDias'];
    $p = (array) ($d['plan'] ?? []);
    if (!empty($p['limite']) && !empty($p['cancelaDesde'])) return max(0, (int) round((strtotime(substr($p['cancelaDesde'], 0, 10)) - strtotime($p['limite'])) / 86400));
    return avm_cancel_dias();
}
function avm_res_politica(array $h, float $trm, ?int $dias = null): array {
    $can = [];
    foreach ((array) ($h['cancelacion'] ?? []) as $c) { $t = substr((string) ($c['desde'] ?? ''), 0, 16); if ($t !== '') $can[$t] = ($can[$t] ?? 0) + (float) ($c['monto'] ?? 0); }
    ksort($can); $tot = (float) ($h['total'] ?? 0); $neto = (float) ($h['liq']['neto'] ?? $h['neto'] ?? 0); $fx = $neto > 0 ? $tot / $neto : 1; $out = [];
    foreach ($can as $t => $m) { if ($m <= 0) continue; $usd = round(min($tot, $m * $fx), 2);
        $out[] = ['desde' => avm_cancel_antes($t, $dias), 'usd' => $usd, 'cop' => (int) ceil($usd * $trm), 'total' => $usd >= $tot - 0.5]; }
    return $out;
}
/** ¿Se puede reservar con abono? Solo con hotel reembolsable y tiempo suficiente antes de su cancelación gratuita. */
function avm_res_plan(array $data, int $totalCop, float $trm): array {
    $h = $data['hotel'] ?? null;
    if (!$h || empty($h['reembolsable'])) return ['parcial' => false, 'motivo' => $h ? 'no_reembolsable' : 'sin_hotel'];
    $desde = null;
    foreach ((array) ($h['cancelacion'] ?? []) as $c) if ((float) ($c['monto'] ?? 0) > 0 && ($t = strtotime((string) ($c['desde'] ?? '')))) $desde = $desde === null ? $t : min($desde, $t);
    if ($desde === null && !empty($h['checkin'])) $desde = strtotime($h['checkin']);
    if (!$desde) return ['parcial' => false, 'motivo' => 'sin_politica'];
    $dias = (int) ($data['cancelDias'] ?? avm_cancel_dias());
    $limite = strtotime(date('Y-m-d', $desde) . ' -' . $dias . ' days');
    if ($limite < strtotime('tomorrow')) return ['parcial' => false, 'motivo' => 'muy_cerca'];
    $vueloCop = (int) ceil((float) ($data['vuelo']['total'] ?? 0) * $trm);
    $min = (int) ceil(($vueloCop + ($totalCop - $vueloCop) * AVM_RES_ABONO_MIN) / 1000) * 1000;
    if ($min >= $totalCop * 0.9) return ['parcial' => false, 'motivo' => 'abono_alto'];
    return ['parcial' => true, 'minimo' => max(5000, $min), 'limite' => date('Y-m-d', $limite), 'cancelaDesde' => date('Y-m-d H:i', $desde), 'gratisHasta' => date('Y-m-d H:i', $desde - $dias * 86400), 'pct' => (int) round(AVM_RES_ABONO_MIN * 100)];
}
/** Lo pagado y el saldo (en pesos). */
function avm_res_pagado(array $r): int {
    if (isset($r['data']['pagado'])) return (int) $r['data']['pagado'];
    // Reservas de antes del abono: si se pagaron, se pagaron completas
    return in_array($r['estado'], ['confirmada', 'error_reserva', 'revisar'], true) && !empty($r['data']['pago']) ? (int) $r['total_cop'] : 0;
}
function avm_res_saldo(array $r): int { return in_array($r['estado'], ['confirmada', 'error_reserva', 'revisar'], true) ? max(0, (int) $r['total_cop'] - avm_res_pagado($r)) : (int) $r['total_cop']; }
/* ---------- Saldos pendientes: recordatorios por correo y cancelación automática (tareas.php, cada 5 minutos) ---------- */
/** Correo al viajero sobre su reserva (queda en la bandeja de salida y lo envía Resend). Uno por reserva y motivo. */
function avm_res_correo(array $r, string $motivo, string $asunto, string $titulo, string $cuerpo, string $boton): void {
    $d = $r['data']; $para = (string) ($d['contacto']['correo'] ?? ($d['titular']['correo'] ?? ''));
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) return;
    $v = (array) ($d['viaje'] ?? []); $h = (array) ($d['hotel'] ?? []);
    $filas = array_values(array_filter([['Reserva', $r['numero']], ['Hotel', $h['titulo'] ?? ''], ['Fechas', trim(avm_fecha_corta((string) ($h['checkin'] ?? $v['d1'] ?? '')) . ' – ' . avm_fecha_corta((string) ($h['checkout'] ?? $v['d2'] ?? '')), ' –')],
        ['Total', '$' . number_format((int) $r['total_cop'], 0, ',', '.') . ' COP'], ['Pagado', '$' . number_format(avm_res_pagado($r), 0, ',', '.') . ' COP'], ['Saldo', '$' . number_format(avm_res_saldo($r), 0, ',', '.') . ' COP']], fn($x) => trim((string) $x[1]) !== ''));
    avm_put('outbox/r-' . strtolower($r['numero']) . '-' . $motivo, ['para' => $para, 'nombre' => trim(($d['titular']['nombre'] ?? '') . ' ' . ($d['titular']['apellido'] ?? '')),
        'asunto' => $asunto, 'cuerpo' => $cuerpo, 'tipo' => 'reserva', 'solicitud' => $r['numero'], 'estado' => 'pendiente', 'creado' => avm_iso(),
        'ficha' => ['titulo' => $titulo, 'numero' => $r['numero'], 'destino' => (string) ($v['destino'] ?? ''), 'productoCorto' => 'Tu reserva', 'filas' => $filas,
            'url' => rtrim(avm_site_url(), '/') . '/#reserva-' . $r['token'], 'boton' => $boton]]);
}
/** Cancela el hotel en LiteAPI (sin costo si se hace antes de su fecha de cancelación). */
function avm_res_cancelar_hotel(array &$r): bool {
    $id = (string) ($r['data']['hotel']['booking']['id'] ?? '');
    if ($id === '') return true;
    if (!empty($r['data']['hotel']['cancelada'])) return true;
    $b = avm_res_lite('PUT', 'book.liteapi.travel', '/bookings/' . rawurlencode($id), null, 60);
    $st = strtoupper((string) ($b['data']['status'] ?? ''));
    if ($b['ok'] && str_contains($st, 'CANCEL')) {
        $r['data']['hotel']['cancelada'] = ['fecha' => date('c'), 'estado' => $st, 'cargo' => (float) ($b['data']['cancellation_fee'] ?? $b['data']['cancellationFee'] ?? 0), 'reembolso' => (float) ($b['data']['refund_amount'] ?? $b['data']['refundAmount'] ?? 0)];
        avm_res_log($r, "Hotel cancelado en LiteAPI ($st)");
        return true;
    }
    avm_res_log($r, 'No se pudo cancelar el hotel: ' . ($b['ok'] ? 'estado ' . $st : avm_res_err_txt($b)));
    return false;
}
/** Revisa las reservas con saldo: recuerda a 7 y 2 días y el día límite; al vencer, cancela el hotel (si la agencia lo tiene activado). */
function avm_res_saldos(): string {
    avm_res_tabla();
    $auto = (avm_tarifas_cfg()['cancel_auto'] ?? true) !== false;
    $st = avm_db()->prepare("SELECT * FROM avm_reservas WHERE tenant = ? AND estado = 'confirmada' ORDER BY id"); $st->execute([avm_tid()]);
    $rec = 0; $can = 0; $err = 0; $hoy = strtotime('today');
    foreach ($st->fetchAll() as $r) {
        $r['data'] = json_decode((string) $r['data'], true) ?: [];
        $p = (array) ($r['data']['plan'] ?? []); $saldo = avm_res_saldo($r);
        if ($saldo <= 0 || empty($p['limite'])) continue;
        $limite = avm_fecha_corta($p['limite']); $plata = '$' . number_format($saldo, 0, ',', '.') . ' COP';
        // Vence al final del día límite, y nunca después de una hora antes de que el hotel empiece a cobrar
        $fin = strtotime($p['limite'] . ' 23:59:59'); if (!empty($p['cancelaDesde']) && ($cd = strtotime($p['cancelaDesde']))) $fin = min($fin, $cd - 3600);
        if (time() >= $fin) {
            if (!$auto) { if (empty($r['data']['vencidoAviso'])) { $r['data']['vencidoAviso'] = date('c'); avm_res_log($r, 'Saldo vencido: la cancelación automática está apagada, revisa la reserva'); avm_res_guardar($r); } continue; }
            $ok = avm_res_cancelar_hotel($r);
            if ($ok) {
                $nuevo = !empty($r['data']['vuelo']['booking']) ? 'revisar' : 'cancelada';
                avm_res_log($r, 'Reserva cancelada automáticamente: el saldo de ' . $plata . ' no se pagó antes del ' . $limite . ($nuevo === 'revisar' ? '. El vuelo sigue emitido.' : '.'));
                $r['estado'] = $nuevo; $can++;
                avm_res_correo($r, 'cancelada', 'Tu reserva ' . $r['numero'] . ' fue cancelada', 'Cancelamos tu reserva',
                    "No recibimos el saldo de $plata antes del $limite, así que cancelamos la reserva del hotel.\n\nEscríbenos para gestionar tu abono o si quieres volver a reservar.", 'Ver mi reserva');
                avm_res_guardar($r, $nuevo);
            } else { $err++; avm_res_guardar($r, 'revisar'); }
            continue;
        }
        // Recordatorios: 7 días antes, 2 días antes y el día límite (uno por etapa, sin repetir)
        $dias = (int) floor(($fin - $hoy) / 86400); $k = $dias <= 0 ? 0 : ($dias <= 2 ? 2 : ($dias <= 7 ? 7 : null));
        $env = (array) ($r['data']['recordatorios'] ?? []);
        if ($k === null || in_array($k, $env, true) || array_filter($env, fn($x) => $x < $k)) continue;
        $cuando = $k === 0 ? 'hoy' : "el $limite";
        avm_res_correo($r, 'saldo-' . $k, $k === 0 ? "Hoy vence el saldo de tu reserva {$r['numero']}" : "Recuerda pagar el saldo de tu reserva {$r['numero']}",
            $k === 0 ? 'Hoy vence tu saldo' : 'Tienes un saldo pendiente',
            "Tu reserva tiene un saldo pendiente de $plata. Págalo $cuando desde el enlace de tu reserva.\n\nSi no se paga a tiempo, la reserva se cancela.", 'Pagar el saldo');
        $r['data']['recordatorios'] = array_values(array_unique(array_merge($env, array_filter([7, 2, 0], fn($x) => $x >= $k))));
        avm_res_log($r, 'Recordatorio de saldo enviado (' . ($k === 0 ? 'día límite' : "$k días antes") . ')');
        avm_res_guardar($r); $rec++;
    }
    return "saldos: $rec recordatorios, $can cancelaciones" . ($err ? ", $err sin poder cancelar" : '');
}
/** Nueva sesión de pago por un monto (total, abono o saldo). En pruebas ePayco solo acepta hasta $200.000: se cobra ese tope y se registra el monto real. */
function avm_res_cobrar(array &$r, string $tipo, int $monto, string $base): array {
    $d = &$r['data'];
    $n = count((array) ($d['cobros'] ?? [])) + 1;
    $factura = $r['numero'] . ($tipo === 'total' && $n === 1 ? '' : ['total' => '-T', 'abono' => '-A', 'saldo' => '-S'][$tipo] . $n);
    $sim = avm_res_simulado();
    $cobrado = !empty($d['pruebas']) && !$sim ? max(5000, min(200000, $monto)) : $monto;
    $d['cobro'] = ['tipo' => $tipo, 'monto' => $monto, 'cobrado' => $cobrado, 'factura' => $factura, 'fecha' => date('c')];
    $d['cobros'][] = $d['cobro'];
    $res = ['numero' => $r['numero'], 'factura' => $factura, 'token' => $r['token'], 'total_cop' => $cobrado, 'resumen' => ($tipo === 'abono' ? 'Abono' : ($tipo === 'saldo' ? 'Saldo' : 'Total'))];
    unset($d);
    avm_res_log($r, 'Sesión de pago: ' . $tipo . ' por ' . $monto . ' COP' . ($cobrado !== $monto ? " (cobro de prueba $cobrado)" : '') . ', factura ' . $factura);
    if ($sim) { $r['data']['simulado'] = true; avm_res_guardar($r); return ['ok' => true, 'sessionId' => '', 'pruebas' => true, 'simulado' => true]; }
    $ses = avm_res_epayco_sesion($res, $r['data']['titular'], $base);
    avm_res_guardar($r);
    return $ses;
}

/* ---------- ePayco (DaviPay) ---------- */
function avm_res_http(string $metodo, string $url, array $headers, ?string $body = null, int $timeout = 25): array {
    $ch = curl_init($url);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $headers];
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opt);
    $resp = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$status, json_decode((string) $resp, true), (string) $resp];
}
function avm_res_epayco_token(array $e): string {
    [$st, $j] = avm_res_http('POST', 'https://apify.epayco.co/login', ['Authorization: Basic ' . base64_encode($e['public'] . ':' . $e['private']), 'Content-Type: application/json']);
    return $st === 200 && is_array($j) ? (string) ($j['token'] ?? $j['data']['token'] ?? '') : '';
}
/** Prueba de conexión desde Integraciones. */
function avm_res_epayco_probar(): array {
    $e = avm_res_epayco();
    if ($e['public'] === '' || $e['private'] === '') return ['ok' => false, 'mensaje' => 'Faltan la llave pública y la privada.'];
    if (avm_res_epayco_token($e) === '') return ['ok' => false, 'mensaje' => 'ePayco no aceptó la llave pública y la privada.'];
    $faltan = array_keys(array_filter(['P_CUST_ID_CLIENTE' => $e['cust'], 'P_KEY' => $e['pkey']], fn($v) => $v === ''));
    return ['ok' => !$faltan, 'mensaje' => $faltan ? 'Conexión correcta, pero faltan ' . implode(' y ', $faltan) . ' para validar los pagos.'
        : 'Conexión correcta' . ($e['pruebas'] ? ', en modo de pruebas.' : ', en modo de producción: los cobros son reales.')];
}
/** Sesión de pago del Smart Checkout v2. */
function avm_res_epayco_sesion(array $res, array $titular, string $base): array {
    $e = avm_res_epayco();
    $tok = avm_res_epayco_token($e);
    if ($tok === '') return ['ok' => false, 'error' => 'No se pudo conectar con ePayco.'];
    $marca = (string) (avm_marca()['name'] ?? avm_tenant()['name']);
    $body = ['checkout_version' => '2', 'name' => mb_substr($marca, 0, 60), 'description' => mb_substr('Reserva ' . $res['numero'] . ' · ' . $res['resumen'], 0, 120),
        'currency' => 'COP', 'amount' => (int) $res['total_cop'], 'taxBase' => 0, 'tax' => 0, 'taxIco' => 0, 'country' => 'CO', 'lang' => 'ES', 'invoice' => $res['factura'] ?? $res['numero'], 'method' => 'POST',
        'response' => $base . '/?reserva=' . $res['token'], 'confirmation' => $base . '/api/reserva.php?accion=confirmar&id=' . $res['token'],
        'extras' => ['extra1' => $res['token'], 'extra2' => $res['numero']],
        'billing' => array_filter(['email' => $titular['correo'], 'name' => trim($titular['nombre'] . ' ' . $titular['apellido']), 'address' => $titular['direccion'],
            'typeDoc' => $titular['tipoDoc'], 'numberDoc' => $titular['doc'], 'callingCode' => '+57', 'mobilePhone' => $titular['celular']], fn($v) => $v !== '')];
    [$st, $j, $raw] = avm_res_http('POST', 'https://apify.epayco.co/payment/session/create', ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'],
        json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $sid = is_array($j) ? (string) ($j['data']['sessionId'] ?? '') : '';
    if ($sid === '') {
        // Qué campos rechazó ePayco (vienen en data.errors o similares), para poder corregirlos
        $det = is_array($j) ? json_encode($j['data']['errors'] ?? $j['errors'] ?? $j['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : substr((string) $raw, 0, 300);
        error_log('ePayco sesion: ' . substr((string) $raw, 0, 1500));
        return ['ok' => false, 'error' => 'ePayco no creó la sesión de pago' . (is_array($j) && !empty($j['textResponse']) ? ': ' . $j['textResponse'] : '.') . ($det && $det !== '[]' ? ' ' . mb_substr($det, 0, 400) : '')];
    }
    return ['ok' => true, 'sessionId' => $sid, 'pruebas' => $e['pruebas']];
}
/** Firma de ePayco: sha256(p_cust_id_cliente^p_key^x_ref_payco^x_transaction_id^x_amount^x_currency_code). */
function avm_res_firma_ok(array $x): bool {
    $e = avm_res_epayco();
    if ($e['cust'] === '' || $e['pkey'] === '' || empty($x['x_signature'])) return false;
    $f = hash('sha256', $e['cust'] . '^' . $e['pkey'] . '^' . ($x['x_ref_payco'] ?? '') . '^' . ($x['x_transaction_id'] ?? '') . '^' . ($x['x_amount'] ?? '') . '^' . ($x['x_currency_code'] ?? ''));
    return hash_equals($f, (string) $x['x_signature']);
}
/** Consulta una transacción por su referencia (cuando el viajero vuelve del pago). */
function avm_res_epayco_consultar(string $ref): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/', $ref)) return null;
    [$st, $j] = avm_res_http('GET', 'https://secure.epayco.co/validation/v1/reference/' . $ref, ['Content-Type: application/json']);
    if ($st !== 200 || !is_array($j)) return null;
    $d = (array) ($j['data'] ?? []);
    return isset($d['x_ref_payco']) ? $d : null;
}
/** Estado de ePayco → resultado del pago. 1 Aceptada, 2 Rechazada, 3 Pendiente, 4 Fallida (y otros: reversada, expirada…). */
function avm_res_pago_de(array $x): string {
    $cod = (int) ($x['x_cod_response'] ?? $x['x_cod_transaction_state'] ?? 0);
    $txt = strtolower((string) ($x['x_response'] ?? $x['x_transaction_state'] ?? ''));
    if ($cod === 1 || $txt === 'aceptada') return 'aceptada';
    if ($cod === 3 || $txt === 'pendiente') return 'pendiente';
    return 'rechazada';
}

/* ---------- Reservas ---------- */
function avm_res_por_token(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    avm_res_tabla();
    $st = avm_db()->prepare('SELECT * FROM avm_reservas WHERE tenant = ? AND token = ?'); $st->execute([avm_tid(), $token]);
    $r = $st->fetch(); if (!$r) return null;
    $r['data'] = json_decode((string) $r['data'], true) ?: [];
    return $r;
}
function avm_res_guardar(array $r, ?string $estado = null): void {
    $sql = 'UPDATE avm_reservas SET data = ?, ref_payco = ?' . ($estado ? ', estado = ?' : '') . ' WHERE id = ?';
    $p = [json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string) $r['ref_payco']];
    if ($estado) $p[] = $estado; $p[] = $r['id'];
    avm_db()->prepare($sql)->execute($p);
}
function avm_res_log(array &$r, string $txt): void { $r['data']['log'][] = [date('c'), $txt]; }

/**
 * Aplica el resultado de un pago a la reserva. $x son los campos x_ de ePayco (ya validados con la firma).
 * Si el pago es aceptado y el monto coincide, reserva en LiteAPI. Devuelve la reserva actualizada.
 */
function avm_res_procesar(array $r, array $x, string $via): array {
    $pago = avm_res_pago_de($x);
    $r['ref_payco'] = (string) ($x['x_ref_payco'] ?? $r['ref_payco']);
    $r['data']['pago'] = ['estado' => $pago, 'ref' => $r['ref_payco'], 'transaccion' => (string) ($x['x_transaction_id'] ?? ''), 'monto' => (string) ($x['x_amount'] ?? ''),
        'moneda' => (string) ($x['x_currency_code'] ?? ''), 'franquicia' => (string) ($x['x_franchise'] ?? ''), 'aprobacion' => (string) ($x['x_approval_code'] ?? ''),
        'motivo' => (string) ($x['x_response_reason_text'] ?? ''), 'prueba' => (string) ($x['x_test_request'] ?? ''), 'via' => $via, 'fecha' => date('c')];
    $cobro = (array) ($r['data']['cobro'] ?? []); $refs = array_column((array) ($r['data']['pagos'] ?? []), 'ref');
    // Pago del saldo de una reserva ya confirmada
    if (($cobro['tipo'] ?? '') === 'saldo' && in_array($r['estado'], ['confirmada', 'error_reserva', 'revisar'], true)) {
        if ($pago !== 'aceptada' || in_array($r['ref_payco'], $refs, true)) { avm_res_guardar($r); return $r; }
        if (abs((float) ($x['x_amount'] ?? 0) - (float) $cobro['cobrado']) > 1) { avm_res_log($r, 'Monto del saldo no coincide: ' . ($x['x_amount'] ?? '')); avm_res_guardar($r); return $r; }
        $r['data']['pagos'][] = ['tipo' => 'saldo', 'monto' => (int) $cobro['monto'], 'ref' => $r['ref_payco'], 'fecha' => date('c')];
        $r['data']['pagado'] = avm_res_pagado($r) + (int) $cobro['monto'];
        avm_res_log($r, "Saldo pagado ($via): {$cobro['monto']} COP, ref {$r['ref_payco']}");
        avm_res_guardar($r); return $r;
    }
    if (in_array($r['estado'], ['confirmada', 'error_reserva', 'reservando', 'cancelada'], true)) return $r; // ya se procesó
    if ($pago === 'pendiente') { avm_res_log($r, "Pago pendiente ($via)"); avm_res_guardar($r, 'pago_pendiente'); $r['estado'] = 'pago_pendiente'; return $r; }
    if ($pago !== 'aceptada') { avm_res_log($r, "Pago rechazado ($via): " . $r['data']['pago']['motivo']); avm_res_guardar($r, 'rechazada'); $r['estado'] = 'rechazada'; return $r; }
    // El monto pagado debe ser el de la reserva, en pesos
    if (abs((float) ($x['x_amount'] ?? 0) - (float) ($cobro['cobrado'] ?? $r['data']['cobroPrueba'] ?? $r['total_cop'])) > 1 || strtoupper((string) ($x['x_currency_code'] ?? '')) !== 'COP') {
        avm_res_log($r, 'Monto o moneda no coinciden: ' . ($x['x_amount'] ?? '') . ' ' . ($x['x_currency_code'] ?? '')); avm_res_guardar($r, 'revisar'); $r['estado'] = 'revisar'; return $r;
    }
    // Un solo proceso reserva: el que logra pasar la fila a "reservando"
    $st = avm_db()->prepare("UPDATE avm_reservas SET estado = 'reservando' WHERE id = ? AND estado IN ('pendiente_pago', 'pago_pendiente', 'rechazada', 'vencida')");
    $st->execute([$r['id']]);
    if ($st->rowCount() !== 1) return avm_res_por_token($r['token']) ?? $r;
    avm_res_log($r, "Pago aceptado ($via), ref {$r['ref_payco']}");
    $r['data']['pagos'][] = ['tipo' => $cobro['tipo'] ?? 'total', 'monto' => (int) ($cobro['monto'] ?? $r['total_cop']), 'ref' => $r['ref_payco'], 'fecha' => date('c')];
    $r['data']['pagado'] = (int) ($cobro['monto'] ?? $r['total_cop']);
    $ok = avm_res_book_hotel($r);
    $ok = avm_res_book_vuelo($r) && $ok; // se intentan los dos aunque falle el primero
    $estado = $ok ? 'confirmada' : 'error_reserva';
    avm_res_guardar($r, $estado); $r['estado'] = $estado;
    return $r;
}
/** Reserva el hotel en LiteAPI con su prebook (si falta). true si quedó reservado o no había hotel. */
function avm_res_book_hotel(array &$r): bool {
    $d = &$r['data']; $t = $d['titular']; $ok = true;
    if (!empty($d['hotel']['prebookId']) && empty($d['hotel']['booking'])) {
        unset($d['hotel']['error']);
        $guests = [];
        foreach ($d['huespedes'] as $i => $h) $guests[] = ['occupancyNumber' => $i + 1, 'firstName' => $h['nombre'], 'lastName' => $h['apellido'], 'email' => $t['correo']];
        $b = avm_res_lite('POST', 'book.liteapi.travel', '/rates/book', ['prebookId' => $d['hotel']['prebookId'], 'clientReference' => $r['numero'] . '-H',
            'holder' => ['firstName' => $t['nombre'], 'lastName' => $t['apellido'], 'email' => $t['correo'], 'phone' => $t['celular']],
            'guests' => $guests, 'payment' => ['method' => 'ACC_CREDIT_CARD'], 'metadata' => ['country' => 'CO', 'language' => 'es-CO', 'platform' => 'web']], 90);
        if ($b['ok'] && in_array(strtoupper((string) ($b['data']['status'] ?? '')), ['CONFIRMED', 'PENDING'], true)) {
            $d['hotel']['booking'] = ['id' => (string) ($b['data']['bookingId'] ?? ''), 'estado' => (string) ($b['data']['status'] ?? ''), 'codigoHotel' => (string) ($b['data']['hotelConfirmationCode'] ?? ''),
                'neto' => (float) ($b['data']['price'] ?? 0), 'sandbox' => $b['sandbox']];
            avm_res_log($r, 'Hotel reservado: ' . $d['hotel']['booking']['id']);
        } else { $ok = false; $d['hotel']['error'] = $b['ok'] ? 'Estado ' . ($b['data']['status'] ?? '') : avm_res_err_txt($b); avm_res_log($r, 'Hotel no reservado: ' . $d['hotel']['error']); }
    }
    unset($d);
    return $ok;
}
/** Reserva el vuelo en LiteAPI con su prebook (si falta). true si quedó reservado o no había vuelo. */
function avm_res_book_vuelo(array &$r): bool {
    $d = &$r['data']; $ok = true;
    if (!empty($d['vuelo']['prebookId']) && empty($d['vuelo']['booking'])) {
        unset($d['vuelo']['error']);
        $b = avm_res_lite('POST', 'api.liteapi.travel', '/flights/bookings/', ['prebookId' => $d['vuelo']['prebookId'], 'payment' => ['method' => $d['vuelo']['metodo'] ?? 'ACC_CREDIT_CARD'],
            'metadata' => ['country' => 'CO', 'language' => 'es-CO', 'platform' => 'web']], 90);
        $bk = (array) ($b['data']['booking'] ?? $b['data'] ?? []);
        $est = strtoupper((string) ($bk['status'] ?? ''));
        if ($b['ok'] && in_array($est, ['CONFIRMED', 'PENDING_CONFIRMATION', 'CREATED'], true)) {
            $pnr = [];
            foreach ((array) ($bk['order']['reference']['airlineBookings'] ?? []) as $ab) $pnr[] = trim(($ab['airlineCode'] ?? '') . ' ' . ($ab['airlinePnr'] ?? $ab['pnr'] ?? ''));
            $d['vuelo']['booking'] = ['id' => (string) ($bk['bookingId'] ?? ''), 'ref' => (string) ($bk['bookingRef'] ?? ''), 'estado' => $est, 'pnr' => implode(', ', array_filter($pnr)), 'sandbox' => $b['sandbox']];
            avm_res_log($r, 'Vuelo reservado: ' . $d['vuelo']['booking']['id']);
        } else { $ok = false; $d['vuelo']['error'] = $b['ok'] ? 'Estado ' . $est : avm_res_err_txt($b); avm_res_log($r, 'Vuelo no reservado: ' . $d['vuelo']['error']); }
    }
    unset($d);
    return $ok;
}
/**
 * Reintenta lo que no quedó reservado de una reserva ya pagada (estado error_reserva), sin volver a cobrar.
 * Solo sirve mientras el prebook siga vigente; si venció, LiteAPI responde con error y queda anotado.
 */
function avm_res_reintentar(array $r, string $quien): array {
    $st = avm_db()->prepare("UPDATE avm_reservas SET estado = 'reservando' WHERE id = ? AND estado = 'error_reserva'");
    $st->execute([$r['id']]);
    if ($st->rowCount() !== 1) return avm_res_por_token($r['token']) ?? $r;
    avm_res_log($r, "Reintento de la reserva ($quien)");
    $ok = avm_res_book_hotel($r);
    $ok = avm_res_book_vuelo($r) && $ok;
    $estado = $ok ? 'confirmada' : 'error_reserva';
    avm_res_guardar($r, $estado); $r['estado'] = $estado;
    return $r;
}

/** Lo que ve el viajero en la página de resultado (sin netos ni datos de pago sensibles). */
function avm_res_publica(array $r): array {
    $d = $r['data'];
    $item = fn($x) => $x ? array_filter(['titulo' => $x['titulo'] ?? '', 'detalle' => $x['detalle'] ?? '', 'total' => $x['total'] ?? 0,
        'reserva' => $x['booking']['id'] ?? '', 'codigo' => $x['booking']['codigoHotel'] ?? ($x['booking']['pnr'] ?? ''), 'ref' => $x['booking']['ref'] ?? '',
        'ok' => !empty($x['booking']), 'error' => !empty($x['error'])], fn($v) => $v !== '' && $v !== null) : null;
    return ['numero' => $r['numero'], 'estado' => $r['estado'], 'estadoTxt' => AVM_RES_ESTADOS[$r['estado']] ?? $r['estado'],
        'totalCop' => (int) $r['total_cop'], 'totalUsd' => (float) $r['total_usd'], 'trm' => (float) $r['trm'],
        'hotel' => $item($d['hotel'] ?? null), 'vuelo' => $item($d['vuelo'] ?? null),
        'extras' => array_map(fn($x) => ['nombre' => $x['nombre'], 'total' => $x['total'] ?? 0, 'cotizar' => empty($x['total'])], $d['extras'] ?? []),
        'titular' => ['nombre' => $d['titular']['nombre'] ?? '', 'correo' => $d['titular']['correo'] ?? ''],
        'pago' => isset($d['pago']) ? ['estado' => $d['pago']['estado'], 'ref' => $d['pago']['ref'], 'franquicia' => $d['pago']['franquicia'], 'motivo' => $d['pago']['motivo']] : null,
        'pruebas' => !empty($d['pruebas']), 'sandbox' => !empty($d['sandbox']), 'simulado' => !empty($d['simulado']), 'creada' => $r['created'],
        'pagado' => avm_res_pagado($r), 'saldo' => avm_res_saldo($r), 'plan' => $d['plan'] ?? null, 'cobro' => isset($d['cobro']) ? ['tipo' => $d['cobro']['tipo'], 'monto' => $d['cobro']['monto']] : null,
        'viaje' => $d['viaje'] ?? [], 'contacto' => ['correo' => $d['contacto']['correo'] ?? ($d['titular']['correo'] ?? ''), 'celular' => trim(($d['contacto']['prefijo'] ?? '57') . ' ' . ($d['contacto']['celular'] ?? ($d['titular']['celular'] ?? '')))],
        'itinerario' => [
            'hotel' => isset($d['hotel']) ? ['checkin' => $d['hotel']['checkin'] ?? '', 'checkout' => $d['hotel']['checkout'] ?? '', 'habitacion' => $d['hotel']['habitacion'] ?? '', 'regimen' => $d['hotel']['regimen'] ?? '',
                'reembolsable' => !empty($d['hotel']['reembolsable']), 'foto' => $d['hotel']['foto'] ?? '', 'estrellas' => $d['hotel']['estrellas'] ?? 0, 'cancelaDesde' => $d['plan']['cancelaDesde'] ?? '',
                'politica' => !empty($d['hotel']['reembolsable']) ? avm_res_politica($d['hotel'], (float) $r['trm'], avm_res_dias($d)) : []] : null,
            'vuelo' => isset($d['vuelo']) ? ['legs' => $d['vuelo']['legs'] ?? [], 'aerolinea' => $d['vuelo']['aerolinea'] ?? ''] : null,
            'pasajeros' => array_map(fn($p) => ['nombre' => trim(($p['nombre'] ?? '') . ' ' . ($p['apellido'] ?? '')), 'tipo' => $p['tipo'] ?? 'adulto',
                'doc' => ($p['tipoDoc'] ?? '') . ' ···' . substr((string) ($p['doc'] ?? ''), -3)], $d['pasajeros'] ?? []),
            'huespedes' => array_map(fn($h) => trim(($h['nombre'] ?? '') . ' ' . ($h['apellido'] ?? '')), $d['huespedes'] ?? []),
        ]];
}
