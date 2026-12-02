<?php
ob_start();
session_start();
date_default_timezone_set('America/Lima');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

define('N360_PEAJES', true);
require_once __DIR__ . '/lib/peajes_helpers.php';

function pje_detail_error(int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    ob_clean();
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    pje_detail_error(405, 'Método no permitido.');
}
if (!isset($_SESSION['usuario'])) {
    pje_detail_error(401, 'Tu sesión venció. Inicia sesión nuevamente.');
}
if (!pje_can_modulo(4)) {
    pje_detail_error(403, 'No tienes acceso al módulo Peajes.');
}
session_write_close();

foreach (['desde', 'hasta', 'estacion', 'usuario', 'importacion', 'placa', 'factura', 'buscar'] as $key) {
    if (isset($_GET[$key]) && (!is_string($_GET[$key]) || str_contains($_GET[$key], "\0"))) {
        pje_detail_error(422, 'Los filtros de la exportación no son válidos.');
    }
}
$desde = pje_valid_date($_GET['desde'] ?? '', '');
$hasta = pje_valid_date($_GET['hasta'] ?? '', '');
if ($desde === '' || $hasta === '') {
    pje_detail_error(422, 'Selecciona un rango de fechas válido para exportar.');
}
$where = pje_where(pje_current_filters($desde, $hasta));

$stmt = null;
$streaming = false;
$failed = false;
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
$failureMessage = 'No se pudo completar la exportación del detalle de Peajes.';
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    define('ACCESS_GRANTED', true);
    require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';
    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
        throw new RuntimeException('Conexión no disponible.');
    }
    $conn->set_charset('utf8mb4');

    // Una sola coincidencia del maestro por placa conserva una fila por comprobante.
    $catalogPlate = "TRIM(" . pje_sql_text_expr('clm_placas_PLACA') . ")";
    $movementPlate = "TRIM(" . pje_sql_text_expr('p.clm_pje_NRO_PLACA') . ")";
    $join = "
        LEFT JOIN (
            SELECT $catalogPlate AS placa, MIN(clm_placas_id) AS id
            FROM tb_placas
            WHERE NULLIF($catalogPlate, '') IS NOT NULL
            GROUP BY $catalogPlate
        ) selected_plate ON selected_plate.placa = $movementPlate
        LEFT JOIN tb_placas pl ON pl.clm_placas_id = selected_plate.id
    ";
    $stmt = $conn->prepare(pje_rows_sql($where['sql'], $join));
    $params = $where['params'];
    pje_bind_params($stmt, $where['types'], $params);
    $stmt->execute();
    $metadata = $stmt->result_metadata();
    if (!$metadata) {
        throw new RuntimeException('La consulta no devolvió columnas.');
    }
    $columns = array_column($metadata->fetch_fields(), 'name');
    $metadata->free();
    $row = array_fill(0, count($columns), null);
    $stmt->bind_result(...$row);

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $streaming = true;
    echo json_encode(['columns' => $columns], $jsonFlags), "\n";
    $rowsSent = 0;
    $buffer = '';
    while (($status = $stmt->fetch()) === true) {
        $buffer .= json_encode($row, $jsonFlags) . "\n";
        ++$rowsSent;
        if ($rowsSent % 256 === 0) {
            echo $buffer;
            flush();
            $buffer = '';
            if (connection_aborted()) {
                return;
            }
        }
    }
    if ($status === false) {
        throw new RuntimeException('Error al leer los registros.');
    }
    echo $buffer, json_encode(['end' => $rowsSent], $jsonFlags), "\n";
} catch (Throwable $error) {
    error_log('[Norte360 detalle Excel Peajes] ' . get_class($error) . ' (' . $error->getCode() . ')');
    $failed = true;
} finally {
    if ($stmt instanceof mysqli_stmt) {
        $stmt->close();
    }
    if (isset($conn) && $conn instanceof mysqli && !$conn->connect_error) {
        $conn->close();
    }
}
if ($failed) {
    if (!$streaming) {
        pje_detail_error(500, $failureMessage);
    }
    echo json_encode(['error' => $failureMessage], $jsonFlags), "\n";
}
