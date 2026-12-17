<?php
/**
 * Perfil de la persona del equipo con sesión (administrador o agente): cada quien solo cambia el suyo.
 * GET  ?foto=<id de usuario>                              → su foto (solo para el equipo de la misma agencia)
 * POST { op: "datos", nombre, cargo, celular }            → { usuario }
 * POST { op: "ajustes", inicio }                          → { usuario } (qué se abre al ingresar)
 * POST { op: "foto", data } | { op: "quitar_foto" }       → { usuario }
 * POST { op: "clave", actual, nueva }                     → cambia la contraseña (pide la actual)
 */
require __DIR__ . '/_nucleo.php';
avm_tenant();
$u = avm_usuario();
if (!$u) avm_fail(401, 'sesion');
$pdo = avm_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    session_write_close();
    if (!isset($_GET['foto'])) avm_json(['usuario' => $u]);
    $st = $pdo->prepare('SELECT foto FROM avm_users WHERE id = ? AND tenant = ?'); $st->execute([(int) $_GET['foto'], avm_tid()]);
    if (!preg_match('#^data:(image/(?:png|jpeg|webp));base64,(.+)$#s', (string) $st->fetchColumn(), $m) || ($bin = base64_decode($m[2], true)) === false) { http_response_code(404); exit; }
    header('Content-Type: ' . $m[1]);
    header('Cache-Control: private, max-age=31536000, immutable'); // la dirección cambia (v=) cuando cambia la foto
    header('X-Content-Type-Options: nosniff');
    echo $bin; exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') avm_fail(405, 'metodo');
avm_check_origin();
$req = json_decode((string) file_get_contents('php://input', false, null, 0, 400000), true);
if (!is_array($req)) avm_fail(400, 'json');
$op = (string) ($req['op'] ?? ''); $id = $u['id'];
$txt = fn($v, int $n) => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $n);
$st = $pdo->prepare('SELECT perfil FROM avm_users WHERE id = ?'); $st->execute([$id]);
$perfil = json_decode((string) $st->fetchColumn(), true) ?: [];
$guardar = function (array $p) use ($pdo, $id) { $pdo->prepare('UPDATE avm_users SET perfil = ? WHERE id = ?')->execute([json_encode((object) $p, JSON_UNESCAPED_UNICODE), $id]); };
$listo = fn() => avm_json(['ok' => true, 'usuario' => avm_usuario(true)]);

if ($op === 'clave') {
    $k = substr(hash('sha256', 'clave|' . $id), 0, 40);
    $n = $pdo->prepare('SELECT COUNT(*) FROM avm_rate WHERE k = ? AND t > ?'); $n->execute([$k, time() - 900]);
    if ((int) $n->fetchColumn() >= 5) avm_json(['error' => 'Demasiados intentos. Espera 15 minutos.'], 429);
    $st = $pdo->prepare('SELECT pass FROM avm_users WHERE id = ?'); $st->execute([$id]);
    $actual = is_string($req['actual'] ?? null) ? $req['actual'] : ''; $nueva = is_string($req['nueva'] ?? null) ? $req['nueva'] : '';
    if (!password_verify($actual, (string) $st->fetchColumn())) {
        $pdo->prepare('INSERT INTO avm_rate (k, t) VALUES (?, ?)')->execute([$k, time()]);
        avm_json(['error' => 'La contraseña actual no es correcta.'], 400);
    }
    if (mb_strlen($nueva) < 10) avm_json(['error' => 'La contraseña nueva debe tener al menos 10 caracteres.'], 400);
    if (strlen($nueva) > 72) avm_json(['error' => 'La contraseña nueva es demasiado larga (máximo 72 caracteres).'], 400);
    if ($nueva === $actual) avm_json(['error' => 'La contraseña nueva debe ser distinta de la actual.'], 400);
    $pdo->prepare('UPDATE avm_users SET pass = ? WHERE id = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), $id]);
    session_regenerate_id(true); session_write_close();
    $listo();
}
session_write_close();
if ($op === 'datos') {
    $nombre = $txt($req['nombre'] ?? '', 120);
    if ($nombre === '') avm_json(['error' => 'Escribe tu nombre.'], 400);
    $cel = $txt($req['celular'] ?? '', 30);
    if ($cel !== '' && !preg_match('/^\+?[\d\s()-]{7,30}$/', $cel)) avm_json(['error' => 'Revisa el celular: solo números, espacios y +.'], 400);
    $pdo->prepare('UPDATE avm_users SET name = ? WHERE id = ?')->execute([$nombre, $id]);
    $guardar(['cargo' => $txt($req['cargo'] ?? '', 60), 'celular' => $cel] + $perfil);
    // Sus cotizaciones anteriores quedan a su nombre nuevo en las listas del equipo
    try { $pdo->prepare('UPDATE avm_cotizaciones SET agente_nombre = ?, updated = updated WHERE tenant = ? AND agente = ?')->execute([$nombre, avm_tid(), $id]); } catch (PDOException $e) {}
    $listo();
}
if ($op === 'ajustes') {
    $ini = (string) ($req['inicio'] ?? '');
    if (!in_array($ini, $u['rol'] === 'admin' ? ['admin', 'counter', 'buscar'] : ['counter', 'buscar'], true)) avm_fail(400, 'inicio');
    $guardar(['inicio' => $ini] + $perfil);
    $listo();
}
if ($op === 'foto') {
    $d = is_string($req['data'] ?? null) ? $req['data'] : '';
    $bin = strlen($d) <= 200000 && preg_match('#^data:image/(?:png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $d, $m) ? base64_decode($m[1], true) : false;
    $info = $bin ? @getimagesizefromstring($bin) : false;
    if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true) || $info[0] > 1024 || $info[1] > 1024) avm_json(['error' => 'No se pudo leer la foto. Prueba con otra en JPG, PNG o WebP.'], 400);
    $pdo->prepare('UPDATE avm_users SET foto = ? WHERE id = ?')->execute([$d, $id]);
    $guardar(['fotoV' => substr(md5($d), 0, 8)] + $perfil);
    $listo();
}
if ($op === 'quitar_foto') {
    $pdo->prepare('UPDATE avm_users SET foto = NULL WHERE id = ?')->execute([$id]);
    unset($perfil['fotoV']); $guardar($perfil);
    $listo();
}
avm_fail(400, 'op');
