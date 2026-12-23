<?php
ob_start();
require_once __DIR__ . '/../layout/session_start_n360.php';
date_default_timezone_set('America/Lima');

function comb_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function comb_hist_json(array $payload, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function comb_can_modulo(int $moduloId): bool
{
    if (($_SESSION['web_rol'] ?? '') === 'Admin') {
        return true;
    }

    $permisos = $_SESSION['permisos'] ?? [];
    if ($permisos === 'all') {
        return true;
    }
    if (!is_array($permisos)) {
        return false;
    }

    return in_array($moduloId, array_map('intval', $permisos), true);
}

function comb_bind_params(mysqli_stmt $stmt, string $types, array &$params): void
{
    if ($types === '') {
        return;
    }

    $refs = [$types];
    foreach ($params as &$value) {
        $refs[] = &$value;
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
}

function comb_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException($conn->error ?: 'No se pudo preparar la consulta.', $conn->errno);
    }

    try {
        comb_bind_params($stmt, $types, $params);
        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error ?: 'No se pudo ejecutar la consulta.', $stmt->errno);
        }
        $result = $stmt->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    } finally {
        $stmt->close();
    }
}

function comb_valid_date($value, string $fallback): string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return $fallback;
    }
    $date = DateTime::createFromFormat('Y-m-d', (string)$value);
    return ($date && $date->format('Y-m-d') === (string)$value) ? (string)$value : $fallback;
}

function comb_valid_emission_time($value): bool
{
    return is_string($value) && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value) === 1;
}

function comb_emission_display(string $date, ?string $time): string
{
    if ($date === '') {
        return '-';
    }
    $display = date('d/m/Y', strtotime($date));
    return comb_valid_emission_time($time) ? $display . ' ' . substr($time, 0, 5) : $display;
}

function comb_observation_dates(string $observation): array
{
    $pattern = '~(?<![\p{L}\p{N}/])(?|
        ([0-9]{2})/([0-9]{2})/([0-9]{4}|[0-9]{2})
        | (?<!\p{N}\.)([0-9]{2})\.([0-9]{2})\.([0-9]{4}|[0-9]{2})(?!\.\p{N})
    )(?![\p{L}\p{N}/])~ux';
    if (!preg_match_all($pattern, $observation, $matches, PREG_SET_ORDER)) {
        return [];
    }

    $dates = [];
    foreach ($matches as [, $day, $month, $year]) {
        if (strlen($year) === 2) {
            $year = '20' . $year;
        }
        $date = comb_valid_date("$year-$month-$day", '');
        if ($date < '1000-01-01') {
            continue;
        }
        $dates[$date] = true;
    }
    return array_keys($dates);
}

function comb_period_label(string $desde, string $hasta): string
{
    if ($desde !== '' && $hasta !== '') {
        return date('d/m/Y', strtotime($desde)) . ' al ' . date('d/m/Y', strtotime($hasta));
    }
    if ($desde !== '') {
        return 'Desde ' . date('d/m/Y', strtotime($desde));
    }
    if ($hasta !== '') {
        return 'Hasta ' . date('d/m/Y', strtotime($hasta));
    }
    return 'Sin límite de fechas';
}

function comb_fmt_qty($value): string
{
    $formatted = number_format((float)($value ?? 0), 4, '.', ',');
    return rtrim(rtrim($formatted, '0'), '.') ?: '0';
}

function comb_fmt_money($value): string
{
    return 'S/ ' . number_format((float)($value ?? 0), 2, '.', ',');
}

function comb_fmt_pu($value): string
{
    if ($value === null || $value === '') {
        return '-';
    }
    return number_format((float)$value, 4, '.', ',');
}

function comb_tipo_label(string $tipo): string
{
    $tipo = strtoupper(trim($tipo));
    if ($tipo === 'ENTRADA') {
        return 'Entrada';
    }
    if ($tipo === 'SALIDA') {
        return 'Salida';
    }
    if ($tipo === 'INVENTARIADO') {
        return 'Inventariado';
    }
    return $tipo !== '' ? ucfirst(strtolower($tipo)) : '-';
}

function comb_tipo_class(string $tipo): string
{
    $tipo = strtolower(trim($tipo));
    if ($tipo === 'entrada') {
        return 'entrada';
    }
    if ($tipo === 'salida') {
        return 'salida';
    }
    if ($tipo === 'inventariado') {
        return 'inventariado';
    }
    return 'neutro';
}

function comb_fecha_display($value): string
{
    if (!$value) {
        return '-';
    }
    $time = strtotime((string)$value);
    return $time ? date('d/m/Y H:i', $time) : (string)$value;
}

function comb_text($value, string $fallback = '-'): string
{
    $text = trim((string)($value ?? ''));
    return $text !== '' ? $text : $fallback;
}

function comb_observacion_html($value): string
{
    $text = comb_text($value);
    $parts = preg_split(
        '/((?<![\p{L}\p{N}_])(?:DEVOLUCI[OÓ]N|VDC-[0-9]+)(?![\p{L}\p{N}_]))/iu',
        $text,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );
    if ($parts === false) {
        return comb_h($text);
    }

    $html = '';
    foreach ($parts as $index => $part) {
        $escaped = comb_h($part);
        if ($index % 2 === 0) {
            $html .= $escaped;
            continue;
        }
        $class = strncasecmp($part, 'VDC-', 4) === 0 ? 'comb-observation-code' : 'comb-observation-return';
        $html .= '<strong class="' . $class . '">' . $escaped . '</strong>';
    }
    return preg_replace(
        '/([ \t]*\|[ \t]*PU[ \t]+adicional[ \t]*:[^|\r\n]*)/iu',
        '<span data-comb-additional-price>$1</span>',
        $html
    ) ?? $html;
}

function comb_observacion_clasificacion($value): array
{
    $text = (string)($value ?? '');
    if (preg_match('/(?<![\p{L}\p{N}_])DEVOLUCI[OÓ]N(?![\p{L}\p{N}_])/iu', $text) === 1) {
        return ['label' => 'DEVOLUCIÓN', 'class' => 'devolucion'];
    }
    if (preg_match('/(?<![\p{L}\p{N}_])NO\s+(?:HAY|EST[ÁA])(?![\p{L}\p{N}_])/iu', $text) === 1) {
        return ['label' => 'NO HAY SIGUIENTE CORRELATIVO', 'class' => 'sin-correlativo'];
    }
    return ['label' => 'CORRECTO', 'class' => 'correcto'];
}

function comb_vehicle_label($bus, $placa): string
{
    $bus = trim((string)($bus ?? ''));
    $placa = trim((string)($placa ?? ''));

    if ($bus !== '' && $placa !== '') {
        return $bus . ' (' . $placa . ')';
    }
    if ($bus !== '') {
        return $bus;
    }
    if ($placa !== '') {
        return $placa;
    }
    return '-';
}

function comb_price_display($value): string
{
    if ($value === null || $value === '') {
        return '-';
    }
    return 'S/ ' . number_format((float)$value, 4, '.', ',');
}

function comb_price_metric($value): string
{
    return ($value === null || $value === '') ? '' : (string)(float)$value;
}

function comb_hist_metric(array $rows, string $key): array
{
    $values = [];
    foreach ($rows as $row) {
        if (isset($row[$key]) && $row[$key] !== null && $row[$key] !== '') {
            $values[] = (float)$row[$key];
        }
    }

    $count = count($values);
    return [
        'count' => count($rows),
        'min' => $count ? min($values) : null,
        'max' => $count ? max($values) : null,
        'avg' => $count ? array_sum($values) / $count : null,
        'last' => ($count && isset($rows[0][$key])) ? (float)$rows[0][$key] : null,
    ];
}

function comb_hist_products(array $rows): array
{
    $products = [];
    foreach ($rows as $row) {
        $product = trim((string)($row['producto'] ?? ''));
        if ($product !== '') {
            $products[$product] = $product;
        }
    }
    natcasesort($products);
    return array_values($products);
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if (!isset($_SESSION['usuario'])) {
    if ($isPost) {
        comb_hist_json(['ok' => false, 'message' => 'La sesión ha vencido. Vuelve a iniciar sesión.'], 401);
    }
    header('Location: ../login/login.php');
    exit;
}

if (!comb_can_modulo(9)) {
    if ($isPost) {
        comb_hist_json(['ok' => false, 'message' => 'No tienes acceso al historial de combustible.'], 403);
    }
    header('Location: ../login/none_permisos.php?vista=' . urlencode('Historial de combustible'));
    exit;
}

require_once __DIR__ . '/lib/combustible_apuntes.php';

$canAddEmision = ($_SESSION['web_rol'] ?? '') === 'Admin';
$usuarioApuntes = (int)($_SESSION['id_usuario'] ?? 0);
$accionPost = $_POST['action'] ?? '';
$esPostApuntes = $isPost && in_array($accionPost, ['crear_apunte', 'editar_apunte', 'archivar_apunte'], true);
if ($esPostApuntes) {
    $datosApunte = comb_apuntes_validar($accionPost, $usuarioApuntes, $_SESSION['comb_hist_apuntes_csrf'] ?? null, $_POST);
} elseif ($isPost) {
    if (!$canAddEmision) {
        comb_hist_json(['ok' => false, 'message' => 'Solo un administrador puede completar la emisión.'], 403);
    }
    if (!in_array($accionPost, ['guardar_fecha_emision', 'guardar_hora_emision'], true)) {
        comb_hist_json(['ok' => false, 'message' => 'Operación no válida.'], 400);
    }
    $csrfExpected = $_SESSION['comb_hist_emision_csrf'] ?? '';
    $csrfReceived = $_POST['csrf'] ?? '';
    if (!is_string($csrfExpected) || $csrfExpected === '' || !is_string($csrfReceived)
        || !hash_equals($csrfExpected, $csrfReceived)) {
        comb_hist_json(['ok' => false, 'message' => 'La validación de seguridad venció. Actualiza la página.'], 403);
    }
    $emisionId = filter_var($_POST['id_mov'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $emisionFecha = comb_valid_date($_POST['fecha_emision'] ?? '', '');
    if ($emisionId === false || $emisionFecha === '' || $emisionFecha < '1000-01-01') {
        comb_hist_json(['ok' => false, 'message' => 'Selecciona un movimiento y una fecha de emisión válidos.'], 422);
    }
    $soloHora = $accionPost === 'guardar_hora_emision';
    $horaIngresada = $_POST['hora_emision'] ?? '';
    if (($soloHora || $horaIngresada !== '') && !comb_valid_emission_time($horaIngresada)) {
        comb_hist_json(['ok' => false, 'message' => 'Ingresa una hora de emisión válida.'], 422);
    }
    $emisionHora = $horaIngresada === '' ? null : $horaIngresada;
    if ($emisionHora !== null && strlen($emisionHora) === 5) {
        $emisionHora .= ':00';
    }
} elseif ($canAddEmision && empty($_SESSION['comb_hist_emision_csrf'])) {
    $_SESSION['comb_hist_emision_csrf'] = bin2hex(random_bytes(32));
}
if (!$isPost && $usuarioApuntes > 0 && empty($_SESSION['comb_hist_apuntes_csrf'])) {
    $_SESSION['comb_hist_apuntes_csrf'] = bin2hex(random_bytes(32));
}

define('ACCESS_GRANTED', true);
require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    if ($isPost) {
        $mensaje = $esPostApuntes ? 'No se pudo conectar para gestionar apuntes.' : 'No se pudo conectar para guardar la emisión.';
        comb_hist_json(['ok' => false, 'message' => $mensaje], 503);
    }
    die('No se pudo conectar a la base de datos.');
}

$conn->set_charset('utf8mb4');
$conn->query("SET collation_connection = 'utf8mb4_unicode_ci'");

if ($esPostApuntes) {
    try {
        $resultadoApunte = comb_apuntes_guardar($conn, $accionPost, $datosApunte, $usuarioApuntes, $canAddEmision);
    } catch (Throwable $e) {
        if ((int)$e->getCode() === 1146) {
            comb_hist_json(['ok' => false, 'message' => 'La tabla de apuntes aún debe instalarse.'], 503);
        }
        if ($accionPost === 'crear_apunte' && $datosApunte['id_movimiento'] === null
            && in_array((int)$e->getCode(), [1048, 1452], true)) {
            comb_hist_json(['ok' => false, 'message' => 'Actualiza la tabla de apuntes para guardar notas sin movimiento.'], 503);
        }
        error_log('Error al gestionar apuntes de combustible (' . (int)$e->getCode() . ').');
        comb_hist_json(['ok' => false, 'message' => 'No se pudo guardar el cambio en apuntes.'], 500);
    }
    if ($resultadoApunte === null) {
        comb_hist_json([
            'ok' => false,
            'message' => 'El movimiento o el apunte cambió o no está disponible. Actualiza el historial.',
        ], 409);
    }
    comb_hist_json(['ok' => true] + $resultadoApunte);
}

$emisionHoraDisponible = false;
try {
    $columnasHora = $conn->query("SHOW COLUMNS FROM tb_alm_movimientos WHERE Field = 'clm_alm_mov_hora_emision'");
    if ($columnasHora instanceof mysqli_result) {
        $emisionHoraDisponible = $columnasHora->num_rows > 0;
        $columnasHora->free();
    }
} catch (mysqli_sql_exception $e) {
    error_log('No se pudo verificar la columna de hora de emisión (' . (int)$e->getCode() . ').');
}

if ($isPost) {
    if (!$emisionHoraDisponible && $emisionHora !== null) {
        comb_hist_json(['ok' => false, 'message' => 'La columna de hora de emisión todavía no está instalada.'], 503);
    }
    try {
        if ($soloHora) {
            $setEmision = 'm.clm_alm_mov_hora_emision = ?';
            $whereEmision = 'm.clm_alm_mov_fecha_emision = ? AND m.clm_alm_mov_hora_emision IS NULL';
            $emisionTypes = 'sis';
            $emisionParams = [$emisionHora, $emisionId, $emisionFecha];
        } elseif ($emisionHoraDisponible) {
            $setEmision = 'm.clm_alm_mov_fecha_emision = ?, m.clm_alm_mov_hora_emision = ?';
            $whereEmision = 'm.clm_alm_mov_fecha_emision IS NULL AND m.clm_alm_mov_hora_emision IS NULL';
            $emisionTypes = 'ssi';
            $emisionParams = [$emisionFecha, $emisionHora, $emisionId];
        } else {
            $setEmision = 'm.clm_alm_mov_fecha_emision = ?';
            $whereEmision = 'm.clm_alm_mov_fecha_emision IS NULL';
            $emisionTypes = 'si';
            $emisionParams = [$emisionFecha, $emisionId];
        }
        $stmt = $conn->prepare(
            "UPDATE tb_alm_movimientos m
             INNER JOIN tb_alm_producto p ON p.clm_alm_producto_id = m.clm_alm_mov_idPRODUCTO
             SET $setEmision
             WHERE m.clm_alm_mov_id = ?
               AND $whereEmision
               AND p.clm_alm_producto_idCATEGORIA = 11"
        );
        if (!$stmt) {
            throw new RuntimeException('No se pudo preparar el guardado.');
        }
        try {
            comb_bind_params($stmt, $emisionTypes, $emisionParams);
            if (!$stmt->execute()) {
                throw new RuntimeException('No se pudo ejecutar el guardado.');
            }
            $updated = $stmt->affected_rows;
        } finally {
            $stmt->close();
        }
        if ($updated !== 1) {
            comb_hist_json(['ok' => false, 'message' => 'La emisión del movimiento cambió o el movimiento no está disponible. Actualiza el historial.'], 409);
        }
        comb_hist_json([
            'ok' => true,
            'id_mov' => $emisionId,
            'fecha_emision' => $emisionFecha,
            'hora_emision' => $emisionHora,
            'fecha_display' => comb_emission_display($emisionFecha, null),
            'emision_display' => comb_emission_display($emisionFecha, $emisionHora),
        ]);
    } catch (Throwable $e) {
        error_log('No se pudo guardar la emisión del movimiento ' . $emisionId);
        comb_hist_json(['ok' => false, 'message' => 'No se pudo guardar la emisión. Inténtalo nuevamente.'], 500);
    }
}

$today = date('Y-m-d');
$defaultDesde = date('Y-01-01');
$desde = ($_GET['desde'] ?? null) === '' ? '' : comb_valid_date($_GET['desde'] ?? $defaultDesde, $defaultDesde);
$hasta = ($_GET['hasta'] ?? null) === '' ? '' : comb_valid_date($_GET['hasta'] ?? $today, $today);
if ($desde !== '' && $hasta !== '' && $desde > $hasta) {
    [$desde, $hasta] = [$hasta, $desde];
}

$desdeEmision = comb_valid_date($_GET['desde_emision'] ?? '', '');
$hastaEmision = comb_valid_date($_GET['hasta_emision'] ?? '', '');
if ($desdeEmision !== '' && $hastaEmision !== '' && $desdeEmision > $hastaEmision) {
    [$desdeEmision, $hastaEmision] = [$hastaEmision, $desdeEmision];
}

$tipo = strtoupper(trim((string)($_GET['tipo'] ?? 'TODOS')));
$tiposValidos = ['TODOS', 'ENTRADA', 'SALIDA'];
if (!in_array($tipo, $tiposValidos, true)) {
    $tipo = 'TODOS';
}

$grifo = trim((string)($_GET['grifo'] ?? 'TODOS'));
if ($grifo !== 'TODOS' && !ctype_digit($grifo)) {
    $grifo = 'TODOS';
}

$producto = trim((string)($_GET['producto'] ?? 'TODOS'));
if ($producto !== 'TODOS' && !ctype_digit($producto)) {
    $producto = 'TODOS';
}

$gruposValidos = ['TODOS', 'CLIENTES CDN', 'CHIMBOTE EXPRESS'];
$grupo = strtoupper(trim((string)($_GET['grupo'] ?? 'TODOS')));
if (!in_array($grupo, $gruposValidos, true)) {
    $grupo = 'TODOS';
}

$placa = trim((string)($_GET['placa'] ?? ''));
$buscar = trim((string)($_GET['buscar'] ?? ''));

$rows = [];
$grifos = [];
$productos = [];
$histPrecios = [];
$histExtras = [];
$histPromedios = [];
$pageError = '';
$kpis = [
    'movimientos' => 0,
    'entradas' => 0.0,
    'salidas' => 0.0,
    'balance' => 0.0,
    'monto_entradas' => 0.0,
    'unidades' => 0,
];

try {
    $grifos = comb_fetch_all(
        $conn,
        "SELECT clm_esp_id, clm_esp_nombre, clm_esp_desc,
                CONCAT('(', clm_esp_nombre, ') ', COALESCE(clm_esp_desc, '')) AS nombre
         FROM view_listespacios_combustibles
         ORDER BY clm_esp_nombre ASC, clm_esp_desc ASC"
    );

    $productos = comb_fetch_all(
        $conn,
        "SELECT clm_alm_producto_id, clm_alm_producto_codigo, clm_alm_producto_NOMBRE, clm_alm_producto_unidad
         FROM tb_alm_producto
         WHERE clm_alm_producto_idCATEGORIA = 11
         ORDER BY clm_alm_producto_NOMBRE ASC"
    );


    try {
        $histPrecios = comb_fetch_all(
            $conn,
            "SELECT
                CONCAT(h.clm_alm_preccomb_fecha, ' ', h.clm_alm_preccomb_hora) AS fechahora,
                p.clm_alm_producto_NOMBRE AS producto,
                IFNULL(p.clm_alm_producto_unidad, '') AS unidad,
                h.clm_alm_preccomb_preciounitario AS precio,
                h.clm_alm_preccomb_id AS id_hist
             FROM tb_pasadoprecio_combustibles h
             JOIN tb_alm_producto p ON p.clm_alm_producto_id = h.clm_alm_preccomb_idproducto
             ORDER BY h.clm_alm_preccomb_fecha DESC,
                      h.clm_alm_preccomb_hora DESC,
                      h.clm_alm_preccomb_id DESC
             LIMIT 3000"
        );
    } catch (Throwable $e) {
        $histPrecios = [];
    }

    try {
        $histExtras = comb_fetch_all(
            $conn,
            "SELECT
                CONCAT(h.clm_alm_extrapreccomb_fecha, ' ', h.clm_alm_extrapreccomb_hora) AS fechahora,
                p.clm_alm_producto_NOMBRE AS producto,
                IFNULL(p.clm_alm_producto_unidad, '') AS unidad,
                h.clm_alm_extrapreccomb_preciounitario AS extra,
                h.clm_alm_extrapreccomb_id AS id_hist
             FROM tb_pasadoextraprecio_combustibles h
             JOIN tb_alm_producto p ON p.clm_alm_producto_id = h.clm_alm_extrapreccomb_idproducto
             ORDER BY h.clm_alm_extrapreccomb_fecha DESC,
                      h.clm_alm_extrapreccomb_hora DESC,
                      h.clm_alm_extrapreccomb_id DESC
             LIMIT 3000"
        );
    } catch (Throwable $e) {
        $histExtras = [];
    }

    try {
        $histPromedios = comb_fetch_all(
            $conn,
            "SELECT
                h.fechahora,
                p.clm_alm_producto_NOMBRE AS producto,
                IFNULL(p.clm_alm_producto_unidad, '') AS unidad,
                IFNULL(CONCAT('(', e.clm_esp_nombre, ') ', e.clm_esp_desc), '-') AS grifo,
                h.pu_base,
                h.pu_entrada,
                h.pu_promedio,
                h.id_mov,
                h.fuente,
                h.id_hist
             FROM tb_hist_pu_promedio_combustible h
             JOIN tb_alm_producto p ON p.clm_alm_producto_id = h.id_producto
             LEFT JOIN view_listespacios_combustibles e ON e.clm_esp_id = h.id_grifo
             ORDER BY h.fechahora DESC, h.id_hist DESC
             LIMIT 3000"
        );
    } catch (Throwable $e) {
        $histPromedios = [];
    }
    $where = ['p.clm_alm_producto_idCATEGORIA = 11'];
    $types = '';
    $params = [];

    if ($desde !== '') {
        $where[] = 'm.clm_alm_mov_fecha_registro >= ?';
        $types .= 's';
        $params[] = $desde . ' 00:00:00';
    }
    if ($hasta !== '') {
        $where[] = 'm.clm_alm_mov_fecha_registro <= ?';
        $types .= 's';
        $params[] = $hasta . ' 23:59:59';
    }
    if ($desdeEmision !== '') {
        $where[] = 'm.clm_alm_mov_fecha_emision >= ?';
        $types .= 's';
        $params[] = $desdeEmision;
    }
    if ($hastaEmision !== '') {
        $where[] = 'm.clm_alm_mov_fecha_emision <= ?';
        $types .= 's';
        $params[] = $hastaEmision;
    }

    if ($tipo !== 'TODOS') {
        $where[] = "UPPER(TRIM(CAST(m.clm_alm_mov_TIPO AS CHAR))) = ?";
        $types .= 's';
        $params[] = $tipo;
    }

    if ($producto !== 'TODOS') {
        $where[] = 'm.clm_alm_mov_idPRODUCTO = ?';
        $types .= 'i';
        $params[] = (int)$producto;
    }

    if ($grifo !== 'TODOS') {
        $where[] = 'm.clm_alm_mov_orgn = ?';
        $types .= 'i';
        $params[] = (int)$grifo;
    }

    $grupoCase = "CASE
        WHEN pl.`clm_placas_DUEÑO` IS NOT NULL AND pl.`clm_placas_ESTADO` IS NOT NULL THEN 'CLIENTES CDN'
        WHEN pl.`clm_placas_DUEÑO` IS NULL AND pl.`clm_placas_ESTADO` IS NULL THEN 'CHIMBOTE EXPRESS'
        ELSE 'CHIMBOTE EXPRESS'
    END";

    if ($grupo !== 'TODOS') {
        $where[] = "($grupoCase) = ?";
        $types .= 's';
        $params[] = $grupo;
    }

    if ($placa !== '') {
        $likePlaca = '%' . $placa . '%';
        $where[] = "(
            CONVERT(pl.clm_placas_BUS USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(pl.clm_placas_PLACA USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(m.clm_alm_mov_placa USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
        )";
        $types .= 'sss';
        array_push($params, $likePlaca, $likePlaca, $likePlaca);
    }

    if ($buscar !== '') {
        $like = '%' . $buscar . '%';
        $where[] = "(
            CONVERT(p.clm_alm_producto_codigo USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(p.clm_alm_producto_NOMBRE USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(e.clm_esp_nombre USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(e.clm_esp_desc USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(ns.clm_nota_sco USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(m.clm_alm_mov_OBSERVACION USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(pl.clm_placas_BUS USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
            CONVERT(pl.clm_placas_PLACA USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
        )";
        $types .= 'ssssssss';
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    $emisionHoraSelect = $emisionHoraDisponible ? 'm.clm_alm_mov_hora_emision' : 'NULL';
    $sql = "SELECT
            m.clm_alm_mov_id AS id_mov,
            m.clm_alm_mov_fecha_registro AS fecha,
            m.clm_alm_mov_fecha_emision AS fecha_emision,
            $emisionHoraSelect AS hora_emision,
            UPPER(TRIM(CAST(m.clm_alm_mov_TIPO AS CHAR))) AS tipo,
            COALESCE(NULLIF(ns.clm_nota_sco, ''), '-') AS nota,
            CONCAT('(', COALESCE(e.clm_esp_nombre, '-'), ') ', COALESCE(e.clm_esp_desc, '')) AS grifo,
            m.clm_alm_mov_orgn AS id_grifo,
            CONCAT('(', TRIM(COALESCE(p.clm_alm_producto_codigo, '')), ') ', TRIM(p.clm_alm_producto_NOMBRE)) AS producto,
            COALESCE(p.clm_alm_producto_unidad, '') AS unidad,
            p.clm_alm_producto_id AS id_producto,
            COALESCE(NULLIF(TRIM(pl.clm_placas_BUS), ''), '') AS bus,
            COALESCE(NULLIF(TRIM(pl.clm_placas_PLACA), ''), NULLIF(TRIM(m.clm_alm_mov_placa), ''), '') AS placa,
            COALESCE(NULLIF(TRIM(pl.`clm_placas_DUEÑO`), ''), '') AS dueno,
            COALESCE(m.clm_alm_mov_cantidad, 0) AS cantidad,
            CASE
                WHEN COALESCE(m.clm_alm_mov_cantidad, 0) > 0 THEN COALESCE(m.clm_alm_mov_monto, 0) / m.clm_alm_mov_cantidad
                ELSE NULL
            END AS precio_unitario,
            COALESCE(m.clm_alm_mov_monto, 0) AS monto,
            COALESCE(NULLIF(TRIM(m.clm_alm_mov_OBSERVACION), ''), '-') AS observacion,
            $grupoCase AS grupo_placa
        FROM tb_alm_movimientos m
        INNER JOIN tb_alm_producto p ON p.clm_alm_producto_id = m.clm_alm_mov_idPRODUCTO
        LEFT JOIN view_listespacios_combustibles e ON e.clm_esp_id = m.clm_alm_mov_orgn
        LEFT JOIN tb_placas pl ON CAST(pl.clm_placas_id AS CHAR) = CAST(m.clm_alm_mov_placa AS CHAR)
        LEFT JOIN tb_notas_salida ns ON ns.clm_nota_id = m.clm_alm_mov_idNOTA
        WHERE " . implode(' AND ', $where) . "
        ORDER BY m.clm_alm_mov_fecha_registro DESC, m.clm_alm_mov_id DESC
        LIMIT 3000";

    $rows = comb_fetch_all($conn, $sql, $types, $params);

    $unidadSet = [];
    foreach ($rows as $row) {
        $tipoRow = strtoupper((string)($row['tipo'] ?? ''));
        $cantidad = (float)($row['cantidad'] ?? 0);
        $monto = (float)($row['monto'] ?? 0);

        $kpis['movimientos']++;
        if ($tipoRow === 'ENTRADA') {
            $kpis['entradas'] += $cantidad;
            $kpis['balance'] += $cantidad;
            $kpis['monto_entradas'] += $monto;
        } elseif ($tipoRow === 'SALIDA') {
            $kpis['salidas'] += $cantidad;
            $kpis['balance'] -= $cantidad;
            $unidadKey = comb_vehicle_label($row['bus'] ?? '', $row['placa'] ?? '');
            if ($unidadKey !== '-') {
                $unidadSet[$unidadKey] = true;
            }
        }
    }
    $kpis['unidades'] = count($unidadSet);
} catch (Throwable $e) {
    $pageError = $e->getMessage();
    $rows = [];
}

$apuntes = [];
$apuntesError = '';
try {
    $apuntes = comb_apuntes_listar($conn, $rows, $usuarioApuntes, $canAddEmision);
} catch (Throwable $e) {
    if ((int)$e->getCode() === 1146) {
        $apuntesError = 'La tabla de apuntes aún debe instalarse.';
    } else {
        error_log('Error al consultar apuntes de combustible (' . (int)$e->getCode() . ').');
        $apuntesError = 'No se pudieron cargar los apuntes. Actualiza el historial.';
    }
}

$histPrecioKpis = comb_hist_metric($histPrecios, 'precio');
$histExtraKpis = comb_hist_metric($histExtras, 'extra');
$histPromedioKpis = comb_hist_metric($histPromedios, 'pu_promedio');
$histPrecioProductos = comb_hist_products($histPrecios);
$histExtraProductos = comb_hist_products($histExtras);
$histPromedioProductos = comb_hist_products($histPromedios);

$nombreUsuario = trim(($_SESSION['nombre'] ?? '') . ' ' . ($_SESSION['apellido'] ?? ''));
if ($nombreUsuario === '') {
    $nombreUsuario = $_SESSION['usuario'] ?? 'Usuario';
}
$dniUsuario = $_SESSION['dni'] ?? '';

$selectedGrifoLabel = 'Todos los grifos';
foreach ($grifos as $g) {
    if ($grifo !== 'TODOS' && (int)$g['clm_esp_id'] === (int)$grifo) {
        $selectedGrifoLabel = $g['nombre'];
        break;
    }
}

$selectedProductoLabel = 'Todos los combustibles';
foreach ($productos as $p) {
    if ($producto !== 'TODOS' && (int)$p['clm_alm_producto_id'] === (int)$producto) {
        $selectedProductoLabel = trim(($p['clm_alm_producto_codigo'] ?? '') . ' - ' . ($p['clm_alm_producto_NOMBRE'] ?? ''));
        break;
    }
}

$tipoLabel = $tipo === 'TODOS' ? 'Todos los tipos' : comb_tipo_label($tipo);
$grupoLabel = $grupo === 'TODOS' ? 'Todos los grupos' : $grupo;
$placaLabel = $placa === '' ? 'Todas las placas' : $placa;
$periodoLabel = 'Registro: ' . comb_period_label($desde, $hasta);
$emisionLabel = 'Emisión: ' . comb_period_label($desdeEmision, $hastaEmision);

define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
require_once __DIR__ . '/../layout/sidebar_n360.php';
require_once __DIR__ . '/../layout/header_n360.php';
require_once __DIR__ . '/../layout/footer_n360.php';
require_once __DIR__ . '/../layout/content_n360.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Combustible | Historial Norte360</title>
    <link rel="icon" href="<?= n360_asset('img/norte360.png') ?>" type="image/png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/header_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/sidebar_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/main_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/footer_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/content_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/inventario_stock_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/combustible_historial_n360.css?emision=5&observacion=2&duenos=1&clasificacion=1&resumen=clasificacion&apuntes=1&sugerencia-emision=1&consolidado-duenos=2&excel-emision=1&saldos=3&comparar-fechas=2&kardex=1') ?>">
</head>
<body>
<?php n360_render_sidebar(); ?>
<?php n360_render_header(['title' => 'Combustible', 'subtitle' => 'Historial operativo']); ?>

<div class="n360-main">
    <?php n360_render_content_separator('top'); ?>

    <main class="n360-content n360-stock-page n360-comb-page">
        <section class="stock-hero comb-hero">
            <div class="comb-hero-main">
                <div>
                    <span class="stock-eyebrow"><i class="bi bi-fuel-pump-fill"></i> Combustible - Historial operativo</span>
                    <h1>Historial de combustible</h1>
                    <p>Lectura operativa de entradas AB, salidas CM y movimientos por grifo, producto y unidad.</p>
                </div>
            </div>
            <div class="stock-hero-actions comb-hero-actions">
                <button type="button" class="stock-btn stock-btn--soft" data-comb-apuntes-open aria-haspopup="dialog">
                    <i class="bi bi-journal-text" aria-hidden="true"></i> Apuntes
                </button>
                <button type="button" class="stock-btn stock-btn--primary" data-combustible-export-pdf>
                    <i class="bi bi-file-earmark-pdf"></i> Descargar PDF
                </button>
                <button type="button" class="stock-btn stock-btn--soft" data-combustible-export-excel>
                    <i class="bi bi-file-earmark-excel"></i> Excel
                </button>
            </div>
        </section>

        <section class="comb-history-tools" aria-label="Historiales de precios de combustible">
            <div>
                <span>Consultas auxiliares</span>
                <strong>Precios, extras y PU promedio</strong>
            </div>
            <div class="comb-history-tools__actions">
                <button type="button" class="stock-btn stock-btn--soft" data-comb-open-modal="modalHistPrecio">
                    <i class="bi bi-clock-history"></i> Hist. precios
                </button>
                <button type="button" class="stock-btn stock-btn--soft" data-comb-open-modal="modalHistExtra">
                    <i class="bi bi-plus-circle"></i> Precio extra
                </button>
                <button type="button" class="stock-btn stock-btn--soft" data-comb-open-modal="modalHistPromedio">
                    <i class="bi bi-graph-up-arrow"></i> PU promedio
                </button>
            </div>
        </section>

        <?php if ($pageError !== ''): ?>
            <div class="stock-alert stock-alert--danger">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <?= comb_h($pageError) ?>
            </div>
        <?php endif; ?>

        <section class="stock-kpis comb-kpis" aria-label="Resumen de combustible">
            <article class="stock-kpi">
                <span>Movimientos</span>
                <strong data-combustible-visible-count><?= number_format($kpis['movimientos']) ?></strong>
            </article>
            <article class="stock-kpi stock-kpi--green">
                <span>Entradas (cantidad)</span>
                <strong data-comb-kpi="entradas"><?= comb_fmt_qty($kpis['entradas']) ?></strong>
            </article>
            <article class="stock-kpi stock-kpi--red">
                <span>Salidas (cantidad)</span>
                <strong data-comb-kpi="salidas"><?= comb_fmt_qty($kpis['salidas']) ?></strong>
            </article>
            <article class="stock-kpi stock-kpi--blue">
                <span>Saldo neto (cant)</span>
                <strong data-comb-kpi="balance"><?= comb_fmt_qty($kpis['balance']) ?></strong>
            </article>
            <article class="stock-kpi stock-kpi--amber">
                <span>Entradas (S/.)</span>
                <strong data-comb-kpi="monto_entradas"><?= comb_fmt_money($kpis['monto_entradas']) ?></strong>
            </article>
        </section>

        <form class="stock-filters stock-filters--history comb-filters" method="GET" autocomplete="off">
            <label class="stock-field">
                <span>Registro desde</span>
                <input type="date" name="desde" value="<?= comb_h($desde) ?>">
            </label>
            <label class="stock-field">
                <span>Registro hasta</span>
                <input type="date" name="hasta" value="<?= comb_h($hasta) ?>">
            </label>
            <label class="stock-field">
                <span>Emisión desde</span>
                <input type="date" name="desde_emision" value="<?= comb_h($desdeEmision) ?>">
            </label>
            <label class="stock-field">
                <span>Emisión hasta</span>
                <input type="date" name="hasta_emision" value="<?= comb_h($hastaEmision) ?>">
            </label>
            <label class="stock-field">
                <span>Tipo</span>
                <select name="tipo">
                    <?php foreach ($tiposValidos as $tipoOption): ?>
                        <option value="<?= comb_h($tipoOption) ?>" <?= $tipo === $tipoOption ? 'selected' : '' ?>>
                            <?= comb_h($tipoOption === 'TODOS' ? 'TODOS' : comb_tipo_label($tipoOption)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="stock-field">
                <span>Producto</span>
                <select name="producto">
                    <option value="TODOS">TODOS</option>
                    <?php foreach ($productos as $p): ?>
                        <option value="<?= (int)$p['clm_alm_producto_id'] ?>"
                                data-comb-codigo="<?= comb_h(trim((string)($p['clm_alm_producto_codigo'] ?? ''))) ?>"
                                <?= $producto !== 'TODOS' && (int)$producto === (int)$p['clm_alm_producto_id'] ? 'selected' : '' ?>>
                            <?= comb_h(($p['clm_alm_producto_codigo'] ?? '') . ' - ' . ($p['clm_alm_producto_NOMBRE'] ?? '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="stock-field">
                <span>Grifo</span>
                <select name="grifo">
                    <option value="TODOS">TODOS</option>
                    <?php foreach ($grifos as $g): ?>
                        <option value="<?= (int)$g['clm_esp_id'] ?>" <?= $grifo !== 'TODOS' && (int)$grifo === (int)$g['clm_esp_id'] ? 'selected' : '' ?>>
                            <?= comb_h($g['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="stock-field">
                <span>Grupo</span>
                <select name="grupo">
                    <?php foreach ($gruposValidos as $grupoOption): ?>
                        <option value="<?= comb_h($grupoOption) ?>" <?= $grupo === $grupoOption ? 'selected' : '' ?>>
                            <?= comb_h($grupoOption) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="stock-field">
                <span>Placa contiene</span>
                <input type="text" name="placa" value="<?= comb_h($placa) ?>" placeholder="ABC-321 o 158" autocomplete="off">
            </label>
            <label class="stock-field stock-field--search comb-filter-search">
                <span>Buscar</span>
                <i class="bi bi-search"></i>
                <input type="search" name="buscar" value="<?= comb_h($buscar) ?>" placeholder="Nota, producto, observacion..." data-combustible-search autocomplete="off">
            </label>
            <div class="stock-filter-actions">
                <button type="submit" class="stock-btn stock-btn--primary"><i class="bi bi-funnel"></i> Filtrar</button>
                <a class="stock-btn stock-btn--soft" href="historial_combustible.php"><i class="bi bi-x-circle"></i> Limpiar</a>
            </div>
        </form>

        <section class="comb-kardex-actions" aria-labelledby="combSaldosTitulo">
            <div>
                <h2 id="combSaldosTitulo">Saldos por emisión</h2>
                <small>Con los filtros del historial</small>
            </div>
            <button type="button" class="comb-kardex-btn" data-comb-resumen-open="vdc" aria-haspopup="dialog" aria-controls="combResumen">
                <i class="bi bi-calendar2-week" aria-hidden="true"></i>
                <span><strong>Kardex VDC</strong><small>Fecha de emisión, hora y VDC</small></span>
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </button>
            <button type="button" class="comb-kardex-btn" data-comb-resumen-open="registro" aria-haspopup="dialog" aria-controls="combResumen">
                <i class="bi bi-clock-history" aria-hidden="true"></i>
                <span><strong>Kardex de registro</strong><small>Fecha y hora de registro en el sistema</small></span>
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
            </button>
        </section>

        <section class="stock-table-card comb-table-card">
            <header class="stock-table-head">
                <div>
                    <h2>Bitacora de movimientos</h2>
                    <p>Columnas operativas equivalentes al historial de combustible del sistema de escritorio.</p>
                    <div class="comb-table-options">
                        <label class="comb-additional-price-toggle">
                            <input type="checkbox" data-comb-hide-additional-price autocomplete="off">
                            <span>Ocultar precio adicional</span>
                        </label>
                        <label class="comb-owner-toggle">
                            <input type="checkbox" data-comb-show-owners autocomplete="off">
                            <span>Mostrar dueños de placas</span>
                        </label>
                        <label class="comb-classification-toggle">
                            <input type="checkbox" data-comb-show-classification autocomplete="off">
                            <span>Mostrar clasificación</span>
                        </label>
                    </div>
                </div>
                <span class="stock-pill" data-combustible-visible-pill><?= number_format($kpis['movimientos']) ?> registros</span>
            </header>

            <?php if ($canAddEmision): ?>
                <div class="comb-date-filters" data-comb-date-filters role="group" aria-label="Revisión de fechas en las filas cargadas">
                    <label>
                        <span>Comparar fechas</span>
                        <select data-comb-date-compare autocomplete="off">
                            <option value="">Todas</option>
                            <option value="diferencias">Alguna diferencia</option>
                            <option value="emision_registro">Emisión ≠ registro</option>
                            <option value="obs_registro">Observación ≠ registro</option>
                            <option value="obs_emision">Observación ≠ emisión</option>
                            <option value="coinciden">Las tres coinciden</option>
                            <option value="sin_obs">Sin fecha en observación</option>
                            <option value="varias_obs">Varias fechas en observación</option>
                        </select>
                    </label>
                    <label>
                        <span>Pendientes de emisión</span>
                        <select data-comb-date-pending autocomplete="off">
                            <option value="">Todos los movimientos</option>
                            <option value="fecha">Falta fecha de emisión</option>
                            <option value="hora">Falta hora de emisión</option>
                        </select>
                    </label>
                    <button type="button" class="stock-btn stock-btn--soft" data-comb-date-reset disabled>
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restablecer
                    </button>
                    <span class="comb-diff-count" data-comb-date-count hidden></span>
                </div>
            <?php endif; ?>

            <div class="stock-table-wrap">
                <table class="stock-table comb-table" data-combustible-table>
                    <thead>
                        <tr>
                            <th>Mov.</th>
                            <th>Fecha/Hora</th>
                            <th>Tipo</th>
                            <th>Correlativo Nota</th>
                            <th>Grifo</th>
                            <th>Producto</th>
                            <th>Und</th>
                            <th>Placa</th>
                            <th data-comb-owner-column hidden>Dueño</th>
                            <th class="stock-num">Cantidad</th>
                            <th class="stock-num">PU (calc)</th>
                            <th class="stock-num">Monto</th>
                            <th>Fecha de emisión</th>
                            <th>Observacion</th>
                            <th data-comb-classification-column hidden>Clasificación</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr data-combustible-empty <?= $rows ? 'hidden' : '' ?>>
                            <td colspan="13" class="stock-empty">No hay movimientos para los filtros actuales.</td>
                        </tr>
                        <?php if ($rows): ?>
                            <?php foreach ($rows as $row):
                                $tipoRow = strtoupper((string)($row['tipo'] ?? ''));
                                $fechaEmision = comb_valid_date($row['fecha_emision'], '');
                                $horaEmision = $row['hora_emision'];
                                $emisionDisplay = comb_emission_display($fechaEmision, $horaEmision);
                                [$fechaVisible, $horaVisible] = array_pad(explode(' ', $emisionDisplay, 2), 2, '');
                                $agregarFecha = $canAddEmision && $row['fecha_emision'] === null;
                                $agregarHora = $canAddEmision && $emisionHoraDisponible && $fechaEmision !== '' && $horaEmision === null;
                                $searchBlob = implode(' ', [
                                    $row['id_mov'] ?? '',
                                    $row['fecha'] ?? '',
                                    $row['tipo'] ?? '',
                                    $row['nota'] ?? '',
                                    $row['grifo'] ?? '',
                                    $row['producto'] ?? '',
                                    $row['unidad'] ?? '',
                                    $row['bus'] ?? '',
                                    $row['placa'] ?? '',
                                    $row['observacion'] ?? '',
                                    $fechaEmision,
                                    $emisionDisplay,
                                ]);
                                $unidadTxt = comb_vehicle_label($row['bus'] ?? '', $row['placa'] ?? '');
                                $clasificacion = comb_observacion_clasificacion($row['observacion'] ?? '');
                                if ($canAddEmision) {
                                    $fechasObs = comb_observation_dates($row['observacion'] ?? '');
                                    $fechaSugerida = count($fechasObs) === 1 ? $fechasObs[0] : '';
                                }
                            ?>
                                <tr data-combustible-row
                                    data-search="<?= comb_h(strtolower($searchBlob)) ?>"
                                    data-tipo="<?= comb_h($tipoRow) ?>"
                                    data-fecha-registro="<?= comb_h((string)($row['fecha'] ?? '')) ?>"
                                    data-producto-id="<?= (int)$row['id_producto'] ?>"
                                    data-grifo-id="<?= (int)$row['id_grifo'] ?>"
                                    <?php if ($canAddEmision): ?>
                                        data-dia-registro="<?= comb_h(comb_valid_date(substr((string)$row['fecha'], 0, 10), '')) ?>"
                                        data-dia-observacion="<?= comb_h($fechaSugerida) ?>"
                                        <?= count($fechasObs) > 1 ? 'data-varias-fechas' : '' ?>
                                        data-hora-emision="<?= comb_h($horaVisible) ?>"
                                    <?php endif; ?>
                                    data-fecha-emision="<?= comb_h($fechaEmision) ?>"
                                    data-cantidad="<?= comb_h((string)($row['cantidad'] ?? 0)) ?>"
                                    data-monto="<?= comb_h((string)($row['monto'] ?? 0)) ?>">
                                    <td><span class="stock-code"><?= comb_h($row['id_mov'] ?? '-') ?></span></td>
                                    <td><?= comb_h(comb_fecha_display($row['fecha'] ?? '')) ?></td>
                                    <td><span class="comb-type comb-type--<?= comb_h(comb_tipo_class($tipoRow)) ?>"><?= comb_h(comb_tipo_label($tipoRow)) ?></span></td>
                                    <td data-comb-export-text="<?= comb_h(comb_text($row['nota'] ?? '')) ?>">
                                        <div class="comb-note-cell">
                                            <span class="stock-code"><?= comb_h(comb_text($row['nota'] ?? '')) ?></span>
                                            <?php if (comb_text($row['nota'] ?? '') !== '-'): ?>
                                                <button type="button"
                                                        class="comb-note-pdf-btn"
                                                        data-n360-note-download
                                                        data-movement-id="<?= (int)($row['id_mov'] ?? 0) ?>"
                                                        title="Descargar nota PDF"
                                                        aria-label="Descargar PDF de nota <?= comb_h(comb_text($row['nota'] ?? '')) ?>">
                                                    <i class="bi bi-file-earmark-pdf"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?= comb_h(comb_text($row['grifo'] ?? '')) ?></td>
                                    <td><div class="comb-product"><strong><?= comb_h(comb_text($row['producto'] ?? '')) ?></strong></div></td>
                                    <td><?= comb_h(comb_text($row['unidad'] ?? '')) ?></td>
                                    <td><span class="comb-unit"><?= comb_h($unidadTxt) ?></span></td>
                                    <td class="comb-owner-cell" data-comb-owner-column hidden><?= comb_h(comb_text($row['dueno'] ?? '', '—')) ?></td>
                                    <td class="stock-num"><?= comb_h(comb_fmt_qty($row['cantidad'] ?? 0)) ?></td>
                                    <td class="stock-num"><?= comb_h(comb_fmt_pu($row['precio_unitario'] ?? null)) ?></td>
                                    <td class="stock-num"><?= comb_h(comb_fmt_money($row['monto'] ?? 0)) ?></td>
                                    <td class="comb-emision-cell" data-comb-export-text="<?= comb_h($emisionDisplay) ?>">
                                        <span><?= comb_h($fechaVisible) ?><?php if ($horaVisible !== ''): ?> <span class="comb-emision-time"><?= comb_h($horaVisible) ?></span><?php endif; ?></span>
                                        <?php if ($agregarFecha): ?>
                                            <?php if ($fechaSugerida !== ''): ?>
                                                <?php $fechaSugeridaDisplay = date('d/m/Y', strtotime($fechaSugerida)); ?>
                                                <button type="button" class="comb-emision-add comb-emision-suggest"
                                                        data-comb-emision-suggest="<?= comb_h($fechaSugerida) ?>" data-movement-id="<?= (int)$row['id_mov'] ?>"
                                                        aria-label="Usar fecha de emisión sugerida <?= comb_h($fechaSugeridaDisplay) ?> del movimiento <?= (int)$row['id_mov'] ?>">
                                                    <i class="bi bi-calendar-check" aria-hidden="true"></i> Usar <?= comb_h($fechaSugeridaDisplay) ?>
                                                </button>
                                                <p class="comb-emision-message" data-comb-emision-suggestion-message role="alert"></p>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($agregarFecha || $agregarHora): ?>
                                            <button type="button" class="comb-emision-add<?= $agregarHora ? ' comb-emision-add--hour' : '' ?>"
                                                    data-comb-emision-add data-movement-id="<?= (int)$row['id_mov'] ?>"
                                                    aria-label="Agregar <?= $agregarFecha ? 'fecha' : 'hora' ?> de emisión al movimiento <?= (int)$row['id_mov'] ?>">
                                                <i class="bi <?= $agregarFecha ? 'bi-calendar-plus' : 'bi-clock' ?>" aria-hidden="true"></i>
                                                <span><?= $agregarFecha ? 'Agregar fecha' : 'Agregar hora' ?></span>
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span data-comb-obs-text><?= comb_observacion_html($row['observacion'] ?? '') ?></span>
                                        <?php if ($canAddEmision): ?>
                                            <div class="comb-date-check" data-comb-date-check></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="comb-classification-cell" data-comb-classification-column hidden>
                                        <span class="comb-classification comb-classification--<?= comb_h($clasificacion['class']) ?>"><?= comb_h($clasificacion['label']) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

    <?php n360_render_content_separator('bottom'); ?>
</div>


<?php if ($canAddEmision): ?>
<dialog class="comb-emision-dialog" data-comb-emision-dialog aria-labelledby="combEmisionTitle">
    <form method="POST" action="historial_combustible.php" data-comb-emision-form>
        <header class="comb-emision-dialog__head">
            <div>
                <h2 id="combEmisionTitle">Agregar fecha de emisión</h2>
                <p data-comb-emision-movement></p>
            </div>
            <button type="button" class="comb-emision-close" data-comb-emision-cancel aria-label="Cerrar">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </header>
        <input type="hidden" name="action" value="guardar_fecha_emision">
        <input type="hidden" name="csrf" value="<?= comb_h($_SESSION['comb_hist_emision_csrf']) ?>">
        <input type="hidden" name="id_mov">
        <label class="stock-field">
            <span>Fecha de emisión</span>
            <input type="date" name="fecha_emision" min="1000-01-01" max="9999-12-31" required>
        </label>
        <?php if ($emisionHoraDisponible): ?>
            <label class="stock-field">
                <span>Hora de emisión <small data-comb-emision-time-optional>(opcional)</small></span>
                <input type="time" name="hora_emision">
            </label>
        <?php endif; ?>
        <p class="comb-emision-message" data-comb-emision-message role="alert"></p>
        <div class="comb-emision-dialog__actions">
            <button type="button" class="stock-btn stock-btn--soft" data-comb-emision-cancel>Cancelar</button>
            <button type="submit" class="stock-btn stock-btn--primary"><i class="bi bi-check-lg" aria-hidden="true"></i> <span data-comb-emision-submit>Guardar fecha</span></button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<dialog class="comb-emision-dialog comb-apuntes-dialog" data-comb-apuntes aria-labelledby="combApuntesTitle">
    <header class="comb-emision-dialog__head">
        <div>
            <h2 id="combApuntesTitle">Apuntes de combustible</h2>
            <p>Apuntes sin movimiento y de los movimientos visibles</p>
        </div>
        <button type="button" class="comb-emision-close" data-comb-apuntes-close aria-label="Cerrar apuntes">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
    </header>
    <div class="comb-apuntes-toolbar">
        <label class="stock-field">
            <span>Movimiento</span>
            <select data-comb-apuntes-filtro></select>
        </label>
        <button type="button" class="stock-btn stock-btn--primary" data-comb-apuntes-nuevo hidden>
            <i class="bi bi-plus-lg" aria-hidden="true"></i> Nuevo apunte
        </button>
    </div>
    <p class="comb-emision-message" data-comb-apuntes-error role="alert"></p>
    <form class="comb-apuntes-form" data-comb-apuntes-form hidden>
        <h3 data-comb-apuntes-titulo>Nuevo apunte</h3>
        <label class="stock-field">
            <span>Movimiento asociado (opcional)</span>
            <select name="id_movimiento"></select>
        </label>
        <label class="stock-field">
            <span>Nota</span>
            <textarea name="nota" rows="3" maxlength="2000" required></textarea>
        </label>
        <div class="comb-apuntes-acciones">
            <button type="submit" class="stock-btn stock-btn--primary">Guardar apunte</button>
            <button type="button" class="stock-btn stock-btn--soft" data-comb-apuntes-cancelar>Cancelar</button>
        </div>
    </form>
    <p class="comb-resumen-status" data-comb-apuntes-status role="status"></p>
    <div class="stock-table-wrap comb-apuntes-wrap">
        <table class="stock-table" aria-label="Apuntes por movimiento">
            <thead>
                <tr>
                    <th scope="col">Movimiento</th>
                    <th scope="col">Nota</th>
                    <th scope="col">Autor</th>
                    <th scope="col">Fecha</th>
                    <th scope="col">Acciones</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</dialog>
<script type="application/json" data-comb-apuntes-config><?= json_encode(
    ['apuntes' => $apuntes, 'error' => $apuntesError, 'csrf' => $usuarioApuntes > 0 ? ($_SESSION['comb_hist_apuntes_csrf'] ?? '') : ''],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
) ?></script>

<dialog id="combResumen" class="comb-emision-dialog comb-resumen-dialog" data-comb-resumen aria-labelledby="combResumenTitle">
    <header class="comb-emision-dialog__head">
        <div>
            <h2 id="combResumenTitle">Saldos y movimientos por fecha de emisión</h2>
            <p data-comb-resumen-status role="status"></p>
        </div>
        <button type="button" class="comb-emision-close" data-comb-resumen-close aria-label="Cerrar resumen">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
    </header>
    <div class="comb-resumen-toolbar">
        <label class="stock-field">
            <span>Tipo de movimiento</span>
            <select data-comb-resumen-tipo autocomplete="off">
                <option value="TODOS">Entradas y salidas</option>
                <option value="ENTRADA">Entradas</option>
                <option value="SALIDA">Salidas</option>
            </select>
        </label>
        <label class="stock-field">
            <span>Producto</span>
            <select data-comb-resumen-producto autocomplete="off"></select>
        </label>
        <button type="button" class="stock-btn stock-btn--primary" data-comb-resumen-pdf>
            <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Generar PDF
        </button>
        <button type="button" class="stock-btn stock-btn--soft" data-comb-resumen-excel>
            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Descargar Excel
        </button>
        <fieldset class="comb-resumen-clasificaciones" data-comb-resumen-clasificaciones hidden>
            <legend>Clasificación</legend>
            <div class="comb-resumen-clasificaciones__opciones" data-comb-resumen-clasificaciones-opciones></div>
        </fieldset>
        <label class="stock-check">
            <input type="checkbox" data-comb-resumen-diario autocomplete="off">
            <span>Solo resumen diario</span>
        </label>
    </div>
    <div class="comb-kardex-criterio" data-comb-criterio>
        <p><strong>Orden del kardex</strong> <span data-comb-orden></span></p>
        <details>
            <summary>Filtros y saldo inicial <span data-comb-rangos></span></summary>
            <p><strong>Historial</strong> <span data-comb-filtros></span></p>
            <p><strong>Selección del modal</strong> <span data-comb-seleccion></span></p>
            <p data-comb-apertura></p>
        </details>
    </div>
    <?php if (count($rows) >= 3000): ?>
        <p class="comb-resumen-limit" data-comb-resumen-limit>
            El historial alcanzó el límite de 3 000 filas. Acota las fechas para incluir todos los movimientos del período.
        </p>
    <?php endif; ?>
    <p class="comb-resumen-status" data-comb-resumen-error role="alert" hidden></p>
    <div class="comb-resumen-grid">
        <details class="comb-resumen-saldos" data-comb-resumen-saldos hidden open>
            <summary id="combResumenSaldos">
                <i class="bi bi-receipt" aria-hidden="true"></i>
                <span data-comb-kardex-titulo>Kardex por emisión</span>
                <span class="comb-resumen-cuenta" aria-live="polite"></span>
            </summary>
            <div class="comb-kardex-totales" data-comb-kardex-totales></div>
            <div class="comb-periodos-filtro">
                <input type="search" class="form-control form-control-sm" data-comb-buscar-periodo
                       aria-label="Buscar en los períodos" aria-describedby="combAyudaPeriodos"
                       placeholder="Buscar factura, movimiento, VDC, placa o nota" autocomplete="off">
                <span id="combAyudaPeriodos">La búsqueda solo filtra esta vista.</span>
            </div>
            <div class="comb-kardex-scroll" tabindex="0" role="region" aria-labelledby="combResumenSaldos">
                <table class="comb-kardex" aria-labelledby="combResumenSaldos">
                    <thead>
                        <tr>
                            <th scope="col">Emisión</th>
                            <th scope="col">Movimiento</th>
                            <th scope="col">Referencia</th>
                            <th scope="col" class="stock-num">Entrada</th>
                            <th scope="col" class="stock-num">Salida</th>
                            <th scope="col" class="stock-num">Saldo</th>
                            <th scope="col" class="stock-num">Importe (S/)</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
                <p class="comb-periodos-vacio" hidden>No hay períodos que coincidan con los filtros y la búsqueda.</p>
            </div>
        </details>
        <aside class="comb-resumen-lateral" aria-label="Resúmenes de movimientos">
            <?php foreach (['ENTRADA' => 'Entradas', 'SALIDA' => 'Salidas'] as $tipoResumen => $tituloResumen): ?>
                <details data-comb-resumen-panel="<?= $tipoResumen ?>" open>
                    <summary id="combResumen<?= $tipoResumen ?>">
                        <i class="bi <?= $tipoResumen === 'ENTRADA' ? 'bi-arrow-down-left' : 'bi-arrow-up-right' ?>" aria-hidden="true"></i>
                        <?= $tituloResumen ?>
                        <span class="comb-resumen-cuenta"></span>
                    </summary>
                    <div class="stock-table-wrap comb-resumen-wrap">
                        <table class="stock-table" aria-labelledby="combResumen<?= $tipoResumen ?>">
                            <thead>
                                <tr>
                                    <th scope="col" title="Fecha de emisión">Emisión</th>
                                    <th scope="col">Producto</th>
                                    <th scope="col" data-comb-resumen-clasificacion-col hidden>Clasificación</th>
                                    <th scope="col">Und.</th>
                                    <th scope="col" class="stock-num" title="Movimientos">Mov.</th>
                                    <th scope="col" class="stock-num">Cantidad</th>
                                    <th scope="col" class="stock-num">Importe (S/)</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </details>
            <?php endforeach; ?>
            <details class="comb-resumen-duenos" data-comb-resumen-duenos hidden>
                <summary id="combResumenDuenos">
                    <i class="bi bi-people" aria-hidden="true"></i>
                    Consolidado por dueño
                    <span class="comb-resumen-cuenta"></span>
                </summary>
                <div class="stock-table-wrap comb-resumen-wrap">
                    <table class="stock-table" aria-labelledby="combResumenDuenos">
                        <thead>
                            <tr>
                                <th scope="col">Dueño</th>
                                <th scope="col" data-comb-resumen-clasificacion-col hidden>Clasificación</th>
                                <th scope="col" class="stock-num" title="Movimientos">Mov.</th>
                                <th scope="col" class="stock-num">Galones</th>
                                <th scope="col" class="stock-num">Importe (S/)</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </details>
        </aside>
    </div>
</dialog>

<div class="modal fade comb-price-modal" id="modalHistPrecio" tabindex="-1" aria-labelledby="modalHistPrecioLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header comb-price-modal__header">
                <div>
                    <span><i class="bi bi-clock-history"></i> Historial operativo</span>
                    <h2 class="modal-title" id="modalHistPrecioLabel">Historial de precios de combustible</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-comb-modal-close aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="comb-price-modal__toolbar">
                    <label>
                        <span>Producto</span>
                        <select data-comb-modal-filter>
                            <option value="__ALL__">Todos los productos</option>
                            <?php foreach ($histPrecioProductos as $prod): ?>
                                <option value="<?= comb_h($prod) ?>"><?= comb_h($prod) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="stock-btn stock-btn--primary" data-comb-modal-export-pdf data-modal-id="modalHistPrecio" data-report-title="HISTORIAL DE PRECIOS DE COMBUSTIBLE" data-doc-code="COM_RPT_HIST_PRECIOS_COMB">
                        <i class="bi bi-file-earmark-pdf"></i> PDF
                    </button>
                </div>
                <div class="comb-price-kpis">
                    <article><span>Cambios</span><strong data-modal-kpi="count"><?= number_format($histPrecioKpis['count']) ?></strong></article>
                    <article><span>Minimo</span><strong data-modal-kpi="min"><?= comb_price_display($histPrecioKpis['min']) ?></strong></article>
                    <article><span>Maximo</span><strong data-modal-kpi="max"><?= comb_price_display($histPrecioKpis['max']) ?></strong></article>
                    <article><span>Promedio</span><strong data-modal-kpi="avg"><?= comb_price_display($histPrecioKpis['avg']) ?></strong></article>
                    <article><span>Ultimo</span><strong data-modal-kpi="last"><?= comb_price_display($histPrecioKpis['last']) ?></strong></article>
                </div>
                <div class="stock-table-wrap comb-modal-table-wrap">
                    <table class="stock-table comb-modal-table">
                        <thead>
                            <tr>
                                <th>Fecha/Hora</th>
                                <th>Producto</th>
                                <th>Und</th>
                                <th class="stock-num">Precio Unit.</th>
                                <th>ID</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$histPrecios): ?>
                                <tr><td colspan="5" class="stock-empty">No hay historial de precios registrado.</td></tr>
                            <?php else: ?>
                                <?php foreach ($histPrecios as $row): ?>
                                    <tr data-comb-price-row data-product="<?= comb_h($row['producto'] ?? '') ?>" data-metric-value="<?= comb_h(comb_price_metric($row['precio'] ?? null)) ?>">
                                        <td><?= comb_h(comb_fecha_display($row['fechahora'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['producto'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['unidad'] ?? '')) ?></td>
                                        <td class="stock-num"><?= comb_h(comb_price_display($row['precio'] ?? null)) ?></td>
                                        <td><span class="stock-code"><?= comb_h($row['id_hist'] ?? '-') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade comb-price-modal" id="modalHistExtra" tabindex="-1" aria-labelledby="modalHistExtraLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header comb-price-modal__header">
                <div>
                    <span><i class="bi bi-plus-circle"></i> Historial operativo</span>
                    <h2 class="modal-title" id="modalHistExtraLabel">Historial de precios extra</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-comb-modal-close aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="comb-price-modal__toolbar">
                    <label>
                        <span>Producto</span>
                        <select data-comb-modal-filter>
                            <option value="__ALL__">Todos los productos</option>
                            <?php foreach ($histExtraProductos as $prod): ?>
                                <option value="<?= comb_h($prod) ?>"><?= comb_h($prod) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="stock-btn stock-btn--primary" data-comb-modal-export-pdf data-modal-id="modalHistExtra" data-report-title="HISTORIAL DE EXTRAS DE COMBUSTIBLE" data-doc-code="COM_RPT_HIST_EXTRAS_COMB">
                        <i class="bi bi-file-earmark-pdf"></i> PDF
                    </button>
                </div>
                <div class="comb-price-kpis">
                    <article><span>Extras</span><strong data-modal-kpi="count"><?= number_format($histExtraKpis['count']) ?></strong></article>
                    <article><span>Minimo</span><strong data-modal-kpi="min"><?= comb_price_display($histExtraKpis['min']) ?></strong></article>
                    <article><span>Maximo</span><strong data-modal-kpi="max"><?= comb_price_display($histExtraKpis['max']) ?></strong></article>
                    <article><span>Promedio</span><strong data-modal-kpi="avg"><?= comb_price_display($histExtraKpis['avg']) ?></strong></article>
                    <article><span>Ultimo</span><strong data-modal-kpi="last"><?= comb_price_display($histExtraKpis['last']) ?></strong></article>
                </div>
                <div class="stock-table-wrap comb-modal-table-wrap">
                    <table class="stock-table comb-modal-table">
                        <thead>
                            <tr>
                                <th>Fecha/Hora</th>
                                <th>Producto</th>
                                <th>Und</th>
                                <th class="stock-num">Extra Unit.</th>
                                <th>ID</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$histExtras): ?>
                                <tr><td colspan="5" class="stock-empty">No hay historial de extras registrado.</td></tr>
                            <?php else: ?>
                                <?php foreach ($histExtras as $row): ?>
                                    <tr data-comb-price-row data-product="<?= comb_h($row['producto'] ?? '') ?>" data-metric-value="<?= comb_h(comb_price_metric($row['extra'] ?? null)) ?>">
                                        <td><?= comb_h(comb_fecha_display($row['fechahora'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['producto'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['unidad'] ?? '')) ?></td>
                                        <td class="stock-num"><?= comb_h(comb_price_display($row['extra'] ?? null)) ?></td>
                                        <td><span class="stock-code"><?= comb_h($row['id_hist'] ?? '-') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade comb-price-modal comb-price-modal--wide" id="modalHistPromedio" tabindex="-1" aria-labelledby="modalHistPromedioLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header comb-price-modal__header">
                <div>
                    <span><i class="bi bi-graph-up-arrow"></i> Historial operativo</span>
                    <h2 class="modal-title" id="modalHistPromedioLabel">Historial de PU promedio</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-comb-modal-close aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="comb-price-note">
                    <strong>Que es el PU promedio?</strong>
                    <p>Se calcula con la regla operativa del sistema: PU promedio = (PU base + PU entrada) / 2. El resultado queda como nueva referencia para salidas posteriores.</p>
                </div>
                <div class="comb-price-modal__toolbar">
                    <label>
                        <span>Producto</span>
                        <select data-comb-modal-filter>
                            <option value="__ALL__">Todos los productos</option>
                            <?php foreach ($histPromedioProductos as $prod): ?>
                                <option value="<?= comb_h($prod) ?>"><?= comb_h($prod) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="stock-btn stock-btn--primary" data-comb-modal-export-pdf data-modal-id="modalHistPromedio" data-report-title="HISTORIAL DE PU PROMEDIO DE COMBUSTIBLE" data-doc-code="COM_RPT_HIST_PREC_PROM_COMB">
                        <i class="bi bi-file-earmark-pdf"></i> PDF
                    </button>
                </div>
                <div class="comb-price-kpis">
                    <article><span>Registros</span><strong data-modal-kpi="count"><?= number_format($histPromedioKpis['count']) ?></strong></article>
                    <article><span>Minimo</span><strong data-modal-kpi="min"><?= comb_price_display($histPromedioKpis['min']) ?></strong></article>
                    <article><span>Maximo</span><strong data-modal-kpi="max"><?= comb_price_display($histPromedioKpis['max']) ?></strong></article>
                    <article><span>Promedio global</span><strong data-modal-kpi="avg"><?= comb_price_display($histPromedioKpis['avg']) ?></strong></article>
                    <article><span>Ultimo</span><strong data-modal-kpi="last"><?= comb_price_display($histPromedioKpis['last']) ?></strong></article>
                </div>
                <div class="stock-table-wrap comb-modal-table-wrap">
                    <table class="stock-table comb-modal-table comb-modal-table--wide">
                        <thead>
                            <tr>
                                <th>Fecha/Hora</th>
                                <th>Producto</th>
                                <th>Und</th>
                                <th>Grifo</th>
                                <th class="stock-num">PU base</th>
                                <th class="stock-num">PU entrada</th>
                                <th class="stock-num">PU promedio</th>
                                <th>Mov.</th>
                                <th>Fuente</th>
                                <th>ID hist.</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$histPromedios): ?>
                                <tr><td colspan="10" class="stock-empty">No hay historial de PU promedio registrado.</td></tr>
                            <?php else: ?>
                                <?php foreach ($histPromedios as $row): ?>
                                    <tr data-comb-price-row data-product="<?= comb_h($row['producto'] ?? '') ?>" data-metric-value="<?= comb_h(comb_price_metric($row['pu_promedio'] ?? null)) ?>">
                                        <td><?= comb_h(comb_fecha_display($row['fechahora'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['producto'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['unidad'] ?? '')) ?></td>
                                        <td><?= comb_h(comb_text($row['grifo'] ?? '')) ?></td>
                                        <td class="stock-num"><?= comb_h(comb_price_display($row['pu_base'] ?? null)) ?></td>
                                        <td class="stock-num"><?= comb_h(comb_price_display($row['pu_entrada'] ?? null)) ?></td>
                                        <td class="stock-num"><?= comb_h(comb_price_display($row['pu_promedio'] ?? null)) ?></td>
                                        <td><span class="stock-code"><?= comb_h($row['id_mov'] ?? '-') ?></span></td>
                                        <td><?= comb_h(comb_text($row['fuente'] ?? '')) ?></td>
                                        <td><span class="stock-code"><?= comb_h($row['id_hist'] ?? '-') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php n360_render_footer(); ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.4/jspdf.plugin.autotable.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<script src="<?= n360_asset('assets/js/formatos/plantillas/n360_pdf_a4.js') ?>"></script>
<script>
window.N360_COMBUSTIBLE_REPORT = {
    title: 'HISTORIAL DE COMBUSTIBLE',
    hastaHoy: <?= json_encode(($hasta === '' || $hasta === $today) && ($hastaEmision === '' || $hastaEmision === $today)) ?>,
    includeDateChecks: <?= json_encode($canAddEmision) ?>,
    subtitle: 'Movimientos operativos por grifo',
    docCode: 'COM_RPT_HIST_COMB',
    period: <?= json_encode($periodoLabel, JSON_UNESCAPED_UNICODE) ?>,
    filters: <?= json_encode([$emisionLabel, $tipoLabel, $selectedProductoLabel, $selectedGrifoLabel, $grupoLabel, $placaLabel], JSON_UNESCAPED_UNICODE) ?>,
    generatedBy: <?= json_encode($nombreUsuario, JSON_UNESCAPED_UNICODE) ?>,
    dni: <?= json_encode((string)$dniUsuario, JSON_UNESCAPED_UNICODE) ?>,
    fileBase: <?= json_encode('Movimientos_Combustible_' . date('Ymd_His'), JSON_UNESCAPED_UNICODE) ?>,
    logoLeft: <?= json_encode(n360_asset('img/icon.png'), JSON_UNESCAPED_SLASHES) ?>,
    logoRight: <?= json_encode(n360_asset('img/norte360_black.png'), JSON_UNESCAPED_SLASHES) ?>
};
window.N360_NOTA_PDF_CONFIG = {
    endpoint: <?= json_encode(n360_base_url('php/nota_pdf_data.php'), JSON_UNESCAPED_SLASHES) ?>,
    userName: <?= json_encode((string)($_SESSION['usuario'] ?? ''), JSON_UNESCAPED_UNICODE) ?>,
    dni: <?= json_encode((string)($_SESSION['DNI'] ?? ''), JSON_UNESCAPED_UNICODE) ?>,
    logoTicket: <?= json_encode(n360_base_url('img/completo.png'), JSON_UNESCAPED_SLASHES) ?>,
    footerLabel: 'NORTE 360'
};
</script>
<script src="<?= n360_asset('assets/js/formatos/notas/n360_notas_common.js') ?>"></script>
<script src="<?= n360_asset('assets/js/formatos/notas/n360_nota_salida_almacen.js') ?>"></script>
<script src="<?= n360_asset('assets/js/formatos/notas/n360_nota_entrada_almacen.js') ?>"></script>
<script src="<?= n360_asset('assets/js/formatos/notas/n360_nota_tanqueada.js') ?>"></script>
<script src="<?= n360_asset('assets/js/formatos/notas/n360_nota_abastecimiento.js') ?>"></script>
<script src="<?= n360_asset('assets/js/nota_pdf_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/combustible_apuntes_n360.js?apuntes=2') ?>"></script>
<script src="<?= n360_asset('assets/js/combustible_historial_n360.js?emision=5&observacion=2&duenos=1&clasificacion=1&resumen=clasificacion&importe=2&apuntes=1&sugerencia-emision=1&detalle-clasificacion=1&consolidado-duenos=2&resaltado-pdf=1&excel-emision=1&orden-vdc=11&comparar-fechas=2&excel-fechas=2&kardex=1') ?>"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
</body>
</html>
