<?php
/**
 * Recuperar el acceso desde la consola del servidor (no funciona desde el navegador).
 *   sudo php /var/www/plataforma/herramientas/acceso.php             muestra los usuarios de cada agencia
 *   sudo php /var/www/plataforma/herramientas/acceso.php NUMERO      pide una contraseña nueva para ese usuario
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
