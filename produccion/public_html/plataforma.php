<?php
/**
 * Panel de la plataforma (dueño del sistema): crea agencias, sus dominios, su administrador inicial,
 * sus llaves de proveedores y su estado (activa o suspendida).
 * ?salir=1 cierra la sesión.
 */
require __DIR__ . '/api/_nucleo.php';
avm_session();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$pdo = avm_db();
$nombreP = avm_plataforma_nombre();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrfOk = fn() => hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));
$aviso = ''; $error = ''; $claveNueva = null;

if (isset($_GET['salir'])) { unset($_SESSION['super_id']); header('Location: plataforma.php'); exit; }

/* ---------- Ingreso ---------- */
if (!avm_is_super()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ip = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|super'), 0, 40);
        $pdo->prepare('DELETE FROM avm_rate WHERE t < ?')->execute([time() - 900]);
        $n = $pdo->prepare('SELECT COUNT(*) FROM avm_rate WHERE k = ? AND t > ?'); $n->execute([$ip, time() - 900]);
        if (!$csrfOk()) $error = 'La página expiró. Intenta de nuevo.';
        elseif ((int) $n->fetchColumn() >= 5) $error = 'Demasiados intentos. Espera 15 minutos.';
        else {
            $st = $pdo->prepare("SELECT id, pass FROM avm_users WHERE tenant = 0 AND role = 'super' AND email = ?");
            $st->execute([strtolower(trim((string) ($_POST['correo'] ?? '')))]);
            $u = $st->fetch();
            if ($u && password_verify((string) ($_POST['clave'] ?? ''), $u['pass'])) {
                session_regenerate_id(true); $_SESSION['super_id'] = (int) $u['id'];
                $pdo->prepare('UPDATE avm_users SET last_login = NOW() WHERE id = ?')->execute([$u['id']]);
                header('Location: plataforma.php'); exit;
            }
            $pdo->prepare('INSERT INTO avm_rate (k, t) VALUES (?, ?)')->execute([$ip, time()]);
            $error = 'Correo o contraseña incorrectos.';
        }
    }
    $vista = 'ingreso';
} else {
    $vista = isset($_GET['t']) ? 'agencia' : 'lista';
    /* ---------- Registro de llamadas a LiteAPI: lectura y descarga en CSV ---------- */
    $liteLog = function (int $dias, string $ent = ''): array {
        $out = [];
        for ($i = $dias - 1; $i >= 0; $i--) {
            $f = dirname(__DIR__) . '/avm-logs/liteapi-' . gmdate('Y-m-d', time() - $i * 86400) . '.jsonl';
            if (!is_file($f)) continue;
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ln) { $r = json_decode($ln, true); if (is_array($r) && ($ent === '' || ($r['entorno'] ?? '') === $ent)) $out[] = $r; }
        }
        return $out;
    };
    if (($_GET['v'] ?? '') === 'liteapi' && isset($_GET['csv'])) {
        $dias = max(1, min(30, (int) ($_GET['dias'] ?? 7)));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="liteapi-llamadas-' . gmdate('Ymd') . '.csv"');
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
        $cols = ['ts', 'entorno', 'agencia', 'metodo', 'endpoint', 'http', 'ms', 'primera_ms', 'lotes', 'vuelos', 'bytes', 'err_code', 'err', 'req_id', 'consulta', 'host'];
        fputcsv($o, ['Fecha y hora (UTC)', 'Entorno', 'Agencia', 'Método', 'Endpoint', 'HTTP', 'Tiempo (ms)', 'Primera tanda (ms)', 'Tandas', 'Vuelos', 'Bytes', 'Código de error', 'Error', 'Request ID', 'Consulta', 'Host']);
        foreach ($liteLog($dias, (string) ($_GET['ent'] ?? '')) as $r) fputcsv($o, array_map(fn($c) => is_scalar($r[$c] ?? '') ? (string) ($r[$c] ?? '') : json_encode($r[$c]), $cols));
        exit;
    }
    /* ---------- Acciones ---------- */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$csrfOk()) $error = 'La página expiró. Intenta de nuevo.';
        else try {
            $op = (string) ($_POST['op'] ?? '');
            $slug = strtolower(trim((string) ($_POST['slug'] ?? '')));
            $doms = implode(',', array_filter(array_map(fn($d) => preg_replace('/^www\./', '', strtolower(trim($d))), preg_split('/[\s,]+/', (string) ($_POST['domains'] ?? ''))),
                fn($d) => preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d)));
            if ($op === 'crear') {
                $nombre = trim((string) ($_POST['name'] ?? ''));
                $correo = strtolower(trim((string) ($_POST['admin'] ?? '')));
                if ($nombre === '' || !preg_match('/^[a-z0-9][a-z0-9-]{1,58}[a-z0-9]$/', $slug)) throw new RuntimeException('Escribe el nombre y un subdominio válido (minúsculas, números y guiones).');
                if (in_array($slug, ['www', 'api', 'admin', 'plataforma', 'mail', 'app'], true)) throw new RuntimeException('Ese subdominio está reservado.');
                if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Escribe el correo del administrador de la agencia.');
                $cfg = !empty($_POST['liteapi_demo']) ? ['liteapi_demo' => true] : [];
                $pdo->prepare("INSERT INTO avm_tenants (slug, name, domains, estado, plan, config) VALUES (?, ?, ?, 'activa', ?, ?)")
                    ->execute([$slug, $nombre, $doms, (string) ($_POST['plan'] ?? 'demo') === 'cliente' ? 'cliente' : 'demo', json_encode((object) $cfg)]);
                $tid = (int) $pdo->lastInsertId();
                $n = avm_sembrar($tid);
                // Nombre de la marca en el contenido de la agencia
                avm_use_tenant(avm_tenant_fila('id', (string) $tid));
                $c = avm_get('site/content') ?? [];
                $c['brand'] = array_merge((array) ($c['brand'] ?? []), ['name' => $nombre]);
                $c['contact'] = array_merge((array) ($c['contact'] ?? []), ['email' => $correo, 'notify' => [$correo]]);
                avm_put('site/content', $c);
                avm_use_tenant(null);
                $claveNueva = [$correo, rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Ab'), '=')];
                $pdo->prepare("INSERT INTO avm_users (tenant, email, pass, role) VALUES (?, ?, ?, 'admin')")->execute([$tid, $correo, password_hash($claveNueva[1], PASSWORD_DEFAULT)]);
                $aviso = "Agencia creada con $n documentos de contenido inicial.";
                $_GET['t'] = $tid; $vista = 'agencia';
            } elseif ($op === 'interesado') {
                $est = (string) ($_POST['estado'] ?? '');
                if (!in_array($est, ['nuevo', 'contactado', 'demo', 'propuesta', 'cliente', 'descartado'], true)) throw new RuntimeException('Estado no válido.');
                $pdo->prepare('UPDATE avm_interesados SET estado = ? WHERE id = ?')->execute([$est, (int) ($_POST['id'] ?? 0)]);
                $aviso = 'Interesado actualizado.';
            } elseif ($op === 'sembrar') {
                $t = avm_tenant_fila('id', (string) (int) ($_POST['id'] ?? 0));
                if (!$t) throw new RuntimeException('La agencia no existe.');
                $n = avm_sembrar((int) $t['id']); // solo agrega lo que falta: no pisa lo que la agencia ya editó
                $aviso = $n ? "Se agregaron $n elementos de ejemplo (actividades, traslados y contenido que faltaban)." : 'La agencia ya tenía todo el contenido de ejemplo.';
                $_GET['t'] = $t['id']; $vista = 'agencia';
            } elseif ($op === 'guardar' || $op === 'clave') {
                $t = avm_tenant_fila('id', (string) (int) ($_POST['id'] ?? 0));
                if (!$t) throw new RuntimeException('La agencia no existe.');
                if ($op === 'clave') {
                    $correo = strtolower(trim((string) ($_POST['admin'] ?? '')));
                    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Escribe un correo válido.');
                    $claveNueva = [$correo, rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Ab'), '=')];
                    $pdo->prepare("INSERT INTO avm_users (tenant, email, pass, role) VALUES (?, ?, ?, 'admin') ON DUPLICATE KEY UPDATE pass = VALUES(pass)")
                        ->execute([$t['id'], $correo, password_hash($claveNueva[1], PASSWORD_DEFAULT)]);
                    $aviso = 'Contraseña creada. Compártela con la agencia por un canal seguro; no se vuelve a mostrar.';
                } else {
                    $pdo->prepare('UPDATE avm_tenants SET name = ?, domains = ?, estado = ?, plan = ? WHERE id = ?')->execute([
                        trim((string) ($_POST['name'] ?? '')) ?: $t['name'], $doms, ($_POST['estado'] ?? '') === 'suspendida' ? 'suspendida' : 'activa',
                        ($_POST['plan'] ?? '') === 'cliente' ? 'cliente' : 'demo', $t['id']]);
                    avm_use_tenant($t);
                    $vals = ['liteapi_demo' => !empty($_POST['liteapi_demo']) ? true : null, 'reservas_reales' => !empty($_POST['reservas_reales']) ? true : null, 'mail_from' => trim((string) ($_POST['mail_from'] ?? '')), 'mail_reply_to' => trim((string) ($_POST['mail_reply_to'] ?? ''))];
                    foreach (['liteapi_key', 'resend_key'] as $k) {
                        if (!empty($_POST['borrar_' . $k])) $vals[$k] = '';
                        elseif (trim((string) ($_POST[$k] ?? '')) !== '') $vals[$k] = trim((string) $_POST[$k]);
                    }
                    avm_cfg_guardar($vals);
                    avm_use_tenant(null);
                    $aviso = 'Cambios guardados.';
                }
                $_GET['t'] = $t['id']; $vista = 'agencia';
            }
        } catch (PDOException $ex) {
            $error = str_contains($ex->getMessage(), 'Duplicate') ? 'Ese subdominio o correo ya existe.' : 'Error de base de datos: ' . $ex->getMessage();
        } catch (RuntimeException $ex) { $error = $ex->getMessage(); }
    }
}
$csrf = $e($_SESSION['csrf']);
$base = trim((string) (avm_config()['base_domain'] ?? ''), '.');
$tipos = ['minorista' => 'Agencia', 'mayorista' => 'Mayorista', 'otro' => 'Otro'];
$estados = ['nuevo' => 'Nuevo', 'contactado' => 'Contactado', 'demo' => 'Demo hecha', 'propuesta' => 'Propuesta enviada', 'cliente' => 'Cliente', 'descartado' => 'Descartado'];
/** IP pública del servidor: la de la dirección base (o la de esta dirección), para revisar a dónde apuntan los dominios. */
$ipServidor = (function () use ($base) {
    $h = $base ?: preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    $ip = $h ? gethostbyname($h) : '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
})();
/** Marca de una agencia (color, inicial y logo) para las tarjetas. */
$marcaDe = function (array $t): array {
    avm_use_tenant($t); $b = avm_marca(); avm_use_tenant(null);
    $ref = (string) (($b['icon'] ?? '') ?: ($b['logo'] ?? ''));
    return ['color' => avm_hex((string) ($b['accent'] ?? ''), '#BBCF26'), 'ini' => mb_strtoupper(mb_substr(trim((string) $t['name']) ?: '?', 0, 1)),
        'img' => $ref !== '' ? avm_tenant_url($t) . '/api/marca.php?img=icon&v=' . substr(md5($ref), 0, 8) : ''];
};
$avatar = fn(array $m) => '<span class="ava" style="--c:' . $e($m['color']) . '">' . ($m['img'] ? '<img src="' . $e($m['img']) . '" alt="" loading="lazy" onerror="this.remove()">' : '') . '<b>' . $e($m['ini']) . '</b></span>';
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Panel · <?= $e($nombreP) ?></title>
<style>
:root{--ink:#14181d;--muted:#5d6670;--line:#e2e5e8;--paper:#f4f5f2;--card:#fff;--soft:#eef0f2;--signal:#BBCF26;--signal-ink:#14181d;--danger:#B4372B;--ok:#1F8A55;--warn:#A86A00;--side:#12161B;--side-ink:#e9ecef;--side-muted:#8c96a0}
@media (prefers-color-scheme:dark){:root{--ink:#eef1ee;--muted:#a3abb3;--line:#2a3138;--paper:#0f1317;--card:#161b20;--soft:#1d2329;--danger:#E06A5C;--ok:#4CC08A;--warn:#E0A53C;--side:#0b0e11}}
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;background:var(--paper);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:inherit}
h1{font-size:26px;line-height:1.2;margin:0;letter-spacing:-.01em}h2{font-size:17px;margin:0}h3{font-size:15px;margin:0}
.muted{color:var(--muted);font-size:13px}.err{color:var(--danger)}.ok{color:var(--ok)}
/* Estructura: barra lateral + contenido */
.app{display:grid;grid-template-columns:240px minmax(0,1fr);min-height:100vh}
.side{background:var(--side);color:var(--side-ink);padding:22px 14px;display:flex;flex-direction:column;gap:22px;position:sticky;top:0;height:100vh}
.brand{display:flex;align-items:center;gap:10px;padding:0 8px;text-decoration:none}
.brand i{width:30px;height:30px;border-radius:9px;background:var(--signal);display:grid;place-items:center;color:var(--signal-ink);font:800 15px/1 inherit;font-style:normal}
.brand b{font-size:15px}.brand small{display:block;color:var(--side-muted);font-size:11.5px;font-weight:500}
.nav{display:grid;gap:2px}
.nav a{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:10px;text-decoration:none;color:var(--side-muted);font-weight:600;font-size:14px}
.nav a:hover{background:rgba(255,255,255,.06);color:var(--side-ink)}
.nav a[aria-current="page"]{background:rgba(255,255,255,.09);color:var(--side-ink)}
.nav svg{width:18px;height:18px;flex:none}
.nav .n{margin-left:auto;font-size:11.5px;background:var(--signal);color:var(--signal-ink);border-radius:999px;padding:1px 7px}
.side .foot{margin-top:auto;display:grid;gap:4px;padding:0 4px}
.side .foot a{color:var(--side-muted);font-size:13px;text-decoration:none;padding:6px 8px;border-radius:8px}.side .foot a:hover{color:var(--side-ink)}
main{padding:28px clamp(16px,3vw,40px) 70px;display:grid;gap:22px;align-content:start;max-width:1180px;width:100%}
.head{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap}
.head p{margin:4px 0 0}
/* Piezas */
.card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:22px}
.card>.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}
.kpi{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px 18px;text-decoration:none;display:grid;gap:2px}
.kpi span{font-size:12.5px;color:var(--muted);font-weight:600}.kpi b{font-size:28px;letter-spacing:-.02em;line-height:1.15}.kpi small{color:var(--muted);font-size:12px}
a.kpi:hover{border-color:var(--ink)}
button,.btn{font:600 14px/1 inherit;padding:11px 16px;border:1px solid transparent;border-radius:10px;background:var(--ink);color:var(--paper);cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px;white-space:nowrap}
.btn.ghost{background:transparent;color:var(--ink);border-color:var(--line)}.btn.ghost:hover{border-color:var(--ink)}
.btn.sm{padding:8px 12px;font-size:13px}
.btn.accent{background:var(--signal);color:var(--signal-ink)}
label{display:grid;gap:6px;font-size:13px;font-weight:600}
input,select,textarea{font:inherit;padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);width:100%}
input:focus,select:focus{outline:2px solid color-mix(in srgb,var(--signal) 70%,transparent);outline-offset:1px;border-color:transparent}
input:disabled{background:var(--soft);color:var(--muted)}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}
.chk{display:flex;gap:8px;align-items:center;font-weight:500}.chk input{width:auto}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.tag{font-size:12px;font-weight:600;padding:3px 9px;border-radius:999px;background:var(--soft);color:var(--muted);white-space:nowrap}
.tag.on{background:color-mix(in srgb,var(--ok) 15%,transparent);color:var(--ok)}
.tag.off{background:color-mix(in srgb,var(--danger) 14%,transparent);color:var(--danger)}
.tag.warn{background:color-mix(in srgb,var(--warn) 16%,transparent);color:var(--warn)}
.tag.cli{background:color-mix(in srgb,var(--signal) 30%,transparent);color:var(--ink)}
.alert{border-radius:12px;padding:12px 16px;font-weight:600}
.alert.ok{background:color-mix(in srgb,var(--ok) 12%,transparent)}.alert.err{background:color-mix(in srgb,var(--danger) 12%,transparent)}
.clave{background:var(--soft);border-radius:12px;padding:14px;font:600 15px/1.6 ui-monospace,Consolas,monospace;word-break:break-all}
.sec{border-top:1px solid var(--line);margin-top:22px;padding-top:20px}
.sec>h3{margin-bottom:4px}.sec>.muted{margin:0 0 14px}
/* Agencias */
.ags{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px}
.ag{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:18px;display:grid;gap:14px;position:relative}
.ag:hover{border-color:color-mix(in srgb,var(--ink) 35%,var(--line))}
.ag .who{display:flex;gap:12px;align-items:center;min-width:0}
.ag .who div{min-width:0}.ag .who b{display:block;font-size:15.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ag .url{font-size:12.5px;color:var(--muted);text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:block}
.ag .url:hover{color:var(--ink);text-decoration:underline}
.ag .meta{display:flex;gap:6px;flex-wrap:wrap}
.ag .nums{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.ag .nums div{background:var(--soft);border-radius:10px;padding:8px 10px}.ag .nums b{display:block;font-size:17px}.ag .nums span{font-size:11.5px;color:var(--muted);font-weight:600}
.ag .acts{display:flex;gap:8px}.ag .acts .btn{flex:1;justify-content:center}
.ava{--c:#BBCF26;width:42px;height:42px;border-radius:12px;background:color-mix(in srgb,var(--c) 22%,var(--card));border:1px solid color-mix(in srgb,var(--c) 45%,transparent);display:grid;place-items:center;flex:none;position:relative;overflow:hidden}
.ava b{font-size:17px;color:color-mix(in srgb,var(--c) 55%,var(--ink))}
.ava img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain;background:var(--card);padding:4px}
.ava.lg{width:56px;height:56px;border-radius:15px}.ava.lg b{font-size:22px}
.filtros{display:flex;gap:6px;flex-wrap:wrap}
.filtros a{font-size:13px;font-weight:600;padding:7px 12px;border-radius:999px;border:1px solid var(--line);text-decoration:none;color:var(--muted)}
.filtros a[aria-current="true"]{background:var(--ink);color:var(--paper);border-color:var(--ink)}
.vacio{text-align:center;padding:34px 16px;color:var(--muted)}
/* Interesados */
.pipe{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin-bottom:16px}
.pipe a{background:var(--soft);border-radius:12px;padding:10px 12px;text-decoration:none;border:1px solid transparent}
.pipe a[aria-current="true"]{border-color:var(--ink);background:var(--card)}
.pipe b{display:block;font-size:20px}.pipe span{font-size:12px;color:var(--muted);font-weight:600}
.leads{display:grid;gap:10px}
.lead{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1.2fr) minmax(0,1fr) 190px;gap:14px;align-items:start;border:1px solid var(--line);border-radius:14px;padding:14px 16px}
.lead b{font-size:14.5px}.lead p{margin:2px 0 0;font-size:13px}
.lead .msg{font-size:13px;color:var(--muted);white-space:pre-line;overflow-wrap:anywhere}
.lead a{text-decoration:none}.lead a:hover{text-decoration:underline}
/* Dominios */
.doms{display:grid;gap:8px}
.dom{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border:1px solid var(--line);border-radius:12px;padding:12px 14px}
.dom code{font:600 14px/1.3 ui-monospace,Consolas,monospace}
.dns{background:var(--soft);border-radius:12px;padding:14px 16px;font-size:13.5px}
.dns ol{margin:6px 0 0;padding-left:20px}.dns code{font:600 13px ui-monospace,Consolas,monospace;background:var(--card);border:1px solid var(--line);border-radius:6px;padding:1px 6px}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px 8px;border-top:1px solid var(--line)}th{font-size:12px;color:var(--muted);border-top:0}
.login{min-height:100vh;display:grid;place-items:center;padding:20px}
.login form{width:min(400px,100%);display:grid;gap:14px}
.login .brand{color:var(--ink);padding:0;margin-bottom:6px}.login .brand small{color:var(--muted)}
/* Celular */
.menu-btn{display:none}
@media (max-width:860px){
  .app{grid-template-columns:1fr}
  .side{position:static;height:auto;flex-direction:row;flex-wrap:wrap;align-items:center;padding:12px 14px;gap:10px}
  .side .nav{order:3;width:100%;grid-template-columns:repeat(4,auto);overflow-x:auto;gap:4px}
  .side .nav a{padding:8px 10px;font-size:13px}.side .nav svg{display:none}
  .side .foot{margin:0 0 0 auto;display:flex;padding:0}
  .pipe{grid-template-columns:repeat(3,minmax(0,1fr))}
  .lead{grid-template-columns:1fr}
  main{padding-top:20px}
}
</style></head><body>
<?php if ($vista === 'ingreso'): ?>
<div class="login"><form class="card" method="post">
  <span class="brand"><i><?= $e(mb_strtoupper(mb_substr($nombreP, 0, 1))) ?></i><span><b><?= $e($nombreP) ?></b><small>Panel de la plataforma</small></span></span>
  <?php if ($error): ?><p class="alert err" role="alert"><?= $e($error) ?></p><?php endif; ?>
  <label>Correo<input type="email" name="correo" autocomplete="username" required></label>
  <label>Contraseña<input type="password" name="clave" autocomplete="current-password" required></label>
  <input type="hidden" name="csrf" value="<?= $csrf ?>"><button type="submit" style="justify-content:center">Ingresar</button>
</form></div>
<?php else:
  $lista = avm_tenants(false);
  try { $ints = $pdo->query('SELECT * FROM avm_interesados ORDER BY id DESC LIMIT 300')->fetchAll(); } catch (PDOException $x) { $ints = []; }
  $porEstado = array_fill_keys(array_keys($estados), 0); foreach ($ints as $i) if (isset($porEstado[$i['estado']])) $porEstado[$i['estado']]++;
  // Solicitudes de viajeros por agencia (total y últimos 30 días)
  $sol = [];
  try {
      $st = $pdo->prepare("SELECT tenant, COUNT(*) n, SUM(updated > ?) m FROM avm_docs WHERE coll = 'leads' AND deleted = 0 GROUP BY tenant");
      $st->execute([(int) ((microtime(true) - 30 * 86400) * 1000)]);
      foreach ($st as $r) $sol[(int) $r['tenant']] = [(int) $r['n'], (int) $r['m']];
  } catch (PDOException $x) {}
  $pag = $vista === 'agencia' ? 'agencias' : (in_array($_GET['v'] ?? '', ['agencias', 'interesados', 'nueva', 'liteapi'], true) ? $_GET['v'] : 'resumen');
  if ($claveNueva && $vista !== 'agencia') $pag = 'agencias';
  $ico = [
    'resumen' => '<path d="M3 13h4V7H3zm7 0h4V3h-4zm-7 4h14"/>',
    'agencias' => '<path d="M3 17V7l7-4 7 4v10M7 17v-5h6v5"/>',
    'interesados' => '<path d="M10 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm-6 8a6 6 0 0 1 12 0"/>',
    'nueva' => '<path d="M10 4v12M4 10h12"/>',
    'liteapi' => '<path d="M3 15l4-5 3 3 4-6 3 4"/><path d="M3 17h14"/>',
  ];
  $nav = ['resumen' => 'Resumen', 'agencias' => 'Agencias', 'interesados' => 'Interesados', 'nueva' => 'Nueva agencia', 'liteapi' => 'Diagnóstico LiteAPI'];
?>
<div class="app">
  <aside class="side">
    <a class="brand" href="plataforma.php"><i><?= $e(mb_strtoupper(mb_substr($nombreP, 0, 1))) ?></i><span><b><?= $e($nombreP) ?></b><small>Panel de la plataforma</small></span></a>
    <nav class="nav" aria-label="Secciones">
      <?php foreach ($nav as $k => $l): ?>
      <a href="?v=<?= $k ?>"<?= $pag === $k ? ' aria-current="page"' : '' ?>><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $ico[$k] ?></svg><?= $l ?>
        <?php if ($k === 'interesados' && $porEstado['nuevo']): ?><span class="n"><?= $porEstado['nuevo'] ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="foot"><a href="/" target="_blank" rel="noopener">Ver la landing ↗</a><a href="?salir=1">Cerrar sesión</a></div>
  </aside>
  <main>
  <?php if ($aviso): ?><p class="alert ok" role="status"><?= $e($aviso) ?></p><?php endif; ?>
  <?php if ($error): ?><p class="alert err" role="alert"><?= $e($error) ?></p><?php endif; ?>
  <?php if ($claveNueva): ?><div class="card"><h2>Acceso del administrador</h2><p class="muted">Cópialo ahora: la contraseña no se vuelve a mostrar. Compártelo por un canal seguro.</p>
    <div class="clave">Correo: <?= $e($claveNueva[0]) ?><br>Contraseña: <?= $e($claveNueva[1]) ?></div></div><?php endif; ?>

  <?php if ($vista === 'lista' && $pag === 'resumen'):
    $activas = count(array_filter($lista, fn($t) => $t['estado'] === 'activa'));
    $clientes = count(array_filter($lista, fn($t) => $t['plan'] === 'cliente' && $t['estado'] === 'activa'));
    $sol30 = array_sum(array_map(fn($x) => $x[1], $sol));
  ?>
    <div class="head"><div><h1>Resumen</h1><p class="muted">Cómo va la plataforma hoy.</p></div><a class="btn accent" href="?v=nueva">+ Nueva agencia</a></div>
    <div class="kpis">
      <a class="kpi" href="?v=agencias"><span>Agencias activas</span><b><?= $activas ?></b><small><?= $clientes ?> clientes · <?= $activas - $clientes ?> demos</small></a>
      <a class="kpi" href="?v=interesados&amp;e=nuevo"><span>Interesados nuevos</span><b><?= $porEstado['nuevo'] ?></b><small>sin contactar</small></a>
      <a class="kpi" href="?v=interesados"><span>En negociación</span><b><?= $porEstado['contactado'] + $porEstado['demo'] + $porEstado['propuesta'] ?></b><small><?= $porEstado['demo'] ?> con demo · <?= $porEstado['propuesta'] ?> con propuesta</small></a>
      <div class="kpi"><span>Solicitudes de viajeros</span><b><?= $sol30 ?></b><small>últimos 30 días, todas las agencias</small></div>
    </div>
    <div class="card"><div class="top"><h2>Últimos interesados</h2><a class="btn ghost sm" href="?v=interesados">Ver todos</a></div>
      <?php $ult = array_slice($ints, 0, 5); if (!$ult): ?><p class="muted">Aún no hay interesados. Llegan del formulario de <a href="/agencias" target="_blank" rel="noopener">la landing</a>.</p><?php else: ?>
      <div class="leads"><?php foreach ($ult as $i): ?>
        <div class="lead" style="grid-template-columns:minmax(0,1.4fr) minmax(0,1fr) auto"><div><b><?= $e($i['agencia']) ?></b><p class="muted"><?= $e($i['nombre']) ?> · <?= $e($i['ciudad']) ?></p></div>
          <div class="muted"><?= $e($tipos[$i['tipo']] ?? $i['tipo']) ?><?= $i['plan'] ? ' · ' . $e($i['plan']) : '' ?></div>
          <span class="tag<?= $i['estado'] === 'nuevo' ? ' warn' : ($i['estado'] === 'cliente' ? ' on' : '') ?>"><?= $e($estados[$i['estado']] ?? $i['estado']) ?></span></div>
      <?php endforeach; ?></div><?php endif; ?>
    </div>
    <div class="card"><div class="top"><h2>Agencias</h2><a class="btn ghost sm" href="?v=agencias">Ver todas</a></div>
      <?php if (!$lista): ?><p class="muted">Aún no hay agencias. <a href="?v=nueva">Crea la primera</a>.</p><?php else: ?>
      <div class="doms"><?php foreach (array_slice($lista, 0, 6) as $t): $m = $marcaDe($t); $url = avm_tenant_url($t); ?>
        <div class="dom"><div class="row"><?= $avatar($m) ?><div><b><?= $e($t['name']) ?></b><br><a class="muted" href="<?= $e($url) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('#^https?://#', '', $url)) ?></a></div></div>
          <div class="row"><span class="tag <?= $t['plan'] === 'cliente' ? 'cli' : '' ?>"><?= $t['plan'] === 'cliente' ? 'Cliente' : 'Demo' ?></span><a class="btn ghost sm" href="?t=<?= (int) $t['id'] ?>">Administrar</a></div></div>
      <?php endforeach; ?></div><?php endif; ?>
    </div>

  <?php elseif ($vista === 'lista' && $pag === 'agencias'):
    $f = in_array($_GET['f'] ?? '', ['cliente', 'demo', 'suspendida'], true) ? $_GET['f'] : '';
    $vis = array_filter($lista, fn($t) => $f === '' || ($f === 'suspendida' ? $t['estado'] !== 'activa' : ($t['plan'] === $f && $t['estado'] === 'activa')));
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') $vis = array_filter($vis, fn($t) => stripos($t['name'] . ' ' . $t['slug'] . ' ' . $t['domains'], $q) !== false);
  ?>
    <div class="head"><div><h1>Agencias</h1><p class="muted"><?= count($lista) ?> en total. Cada una con su sitio, su backoffice y su dirección.</p></div><a class="btn accent" href="?v=nueva">+ Nueva agencia</a></div>
    <div class="row" style="justify-content:space-between">
      <nav class="filtros" aria-label="Filtrar">
        <?php foreach (['' => 'Todas', 'cliente' => 'Clientes', 'demo' => 'Demos', 'suspendida' => 'Suspendidas'] as $k => $l): ?>
        <a href="?v=agencias<?= $k ? '&amp;f=' . $k : '' ?>"<?= $f === $k ? ' aria-current="true"' : '' ?>><?= $l ?></a><?php endforeach; ?>
      </nav>
      <form method="get" class="row" role="search"><input type="hidden" name="v" value="agencias"><?php if ($f): ?><input type="hidden" name="f" value="<?= $e($f) ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= $e($q) ?>" placeholder="Buscar agencia o dominio" aria-label="Buscar agencia" style="width:240px"></form>
    </div>
    <?php if (!$vis): ?><div class="card vacio"><?= $lista ? 'Ninguna agencia coincide.' : 'Aún no hay agencias.' ?> <a href="?v=nueva">Crear una</a></div><?php else: ?>
    <div class="ags">
      <?php foreach ($vis as $t): $m = $marcaDe($t); $url = avm_tenant_url($t); $s = $sol[$t['id']] ?? [0, 0]; $nd = count(array_filter(explode(',', (string) $t['domains']))); ?>
      <article class="ag">
        <div class="who"><?= $avatar($m) ?><div><b><?= $e($t['name']) ?></b><a class="url" href="<?= $e($url) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('#^https?://#', '', $url)) ?> ↗</a></div></div>
        <div class="meta">
          <span class="tag <?= $t['plan'] === 'cliente' ? 'cli' : '' ?>"><?= $t['plan'] === 'cliente' ? 'Cliente' : 'Demo' ?></span>
          <span class="tag <?= $t['estado'] === 'activa' ? 'on' : 'off' ?>"><?= $t['estado'] === 'activa' ? 'Activa' : 'Suspendida' ?></span>
          <span class="tag"><?= $nd ? $nd . ($nd === 1 ? ' dominio propio' : ' dominios propios') : 'Solo subdominio' ?></span>
        </div>
        <div class="nums"><div><b><?= $s[1] ?></b><span>Solicitudes 30 días</span></div><div><b><?= $s[0] ?></b><span>Solicitudes en total</span></div></div>
        <div class="acts"><a class="btn sm" href="?t=<?= (int) $t['id'] ?>">Administrar</a><a class="btn ghost sm" href="<?= $e($url) ?>/ingresar.php" target="_blank" rel="noopener">Backoffice ↗</a></div>
      </article>
      <?php endforeach; ?>
    </div><?php endif; ?>

  <?php elseif ($vista === 'lista' && $pag === 'interesados'):
    $fe = isset($estados[$_GET['e'] ?? '']) ? $_GET['e'] : '';
    $vis = array_filter($ints, fn($i) => $fe === '' || $i['estado'] === $fe);
  ?>
    <div class="head"><div><h1>Interesados</h1><p class="muted">Agencias y mayoristas que llenaron el formulario de <a href="/" target="_blank" rel="noopener">la landing</a>. Cambia el estado a medida que avanzas.</p></div></div>
    <div class="card">
      <div class="pipe">
        <?php foreach ($estados as $k => $l): ?><a href="?v=interesados<?= $fe === $k ? '' : '&amp;e=' . $k ?>"<?= $fe === $k ? ' aria-current="true"' : '' ?>><b><?= $porEstado[$k] ?></b><span><?= $l ?></span></a><?php endforeach; ?>
      </div>
      <?php if (!$vis): ?><p class="vacio"><?= $ints ? 'No hay interesados en este estado.' : 'Aún no hay interesados.' ?></p><?php else: ?>
      <div class="leads">
      <?php foreach ($vis as $i): $wa = preg_replace('/\D/', '', $i['whatsapp']); if (strlen($wa) === 10) $wa = '57' . $wa; ?>
        <div class="lead">
          <div><b><?= $e($i['agencia']) ?></b><p><span class="tag"><?= $e($tipos[$i['tipo']] ?? $i['tipo']) ?></span> <span class="muted"><?= $e($i['ciudad']) ?> · <?= $e(substr($i['created'], 0, 10)) ?></span></p></div>
          <div><?= $e($i['nombre']) ?><p><a href="https://wa.me/<?= $e($wa) ?>" target="_blank" rel="noopener">WhatsApp <?= $e($i['whatsapp']) ?></a></p><p><a href="mailto:<?= $e($i['correo']) ?>"><?= $e($i['correo']) ?></a></p></div>
          <div class="msg"><?= $i['plan'] ? '<b>' . $e($i['plan']) . '</b>' . "\n" : '' ?><?= $e($i['mensaje'] ?: ($i['plan'] ? '' : '—')) ?><?= $i['utm'] && $i['utm'] !== '||' ? "\n<small>" . $e(trim($i['utm'], '|')) . '</small>' : '' ?></div>
          <form method="post"><select name="estado" onchange="this.form.submit()" aria-label="Estado de <?= $e($i['agencia']) ?>"><?php foreach ($estados as $k => $l): ?><option value="<?= $k ?>"<?= $i['estado'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
            <input type="hidden" name="op" value="interesado"><input type="hidden" name="id" value="<?= (int) $i['id'] ?>"><input type="hidden" name="csrf" value="<?= $csrf ?>"><noscript><button type="submit">Guardar</button></noscript></form>
        </div>
      <?php endforeach; ?></div><?php endif; ?>
    </div>

  <?php elseif ($vista === 'lista' && $pag === 'liteapi'):
    $dias = max(1, min(30, (int) ($_GET['dias'] ?? 7))); $ent = in_array($_GET['ent'] ?? '', ['sandbox', 'production'], true) ? $_GET['ent'] : '';
    $log = $liteLog($dias, $ent);
    $pct = function (array $v, float $p) { if (!$v) return 0; sort($v); return $v[(int) floor(($p / 100) * (count($v) - 1))]; };
    $por = [];
    foreach ($log as $r) { $k = ($r['metodo'] ?? '') . ' ' . ($r['endpoint'] ?? ''); $por[$k]['ms'][] = (int) ($r['ms'] ?? 0); $por[$k]['err'] = ($por[$k]['err'] ?? 0) + ((int) ($r['http'] ?? 0) >= 400 || (int) ($r['http'] ?? 0) === 0 || !empty($r['err']) ? 1 : 0); if (!empty($r['primera_ms'])) $por[$k]['pri'][] = (int) $r['primera_ms']; }
    uasort($por, fn($a, $b) => count($b['ms']) <=> count($a['ms']));
    $seg = fn($ms) => number_format($ms / 1000, 1, ',', '.') . ' s';
    $ult = array_slice(array_reverse($log), 0, 150);
    $q = fn($x) => http_build_query(array_filter(['v' => 'liteapi', 'dias' => $dias, 'ent' => $ent] + $x, fn($v) => $v !== '' && $v !== null)); ?>
    <div class="head"><div><h1>Diagnóstico LiteAPI</h1><p class="muted">Cada llamada real a LiteAPI (las de caché no cuentan): tiempos, códigos y errores. Sirve para medir y para abrir tickets con datos exactos.</p></div>
      <a class="btn accent" href="?<?= $e($q(['csv' => 1])) ?>">Descargar CSV</a></div>
    <div class="card" style="margin-bottom:16px"><nav class="filtros" aria-label="Filtrar">
      <?php foreach ([1 => 'Hoy', 7 => '7 días', 30 => '30 días'] as $d => $l): ?><a href="?<?= $e(http_build_query(array_filter(['v' => 'liteapi', 'dias' => $d, 'ent' => $ent]))) ?>"<?= $dias === $d ? ' aria-current="true"' : '' ?>><span><?= $l ?></span></a><?php endforeach; ?>
      <?php foreach (['' => 'Todos', 'sandbox' => 'Sandbox', 'production' => 'Producción'] as $k => $l): ?><a href="?<?= $e(http_build_query(array_filter(['v' => 'liteapi', 'dias' => $dias, 'ent' => $k]))) ?>"<?= $ent === $k ? ' aria-current="true"' : '' ?>><span><?= $l ?></span></a><?php endforeach; ?>
    </nav></div>
    <div class="card" style="margin-bottom:16px"><h2>Tiempos por endpoint</h2>
      <?php if (!$por): ?><p class="muted">Todavía no hay llamadas registradas en este periodo.</p><?php else: ?>
      <table><thead><tr><th>Endpoint</th><th>Llamadas</th><th>Con error</th><th>Mediana</th><th>P95</th><th>Máximo</th><th>Primera tanda (mediana)</th></tr></thead><tbody>
      <?php foreach ($por as $k => $x): ?><tr><td><b><?= $e($k) ?></b></td><td><?= count($x['ms']) ?></td><td><?= $x['err'] ? '<span class="tag">' . $x['err'] . '</span>' : '0' ?></td><td><?= $seg($pct($x['ms'], 50)) ?></td><td><?= $seg($pct($x['ms'], 95)) ?></td><td><?= $seg(max($x['ms'])) ?></td><td><?= !empty($x['pri']) ? $seg($pct($x['pri'], 50)) : '—' ?></td></tr><?php endforeach; ?>
      </tbody></table><?php endif; ?></div>
    <div class="card"><h2>Últimas llamadas</h2>
      <?php if (!$ult): ?><p class="muted">Sin llamadas.</p><?php else: ?>
      <div style="overflow:auto"><table><thead><tr><th>Fecha y hora (UTC)</th><th>Entorno</th><th>Agencia</th><th>Endpoint</th><th>HTTP</th><th>Tiempo</th><th>Consulta</th><th>Error</th><th>Request ID</th></tr></thead><tbody>
      <?php foreach ($ult as $r): $bad = (int) ($r['http'] ?? 0) >= 400 || (int) ($r['http'] ?? 0) === 0 || !empty($r['err']); ?><tr><td class="muted"><?= $e(str_replace(['T', 'Z'], [' ', ''], (string) ($r['ts'] ?? ''))) ?></td><td><?= $e($r['entorno'] ?? '') ?></td><td><?= $e($r['agencia'] ?? '') ?></td>
        <td><?= $e(($r['metodo'] ?? '') . ' ' . ($r['endpoint'] ?? '')) ?></td><td><?= $bad ? '<span class="tag">' . (int) ($r['http'] ?? 0) . '</span>' : (int) ($r['http'] ?? 0) ?></td>
        <td><?= $seg((int) ($r['ms'] ?? 0)) ?><?= !empty($r['primera_ms']) ? '<br><small class="muted">1.ª tanda ' . $seg((int) $r['primera_ms']) . '</small>' : '' ?></td><td class="muted"><?= $e($r['consulta'] ?? '') ?></td>
        <td><?= $e(trim(($r['err_code'] ?? '') . ' ' . ($r['err'] ?? ''))) ?></td><td class="muted" style="font-size:12px"><?= $e($r['req_id'] ?? '') ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></div>

  <?php elseif ($vista === 'lista' && $pag === 'nueva'): ?>
    <div class="head"><div><h1>Nueva agencia</h1><p class="muted">Queda lista en segundos con contenido de ejemplo, su nombre como marca y un administrador con contraseña temporal.</p></div></div>
    <form class="card" method="post">
      <h3>Datos de la agencia</h3>
      <div class="grid" style="margin-top:14px">
        <label>Nombre comercial<input name="name" required placeholder="Viajes del Sol"></label>
        <label>Subdominio<input name="slug" required pattern="[a-z0-9][a-z0-9-]{1,58}[a-z0-9]" placeholder="viajesdelsol" oninput="this.value=this.value.toLowerCase().replace(/[^a-z0-9-]/g,'');document.getElementById('prevSub').textContent=(this.value||'viajesdelsol')"><span class="muted"><?= $base ? 'Quedará en <b id="prevSub">viajesdelsol</b>.' . $e($base) : 'Falta base_domain en avm-config.php; en local entra con ?agencia=<b id="prevSub">viajesdelsol</b>' ?></span></label>
        <label>Correo del administrador<input type="email" name="admin" required placeholder="gerencia@viajesdelsol.com"></label>
        <label>Plan<select name="plan"><option value="demo">Demo (para mostrar o probar)</option><option value="cliente">Cliente (agencia que paga)</option></select></label>
      </div>
      <div class="sec"><h3>Dominio propio <span class="muted">(opcional)</span></h3><p class="muted">Puedes agregarlo después, cuando la agencia apunte su dominio a este servidor.</p>
        <label>Dominio<input name="domains" placeholder="viajesdelsol.com"></label></div>
      <div class="sec"><label class="chk"><input type="checkbox" name="liteapi_demo" value="1"> Usar la llave de LiteAPI de la plataforma (solo para demos)</label></div>
      <input type="hidden" name="op" value="crear"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <div class="row" style="margin-top:18px"><button type="submit" class="accent btn">Crear agencia</button><a class="btn ghost" href="?v=agencias">Cancelar</a></div>
    </form>

  <?php else: $t = avm_tenant_fila('id', (string) (int) ($_GET['t'] ?? 0)); if (!$t): ?><p class="alert err">La agencia no existe.</p><?php else:
    avm_use_tenant($t); $tieneLite = avm_open((string) ($t['config']['liteapi_key'] ?? '')) !== ''; $tieneResend = avm_open((string) ($t['config']['resend_key'] ?? '')) !== '';
    $admins = $pdo->prepare("SELECT email, last_login FROM avm_users WHERE tenant = ? ORDER BY email"); $admins->execute([$t['id']]); $admins = $admins->fetchAll(); avm_use_tenant(null);
    $m = $marcaDe($t); $url = avm_tenant_url($t); $s = $sol[$t['id']] ?? [0, 0];
    $sub = $base ? $t['slug'] . '.' . $base : '';
    $propios = array_values(array_filter(array_map('trim', explode(',', (string) $t['domains']))));
    // ¿A dónde apunta cada dominio propio? (DNS, sin salir del servidor)
    $estadoDom = function (string $d) use ($ipServidor): array {
        $ip = gethostbyname($d); if (!filter_var($ip, FILTER_VALIDATE_IP)) return ['off', 'Sin DNS todavía'];
        if (!$ipServidor) return ['', 'Apunta a ' . $ip];
        return $ip === $ipServidor ? ['on', 'Apunta a este servidor'] : ['warn', 'Apunta a ' . $ip . ', no a este servidor'];
    };
  ?>
    <div class="head"><div class="row"><?= str_replace('class="ava"', 'class="ava lg"', $avatar($m)) ?><div><h1><?= $e($t['name']) ?></h1>
      <p class="row" style="gap:6px"><span class="tag <?= $t['plan'] === 'cliente' ? 'cli' : '' ?>"><?= $t['plan'] === 'cliente' ? 'Cliente' : 'Demo' ?></span><span class="tag <?= $t['estado'] === 'activa' ? 'on' : 'off' ?>"><?= $t['estado'] === 'activa' ? 'Activa' : 'Suspendida' ?></span><span class="muted"><?= $s[1] ?> solicitudes en 30 días · <?= $s[0] ?> en total</span></p></div></div>
      <div class="row"><a class="btn ghost" href="<?= $e($url) ?>" target="_blank" rel="noopener">Abrir sitio ↗</a><a class="btn ghost" href="<?= $e($url) ?>/ingresar.php" target="_blank" rel="noopener">Backoffice ↗</a></div></div>

    <form class="card" method="post">
      <h2>General</h2>
      <div class="grid" style="margin-top:14px">
        <label>Nombre<input name="name" value="<?= $e($t['name']) ?>"></label>
        <label>Plan<select name="plan"><option value="demo"<?= $t['plan'] === 'demo' ? ' selected' : '' ?>>Demo</option><option value="cliente"<?= $t['plan'] === 'cliente' ? ' selected' : '' ?>>Cliente</option></select></label>
        <label>Estado<select name="estado"><option value="activa"<?= $t['estado'] === 'activa' ? ' selected' : '' ?>>Activa</option><option value="suspendida"<?= $t['estado'] !== 'activa' ? ' selected' : '' ?>>Suspendida (el sitio deja de verse)</option></select></label>
      </div>

      <div class="sec"><h3>Dominios</h3><p class="muted">Las direcciones donde se ve el sitio de la agencia. El certificado HTTPS se crea solo en la primera visita.</p>
        <div class="doms">
          <div class="dom"><div><code><?= $e($sub ?: $t['slug']) ?></code><br><span class="muted">Subdominio de la plataforma · no se puede cambiar</span></div>
            <?php if ($sub): ?><a class="btn ghost sm" href="<?= $e((avm_config()['base_http'] ?? 'https') . '://' . $sub) ?>" target="_blank" rel="noopener">Abrir ↗</a><?php endif; ?></div>
          <?php foreach ($propios as $d): [$cl, $tx] = $estadoDom($d); ?>
          <div class="dom"><div><code><?= $e($d) ?></code><br><span class="muted">Dominio propio<?= $d === ($propios[0] ?? '') ? ' · principal' : '' ?></span></div>
            <div class="row"><span class="tag <?= $cl ?>"><?= $e($tx) ?></span><a class="btn ghost sm" href="https://<?= $e($d) ?>" target="_blank" rel="noopener">Abrir ↗</a></div></div>
          <?php endforeach; ?>
        </div>
        <label style="margin-top:14px">Dominios propios (separados por coma; el primero es el principal)<input name="domains" value="<?= $e($t['domains']) ?>" placeholder="viajesdelsol.com"></label>
        <div class="dns" style="margin-top:12px"><b>Cómo conectar un dominio propio</b>
          <ol><li>En el proveedor del dominio, crea un registro <b>A</b> para <code>@</code> que apunte a <code><?= $e($ipServidor ?: 'la IP del servidor') ?></code>.</li>
            <li>Crea otro registro <b>A</b> (o CNAME) para <code>www</code> con el mismo destino.</li>
            <li>Escribe el dominio arriba y guarda. Cuando el DNS se propague (de minutos a unas horas), aquí dirá "Apunta a este servidor".</li></ol></div>
      </div>

      <div class="sec"><h3>Proveedores y correo</h3><p class="muted">Las llaves se guardan cifradas. Déjalas vacías para no cambiarlas.</p>
        <div class="grid">
          <label>Llave de LiteAPI <?= $tieneLite ? '<span class="tag on">configurada</span>' : '<span class="tag">sin llave</span>' ?><input name="liteapi_key" type="password" autocomplete="off" placeholder="<?= $tieneLite ? 'Déjalo vacío para no cambiarla' : 'Pega la llave' ?>">
            <?php if ($tieneLite): ?><span class="chk"><input type="checkbox" name="borrar_liteapi_key" value="1"> Borrar la llave</span><?php endif; ?></label>
          <label>Llave de Resend (opcional) <?= $tieneResend ? '<span class="tag on">configurada</span>' : '<span class="tag">usa la de la plataforma</span>' ?><input name="resend_key" type="password" autocomplete="off" placeholder="Solo si la agencia envía desde su dominio">
            <?php if ($tieneResend): ?><span class="chk"><input type="checkbox" name="borrar_resend_key" value="1"> Borrar la llave</span><?php endif; ?></label>
          <label>Remitente propio (con su Resend)<input name="mail_from" value="<?= $e($t['config']['mail_from'] ?? '') ?>" placeholder="Viajes del Sol <reservas@viajesdelsol.com>"></label>
          <label>Responder a<input name="mail_reply_to" value="<?= $e($t['config']['mail_reply_to'] ?? '') ?>" placeholder="ventas@viajesdelsol.com"></label>
        </div>
        <p style="margin:14px 0 0"><label class="chk"><input type="checkbox" name="liteapi_demo" value="1"<?= !empty($t['config']['liteapi_demo']) ? ' checked' : '' ?>> Usar la llave de LiteAPI de la plataforma (solo para demos)</label></p>
      </div>
      <div class="sec"><h3>Reservas en línea</h3><p class="muted">Con ePayco configurado en el backoffice de la agencia, el viajero paga y la reserva se hace en LiteAPI con la tarjeta de la cuenta. Con una llave sandbox de LiteAPI las reservas son de prueba y no cobran.</p>
        <label class="chk"><input type="checkbox" name="reservas_reales" value="1"<?= !empty($t['config']['reservas_reales']) ? ' checked' : '' ?>> Permitir reservas reales con una llave de producción de LiteAPI (LiteAPI cobra a la tarjeta de la cuenta)</label></div>
      <input type="hidden" name="op" value="guardar"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <div class="row" style="margin-top:20px"><button type="submit">Guardar cambios</button><a class="btn ghost" href="?v=agencias">Volver a agencias</a></div>
    </form>

    <form class="card" method="post"><h2>Administradores</h2><p class="muted" style="margin:4px 0 12px">Personas que entran al backoffice de la agencia.</p>
      <?php if ($admins): ?><table><thead><tr><th>Correo</th><th>Último ingreso</th></tr></thead><tbody><?php foreach ($admins as $a): ?><tr><td><?= $e($a['email']) ?></td><td class="muted"><?= $e($a['last_login'] ?: 'Nunca') ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
      <div class="row" style="margin-top:14px"><input type="email" name="admin" required placeholder="correo@agencia.com" style="max-width:320px">
        <input type="hidden" name="op" value="clave"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="csrf" value="<?= $csrf ?>">
        <button type="submit">Crear acceso o nueva contraseña</button></div>
      <p class="muted" style="margin-top:8px">Si el correo ya existe, se le genera una contraseña nueva.</p>
    </form>

    <form class="card" method="post"><h2>Contenido de ejemplo</h2><p class="muted" style="margin:4px 0 12px">Agrega lo que le falte del contenido inicial: destinos, plantillas y actividades y traslados con precios de ejemplo (Cartagena, San Andrés, Santa Marta, Medellín, Punta Cana y Cancún). No cambia nada de lo que la agencia ya editó.</p>
      <input type="hidden" name="op" value="sembrar"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><input type="hidden" name="csrf" value="<?= $csrf ?>">
      <button type="submit" class="btn ghost">Cargar contenido de ejemplo</button>
    </form>
  <?php endif; endif; ?>
  </main>
</div>
<?php endif; ?>
</body></html>
