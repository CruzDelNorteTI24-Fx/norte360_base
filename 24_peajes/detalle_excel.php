<?php
ob_start();
require_once __DIR__ . '/../layout/session_start_n360.php';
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

foreach (['desde', 'hasta', 'estacion', 'usuario', 'importacion', 'placa', 'factura', 'buscar', 'formato'] as $key) {
    if (isset($_GET[$key]) && (!is_string($_GET[$key]) || str_contains($_GET[$key], "\0"))) {
        pje_detail_error(422, 'Los filtros de la exportación no son válidos.');
    }
}
$format = $_GET['formato'] ?? 'detalle';
if (!in_array($format, ['detalle', 'bd'], true)) {
    pje_detail_error(422, 'El formato de exportación no es válido.');
}
$desde = pje_valid_date($_GET['desde'] ?? '', '');
$hasta = pje_valid_date($_GET['hasta'] ?? '', '');
if ($desde === '' || $hasta === '') {
    pje_detail_error(422, 'Selecciona un rango de fechas válido para exportar.');
}
$where = pje_where(pje_current_filters($desde, $hasta));
$databaseColumns = $format === 'bd' ? [
    'clm_pje_id' => ['ID', 'integer'],
    'clm_pje_AÑO' => ['Año', 'integer'],
    'clm_pje_MES' => ['Mes', 'integer'],
    'clm_pje_RUC' => ['RUC'],
    'clm_pje_TIPOCP' => ['Tipo de comprobante', 'integer'],
    'clm_pje_FECHA' => ['Fecha'],
    'clm_pje_NFACTURA' => ['Factura'],
    'clm_pje_SERIE' => ['Serie'],
    'clm_pje_NUMERO' => ['Número'],
    'clm_pje_MONEDA' => ['Moneda'],
    'clm_pje_TC' => ['Tipo de cambio'],
    'clm_pje_BASENOGRAVSOLES' => ['Base no gravada en soles', 'decimal'],
    'clm_pje_IMPORTE' => ['Importe', 'decimal'],
    'clm_pje_IGV' => ['IGV', 'decimal'],
    'clm_pje_TSD' => ['TSD', 'decimal'],
    'clm_pje_TOTAL' => ['Total', 'decimal'],
    'clm_pje_APLICA_RETENCION' => ['Aplica retención'],
    'clm_pje_CODIGO_TIPOCOMPRA' => ['Código de tipo de compra'],
    'clm_pje_CUENTA' => ['Cuenta'],
    'clm_pje_IGV2' => ['IGV 2'],
    'clm_pje_GLOSA' => ['Glosa'],
    'clm_pje_CODIGO' => ['Código'],
    'clm_pje_DETRACCION' => ['Detracción', 'decimal'],
    'clm_pje_codTN1' => ['Código TN1'],
    'clm_pje_codTN2' => ['Código TN2'],
    'clm_pje_NRO_PLACA' => ['Placa'],
    'clm_pje_CLASIFICACION' => ['Clasificación'],
    'clm_pje_CONTAR' => ['Contar'],
    'clm_pje_FORMULA' => ['Fórmula'],
    'clm_pje_VALIDACION' => ['Validación'],
    'clm_pje_GRUPO' => ['Grupo'],
    'clm_pje_ESTACION_PEAJE' => ['Estación de peaje'],
    'clm_pje_RUTADOC' => ['Ruta del documento'],
    'clm_pje_ULFILTRO' => ['Último filtro'],
    'clm_pje_EVALIDACION' => ['Evaluación de validación'],
    'clm_pje_DECLARACION' => ['Declaración'],
    'clm_pje_FECHA_REGISTRO' => ['Fecha de registro'],
    'clm_pje_DIA_REGISTRO' => ['Día de registro'],
    'clm_pje_USUARIO' => ['Usuario'],
    'clm_pje_fechaimportacion' => ['Fecha de importación'],
    'clm_pje_codimportacion' => ['Código de importación'],
    'clm_pje_ID_USUARIO_IMPORTA' => ['ID de usuario de importación', 'integer'],
] : [];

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

    if ($databaseColumns) {
        $referenceColumns = [
            'clm_pje_SERIE_REFERENCIA' => ['Serie factura referencia'],
            'clm_pje_NUMERO_REFERENCIA' => ['Número factura referencia'],
        ];
        $databaseColumns += array_intersect_key($referenceColumns, array_flip(pje_reference_columns($conn)));
        $fields = array_map(static function (string $column): string {
            $identifier = "p.`$column`";
            return $column === 'clm_pje_RUC' ? "CAST($identifier AS CHAR) AS `clm_pje_RUC`" : $identifier;
        }, array_keys($databaseColumns));
        $sql = 'SELECT ' . implode(', ', $fields)
            . " FROM tb_peajes p WHERE {$where['sql']} ORDER BY p.clm_pje_FECHA DESC, p.clm_pje_id DESC";
    } else {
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
        $sql = pje_rows_sql($where['sql'], $join);
    }
    $stmt = $conn->prepare($sql);
    $params = $where['params'];
    pje_bind_params($stmt, $where['types'], $params);
    $stmt->execute();
    $metadata = $stmt->result_metadata();
    if (!$metadata) {
        throw new RuntimeException('La consulta no devolvió columnas.');
    }
    $columns = array_column($metadata->fetch_fields(), 'name');
    $metadata->free();
    $head = ['columns' => $columns];
    if ($databaseColumns) {
        if ($columns !== array_keys($databaseColumns)) {
            throw new RuntimeException('Las columnas de la consulta no coinciden con el formato de base de datos.');
        }
        $head['databaseHeaders'] = array_values($databaseColumns);
    }
    $row = array_fill(0, count($columns), null);
    $stmt->bind_result(...$row);

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $streaming = true;
    echo json_encode($head, $jsonFlags), "\n";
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
