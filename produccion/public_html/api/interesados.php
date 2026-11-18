<?php
/**
 * Formulario de la landing comercial (dirección principal de la plataforma).
 * Guarda el interesado en avm_interesados y, si hay 'ventas_email' en avm-config.php, avisa por correo con el Resend de la plataforma.
 */
require __DIR__ . '/_nucleo.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
if (avm_tenant_opt()) avm_fail(404, 'no');

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) avm_fail(400, 'datos');
if (trim((string) ($in['web'] ?? '')) !== '') avm_json(['ok' => true]); // trampa para robots

$t = fn(string $k, int $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($in[$k] ?? ''))), 0, $n);
$d = [
    'nombre' => $t('nombre', 120), 'agencia' => $t('agencia', 160), 'tipo' => in_array($in['tipo'] ?? '', ['minorista', 'mayorista', 'otro'], true) ? $in['tipo'] : 'otro',
    'ciudad' => $t('ciudad', 80), 'whatsapp' => $t('whatsapp', 30), 'correo' => strtolower($t('correo', 160)),
    'mensaje' => mb_substr(trim((string) ($in['mensaje'] ?? '')), 0, 1500), 'plan' => $t('plan', 60),
    'pagina' => in_array($in['pagina'] ?? '', ['inicio', 'agencias', 'mayoristas'], true) ? $in['pagina'] : 'inicio', 'utm' => $t('utm', 200),
];
if ($d['nombre'] === '' || $d['agencia'] === '' || strlen(preg_replace('/\D/', '', $d['whatsapp'])) < 7 || !filter_var($d['correo'], FILTER_VALIDATE_EMAIL) || empty($in['acepta']))
    avm_fail(422, 'campos');

$pdo = avm_db();
$pdo->exec("CREATE TABLE IF NOT EXISTS avm_interesados (
    id INT AUTO_INCREMENT PRIMARY KEY, created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, tipo VARCHAR(20) NOT NULL, nombre VARCHAR(120) NOT NULL,
    agencia VARCHAR(160) NOT NULL, ciudad VARCHAR(80) NOT NULL DEFAULT '', whatsapp VARCHAR(30) NOT NULL, correo VARCHAR(160) NOT NULL,
    mensaje TEXT NULL, plan VARCHAR(60) NOT NULL DEFAULT '', pagina VARCHAR(20) NOT NULL DEFAULT '', utm VARCHAR(200) NOT NULL DEFAULT '',
    estado VARCHAR(20) NOT NULL DEFAULT 'nuevo', KEY creado (created)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec('CREATE TABLE IF NOT EXISTS avm_rate (k VARCHAR(80) NOT NULL, t INT NOT NULL, KEY kt (k, t)) ENGINE=InnoDB');

// Máximo 4 envíos cada 15 minutos por conexión
$ip = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|landing'), 0, 40);
$pdo->prepare('DELETE FROM avm_rate WHERE t < ?')->execute([time() - 900]);
$n = $pdo->prepare('SELECT COUNT(*) FROM avm_rate WHERE k = ? AND t > ?'); $n->execute([$ip, time() - 900]);
if ((int) $n->fetchColumn() >= 4) avm_fail(429, 'limite');
$pdo->prepare('INSERT INTO avm_rate (k, t) VALUES (?, ?)')->execute([$ip, time()]);

$pdo->prepare('INSERT INTO avm_interesados (tipo, nombre, agencia, ciudad, whatsapp, correo, mensaje, plan, pagina, utm) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$d['tipo'], $d['nombre'], $d['agencia'], $d['ciudad'], $d['whatsapp'], $d['correo'], $d['mensaje'], $d['plan'], $d['pagina'], $d['utm']]);

// Aviso al equipo comercial
$c = avm_config();
$para = trim((string) ($c['ventas_email'] ?? ''));
if ($para !== '' && !empty($c['resend_key']) && !empty($c['mail_from']) && function_exists('curl_init')) {
    $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $tipo = ['minorista' => 'Agencia minorista', 'mayorista' => 'Mayorista u operador', 'otro' => 'Otro'][$d['tipo']];
    $filas = '';
    foreach (['Tipo' => $tipo, 'Nombre' => $d['nombre'], 'Empresa' => $d['agencia'], 'Ciudad' => $d['ciudad'], 'WhatsApp' => $d['whatsapp'], 'Correo' => $d['correo'], 'Plan' => $d['plan'], 'Página' => $d['pagina'], 'Mensaje' => $d['mensaje']] as $k => $v)
        if ($v !== '') $filas .= '<tr><td style="padding:6px 12px 6px 0;color:#5B636B">' . $k . '</td><td style="padding:6px 0"><b>' . nl2br($e($v)) . '</b></td></tr>';
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $c['resend_key'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['from' => $c['mail_from'], 'to' => [$para], 'reply_to' => $d['correo'],
            'subject' => 'Nuevo interesado: ' . $d['agencia'] . ' (' . $tipo . ')',
            'html' => '<div style="font:15px/1.5 system-ui,sans-serif;color:#12161B"><h2 style="margin:0 0 12px">Nuevo interesado en la landing</h2><table>' . $filas . '</table></div>'], JSON_UNESCAPED_UNICODE)]);
    curl_exec($ch);
    curl_close($ch);
}
avm_json(['ok' => true]);
