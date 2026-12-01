<?php
/**
 * Equipo de la agencia (solo administradores): administradores y agentes de counter.
 * GET                                        → { usuarios }
 * POST { op: "crear", nombre, correo, rol }  → { clave } (contraseña temporal, se muestra una sola vez)
 * POST { op: "clave", id }                   → { clave } (nueva contraseña temporal)
 * POST { op: "rol", id, rol } | { op: "borrar", id }
 */
require __DIR__ . '/_nucleo.php';
avm_tenant();
if (!avm_is_admin()) avm_fail(401, 'sesion');
$yo = (int) $_SESSION['admin_id'];
session_write_close();
$pdo = avm_db();
$lista = function () use ($pdo, $yo) {
    $st = $pdo->prepare('SELECT id, email, name, role, last_login FROM avm_users WHERE tenant = ? ORDER BY role, name, email'); $st->execute([avm_tid()]);
    return array_map(fn($r) => ['id' => (int) $r['id'], 'correo' => $r['email'], 'nombre' => $r['name'], 'rol' => $r['role'] === 'agente' ? 'agente' : 'admin',
        'ultimo' => $r['last_login'], 'yo' => (int) $r['id'] === $yo], $st->fetchAll());
};
if ($_SERVER['REQUEST_METHOD'] === 'GET') avm_json(['usuarios' => $lista()]);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
$req = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true);
if (!is_array($req)) avm_fail(400, 'json');
$op = (string) ($req['op'] ?? ''); $id = (int) ($req['id'] ?? 0);
$clave = fn() => rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'Ab'), '=');
$mio = function (int $id) use ($pdo): bool { $st = $pdo->prepare('SELECT COUNT(*) FROM avm_users WHERE id = ? AND tenant = ?'); $st->execute([$id, avm_tid()]); return (bool) $st->fetchColumn(); };

if ($op === 'crear') {
    $correo = strtolower(trim((string) ($req['correo'] ?? ''))); $nombre = mb_substr(trim((string) ($req['nombre'] ?? '')), 0, 120);
    $rol = ($req['rol'] ?? '') === 'admin' ? 'admin' : 'agente';
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || $nombre === '') avm_json(['error' => 'Escribe el nombre y un correo válido.'], 400);
    $c = $clave();
    try { $pdo->prepare('INSERT INTO avm_users (tenant, email, pass, role, name) VALUES (?, ?, ?, ?, ?)')->execute([avm_tid(), $correo, password_hash($c, PASSWORD_DEFAULT), $rol, $nombre]); }
    catch (PDOException $e) { avm_json(['error' => 'Ese correo ya tiene usuario en esta agencia.'], 409); }
    avm_json(['ok' => true, 'clave' => $c, 'correo' => $correo, 'usuarios' => $lista()]);
}
if (!$id || !$mio($id)) avm_fail(404, 'usuario');
if ($op === 'clave') {
    $c = $clave();
    $pdo->prepare('UPDATE avm_users SET pass = ? WHERE id = ?')->execute([password_hash($c, PASSWORD_DEFAULT), $id]);
    avm_json(['ok' => true, 'clave' => $c, 'usuarios' => $lista()]);
}
if ($id === $yo) avm_json(['error' => 'No puedes cambiar tu propio rol ni borrarte.'], 400);
if ($op === 'rol') {
    $pdo->prepare('UPDATE avm_users SET role = ? WHERE id = ?')->execute([($req['rol'] ?? '') === 'admin' ? 'admin' : 'agente', $id]);
    avm_json(['ok' => true, 'usuarios' => $lista()]);
}
if ($op === 'borrar') {
    $pdo->prepare('DELETE FROM avm_users WHERE id = ? AND tenant = ?')->execute([$id, avm_tid()]);
    avm_json(['ok' => true, 'usuarios' => $lista()]);
}
avm_fail(400, 'op');
