<?php
/**
 * Recuperar el acceso desde la consola del servidor (no funciona desde el navegador).
 *   sudo php /var/www/plataforma/herramientas/acceso.php             muestra los usuarios de cada agencia
 *   sudo php /var/www/plataforma/herramientas/acceso.php NUMERO      pide una contraseña nueva para ese usuario
 *   sudo php /var/www/plataforma/herramientas/acceso.php demo CORREO crea o renueva el acceso de ese correo en la agencia "demo",
 *                                                                     muestra una contraseña temporal y prueba el ingreso en el sitio
 * La contraseña se escribe oculta en la consola y solo se guarda cifrada (hash).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/produccion/public_html/api/_nucleo.php';

$pdo = avm_db();
$usuarios = $pdo->query("SELECT u.id, u.tenant, u.email, u.role, u.last_login, t.name AS agencia, t.slug
    FROM avm_users u LEFT JOIN avm_tenants t ON t.id = u.tenant ORDER BY u.tenant, u.email")->fetchAll();
$donde = fn(array $u): string => (int) $u['tenant'] === 0 ? 'Panel de dueño (plataforma.php)' : ($u['agencia'] ?? '?') . ' (' . ($u['slug'] ?? '?') . ')';

if (!isset($argv[1])) {
    foreach ($usuarios as $u) echo "{$u['id']} | " . $donde($u) . " | {$u['email']} | {$u['role']} | último ingreso: " . ($u['last_login'] ?: 'nunca') . PHP_EOL;
    echo PHP_EOL . 'Para cambiar una contraseña, repite el comando con el número del usuario al final.' . PHP_EOL;
    exit;
}

// Agencia + correo: contraseña temporal y prueba real en la página de ingreso
if (isset($argv[2])) {
    $t = avm_tenant_fila('slug', strtolower($argv[1]));
    $correo = strtolower(trim($argv[2]));
    if (!$t) { fwrite(STDERR, "No existe la agencia {$argv[1]}.\n"); exit(1); }
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "El correo no es válido.\n"); exit(1); }
    $letras = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789'; $c = '';
    for ($i = 0; $i < 16; $i++) $c .= $letras[random_int(0, strlen($letras) - 1)];
    $pdo->prepare("INSERT INTO avm_users (tenant, email, pass, role) VALUES (?, ?, ?, 'admin') ON DUPLICATE KEY UPDATE pass = VALUES(pass)")
        ->execute([$t['id'], $correo, password_hash($c, PASSWORD_DEFAULT)]);
    $pdo->exec('DELETE FROM avm_rate'); // quita la espera de 15 minutos
    $url = 'https://' . $t['slug'] . '.' . trim((string) (avm_config()['base_domain'] ?? ''), '.') . '/ingresar.php';
    echo "Agencia: {$t['name']}\nEntra en: $url\nCorreo: $correo\nContraseña temporal: $c\n\nProbando el ingreso...\n";
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 20]);
    $pag = (string) curl_exec($ch);
    if (!preg_match('/name="csrf" value="([a-f0-9]+)"/', $pag, $m)) { echo 'No pude abrir la página de ingreso desde el servidor. ' . curl_error($ch) . PHP_EOL; exit(1); }
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['correo' => $correo, 'clave' => $c, 'csrf' => $m[1]])]);
    $pag = (string) curl_exec($ch);
    if (preg_match('/^location:\s*\S*#(admin|counter)/mi', $pag, $m)) echo $m[1] === 'admin' ? "EL INGRESO FUNCIONA: entra al backoffice.\n" : "EL INGRESO FUNCIONA, pero este usuario es agente (counter), no administrador.\n";
    else echo 'EL INGRESO FALLÓ: ' . (preg_match('/class="err"[^>]*>([^<]+)/', $pag, $m) ? $m[1] : 'respuesta ' . curl_getinfo($ch, CURLINFO_HTTP_CODE)) . PHP_EOL;
    exit;
}

$u = null;
foreach ($usuarios as $x) if ((string) $x['id'] === $argv[1]) $u = $x;
if (!$u) { fwrite(STDERR, "No hay un usuario con ese número.\n"); exit(1); }
if (!stream_isatty(STDIN)) { fwrite(STDERR, "Ejecútalo en una consola interactiva.\n"); exit(1); }

$leer = function (string $texto): string {
    echo $texto;
    $linea = fgets(STDIN);
    echo PHP_EOL;
    return rtrim((string) $linea, "\r\n");
};
echo "Usuario: {$u['email']} · " . $donde($u) . PHP_EOL;
register_shutdown_function(fn() => shell_exec('stty echo < /dev/tty'));
shell_exec('stty -echo < /dev/tty');
$a = $leer('Contraseña nueva (mínimo 12 caracteres, no se ve al escribir): ');
$b = $leer('Repítela: ');
if (strlen($a) < 12) { fwrite(STDERR, "Debe tener al menos 12 caracteres. No se cambió nada.\n"); exit(1); }
if ($a !== $b) { fwrite(STDERR, "No coinciden. No se cambió nada.\n"); exit(1); }
$pdo->prepare('UPDATE avm_users SET pass = ? WHERE id = ?')->execute([password_hash($a, PASSWORD_DEFAULT), $u['id']]);
echo 'Contraseña cambiada.' . PHP_EOL;
