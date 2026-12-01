<?php
/**
 * Cotizaciones del counter: tabla, historial y seguimiento (lo usan api/cotizaciones.php y cotizacion.php).
 * Cada cotización guarda su historial (creada, enviada por WhatsApp, vista por el cliente, pidió reservar,
 * seguimiento, venta…) para que todo lo que pasa con el cliente quede registrado en el sistema.
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_cotizaciones.php') { http_response_code(404); exit; }

const AVM_COT_ESTADOS = ['borrador' => 'Borrador', 'enviada' => 'Enviada', 'aceptada' => 'Aceptada', 'reservada' => 'Vendida', 'perdida' => 'Perdida'];
const AVM_COT_ABIERTAS = ['borrador', 'enviada', 'aceptada'];

function avm_cot_tabla(): void {
    static $ok = false; if ($ok) return;
    $pdo = avm_db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS avm_cotizaciones (
        id INT AUTO_INCREMENT PRIMARY KEY, tenant INT NOT NULL, numero VARCHAR(24) NOT NULL, token CHAR(32) NOT NULL UNIQUE, agente INT NOT NULL DEFAULT 0,
        agente_nombre VARCHAR(120) NOT NULL DEFAULT '', cliente VARCHAR(160) NOT NULL DEFAULT '', celular VARCHAR(30) NOT NULL DEFAULT '', correo VARCHAR(190) NOT NULL DEFAULT '',
        resumen VARCHAR(255) NOT NULL DEFAULT '', total_usd DECIMAL(12,2) NOT NULL DEFAULT 0, total_cop BIGINT NOT NULL DEFAULT 0, estado VARCHAR(20) NOT NULL DEFAULT 'enviada',
        origen VARCHAR(20) NOT NULL DEFAULT 'counter', vistas INT NOT NULL DEFAULT 0, vista_at DATETIME NULL, seguir DATE NULL,
        venta_cop BIGINT NOT NULL DEFAULT 0, venta_at DATETIME NULL,
        data LONGTEXT NULL, created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY tn (tenant, numero), KEY ta (tenant, agente), KEY ts (tenant, seguir)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ok = true;
}
function avm_cot_por_token(string $tok): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $tok)) return null;
    avm_cot_tabla();
    $st = avm_db()->prepare('SELECT * FROM avm_cotizaciones WHERE tenant = ? AND token = ?'); $st->execute([avm_tid(), $tok]);
    return $st->fetch() ?: null;
}
/** Agrega un evento al historial de la cotización (máximo 150) y, si se indica, cambia columnas. */
function avm_cot_evento(array $r, string $tipo, string $texto, string $quien = '', array $set = []): void {
    $d = json_decode((string) $r['data'], true) ?: [];
    $d['historial'][] = ['t' => date('c'), 'tipo' => $tipo, 'texto' => mb_substr($texto, 0, 300), 'quien' => mb_substr($quien, 0, 120)];
    $d['historial'] = array_slice($d['historial'], -150);
    $cols = ['data = ?']; $p = [json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    foreach ($set as $k => $v) { if (!preg_match('/^[a-z_]{2,20}$/', $k)) continue; $cols[] = "$k = ?"; $p[] = $v; }
    $p[] = $r['id'];
    avm_db()->prepare('UPDATE avm_cotizaciones SET ' . implode(', ', $cols) . ' WHERE id = ?')->execute($p);
}
/** Fecha de seguimiento: hoy + n días (hábiles simples: si cae domingo, pasa al lunes). */
function avm_cot_seguir(int $dias): string {
    $t = strtotime("+$dias day");
    if (date('w', $t) === '0') $t += 86400;
    return date('Y-m-d', $t);
}
