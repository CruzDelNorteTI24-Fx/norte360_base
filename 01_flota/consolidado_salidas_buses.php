<?php
ob_start();
require_once __DIR__ . '/../layout/session_start_n360.php';
date_default_timezone_set('America/Lima');

if (!isset($_SESSION['usuario'])) {
    header("Location: ../login/login.php");
    exit();
}

define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
require_once __DIR__ . '/../layout/sidebar_n360.php';
require_once __DIR__ . '/../layout/header_n360.php';
require_once __DIR__ . '/../layout/footer_n360.php';
require_once __DIR__ . '/../layout/content_n360.php';
require_once __DIR__ . '/flota_evidencias_ui.php';

$canEdit = n360_puede_vista('f-consalbus') || n360_puede_vista('f-proghist');
$flotaAssigned = ($_SESSION['permisos'] ?? []) === 'all' || in_array(10, n360_permisos());
$canApprove = $flotaAssigned && n360_puede_vista('f-consalbus-aprobar');
if (!n360_puede_modulo(10) || (!$canEdit && !$canApprove && !n360_puede_vista('f-consalbus-ver'))) {
    header("Location: ../login/none_permisos.php");
    exit();
}

// La consulta del historial usa POST, pero no modifica registros.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$canEdit
    && (string)($_POST['action'] ?? '') !== 'audit_history'
    && !($canApprove && in_array((string)($_POST['action'] ?? ''), ['update_approval', 'bulk_update_approval'], true))) {
    csb_json(false, [], 'Tu permiso del consolidado es de solo lectura.', 403);
}

define('ACCESS_GRANTED', true);
require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/flota_consolidado_revision.php';
require_once __DIR__ . '/flota_conductores_orden.php';
require_once __DIR__ . '/flota_contratos.php';
require_once __DIR__ . '/flota_contratos_ui.php';

const CSB_ESTADOS_EDICION_CONDUCTORES = ['OBSERVADO', 'TRANSBORDO', 'TRANSBORDADO'];

function csb_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function csb_route_owner_eddie(?string $owner): bool {
    return preg_match('/(?:^|[^\p{L}\p{N}])(?:eddy|eddie)(?:$|[^\p{L}\p{N}])/iu', trim((string)$owner)) === 1;
}

function csb_uid(): int {
    if (isset($_SESSION['id_usuario']) && is_numeric($_SESSION['id_usuario'])) {
        return (int)$_SESSION['id_usuario'];
    }
    if (isset($_SESSION['web_id_usuario']) && is_numeric($_SESSION['web_id_usuario'])) {
        return (int)$_SESSION['web_id_usuario'];
    }
    return 1;
}

function csb_set_salprog_audit_context(mysqli $conn, string $origen): void {
    $uid = csb_uid();
    $usuario = trim((string)($_SESSION['nombre'] ?? $_SESSION['usuario'] ?? ''));
    $origen = substr(trim($origen), 0, 120);

    $stmt = $conn->prepare(
        'SET @n360_salprog_usuario_id = ?, @n360_salprog_usuario = ?, @n360_salprog_origen = ?'
    );
    if (!$stmt) {
        return;
    }

    $stmt->bind_param('iss', $uid, $usuario, $origen);
    $stmt->execute();
    $stmt->close();
}

function csb_json(bool $ok, array $data = [], string $message = '', int $status = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $ok,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    set_exception_handler(static function (Throwable $e): void {
        csb_json(false, [], 'No se pudo completar la accion: ' . $e->getMessage(), 500);
    });
}

function csb_bind(mysqli_stmt $stmt, string $types, array &$params): void {
    if ($types === '') {
        return;
    }

    $refs = [$types];
    foreach ($params as &$value) {
        $refs[] = &$value;
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
}

function csb_table_exists(mysqli $conn, string $table): bool {
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['total'] ?? 0) > 0;
}

function csb_column_exists(mysqli $conn, string $table, string $column): bool {
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['total'] ?? 0) > 0;
}

function csb_trip_insert_exception(mysqli $conn, int $errno, string $error, string $fallback): RuntimeException {
    if ($errno === 1062 && strpos($error, 'uk_salprog_fecha_prog_placa') !== false) {
        if (!csb_column_exists($conn, 'tb_progbuses_salida_consolidado', 'clm_salprog_hora_manual_key')) {
            return new RuntimeException('La base aun limita los viajes manuales a uno por unidad y dia. Ejecuta la query de viajes manuales multiples del consolidado.', 409);
        }
        return new RuntimeException('Ya existe un registro para esa unidad, fecha y hora de salida.', 409);
    }
    return new RuntimeException($error ?: $fallback);
}

function csb_fetch_all(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException($conn->error ?: 'No se pudo preparar la consulta.');
    }
    csb_bind($stmt, $types, $params);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException($error ?: 'No se pudo ejecutar la consulta.');
    }
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function csb_fetch_salprog_history(mysqli $conn, string $fechaInicio, string $fechaFin): array {
    $rows = csb_fetch_all($conn, "
        SELECT
            clm_hist_salprog_id AS historial_id,
            clm_hist_salprog_accion AS accion,
            clm_hist_salprog_fechaevento AS fecha_evento,
            clm_salprog_id AS salprog_id,
            clm_salprog_fecha_operativa AS fecha_operativa,
            clm_salprog_horasalida AS hora_salida,
            clm_salprog_idplaca AS idplaca,
            clm_salprog_bus AS bus,
            clm_salprog_placa AS placa,
            clm_salprog_revision_estado AS revision_estado,
            clm_hist_salprog_usuario_id AS usuario_id,
            clm_hist_salprog_usuario AS usuario,
            clm_hist_salprog_origen AS origen_evento,
            clm_hist_salprog_campos_modificados AS campos_modificados,
            clm_hist_salprog_snapshot_old AS snapshot_old,
            clm_hist_salprog_snapshot_new AS snapshot_new
        FROM tb_hist_progbuses_salida_consolidado
        WHERE clm_salprog_fecha_operativa BETWEEN ? AND ?
        ORDER BY clm_hist_salprog_id DESC
        LIMIT 300
    ", 'ss', [$fechaInicio, $fechaFin]);

    foreach ($rows as &$row) {
        $row['campos_modificados'] = array_values(array_filter(array_map(
            'trim',
            explode(',', (string)($row['campos_modificados'] ?? ''))
        )));
        $row['snapshot_old'] = json_decode((string)($row['snapshot_old'] ?? ''), true) ?: [];
        $row['snapshot_new'] = json_decode((string)($row['snapshot_new'] ?? ''), true) ?: [];
    }
    unset($row);

    return $rows;
}

function csb_valid_date($value, string $fallback): string {
    $value = trim((string)$value);
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return ($date && $date->format('Y-m-d') === $value) ? $value : $fallback;
}

function csb_date_label(?string $value, string $format = 'd/m/Y'): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '-';
    }
    $time = strtotime($value);
    return $time ? date($format, $time) : $value;
}

function csb_hora_label(?string $value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '-';
    }
    $time = strtotime($value);
    return $time ? date('H:i', $time) : substr($value, 0, 5);
}

function csb_control_amounts(array $row): array {
    $amount = static function ($value): float {
        return is_numeric($value) ? max(0.0, (float)$value) : 0.0;
    };

    return [
        'viaje' => $amount($row['clm_salprog_imtotaldelviaje'] ?? null),
        'cond1' => $amount($row['clm_salprog_imtotalcond1'] ?? null),
        'cond2' => $amount($row['clm_salprog_imtotalcond2'] ?? null),
    ];
}

function csb_has_control_amounts(array $amounts): bool {
    foreach ($amounts as $amount) {
        if ((float)$amount > 0) {
            return true;
        }
    }
    return false;
}

function csb_estado_class(string $estado): string {
    $estado = strtoupper(trim($estado));
    if ($estado === 'VALIDADO') {
        return 'csb-status--ok';
    }
    if ($estado === 'OBSERVADO') {
        return 'csb-status--warn';
    }
    if ($estado === 'CORREGIDO') {
        return 'csb-status--info';
    }
    if ($estado === 'ANULADO') {
        return 'csb-status--danger';
    }
    if ($estado === 'MANUAL') {
        return 'csb-status--manual';
    }
    if ($estado === 'TRANSBORDADO') {
        return 'csb-status--transbordado';
    }
    if ($estado === 'TRANSBORDO') {
        return 'csb-status--transbordo';
    }
    return 'csb-status--pending';
}

function csb_normalize_time(?string $value): ?string {
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $m)) {
        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2] . ':00';
    }
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d):([0-5]\d)$/', $value, $m)) {
        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2] . ':' . $m[3];
    }
    return null;
}

function csb_hora_orden(?string $value): int {
    $time = csb_normalize_time($value);
    if ($time === null) {
        return 9999;
    }
    [$h, $m] = array_map('intval', explode(':', $time));
    return ($h * 60) + $m;
}

function csb_sede_label(array $row): string {
    $abr = trim((string)($row['abr'] ?? ''));
    $nombre = trim((string)($row['nombre'] ?? ''));
    if ($abr !== '' && $nombre !== '' && strcasecmp($abr, $nombre) !== 0) {
        return $abr;
    }
    return $nombre !== '' ? $nombre : $abr;
}

function csb_fetch_sedes_by_ids(mysqli $conn, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }

    $abrSelect = csb_column_exists($conn, 'tb_sedes', 'clm_sedes_abr') ? "IFNULL(s.clm_sedes_abr, '') AS abr" : "'' AS abr";
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = csb_fetch_all(
        $conn,
        "SELECT s.clm_sedes_id AS id, {$abrSelect}, IFNULL(s.clm_sedes_name, '') AS nombre FROM tb_sedes s WHERE s.clm_sedes_id IN ({$placeholders})",
        str_repeat('i', count($ids)),
        $ids
    );

    $map = [];
    foreach ($rows as $row) {
        $id = (int)($row['id'] ?? 0);
        if ($id > 0) {
            $map[$id] = csb_sede_label($row);
        }
    }
    return $map;
}

function csb_fetch_manual_catalog(mysqli $conn): array {
    $servicioSelect = csb_column_exists($conn, 'tb_placas', 'clm_placas_servicio') ? "IFNULL(p.clm_placas_servicio, '') AS servicio" : "'' AS servicio";
    $placas = csb_fetch_all(
        $conn,
        "SELECT p.clm_placas_id AS id,
                IFNULL(p.clm_placas_BUS, '') AS bus,
                IFNULL(p.clm_placas_PLACA, '') AS placa,
                {$servicioSelect}
           FROM tb_placas p
          WHERE UPPER(TRIM(IFNULL(p.clm_placas_ESTADO, 'ACTIVO'))) = 'ACTIVO'
          ORDER BY CAST(IFNULL(p.clm_placas_BUS, '999999') AS UNSIGNED), p.clm_placas_BUS, p.clm_placas_PLACA"
    );

    $abrSelect = csb_column_exists($conn, 'tb_sedes', 'clm_sedes_abr') ? "IFNULL(s.clm_sedes_abr, '') AS abr" : "'' AS abr";
    $estadoWhere = csb_column_exists($conn, 'tb_sedes', 'clm_sedes_estado') ? "WHERE IFNULL(s.clm_sedes_estado, 1) = 1" : "";
    $sedes = csb_fetch_all(
        $conn,
        "SELECT s.clm_sedes_id AS id, {$abrSelect}, IFNULL(s.clm_sedes_name, '') AS nombre FROM tb_sedes s {$estadoWhere} ORDER BY nombre ASC"
    );

    foreach ($sedes as &$sede) {
        $sede['label'] = csb_sede_label($sede);
    }
    unset($sede);

    return [
        'placas' => $placas,
        'sedes' => $sedes,
    ];
}

function csb_norm(?string $value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    $value = str_replace(['ÃƒÂ', 'Ãƒâ€°', 'ÃƒÂ', 'Ãƒâ€œ', 'ÃƒÅ¡', 'Ãƒâ€˜', 'ÃƒÂ¡', 'ÃƒÂ©', 'ÃƒÂ­', 'ÃƒÂ³', 'ÃƒÂº', 'ÃƒÂ±'], ['A', 'E', 'I', 'O', 'U', 'N', 'a', 'e', 'i', 'o', 'u', 'n'], $value);
    $value = strtolower($value);
    return preg_replace('/\s+/', ' ', $value) ?: '';
}

function csb_hojaruta_key(?string $value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    $value = preg_replace('/\s+/u', ' ', $value) ?: $value;
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function csb_find_hojaruta_duplicate(mysqli $conn, string $hojaRuta, int $excludeId = 0): ?array {
    if (csb_hojaruta_key($hojaRuta) === '') return null;
    return csb_code_duplicate(csb_code_index(csb_code_records($conn, false)), 'hojaruta', $hojaRuta, $excludeId);
}

function csb_conductores_lineas(?string $value): array {
    $value = trim((string)$value);
    if ($value === '') {
        return [];
    }

    $parts = preg_split('/\s+\|\s+|\r\n|\r|\n/', $value) ?: [];
    $parts = array_map('trim', $parts);
    return array_values(array_filter($parts, static function ($part) {
        return $part !== '';
    }));
}

function csb_driver_dni_from_label(?string $value): string {
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }

    if (!preg_match('/\(([^()]*)\)\s*$/', $value, $match)) {
        return '';
    }

    return preg_replace('/\D+/', '', (string)$match[1]) ?: '';
}

function csb_driver_dnis_from_rows(array $rows): array {
    $dnis = [];
    foreach ($rows as $row) {
        foreach (csb_conductores_lineas($row['clm_salprog_conductores_texto'] ?? '') as $driverLine) {
            $dni = csb_driver_dni_from_label($driverLine);
            if ($dni !== '') {
                $dnis[$dni] = true;
            }
        }
    }

    return array_keys($dnis);
}

function csb_fetch_driver_licenses_by_dni(mysqli $conn, array $dnis): array {
    $dnis = array_values(array_unique(array_filter(array_map(static function ($dni) {
        return preg_replace('/\D+/', '', (string)$dni) ?: '';
    }, $dnis))));

    if (!$dnis
        || !csb_table_exists($conn, 'tb_trabajador')
        || !csb_column_exists($conn, 'tb_trabajador', 'clm_tra_dni')
        || !csb_column_exists($conn, 'tb_trabajador', 'clm_tra_nlicenciaconducir')
    ) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($dnis), '?'));
    $rows = csb_fetch_all($conn, "
        SELECT
            TRIM(IFNULL(clm_tra_dni, '')) AS dni,
            TRIM(IFNULL(clm_tra_nlicenciaconducir, '')) AS licencia
        FROM tb_trabajador
        WHERE TRIM(IFNULL(clm_tra_dni, '')) IN ({$placeholders})
    ", str_repeat('s', count($dnis)), $dnis);

    $map = [];
    foreach ($rows as $row) {
        $dni = preg_replace('/\D+/', '', (string)($row['dni'] ?? '')) ?: '';
        if ($dni !== '') {
            $map[$dni] = trim((string)($row['licencia'] ?? ''));
        }
    }

    return $map;
}

function csb_array_is_list_compat(array $array): bool {
    $expected = 0;
    foreach (array_keys($array) as $key) {
        if ($key !== $expected) {
            return false;
        }
        $expected++;
    }
    return true;
}

function csb_active_driver_where(mysqli $conn, string $alias = 't'): string {
    $prefix = $alias !== '' ? $alias . '.' : '';
    $where = [
        "UPPER(TRIM(IFNULL({$prefix}clm_tra_tipo_trabajador, ''))) = 'CONDUCTOR'",
    ];

    if (csb_column_exists($conn, 'tb_trabajador', 'clm_tra_contrato')) {
        $where[] = "UPPER(TRIM(IFNULL({$prefix}clm_tra_contrato, ''))) = 'ACTIVO'";
    }

    return implode(' AND ', $where);
}

function csb_driver_label(array $row): string {
    $nombre = trim((string)($row['conductor'] ?? $row['clm_tra_nombres'] ?? ''));
    $dni = trim((string)($row['dni'] ?? $row['clm_tra_dni'] ?? ''));
    if ($nombre === '') {
        $nombre = 'Conductor sin nombre';
    }
    return $dni !== '' ? $nombre . ' (' . $dni . ')' : $nombre;
}

function csb_fetch_conductores(mysqli $conn, bool $includeInactive = false): array {
    if (!csb_table_exists($conn, 'tb_trabajador')) {
        return [];
    }

    $licenseSelect = csb_column_exists($conn, 'tb_trabajador', 'clm_tra_nlicenciaconducir')
        ? "IFNULL(t.clm_tra_nlicenciaconducir, '') AS licencia"
        : "'' AS licencia";
    $hasContrato = csb_column_exists($conn, 'tb_trabajador', 'clm_tra_contrato');
    $contractSelect = $hasContrato
        ? "UPPER(TRIM(IFNULL(t.clm_tra_contrato, ''))) AS estado_contrato"
        : "'ACTIVO' AS estado_contrato";

    $where = "UPPER(TRIM(IFNULL(t.clm_tra_tipo_trabajador, ''))) = 'CONDUCTOR'";
    if (!$includeInactive && $hasContrato) {
        $where .= " AND UPPER(TRIM(IFNULL(t.clm_tra_contrato, ''))) = 'ACTIVO'";
    }

    $orderActive = $hasContrato
        ? "CASE WHEN UPPER(TRIM(IFNULL(t.clm_tra_contrato, ''))) = 'ACTIVO' THEN 0 ELSE 1 END,"
        : "";

    $rows = csb_fetch_all($conn, "
        SELECT
            t.clm_tra_id AS id,
            IFNULL(t.clm_tra_nombres, '') AS conductor,
            IFNULL(t.clm_tra_dni, '') AS dni,
            {$licenseSelect},
            {$contractSelect}
        FROM tb_trabajador t
        WHERE {$where}
        ORDER BY {$orderActive} t.clm_tra_nombres ASC
    ");

    foreach ($rows as &$row) {
        $row['id'] = (int)($row['id'] ?? 0);
        $row['estado_contrato'] = strtoupper(trim((string)($row['estado_contrato'] ?? 'ACTIVO')));
        $row['es_activo'] = $row['estado_contrato'] === 'ACTIVO';
        $row['label'] = csb_driver_label($row);
    }
    unset($row);

    return $rows;
}

function csb_fetch_conductor_disponible(mysqli $conn, int $id, bool $allowInactive = false): ?array {
    if ($id <= 0 || !csb_table_exists($conn, 'tb_trabajador')) {
        return null;
    }

    $licenseSelect = csb_column_exists($conn, 'tb_trabajador', 'clm_tra_nlicenciaconducir')
        ? "IFNULL(t.clm_tra_nlicenciaconducir, '') AS licencia"
        : "'' AS licencia";
    $hasContrato = csb_column_exists($conn, 'tb_trabajador', 'clm_tra_contrato');
    $contractSelect = $hasContrato
        ? "UPPER(TRIM(IFNULL(t.clm_tra_contrato, ''))) AS estado_contrato"
        : "'ACTIVO' AS estado_contrato";

    $where = "t.clm_tra_id = ? AND UPPER(TRIM(IFNULL(t.clm_tra_tipo_trabajador, ''))) = 'CONDUCTOR'";
    if (!$allowInactive && $hasContrato) {
        $where .= " AND UPPER(TRIM(IFNULL(t.clm_tra_contrato, ''))) = 'ACTIVO'";
    }

    $rows = csb_fetch_all($conn, "
        SELECT
            t.clm_tra_id AS id,
            IFNULL(t.clm_tra_nombres, '') AS conductor,
            IFNULL(t.clm_tra_dni, '') AS dni,
            {$licenseSelect},
            {$contractSelect}
        FROM tb_trabajador t
        WHERE {$where}
        LIMIT 1
    ", 'i', [$id]);

    if (!$rows) {
        return null;
    }
    $rows[0]['id'] = (int)($rows[0]['id'] ?? 0);
    $rows[0]['estado_contrato'] = strtoupper(trim((string)($rows[0]['estado_contrato'] ?? 'ACTIVO')));
    $rows[0]['es_activo'] = $rows[0]['estado_contrato'] === 'ACTIVO';
    $rows[0]['label'] = csb_driver_label($rows[0]);
    return $rows[0];
}

function csb_build_driver_history(?string $rawJson, string $oldText, string $newText, int $driverIndex, array $driver, string $action = 'edicion_conductor_consolidado', array $details = []): string {
    $decoded = json_decode((string)$rawJson, true);
    if (!is_array($decoded)) {
        $decoded = [];
    }

    if (csb_array_is_list_compat($decoded)) {
        $payload = [
            'captura_original' => $decoded,
            'historial_ediciones' => [],
        ];
    } else {
        $payload = $decoded;
        if (!isset($payload['historial_ediciones']) || !is_array($payload['historial_ediciones'])) {
            $payload['historial_ediciones'] = [];
        }
    }

    $payload['historial_ediciones'][] = array_merge([
        'fecha' => date('Y-m-d H:i:s'),
        'usuario_id' => csb_uid(),
        'usuario' => (string)($_SESSION['nombre'] ?? $_SESSION['usuario'] ?? ''),
        'conductor_index' => $driverIndex,
        'conductor_id' => (int)($driver['id'] ?? 0),
        'conductor_label' => (string)($driver['label'] ?? ''),
        'texto_anterior' => $oldText,
        'texto_nuevo' => $newText,
        'accion' => $action,
    ], $details);

    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function csb_driver_history_payload(?string $rawJson): array {
    $decoded = json_decode((string)$rawJson, true);
    if (!is_array($decoded)) {
        return [
            'captura_original' => [],
            'historial_ediciones' => [],
        ];
    }

    if (csb_array_is_list_compat($decoded)) {
        return [
            'captura_original' => array_values($decoded),
            'historial_ediciones' => [],
        ];
    }

    $original = isset($decoded['captura_original']) && is_array($decoded['captura_original'])
        ? array_values($decoded['captura_original'])
        : [];
    $history = isset($decoded['historial_ediciones']) && is_array($decoded['historial_ediciones'])
        ? array_values($decoded['historial_ediciones'])
        : [];

    return [
        'captura_original' => $original,
        'historial_ediciones' => $history,
    ];
}

function csb_row_groups(array $row, array $sedeGroups): array {
    if (!$sedeGroups) {
        return [];
    }

    $origen = csb_norm($row['clm_salprog_origen'] ?? '');

    $groups = [];
    foreach ($sedeGroups as $label => $group) {
        if ($label === '') {
            continue;
        }
        $isDirect = $label === $origen;
        $isOriginHit = strlen($label) > 2 && $origen !== '' && strpos($origen, $label) !== false;
        if ($isDirect || $isOriginHit) {
            $groups[$group] = true;
        }
    }

    return array_keys($groups);
}

if (empty($_SESSION['csb_token'])) {
    $_SESSION['csb_token'] = bin2hex(random_bytes(16));
}
$csrfToken = $_SESSION['csb_token'];
$isAdmin = n360_is_admin();
$tableReady = isset($conn) && $conn instanceof mysqli && csb_table_exists(
    $conn,
    'tb_progbuses_salida_consolidado'
);
$historyTableReady = isset($conn) && $conn instanceof mysqli && csb_table_exists(
    $conn,
    'tb_hist_progbuses_salida_consolidado'
);
$hojaFisicaReady = $tableReady && csb_column_exists(
    $conn,
    'tb_progbuses_salida_consolidado',
    'clm_salprog_hojaruta_fisica_revisada'
);
$hojaFisicaCodigoReady = $tableReady && csb_column_exists(
    $conn,
    'tb_progbuses_salida_consolidado',
    'clm_salprog_hojaruta_fisica_codigo'
);
$aprobacionReady = $tableReady && csb_column_exists(
    $conn,
    'tb_progbuses_salida_consolidado',
    'clm_salprog_aprobado_oficial'
);
$controlAmountsReady = $tableReady;
foreach (['clm_salprog_imtotaldelviaje', 'clm_salprog_imtotalcond1', 'clm_salprog_imtotalcond2'] as $controlAmountColumn) {
    $controlAmountsReady = $controlAmountsReady
        && csb_column_exists($conn, 'tb_progbuses_salida_consolidado', $controlAmountColumn);
}
$driverSwapReady = $tableReady;
foreach (['clm_salprog_cond1_estado', 'clm_salprog_cond2_estado', 'clm_salprog_imtotalcond1', 'clm_salprog_imtotalcond2', 'clm_salprog_cond1_observacion', 'clm_salprog_cond2_observacion'] as $driverSwapColumn) {
    $driverSwapReady = $driverSwapReady
        && csb_column_exists($conn, 'tb_progbuses_salida_consolidado', $driverSwapColumn);
}

/* Rango de fechas operativas disponible antes de procesar GET/POST.
   Se conserva fecha_operativa como compatibilidad con enlaces antiguos. */
$defaultDate = date('Y-m-d', strtotime('-1 day'));
$legacyFechaOperativa = $_GET['fecha_operativa'] ?? '';

$fechaInicio = csb_valid_date(
    $_GET['fecha_inicio'] ?? $legacyFechaOperativa,
    $defaultDate
);
$fechaFin = csb_valid_date(
    $_GET['fecha_fin'] ?? $legacyFechaOperativa,
    $fechaInicio
);

if ($fechaFin < $fechaInicio) {
    [$fechaInicio, $fechaFin] = [$fechaFin, $fechaInicio];
}

/* Se mantiene como fecha por defecto para formularios de un solo viaje. */
$fechaOperativa = $fechaInicio;
$esRangoFechas = $fechaInicio !== $fechaFin;
$periodoOperativoLabel = $esRangoFechas
    ? csb_date_label($fechaInicio) . ' - ' . csb_date_label($fechaFin)
    : csb_date_label($fechaInicio);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$tableReady) {
        csb_json(false, [], 'Primero crea la tabla del consolidado.', 400);
    }
    if (!hash_equals($csrfToken, (string)($_POST['csrf'] ?? ''))) {
        csb_json(false, [], 'Sesion invalida. Actualiza la pagina.', 419);
    }

    $action = (string)($_POST['action'] ?? '');
    if ($canEdit || ($canApprove && in_array($action, ['update_approval', 'bulk_update_approval'], true))) {
        csb_set_salprog_audit_context(
            $conn,
            'consolidado_salidas_buses:' . ($action !== '' ? $action : 'post')
        );
    }

    if ($action === 'update_approval') {
        if (!$canApprove) {
            csb_json(false, [], 'No tienes permiso para la aprobacion oficial.', 403);
        }
        if (!$aprobacionReady) {
            csb_json(false, [], 'La aprobacion oficial aun no esta disponible.', 409);
        }
        $id = (int)($_POST['id'] ?? 0);
        $aprobado = $_POST['aprobado_oficial'] ?? null;
        if ($id <= 0 || !is_string($aprobado) || !in_array($aprobado, ['0', '1'], true)) {
            csb_json(false, [], 'Completa el viaje y una aprobacion de 0 o 1.', 422);
        }
        $current = csb_fetch_all($conn,
            'SELECT clm_salprog_id FROM tb_progbuses_salida_consolidado WHERE clm_salprog_id = ? LIMIT 1',
            'i', [$id]
        );
        if (!$current) {
            csb_json(false, [], 'El viaje seleccionado ya no existe.', 404);
        }
        $aprobado = (int)$aprobado;
        $uid = csb_uid();
        $stmt = $conn->prepare("UPDATE tb_progbuses_salida_consolidado
            SET clm_salprog_aprobado_oficial = ?,
                clm_salprog_usuario_revision = ?,
                clm_salprog_datetime_revision = CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00')
            WHERE clm_salprog_id = ? LIMIT 1");
        if (!$stmt) {
            csb_json(false, [], 'No se pudo preparar la aprobacion.', 500);
        }
        $stmt->bind_param('iii', $aprobado, $uid, $id);
        $ok = $stmt->execute();
        $error = $stmt->error;
        $stmt->close();
        if (!$ok) {
            csb_json(false, [], $error ?: 'No se pudo guardar la aprobacion.', 500);
        }
        csb_json(true, [
            'aprobado_oficial' => $aprobado === 1,
            'actualizado' => date('d/m/Y H:i'),
        ], 'Aprobacion oficial guardada.');
    }

    if ($action === 'audit_history') {
        if (!$historyTableReady) {
            csb_json(false, [], 'La tabla de historial aun no esta instalada. Ejecuta el script de auditoria.', 409);
        }

        $historyStart = csb_valid_date($_POST['fecha_inicio'] ?? '', $fechaInicio);
        $historyEnd = csb_valid_date($_POST['fecha_fin'] ?? '', $fechaFin);
        if ($historyEnd < $historyStart) {
            [$historyStart, $historyEnd] = [$historyEnd, $historyStart];
        }

        $historyRows = csb_fetch_salprog_history($conn, $historyStart, $historyEnd);
        csb_json(true, [
            'rows' => $historyRows,
            'total' => count($historyRows),
            'limit' => 300,
            'fecha_inicio' => $historyStart,
            'fecha_fin' => $historyEnd,
        ]);
    }

    if ($action === 'calendar_counts') {
        if (!$isAdmin) {
            csb_json(false, [], 'Solo administradores pueden consultar el calendario.', 403);
        }

        $month = trim((string)($_POST['month'] ?? date('Y-m')));
        $monthDate = DateTime::createFromFormat('Y-m-d', $month . '-01');
        if (!$monthDate || $monthDate->format('Y-m') !== $month) {
            csb_json(false, [], 'Mes invalido.', 422);
        }

        $start = $monthDate->format('Y-m-01');
        $end = $monthDate->format('Y-m-t');
        $calendarRows = csb_fetch_all($conn, "
            SELECT clm_salprog_fecha_operativa AS fecha, COUNT(*) AS total
            FROM tb_progbuses_salida_consolidado
            WHERE clm_salprog_fecha_operativa BETWEEN ? AND ?
            GROUP BY clm_salprog_fecha_operativa
            ORDER BY clm_salprog_fecha_operativa ASC
        ", 'ss', [$start, $end]);

        $counts = [];
        foreach ($calendarRows as $calendarRow) {
            $counts[(string)$calendarRow['fecha']] = (int)$calendarRow['total'];
        }

        csb_json(true, [
            'month' => $month,
            'start' => $start,
            'end' => $end,
            'counts' => $counts,
        ]);
    }

    if ($action === 'swap_drivers') {
        if (!$canEdit) {
            csb_json(false, [], 'No tienes permiso para intercambiar conductores.', 403);
        }
        if (!$driverSwapReady) {
            csb_json(false, [], 'Faltan columnas de pagos de conductores para un intercambio completo.', 409);
        }
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            csb_json(false, [], 'Selecciona un viaje valido.', 422);
        }
        $stmt = null;
        $transactionStarted = false;
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('No se pudo iniciar el intercambio.', 500);
            $transactionStarted = true;
            $current = n360_flota_lock_driver_order($conn, $id, (string)($_POST['expected_order_token'] ?? ''));
            $oldText = (string)($current['clm_salprog_conductores_texto'] ?? '');
            $lines = csb_conductores_lineas($oldText);
            if (count($lines) !== 2) {
                throw new RuntimeException('El viaje debe tener exactamente dos conductores para intercambiar su orden.', 422);
            }
            $dni1 = csb_driver_dni_from_label($lines[0]);
            $dni2 = csb_driver_dni_from_label($lines[1]);
            if (csb_norm($lines[0]) === csb_norm($lines[1]) || ($dni1 !== '' && $dni1 === $dni2)) {
                throw new RuntimeException('Los dos conductores deben ser personas diferentes.', 422);
            }
            $rawJson = (string)($current['clm_salprog_conductores_json'] ?? '');
            if (trim($rawJson) !== '' && !is_array(json_decode($rawJson, true))) {
                throw new RuntimeException('El historial de conductores no es valido. No se ha modificado el viaje.', 409);
            }
            $newText = implode(' | ', array_reverse($lines));
            $payments = [];
            foreach ([1, 2] as $position) {
                $payments[] = [
                    'estado' => $current['clm_salprog_cond' . $position . '_estado'],
                    'importe' => $current['clm_salprog_imtotalcond' . $position],
                    'observacion' => $current['clm_salprog_cond' . $position . '_observacion'],
                ];
            }
            $newJson = csb_build_driver_history($rawJson, $oldText, $newText, -1, ['label' => $newText], 'intercambiar_orden_conductores', [
                'posiciones' => [0, 1],
                'pagos_anteriores' => $payments,
                'pagos_nuevos' => array_reverse($payments),
            ]);
            // Bind the original opposite values: MySQL SET assignments are sequential.
            $cond1Estado = $payments[1]['estado'];
            $cond1Importe = $payments[1]['importe'];
            $cond1Obs = $payments[1]['observacion'];
            $cond2Estado = $payments[0]['estado'];
            $cond2Importe = $payments[0]['importe'];
            $cond2Obs = $payments[0]['observacion'];
            $stmt = $conn->prepare('UPDATE tb_progbuses_salida_consolidado SET
                clm_salprog_conductores_texto = ?, clm_salprog_conductores_json = ?,
                clm_salprog_cond1_estado = ?, clm_salprog_imtotalcond1 = ?, clm_salprog_cond1_observacion = ?,
                clm_salprog_cond2_estado = ?, clm_salprog_imtotalcond2 = ?, clm_salprog_cond2_observacion = ?
                WHERE clm_salprog_id = ? LIMIT 1');
            if (!$stmt) {
                throw new RuntimeException('No se pudo preparar el intercambio.', 500);
            }
            $stmt->bind_param('ssssssssi', $newText, $newJson, $cond1Estado, $cond1Importe, $cond1Obs, $cond2Estado, $cond2Importe, $cond2Obs, $id);
            if (!$stmt->execute()) {
                throw new RuntimeException('No se pudo guardar el intercambio.', 500);
            }
            $stmt->close();
            $stmt = null;
            $current['clm_salprog_conductores_texto'] = $newText;
            $current['clm_salprog_conductores_json'] = $newJson;
            $current['clm_salprog_imtotalcond1'] = $cond1Importe;
            $current['clm_salprog_imtotalcond2'] = $cond2Importe;
            if (!$conn->commit()) throw new RuntimeException('No se pudo confirmar el intercambio.', 500);
            $transactionStarted = false;
            csb_json(true, [
                'id' => $id,
                'driver_order_token' => n360_flota_driver_order_token($current),
                'driver_history' => csb_driver_history_payload($newJson),
                'importes_control' => csb_control_amounts($current),
            ], 'Orden intercambiado. Los pagos, estados y observaciones siguen con cada conductor.');
        } catch (Throwable $e) {
            if ($stmt instanceof mysqli_stmt) $stmt->close();
            if ($transactionStarted) $conn->rollback();
            csb_json(false, [], $e->getMessage(), in_array($e->getCode(), [404, 409, 422], true) ? $e->getCode() : 500);
        }
    }

    if ($action === 'update_driver') {
        $id = (int)($_POST['id'] ?? 0);
        $driverIndex = (int)($_POST['driver_index'] ?? -1);
        $driverId = (int)($_POST['driver_id'] ?? 0);

        if ($id <= 0 || $driverIndex < 0 || $driverId <= 0) {
            csb_json(false, [], 'Selecciona un conductor valido.', 422);
        }

        $driver = csb_fetch_conductor_disponible($conn, $driverId, $isAdmin);
        if (!$driver) {
            csb_json(false, [], $isAdmin
                ? 'El conductor seleccionado no existe o no corresponde a un conductor.'
                : 'El conductor seleccionado no esta activo o no existe.', 422);
        }

        $conn->begin_transaction();
        try {
            $current = n360_flota_lock_driver_order($conn, $id, (string)($_POST['expected_order_token'] ?? ''));
            $estadoActual = strtoupper(trim((string)($current['clm_salprog_revision_estado'] ?? 'PENDIENTE')));
            if (!in_array($estadoActual, CSB_ESTADOS_EDICION_CONDUCTORES, true)) {
                throw new RuntimeException('Solo puedes editar conductores en viajes guardados como OBSERVADO, TRANSBORDO o TRANSBORDADO.');
            }

            $oldText = trim((string)($current['clm_salprog_conductores_texto'] ?? ''));
            $driverLines = csb_conductores_lineas($oldText);
            if (!isset($driverLines[$driverIndex])) {
                throw new RuntimeException('No se encontro ese conductor dentro de la fila.');
            }

            $driverLines[$driverIndex] = (string)$driver['label'];
            $newText = implode(' | ', $driverLines);
            $newJson = csb_build_driver_history($current['clm_salprog_conductores_json'] ?? '', $oldText, $newText, $driverIndex, $driver);

            $stmt = $conn->prepare("
                UPDATE tb_progbuses_salida_consolidado
                   SET clm_salprog_conductores_texto = ?,
                       clm_salprog_conductores_json = ?
                 WHERE clm_salprog_id = ?
                 LIMIT 1
            ");
            if (!$stmt) {
                throw new RuntimeException($conn->error ?: 'No se pudo preparar el guardado.');
            }
            $stmt->bind_param('ssi', $newText, $newJson, $id);
            if (!$stmt->execute()) {
                $error = $stmt->error;
                $stmt->close();
                throw new RuntimeException($error ?: 'No se pudo guardar el conductor.');
            }
            $stmt->close();
            $conn->commit();

            csb_json(true, [
                'id' => $id,
                'driver_index' => $driverIndex,
                'driver_id' => $driverId,
                'driver_label' => $driver['label'],
                'driver_dni' => $driver['dni'] ?? '',
                'driver_license' => $driver['licencia'] ?? '',
                'conductores_texto' => $newText,
                'conductores_lineas' => $driverLines,
                'driver_order_token' => n360_flota_driver_order_token(['clm_salprog_conductores_texto' => $newText, 'clm_salprog_conductores_json' => $newJson]),
                'driver_history' => csb_driver_history_payload($newJson),
            ], 'Conductor actualizado y guardado en historial.');
        } catch (Throwable $e) {
            $conn->rollback();
            csb_json(false, [], $e->getMessage() ?: 'No se pudo actualizar el conductor.', in_array($e->getCode(), [404, 409], true) ? $e->getCode() : 400);
        }
    }

    if ($action === 'add_driver') {
        $id = (int)($_POST['id'] ?? 0);
        $driverId = (int)($_POST['driver_id'] ?? 0);

        if ($id <= 0 || $driverId <= 0) {
            csb_json(false, [], 'Selecciona un conductor valido.', 422);
        }

        $driver = csb_fetch_conductor_disponible($conn, $driverId, $isAdmin);
        if (!$driver) {
            csb_json(false, [], $isAdmin
                ? 'El conductor seleccionado no existe o no corresponde a un conductor.'
                : 'El conductor seleccionado no esta activo o no existe.', 422);
        }

        $conn->begin_transaction();
        try {
            $current = n360_flota_lock_driver_order($conn, $id, (string)($_POST['expected_order_token'] ?? ''));
            $estadoActual = strtoupper(trim((string)($current['clm_salprog_revision_estado'] ?? 'PENDIENTE')));
            if (!in_array($estadoActual, CSB_ESTADOS_EDICION_CONDUCTORES, true)) {
                throw new RuntimeException('Solo puedes agregar conductores en viajes guardados como OBSERVADO, TRANSBORDO o TRANSBORDADO.');
            }

            $oldText = trim((string)($current['clm_salprog_conductores_texto'] ?? ''));
            $driverLines = csb_conductores_lineas($oldText);
            if (count($driverLines) >= 2) {
                throw new RuntimeException('El viaje ya tiene dos conductores asignados.');
            }

            $newLabel = trim((string)$driver['label']);
            foreach ($driverLines as $existingLabel) {
                if (csb_norm($existingLabel) === csb_norm($newLabel)) {
                    throw new RuntimeException('Ese conductor ya esta asignado en este viaje.');
                }
            }

            $driverLines[] = $newLabel;
            $driverIndex = count($driverLines) - 1;
            $newText = implode(' | ', $driverLines);
            $newJson = csb_build_driver_history(
                $current['clm_salprog_conductores_json'] ?? '',
                $oldText,
                $newText,
                $driverIndex,
                $driver,
                'agregar_conductor_consolidado'
            );

            $stmt = $conn->prepare("
                UPDATE tb_progbuses_salida_consolidado
                   SET clm_salprog_conductores_texto = ?,
                       clm_salprog_conductores_json = ?
                 WHERE clm_salprog_id = ?
                 LIMIT 1
            ");
            if (!$stmt) {
                throw new RuntimeException($conn->error ?: 'No se pudo preparar el guardado.');
            }
            $stmt->bind_param('ssi', $newText, $newJson, $id);
            if (!$stmt->execute()) {
                $error = $stmt->error;
                $stmt->close();
                throw new RuntimeException($error ?: 'No se pudo agregar el conductor.');
            }
            $stmt->close();
            $conn->commit();

            csb_json(true, [
                'id' => $id,
                'driver_index' => $driverIndex,
                'driver_id' => $driverId,
                'driver_label' => $driver['label'],
                'driver_dni' => $driver['dni'] ?? '',
                'driver_license' => $driver['licencia'] ?? '',
                'conductores_texto' => $newText,
                'conductores_lineas' => $driverLines,
                'driver_order_token' => n360_flota_driver_order_token(['clm_salprog_conductores_texto' => $newText, 'clm_salprog_conductores_json' => $newJson]),
                'driver_history' => csb_driver_history_payload($newJson),
            ], 'Conductor agregado y guardado en historial.');
        } catch (Throwable $e) {
            $conn->rollback();
            csb_json(false, [], $e->getMessage() ?: 'No se pudo agregar el conductor.', in_array($e->getCode(), [404, 409], true) ? $e->getCode() : 400);
        }
    }

    if ($action === 'check_route_codes') {
        try {
            $items = csb_revision_items($_POST['items'] ?? null);
            $checks = [];
            foreach ($items as $item) {
                if (!is_array($item) || !isset($item['id'], $item['field'], $item['value'])
                    || (!is_int($item['id']) && !is_string($item['id']))
                    || !is_string($item['field']) || !is_string($item['value'])
                    || !in_array($item['field'], ['hojaruta', 'hojaruta_fisica_codigo'], true)
                    || !preg_match('/^[1-9][0-9]*$/D', (string)$item['id'])) {
                    throw new CsbRevisionError('Datos invalidos para comprobar duplicados.');
                }
                if ($item['field'] === 'hojaruta_fisica_codigo' && !$hojaFisicaCodigoReady) {
                    throw new CsbRevisionError('El codigo de hoja fisica aun no esta disponible.', 409);
                }
                if (!preg_match('//u', $item['value'])
                    || ($item['field'] === 'hojaruta_fisica_codigo' && !preg_match('/^.{0,255}$/us', trim($item['value'])))) {
                    throw new CsbRevisionError('Codigo de hoja invalido.');
                }
                $checks[] = $item;
            }
            $index = csb_code_index(csb_code_records($conn, $hojaFisicaCodigoReady));
            $results = [];
            foreach ($checks as $item) {
                $duplicate = csb_code_duplicate($index, $item['field'], $item['value'], (int)$item['id']);
                $results[] = ['id' => (int)$item['id'], 'field' => $item['field'], 'value' => $item['value'],
                    'duplicada' => $duplicate !== null, 'duplicado' => $duplicate ? csb_code_reference($duplicate) : null];
            }
            csb_json(true, ['results' => $results]);
        } catch (CsbRevisionError $e) {
            csb_json(false, $e->details, $e->getMessage(), $e->getCode());
        }
    }

    if (in_array($action, ['update_revision', 'bulk_update_revision', 'bulk_update_approval'], true)) {
        try {
            $approvalOnly = $action === 'bulk_update_approval';
            if (!$approvalOnly && !$canEdit) throw new CsbRevisionError('No tienes permiso de edicion.', 403);
            if ($approvalOnly && !$canApprove) throw new CsbRevisionError('No tienes permiso de aprobacion.', 403);
            $items = $action === 'update_revision' ? [$_POST] : csb_revision_items($_POST['items'] ?? null);
            $saved = csb_save_revisions($conn, $items, $approvalOnly, $canApprove, [
                'hojaruta_fisica_revisada' => $hojaFisicaReady,
                'hojaruta_fisica_codigo' => $hojaFisicaCodigoReady,
                'aprobado_oficial' => $aprobacionReady,
                'importes_control' => $controlAmountsReady,
            ]);
            csb_json(true, $action === 'update_revision' ? $saved[0] : ['rows' => $saved, 'updated' => count($saved)], 'Cambios guardados.');
        } catch (CsbRevisionError $e) {
            csb_json(false, $e->details, $e->getMessage(), $e->getCode());
        } catch (Throwable $e) {
            csb_json(false, [], 'No se pudo guardar. No se guardo ningun cambio del lote.', 500);
        }
    }

    if ($action === 'check_hojaruta') {
        $id = (int)($_POST['id'] ?? 0);
        $hojaRuta = trim((string)($_POST['hojaruta'] ?? ''));

        if ($id <= 0) {
            csb_json(false, [], 'Registro invalido para validar la hoja de ruta.', 422);
        }

        if ($hojaRuta === '') {
            csb_json(true, [
                'duplicada' => false,
                'hojaruta' => '',
            ]);
        }

        $duplicate = csb_find_hojaruta_duplicate($conn, $hojaRuta, $id);
        csb_json(true, [
            'duplicada' => $duplicate !== null,
            'hojaruta' => $hojaRuta,
            'duplicado' => $duplicate ? [
                'id' => (int)($duplicate['clm_salprog_id'] ?? 0),
                'fecha' => csb_date_label($duplicate['clm_salprog_fecha_operativa'] ?? ''),
                'hora' => csb_hora_label($duplicate['clm_salprog_horasalida'] ?? ''),
                'bus' => trim((string)($duplicate['clm_salprog_bus'] ?? '')),
                'placa' => trim((string)($duplicate['clm_salprog_placa'] ?? '')),
                'origen' => trim((string)($duplicate['clm_salprog_origen'] ?? '')),
                'destino' => trim((string)($duplicate['clm_salprog_destino'] ?? '')),
            ] : null,
        ], $duplicate ? 'Hoja de ruta duplicada.' : 'Hoja de ruta disponible.');
    }

    if ($action === 'create_transfer_trip') {
        if (!$isAdmin) {
            csb_json(false, [], 'Solo administradores pueden gestionar transbordos.', 403);
        }

        $sourceId = (int)($_POST['source_id'] ?? 0);
        $sourceRole = strtoupper(trim((string)($_POST['source_role'] ?? '')));
        $horaSalida = csb_normalize_time((string)($_POST['hora_salida'] ?? ''));
        $idPlaca = (int)($_POST['idplaca'] ?? 0);
        $idOrigen = (int)($_POST['idorigen'] ?? 0);
        $idDestino = (int)($_POST['iddestino'] ?? 0);
        $rutaIdsRaw = $_POST['ruta_ids'] ?? [];
        $comentarioTransfer = trim((string)($_POST['comentario'] ?? ''));
        $rolesPermitidos = ['TRANSBORDADO', 'TRANSBORDO'];

        if (!is_array($rutaIdsRaw)) {
            $rutaIdsRaw = [$rutaIdsRaw];
        }
        $rutaIds = array_values(array_unique(array_filter(array_map('intval', $rutaIdsRaw), static fn($id) => $id > 0)));

        if ($sourceId <= 0 || !in_array($sourceRole, $rolesPermitidos, true)) {
            csb_json(false, [], 'Selecciona el viaje y define si la unidad fue TRANSBORDADA o realizo el TRANSBORDO.', 422);
        }
        if (!$horaSalida || $idPlaca <= 0 || $idOrigen <= 0 || $idDestino <= 0) {
            csb_json(false, [], 'Completa hora, unidad, origen y destino del viaje relacionado.', 422);
        }
        if ($idOrigen === $idDestino) {
            csb_json(false, [], 'El origen y destino del viaje relacionado no pueden ser iguales.', 422);
        }
        if (in_array($idOrigen, $rutaIds, true) || in_array($idDestino, $rutaIds, true)) {
            csb_json(false, [], 'Las rutas intermedias no deben repetir el origen ni el destino.', 422);
        }

        $counterpartRole = $sourceRole === 'TRANSBORDADO' ? 'TRANSBORDO' : 'TRANSBORDADO';
        $uid = csb_uid();
        $conn->begin_transaction();

        try {
            // La apertura del modal NO hace una consulta AJAX: usa los datos ya renderizados en la fila.
            // En el guardado sí revalidamos el registro en servidor para evitar manipulación del formulario.
            $sourceRows = csb_fetch_all($conn, "
                SELECT *
                FROM tb_progbuses_salida_consolidado
                WHERE clm_salprog_id = ?
                LIMIT 1
                FOR UPDATE
            ", 'i', [$sourceId]);

            if (!$sourceRows) {
                throw new RuntimeException('No se encontro el viaje seleccionado en el consolidado.');
            }
            $source = $sourceRows[0];
            $sourceEstado = strtoupper(trim((string)($source['clm_salprog_revision_estado'] ?? 'PENDIENTE')));
            if (in_array($sourceEstado, $rolesPermitidos, true)) {
                throw new RuntimeException('Este viaje ya esta marcado como ' . $sourceEstado . '.');
            }

            $fechaOperativaTransfer = csb_valid_date((string)($source['clm_salprog_fecha_operativa'] ?? ''), '');
            $sourceIdPlaca = (int)($source['clm_salprog_idplaca'] ?? 0);
            if ($fechaOperativaTransfer === '') {
                throw new RuntimeException('El viaje seleccionado no tiene una fecha operativa valida.');
            }
            if ($sourceIdPlaca > 0 && $sourceIdPlaca === $idPlaca) {
                throw new RuntimeException('La unidad relacionada debe ser diferente a la unidad del viaje seleccionado.');
            }

            $servicioSelect = csb_column_exists($conn, 'tb_placas', 'clm_placas_servicio') ? "IFNULL(p.clm_placas_servicio, '') AS servicio" : "'' AS servicio";
            $placaRows = csb_fetch_all(
                $conn,
                "SELECT p.clm_placas_id AS id,
                        IFNULL(p.clm_placas_BUS, '') AS bus,
                        IFNULL(p.clm_placas_PLACA, '') AS placa,
                        {$servicioSelect}
                   FROM tb_placas p
                  WHERE p.clm_placas_id = ?
                    AND UPPER(TRIM(IFNULL(p.clm_placas_ESTADO, 'ACTIVO'))) = 'ACTIVO'
                  LIMIT 1",
                'i',
                [$idPlaca]
            );
            if (!$placaRows) {
                throw new RuntimeException('La unidad relacionada no existe o no esta activa.');
            }
            $placa = $placaRows[0];

            $sedeIds = array_merge([$idOrigen, $idDestino], $rutaIds);
            $sedesMap = csb_fetch_sedes_by_ids($conn, $sedeIds);
            if (!isset($sedesMap[$idOrigen], $sedesMap[$idDestino])) {
                throw new RuntimeException('No se encontro el origen o destino seleccionado.');
            }
            foreach ($rutaIds as $rutaId) {
                if (!isset($sedesMap[$rutaId])) {
                    throw new RuntimeException('Una ruta intermedia seleccionada no existe.');
                }
            }

            $duplicados = csb_fetch_all(
                $conn,
                "SELECT clm_salprog_id
                   FROM tb_progbuses_salida_consolidado
                  WHERE clm_salprog_fecha_operativa = ?
                    AND clm_salprog_idplaca = ?
                    AND clm_salprog_horasalida = ?
                  LIMIT 1",
                'sis',
                [$fechaOperativaTransfer, $idPlaca, $horaSalida]
            );
            if ($duplicados) {
                throw new RuntimeException('Ya existe un registro para esa unidad, fecha y hora de salida.', 409);
            }

            $rutaLabels = [];
            foreach ($rutaIds as $rutaId) {
                $rutaLabels[] = $sedesMap[$rutaId];
            }
            $rutaIdsText = implode(',', $rutaIds);
            $rutaTexto = implode(' -> ', $rutaLabels);
            $horaOrden = csb_hora_orden($horaSalida);
            $bus = trim((string)($placa['bus'] ?? ''));
            $placaTexto = trim((string)($placa['placa'] ?? ''));
            $servicio = trim((string)($placa['servicio'] ?? ''));
            $revisionComentario = $counterpartRole . ' relacionado con el registro #' . $sourceId . '.';

            $stmt = $conn->prepare("
                INSERT INTO tb_progbuses_salida_consolidado (
                    clm_salprog_cierre_id,
                    clm_salprog_fecha_operativa,
                    clm_salprog_fecha_ejecucion,
                    clm_salprog_run_id,
                    clm_salprog_progid,
                    clm_salprog_idplaca,
                    clm_salprog_bus,
                    clm_salprog_placa,
                    clm_salprog_servicio,
                    clm_salprog_idorigen,
                    clm_salprog_origen,
                    clm_salprog_iddestino,
                    clm_salprog_destino,
                    clm_salprog_ruta_ids,
                    clm_salprog_ruta_texto,
                    clm_salprog_horasalida,
                    clm_salprog_hora_orden,
                    clm_salprog_conductores_texto,
                    clm_salprog_conductores_json,
                    clm_salprog_comentario_horario,
                    clm_salprog_fecha_programacion,
                    clm_salprog_revision_estado,
                    clm_salprog_comentario_revision,
                    clm_salprog_usuario_revision,
                    clm_salprog_datetime_revision
                ) VALUES (
                    0,
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'),
                    0,
                    0,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    '',
                    '[]',
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'),
                    ?,
                    ?,
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00')
                )
            ");
            if (!$stmt) {
                throw new RuntimeException($conn->error ?: 'No se pudo preparar el registro del transbordo.');
            }

            $paramsTransfer = [
                $fechaOperativaTransfer,
                $idPlaca,
                $bus,
                $placaTexto,
                $servicio,
                $idOrigen,
                $sedesMap[$idOrigen],
                $idDestino,
                $sedesMap[$idDestino],
                $rutaIdsText,
                $rutaTexto,
                $horaSalida,
                $horaOrden,
                $comentarioTransfer,
                $counterpartRole,
                $revisionComentario,
                $uid,
            ];
            csb_bind($stmt, 'sisssisissssisssi', $paramsTransfer);
            if (!$stmt->execute()) {
                $errno = $stmt->errno;
                $error = $stmt->error;
                $stmt->close();
                throw csb_trip_insert_exception($conn, $errno, $error, 'No se pudo crear el viaje relacionado.');
            }
            $nuevoId = (int)$stmt->insert_id;
            $stmt->close();

            $sourceComentarioPrevio = trim((string)($source['clm_salprog_comentario_revision'] ?? ''));
            $sourceNota = $sourceRole . ' relacionado con el registro #' . $nuevoId . '.';
            $sourceComentarioNuevo = $sourceComentarioPrevio !== ''
                ? $sourceComentarioPrevio . "\n" . $sourceNota
                : $sourceNota;

            $stmt = $conn->prepare("
                UPDATE tb_progbuses_salida_consolidado
                   SET clm_salprog_revision_estado = ?,
                       clm_salprog_comentario_revision = ?,
                       clm_salprog_usuario_revision = ?,
                       clm_salprog_datetime_revision = CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00')
                 WHERE clm_salprog_id = ?
                 LIMIT 1
            ");
            if (!$stmt) {
                throw new RuntimeException($conn->error ?: 'No se pudo actualizar el viaje original.');
            }
            $stmt->bind_param('ssii', $sourceRole, $sourceComentarioNuevo, $uid, $sourceId);
            if (!$stmt->execute()) {
                $error = $stmt->error;
                $stmt->close();
                throw new RuntimeException($error ?: 'No se pudo marcar el viaje original.');
            }
            $stmt->close();

            $conn->commit();

            csb_json(true, [
                'source_id' => $sourceId,
                'source_role' => $sourceRole,
                'related_id' => $nuevoId,
                'related_role' => $counterpartRole,
                'fecha_operativa' => $fechaOperativaTransfer,
                'redirect' => 'consolidado_salidas_buses.php?fecha_inicio=' . rawurlencode($fechaOperativaTransfer) . '&fecha_fin=' . rawurlencode($fechaOperativaTransfer),
            ], 'Transbordo registrado: ' . $sourceRole . ' / ' . $counterpartRole . '.');
        } catch (Throwable $e) {
            $conn->rollback();
            csb_json(false, [], 'No se pudo registrar el transbordo: ' . $e->getMessage(), $e->getCode() === 409 ? 409 : 400);
        }
    }

    if ($action === 'create_manual_trip') {
        if (!$isAdmin) {
            csb_json(false, [], 'Solo administradores pueden agregar viajes manuales.', 403);
        }

        $fechaManual = csb_valid_date((string)($_POST['fecha_operativa'] ?? ''), $fechaOperativa);
        $horaSalida = csb_normalize_time((string)($_POST['hora_salida'] ?? ''));
        $idPlaca = (int)($_POST['idplaca'] ?? 0);
        $idOrigen = (int)($_POST['idorigen'] ?? 0);
        $idDestino = (int)($_POST['iddestino'] ?? 0);
        $rutaIdsRaw = $_POST['ruta_ids'] ?? [];
        $comentarioManual = trim((string)($_POST['comentario'] ?? ''));
        $contratoId = (int)($_POST['contrato_id'] ?? 0);
        $contractOrigin = $contractDestination = null;
        if ($contratoId > 0) {
            try {
                if (!n360_contract_ready($conn)) throw new RuntimeException('Instala la query de contratos.', 409);
                $contractOrigin = n360_contract_place($conn, $idOrigen, (string)($_POST['origen_libre'] ?? ''));
                $contractDestination = n360_contract_place($conn, $idDestino, (string)($_POST['destino_libre'] ?? ''));
                n360_contract_route($contractOrigin, $contractDestination);
                $idOrigen = $contractOrigin['id'];
                $idDestino = $contractDestination['id'];
            } catch (Throwable $e) { csb_json(false, [], $e->getMessage(), in_array($e->getCode(), [409,422], true) ? $e->getCode() : 500); }
        }

        if (!is_array($rutaIdsRaw)) {
            $rutaIdsRaw = [$rutaIdsRaw];
        }
        $rutaIds = array_values(array_unique(array_filter(array_map('intval', $rutaIdsRaw), static fn($id) => $id > 0)));

        if (!$fechaManual || !$horaSalida || $idPlaca <= 0 || ($contratoId <= 0 && ($idOrigen <= 0 || $idDestino <= 0))) {
            csb_json(false, [], 'Completa fecha, hora, unidad, origen y destino para registrar el viaje manual.', 422);
        }
        if ($idOrigen !== null && $idOrigen === $idDestino) {
            csb_json(false, [], 'El origen y destino no pueden ser la misma sede.', 422);
        }
        if (in_array($idOrigen, $rutaIds, true) || in_array($idDestino, $rutaIds, true)) {
            csb_json(false, [], 'Las rutas intermedias no deben repetir el origen ni el destino.', 422);
        }

        $servicioSelect = csb_column_exists($conn, 'tb_placas', 'clm_placas_servicio') ? "IFNULL(p.clm_placas_servicio, '') AS servicio" : "'' AS servicio";
        $placaRows = csb_fetch_all(
            $conn,
            "SELECT p.clm_placas_id AS id,
                    IFNULL(p.clm_placas_BUS, '') AS bus,
                    IFNULL(p.clm_placas_PLACA, '') AS placa,
                    {$servicioSelect}
               FROM tb_placas p
              WHERE p.clm_placas_id = ?
                AND UPPER(TRIM(IFNULL(p.clm_placas_ESTADO, 'ACTIVO'))) = 'ACTIVO'
              LIMIT 1",
            'i',
            [$idPlaca]
        );
        if (!$placaRows) {
            csb_json(false, [], 'La unidad seleccionada no existe o no esta activa.', 422);
        }
        $placa = $placaRows[0];

        $sedeIds = array_values(array_filter(array_merge([$idOrigen, $idDestino], $rutaIds), static fn($id) => $id > 0));
        $sedesMap = csb_fetch_sedes_by_ids($conn, $sedeIds);
        if ($contratoId <= 0 && !isset($sedesMap[$idOrigen], $sedesMap[$idDestino])) {
            csb_json(false, [], 'No se encontro el origen o destino seleccionado.', 422);
        }
        foreach ($rutaIds as $rutaId) {
            if (!isset($sedesMap[$rutaId])) {
                csb_json(false, [], 'Una ruta intermedia seleccionada no existe.', 422);
            }
        }

        $rutaLabels = [];
        foreach ($rutaIds as $rutaId) {
            $rutaLabels[] = $sedesMap[$rutaId];
        }
        $rutaIdsText = implode(',', $rutaIds);
        $rutaTexto = implode(' -> ', $rutaLabels);
        $horaOrden = csb_hora_orden($horaSalida);
        if ($horaSalida < '05:00:00') {
            $horaOrden += 1440;
        }
        $bus = trim((string)($placa['bus'] ?? ''));
        $placaTexto = trim((string)($placa['placa'] ?? ''));
        $servicio = trim((string)($placa['servicio'] ?? ''));

        $duplicados = csb_fetch_all(
            $conn,
            "SELECT clm_salprog_id
               FROM tb_progbuses_salida_consolidado
              WHERE clm_salprog_fecha_operativa = ?
                AND clm_salprog_idplaca = ?
                AND clm_salprog_horasalida = ?
              LIMIT 1",
            'sis',
            [$fechaManual, $idPlaca, $horaSalida]
        );
        if ($duplicados) {
            csb_json(false, [], 'Ya existe un registro para esa unidad, fecha y hora de salida.', 409);
        }

        $uid = csb_uid();
        $revisionComentario = 'Registro manual agregado desde consolidado.';
        $conn->begin_transaction();
        try {
            $contractReason = n360_contract_guard_bus($conn, $idPlaca, $contratoId, $_POST);
            if ($contratoId > 0) {
                $realDeparture = $fechaManual . ' ' . $horaSalida;
                if ($horaSalida < '05:00:00') $realDeparture = (new DateTimeImmutable($realDeparture))->modify('+1 day')->format('Y-m-d H:i:s');
                n360_contract_return($conn, $contratoId, $idPlaca, $realDeparture);
                $revisionComentario = 'Retorno manual del contrato #' . $contratoId . '.';
            }
            if ($contractReason !== '') $revisionComentario .= ' ' . $contractReason;
            $contractColumns = n360_contract_ready($conn) ? ', clm_salprog_contrato_id, clm_salprog_contrato_tramo' : '';
            $contractValues = n360_contract_ready($conn) ? ', ?, ?' : '';
            $stmt = $conn->prepare("
                INSERT INTO tb_progbuses_salida_consolidado (
                    clm_salprog_cierre_id,
                    clm_salprog_fecha_operativa,
                    clm_salprog_fecha_ejecucion,
                    clm_salprog_run_id,
                    clm_salprog_progid,
                    clm_salprog_idplaca,
                    clm_salprog_bus,
                    clm_salprog_placa,
                    clm_salprog_servicio,
                    clm_salprog_idorigen,
                    clm_salprog_origen,
                    clm_salprog_iddestino,
                    clm_salprog_destino,
                    clm_salprog_ruta_ids,
                    clm_salprog_ruta_texto,
                    clm_salprog_horasalida,
                    clm_salprog_hora_orden,
                    clm_salprog_conductores_texto,
                    clm_salprog_conductores_json,
                    clm_salprog_comentario_horario,
                    clm_salprog_fecha_programacion,
                    clm_salprog_revision_estado,
                    clm_salprog_comentario_revision,
                    clm_salprog_usuario_revision,
                    clm_salprog_datetime_revision {$contractColumns}
                ) VALUES (
                    0,
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'),
                    0,
                    0,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    '',
                    '[]',
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00'),
                    'MANUAL',
                    ?,
                    ?,
                    CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '-05:00') {$contractValues}
                )
            ");
            if (!$stmt) {
                throw new RuntimeException('No se pudo preparar el registro manual.');
            }
            $paramsManual = [
                $fechaManual,
                $idPlaca,
                $bus,
                $placaTexto,
                $servicio,
                $idOrigen,
                $contractOrigin ? $contractOrigin['label'] : $sedesMap[$idOrigen],
                $idDestino,
                $contractDestination ? $contractDestination['label'] : $sedesMap[$idDestino],
                $rutaIdsText,
                $rutaTexto,
                $horaSalida,
                $horaOrden,
                $comentarioManual,
                $revisionComentario,
                $uid,
            ];

            $manualTypes = 'sisssisissssissi';
            if (n360_contract_ready($conn)) {
                $paramsManual[] = $contratoId > 0 ? $contratoId : null;
                $paramsManual[] = $contratoId > 0 ? 'RETORNO' : null;
                $manualTypes .= 'is';
            }
            csb_bind(
                $stmt,
                $manualTypes,
                $paramsManual
            );

            if (!$stmt->execute()) {
                $errno = $stmt->errno;
                $error = $stmt->error;
                $stmt->close();
                throw csb_trip_insert_exception($conn, $errno, $error, 'No se pudo registrar el viaje manual.');
            }

            $nuevoId = (int)$stmt->insert_id;
            $stmt->close();
            $conn->commit();

            csb_json(true, [
                'id' => $nuevoId,
                'estado' => 'MANUAL',
                'redirect' => 'consolidado_salidas_buses.php?fecha_inicio=' . rawurlencode($fechaManual) . '&fecha_fin=' . rawurlencode($fechaManual) . '&revision=MANUAL',
            ], 'Viaje manual registrado correctamente.');
        } catch (Throwable $e) {
            $conn->rollback();
            csb_json(false, [], 'No se pudo registrar el viaje manual: ' . $e->getMessage(), in_array($e->getCode(), [403,409,422,429], true) ? $e->getCode() : 500);
        }
    }

    csb_json(false, [], 'Accion no reconocida.', 400);
}

$buscar = trim((string)($_GET['buscar'] ?? ''));
$revisionPermitidas = ['PENDIENTE', 'VALIDADO', 'OBSERVADO', 'CORREGIDO', 'ANULADO', 'MANUAL', 'TRANSBORDADO', 'TRANSBORDO'];
$revisionValores = array_filter((array)($_GET['revision'] ?? []), 'is_string');
$revisionNormalizadas = array_map(static fn(string $value): string => strtoupper(trim($value)), $revisionValores);
$revisiones = array_values(array_intersect($revisionPermitidas, $revisionNormalizadas));
$revisionLabel = $revisiones ? implode(', ', $revisiones) : 'TODOS';

$rows = [];
$duplicateHojaRutaKeys = [];
$duplicatePhysicalCodeKeys = [];
$pageError = '';
$ultimoCierre = null;
$cierresEnRango = 0;
$retiradosEnRango = 0;
$rowsForDateTotal = 0;
$sedeGroups = [];
$rowGroupsById = [];
$groupCounters = [];
$controlAmountCounters = ['all' => 0, 'with' => 0, 'without' => 0];
$conductoresActivos = [];
$driverLicensesByDni = [];
$manualCatalog = ['placas' => [], 'sedes' => []];
$kpis = [
    'registros' => 0,
    'unidades' => 0,
    'conductores' => 0,
    'pendientes' => 0,
    'observados' => 0,
    'validados' => 0,
    'corregidos' => 0,
    'anulados' => 0,
    'manuales' => 0,
    'transbordados' => 0,
    'transbordos' => 0,
];

if ($tableReady) {
    try {
        if ($canEdit) {
            $conductoresActivos = csb_fetch_conductores($conn, $isAdmin);
        }
        if ($isAdmin) {
            $manualCatalog = csb_fetch_manual_catalog($conn);
        }

        if (csb_column_exists($conn, 'tb_sedes', 'clm_sedes_grupo_pizarra')) {
            $estadoWhere = csb_column_exists($conn, 'tb_sedes', 'clm_sedes_estado')
                ? "WHERE IFNULL(clm_sedes_estado, 1) = 1"
                : "";
            $sedeRows = csb_fetch_all($conn, "
                SELECT
                    COALESCE(NULLIF(TRIM(clm_sedes_abr), ''), '') AS abr,
                    COALESCE(NULLIF(TRIM(clm_sedes_name), ''), '') AS nombre,
                    COALESCE(NULLIF(TRIM(clm_sedes_grupo_pizarra), ''), 'SIN GRUPO') AS grupo
                FROM tb_sedes
                {$estadoWhere}
            ");
            foreach ($sedeRows as $sedeRow) {
                $grupo = trim((string)($sedeRow['grupo'] ?? 'SIN GRUPO'));
                $grupo = $grupo !== '' ? $grupo : 'SIN GRUPO';
                foreach (['abr', 'nombre'] as $field) {
                    $label = csb_norm($sedeRow[$field] ?? '');
                    if ($label !== '') {
                        $sedeGroups[$label] = $grupo;
                    }
                }
            }
        }

        $dateTotalRows = csb_fetch_all($conn, "
            SELECT COUNT(*) AS total
            FROM tb_progbuses_salida_consolidado
            WHERE clm_salprog_fecha_operativa BETWEEN ? AND ?
        ", 'ss', [$fechaInicio, $fechaFin]);
        $rowsForDateTotal = (int)($dateTotalRows[0]['total'] ?? 0);

        $where = ["clm_salprog_fecha_operativa BETWEEN ? AND ?"];
        $types = 'ss';
        $params = [$fechaInicio, $fechaFin];

        if ($revisiones) {
            $placeholders = implode(', ', array_fill(0, count($revisiones), '?'));
            $where[] = "clm_salprog_revision_estado IN ({$placeholders})";
            $types .= str_repeat('s', count($revisiones));
            array_push($params, ...$revisiones);
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $where[] = "(
                clm_salprog_bus LIKE ?
                OR clm_salprog_placa LIKE ?
                OR clm_salprog_servicio LIKE ?
                OR clm_salprog_origen LIKE ?
                OR clm_salprog_destino LIKE ?
                OR clm_salprog_ruta_texto LIKE ?
                OR clm_salprog_conductores_texto LIKE ?
                OR clm_salprog_comentario_horario LIKE ?
                OR clm_salprog_comentario_revision LIKE ?
                OR clm_salprog_correccion LIKE ?
                OR clm_salprog_hojaruta LIKE ?
            )";
            $types .= 'sssssssssss';
            array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }

        $reportOwnerReady = csb_column_exists($conn, 'tb_placas', 'clm_placas_DUEÑO');
        $reportOwnerSelect = $reportOwnerReady ? "COALESCE(rp.`clm_placas_DUEÑO`, '')" : "''";
        $reportOwnerJoin = $reportOwnerReady ? 'LEFT JOIN tb_placas rp ON rp.clm_placas_id = sc.clm_salprog_idplaca' : '';
        $rows = csb_fetch_all($conn, "
            SELECT sc.*, $reportOwnerSelect AS reporte_dueno
            FROM tb_progbuses_salida_consolidado sc
            $reportOwnerJoin
            WHERE " . implode(' AND ', $where) . "
            ORDER BY clm_salprog_fecha_operativa ASC, clm_salprog_hora_orden ASC, clm_salprog_horasalida ASC, clm_salprog_bus ASC, clm_salprog_id ASC
        ", $types, $params);
        $driverLicensesByDni = csb_fetch_driver_licenses_by_dni($conn, csb_driver_dnis_from_rows($rows));

        $codeIndex = csb_code_index(csb_code_records($conn, $hojaFisicaCodigoReady));
        foreach ($codeIndex['hojaruta'] as $key => $matches) {
            if (count($matches) > 1) $duplicateHojaRutaKeys[$key] = true;
        }
        foreach ($codeIndex['hojaruta_fisica_codigo'] as $key => $matches) {
            if (count($matches) > 1) $duplicatePhysicalCodeKeys[$key] = true;
        }
        unset($codeIndex);

        if (csb_table_exists($conn, 'tb_progbuses_cierre_operativo')) {
            $cierreRows = csb_fetch_all($conn, "
                SELECT *
                FROM tb_progbuses_cierre_operativo
                WHERE clm_cierre_fecha BETWEEN ? AND ?
                ORDER BY clm_cierre_fecha DESC, clm_cierre_id DESC
            ", 'ss', [$fechaInicio, $fechaFin]);

            $ultimoCierre = $cierreRows[0] ?? null;
            $cierresEnRango = count($cierreRows);
            foreach ($cierreRows as $cierreRow) {
                $retiradosEnRango += (int)($cierreRow['clm_cierre_total_retirados'] ?? 0);
            }
        }
    } catch (Throwable $e) {
        $pageError = $e->getMessage();
    }
}

$placas = [];
$conductoresSet = [];
foreach ($rows as $row) {
    $kpis['registros']++;
    $controlAmountCounters['all']++;
    if ($controlAmountsReady && csb_has_control_amounts(csb_control_amounts($row))) {
        $controlAmountCounters['with']++;
    } elseif ($controlAmountsReady) {
        $controlAmountCounters['without']++;
    }
    $rowId = (int)($row['clm_salprog_id'] ?? 0);
    $groups = csb_row_groups($row, $sedeGroups);
    if (!$groups && $sedeGroups) {
        $groups = ['SIN GRUPO'];
    }
    $rowGroupsById[$rowId] = $groups;
    foreach ($groups as $group) {
        $groupCounters[$group] = ($groupCounters[$group] ?? 0) + 1;
    }

    $placaId = (int)($row['clm_salprog_idplaca'] ?? 0);
    if ($placaId > 0) {
        $placas[$placaId] = true;
    }

    $estadoRow = strtoupper((string)($row['clm_salprog_revision_estado'] ?? 'PENDIENTE'));
    if ($estadoRow === 'VALIDADO') $kpis['validados']++;
    elseif ($estadoRow === 'OBSERVADO') $kpis['observados']++;
    elseif ($estadoRow === 'CORREGIDO') $kpis['corregidos']++;
    elseif ($estadoRow === 'ANULADO') $kpis['anulados']++;
    elseif ($estadoRow === 'MANUAL') $kpis['manuales']++;
    elseif ($estadoRow === 'TRANSBORDADO') $kpis['transbordados']++;
    elseif ($estadoRow === 'TRANSBORDO') $kpis['transbordos']++;
    else $kpis['pendientes']++;

    $hasConductor = false;
    $conductoresJson = json_decode((string)($row['clm_salprog_conductores_json'] ?? '[]'), true);
    if (is_array($conductoresJson)) {
        foreach ($conductoresJson as $conductor) {
            $key = (int)($conductor['idconductor'] ?? 0);
            if ($key > 0) {
                $conductoresSet[$key] = true;
                $hasConductor = true;
            }
        }
    }

    if (!$hasConductor) {
        $conductoresTexto = trim((string)($row['clm_salprog_conductores_texto'] ?? ''));
        if ($conductoresTexto !== '') {
            foreach (preg_split('/\s+\|\s+/', $conductoresTexto) as $conductorTexto) {
                $conductorTexto = trim((string)$conductorTexto);
                if ($conductorTexto !== '') {
                    $conductoresSet['txt:' . strtolower($conductorTexto)] = true;
                }
            }
        }
    }
}
$kpis['unidades'] = count($placas);
$kpis['conductores'] = count($conductoresSet);
ksort($groupCounters, SORT_NATURAL | SORT_FLAG_CASE);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Flota | Consolidado de salidas</title>
    <link rel="icon" href="<?= n360_asset('img/norte360.png') ?>" type="image/png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/header_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/sidebar_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/main_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/footer_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/content_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/dialog_n360.css') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(n360_asset_url('assets/css/flota_consolidado_salidas_n360.css') . '&csb=driver-order-1&revision-filter=1', ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(n360_asset_url('assets/css/flota_evidencias_n360.css') . '&fe=readonly-4', ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(n360_asset_url('assets/css/flota_salida_historial_n360.css') . '&hist=consolidado-2', ENT_QUOTES, 'UTF-8') ?>">
</head>
<body>
<?php n360_render_sidebar(); ?>
<?php n360_render_header(['title' => 'Flota', 'subtitle' => 'Consolidado operativo']); ?>

<div class="n360-main">
    <?php n360_render_content_separator('top'); ?>

    <main class="n360-content csb-page">
        <section class="csb-hero">
            <div>
                <span class="csb-eyebrow"><i class="bi bi-bus-front-fill"></i> Consolidado de salidas de Buses</span>
                <h1>Buses con Programación Cerrada</h1>
            </div>
            <div class="csb-hero-meta">
                <span><i class="bi bi-calendar2-check"></i> <?= csb_h($periodoOperativoLabel) ?></span>
                <span><i class="bi bi-clock-history"></i> Cierre (Pe) 04:59am</span>
                <button type="button" class="csb-btn csb-btn--hero-soft" data-salprog-history-open><i class="bi bi-clock-history"></i> Historial</button>
                <?php n360_contract_button($conn, 'csb-btn csb-btn--hero-soft'); ?>
                <button type="button" class="csb-btn csb-btn--hero" data-csb-export-pdf><i class="bi bi-file-earmark-pdf"></i> PDF</button>
                <button type="button" class="csb-btn csb-btn--hero" data-csb-export-route-pdf><i class="bi bi-file-earmark-richtext"></i> PDF Hoja de Ruta</button>
                <button type="button" class="csb-btn csb-btn--excel" data-csb-export-bus-excel><i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Excel de buses</button>
                <?php if ($isAdmin): ?>
                    <button type="button" class="csb-btn csb-btn--hero-soft" data-csb-manual-open><i class="bi bi-plus-circle"></i> Viaje manual</button>
                    <button type="button" class="csb-btn csb-btn--hero-soft" data-csb-calendar-open><i class="bi bi-calendar3"></i> Calendario</button>
                <?php endif; ?>
            </div>
        </section>

        <?php if (!$tableReady): ?>
            <div class="csb-alert csb-alert--warn">
                <i class="bi bi-exclamation-triangle-fill"></i>
                Crea primero la tabla con el script <strong>database/tb_progbuses_salida_consolidado.sql</strong> y luego actualiza la rutina del cierre operativo.
            </div>
        <?php endif; ?>

        <?php if ($pageError !== ''): ?>
            <div class="csb-alert csb-alert--danger">
                <i class="bi bi-x-octagon-fill"></i>
                <?= csb_h($pageError) ?>
            </div>
        <?php endif; ?>

        <section class="csb-summary">
            <article class="csb-kpi csb-kpi--registros">
                <span>Registros</span>
                <strong><?= number_format($kpis['registros']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--unidades">
                <span>Unidades</span>
                <strong><?= number_format($kpis['unidades']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--conductores">
                <span>Conductores</span>
                <strong><?= number_format($kpis['conductores']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--pendientes">
                <span>Pendientes</span>
                <strong><?= number_format($kpis['pendientes']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--observados">
                <span>Observados</span>
                <strong><?= number_format($kpis['observados']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--validados">
                <span>Validados</span>
                <strong><?= number_format($kpis['validados']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--corregidos">
                <span>Corregidos</span>
                <strong><?= number_format($kpis['corregidos']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--manual">
                <span>Manuales</span>
                <strong><?= number_format($kpis['manuales']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--transbordado">
                <span>Transbordados</span>
                <strong><?= number_format($kpis['transbordados']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--transbordo">
                <span>Transbordos</span>
                <strong><?= number_format($kpis['transbordos']) ?></strong>
            </article>

            <article class="csb-kpi csb-kpi--danger">
                <span>Anulados</span>
                <strong><?= number_format($kpis['anulados']) ?></strong>
            </article>
        </section>

        <section class="csb-filter">
            <form method="get" class="csb-filter-grid" autocomplete="off">
                <label>
                    <span>Fecha operativa inicial</span>
                    <input type="date" name="fecha_inicio" value="<?= csb_h($fechaInicio) ?>">
                </label>
                <label>
                    <span>Fecha operativa final</span>
                    <input type="date" name="fecha_fin" value="<?= csb_h($fechaFin) ?>">
                </label>
                <div data-csb-revision-filter>
                    <span class="csb-filter-caption" id="csbRevisionFilterLabel">Revisión</span>
                    <details class="csb-revision-filter-menu">
                        <summary class="csb-revision-filter-toggle" aria-labelledby="csbRevisionFilterLabel csbRevisionFilterValue">
                            <span id="csbRevisionFilterValue" data-csb-revision-filter-value><?= csb_h(count($revisiones) > 1 ? count($revisiones) . ' seleccionados' : ($revisiones[0] ?? 'Todos')) ?></span>
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </summary>
                        <div class="csb-revision-filter-options" role="group" aria-labelledby="csbRevisionFilterLabel">
                            <?php foreach ($revisionPermitidas as $opcion): ?>
                                <label class="csb-revision-filter-option">
                                    <input type="checkbox" name="revision[]" value="<?= csb_h($opcion) ?>"
                                        <?= in_array($opcion, $revisiones, true) ? 'checked' : '' ?>>
                                    <?= csb_h($opcion) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </div>
                <label class="csb-filter-search">
                    <span>Buscar</span>
                    <input type="search" name="buscar" value="<?= csb_h($buscar) ?>" placeholder="Bus, placa, conductor, ruta, comentario...">
                </label>
                <div class="csb-filter-actions">
                    <button type="submit" class="csb-btn csb-btn--primary"><i class="bi bi-funnel"></i> Filtrar</button>
                    <a class="csb-btn csb-btn--soft" href="consolidado_salidas_buses.php"><i class="bi bi-x-circle"></i> Limpiar</a>
                </div>
            </form>
        </section>

        <section class="csb-close-info">
            <div>
                <span>Periodo operativo</span>
                <strong><?= csb_h($periodoOperativoLabel) ?></strong>
            </div>
            <div>
                <span>Ultima ejecucion</span>
                <strong><?= $ultimoCierre ? csb_h(csb_date_label($ultimoCierre['clm_cierre_datetime'] ?? '', 'd/m/Y H:i')) : '-' ?></strong>
            </div>
            <div>
                <span>Cierres / retirados</span>
                <strong><?= number_format($cierresEnRango) ?> / <?= number_format($retiradosEnRango) ?></strong>
            </div>
            <div>
                <span>Estado ultimo cierre</span>
                <strong><?= $ultimoCierre ? csb_h($ultimoCierre['clm_cierre_estado'] ?? '-') : '-' ?></strong>
            </div>
        </section>

        <?php n360_flota_evidence_render($fechaInicio, $fechaFin, true, $canEdit); ?>

        <?php if ($groupCounters): ?>
            <section class="csb-group-filter" data-csb-group-filter>
                <button type="button" class="csb-group-btn is-active" data-csb-group="__ALL__">
                    Todos <span><?= number_format(count($rows)) ?></span>
                </button>
                <?php foreach ($groupCounters as $group => $total): ?>
                    <button type="button" class="csb-group-btn" data-csb-group="<?= csb_h($group) ?>">
                        <?= csb_h($group) ?> <span><?= number_format($total) ?></span>
                    </button>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="csb-card">
            <div class="csb-card-head">
                <div>
                    <h2>Consolidado de salidas de buses programados</h2>
                    <p>Datos capturados antes de limpiar la pizarra; los comentarios se guardan en esta tabla auxiliar.</p>
                </div>
                <div class="csb-card-head-actions">
                    <div class="csb-amount-filter <?= $controlAmountsReady ? '' : 'is-disabled' ?>" data-csb-amount-filter aria-label="Filtrar viajes por importes de control">
                        <span class="csb-amount-filter__label"><i class="bi bi-cash-stack" aria-hidden="true"></i> Importes</span>
                        <div class="csb-amount-filter__options" role="group" aria-label="Estado de importes">
                            <button type="button" class="is-active" data-csb-amount="ALL" aria-pressed="true">
                                Todos <b data-csb-amount-count="ALL"><?= number_format($controlAmountCounters['all']) ?></b>
                            </button>
                            <button type="button" data-csb-amount="WITH" aria-pressed="false" <?= $controlAmountsReady ? '' : 'disabled' ?>>
                                Con importes <b data-csb-amount-count="WITH"><?= number_format($controlAmountCounters['with']) ?></b>
                            </button>
                            <button type="button" data-csb-amount="WITHOUT" aria-pressed="false" <?= $controlAmountsReady ? '' : 'disabled' ?>>
                                Sin importes <b data-csb-amount-count="WITHOUT"><?= number_format($controlAmountCounters['without']) ?></b>
                            </button>
                        </div>
                    </div>
                    <button
                        type="button"
                        class="csb-btn csb-btn--general"
                        data-csb-general-open
                        title="Ver resumen de estados por fecha operativa"
                    >
                        <i class="bi bi-bar-chart-line"></i>
                        <span>Resumen general</span>
                    </button>
                    <button
                        type="button"
                        class="csb-btn csb-btn--route-list"
                        data-csb-hojarutas-open
                        title="Ver Hojas de Ruta de los viajes visibles"
                    >
                        <i class="bi bi-card-list"></i>
                        <span>Ver Hojas de Ruta</span>
                    </button>
                    <button
                        type="button"
                        class="csb-btn csb-btn--sort-route"
                        data-csb-sort-hojaruta
                        aria-pressed="false"
                        title="Ordenar visualmente por Hoja de Ruta"
                    >
                        <i class="bi bi-sort-numeric-down"></i>
                        <span data-csb-sort-hojaruta-label>Ordenar por Hoja de Ruta</span>
                    </button>
                    <span class="csb-visible-pill" data-csb-visible-pill><?= number_format(count($rows)) ?> registros</span>
                </div>
            </div>

            <?php if ($canEdit || ($canApprove && $aprobacionReady)): ?>
                <div class="csb-bulk-bar" data-csb-bulk-bar>
                    <div class="csb-save-mode" role="group" aria-label="Modo de guardado">
                        <button type="button" class="is-active" data-csb-mode="individual" aria-pressed="true"><i class="bi bi-pencil-square" aria-hidden="true"></i> Individual</button>
                        <button type="button" data-csb-mode="bulk" aria-pressed="false"><i class="bi bi-ui-checks" aria-hidden="true"></i> Masivo</button>
                    </div>
                    <span class="csb-bulk-count" data-csb-bulk-count aria-live="polite">0 viajes modificados</span>
                    <div class="csb-bulk-actions" hidden data-csb-bulk-actions>
                        <?php if ($canApprove && $aprobacionReady): ?>
                            <button type="button" class="csb-btn csb-btn--approve-visible" data-csb-approve-visible disabled title="Marcar APROBADO en los viajes visibles"><i class="bi bi-check2-all" aria-hidden="true"></i> Aprobar visibles</button>
                        <?php endif; ?>
                        <button type="button" class="csb-btn csb-btn--primary" data-csb-bulk-save disabled><i class="bi bi-save" aria-hidden="true"></i> Guardar cambios</button>
                        <button type="button" class="csb-btn csb-btn--soft" data-csb-bulk-cancel disabled><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelar cambios</button>
                    </div>
                </div>
            <?php endif; ?>
            <div class="csb-table-wrap">
                <table class="csb-table" data-csb-table>
                    <thead>
                        <tr>
                            <th>Fecha operativa</th>
                            <th>Hora</th>
                            <th>Unidad</th>
                            <th>Programacion</th>
                            <th>Hoja de ruta</th>
                            <th>Conductores</th>
                            <th>Revision</th>
                            <th>Comentario / Correccion</th>
                            <th data-csb-report-exclude>Accion</th>
                            <th data-csb-report-exclude>Aprobacion final</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$rows): ?>
                            <?php
                                $emptyMessage = $rowsForDateTotal <= 0
                                    ? 'No hay consolidado para esta fecha operativa. Si es una fecha anterior a la implementacion, el cron aun no capturaba estos respaldos; si es posterior, probablemente no hubo unidades programadas al cierre.'
                                    : 'No hay registros para los filtros seleccionados.';
                            ?>
                            <tr>
                                <td colspan="10" class="csb-empty"><?= csb_h($emptyMessage) ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $row): ?>
                            <?php
                                $id = (int)($row['clm_salprog_id'] ?? 0);
                                $estado = strtoupper((string)($row['clm_salprog_revision_estado'] ?? 'PENDIENTE'));
                                $estadoPermiteConductores = in_array($estado, CSB_ESTADOS_EDICION_CONDUCTORES, true);
                                $busLabel = trim((string)($row['clm_salprog_bus'] ?? ''));
                                $placaLabel = trim((string)($row['clm_salprog_placa'] ?? ''));
                                $unidadLabel = $busLabel !== '' && $placaLabel !== '' ? "{$busLabel} ({$placaLabel})" : ($busLabel ?: ($placaLabel ?: '-'));
                                $rowGroups = $rowGroupsById[$id] ?? [];
                                $conductoresLineas = csb_conductores_lineas($row['clm_salprog_conductores_texto'] ?? '');
                                $driverHistory = csb_driver_history_payload($row['clm_salprog_conductores_json'] ?? '');
                                $driverHistoryCount = count($driverHistory['historial_ediciones'] ?? []);
                                $driverHistoryJson = json_encode($driverHistory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                if (!is_string($driverHistoryJson)) {
                                    $driverHistoryJson = '{"captura_original":[],"historial_ediciones":[]}';
                                }
                                $hojaRuta = trim((string)($row['clm_salprog_hojaruta'] ?? ''));
                                $hojaFisicaRevisada = (int)($row['clm_salprog_hojaruta_fisica_revisada'] ?? 0) === 1;
                                $hojaFisicaCodigo = (string)($row['clm_salprog_hojaruta_fisica_codigo'] ?? '');
                                $physicalCodeDuplicate = isset($duplicatePhysicalCodeKeys[csb_hojaruta_key($hojaFisicaCodigo)]);
                                $aprobadoOficial = (int)($row['clm_salprog_aprobado_oficial'] ?? 0) === 1;
                                $tieneHojaRuta = $hojaRuta !== '';
                                $hojaRutaDuplicada = $tieneHojaRuta && isset($duplicateHojaRutaKeys[csb_hojaruta_key($hojaRuta)]);
                                $controlAmounts = $controlAmountsReady
                                    ? csb_control_amounts($row)
                                    : ['viaje' => 0.0, 'cond1' => 0.0, 'cond2' => 0.0];
                                $hasControlAmounts = $controlAmountsReady && csb_has_control_amounts($controlAmounts);
                                $rowClasses = [];
                                if ($tieneHojaRuta) $rowClasses[] = 'csb-row--hojaruta';
                                if ($hojaRutaDuplicada) $rowClasses[] = 'csb-row--hojaruta-duplicate';
                                if ($hasControlAmounts) $rowClasses[] = 'csb-row--control-impact';
                            ?>
                            <tr
                                class="<?= csb_h(implode(' ', $rowClasses)) ?>"
                                data-csb-row="<?= $id ?>"
                                data-csb-groups="<?= csb_h(implode('|', $rowGroups)) ?>"
                                data-csb-db-revision="<?= csb_h($estado) ?>"
                                data-csb-has-hojaruta="<?= $tieneHojaRuta ? '1' : '0' ?>"
                                data-csb-hojaruta-duplicate="<?= $hojaRutaDuplicada ? '1' : '0' ?>"
                                data-csb-physical-code-duplicate="<?= $physicalCodeDuplicate ? '1' : '0' ?>"
                                data-csb-control-ready="<?= $controlAmountsReady ? '1' : '0' ?>"
                                data-csb-has-control-amounts="<?= $hasControlAmounts ? '1' : '0' ?>"
                                data-csb-control-viaje="<?= csb_h(number_format($controlAmounts['viaje'], 4, '.', '')) ?>"
                                data-csb-control-cond1="<?= csb_h(number_format($controlAmounts['cond1'], 4, '.', '')) ?>"
                                data-csb-control-cond2="<?= csb_h(number_format($controlAmounts['cond2'], 4, '.', '')) ?>"
                                data-csb-transfer-date="<?= csb_h($row['clm_salprog_fecha_operativa'] ?? $fechaOperativa) ?>"
                                data-csb-transfer-hour="<?= csb_h(csb_hora_label($row['clm_salprog_horasalida'] ?? '')) ?>"
                                data-csb-transfer-idplaca="<?= (int)($row['clm_salprog_idplaca'] ?? 0) ?>"
                                data-csb-transfer-unit="<?= csb_h($unidadLabel) ?>"
                                data-csb-report-bus="<?= csb_h($busLabel) ?>"
                                data-csb-report-placa="<?= csb_h($placaLabel) ?>"
                                data-csb-report-eddie="<?= csb_route_owner_eddie($row['reporte_dueno'] ?? '') ? '1' : '0' ?>"
                                data-csb-transfer-service="<?= csb_h($row['clm_salprog_servicio'] ?? '') ?>"
                                data-csb-transfer-idorigen="<?= (int)($row['clm_salprog_idorigen'] ?? 0) ?>"
                                data-csb-transfer-origin="<?= csb_h($row['clm_salprog_origen'] ?? '') ?>"
                                data-csb-transfer-iddestino="<?= (int)($row['clm_salprog_iddestino'] ?? 0) ?>"
                                data-csb-transfer-destination="<?= csb_h($row['clm_salprog_destino'] ?? '') ?>"
                                data-csb-transfer-ruta-ids="<?= csb_h($row['clm_salprog_ruta_ids'] ?? '') ?>"
                                data-csb-transfer-route="<?= csb_h($row['clm_salprog_ruta_texto'] ?? '') ?>"
                                data-csb-driver-history="<?= csb_h($driverHistoryJson) ?>"
                                data-csb-driver-order-token="<?= csb_h(n360_flota_driver_order_token($row)) ?>"
                            >
                                <td class="csb-date-cell">
                                    <strong><?= csb_h(csb_date_label($row['clm_salprog_fecha_operativa'] ?? '')) ?></strong>
                                    <small>Dia operativo</small>
                                </td>
                                <td>
                                    <strong><?= csb_h(csb_hora_label($row['clm_salprog_horasalida'] ?? '')) ?></strong>
                                    <small>#<?= (int)($row['clm_salprog_progid'] ?? 0) ?></small>
                                </td>
                                <td>
                                    <strong><?= csb_h($unidadLabel) ?></strong>
                                    <small><?= csb_h($row['clm_salprog_servicio'] ?? '-') ?></small>
                                </td>
                                <td>
                                    <strong><?= csb_h(($row['clm_salprog_origen'] ?? '-') . ' -> ' . ($row['clm_salprog_destino'] ?? '-')) ?></strong>
                                    <small><?= csb_h($row['clm_salprog_ruta_texto'] ?: 'Sin ruta adicional') ?></small>
                                    <?php if (trim((string)($row['clm_salprog_comentario_horario'] ?? '')) !== ''): ?>
                                        <em><?= csb_h($row['clm_salprog_comentario_horario']) ?></em>
                                    <?php endif; ?>
                                </td>
                                <td class="csb-hojaruta-cell">
                                    <textarea
                                        data-csb-field="hojaruta"
                                        rows="3"
                                        placeholder="<?= $canEdit ? 'Digita la hoja de ruta anexa' : 'Sin hoja de ruta' ?>"
                                        aria-label="Hoja de ruta anexa"
                                        <?= $canEdit ? '' : 'readonly' ?>
                                    ><?= csb_h($hojaRuta) ?></textarea>
                                    <label class="csb-physical-route"<?= $hojaFisicaReady ? '' : ' title="Control de hoja fisica no disponible"' ?>>
                                        <input
                                            type="checkbox"
                                            data-csb-field="hojaruta_fisica_revisada"
                                            <?= $hojaFisicaRevisada ? 'checked' : '' ?>
                                            <?= $canEdit && $hojaFisicaReady ? '' : 'disabled' ?>
                                        >
                                        <span>Hoja física revisada</span>
                                    </label>
                                    <label class="csb-physical-route-code">
                                        <span>Codigo de hoja fisica</span>
                                        <input type="text" data-csb-field="hojaruta_fisica_codigo" maxlength="255"
                                            class="<?= $physicalCodeDuplicate ? 'is-duplicate' : '' ?>"
                                            value="<?= csb_h($hojaFisicaCodigo) ?>"
                                            <?= $canEdit ? '' : 'readonly' ?>
                                            <?= $hojaFisicaCodigoReady ? '' : 'disabled title="Codigo de hoja fisica no disponible"' ?>>
                                    </label>
                                    <small class="csb-code-state<?= $physicalCodeDuplicate ? ' is-duplicate' : '' ?>" data-csb-physical-code-state <?= $physicalCodeDuplicate ? '' : 'hidden' ?> aria-live="polite"><?= $physicalCodeDuplicate ? 'Codigo de hoja fisica repetido' : '' ?></small>
                                    <small class="csb-hojaruta-state" data-csb-hojaruta-state>
                                        <i class="bi <?= $hojaRutaDuplicada ? 'bi-exclamation-triangle-fill' : ($tieneHojaRuta ? 'bi-check-circle-fill' : 'bi-circle') ?>"></i>
                                        <span><?= $hojaRutaDuplicada ? 'Duplicada: revisar antes de continuar' : ($tieneHojaRuta ? 'Hoja de ruta registrada Ã‚Â· sin duplicados' : 'Sin número de hoja de ruta') ?></span>
                                    </small>
                                </td>
                                <td>
                                    <div class="csb-drivers" data-csb-drivers>
                                        <?php if (!$conductoresLineas): ?>
                                            <span class="csb-driver-line csb-driver-line--empty">
                                                <span data-csb-driver-text>Sin conductor asignado</span>
                                            </span>
                                        <?php endif; ?>
                                        <?php foreach ($conductoresLineas as $indexConductor => $conductor): ?>
                                            <?php
                                                $conductorDni = csb_driver_dni_from_label($conductor);
                                                $conductorLicencia = $conductorDni !== '' ? ($driverLicensesByDni[$conductorDni] ?? '') : '';
                                            ?>
                                            <span
                                                class="csb-driver-line"
                                                data-csb-driver-line
                                                data-csb-driver-index="<?= (int)$indexConductor ?>"
                                                data-csb-driver-dni="<?= csb_h($conductorDni) ?>"
                                                data-csb-driver-license="<?= csb_h($conductorLicencia) ?>"
                                            >
                                                <span data-csb-driver-text><?= csb_h($conductor) ?></span>
                                                <?php if ($canEdit): ?>
                                                <button
                                                    type="button"
                                                    class="csb-driver-edit"
                                                    data-csb-driver-edit
                                                    data-csb-driver-index="<?= (int)$indexConductor ?>"
                                                    title="Editar conductor"
                                                    aria-label="Editar conductor"
                                                    <?= $estadoPermiteConductores ? '' : 'hidden' ?>
                                                >
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <?php endif; ?>
                                            </span>
                                        <?php endforeach; ?>
                                        <?php if ($canEdit && count($conductoresLineas) < 2): ?>
                                            <button
                                                type="button"
                                                class="csb-driver-add"
                                                data-csb-driver-add
                                                title="Agregar conductor"
                                                aria-label="Agregar conductor"
                                                <?= $estadoPermiteConductores ? '' : 'hidden' ?>
                                            >
                                                <i class="bi bi-person-plus-fill"></i>
                                                <span>Agregar conductor</span>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="csb-driver-tools">
                                    <?php if ($canEdit && $driverSwapReady): ?>
                                    <button type="button" class="csb-driver-edit" data-csb-driver-swap
                                        title="Intercambiar conductores" aria-label="Intercambiar conductores"
                                        <?= count($conductoresLineas) === 2 ? '' : 'hidden' ?>>
                                        <i class="bi bi-arrow-down-up" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <button
                                        type="button"
                                        class="csb-driver-history-btn"
                                        data-csb-driver-history-open
                                        title="Ver historial de cambios de conductor"
                                        aria-label="Ver historial de cambios de conductor"
                                        <?= $driverHistoryCount > 0 ? '' : 'disabled' ?>
                                    >
                                        <i class="bi bi-clock-history"></i>
                                        <span>Historial</span>
                                        <b data-csb-driver-history-count><?= number_format($driverHistoryCount) ?></b>
                                    </button>
                                    </div>
                                    <small>Asignacion capturada del modulo Conductores</small>
                                </td>
                                <td>
                                    <div class="csb-revision-cell">
                                        <input type="hidden" data-csb-field="estado" value="<?= csb_h($estado) ?>">
                                        <span class="csb-status <?= csb_h(csb_estado_class($estado)) ?>" data-csb-status><?= csb_h($estado) ?></span>
                                        <small data-csb-saved>
                                            <?= !empty($row['clm_salprog_datetime_revision']) ? csb_h(csb_date_label($row['clm_salprog_datetime_revision'], 'd/m/Y H:i')) : 'Sin revision registrada' ?>
                                        </small>
                                        <?php if ($canEdit || ($canApprove && $aprobacionReady)): ?>
                                            <span class="csb-revision-pending" data-csb-pending aria-hidden="true"><i class="bi bi-circle-fill" aria-hidden="true"></i> Sin guardar</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <textarea data-csb-field="comentario" rows="2" placeholder="Comentario de revision" <?= $canEdit ? '' : 'readonly' ?>><?= csb_h($row['clm_salprog_comentario_revision'] ?? '') ?></textarea>
                                    <textarea data-csb-field="correccion" rows="2" placeholder="Correccion aplicada o pendiente" <?= $canEdit ? '' : 'readonly' ?>><?= csb_h($row['clm_salprog_correccion'] ?? '') ?></textarea>
                                </td>
                                <td data-csb-report-exclude>
                                    <div class="csb-action-panel">
                                        <div class="csb-control-impact <?= !$controlAmountsReady ? 'csb-control-impact--unavailable' : ($hasControlAmounts ? 'csb-control-impact--warn' : 'csb-control-impact--clear') ?>" data-csb-control-impact>
                                            <div class="csb-control-impact__head">
                                                <i class="bi <?= !$controlAmountsReady ? 'bi-question-circle-fill' : ($hasControlAmounts ? 'bi-exclamation-triangle-fill' : 'bi-check-circle-fill') ?>" data-csb-control-impact-icon aria-hidden="true"></i>
                                                <span>
                                                    <b data-csb-control-impact-state><?= !$controlAmountsReady ? 'Control no disponible' : ($hasControlAmounts ? 'Con importes en control' : 'Sin importes en control') ?></b>
                                                    <small data-csb-control-impact-note><?= !$controlAmountsReady ? 'No se pudieron consultar los campos' : ($hasControlAmounts ? 'Confirmar antes de anular' : 'Sin impacto sobre montos') ?></small>
                                                </span>
                                            </div>
                                            <?php if ($controlAmountsReady): ?>
                                                <div class="csb-control-impact__amounts">
                                                    <?php foreach (['viaje' => 'Viaje', 'cond1' => 'Cond. 1', 'cond2' => 'Cond. 2'] as $amountKey => $amountLabel): ?>
                                                        <span class="<?= $controlAmounts[$amountKey] > 0 ? 'is-set' : '' ?>" data-csb-control-amount="<?= csb_h($amountKey) ?>">
                                                            <b><?= csb_h($amountLabel) ?></b>
                                                            <strong>S/ <?= number_format($controlAmounts[$amountKey], 2) ?></strong>
                                                        </span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($canEdit): ?>
                                        <div class="csb-state-buttons" aria-label="Cambiar revision">
                                            <?php foreach (['VALIDADO' => 'Validar', 'OBSERVADO' => 'Observar', 'CORREGIDO' => 'Corregir', 'ANULADO' => 'Anular', 'PENDIENTE' => 'Pend.'] as $opcion => $label): ?>
                                                <button
                                                    type="button"
                                                    class="csb-state-btn csb-state-btn--<?= strtolower($opcion) ?> <?= $estado === $opcion ? 'is-active' : '' ?>"
                                                    data-csb-state-option="<?= $opcion ?>"
                                                    title="<?= $opcion === 'ANULADO' && $hasControlAmounts ? 'Anular requiere confirmar los importes registrados en control' : 'Marcar como ' . csb_h($opcion) ?>"
                                                >
                                                    <?= csb_h($label) ?>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if ($isAdmin): ?>
                                            <button type="button" class="csb-transfer-btn" data-csb-transfer-open title="Gestionar transbordo">
                                                <i class="bi bi-arrow-left-right"></i> Trans.
                                            </button>
                                        <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($canEdit || ($canApprove && $aprobacionReady)): ?>
                                        <button type="button" class="csb-icon-btn csb-icon-btn--save" data-csb-save="<?= $id ?>" title="<?= $canEdit ? 'Guardar revision' : 'Guardar aprobacion oficial' ?>" aria-label="<?= $canEdit ? 'Guardar revision' : 'Guardar aprobacion oficial' ?>">
                                            <i class="bi bi-check2"></i>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="csb-approval-cell" data-csb-report-exclude>
                                    <label class="csb-approval-control" data-csb-approval-control>
                                        <span class="csb-approval-box">
                                            <input type="checkbox" data-csb-field="aprobado_oficial"
                                                <?= $aprobadoOficial ? 'checked' : '' ?>
                                                <?= $canApprove && $aprobacionReady ? '' : 'disabled' ?>
                                                <?= $aprobacionReady ? '' : 'title="Aprobacion oficial no disponible"' ?>>
                                            <i class="bi bi-check-lg" aria-hidden="true"></i>
                                        </span>
                                        <span>APROBADO</span>
                                    </label>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

    <?php n360_render_content_separator('bottom'); ?>
</div>

<div class="modal fade csb-general-summary-modal" id="csbGeneralSummaryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="csb-modal-head">
                <div>
                    <span><i class="bi bi-bar-chart-line"></i> Vista general de pantalla</span>
                    <h2>Resumen de estados por fecha operativa</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="csb-general-summary-kpis">
                    <div>
                        <span>Viajes visibles</span>
                        <strong data-csb-general-total>0</strong>
                    </div>
                    <div>
                        <span>Fechas operativas</span>
                        <strong data-csb-general-dates>0</strong>
                    </div>
                    <div>
                        <span>Estados presentes</span>
                        <strong data-csb-general-statuses>0</strong>
                    </div>
                </div>

                <p class="csb-general-help">
                    El resumen se construye con los viajes actualmente visibles en la pantalla y respeta los filtros aplicados.
                    El botón de cada fecha coloca ese día como fecha operativa inicial y final en la vista.
                </p>

                <div class="csb-general-table-wrap">
                    <table class="csb-general-table">
                        <thead>
                            <tr>
                                <th>Fecha operativa</th>
                                <th>Total</th>
                                <th>Pendiente</th>
                                <th>Validado</th>
                                <th>Observado</th>
                                <th>Corregido</th>
                                <th>Anulado</th>
                                <th>Manual</th>
                                <th>Transbordado</th>
                                <th>Transbordo</th>
                            </tr>
                        </thead>
                        <tbody data-csb-general-body>
                            <tr>
                                <td colspan="10" class="csb-general-empty">Abre el resumen para calcular los estados visibles.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer csb-route-list-footer">
                <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="csb-btn csb-btn--excel" data-csb-general-excel>
                    <i class="bi bi-file-earmark-excel"></i> Descargar Excel
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade csb-hojaruta-list-modal" id="csbHojaRutaListModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="csb-modal-head">
                <div>
                    <span><i class="bi bi-card-list"></i> Vista de pantalla</span>
                    <h2>Hojas de Ruta de los viajes visibles</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="csb-route-list-summary">
                    <div>
                        <span>Viajes visibles</span>
                        <strong data-csb-hojarutas-total>0</strong>
                    </div>
                    <div>
                        <span>Con Hoja de Ruta</span>
                        <strong data-csb-hojarutas-completas>0</strong>
                    </div>
                    <div>
                        <span>Pendientes</span>
                        <strong data-csb-hojarutas-pendientes>0</strong>
                    </div>
                </div>
                <p class="csb-route-list-help">
                    Este listado se genera unicamente con las filas actualmente cargadas y visibles en la pantalla. No realiza una nueva consulta a la base de datos.
                </p>
                <div class="csb-route-list" data-csb-hojarutas-list></div>
            </div>
            <div class="modal-footer csb-route-list-footer">
                <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="csb-btn csb-btn--excel" data-csb-hojarutas-excel>
                    <i class="bi bi-file-earmark-excel"></i> Descargar Excel
                </button>
            </div>
        </div>
    </div>
</div>

<?php if ($canEdit): ?>
<div class="modal fade csb-driver-modal" id="csbDriverModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="csb-modal-head">
                <div>
                    <span><i class="bi bi-pencil-square"></i> Estado guardado <strong data-csb-driver-status></strong></span>
                    <h2 data-csb-driver-modal-title>Editar conductor del consolidado</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="csb-driver-current">
                    <span data-csb-driver-current-label>Conductor actual</span>
                    <strong data-csb-driver-current>Sin seleccionar</strong>
                </div>
                <label class="csb-driver-search">
                    <span>Buscar conductor activo</span>
                    <input type="search" data-csb-driver-search placeholder="Nombre, DNI o licencia..." autocomplete="off">
                </label>
                <div class="csb-driver-list" data-csb-driver-list></div>
                <p class="csb-driver-help">
                    El cambio quedará en el historial del viaje y se conservará su estado.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="csb-btn csb-btn--primary" data-csb-driver-save disabled>
                    <i class="bi bi-check2"></i> <span data-csb-driver-save-label>Guardar conductor</span>
                </button>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>
<div class="modal fade csb-driver-history-modal" id="csbDriverHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="csb-modal-head">
                <div>
                    <span><i class="bi bi-clock-history"></i> Trazabilidad de conductores</span>
                    <h2>Historial de cambios de conductor</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="csb-driver-history-summary">
                    <article>
                        <span>Viaje</span>
                        <strong data-csb-driver-history-trip>-</strong>
                    </article>
                    <article>
                        <span>Unidad</span>
                        <strong data-csb-driver-history-unit>-</strong>
                    </article>
                    <article>
                        <span>Ruta</span>
                        <strong data-csb-driver-history-route>-</strong>
                    </article>
                </div>

                <section class="csb-driver-history-original">
                    <span>Captura original</span>
                    <div data-csb-driver-history-original>Sin captura original disponible.</div>
                </section>

                <section class="csb-driver-history-list" data-csb-driver-history-list>
                    <div class="csb-driver-history-empty">No hay cambios de conductor registrados para este viaje.</div>
                </section>
            </div>
            <div class="modal-footer">
                <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<div class="modal fade csb-transfer-modal" id="csbTransferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <form data-csb-transfer-form autocomplete="off">
                <input type="hidden" name="source_id" value="">
                <div class="csb-modal-head">
                    <div>
                        <span><i class="bi bi-arrow-left-right"></i> Gestión operativa</span>
                        <h2>Registrar transbordo</h2>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <section class="csb-transfer-source">
                        <div class="csb-transfer-source-head">
                            <div>
                                <span>Viaje seleccionado</span>
                                <strong data-csb-transfer-source-unit>Sin seleccionar</strong>
                            </div>
                            <span class="csb-transfer-source-id" data-csb-transfer-source-id>#0</span>
                        </div>
                        <div class="csb-transfer-source-grid">
                            <div><span>Fecha / hora</span><strong data-csb-transfer-source-datetime>-</strong></div>
                            <div><span>Servicio</span><strong data-csb-transfer-source-service>-</strong></div>
                            <div><span>Ruta</span><strong data-csb-transfer-source-route>-</strong></div>
                        </div>
                    </section>

                    <section class="csb-transfer-role-section">
                        <span class="csb-transfer-section-title">¿Qué ocurrió con la unidad seleccionada?</span>
                        <div class="csb-transfer-role-grid">
                            <label class="csb-transfer-role-card">
                                <input type="radio" name="source_role" value="TRANSBORDADO" checked>
                                <span class="csb-transfer-role-icon"><i class="bi bi-bus-front"></i></span>
                                <span>
                                    <strong>Fue TRANSBORDADA</strong>
                                    <small>Esta unidad no continuó el servicio y sus pasajeros pasaron a otra unidad.</small>
                                </span>
                            </label>
                            <label class="csb-transfer-role-card">
                                <input type="radio" name="source_role" value="TRANSBORDO">
                                <span class="csb-transfer-role-icon"><i class="bi bi-arrow-right-circle"></i></span>
                                <span>
                                    <strong>Realizó el TRANSBORDO</strong>
                                    <small>Esta unidad recibió pasajeros de otra unidad y continuó el servicio.</small>
                                </span>
                            </label>
                        </div>
                    </section>

                    <section class="csb-transfer-related">
                        <div class="csb-transfer-related-head">
                            <div>
                                <span>Viaje relacionado a generar</span>
                                <h3 data-csb-transfer-counterpart-title>Unidad que realizó el TRANSBORDO</h3>
                            </div>
                            <span class="csb-transfer-role-pill" data-csb-transfer-counterpart-role>TRANSBORDO</span>
                        </div>

                        <div class="csb-manual-grid">
                            <label>
                                <span>Hora salida</span>
                                <input type="time" name="hora_salida" required>
                            </label>
                            <label>
                                <span>Unidad relacionada</span>
                                <select name="idplaca" required>
                                    <option value="">Seleccionar unidad...</option>
                                    <?php foreach ($manualCatalog['placas'] as $placa): ?>
                                        <?php
                                        $busLabel = trim((string)($placa['bus'] ?? ''));
                                        $placaLabel = trim((string)($placa['placa'] ?? ''));
                                        $servicioLabel = trim((string)($placa['servicio'] ?? ''));
                                        $optionText = trim($busLabel . ($placaLabel !== '' ? ' - ' . $placaLabel : '') . ($servicioLabel !== '' ? ' | ' . $servicioLabel : ''));
                                        ?>
                                        <option value="<?= (int)$placa['id'] ?>"><?= csb_h($optionText !== '' ? $optionText : ('Unidad #' . (int)$placa['id'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Origen</span>
                                <select name="idorigen" required>
                                    <option value="">Seleccionar origen...</option>
                                    <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                        <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span>Destino</span>
                                <select name="iddestino" required>
                                    <option value="">Seleccionar destino...</option>
                                    <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                        <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="csb-manual-wide">
                                <span>Rutas intermedias</span>
                                <select name="ruta_ids[]" multiple size="5" class="csb-manual-routes">
                                    <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                        <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small>Registra la ruta real de la unidad relacionada. No repitas origen ni destino.</small>
                            </label>
                            <label class="csb-manual-wide">
                                <span>Comentario</span>
                                <textarea name="comentario" rows="3" placeholder="Motivo del transbordo, punto de incidencia o referencia operativa"></textarea>
                            </label>
                        </div>
                        <p class="csb-manual-help">La fecha operativa se hereda del viaje seleccionado. La nueva fila se crea con cierre 0 y programación 0; ambos registros quedan marcados como TRANSBORDADO / TRANSBORDO.</p>
                    </section>
                </div>
                <div class="modal-footer">
                    <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="csb-btn csb-btn--primary" data-csb-transfer-save>
                        <i class="bi bi-arrow-left-right"></i> Registrar transbordo
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade csb-manual-modal" id="csbManualTripModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form data-csb-manual-form autocomplete="off">
                <div class="csb-modal-head">
                    <div>
                        <span><i class="bi bi-plus-circle"></i> Registro manual</span>
                        <h2>Agregar viaje al consolidado</h2>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <div class="csb-manual-grid">
                        <label>
                            <span>Fecha operativa (guardado)</span>
                            <input type="date" name="fecha_operativa" value="<?= csb_h($fechaOperativa) ?>" required>
                        </label>
                        <label>
                            <span>Hora salida</span>
                            <input type="time" name="hora_salida" required>
                        </label>
                        <small class="csb-manual-wide">Salida real: <output data-csb-manual-real-departure aria-live="polite">-</output></small>
                        <label class="csb-manual-wide">
                            <span>Unidad</span>
                            <select name="idplaca" required>
                                <option value="">Seleccionar unidad...</option>
                                <?php foreach ($manualCatalog['placas'] as $placa): ?>
                                    <?php
                                    $busLabel = trim((string)($placa['bus'] ?? ''));
                                    $placaLabel = trim((string)($placa['placa'] ?? ''));
                                    $servicioLabel = trim((string)($placa['servicio'] ?? ''));
                                    $optionText = trim($busLabel . ($placaLabel !== '' ? ' - ' . $placaLabel : '') . ($servicioLabel !== '' ? ' | ' . $servicioLabel : ''));
                                    ?>
                                    <option value="<?= (int)$placa['id'] ?>"><?= csb_h($optionText !== '' ? $optionText : ('Unidad #' . (int)$placa['id'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            <span>Origen</span>
                            <select name="idorigen" required>
                                <option value="">Seleccionar origen...</option>
                                <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                    <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            <span>Destino</span>
                            <select name="iddestino" required>
                                <option value="">Seleccionar destino...</option>
                                <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                    <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="csb-manual-wide">
                            <span>Rutas intermedias</span>
                            <select name="ruta_ids[]" multiple size="5" class="csb-manual-routes">
                                <?php foreach ($manualCatalog['sedes'] as $sede): ?>
                                    <option value="<?= (int)$sede['id'] ?>"><?= csb_h($sede['label'] ?? $sede['nombre'] ?? ('Sede #' . (int)$sede['id'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small>Selecciona solo paradas intermedias; no repitas origen ni destino.</small>
                        </label>
                        <label class="csb-manual-wide">
                            <span>Comentario</span>
                            <textarea name="comentario" rows="3" placeholder="Motivo o referencia del viaje manual"></textarea>
                        </label>
                    </div>
                    <p class="csb-manual-help">El viaje se guardara con cierre 0, programacion 0 y estado MANUAL.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="csb-btn csb-btn--primary" data-csb-manual-save>
                        <i class="bi bi-save"></i> Guardar viaje manual
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade csb-calendar-modal" id="csbCalendarModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="csb-modal-head">
                <div>
                    <span><i class="bi bi-calendar3"></i> Solo administradores</span>
                    <h2>Calendario de programaciones cerradas</h2>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="csb-calendar-toolbar">
                    <label>
                        <span>Mes operativo</span>
                        <input type="month" value="<?= csb_h(substr($fechaOperativa, 0, 7)) ?>" data-csb-calendar-month>
                    </label>
                    <p>Cantidad de buses capturados por dia operativo en el consolidado.</p>
                </div>
                <div class="csb-calendar-grid" data-csb-calendar-grid>
                    <div class="csb-calendar-loading">Selecciona un mes para cargar el calendario.</div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="modal fade n360-salprog-history-modal" id="n360SalprogHistoryModal" tabindex="-1" aria-labelledby="n360SalprogHistoryTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="n360-salprog-history-head">
                <div>
                    <span><i class="bi bi-clock-history"></i> Auditoria operativa</span>
                    <h2 id="n360SalprogHistoryTitle">Historial de cambios</h2>
                    <p data-salprog-history-period><?= csb_h($periodoOperativoLabel) ?></p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="n360-salprog-history-toolbar">
                    <label>
                        <span>Buscar</span>
                        <input type="search" placeholder="Placa, bus, usuario o campo" data-salprog-history-search>
                    </label>
                    <label>
                        <span>Accion</span>
                        <select data-salprog-history-action>
                            <option value="TODOS">Todas</option>
                            <option value="INSERT">Creaciones</option>
                            <option value="UPDATE">Actualizaciones</option>
                            <option value="DELETE">Eliminaciones</option>
                        </select>
                    </label>
                    <div class="n360-salprog-history-total">
                        <span>Movimientos</span>
                        <strong data-salprog-history-total>0</strong>
                    </div>
                </div>
                <div class="n360-salprog-history-list" data-salprog-history-list>
                    <div class="n360-salprog-history-state">Cargando historial...</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="csb-btn csb-btn--soft" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<script>
window.N360_CSB = {
    canEdit: <?= $canEdit ? 'true' : 'false' ?>,
    driverEditStates: <?= json_encode(CSB_ESTADOS_EDICION_CONDUCTORES) ?>,
    canSwapDrivers: <?= ($canEdit && $driverSwapReady) ? 'true' : 'false' ?>,
    canApprove: <?= $canApprove ? 'true' : 'false' ?>,
    physicalRouteReady: <?= $hojaFisicaReady ? 'true' : 'false' ?>,
    physicalRouteCodeReady: <?= $hojaFisicaCodigoReady ? 'true' : 'false' ?>,
    officialApprovalReady: <?= $aprobacionReady ? 'true' : 'false' ?>,
    csrf: <?= json_encode($csrfToken) ?>,
    endpoint: 'consolidado_salidas_buses.php',
    fechaOperativa: <?= json_encode($fechaOperativa) ?>,
    fechaInicio: <?= json_encode($fechaInicio) ?>,
    fechaFin: <?= json_encode($fechaFin) ?>,
    conductores: <?= json_encode($conductoresActivos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
    report: {
        title: 'CONSOLIDADO DE SALIDAS DE BUSES',
        subtitle: 'Buses con programacion cerrada',
        docCode: 'FLOTA_CONS_SALIDAS',
        period: <?= json_encode($periodoOperativoLabel) ?>,
        revision: <?= json_encode($revisionLabel) ?>,
        buscar: <?= json_encode($buscar) ?>,
        generatedBy: <?= json_encode($_SESSION['nombre'] ?? $_SESSION['usuario'] ?? '') ?>,
        dni: <?= json_encode($_SESSION['DNI'] ?? 'No registrado') ?>,
        logoLeft: <?= json_encode(n360_asset('img/icon.png')) ?>,
        logoRight: <?= json_encode(n360_asset('img/norte360_black.png')) ?>,
        fileBase: <?= json_encode('consolidado_salidas_buses_' . str_replace('-', '', $fechaInicio) . ($fechaInicio !== $fechaFin ? '_' . str_replace('-', '', $fechaFin) : '')) ?>
    }
};
window.N360_SALPROG_HISTORY = {
    endpoint: 'consolidado_salidas_buses.php',
    csrf: <?= json_encode($csrfToken) ?>,
    fechaInicio: <?= json_encode($fechaInicio) ?>,
    fechaFin: <?= json_encode($fechaFin) ?>,
    ready: <?= $historyTableReady ? 'true' : 'false' ?>
};
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
<script src="<?= n360_asset('assets/js/formatos/plantillas/n360_pdf_a4.js?header=2') ?>"></script>
<script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/dialog_n360.js') ?>"></script>
<?php n360_contract_render($conn, $canEdit, $isAdmin); ?>
<script src="<?= htmlspecialchars(n360_asset_url('assets/js/flota_consolidado_salidas_n360.js') . '&csb=route-pdf-8&buses-xlsx=2&revision-filter=1&driver-states=1', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(n360_asset_url('assets/js/flota_salida_historial_n360.js') . '&hist=consolidado-2', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(n360_asset_url('assets/js/flota_evidencias_n360.js') . '&fe=readonly-4', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php n360_render_footer(); ?>
</body>
</html>
