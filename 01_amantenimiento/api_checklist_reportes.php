<?php
require_once __DIR__ . '/../layout/session_start_n360.php';

if (!isset($_SESSION['usuario'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'message' => 'No autorizado.']);
    exit();
}

define('ACCESS_GRANTED', true);
require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';
require_once __DIR__ . '/checklist_versiones.php';

mysqli_report(MYSQLI_REPORT_OFF);

function cr_json(bool $ok, array $data = [], string $message = '', int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $ok,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
}

function cr_is_admin(): bool {
    return ($_SESSION['web_rol'] ?? '') === 'Admin';
}

function cr_session_has_module(int $module): bool {
    $permisos = $_SESSION['permisos'] ?? [];
    if ($permisos === 'all') return true;
    return in_array($module, array_map('intval', (array)$permisos), true);
}

function cr_can_view_tipo(int $tipo): bool {
    if (cr_is_admin()) return true;
    if (!cr_session_has_module(5)) return false;

    $permisos = $_SESSION['permisos'] ?? [];
    $vistas = $permisos === 'all' ? ['c-limp', 'c-sab', 'c-lalu'] : (array)($_SESSION['vistas'] ?? []);
    $map = [
        1 => ['c-limp', 'c-lalu'],
        2 => ['c-sab'],
        3 => ['c-lalu'],
        4 => ['c-lalu'],
        5 => ['c-lalu'],
        6 => ['c-limp', 'c-lalu'],
    ];

    foreach (($map[$tipo] ?? []) as $vista) {
        if (in_array($vista, $vistas, true)) return true;
    }
    return false;
}

function cr_require_admin(): void {
    if (!cr_is_admin()) {
        cr_json(false, [], 'Esta consulta es solo para administradores.', 403);
    }
}

function cr_db_error(mysqli $conn): string {
    $msg = trim((string)$conn->error);
    return $msg !== '' ? $msg : 'Error de base de datos.';
}

function cr_column_exists(mysqli $conn, string $table, string $column): bool {
    $stmt = $conn->prepare("
        SELECT 1
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    if (!$stmt) return false;
    $stmt->bind_param('ss', $table, $column);
    if (!$stmt->execute()) {
        $stmt->close();
        return false;
    }
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $exists;
}

function cr_result_doc_expr(mysqli $conn, string $alias = 'r'): string {
    static $hasDoc = null;
    if ($hasDoc === null) {
        $hasDoc = cr_column_exists($conn, 'tb_resultados_checklist', 'clm_rescheck_doc');
    }
    return $hasDoc ? "{$alias}.clm_rescheck_doc" : "''";
}

function cr_fetch_all(mysqli_stmt $stmt): array {
    if (!$stmt->execute()) {
        $err = $stmt->error ?: 'No se pudo ejecutar la consulta.';
        $stmt->close();
        throw new RuntimeException($err);
    }
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function cr_fetch_one(mysqli_stmt $stmt): ?array {
    $rows = cr_fetch_all($stmt);
    return $rows[0] ?? null;
}

function cr_date_or_default(?string $date, string $default): string {
    $date = trim((string)$date);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : $default;
}

function cr_text($value): string {
    return trim((string)($value ?? ''));
}

function cr_item_value(array $row): string {
    $tipo = cr_text($row['clm_items_tipo'] ?? '');
    if (in_array($tipo, ['R', 'E', 'Q'], true)) return cr_text($row['clm_resultado_estado'] ?? '');
    if ($tipo === 'H') return cr_text($row['clm_resultado_dfecd'] ?? '');
    if ($tipo === 'T' || $tipo === 'O') return cr_text($row['clm_rescheck_conductor1'] ?? '');
    if ($tipo === 'N') return cr_text($row['clm_rescheck_porcentaje1'] ?? '');
    if ($tipo === 'F') return !empty($row['clm_rescheck_imagen']) ? 'Foto registrada' : '';
    if ($tipo === 'D') return cr_text($row['clm_rescheck_doc'] ?? '');
    return '';
}

function cr_item_answered(array $row): bool {
    return cr_item_value($row) !== '';
}

function cr_item_metric(array $row): array {
    $tipo = strtoupper(cr_text($row['clm_items_tipo'] ?? ''));
    $valor = cr_item_value($row);
    $valorUpper = strtoupper($valor);

    if (in_array($tipo, ['R', 'E', 'Q'], true)) {
        if ($valorUpper === 'C') return ['label' => 'Conforme', 'value' => $valor, 'status' => 'ok'];
        if ($valorUpper === 'NC') return ['label' => 'No conforme', 'value' => $valor, 'status' => 'bad'];
        if ($valorUpper === 'NA') return ['label' => 'No aplica', 'value' => $valor, 'status' => 'neutral'];
        if ($valorUpper === 'P') return ['label' => 'Presente', 'value' => $valor, 'status' => 'ok'];
        if ($valorUpper !== '') return ['label' => 'Registrado', 'value' => $valor, 'status' => 'ok'];
        return ['label' => 'Pendiente', 'value' => 'Sin respuesta', 'status' => 'warn'];
    }

    if ($tipo === 'N') {
        if ($valor === '') return ['label' => 'Pendiente', 'value' => 'Sin valor', 'status' => 'warn'];
        $numero = (float)$valor;
        return [
            'label' => $numero > 0.5 ? 'No apto' : 'Apto',
            'value' => $valor,
            'status' => $numero > 0.5 ? 'bad' : 'ok',
        ];
    }

    if ($tipo === 'H') {
        return $valor !== ''
            ? ['label' => 'Fecha registrada', 'value' => $valor, 'status' => 'ok']
            : ['label' => 'Pendiente', 'value' => 'Sin fecha', 'status' => 'warn'];
    }

    if ($tipo === 'F') {
        return $valor !== ''
            ? ['label' => 'Evidencia registrada', 'value' => $valor, 'status' => 'ok']
            : ['label' => 'Sin evidencia', 'value' => 'Sin foto', 'status' => 'warn'];
    }

    if ($valor !== '') {
        return ['label' => 'Registrado', 'value' => $valor, 'status' => 'ok'];
    }

    return ['label' => 'Pendiente', 'value' => 'Sin respuesta', 'status' => 'warn'];
}

function cr_quality_counter(): array {
    return [
        'total' => 0,
        'respondidos' => 0,
        'pendientes' => 0,
        'conformes' => 0,
        'no_conformes' => 0,
        'no_aplica' => 0,
        'otros' => 0,
    ];
}

function cr_quality_count_row(array &$counter, array $row): void {
    $counter['total']++;
    $value = cr_item_value($row);
    if ($value === '') {
        $counter['pendientes']++;
        return;
    }

    $counter['respondidos']++;
    $state = strtoupper(cr_text($row['clm_resultado_estado'] ?? ''));
    if ($state === 'C') $counter['conformes']++;
    elseif ($state === 'NC') $counter['no_conformes']++;
    elseif ($state === 'NA') $counter['no_aplica']++;
    else $counter['otros']++;
}

function cr_quality_finalize(array $counter): array {
    $total = (int)($counter['total'] ?? 0);
    $respondidos = (int)($counter['respondidos'] ?? 0);
    $conformes = (int)($counter['conformes'] ?? 0);
    $noConformes = (int)($counter['no_conformes'] ?? 0);
    $evaluables = $conformes + $noConformes;
    $completion = $total > 0 ? round(($respondidos / $total) * 100, 2) : 0.0;
    $compliance = $evaluables > 0 ? round(($conformes / $evaluables) * 100, 2) : null;
    $score = $compliance ?? $completion;

    $counter['evaluables'] = $evaluables;
    $counter['completitud'] = $completion;
    $counter['conformidad'] = $compliance;
    $counter['estado'] = $score > 70 ? 'ok' : ($score >= 50 ? 'warn' : 'bad');
    return $counter;
}

function cr_fetch_checklist_items_flat(mysqli $conn, int $checklistId, int $tipoId): array {
    $filter = n360_cv_item_filter($conn, $checklistId, $tipoId, 'i', 'c');
    $stmt = $conn->prepare("
        SELECT i.clm_item_id, i.clm_item_nombre, i.clm_items_tipo,
               r.clm_resultado_estado, r.clm_resultado_dfecd, r.clm_rescheck_conductor1,
               r.clm_rescheck_porcentaje1, r.clm_rescheck_imagen,
               " . cr_result_doc_expr($conn, 'r') . " AS clm_rescheck_doc
        FROM tb_items_checklist i
        INNER JOIN tb_categorias_checklist c
            ON c.clm_categoria_id = i.clm_item_id_categoria
        LEFT JOIN tb_resultados_checklist r
            ON r.clm_resultado_id_item = i.clm_item_id
           AND r.clm_resultado_id_checklist = ?
        WHERE {$filter['where']}
        ORDER BY i.clm_item_id ASC
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    n360_cv_bind_params($stmt, 'i' . $filter['types'], array_merge([$checklistId], $filter['params']));
    return cr_fetch_all($stmt);
}

function cr_completion_for_checklist(mysqli $conn, int $checklistId, int $tipoId): array {
    $rows = cr_fetch_checklist_items_flat($conn, $checklistId, $tipoId);

    $total = count($rows);
    $respondidos = 0;
    foreach ($rows as $row) {
        if (cr_item_answered($row)) $respondidos++;
    }
    $porcentaje = $total > 0 ? round(($respondidos / $total) * 100, 2) : 0;

    return [
        'total' => $total,
        'respondidos' => $respondidos,
        'porcentaje' => $porcentaje,
        'estado' => ($total > 0 && $respondidos >= $total) ? 'Completo' : 'Incompleto',
    ];
}

function cr_kpi_for_checklist(mysqli $conn, int $checklistId, int $tipoId, ?int $busId = null): array {
    $rows = cr_fetch_checklist_items_flat($conn, $checklistId, $tipoId);
    $totalItems = count($rows);
    $totalConforme = 0;

    foreach ($rows as $row) {
        if (strtoupper(cr_text($row['clm_resultado_estado'] ?? '')) === 'C') {
            $totalConforme++;
        }
    }

    if ($tipoId === 1 || $tipoId === 2 || $tipoId === 5 || $tipoId === 6) {
        $porcentaje = $totalItems > 0 ? round(($totalConforme / $totalItems) * 100, 2) : 0;
        $texto = $porcentaje > 70 ? 'EXCELENTE' : ($porcentaje >= 50 ? 'ACEPTABLE' : 'DEFICIENTE');
        return [
            'titulo' => $tipoId === 1 ? 'Estado de Limpieza de la Unidad' : ($tipoId === 5 ? 'Estado de Operación' : ($tipoId === 6 ? 'Estado de Limpieza Semanal de la Unidad' : 'Estado de Servicio a Bordo / Embarque')),
            'texto' => $texto,
            'valor' => number_format($porcentaje, 2) . '%',
            'porcentaje' => $porcentaje,
            'estado' => $porcentaje > 70 ? 'ok' : ($porcentaje >= 50 ? 'warn' : 'bad'),
            'detalle' => [
                ['label' => 'Items conformes', 'value' => $totalConforme],
                ['label' => 'Items evaluados', 'value' => $totalItems],
            ],
        ];
    }

    if ($tipoId === 3) {
        $detalle = [];
        foreach ($rows as $row) {
            if (strtoupper(cr_text($row['clm_items_tipo'] ?? '')) !== 'N') continue;
            $valor = cr_text($row['clm_rescheck_porcentaje1'] ?? '');
            if ($valor === '') continue;
            $numero = (float)$valor;
            $detalle[] = [
                'label' => cr_text($row['clm_item_nombre'] ?? 'Alcoholimetro'),
                'value' => $valor,
                'estado' => $numero > 0.5 ? 'NO APTO' : 'APTO',
                'status' => $numero > 0.5 ? 'bad' : 'ok',
            ];
        }
        $noAptos = count(array_filter($detalle, fn($item) => ($item['status'] ?? '') === 'bad'));
        return [
            'titulo' => 'Prueba Alcoholimetria',
            'texto' => $noAptos > 0 ? 'OBSERVADO' : 'APTO',
            'valor' => count($detalle) . ' resultado(s)',
            'porcentaje' => null,
            'estado' => $noAptos > 0 ? 'bad' : 'ok',
            'detalle' => $detalle,
        ];
    }

    if ($tipoId === 4) {
        $fumigacion = $busId ? cr_fetch_ultima_fumigacion($conn, $busId) : null;
        return [
            'titulo' => 'Ultima Fumigacion Realizada',
            'texto' => $fumigacion ? $fumigacion['vigencia'] : 'Sin registro',
            'valor' => $fumigacion ? $fumigacion['fecha_fumigacion'] : 'Sin registros validos',
            'porcentaje' => null,
            'estado' => ($fumigacion && $fumigacion['vigencia'] === 'Vigente') ? 'ok' : 'bad',
            'detalle' => $fumigacion ? [
                ['label' => 'Dias transcurridos', 'value' => $fumigacion['dias']],
                ['label' => 'Checklist', 'value' => $fumigacion['corr']],
            ] : [],
        ];
    }

    $completion = cr_completion_for_checklist($conn, $checklistId, $tipoId);
    return [
        'titulo' => 'Completitud del Checklist',
        'texto' => $completion['estado'],
        'valor' => $completion['respondidos'] . ' / ' . $completion['total'],
        'porcentaje' => $completion['porcentaje'],
        'estado' => $completion['estado'] === 'Completo' ? 'ok' : 'warn',
        'detalle' => [],
    ];
}

function cr_fetch_bus(mysqli $conn, int $busId): ?array {
    $stmt = $conn->prepare("
        SELECT clm_placas_id AS id_bus,
               IFNULL(clm_placas_BUS, '') AS bus,
               IFNULL(clm_placas_PLACA, '') AS placa,
               IFNULL(clm_placas_SERVICIO, '') AS servicio,
               IFNULL(clm_placas_ESTADO, '') AS estado
        FROM tb_placas
        WHERE clm_placas_id = ?
        LIMIT 1
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('i', $busId);
    return cr_fetch_one($stmt);
}

function cr_search_buses(mysqli $conn, string $q): array {
    $like = '%' . $q . '%';
    $stmt = $conn->prepare("
        SELECT clm_placas_id AS id_bus,
               IFNULL(clm_placas_BUS, '') AS bus,
               IFNULL(clm_placas_PLACA, '') AS placa,
               IFNULL(clm_placas_SERVICIO, '') AS servicio
        FROM tb_placas
        WHERE UPPER(TRIM(IFNULL(clm_placas_ESTADO, 'ACTIVO'))) = 'ACTIVO'
          AND (clm_placas_BUS LIKE ? OR clm_placas_PLACA LIKE ?)
        ORDER BY clm_placas_BUS ASC, clm_placas_PLACA ASC
        LIMIT 30
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('ss', $like, $like);
    return cr_fetch_all($stmt);
}

function cr_fetch_active_buses(mysqli $conn): array {
    $result = $conn->query("
        SELECT clm_placas_id AS id_bus,
               IFNULL(clm_placas_BUS, '') AS bus,
               IFNULL(clm_placas_PLACA, '') AS placa,
               IFNULL(clm_placas_SERVICIO, '') AS servicio
        FROM tb_placas
        WHERE UPPER(TRIM(IFNULL(clm_placas_ESTADO, 'ACTIVO'))) = 'ACTIVO'
        ORDER BY clm_placas_BUS ASC, clm_placas_PLACA ASC
    ");
    if (!$result) throw new RuntimeException(cr_db_error($conn));
    return $result->fetch_all(MYSQLI_ASSOC);
}

function cr_parse_bus_ids($value): array {
    $parts = is_array($value) ? $value : explode(',', (string)$value);
    return array_values(array_unique(array_filter(
        array_map('intval', $parts),
        fn($id) => $id > 0
    )));
}

function cr_checklist_base_query(): string {
    return "
        SELECT c.clm_checklist_id, c.clm_checklist_corr, c.clm_checklist_idtipo,
               c.clm_checklist_id_bus, c.clm_checklist_fecha, c.clm_checklist_hora,
               c.clm_checklist_estado, c.clm_checklist_responsable,
               c.clm_checklist_observaciones, c.clm_checklist_idpersonaregistra,
               IFNULL(t.clm_checktip_nombre, CONCAT('Tipo ', c.clm_checklist_idtipo)) AS tipo_nombre,
               IFNULL(p.clm_placas_BUS, '') AS bus,
               IFNULL(p.clm_placas_PLACA, '') AS placa,
               IFNULL(p.clm_placas_SERVICIO, '') AS servicio,
               COALESCE(NULLIF(u.nombre, ''), u.usuario, c.clm_checklist_idpersonaregistra) AS usuario_registro
        FROM tb_checklist_limpieza c
        LEFT JOIN tb_checklist_tipos t ON t.clm_checktip_id = c.clm_checklist_idtipo
        LEFT JOIN tb_placas p ON p.clm_placas_id = c.clm_checklist_id_bus
        LEFT JOIN tb_usuarios u ON u.id_usuario = c.clm_checklist_idpersonaregistra
    ";
}

function cr_summary_from_row(mysqli $conn, array $row): array {
    $checklistId = (int)$row['clm_checklist_id'];
    $tipoId = (int)$row['clm_checklist_idtipo'];
    $versionId = n360_cv_checklist_version_id($conn, $checklistId, $tipoId, cr_text($row['clm_checklist_fecha'] ?? ''));
    $completion = cr_completion_for_checklist($conn, $checklistId, $tipoId);
    $kpi = cr_kpi_for_checklist($conn, $checklistId, $tipoId, (int)$row['clm_checklist_id_bus']);

    return [
        'id' => $checklistId,
        'corr' => cr_text($row['clm_checklist_corr']),
        'tipo_id' => $tipoId,
        'tipo' => cr_text($row['tipo_nombre']),
        'version_id' => $versionId,
        'version' => n360_cv_version_label($conn, $versionId),
        'fecha' => cr_text($row['clm_checklist_fecha']),
        'hora' => cr_text($row['clm_checklist_hora']),
        'estado' => cr_text($row['clm_checklist_estado']),
        'responsable' => cr_text($row['clm_checklist_responsable']),
        'observaciones' => cr_text($row['clm_checklist_observaciones']),
        'usuario_registro' => cr_text($row['usuario_registro']),
        'bus' => cr_text($row['bus']),
        'placa' => cr_text($row['placa']),
        'servicio' => cr_text($row['servicio']),
        'id_bus' => (int)$row['clm_checklist_id_bus'],
        'completion' => $completion,
        'kpi' => $kpi,
    ];
}

function cr_fetch_checklist_detail(mysqli $conn, int $checklistId): array {
    $stmt = $conn->prepare(cr_checklist_base_query() . " WHERE c.clm_checklist_id = ? LIMIT 1");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('i', $checklistId);
    $row = cr_fetch_one($stmt);
    if (!$row) {
        cr_json(false, [], 'Checklist no encontrado.', 404);
    }
    if (!cr_can_view_tipo((int)$row['clm_checklist_idtipo'])) {
        cr_json(false, [], 'No tienes permiso para este tipo de checklist.', 403);
    }

    $tipoId = (int)$row['clm_checklist_idtipo'];
    $filter = n360_cv_item_filter($conn, $checklistId, $tipoId, 'i', 'cat', cr_text($row['clm_checklist_fecha'] ?? ''));
    $stmtItems = $conn->prepare("
        SELECT cat.clm_categoria_id, cat.clm_categoria_nombre,
               i.clm_item_id, i.clm_item_nombre, i.clm_items_tipo,
               r.clm_resultado_estado, r.clm_resultado_dfecd, r.clm_rescheck_conductor1,
               r.clm_rescheck_porcentaje1, r.clm_rescheck_imagen,
               " . cr_result_doc_expr($conn, 'r') . " AS clm_rescheck_doc,
               r.clm_resultados_obs, r.clm_resultado_fecharegistro,
               COALESCE(NULLIF(ureg.nombre, ''), ureg.usuario, r.clm_resultados_id_user) AS usuario_respuesta
        FROM tb_items_checklist i
        INNER JOIN tb_categorias_checklist cat
            ON cat.clm_categoria_id = i.clm_item_id_categoria
        LEFT JOIN tb_resultados_checklist r
            ON r.clm_resultado_id_item = i.clm_item_id
           AND r.clm_resultado_id_checklist = ?
        LEFT JOIN tb_usuarios ureg
            ON ureg.id_usuario = r.clm_resultados_id_user
        WHERE {$filter['where']}
        ORDER BY cat.clm_categoria_id ASC, i.clm_item_id ASC
    ");
    if (!$stmtItems) throw new RuntimeException(cr_db_error($conn));
    n360_cv_bind_params($stmtItems, 'i' . $filter['types'], array_merge([$checklistId], $filter['params']));
    $itemRows = cr_fetch_all($stmtItems);

    $categories = [];
    $quality = cr_quality_counter();
    foreach ($itemRows as $item) {
        $catId = (int)$item['clm_categoria_id'];
        if (!isset($categories[$catId])) {
            $categories[$catId] = [
                'id' => $catId,
                'nombre' => cr_text($item['clm_categoria_nombre']),
                'metricas' => cr_quality_counter(),
                'items' => [],
            ];
        }
        $valor = cr_item_value($item);
        $answered = $valor !== '';
        cr_quality_count_row($quality, $item);
        cr_quality_count_row($categories[$catId]['metricas'], $item);
        $categories[$catId]['items'][] = [
            'id' => (int)$item['clm_item_id'],
            'item' => cr_text($item['clm_item_nombre']),
            'tipo' => cr_text($item['clm_items_tipo']),
            'valor' => $valor,
            'kpi' => cr_item_metric($item),
            'observacion' => cr_text($item['clm_resultados_obs']),
            'usuario' => cr_text($item['usuario_respuesta']),
            'fecha_registro' => cr_text($item['clm_resultado_fecharegistro']),
            'respondido' => $answered,
        ];
    }

    foreach ($categories as &$category) {
        $category['metricas'] = cr_quality_finalize($category['metricas']);
    }
    unset($category);

    $quality = cr_quality_finalize($quality);

    $summary = cr_summary_from_row($conn, $row);
    $summary['completion'] = [
        'total' => $quality['total'],
        'respondidos' => $quality['respondidos'],
        'porcentaje' => $quality['completitud'],
        'estado' => ($quality['total'] > 0 && $quality['respondidos'] >= $quality['total']) ? 'Completo' : 'Incompleto',
    ];
    $summary['calidad'] = $quality;

    return [
        'checklist' => $summary,
        'categorias' => array_values($categories),
    ];
}

function cr_fetch_period_item_rows(
    mysqli $conn,
    array $checklistIds,
    int $tipoId,
    ?int $versionId
): array {
    $checklistIds = array_values(array_unique(array_filter(array_map('intval', $checklistIds), fn($id) => $id > 0)));
    if (!$checklistIds) return [];

    $placeholders = implode(',', array_fill(0, count($checklistIds), '?'));
    $useVersion = $versionId !== null && $versionId > 0 && n360_cv_version_has_items($conn, $versionId);
    $itemWhere = $useVersion
        ? 'i.clm_item_idversion = ?'
        : "i.clm_item_estado = 'activo' AND i.clm_item_idtipocheck = ? AND cat.clm_categorias_estado = 'activo'";

    $stmt = $conn->prepare("
        SELECT c.clm_checklist_id, c.clm_checklist_id_bus,
               i.clm_item_id, i.clm_item_nombre, i.clm_items_tipo,
               cat.clm_categoria_id, cat.clm_categoria_nombre,
               r.clm_resultado_estado, r.clm_resultado_dfecd, r.clm_rescheck_conductor1,
               r.clm_rescheck_porcentaje1, r.clm_rescheck_imagen,
               " . cr_result_doc_expr($conn, 'r') . " AS clm_rescheck_doc
        FROM tb_checklist_limpieza c
        INNER JOIN tb_items_checklist i ON 1 = 1
        INNER JOIN tb_categorias_checklist cat
            ON cat.clm_categoria_id = i.clm_item_id_categoria
        LEFT JOIN tb_resultados_checklist r
            ON r.clm_resultado_id_checklist = c.clm_checklist_id
           AND r.clm_resultado_id_item = i.clm_item_id
        WHERE c.clm_checklist_id IN ({$placeholders})
          AND {$itemWhere}
        ORDER BY cat.clm_categoria_id ASC, i.clm_item_id ASC, c.clm_checklist_id ASC
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));

    $params = array_merge($checklistIds, [$useVersion ? $versionId : $tipoId]);
    n360_cv_bind_params($stmt, str_repeat('i', count($params)), $params);
    return cr_fetch_all($stmt);
}

function cr_fetch_unit_period_analysis(
    mysqli $conn,
    int $busId,
    string $desde,
    string $hasta,
    int $tipoId,
    int $requestedVersionId = 0
): array {
    if (!cr_can_view_tipo($tipoId)) {
        cr_json(false, [], 'No tienes permiso para este tipo de checklist.', 403);
    }

    $stmt = $conn->prepare(cr_checklist_base_query() . "
        WHERE c.clm_checklist_id_bus = ?
          AND c.clm_checklist_fecha BETWEEN ? AND ?
          AND c.clm_checklist_idtipo = ?
        ORDER BY c.clm_checklist_fecha DESC, c.clm_checklist_hora DESC, c.clm_checklist_id DESC
        LIMIT 400
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('issi', $busId, $desde, $hasta, $tipoId);
    $checklists = cr_fetch_all($stmt);

    $groups = [];
    $tipoNombre = '';
    foreach ($checklists as $checklist) {
        $tipoNombre = $tipoNombre ?: cr_text($checklist['tipo_nombre'] ?? '');
        $checklistId = (int)$checklist['clm_checklist_id'];
        $versionId = n360_cv_checklist_version_id(
            $conn,
            $checklistId,
            $tipoId,
            cr_text($checklist['clm_checklist_fecha'] ?? '')
        );
        $normalizedVersionId = $versionId && $versionId > 0 ? $versionId : 0;
        if ($requestedVersionId > 0 && $normalizedVersionId !== $requestedVersionId) continue;

        if (!isset($groups[$normalizedVersionId])) {
            $groups[$normalizedVersionId] = [
                'id' => $normalizedVersionId,
                'nombre' => $normalizedVersionId > 0
                    ? n360_cv_version_label($conn, $normalizedVersionId)
                    : 'Estructura heredada',
                'checklists' => [],
            ];
        }
        $groups[$normalizedVersionId]['checklists'][] = $checklistId;
    }

    $overall = cr_quality_counter();
    $zones = [];
    $versions = [];
    $selectedChecklistCount = 0;

    foreach ($groups as $versionKey => $group) {
        $checklistIds = $group['checklists'];
        $selectedChecklistCount += count($checklistIds);
        $versions[] = [
            'id' => (int)$group['id'],
            'nombre' => $group['nombre'],
            'checklists' => count($checklistIds),
        ];

        $itemRows = cr_fetch_period_item_rows(
            $conn,
            $checklistIds,
            $tipoId,
            (int)$versionKey > 0 ? (int)$versionKey : null
        );
        foreach ($itemRows as $item) {
            $catId = (int)$item['clm_categoria_id'];
            $zoneKey = (int)$group['id'] . ':' . $catId;
            if (!isset($zones[$zoneKey])) {
                $zones[$zoneKey] = [
                    'id' => $catId,
                    'nombre' => cr_text($item['clm_categoria_nombre']),
                    'version_id' => (int)$group['id'],
                    'version' => $group['nombre'],
                    'checklists' => count($checklistIds),
                    'metricas' => cr_quality_counter(),
                    'items' => [],
                ];
            }

            $itemId = (int)$item['clm_item_id'];
            if (!isset($zones[$zoneKey]['items'][$itemId])) {
                $zones[$zoneKey]['items'][$itemId] = [
                    'id' => $itemId,
                    'nombre' => cr_text($item['clm_item_nombre']),
                    'tipo' => cr_text($item['clm_items_tipo']),
                    'metricas' => cr_quality_counter(),
                ];
            }

            cr_quality_count_row($overall, $item);
            cr_quality_count_row($zones[$zoneKey]['metricas'], $item);
            cr_quality_count_row($zones[$zoneKey]['items'][$itemId]['metricas'], $item);
        }
    }

    foreach ($zones as &$zone) {
        $zone['metricas'] = cr_quality_finalize($zone['metricas']);
        foreach ($zone['items'] as &$item) {
            $item['metricas'] = cr_quality_finalize($item['metricas']);
        }
        unset($item);
        $zone['items'] = array_values($zone['items']);
        $zone['items_catalogo'] = count($zone['items']);
    }
    unset($zone);

    usort($versions, fn($a, $b) => $b['id'] <=> $a['id']);
    uasort($zones, function ($a, $b) {
        $versionCompare = $b['version_id'] <=> $a['version_id'];
        return $versionCompare !== 0 ? $versionCompare : ($a['id'] <=> $b['id']);
    });

    return [
        'filtros' => [
            'id_bus' => $busId,
            'desde' => $desde,
            'hasta' => $hasta,
            'tipo_id' => $tipoId,
            'version_id' => $requestedVersionId,
        ],
        'tipo' => ['id' => $tipoId, 'nombre' => $tipoNombre ?: ('Tipo ' . $tipoId)],
        'checklists' => $selectedChecklistCount,
        'versiones' => $versions,
        'metricas' => cr_quality_finalize($overall),
        'zonas' => array_values($zones),
    ];
}

function cr_fetch_units_period_analysis(
    mysqli $conn,
    array $requestedBusIds,
    bool $allActive,
    string $desde,
    string $hasta,
    int $requestedTypeId = 0,
    int $requestedVersionId = 0,
    string $requestedService = ''
): array {
    $activeBuses = cr_fetch_active_buses($conn);
    $activeMap = [];
    foreach ($activeBuses as $bus) {
        $activeMap[(int)$bus['id_bus']] = $bus;
    }

    $busIds = $allActive
        ? array_keys($activeMap)
        : array_values(array_filter($requestedBusIds, fn($id) => isset($activeMap[(int)$id])));
    $requestedService = trim($requestedService);
    if ($requestedService !== '') {
        $busIds = array_values(array_filter($busIds, function ($id) use ($activeMap, $requestedService) {
            return strcasecmp(trim((string)($activeMap[(int)$id]['servicio'] ?? '')), $requestedService) === 0;
        }));
    }
    $busIds = array_slice(array_values(array_unique(array_map('intval', $busIds))), 0, 250);
    if (!$busIds) {
        throw new RuntimeException($requestedService !== ''
            ? 'No hay unidades activas del servicio seleccionado dentro del alcance.'
            : 'Selecciona al menos una unidad activa.');
    }

    $unitStats = [];
    foreach ($busIds as $busId) {
        $unitStats[$busId] = [
            'checklists' => 0,
            'metricas' => cr_quality_counter(),
        ];
    }

    $placeholders = implode(',', array_fill(0, count($busIds), '?'));
    $stmt = $conn->prepare(cr_checklist_base_query() . "
        WHERE c.clm_checklist_id_bus IN ({$placeholders})
          AND c.clm_checklist_fecha BETWEEN ? AND ?
        ORDER BY c.clm_checklist_fecha DESC, c.clm_checklist_hora DESC, c.clm_checklist_id DESC
        LIMIT 2500
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    n360_cv_bind_params(
        $stmt,
        str_repeat('i', count($busIds)) . 'ss',
        array_merge($busIds, [$desde, $hasta])
    );
    $allRows = cr_fetch_all($stmt);

    $types = [];
    foreach ($allRows as $row) {
        $typeId = (int)($row['clm_checklist_idtipo'] ?? 0);
        if ($typeId <= 0 || !cr_can_view_tipo($typeId)) continue;
        $types[$typeId] = cr_text($row['tipo_nombre'] ?? '') ?: ('Tipo ' . $typeId);
    }
    uasort($types, fn($a, $b) => strcasecmp($a, $b));

    $typeId = isset($types[$requestedTypeId])
        ? $requestedTypeId
        : (isset($types[1]) ? 1 : (int)(array_key_first($types) ?? 0));
    $typeName = $typeId > 0 ? ($types[$typeId] ?? ('Tipo ' . $typeId)) : 'Sin checklist';

    $typedRows = array_values(array_filter(
        $allRows,
        fn($row) => (int)($row['clm_checklist_idtipo'] ?? 0) === $typeId
    ));

    $versionLabels = [];
    $preparedRows = [];
    foreach ($typedRows as $row) {
        $checklistId = (int)$row['clm_checklist_id'];
        $versionId = n360_cv_checklist_version_id(
            $conn,
            $checklistId,
            $typeId,
            cr_text($row['clm_checklist_fecha'] ?? '')
        );
        $versionId = $versionId && $versionId > 0 ? (int)$versionId : 0;
        if (!array_key_exists($versionId, $versionLabels)) {
            $versionLabels[$versionId] = $versionId > 0
                ? n360_cv_version_label($conn, $versionId)
                : 'Estructura heredada';
        }
        $row['_version_id'] = $versionId;
        $row['_version_name'] = $versionLabels[$versionId];
        $preparedRows[] = $row;
    }

    $groups = [];
    $executions = [];
    foreach ($preparedRows as $row) {
        $versionId = (int)$row['_version_id'];
        if ($requestedVersionId > 0 && $versionId !== $requestedVersionId) continue;

        if (!isset($groups[$versionId])) {
            $groups[$versionId] = [
                'id' => $versionId,
                'nombre' => $row['_version_name'],
                'checklists' => [],
            ];
        }
        $checklistId = (int)$row['clm_checklist_id'];
        $busId = (int)$row['clm_checklist_id_bus'];
        $groups[$versionId]['checklists'][] = $checklistId;
        if (isset($unitStats[$busId])) $unitStats[$busId]['checklists']++;

        $executions[] = [
            'id' => $checklistId,
            'corr' => cr_text($row['clm_checklist_corr'] ?? ''),
            'tipo_id' => $typeId,
            'tipo' => $typeName,
            'version_id' => $versionId,
            'version' => $row['_version_name'],
            'fecha' => cr_text($row['clm_checklist_fecha'] ?? ''),
            'hora' => cr_text($row['clm_checklist_hora'] ?? ''),
            'estado' => cr_text($row['clm_checklist_estado'] ?? ''),
            'responsable' => cr_text($row['clm_checklist_responsable'] ?? ''),
            'id_bus' => $busId,
            'bus' => cr_text($row['bus'] ?? ''),
            'placa' => cr_text($row['placa'] ?? ''),
            'servicio' => cr_text($row['servicio'] ?? ''),
        ];
    }

    $overall = cr_quality_counter();
    $zones = [];
    foreach ($groups as $versionId => $group) {
        $itemRows = cr_fetch_period_item_rows(
            $conn,
            $group['checklists'],
            $typeId,
            $versionId > 0 ? $versionId : null
        );
        foreach ($itemRows as $item) {
            $busId = (int)($item['clm_checklist_id_bus'] ?? 0);
            $categoryId = (int)$item['clm_categoria_id'];
            $zoneKey = $versionId . ':' . $categoryId;
            if (!isset($zones[$zoneKey])) {
                $zones[$zoneKey] = [
                    'id' => $categoryId,
                    'nombre' => cr_text($item['clm_categoria_nombre']),
                    'version_id' => $versionId,
                    'version' => $group['nombre'],
                    'checklists' => count($group['checklists']),
                    'metricas' => cr_quality_counter(),
                    'items' => [],
                ];
            }

            $itemId = (int)$item['clm_item_id'];
            if (!isset($zones[$zoneKey]['items'][$itemId])) {
                $zones[$zoneKey]['items'][$itemId] = [
                    'id' => $itemId,
                    'nombre' => cr_text($item['clm_item_nombre']),
                    'tipo' => cr_text($item['clm_items_tipo']),
                    'metricas' => cr_quality_counter(),
                ];
            }

            cr_quality_count_row($overall, $item);
            cr_quality_count_row($zones[$zoneKey]['metricas'], $item);
            cr_quality_count_row($zones[$zoneKey]['items'][$itemId]['metricas'], $item);
            if (isset($unitStats[$busId])) cr_quality_count_row($unitStats[$busId]['metricas'], $item);
        }
    }

    foreach ($zones as &$zone) {
        $zone['metricas'] = cr_quality_finalize($zone['metricas']);
        foreach ($zone['items'] as &$item) {
            $item['metricas'] = cr_quality_finalize($item['metricas']);
        }
        unset($item);
        $zone['items'] = array_values($zone['items']);
        $zone['items_catalogo'] = count($zone['items']);
    }
    unset($zone);
    uasort($zones, function ($a, $b) {
        $versionCompare = $b['version_id'] <=> $a['version_id'];
        return $versionCompare !== 0 ? $versionCompare : ($a['id'] <=> $b['id']);
    });

    $units = [];
    $unitsWithData = 0;
    foreach ($busIds as $busId) {
        $stats = $unitStats[$busId];
        if ($stats['checklists'] > 0) $unitsWithData++;
        $units[] = array_merge($activeMap[$busId], [
            'checklists' => $stats['checklists'],
            'metricas' => cr_quality_finalize($stats['metricas']),
        ]);
    }

    $versions = [];
    foreach ($versionLabels as $versionId => $label) {
        $versions[] = ['id' => (int)$versionId, 'nombre' => $label];
    }
    usort($versions, fn($a, $b) => $b['id'] <=> $a['id']);

    $typeRows = [];
    foreach ($types as $availableTypeId => $label) {
        $typeRows[] = ['id' => (int)$availableTypeId, 'nombre' => $label];
    }

    return [
        'filtros' => [
            'desde' => $desde,
            'hasta' => $hasta,
            'tipo_id' => $typeId,
            'version_id' => $requestedVersionId,
            'todas_activas' => $allActive,
            'servicio' => $requestedService,
        ],
        'alcance' => [
            'unidades_seleccionadas' => count($busIds),
            'unidades_con_datos' => $unitsWithData,
            'unidades_sin_datos' => count($busIds) - $unitsWithData,
            'limite_alcanzado' => count($allRows) >= 2500,
        ],
        'tipo' => ['id' => $typeId, 'nombre' => $typeName],
        'tipos' => $typeRows,
        'checklists' => count($executions),
        'versiones' => $versions,
        'metricas' => cr_quality_finalize($overall),
        'zonas' => array_values($zones),
        'unidades' => $units,
        'ejecuciones' => $executions,
    ];
}

function cr_sede_map(mysqli $conn): array {
    $map = [];
    $res = $conn->query("SELECT clm_sedes_id, COALESCE(NULLIF(clm_sedes_abr, ''), clm_sedes_name, CONCAT('Sede ', clm_sedes_id)) AS nombre FROM tb_sedes");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $map[(int)$row['clm_sedes_id']] = cr_text($row['nombre']);
        }
    }
    return $map;
}

function cr_route_names(?string $ruta, array $sedeMap): string {
    $ruta = trim((string)$ruta);
    if ($ruta === '') return '';
    $names = [];
    foreach (explode(',', $ruta) as $idRaw) {
        $id = (int)trim($idRaw);
        if ($id > 0) $names[] = $sedeMap[$id] ?? ('Sede ' . $id);
    }
    return implode(' -> ', $names);
}

function cr_fetch_conductores_by_bus(mysqli $conn, int $busId): array {
    $stmt = $conn->prepare("
        SELECT pc.clm_progconductores_progid AS progid,
               pc.clm_progconductores_idconductor AS id_conductor,
               COALESCE(pc.clm_progconductores_datetimeupdated, pc.clm_progconductores_fechacreated) AS fecha_programacion_raw,
               DATE_FORMAT(COALESCE(pc.clm_progconductores_datetimeupdated, pc.clm_progconductores_fechacreated), '%d/%m/%Y %H:%i') AS fecha_programacion,
               DATE_FORMAT(COALESCE(pc.clm_progconductores_datetimeupdated, pc.clm_progconductores_fechacreated), '%d/%m/%Y %H:%i') AS fecha_asignacion,
               IFNULL(t.clm_tra_nombres, '') AS conductor,
               IFNULL(t.clm_tra_dni, '') AS dni,
               IFNULL(t.clm_tra_nlicenciaconducir, '') AS licencia,
               IFNULL(t.clm_tra_celular, '') AS celular
        FROM tb_progconductores pc
        LEFT JOIN tb_trabajador t ON t.clm_tra_id = pc.clm_progconductores_idconductor
        WHERE pc.clm_progconductores_estado = 1
          AND pc.clm_progconductores_tipoprog = 1
          AND pc.clm_progconductores_idplaca = ?
        ORDER BY pc.clm_progconductores_progid ASC
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('i', $busId);
    return cr_fetch_all($stmt);
}

function cr_fetch_rutas_by_bus(mysqli $conn, int $busId): array {
    $sedeMap = cr_sede_map($conn);
    $stmt = $conn->prepare("
        SELECT pb.clm_progbuses_progid AS progid,
               pb.clm_progbuses_idoficina_origen AS id_origen,
               pb.clm_progbuses_idoficina_destino AS id_destino,
               pb.clm_progbuses_ruta AS ruta_ids,
               pb.clm_progbuses_horasalida AS hora,
               COALESCE(pb.clm_progbuses_datetimeupdated, pb.clm_progbuses_fechacreated) AS fecha_programacion_raw,
               DATE_FORMAT(COALESCE(pb.clm_progbuses_datetimeupdated, pb.clm_progbuses_fechacreated), '%d/%m/%Y %H:%i') AS fecha_programacion,
               DATE_FORMAT(
                   CASE
                       WHEN TIME(pb.clm_progbuses_horasalida) BETWEEN '00:00:00' AND '04:59:59'
                           THEN DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                       ELSE CURDATE()
                   END,
                   '%d/%m/%Y'
               ) AS fecha_operativa,
               DATE_FORMAT(pb.clm_progbuses_datetimeupdated, '%d/%m/%Y %H:%i') AS fecha_actualizacion,
               IFNULL(o1.clm_sedes_abr, '') AS origen,
               IFNULL(o2.clm_sedes_abr, '') AS destino
        FROM tb_progbuses pb
        LEFT JOIN tb_sedes o1 ON o1.clm_sedes_id = pb.clm_progbuses_idoficina_origen
        LEFT JOIN tb_sedes o2 ON o2.clm_sedes_id = pb.clm_progbuses_idoficina_destino
        WHERE pb.clm_progbuses_estado = 1
          AND pb.clm_progbuses_idplaca = ?
        ORDER BY pb.clm_progbuses_horasalida ASC, pb.clm_progbuses_progid ASC
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('i', $busId);
    $rows = cr_fetch_all($stmt);
    foreach ($rows as &$row) {
        $row['ruta_texto'] = cr_route_names($row['ruta_ids'] ?? '', $sedeMap);
    }
    unset($row);
    return $rows;
}

function cr_fetch_ultima_fumigacion(mysqli $conn, int $busId): ?array {
    $stmt = $conn->prepare("
        SELECT c.clm_checklist_id, c.clm_checklist_corr, c.clm_checklist_fecha, c.clm_checklist_hora,
               c.clm_checklist_estado, r.clm_resultado_dfecd
        FROM tb_checklist_limpieza c
        LEFT JOIN tb_resultados_checklist r
            ON r.clm_resultado_id_checklist = c.clm_checklist_id
        LEFT JOIN tb_items_checklist i
            ON i.clm_item_id = r.clm_resultado_id_item
           AND i.clm_items_tipo = 'H'
        WHERE c.clm_checklist_idtipo = 4
          AND c.clm_checklist_id_bus = ?
        ORDER BY COALESCE(r.clm_resultado_dfecd, CONCAT(c.clm_checklist_fecha, ' ', c.clm_checklist_hora)) DESC,
                 c.clm_checklist_fecha DESC, c.clm_checklist_hora DESC
        LIMIT 1
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('i', $busId);
    $row = cr_fetch_one($stmt);
    if (!$row) return null;

    $fechaBase = cr_text($row['clm_resultado_dfecd']) ?: trim(cr_text($row['clm_checklist_fecha']) . ' ' . cr_text($row['clm_checklist_hora']));
    $dias = null;
    $estadoVigencia = 'Sin fecha valida';
    try {
        $dt = new DateTime($fechaBase);
        $hoy = new DateTime('today');
        $dias = $dt->diff($hoy)->days;
        $estadoVigencia = $dias <= 15 ? 'Vigente' : 'Vencida';
    } catch (Throwable $e) {
    }

    return [
        'id' => (int)$row['clm_checklist_id'],
        'corr' => cr_text($row['clm_checklist_corr']),
        'fecha' => cr_text($row['clm_checklist_fecha']),
        'hora' => cr_text($row['clm_checklist_hora']),
        'fecha_fumigacion' => $fechaBase,
        'dias' => $dias,
        'vigencia' => $estadoVigencia,
        'estado' => cr_text($row['clm_checklist_estado']),
    ];
}

function cr_fetch_unit_report(mysqli $conn, int $busId, string $desde, string $hasta): array {
    $bus = cr_fetch_bus($conn, $busId);
    if (!$bus) cr_json(false, [], 'Unidad no encontrada.', 404);

    $stmt = $conn->prepare(cr_checklist_base_query() . "
        WHERE c.clm_checklist_id_bus = ?
          AND c.clm_checklist_fecha BETWEEN ? AND ?
        ORDER BY c.clm_checklist_fecha DESC, c.clm_checklist_hora DESC, c.clm_checklist_id DESC
        LIMIT 400
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('iss', $busId, $desde, $hasta);
    $rows = cr_fetch_all($stmt);

    $checklists = [];
    $ultimos = [];
    foreach ($rows as $row) {
        $summary = cr_summary_from_row($conn, $row);
        $checklists[] = $summary;
        $tipoId = (int)$summary['tipo_id'];
        if (!isset($ultimos[$tipoId])) $ultimos[$tipoId] = $summary;
    }

    $tipos = [];
    $resTipos = $conn->query("SELECT clm_checktip_id, clm_checktip_nombre FROM tb_checklist_tipos ORDER BY clm_checktip_id ASC");
    if ($resTipos) {
        while ($tipo = $resTipos->fetch_assoc()) {
            $id = (int)$tipo['clm_checktip_id'];
            if ($id >= 1 && $id <= 4) {
                $tipos[] = [
                    'tipo_id' => $id,
                    'tipo' => cr_text($tipo['clm_checktip_nombre']),
                    'ultimo' => $ultimos[$id] ?? null,
                ];
            }
        }
    }

    $completos = 0;
    foreach ($checklists as $chk) {
        if (($chk['completion']['estado'] ?? '') === 'Completo') $completos++;
    }

    return [
        'bus' => $bus,
        'filtros' => ['desde' => $desde, 'hasta' => $hasta],
        'resumen' => [
            'checklists' => count($checklists),
            'completos' => $completos,
            'incompletos' => max(count($checklists) - $completos, 0),
        ],
        'ultimos_por_tipo' => $tipos,
        'ultima_fumigacion' => cr_fetch_ultima_fumigacion($conn, $busId),
        'conductores' => cr_fetch_conductores_by_bus($conn, $busId),
        'rutas' => cr_fetch_rutas_by_bus($conn, $busId),
        'checklists' => $checklists,
    ];
}

function cr_fetch_fleet_report(mysqli $conn, string $desde, string $hasta): array {
    $stmt = $conn->prepare(cr_checklist_base_query() . "
        WHERE c.clm_checklist_fecha BETWEEN ? AND ?
        ORDER BY p.clm_placas_BUS ASC, c.clm_checklist_fecha DESC, c.clm_checklist_hora DESC
        LIMIT 1500
    ");
    if (!$stmt) throw new RuntimeException(cr_db_error($conn));
    $stmt->bind_param('ss', $desde, $hasta);
    $rows = cr_fetch_all($stmt);

    $checklists = [];
    $unidades = [];
    foreach ($rows as $row) {
        if (!cr_can_view_tipo((int)$row['clm_checklist_idtipo'])) {
            continue;
        }
        $summary = cr_summary_from_row($conn, $row);
        $checklists[] = $summary;
        $busId = (int)$summary['id_bus'];
        if (!isset($unidades[$busId])) {
            $unidades[$busId] = [
                'id_bus' => $busId,
                'bus' => $summary['bus'],
                'placa' => $summary['placa'],
                'servicio' => $summary['servicio'],
                'total' => 0,
                'completos' => 0,
                'incompletos' => 0,
                'por_tipo' => [],
                'kpis' => [],
            ];
        }
        $unidades[$busId]['total']++;
        if (($summary['completion']['estado'] ?? '') === 'Completo') {
            $unidades[$busId]['completos']++;
        } else {
            $unidades[$busId]['incompletos']++;
        }
        $tipoId = (int)$summary['tipo_id'];
        if (!isset($unidades[$busId]['por_tipo'][$tipoId])) {
            $unidades[$busId]['por_tipo'][$tipoId] = $summary;
        }
        $unidades[$busId]['kpis'][] = $summary['kpi'];
    }

    return [
        'filtros' => ['desde' => $desde, 'hasta' => $hasta],
        'resumen' => [
            'unidades' => count($unidades),
            'checklists' => count($checklists),
            'completos' => count(array_filter($checklists, fn($r) => ($r['completion']['estado'] ?? '') === 'Completo')),
            'incompletos' => count(array_filter($checklists, fn($r) => ($r['completion']['estado'] ?? '') !== 'Completo')),
        ],
        'unidades' => array_values($unidades),
        'checklists' => $checklists,
    ];
}

try {
    $action = trim((string)($_GET['action'] ?? ''));
    $today = date('Y-m-d');
    $defaultDesde = date('Y-m-d', strtotime('-180 days'));
    $desde = cr_date_or_default($_GET['desde'] ?? null, $defaultDesde);
    $hasta = cr_date_or_default($_GET['hasta'] ?? null, $today);

    if ($action === 'buscar_unidades') {
        cr_require_admin();
        $q = trim((string)($_GET['q'] ?? ''));
        cr_json(true, ['unidades' => cr_search_buses($conn, $q)]);
    }

    if ($action === 'unidades_activas') {
        cr_require_admin();
        cr_json(true, ['unidades' => cr_fetch_active_buses($conn)]);
    }

    if ($action === 'unidad') {
        cr_require_admin();
        $busId = (int)($_GET['id_bus'] ?? 0);
        if ($busId <= 0) cr_json(false, [], 'Selecciona una unidad valida.', 422);
        cr_json(true, cr_fetch_unit_report($conn, $busId, $desde, $hasta));
    }

    if ($action === 'analisis_unidad') {
        cr_require_admin();
        $busId = (int)($_GET['id_bus'] ?? 0);
        $tipoId = (int)($_GET['tipo_id'] ?? 0);
        $versionId = (int)($_GET['version_id'] ?? 0);
        if ($busId <= 0 || $tipoId <= 0) {
            cr_json(false, [], 'Selecciona una unidad y un tipo de checklist validos.', 422);
        }
        cr_json(true, cr_fetch_unit_period_analysis($conn, $busId, $desde, $hasta, $tipoId, $versionId));
    }

    if ($action === 'analisis_unidades') {
        cr_require_admin();
        $allActive = (int)($_GET['todas_activas'] ?? 0) === 1;
        $busIds = cr_parse_bus_ids($_GET['id_buses'] ?? '');
        $tipoId = (int)($_GET['tipo_id'] ?? 0);
        $versionId = (int)($_GET['version_id'] ?? 0);
        $servicio = substr(trim((string)($_GET['servicio'] ?? '')), 0, 100);
        cr_json(true, cr_fetch_units_period_analysis(
            $conn,
            $busIds,
            $allActive,
            $desde,
            $hasta,
            $tipoId,
            $versionId,
            $servicio
        ));
    }

    if ($action === 'flota') {
        cr_json(true, cr_fetch_fleet_report($conn, $desde, $hasta));
    }

    if ($action === 'checklist') {
        $checklistId = (int)($_GET['id_checklist'] ?? 0);
        if ($checklistId <= 0) cr_json(false, [], 'Checklist no valido.', 422);
        cr_json(true, cr_fetch_checklist_detail($conn, $checklistId));
    }

    cr_json(false, [], 'Accion no reconocida.', 400);
} catch (Throwable $e) {
    cr_json(false, [], $e->getMessage(), 500);
}
