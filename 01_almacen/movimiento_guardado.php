<?php
require_once __DIR__ . '/movimiento_backend.php';
require_once __DIR__ . '/../php/categorias_modulos.php';

function alm_debug_sanitize($value) {
    if (is_array($value)) {
        $clean = [];
        foreach ($value as $key => $item) {
            $lower = strtolower((string)$key);
            if (in_array($lower, ['password', 'clave', 'contrasena'], true)) {
                $clean[$key] = '[oculto]';
                continue;
            }
            $clean[$key] = alm_debug_sanitize($item);
        }
        return $clean;
    }

    return $value;
}


function alm_action_crear_producto(mysqli $conn): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        alm_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    if (!alm_can_registrar()) {
        alm_json(['ok' => false, 'message' => 'No tienes permiso para crear productos.'], 403);
    }

    $payload = $_POST;
    alm_validate_csrf($payload);

    $originId = alm_origin_id_from_payload($payload);
    $context = alm_context_config_from_origin($originId);
    $categoriaId = (int)($payload['categoria_id'] ?? 0);
    $nombre = alm_clean_text($payload['nombre'] ?? '', 220);
    $unidad = strtoupper(alm_clean_text($payload['unidad'] ?? '', 30));
    $stockMinimo = alm_float($payload['stock_minimo'] ?? 0);
    $descripcion = alm_clean_text($payload['descripcion'] ?? '', 900);
    $areaControl = $context['area_control'];
    $tipoControl = $context['tipo_control'];

    if ($categoriaId <= 0 || $nombre === '' || $unidad === '') {
        alm_json(['ok' => false, 'message' => 'Categoria, nombre y unidad son obligatorios.'], 422);
    }

    if ($categoriaId === 11) {
        alm_json(['ok' => false, 'message' => 'La categoria combustible se registra desde el modulo de combustible.'], 422);
    }

    if ($stockMinimo < 0) {
        alm_json(['ok' => false, 'message' => 'El stock minimo no puede ser negativo.'], 422);
    }

    $imagenBin = null;
    if (isset($_FILES['imagen']) && is_uploaded_file($_FILES['imagen']['tmp_name'])) {
        $size = (int)($_FILES['imagen']['size'] ?? 0);
        if ($size > 4 * 1024 * 1024) {
            alm_json(['ok' => false, 'message' => 'La imagen supera el limite de 4 MB.'], 422);
        }

        $tmpPath = (string)$_FILES['imagen']['tmp_name'];
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($tmpPath) : '';
        if ($mime !== '' && !in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            alm_json(['ok' => false, 'message' => 'La imagen debe ser PNG, JPG, WEBP o GIF.'], 422);
        }

        $imagenBin = file_get_contents($tmpPath);
    }

    $fecha = date('Y-m-d H:i:s');
    $conn->begin_transaction();

    // Serializa el alta con los cambios de disponibilidad realizados en Administración.
    $category = alm_fetch_one($conn, "
        SELECT c.clm_alm_categoria_id,
            COALESCE(NULLIF(TRIM(c.clm_alm_categoria_NOMBRE), ''), 'PR') AS categoria_abv,
            COALESCE(NULLIF(TRIM(c.clm_alm_categoria_DESCRIPCION), ''), 'Sin categoria') AS categoria,
            COALESCE(NULLIF(TRIM(cod.clm_alm_codigo_NOMBRE), ''), '') AS codigo_grupo
        FROM tb_alm_categoria c
        JOIN tb_alm_codigo cod ON cod.clm_alm_codigo_id = c.clm_alm_categoria_idCODIGO
        WHERE c.clm_alm_categoria_id = ? AND c.clm_alm_categoria_id <> 11
        LIMIT 1 FOR UPDATE
    ", 'i', [$categoriaId]);
    if (!$category || !n360_categorias_permite_alta($conn, $categoriaId, n360_categorias_modulo_origen($originId))) {
        $conn->rollback();
        alm_json(['ok' => false, 'message' => 'La categoría no está habilitada para nuevas altas en este módulo. Actualiza las categorías del formulario.'], 422);
    }

    $params = [$categoriaId, $nombre, $unidad, $stockMinimo, $descripcion, $imagenBin, $fecha, $areaControl, $tipoControl];
    $stmt = $conn->prepare("
        INSERT INTO tb_alm_producto
        (clm_alm_producto_idCATEGORIA, clm_alm_producto_NOMBRE, clm_alm_producto_unidad,
         clm_alm_producto_stock_minimo, clm_alm_producto_DESCRIPCION, clm_alm_producto_IMG,
         clm_alm_producto_fecha_registro, clm_alm_producto_area_control, clm_alm_producto_tipo_control)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    alm_bind($stmt, 'issdsssss', $params);
    $stmt->execute();
    $productId = (int)$conn->insert_id;
    $stmt->close();

    $categoriaAbv = trim((string)($category['categoria_abv'] ?? 'PR'));
    if ($categoriaAbv === '') {
        $categoriaAbv = 'PR';
    }
    $codigoProducto = $categoriaAbv . str_pad((string)$productId, 4, '0', STR_PAD_LEFT);

    $updateParams = [$codigoProducto, $productId];
    $stmtUpdate = $conn->prepare("
        UPDATE tb_alm_producto
        SET clm_alm_producto_codigo = ?
        WHERE clm_alm_producto_id = ?
    ");
    alm_bind($stmtUpdate, 'si', $updateParams);
    $stmtUpdate->execute();
    $stmtUpdate->close();

    $conn->commit();

    $product = alm_fetch_one($conn, "
        SELECT
            p.clm_alm_producto_id AS id,
            COALESCE(NULLIF(TRIM(p.clm_alm_producto_codigo), ''), p.clm_alm_producto_id) AS codigo,
            p.clm_alm_producto_NOMBRE AS producto,
            COALESCE(NULLIF(TRIM(p.clm_alm_producto_DESCRIPCION), ''), '') AS descripcion,
            COALESCE(NULLIF(TRIM(c.clm_alm_categoria_DESCRIPCION), ''), 'Sin categoria') AS categoria,
            c.clm_alm_categoria_NOMBRE AS categoria_codigo,
            COALESCE(NULLIF(TRIM(p.clm_alm_producto_unidad), ''), '-') AS unidad,
            COALESCE(NULLIF(TRIM(p.clm_alm_producto_area_control), ''), 'ALMACEN') AS area_control,
            COALESCE(NULLIF(TRIM(p.clm_alm_producto_tipo_control), ''), 'CONSUMIBLE') AS tipo_control,
            COALESCE(p.clm_alm_producto_stock_minimo, 0) AS stock_min,
            0 AS stock,
            COALESCE(p.clm_alm_producto_prec_unit, 0) AS precio,
            0 AS tiene_movimientos
        FROM tb_alm_producto p
        JOIN tb_alm_categoria c ON c.clm_alm_categoria_id = p.clm_alm_producto_idCATEGORIA
        WHERE p.clm_alm_producto_id = ?
        LIMIT 1
    ", 'i', [$productId]);

    if (!alm_can_edit_prices() && $product) {
        $product['precio'] = 0;
    }

    alm_json([
        'ok' => true,
        'message' => 'Producto creado correctamente.',
        'product' => $product,
        'context' => [
            'origin_id' => $originId,
            'area_control' => $areaControl,
            'tipo_control' => $tipoControl,
        ],
    ]);
}
function alm_action_debug_payload(mysqli $conn): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        alm_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    if (!alm_can_registrar()) {
        alm_json(['ok' => false, 'message' => 'No tienes permiso para registrar movimientos.'], 403);
    }

    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        alm_json(['ok' => false, 'message' => 'Solicitud invalida.'], 400);
    }
    alm_validate_csrf($payload);

    $source = alm_clean_text($payload['source'] ?? 'registro', 40);
    $debugPayload = alm_debug_sanitize($payload['payload'] ?? []);
    error_log('[N360][almacen][pruebas][' . $source . '] ' . json_encode($debugPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    alm_json(['ok' => true, 'message' => 'Payload de prueba enviado al log del servidor.']);
}

function alm_parse_person_label(string $value): array {
    $value = alm_clean_text($value, 220);
    if (preg_match('/^(.*?)\s*\(([^)]+)\)\s*$/u', $value, $m)) {
        return [
            'nombre' => alm_clean_text($m[1] ?? '', 180),
            'dni' => alm_clean_text($m[2] ?? '', 20),
        ];
    }

    return ['nombre' => $value, 'dni' => ''];
}

function alm_whitelist_value($value, array $allowed, string $fallback): string {
    $value = strtoupper(alm_clean_text($value ?? '', 60));
    return in_array($value, $allowed, true) ? $value : $fallback;
}

function alm_valid_date_or_null($value): ?string {
    $value = trim((string)($value ?? ''));
    if ($value === '') {
        return null;
    }

    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return ($dt && $dt->format('Y-m-d') === $value) ? $value : null;
}

function alm_integer_quantity_or_fail(float $cantidad, string $message): int {
    $rounded = (int)round($cantidad);
    if (abs($cantidad - $rounded) > 0.00001 || $rounded <= 0) {
        alm_json(['ok' => false, 'message' => $message], 422);
    }

    return $rounded;
}

function alm_sede_display_name(mysqli $conn, int $sedeId): string {
    if ($sedeId <= 0) {
        return '';
    }

    $row = alm_fetch_one($conn, "
        SELECT COALESCE(NULLIF(TRIM(clm_sedes_name), ''), CONCAT('Sede ', clm_sedes_id)) AS nombre
        FROM tb_sedes
        WHERE clm_sedes_id = ?
        LIMIT 1
    ", 'i', [$sedeId]);

    return alm_clean_text($row['nombre'] ?? ('Sede ' . $sedeId), 180);
}

function alm_sync_contabilidad_etiquetas_desde_trigger(
    mysqli $conn,
    int $movId,
    int $userId,
    int $sedeId,
    string $ubicacionDetalle = '',
    ?int $espacioId = null
): array {
    $hasDetail = alm_activos_detalle_disponible($conn);
    $hasSpace = alm_activos_espacios_disponibles($conn);
    $detailDb = $ubicacionDetalle !== '' ? $ubicacionDetalle : null;
    $labels = alm_fetch_all($conn, "
        SELECT
            clm_alm_etiquetado_id AS id,
            COALESCE(NULLIF(TRIM(clm_etiquetado_CODIGO), ''), CONCAT('ETQ-', clm_alm_etiquetado_id)) AS codigo
        FROM tb_alm_etiquetado
        WHERE clm_alm_etiquetado_idMOVIMIENTO = ?
        ORDER BY clm_alm_etiquetado_id ASC
    ", 'i', [$movId]);

    if (!$labels) {
        throw new RuntimeException('El trigger trg_mov_generar_etiquetas no devolvio etiquetas para este movimiento.');
    }

    $stmtExists = $conn->prepare("
        SELECT clm_alm_etiquetadoofi_id
        FROM tb_alm_etiquetadoofi
        WHERE clm_alm_etiquetadoofi_etiref = ?
        LIMIT 1
    ");
    $detailColumns = $hasDetail ? ', clm_alm_etiquetadoofi_detalle_antes, clm_alm_etiquetadoofi_detalle_despues' : '';
    $detailValues = $hasDetail ? ', NULL, ?' : '';
    $spaceColumns = $hasSpace ? ', clm_alm_etiquetadoofi_espacio_id_antes, clm_alm_etiquetadoofi_espacio_id_despues' : '';
    $spaceValues = $hasSpace ? ', NULL, ?' : '';
    $stmtHistory = $conn->prepare("
        INSERT INTO tb_alm_etiquetadoofi
        (clm_alm_etiquetadoofi_etiref, clm_alm_etiquetadoofi_sedeIDantes,
         clm_alm_etiquetadoofi_sedeIDdespues, clm_alm_etiquetadoofi_idUSER $detailColumns $spaceColumns)
        VALUES (?, NULL, ?, ? $detailValues $spaceValues)
    ");
    $stmtMov = $conn->prepare("
        UPDATE tb_alm_movimientos
        SET clm_alm_movimientos_estadoetiq = 1
        WHERE clm_alm_mov_id = ?
        LIMIT 1
    ");

    if (!$stmtExists || !$stmtHistory || !$stmtMov) {
        throw new RuntimeException($conn->error ?: 'No se pudo preparar la sincronizacion del etiquetado de activos.');
    }

    $codes = [];
    foreach ($labels as $label) {
        $labelId = (int)($label['id'] ?? 0);
        if ($labelId <= 0) {
            continue;
        }

        $existsParams = [$labelId];
        alm_bind($stmtExists, 'i', $existsParams);
        $stmtExists->execute();
        $existsResult = $stmtExists->get_result();
        $alreadySynced = $existsResult && $existsResult->num_rows > 0;
        if ($existsResult) {
            $existsResult->free();
        }

        if (!$alreadySynced) {
            $historyParams = [$labelId, $sedeId > 0 ? $sedeId : null, $userId];
            if ($hasDetail) {
                $historyParams[] = $detailDb;
            }
            if ($hasSpace) $historyParams[] = $espacioId;
            alm_bind($stmtHistory, 'iii' . ($hasDetail ? 's' : '') . ($hasSpace ? 'i' : ''), $historyParams);
            if (!$stmtHistory->execute()) {
                throw new RuntimeException('No se pudo registrar la ubicación inicial del activo.');
            }
        }

        $codes[] = (string)($label['codigo'] ?? ('ETQ-' . $labelId));
    }

    if ($hasDetail) {
        $stmtDetail = $conn->prepare('UPDATE tb_alm_etiquetado SET clm_alm_etiquetado_ubicacion_detalle = ? WHERE clm_alm_etiquetado_idMOVIMIENTO = ?');
        if (!$stmtDetail || !$stmtDetail->bind_param('si', $detailDb, $movId) || !$stmtDetail->execute()) {
            throw new RuntimeException('No se pudo guardar el detalle inicial de ubicación.');
        }
        $stmtDetail->close();
    }

    if ($hasSpace) {
        $params = [$espacioId, $movId];
        $stmtSpace = $conn->prepare('UPDATE tb_alm_etiquetado SET clm_alm_etiquetado_espacio_id = ? WHERE clm_alm_etiquetado_idMOVIMIENTO = ?');
        alm_bind($stmtSpace, 'ii', $params);
        if (!$stmtSpace->execute()) throw new RuntimeException('No se pudo guardar el espacio inicial del artículo.');
        $stmtSpace->close();
    }

    $movParams = [$movId];
    alm_bind($stmtMov, 'i', $movParams);
    $stmtMov->execute();

    $stmtExists->close();
    $stmtHistory->close();
    $stmtMov->close();

    return $codes;
}

function alm_consumir_contabilidad_etiquetas(
    mysqli $conn,
    int $productId,
    int $userId,
    int $cantidad,
    array $selectedLabelIds = []
): array {
    $selectedLabelIds = array_values(array_unique(array_filter(array_map('intval', $selectedLabelIds), static function ($id) {
        return $id > 0;
    })));
    $hasDetail = alm_activos_detalle_disponible($conn);
    $detailSelect = $hasDetail ? 'clm_alm_etiquetado_ubicacion_detalle' : 'NULL';
    $hasSpace = alm_activos_espacios_disponibles($conn);
    $spaceSelect = $hasSpace ? 'clm_alm_etiquetado_espacio_id' : 'NULL';

    if ($selectedLabelIds) {
        if (count($selectedLabelIds) !== $cantidad) {
            $conn->rollback();
            alm_json([
                'ok' => false,
                'message' => 'Selecciona exactamente ' . $cantidad . ' etiqueta(s) para consumir este activo.',
            ], 422);
        }

        $placeholders = implode(',', array_fill(0, count($selectedLabelIds), '?'));
        $types = 'i' . str_repeat('i', count($selectedLabelIds));
        $params = array_merge([$productId], $selectedLabelIds);
        $labels = alm_fetch_all($conn, "
            SELECT
                clm_alm_etiquetado_id AS id,
                COALESCE(NULLIF(TRIM(clm_etiquetado_CODIGO), ''), CONCAT('ETQ-', clm_alm_etiquetado_id)) AS codigo,
                clm_alm_etiquetado_oficina_destino AS sede_actual,
                $spaceSelect AS espacio_id,
                $detailSelect AS ubicacion_detalle
            FROM tb_alm_etiquetado
            WHERE clm_alm_etiquetado_idPRODUCTO = ?
              AND clm_alm_etiquetado_id IN ($placeholders)
              AND UPPER(COALESCE(NULLIF(TRIM(clm_alm_etiquetado_ESTADO), ''), 'GENERADO')) <> 'CONSUMIDO'
            ORDER BY clm_alm_etiquetado_id ASC
            FOR UPDATE
        ", $types, $params);

        if (count($labels) !== $cantidad) {
            $conn->rollback();
            alm_json([
                'ok' => false,
                'message' => 'Una o mas etiquetas seleccionadas ya no estan disponibles para este producto.',
            ], 422);
        }
    } else {
        $labels = alm_fetch_all($conn, "
            SELECT
                clm_alm_etiquetado_id AS id,
                COALESCE(NULLIF(TRIM(clm_etiquetado_CODIGO), ''), CONCAT('ETQ-', clm_alm_etiquetado_id)) AS codigo,
                clm_alm_etiquetado_oficina_destino AS sede_actual,
                $spaceSelect AS espacio_id,
                $detailSelect AS ubicacion_detalle
            FROM tb_alm_etiquetado
            WHERE clm_alm_etiquetado_idPRODUCTO = ?
              AND UPPER(COALESCE(NULLIF(TRIM(clm_alm_etiquetado_ESTADO), ''), 'GENERADO')) <> 'CONSUMIDO'
            ORDER BY clm_alm_etiquetado_id ASC
            LIMIT ?
            FOR UPDATE
        ", 'ii', [$productId, $cantidad]);
    }

    if (count($labels) < $cantidad) {
        $conn->rollback();
        alm_json([
            'ok' => false,
            'message' => 'No hay etiquetas trazables disponibles para consumir este activo. Revisa o regulariza el etiquetado antes de registrar la salida.',
        ], 422);
    }

    $stmtUpdate = $conn->prepare("
        UPDATE tb_alm_etiquetado
        SET clm_alm_etiquetado_ESTADO = 'CONSUMIDO',
            clm_alm_etiquetado_USUARIO = ?
        WHERE clm_alm_etiquetado_id = ?
        LIMIT 1
    ");
    $detailColumns = $hasDetail ? ', clm_alm_etiquetadoofi_detalle_antes, clm_alm_etiquetadoofi_detalle_despues' : '';
    $detailValues = $hasDetail ? ', ?, NULL' : '';
    $spaceColumns = $hasSpace ? ', clm_alm_etiquetadoofi_espacio_id_antes, clm_alm_etiquetadoofi_espacio_id_despues' : '';
    $spaceValues = $hasSpace ? ', ?, NULL' : '';
    $stmtHistory = $conn->prepare("
        INSERT INTO tb_alm_etiquetadoofi
        (clm_alm_etiquetadoofi_etiref, clm_alm_etiquetadoofi_sedeIDantes,
         clm_alm_etiquetadoofi_sedeIDdespues, clm_alm_etiquetadoofi_idUSER $detailColumns $spaceColumns)
        VALUES (?, ?, NULL, ? $detailValues $spaceValues)
    ");

    if (!$stmtUpdate || !$stmtHistory) {
        throw new RuntimeException($conn->error ?: 'No se pudo preparar la baja trazable del activo.');
    }

    $codes = [];
    foreach ($labels as $label) {
        $labelId = (int)($label['id'] ?? 0);
        $sedeAntes = (int)($label['sede_actual'] ?? 0);

        $updateParams = [$userId, $labelId];
        alm_bind($stmtUpdate, 'ii', $updateParams);
        $stmtUpdate->execute();

        $historyParams = [$labelId, $sedeAntes > 0 ? $sedeAntes : null, $userId];
        if ($hasDetail) {
            $historyParams[] = $label['ubicacion_detalle'] ?? null;
        }
        if ($hasSpace) $historyParams[] = $label['espacio_id'];
        alm_bind($stmtHistory, 'iii' . ($hasDetail ? 's' : '') . ($hasSpace ? 'i' : ''), $historyParams);
        $stmtHistory->execute();

        $codes[] = (string)($label['codigo'] ?? ('ETQ-' . $labelId));
    }

    $stmtUpdate->close();
    $stmtHistory->close();

    return $codes;
}

function alm_action_etiquetas_contabilidad(mysqli $conn): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        alm_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    if (!alm_can_registrar()) {
        alm_json(['ok' => false, 'message' => 'No tienes permiso para consultar etiquetas.'], 403);
    }

    $originId = alm_origin_id_from_payload($_GET);
    if ($originId !== 12) {
        alm_json(['ok' => true, 'rows' => []]);
    }

    $productId = (int)($_GET['product_id'] ?? 0);
    if ($productId <= 0) {
        alm_json(['ok' => false, 'message' => 'Producto invalido para consultar etiquetas.'], 422);
    }

    $product = alm_fetch_one($conn, "
        SELECT clm_alm_producto_id
        FROM tb_alm_producto
        WHERE clm_alm_producto_id = ?
          AND UPPER(COALESCE(NULLIF(TRIM(clm_alm_producto_area_control), ''), '')) = 'ACTIVOS'
          AND UPPER(COALESCE(NULLIF(TRIM(clm_alm_producto_tipo_control), ''), '')) = 'ACTIVO_FIJO'
        LIMIT 1
    ", 'i', [$productId]);

    if (!$product) {
        alm_json(['ok' => false, 'message' => 'Producto no disponible para trazabilidad contable.'], 422);
    }

    $spaceSql = alm_activos_espacio_sql($conn);
    $detailSql = alm_activos_detalle_disponible($conn) ? 'e.clm_alm_etiquetado_ubicacion_detalle' : 'NULL';
    $rows = alm_fetch_all($conn, "
        SELECT
            e.clm_alm_etiquetado_id AS id,
            COALESCE(NULLIF(TRIM(e.clm_etiquetado_CODIGO), ''), CONCAT('ETQ-', e.clm_alm_etiquetado_id)) AS codigo,
            e.clm_alm_etiquetado_FECHA AS fecha,
            e.clm_alm_etiquetado_oficina_destino AS sede_id,
            {$spaceSql['id']} AS espacio_id,
            {$spaceSql['nombre']} AS espacio_nombre,
            $detailSql AS ubicacion_detalle,
            COALESCE(NULLIF(TRIM(s.clm_sedes_name), ''), IF(e.clm_alm_etiquetado_oficina_destino IS NULL, 'Sin ubicacion', CONCAT('Sede ', e.clm_alm_etiquetado_oficina_destino))) AS sede,
            COALESCE(NULLIF(TRIM(n.clm_nota_sco), ''), CONCAT('MOV-', m.clm_alm_mov_id)) AS nota
        FROM tb_alm_etiquetado e
        JOIN tb_alm_movimientos m ON e.clm_alm_etiquetado_idMOVIMIENTO = m.clm_alm_mov_id
        LEFT JOIN tb_notas_salida n ON m.clm_alm_mov_idNOTA = n.clm_nota_id
        LEFT JOIN tb_sedes s ON e.clm_alm_etiquetado_oficina_destino = s.clm_sedes_id
        {$spaceSql['join']}
        WHERE e.clm_alm_etiquetado_idPRODUCTO = ?
          AND UPPER(COALESCE(NULLIF(TRIM(e.clm_alm_etiquetado_ESTADO), ''), 'GENERADO')) <> 'CONSUMIDO'
        ORDER BY e.clm_alm_etiquetado_id ASC
        LIMIT 300
    ", 'i', [$productId]);

    alm_json([
        'ok' => true,
        'rows' => $rows,
        'total' => count($rows),
    ]);
}

function alm_save_rrhh_acta_uniformes(mysqli $conn, int $notaId, int $userId, array $payload, array $preparedItems, string $entregado): int {
    $acta = is_array($payload['acta'] ?? null) ? $payload['acta'] : [];
    $personalId = (int)($payload['personal_id'] ?? 0);
    $person = alm_parse_person_label($entregado);

    if ($personalId > 0) {
        $trab = alm_fetch_one($conn, "
            SELECT
                clm_tra_id,
                COALESCE(NULLIF(TRIM(clm_tra_nombres), ''), CONCAT('Trabajador ', clm_tra_id)) AS nombre,
                COALESCE(NULLIF(TRIM(clm_tra_dni), ''), '') AS dni,
                COALESCE(NULLIF(TRIM(clm_tra_cargo), ''), 'EMPLEADO') AS cargo
            FROM tb_trabajador
            WHERE clm_tra_id = ?
            LIMIT 1
        ", 'i', [$personalId]);

        if ($trab) {
            $person['nombre'] = alm_clean_text($trab['nombre'] ?? $person['nombre'], 180);
            $person['dni'] = alm_clean_text($trab['dni'] ?? $person['dni'], 20);
            if (empty($acta['recibe_cargo'])) {
                $acta['recibe_cargo'] = $trab['cargo'] ?? 'EMPLEADO';
            }
        }
    }

    if ($person['nombre'] === '') {
        alm_json(['ok' => false, 'message' => 'Ingresa el trabajador que recibira los bienes para generar el acta.'], 422);
    }

    $fechaEntrega = alm_valid_date_or_null($acta['fecha_entrega'] ?? null) ?: date('Y-m-d');
    $area = alm_whitelist_value($acta['area'] ?? '', ['COUNTER_H', 'COUNTER_M', 'CONDUCTOR', 'OFICINA'], 'OFICINA');
    $posicion = alm_whitelist_value($acta['posicion'] ?? '', ['PART_TIME', 'FULL_TIME'], 'FULL_TIME');
    $motivo = alm_whitelist_value($acta['motivo'] ?? '', ['INICIO_CONTRATO_CORTESIA', 'REPOSICION_DESGASTE', 'PERDIDA_ROBO', 'COMPRA'], 'INICIO_CONTRATO_CORTESIA');
    $total = 0.0;
    foreach ($preparedItems as $item) {
        $total += (float)($item['monto'] ?? 0);
    }

    $descuenta = !empty($acta['descuenta']) ? 1 : 0;
    $cuotas = max(1, min(24, (int)($acta['cuotas'] ?? 1)));
    $fechaDescuento = $descuenta ? alm_valid_date_or_null($acta['fecha_descuento'] ?? null) : null;
    $observaciones = alm_clean_text($acta['observaciones'] ?? '', 1200);

    $recibeNombre = alm_clean_text($acta['recibe_nombre'] ?? $person['nombre'], 180);
    $recibeDni = alm_clean_text($acta['recibe_dni'] ?? $person['dni'], 20);
    $recibeCargo = alm_clean_text($acta['recibe_cargo'] ?? 'EMPLEADO', 80);
    if ($recibeNombre === '') $recibeNombre = $person['nombre'];
    if ($recibeDni === '') $recibeDni = $person['dni'];
    if ($recibeCargo === '') $recibeCargo = 'EMPLEADO';

    $entregaNombre = alm_clean_text($acta['entrega_nombre'] ?? ($_SESSION['usuario'] ?? ''), 180);
    $entregaDni = alm_clean_text($acta['entrega_dni'] ?? ($_SESSION['DNI'] ?? ''), 20);
    $entregaCargo = alm_clean_text($acta['entrega_cargo'] ?? 'ASISTENTE', 80);
    if ($entregaNombre === '') $entregaNombre = alm_clean_text($_SESSION['usuario'] ?? 'Usuario', 180);
    if ($entregaCargo === '') $entregaCargo = 'ASISTENTE';

    $params = [
        $notaId, $fechaEntrega, $personalId > 0 ? $personalId : null, $person['nombre'], $person['dni'],
        $area, $posicion, $motivo, $total, $descuenta, $cuotas, $fechaDescuento, $observaciones,
        $recibeNombre, $recibeDni, $recibeCargo, $entregaNombre, $entregaDni, $entregaCargo, $userId
    ];

    $stmt = $conn->prepare("
        INSERT INTO tb_rrhh_acta_uniformes
        (clm_rrhh_acta_idnota, clm_rrhh_acta_fecha_entrega, clm_rrhh_acta_trabajador_id,
         clm_rrhh_acta_trabajador_nombre, clm_rrhh_acta_trabajador_dni, clm_rrhh_acta_area,
         clm_rrhh_acta_posicion, clm_rrhh_acta_motivo, clm_rrhh_acta_total,
         clm_rrhh_acta_descuenta, clm_rrhh_acta_cuotas, clm_rrhh_acta_fecha_descuento,
         clm_rrhh_acta_observaciones, clm_rrhh_acta_recibe_nombre, clm_rrhh_acta_recibe_dni,
         clm_rrhh_acta_recibe_cargo, clm_rrhh_acta_entrega_nombre, clm_rrhh_acta_entrega_dni,
         clm_rrhh_acta_entrega_cargo, clm_rrhh_acta_usuario_creacion)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            clm_rrhh_acta_fecha_entrega = VALUES(clm_rrhh_acta_fecha_entrega),
            clm_rrhh_acta_trabajador_id = VALUES(clm_rrhh_acta_trabajador_id),
            clm_rrhh_acta_trabajador_nombre = VALUES(clm_rrhh_acta_trabajador_nombre),
            clm_rrhh_acta_trabajador_dni = VALUES(clm_rrhh_acta_trabajador_dni),
            clm_rrhh_acta_area = VALUES(clm_rrhh_acta_area),
            clm_rrhh_acta_posicion = VALUES(clm_rrhh_acta_posicion),
            clm_rrhh_acta_motivo = VALUES(clm_rrhh_acta_motivo),
            clm_rrhh_acta_total = VALUES(clm_rrhh_acta_total),
            clm_rrhh_acta_descuenta = VALUES(clm_rrhh_acta_descuenta),
            clm_rrhh_acta_cuotas = VALUES(clm_rrhh_acta_cuotas),
            clm_rrhh_acta_fecha_descuento = VALUES(clm_rrhh_acta_fecha_descuento),
            clm_rrhh_acta_observaciones = VALUES(clm_rrhh_acta_observaciones),
            clm_rrhh_acta_recibe_nombre = VALUES(clm_rrhh_acta_recibe_nombre),
            clm_rrhh_acta_recibe_dni = VALUES(clm_rrhh_acta_recibe_dni),
            clm_rrhh_acta_recibe_cargo = VALUES(clm_rrhh_acta_recibe_cargo),
            clm_rrhh_acta_entrega_nombre = VALUES(clm_rrhh_acta_entrega_nombre),
            clm_rrhh_acta_entrega_dni = VALUES(clm_rrhh_acta_entrega_dni),
            clm_rrhh_acta_entrega_cargo = VALUES(clm_rrhh_acta_entrega_cargo),
            clm_rrhh_acta_fecha_actualizacion = CURRENT_TIMESTAMP
    ");

    alm_bind($stmt, 'isisssssdiissssssssi', $params);
    $stmt->execute();
    $stmt->close();

    $row = alm_fetch_one($conn, 'SELECT clm_rrhh_acta_id FROM tb_rrhh_acta_uniformes WHERE clm_rrhh_acta_idnota = ? LIMIT 1', 'i', [$notaId]);
    return (int)($row['clm_rrhh_acta_id'] ?? 0);
}

function alm_action_save_entrada(mysqli $conn): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        alm_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    if (!alm_can_registrar()) {
        alm_json(['ok' => false, 'message' => 'No tienes permiso para registrar movimientos.'], 403);
    }

    $payload = $_POST;
    alm_validate_csrf($payload);

    $productId = (int)($payload['producto_id'] ?? 0);
    $cantidad = alm_float($payload['cantidad'] ?? 0);
    $observacionInput = $payload['observacion'] ?? '';
    $observacion = is_string($observacionInput) ? alm_clean_text($observacionInput, 900) : '';
    $proveedor = alm_clean_text($payload['proveedor'] ?? '', 220);
    $factura = alm_clean_text($payload['factura'] ?? '', 120);
    $sedeId = (int)($payload['sede_id'] ?? 0);
    $anaquelId = (int)($payload['anaquel_id'] ?? 0);
    $ubicacionRaw = alm_clean_text($payload['ubicacion_raw'] ?? '', 25);
    $ubicacionLabel = alm_clean_text($payload['ubicacion_label'] ?? '', 220);
    $bb = strtoupper(alm_clean_text($payload['ubi_bloque'] ?? '00', 2));
    $nn = str_pad(preg_replace('/\D/', '', (string)($payload['ubi_nivel'] ?? '00')), 2, '0', STR_PAD_LEFT);
    $ssss = str_pad(preg_replace('/\D/', '', (string)($payload['ubi_seccion'] ?? '0000')), 4, '0', STR_PAD_LEFT);
    $originId = alm_origin_id_from_payload($payload);
    $context = alm_context_config_from_origin($originId);

    if ($productId <= 0 || $cantidad <= 0) {
        alm_json(['ok' => false, 'message' => 'Producto y cantidad son obligatorios.'], 422);
    }

    $product = alm_fetch_one($conn, "
        SELECT p.clm_alm_producto_id,
               COALESCE(NULLIF(TRIM(p.clm_alm_producto_codigo), ''), CONCAT('P', p.clm_alm_producto_id)) AS codigo,
               COALESCE(p.clm_alm_producto_prec_unit, 0) AS precio
        FROM tb_alm_producto p
        WHERE p.clm_alm_producto_id = ?
          AND p.clm_alm_producto_idCATEGORIA <> 11
          AND UPPER(COALESCE(NULLIF(TRIM(p.clm_alm_producto_area_control), ''), 'ALMACEN')) = ?
          AND UPPER(COALESCE(NULLIF(TRIM(p.clm_alm_producto_tipo_control), ''), 'CONSUMIBLE')) = ?
        LIMIT 1
    ", 'iss', [$productId, $context['area_control'], $context['tipo_control']]);

    if (!$product) {
        alm_json(['ok' => false, 'message' => 'Producto no encontrado para el origen actual.'], 404);
    }

    $precio = alm_can_edit_prices() ? alm_float($payload['precio_unitario'] ?? 0) : (float)($product['precio'] ?? 0);
    if ($precio < 0) {
        alm_json(['ok' => false, 'message' => 'El precio unitario no puede ser negativo.'], 422);
    }
    $monto = $cantidad * $precio;
    $autoPdf = !empty($payload['auto_pdf']);
    $etqCant = null;

    try {
        $espacioId = alm_activos_espacio_id($payload['espacio_id'] ?? null);
        $espacioRow = alm_activos_validar_espacio($conn, $espacioId, $sedeId);
    } catch (InvalidArgumentException $e) {
        alm_json(['ok' => false, 'message' => $e->getMessage()], 422);
    }
    if ($espacioId !== null && !in_array($originId, [1, 12], true)) {
        alm_json(['ok' => false, 'message' => 'Este registro no admite espacios por sede.'], 422);
    }
    $ubicacionDetalle = '';
    if ($originId === 12) {
        $etqCant = alm_integer_quantity_or_fail($cantidad, 'En Contabilidad la cantidad debe ser entera y mayor a cero para generar trazabilidad.');
        if ($sedeId <= 0) {
            alm_json(['ok' => false, 'message' => 'Selecciona la ubicacion/oficina destino del activo fijo.'], 422);
        }
        $anaquelId = 0;
        $ubicacionRaw = 'OFI-' . $sedeId;
        $ubicacionLabel = alm_sede_display_name($conn, $sedeId);
        try {
            $ubicacionDetalle = alm_activos_detalle($payload['ubicacion_detalle'] ?? '');
            $locationText = alm_activos_ubicacion(alm_activos_espacio_nombre($espacioRow ?? []), $ubicacionDetalle);
            $observacion = alm_activos_observacion($observacionInput, $ubicacionLabel, $locationText);
        } catch (InvalidArgumentException $e) {
            alm_json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        if ($ubicacionDetalle !== '' && !alm_activos_detalle_disponible($conn)) {
            alm_json(['ok' => false, 'message' => 'El detalle de ubicación aún no está habilitado. Contacta al administrador.'], 409);
        }
        $bb = '00';
        $nn = '00';
        $ssss = '0000';
    } elseif ($originId !== 1) {
        $sedeId = 0;
        $anaquelId = 0;
        $ubicacionRaw = '';
        $ubicacionLabel = '';
        $bb = '00';
        $nn = '00';
        $ssss = '0000';
    }

    $tipo = alm_producto_tiene_movimientos($conn, $productId) ? 'ENTRADA' : 'INVENTARIADO';
    $generarEtq = (
        ($originId === 12 && $sedeId > 0)
        || ($originId === 1 && (!empty($payload['gen_etq']) || $espacioId !== null) && $sedeId > 0)
    ) ? 1 : 0;

    if ($generarEtq && $etqCant === null) {
        $etqCant = alm_integer_quantity_or_fail($cantidad, 'Para generar etiquetas la cantidad debe ser entera y mayor a cero.');
    }

    $documentoBin = null;
    if (isset($_FILES['documento']) && is_uploaded_file($_FILES['documento']['tmp_name'])) {
        if ((int)($_FILES['documento']['size'] ?? 0) > 8 * 1024 * 1024) {
            alm_json(['ok' => false, 'message' => 'El documento supera el limite de 8 MB.'], 422);
        }
        $documentoBin = file_get_contents($_FILES['documento']['tmp_name']);
    }

    $userId = alm_user_id($conn);
    if ($userId <= 0) {
        alm_json(['ok' => false, 'message' => 'No se pudo identificar al usuario de sesion.'], 422);
    }

    $fecha = date('Y-m-d H:i:s');
    $responsable = alm_clean_text($_SESSION['usuario'] ?? 'Usuario', 120);
    $dni = alm_clean_text($_SESSION['DNI'] ?? '', 30);
    $espacio = in_array($originId, [1, 12], true)
        ? ($ubicacionLabel !== '' ? $ubicacionLabel : $context['espacio_default'])
        : $context['espacio_default'];
    $serie = $context['serie_entrada'];
    $notaModulo = $context['nota_modulo'];
    $placaNull = null;

    $conn->begin_transaction();

    // El bloqueo impide asignar un espacio desactivado durante el guardado.
    alm_activos_validar_espacio($conn, $espacioId, $sedeId, null, true);

    $notaParams = [$fecha, $responsable, $notaModulo, $observacion, $placaNull, $espacio, $proveedor, $dni, $serie];
    $stmtNota = $conn->prepare("
        INSERT INTO tb_notas_salida
        (clm_nota_fecha, clm_nota_responsable, clm_nota_modulo, clm_nota_motivo,
         clm_nota_placa, clm_nota_espacio, clm_nota_proveedor, clm_nota_DNI, clm_nota_serie)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    alm_bind($stmtNota, 'sssssssss', $notaParams);
    $stmtNota->execute();
    $notaId = (int)$conn->insert_id;
    $stmtNota->close();

    $nota = alm_fetch_one($conn, 'SELECT clm_nota_sco FROM tb_notas_salida WHERE clm_nota_id = ?', 'i', [$notaId]);
    $notaCodigo = (string)($nota['clm_nota_sco'] ?? ($serie . '-' . str_pad((string)$notaId, 4, '0', STR_PAD_LEFT)));

    $sedeDb = $sedeId > 0 ? $sedeId : null;
    $anaquelDb = $anaquelId > 0 ? $anaquelId : null;
    $ubicacionDb = $ubicacionRaw !== '' ? $ubicacionRaw : null;

    $movParams = [
        $productId, $tipo, $cantidad, $precio, $monto, $fecha, $observacion, $documentoBin, $userId,
        $factura, $proveedor, $notaId, $originId, $generarEtq, $etqCant, $sedeDb, $anaquelDb, $bb, $nn, $ssss, $ubicacionDb
    ];

    $stmtMov = $conn->prepare("
        INSERT INTO tb_alm_movimientos
        (clm_alm_mov_idPRODUCTO, clm_alm_mov_TIPO, clm_alm_mov_cantidad, clm_alm_mov_preciounitario, clm_alm_mov_monto,
         clm_alm_mov_fecha_registro, clm_alm_mov_OBSERVACION, clm_alm_mov_documento, clm_alm_mov_iduser,
         clm_mov_factura, clm_mov_ruc, clm_alm_mov_idNOTA, clm_alm_mov_orgn,
         clm_alm_mov_gen_etq, clm_alm_mov_etq_cant, clm_alm_mov_ofic_destino, clm_alm_mov_anaquel,
         clm_alm_mov_ubi_bloque, clm_alm_mov_ubi_nivel, clm_alm_mov_ubi_seccion, clm_alm_mov_ubicacion)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $movTypes = 'isdddsssiss' . 'iiiiii' . 'ssss';
    alm_bind($stmtMov, $movTypes, $movParams);
    $stmtMov->execute();
    $movId = (int)$conn->insert_id;
    $stmtMov->close();

    $labelCodes = [];
    $labelYears = [];
    $labelMonths = [];
    if (($originId === 12 || $espacioId !== null) && $etqCant !== null) {
        $labelCodes = alm_sync_contabilidad_etiquetas_desde_trigger($conn, $movId, $userId, $sedeId, $ubicacionDetalle, $espacioId);
        $labelDates = alm_fetch_all($conn, "
            SELECT
                COALESCE(NULLIF(TRIM(clm_etiquetado_CODIGO), ''), CONCAT('ETQ-', clm_alm_etiquetado_id)) AS codigo,
                YEAR(clm_alm_etiquetado_FECHA) AS anio,
                MONTH(clm_alm_etiquetado_FECHA) AS mes
            FROM tb_alm_etiquetado
            WHERE clm_alm_etiquetado_idMOVIMIENTO = ?
        ", 'i', [$movId]);
        foreach ($labelDates as $labelDate) {
            $labelYears[(string)$labelDate['codigo']] = (int)($labelDate['anio'] ?? 0);
            $labelMonths[(string)$labelDate['codigo']] = (int)($labelDate['mes'] ?? 0);
        }
    }

    $labelLocation = $labelCodes ? alm_activos_ubicacion($sedeId > 0 ? alm_sede_display_name($conn, $sedeId) : '',
        implode(' - ', array_filter([$espacioRow['area'] ?? '', $espacioRow['espacio'] ?? ''], static fn($v) => $v !== ''))) : '';
    $conn->commit();

    alm_json([
        'ok' => true,
        'message' => $tipo === 'INVENTARIADO' ? 'Inventariado inicial registrado correctamente.' : 'Entrada registrada correctamente.',
        'tipo' => $tipo,
        'movimiento_id' => $movId,
        'nota_id' => $notaId,
        'nota_codigo' => $notaCodigo,
        'etiquetas_generadas' => count($labelCodes),
        'etiquetas' => $labelCodes,
        'etiquetas_anios' => $labelYears,
        'etiquetas_meses' => $labelMonths,
        'etiquetas_ubicacion' => $labelLocation,
        'auto_pdf' => $autoPdf,
        'pdf_params' => [
            'id_nota' => $notaId,
            'series' => $serie,
        ],
    ]);
}

function alm_action_save_salida(mysqli $conn): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        alm_json(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
    }

    if (!alm_can_registrar()) {
        alm_json(['ok' => false, 'message' => 'No tienes permiso para registrar movimientos.'], 403);
    }

    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        alm_json(['ok' => false, 'message' => 'Solicitud invalida.'], 400);
    }
    alm_validate_csrf($payload);
    alm_validate_config_password($conn, 'NOTA_SALIDA_PASS', (string)($payload['password'] ?? ''), 'salida');
    unset($payload['password']);

    $salidaOriginId = alm_origin_id_from_payload($payload);
    $context = alm_context_config_from_origin($salidaOriginId);
    $rawPlacaId = (int)($payload['placa_id'] ?? 0);
    $busBloqueado = !empty($payload['bus_bloqueado'])
        || (in_array($salidaOriginId, [4, 12], true) && $rawPlacaId <= 0);
    $placaId = $busBloqueado ? null : $rawPlacaId;
    $entregado = alm_clean_text($payload['entregado_a'] ?? '', 220);
    $motivo = alm_clean_text($payload['motivo'] ?? '', 900);
    $items = $payload['items'] ?? [];

    if (!is_array($items) || count($items) === 0) {
        alm_json(['ok' => false, 'message' => 'Agrega items para la salida.'], 422);
    }

    if ($salidaOriginId === 4 && $entregado === '') {
        alm_json(['ok' => false, 'message' => 'Selecciona o escribe el trabajador que recibira los bienes.'], 422);
    }

    if (!$busBloqueado && (int)$placaId <= 0) {
        alm_json(['ok' => false, 'message' => 'Selecciona unidad o activa Sin bus para la salida.'], 422);
    }

    if (!$busBloqueado) {
        $bus = alm_fetch_one($conn, "
            SELECT clm_placas_id
            FROM tb_placas
            WHERE clm_placas_id = ? AND clm_placas_ESTADO = 'Activo'
            LIMIT 1
        ", 'i', [$placaId]);

        if (!$bus) {
            alm_json(['ok' => false, 'message' => 'La unidad seleccionada no esta activa o no existe.'], 422);
        }
    }

    $preparedItems = [];
    foreach ($items as $item) {
        $productId = (int)($item['producto_id'] ?? 0);
        $cantidad = alm_float($item['cantidad'] ?? 0);

        if ($productId <= 0 || $cantidad <= 0) {
            alm_json(['ok' => false, 'message' => 'Hay items con producto o cantidad invalida.'], 422);
        }

        if ($salidaOriginId === 12) {
            $cantidad = alm_integer_quantity_or_fail($cantidad, 'En Contabilidad las salidas deben manejar cantidades enteras.');
        }

        $labelIds = [];
        if ($salidaOriginId === 12 && isset($item['label_ids']) && is_array($item['label_ids'])) {
            $labelIds = array_values(array_unique(array_filter(array_map('intval', $item['label_ids']), static function ($id) {
                return $id > 0;
            })));

            if ($labelIds && count($labelIds) !== (int)$cantidad) {
                alm_json(['ok' => false, 'message' => 'La cantidad de salida debe coincidir con las etiquetas seleccionadas.'], 422);
            }
        }

        $product = alm_fetch_one($conn, "
            SELECT
                p.clm_alm_producto_id AS id,
                p.clm_alm_producto_prec_unit AS precio,
                COALESCE(v.Stock_Actual, 0) AS stock
            FROM tb_alm_producto p
            LEFT JOIN vw_control_inventario v ON v.ID = p.clm_alm_producto_id
            WHERE p.clm_alm_producto_id = ?
              AND p.clm_alm_producto_idCATEGORIA <> 11
              AND UPPER(COALESCE(NULLIF(TRIM(p.clm_alm_producto_area_control), ''), 'ALMACEN')) = ?
              AND UPPER(COALESCE(NULLIF(TRIM(p.clm_alm_producto_tipo_control), ''), 'CONSUMIBLE')) = ?
            LIMIT 1
        ", 'iss', [$productId, $context['area_control'], $context['tipo_control']]);

        if (!$product) {
            alm_json(['ok' => false, 'message' => 'Uno de los productos no existe para el origen actual.'], 422);
        }

        $stock = (float)$product['stock'];
        if ($cantidad > $stock + 0.00001) {
            alm_json(['ok' => false, 'message' => 'La cantidad solicitada supera el stock disponible de uno de los productos.'], 422);
        }

        $precio = (float)($product['precio'] ?? 0);
        $preparedItems[] = [
            'producto_id' => $productId,
            'cantidad' => $cantidad,
            'precio' => $precio,
            'monto' => $cantidad * $precio,
            'label_ids' => $labelIds,
        ];
    }

    $userId = alm_user_id($conn);
    if ($userId <= 0) {
        alm_json(['ok' => false, 'message' => 'No se pudo identificar al usuario de sesion.'], 422);
    }

    $fecha = date('Y-m-d H:i:s');
    $responsable = alm_clean_text($_SESSION['usuario'] ?? 'Usuario', 120);
    $dni = alm_clean_text($_SESSION['DNI'] ?? '', 30);
    $serie = $context['serie_salida'];
    $espacio = $context['espacio_default'];
    $notaModulo = $context['nota_modulo'];
    $tipo = 'SALIDA';

    $conn->begin_transaction();

    $notaParams = [$fecha, $responsable, $notaModulo, $motivo, $placaId, $espacio, $entregado, $dni, $serie];
    $stmtNota = $conn->prepare("
        INSERT INTO tb_notas_salida
        (clm_nota_fecha, clm_nota_responsable, clm_nota_modulo, clm_nota_motivo,
         clm_nota_placa, clm_nota_espacio, clm_nota_proveedor, clm_nota_DNI, clm_nota_serie)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    alm_bind($stmtNota, 'ssssissss', $notaParams);
    $stmtNota->execute();
    $notaId = (int)$conn->insert_id;
    $stmtNota->close();

    $nota = alm_fetch_one($conn, 'SELECT clm_nota_sco FROM tb_notas_salida WHERE clm_nota_id = ?', 'i', [$notaId]);
    $notaCodigo = (string)($nota['clm_nota_sco'] ?? ($serie . '-' . str_pad((string)$notaId, 4, '0', STR_PAD_LEFT)));

    $stmtMov = $conn->prepare("
        INSERT INTO tb_alm_movimientos
        (clm_alm_mov_itmtable, clm_alm_mov_TIPO, clm_alm_mov_cantidad, clm_alm_mov_monto,
         clm_alm_mov_preciounitario, clm_alm_mov_fecha_registro, clm_alm_mov_OBSERVACION,
         clm_alm_mov_placa, clm_alm_mov_idNOTA, clm_alm_mov_orgn, clm_alm_mov_idPRODUCTO, clm_alm_mov_iduser)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $movId = 0;
    $consumedLabelCodes = [];
    foreach ($preparedItems as $index => $item) {
        $orden = $index + 1;
        $movParams = [
            $orden,
            $tipo,
            $item['cantidad'],
            $item['monto'],
            $item['precio'],
            $fecha,
            $motivo,
            $placaId,
            $notaId,
            $salidaOriginId,
            $item['producto_id'],
            $userId,
        ];
        alm_bind($stmtMov, 'isdddssiiiii', $movParams);
        $stmtMov->execute();
        $movId = (int)$conn->insert_id;

        if ($salidaOriginId === 12) {
            $consumedLabelCodes = array_merge(
                $consumedLabelCodes,
                alm_consumir_contabilidad_etiquetas($conn, (int)$item['producto_id'], $userId, (int)$item['cantidad'], $item['label_ids'] ?? [])
            );
        }
    }
    $stmtMov->close();

    $actaId = null;
    if ($salidaOriginId === 4) {
        $actaId = alm_save_rrhh_acta_uniformes($conn, $notaId, $userId, $payload, $preparedItems, $entregado);
    }
    if (isset($payload['mant_corr_id'])) {
        if ($salidaOriginId !== 1 || !$placaId || !filter_var($payload['mant_corr_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            throw new InvalidArgumentException('Origen o unidad incompatible con Mantenimiento.');
        }
        if (!defined('N360_LAYOUT')) define('N360_LAYOUT', true);
        require_once __DIR__ . '/../07_mantenimientocdn/includes/salida.php';
        mnt_enlazar_salida($conn, (int)$payload['mant_corr_id'], (int)$placaId, $notaId);
    }

    $conn->commit();

    alm_json([
        'ok' => true,
        'message' => 'Salida registrada correctamente.',
        'movimiento_id' => $movId,
        'nota_id' => $notaId,
        'nota_codigo' => $notaCodigo,
        'acta_id' => $actaId,
        'etiquetas_consumidas' => count($consumedLabelCodes),
        'etiquetas' => $consumedLabelCodes,
        'auto_pdf' => true,
        'pdf_params' => [
            'id_nota' => $notaId,
            'series' => $serie,
        ],
    ]);
}
