<?php
/**
 * Copias de seguridad desde la consola del servidor (no funciona desde el navegador). Ver api/_copias.php.
 *   sudo php /var/www/plataforma/herramientas/copias.php                      lista las copias
 *   sudo php …/copias.php comprobar                                           ensaya la restauración de la última copia de cada agencia,
 *                                                                             en tablas temporales: no cambia ningún dato
 *   sudo php …/copias.php faltantes AGENCIA AAAA-MM-DD                        recupera lo borrado; no toca lo que existe
 *   sudo php …/copias.php reemplazar AGENCIA AAAA-MM-DD                       deja la agencia como estaba en la copia
 * Las dos últimas guardan antes una copia del estado actual y piden confirmación.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/produccion/public_html/api/_nucleo.php';
require_once dirname(__DIR__) . '/produccion/public_html/api/_copias.php';
require_once dirname(__DIR__) . '/produccion/public_html/api/_cotizaciones.php';

$op = $argv[1] ?? 'lista';
$fallar = function (string $m): void { fwrite(STDERR, $m . PHP_EOL); exit(1); };
$base = avm_copia_dir('');
$pdo = avm_db();

if ($op === 'lista') {
    foreach (glob($base . '*/avm-*.json.gz') ?: [] as $f)
        echo basename(dirname($f)) . ' | ' . basename($f) . ' | ' . date('Y-m-d H:i', filemtime($f)) . ' | ' . number_format(filesize($f) / 1024, 1) . ' KB' . (str_contains($f, '-completa') ? '' : ' | formato anterior: sin reservas') . PHP_EOL;
    exit;
}

if ($op === 'comprobar') {
    $mal = 0; $hay = 0;
    foreach (glob($base . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        $fs = glob($dir . '/avm-*-completa.json.gz') ?: [];
        if (!$fs && basename($dir) !== '_plataforma' && !avm_tenant_fila('slug', basename($dir))) continue; // agencia que ya no existe
        if (!$fs) { echo basename($dir) . ': todavía sin copia completa' . PHP_EOL; $mal++; continue; }
        $f = end($fs); $n = []; $hay++;
        try {
            foreach (avm_copia_leer($f) as [$t, $fila]) {
                if (!in_array($t, [...AVM_COPIA_TABLAS, 'avm_interesados'], true)) throw new RuntimeException("tabla desconocida $t");
                if (!isset($n[$t])) { $pdo->exec("DROP TEMPORARY TABLE IF EXISTS `ensayo_$t`"); $pdo->exec("CREATE TEMPORARY TABLE `ensayo_$t` LIKE `$t`"); $n[$t] = 0; }
                $n[$t] += avm_copia_insertar('ensayo_' . $t, $fila);
            }
            echo basename($dir) . ': BIEN · ' . basename($f) . ' de las ' . date('H:i', filemtime($f)) . ' · ' . implode(', ', array_map(fn($k, $v) => substr($k, 4) . " $v", array_keys($n), $n)) . PHP_EOL;
        } catch (Throwable $e) { $mal++; echo basename($dir) . ': FALLÓ · ' . $e->getMessage() . PHP_EOL; }
    }
    echo PHP_EOL . ($hay && !$mal ? 'TODAS LAS COPIAS SE PUEDEN RESTAURAR.' : 'HAY COPIAS POR REVISAR.') . PHP_EOL;
    exit($mal ? 1 : 0);
}

if (!in_array($op, ['faltantes', 'reemplazar'], true)) $fallar('Opciones: lista, comprobar, faltantes, reemplazar.');
$slug = (string) ($argv[2] ?? ''); $fecha = (string) ($argv[3] ?? '');
if (!preg_match('/^[a-z0-9-]{2,60}$/', $slug) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) $fallar("Uso: copias.php $op AGENCIA AAAA-MM-DD");
$f = avm_copia_dir($slug) . "/avm-$fecha-completa.json.gz";
if (!is_file($f)) $fallar("No hay una copia completa de $slug del $fecha.");

// Se lee entera antes de tocar nada
$id = null; $total = [];
try {
    foreach (avm_copia_leer($f) as [$t, $fila]) {
        if (!in_array($t, AVM_COPIA_TABLAS, true)) throw new RuntimeException("tabla desconocida $t");
        $de = (int) ($t === 'avm_tenants' ? $fila['id'] : $fila['tenant']);
        if ($de < 1 || ($id !== null && $de !== $id)) throw new RuntimeException('la copia mezcla agencias');
        $id = $de; $total[$t] = ($total[$t] ?? 0) + 1;
    }
} catch (Throwable $e) { $fallar('No se cambió nada: ' . $e->getMessage()); }
if (!$id || empty($total['avm_tenants'])) $fallar('No se cambió nada: la copia no trae la agencia.');
$actual = avm_tenant_fila('slug', $slug);
if ($actual && $actual['id'] !== $id) $fallar('No se cambió nada: la copia es de otra agencia con el mismo nombre.');

echo "Copia de $slug, " . date('Y-m-d H:i', filemtime($f)) . ': ' . implode(', ', array_map(fn($k, $v) => substr($k, 4) . " $v", array_keys($total), $total)) . PHP_EOL;
echo $op === 'faltantes' ? "Se agrega lo que ya no existe (también usuarios y contenido que se hayan borrado a propósito). Lo actual no cambia.\n"
    : "ATENCIÓN: se BORRA lo actual de la agencia y queda como en la copia. Las reservas, pagos y cambios posteriores se pierden del sistema.\n";
echo "Escribe $slug para continuar: ";
if (trim((string) fgets(STDIN)) !== $slug) $fallar('Cancelado. No se cambió nada.');

if ($actual) {
    $antes = avm_copia_dir($slug) . '/avm-' . date('Y-m-d-His') . '-antes-de-restaurar.json.gz';
    avm_copia_escribir($id, $slug, $antes);
    echo 'Estado actual guardado en ' . basename($antes) . PHP_EOL;
}
avm_cot_tabla(); avm_res_tabla(); // crear tablas cierra transacciones: va antes
$n = array_fill_keys(AVM_COPIA_TABLAS, 0);
try {
    $pdo->beginTransaction();
    if ($op === 'reemplazar') {
        foreach (AVM_COPIA_TABLAS as $t) if (isset($total[$t])) $pdo->prepare("DELETE FROM `$t` WHERE " . ($t === 'avm_tenants' ? 'id' : 'tenant') . ' = ?')->execute([$id]);
    } else $pdo->prepare('DELETE FROM avm_docs WHERE tenant = ? AND deleted = 1')->execute([$id]); // marcas de borrado: si no, ese contenido no volvería
    foreach (avm_copia_leer($f) as [$t, $fila]) $n[$t] += avm_copia_insertar($t, $fila, $op === 'faltantes');
    $pdo->commit();
} catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $fallar('Falló y no se cambió nada: ' . $e->getMessage()); }
echo 'Listo. Filas restauradas: ' . implode(', ', array_map(fn($k, $v) => substr($k, 4) . " $v", array_keys($n), $n)) . PHP_EOL;
