<?php
/**
 * Copias de seguridad, fuera de la carpeta pública (produccion/avm-copias/<agencia>/).
 * Un archivo por agencia y por día, que se renueva cada hora (tareas.php) y se guarda 14 días. Incluye contenido, solicitudes,
 * cotizaciones, reservas, usuarios (contraseñas solo como hash) y configuración (llaves cifradas con app_secret).
 * La carpeta _plataforma guarda el dueño, la lista de agencias y los interesados.
 *
 * Formato: una línea JSON por fila. Primera línea { copia: 2, … }, luego { t: tabla, r: fila } y al final { fin: { tabla: filas } };
 * sin la línea final la copia está incompleta. NO incluye avm-config.php (app_secret) ni las imágenes de avm-archivos.
 * Ver, comprobar y restaurar: herramientas/copias.php
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_copias.php') { http_response_code(404); exit; }

const AVM_COPIA_DIAS = 14;
const AVM_COPIA_TABLAS = ['avm_tenants', 'avm_users', 'avm_docs', 'avm_cotizaciones', 'avm_reservas'];

function avm_copia_dir(string $slug): string { return dirname(__DIR__, 2) . '/avm-copias/' . $slug; }

/** Tabla => [condición, parámetros] de lo que va en la copia. $id = 0 es la plataforma. */
function avm_copia_partes(int $id): array {
    if ($id === 0) return ['avm_tenants' => ['1 = 1', []], 'avm_users' => ['tenant = ?', [0]], 'avm_interesados' => ['1 = 1', []]];
    $p = [];
    foreach (AVM_COPIA_TABLAS as $t) $p[$t] = [$t === 'avm_tenants' ? 'id = ?' : 'tenant = ?', [$id]];
    $p['avm_docs'][0] .= ' AND deleted = 0';
    return $p;
}

/** Escribe una copia completa. Primero en un archivo temporal, para no dañar la copia anterior si algo falla. */
function avm_copia_escribir(int $id, string $slug, string $archivo): array {
    $dir = dirname($archivo);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException("no se pudo crear $dir");
    $tmp = $archivo . '.tmp';
    $gz = gzopen($tmp, 'wb6');
    if (!$gz) throw new RuntimeException("no se pudo escribir en $dir");
    @chmod($tmp, 0600);
    $linea = function (array $x) use ($gz): void {
        $s = json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (gzwrite($gz, $s) !== strlen($s)) throw new RuntimeException('no se pudo escribir la copia (¿disco lleno?)');
    };
    $pdo = avm_db(); $n = [];
    try {
        $pdo->beginTransaction(); // todas las tablas en el mismo instante
        $linea(['copia' => 2, 'agencia' => $slug, 'id' => $id, 'fecha' => date('c')]);
        foreach (avm_copia_partes($id) as $tabla => [$donde, $args]) {
            if (!avm_columnas($pdo, $tabla)) continue; // aún sin crear
            $st = $pdo->prepare("SELECT * FROM `$tabla` WHERE $donde"); $st->execute($args);
            $n[$tabla] = 0;
            while ($r = $st->fetch()) { $linea(['t' => $tabla, 'r' => $r]); $n[$tabla]++; }
        }
        $linea(['fin' => (object) $n]);
        $pdo->commit();
        if (!gzclose($gz)) { $gz = null; throw new RuntimeException('no se pudo cerrar la copia'); }
        $gz = null;
        if (!rename($tmp, $archivo)) throw new RuntimeException('no se pudo guardar la copia');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($gz) gzclose($gz);
        @unlink($tmp);
        throw $e;
    }
    return $n;
}

/** Copias de todas las agencias (también las suspendidas) y de la plataforma. Devuelve una línea por copia hecha o fallida. */
function avm_copias_todas(): array {
    $out = []; $lista = [[0, '_plataforma']];
    foreach (avm_tenants(false) as $t) $lista[] = [$t['id'], $t['slug']];
    foreach ($lista as [$id, $slug]) {
        $dir = avm_copia_dir($slug);
        $archivo = $dir . '/avm-' . date('Y-m-d') . '-completa.json.gz';
        if (is_file($archivo) && time() - filemtime($archivo) < 3600) continue;
        try {
            $n = avm_copia_escribir($id, $slug, $archivo);
            $out[] = "[$slug] copia hecha: " . implode(', ', array_map(fn($k, $v) => substr($k, 4) . " $v", array_keys($n), $n));
            // Solo se borran copias viejas cuando la nueva quedó bien
            foreach (glob($dir . '/avm-*.json.gz') ?: [] as $f) if (filemtime($f) < time() - AVM_COPIA_DIAS * 86400) @unlink($f);
        } catch (Throwable $e) { $out[] = "[$slug] ERROR EN LA COPIA: " . $e->getMessage(); }
    }
    return $out;
}

/** Recorre las filas de una copia ([tabla, fila]) y comprueba que esté completa. */
function avm_copia_leer(string $archivo): Generator {
    $gz = gzopen($archivo, 'rb');
    if (!$gz) throw new RuntimeException('no se pudo abrir la copia');
    $n = []; $fin = null; $cab = null;
    try {
        while (($s = gzgets($gz)) !== false) {
            $x = json_decode($s, true, 512, JSON_THROW_ON_ERROR);
            if ($cab === null) { if (($x['copia'] ?? 0) !== 2) throw new RuntimeException('la copia es del formato anterior (solo contenido)'); $cab = $x; continue; }
            if (isset($x['fin'])) { $fin = $x['fin']; break; }
            $n[$x['t']] = ($n[$x['t']] ?? 0) + 1;
            yield [$x['t'], $x['r']];
        }
    } finally { gzclose($gz); }
    if ($fin === null || array_filter($fin, fn($v, $k) => $v !== ($n[$k] ?? 0), ARRAY_FILTER_USE_BOTH)) throw new RuntimeException('la copia está incompleta');
}

/** Inserta una fila de la copia. $faltantes = true: si ya existe, la deja como está. */
function avm_copia_insertar(string $destino, array $fila, bool $faltantes = false): int {
    static $st = [];
    foreach (array_keys($fila) as $c) if (!preg_match('/^[a-z0-9_]+$/i', (string) $c)) throw new RuntimeException('columna inválida en la copia');
    $sql = 'INSERT INTO `' . $destino . '` (`' . implode('`, `', array_keys($fila)) . '`) VALUES (' . implode(', ', array_fill(0, count($fila), '?')) . ')';
    $st[$sql] ??= avm_db()->prepare($sql);
    try { $st[$sql]->execute(array_values($fila)); return 1; }
    catch (PDOException $e) { if ($faltantes && (int) ($e->errorInfo[1] ?? 0) === 1062) return 0; throw $e; }
}
