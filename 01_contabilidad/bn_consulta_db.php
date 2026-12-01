<?php
if (!defined('N360_BN')) {
    http_response_code(404);
    exit;
}

const N360_BN_GRID_TYPES = [
    'fila_excel' => 'entero', 'dia' => 'fecha', 'tipo_fila' => 'texto', 'pagina_pdf' => 'entero',
    'codificacion' => 'texto', 'nro_cheque' => 'texto', 'descripcion' => 'texto',
    'cargos' => 'importe', 'abonos' => 'importe', 'saldos' => 'importe',
    'peajes' => 'texto', 'archivo_nombre' => 'texto',
];

function n360_bn_peajes_ready(mysqli $conn): bool
{
    try {
        $conn->query('SELECT codificacion FROM tb_conta_bn_combinaciones_peajes LIMIT 0')->free();
        return true;
    } catch (mysqli_sql_exception $error) {
        if ((int)$error->getCode() !== 1146) {
            throw $error;
        }
        return false;
    }
}

function n360_bn_previous_peajes(mysqli $conn, int $page): array
{
    try {
        $rows = $conn->execute_query(
            'SELECT codificacion AS codigo FROM tb_conta_bn_codificaciones_peajes
             WHERE activo = 1 ORDER BY codificacion LIMIT 31 OFFSET ?', [($page - 1) * 30]
        )->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $error) {
        if ((int)$error->getCode() !== 1146) {
            throw $error;
        }
        $rows = [];
    }
    return ['rows' => array_slice($rows, 0, 30), 'next' => count($rows) > 30];
}

function n360_bn_peajes_join(bool $activeOnly = false): string
{
    return " LEFT JOIN tb_conta_bn_combinaciones_peajes p
             ON p.codificacion = BINARY m.codificacion
            AND p.tiene_cheque = (m.nro_cheque IS NOT NULL)
            AND p.nro_cheque = COALESCE(BINARY m.nro_cheque, '')
            AND p.tiene_abono = (m.abonos IS NOT NULL)
            AND p.abonos = COALESCE(m.abonos, 0.00)" . ($activeOnly ? ' AND p.activo = 1' : '');
}

function n360_bn_peajes_conditions(array $filters): array
{
    $conditions = [];
    $params = [];
    foreach (['codigo_buscar' => 'codificacion', 'cheque_buscar' => 'nro_cheque'] as $key => $column) {
        if (($filters[$key] ?? '') !== '') {
            $conditions[] = "m.$column LIKE ? ESCAPE '!'";
            $params[] = n360_bn_like($filters[$key]);
        }
    }
    if (($filters['codigo_revision'] ?? '') !== '') {
        if (strlen($filters['codigo_revision']) > 255 || !preg_match('//u', $filters['codigo_revision'])) {
            throw new InvalidArgumentException('Selecciona un código válido para la revisión.');
        }
        $conditions[] = 'BINARY m.codificacion = ?';
        $params[] = $filters['codigo_revision'];
    }

    $bounds = [];
    foreach (['abono_exacto' => '=', 'abono_desde' => '>=', 'abono_hasta' => '<='] as $key => $operator) {
        $amount = str_replace(',', '.', $filters[$key] ?? '');
        if ($amount === '') {
            continue;
        }
        if (!n360_bn_grid_value('importe', $amount)) {
            throw new InvalidArgumentException('Ingresa un monto de abonos con hasta dos decimales.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $sign = str_starts_with($amount, '-') ? -1 : 1;
        $bounds[$key] = (int)$whole * 100 + $sign * (int)str_pad($fraction, 2, '0');
        $conditions[] = "m.abonos $operator CAST(? AS DECIMAL(18,2))";
        $params[] = $amount;
    }
    if (isset($bounds['abono_desde'], $bounds['abono_hasta']) && $bounds['abono_desde'] > $bounds['abono_hasta']) {
        throw new InvalidArgumentException('En Abonos, el monto Desde debe ser menor o igual que Hasta.');
    }
    return [$conditions, $params];
}

function n360_bn_find_codes(mysqli $conn, array $conditions, array $params, int $page): array
{
    $where = $conditions ? ' AND ' . implode(' AND ', $conditions) : '';
    $rows = $conn->execute_query(
        "SELECT DISTINCT BINARY m.codificacion AS codigo, BINARY m.nro_cheque AS nro_cheque,
                         m.abonos, COALESCE(p.activo, 0) AS activo
         FROM tb_conta_bn_movimientos m" . n360_bn_peajes_join() .
        " WHERE m.tipo_fila = 'MOVIMIENTO' AND m.codificacion IS NOT NULL AND m.codificacion <> ''" .
        $where . ' ORDER BY activo DESC, codigo, nro_cheque, abonos LIMIT 31 OFFSET ?', [...$params, ($page - 1) * 30]
    )->fetch_all(MYSQLI_ASSOC);
    return ['rows' => array_slice($rows, 0, 30), 'next' => count($rows) > 30];
}

function n360_bn_set_peajes(mysqli $conn, array $combination, bool $enabled, int $userId): void
{
    $code = $combination['codigo'] ?? null;
    $cheque = $combination['nro_cheque'] ?? null;
    $abono = $combination['abonos'] ?? null;
    if (!is_string($code) || $code === '' || strlen($code) > 255 || !preg_match('//u', $code)
        || !array_key_exists('nro_cheque', $combination) || !array_key_exists('abonos', $combination)
        || ($cheque !== null && (!is_string($cheque) || strlen($cheque) > 255 || !preg_match('//u', $cheque)))
        || ($abono !== null && !n360_bn_grid_value('importe', $abono))) {
        throw new InvalidArgumentException('Selecciona una combinación válida de codificación, cheque y abonos.');
    }
    // Los indicadores distinguen NULL de un cheque vacío o de un abono de cero.
    $key = [$code, (int)($cheque !== null), $cheque ?? '', (int)($abono !== null), $abono ?? '0.00'];
    $match = 'codificacion = ? AND tiene_cheque = ? AND nro_cheque = ?
              AND tiene_abono = ? AND abonos = CAST(? AS DECIMAL(18,2))';
    if (!$enabled) {
        $conn->execute_query(
            'UPDATE tb_conta_bn_combinaciones_peajes
             SET activo = 0, actualizado_por = ?, actualizado_en = NOW()
             WHERE ' . $match . ' AND activo = 1', [$userId, ...$key]
        );
        return;
    }
    $conn->execute_query(
        "INSERT INTO tb_conta_bn_combinaciones_peajes
             (codificacion, tiene_cheque, nro_cheque, tiene_abono, abonos, activo, creado_por, actualizado_por)
         SELECT ?, ?, ?, ?, CAST(? AS DECIMAL(18,2)), 1, ?, ?
         WHERE EXISTS (
             SELECT 1 FROM tb_conta_bn_movimientos
             WHERE tipo_fila = 'MOVIMIENTO' AND BINARY codificacion = ?
               AND (BINARY nro_cheque) <=> ? AND abonos <=> CAST(? AS DECIMAL(18,2))
         )
         ON DUPLICATE KEY UPDATE activo = 1, actualizado_por = VALUES(actualizado_por), actualizado_en = NOW()",
        [...$key, $userId, $userId, $code, $cheque, $abono]
    );
    if ($conn->affected_rows === 0 && !$conn->execute_query(
        'SELECT 1 FROM tb_conta_bn_combinaciones_peajes WHERE ' . $match . ' AND activo = 1', $key
    )->fetch_row()) {
        throw new InvalidArgumentException('La combinación no figura en los movimientos importados.');
    }
}

function n360_bn_overlaps(array $archives, array $period): array
{
    // Los archivos llegan en orden por inicio. El extremo más lejano identifica el siguiente solape.
    $overlaps = [];
    $furthestId = null;
    $furthestEnd = '';
    foreach ($archives as $archive) {
        $id = (int)$archive['id'];
        $start = $period ? max($archive['periodo_desde'], $period[0]) : $archive['periodo_desde'];
        $end = $period ? min($archive['periodo_hasta'], $period[1]) : $archive['periodo_hasta'];
        if ($start <= $furthestEnd) {
            $overlaps[$id] = true;
            $overlaps[$furthestId] = true;
        }
        if ($end > $furthestEnd) {
            $furthestEnd = $end;
            $furthestId = $id;
        }
    }
    return $overlaps;
}

function n360_bn_consolidation(mysqli $conn, array $period, array $chosen): array
{
    $where = $period ? ' WHERE periodo_hasta >= ? AND periodo_desde <= ?' : '';
    $archives = $conn->execute_query(
        'SELECT id, archivo_nombre, periodo_desde, periodo_hasta FROM tb_conta_bn_archivos' .
        $where . ' ORDER BY periodo_desde, periodo_hasta, id', $period
    )->fetch_all(MYSQLI_ASSOC);
    $overlaps = n360_bn_overlaps($archives, $period);
    $chosenKeys = array_fill_keys($chosen, true);
    $selected = $included = $includedArchives = $options = [];
    foreach ($archives as $archive) {
        $id = (int)$archive['id'];
        if (isset($overlaps[$id])) {
            $options[] = $archive;
            if (!isset($chosenKeys[$id])) {
                continue;
            }
            $selected[] = $archive;
        }
        $included[] = $id;
        $includedArchives[] = $archive;
    }
    return [
        'included' => $included, 'options' => $options, 'selected' => array_column($selected, 'id'),
        'includedArchives' => $includedArchives,
        'selectedOverlap' => n360_bn_overlaps($selected, $period) !== [],
    ];
}

function n360_bn_grid_scope(?int $fileId, array $period, array $included, bool $peajesReady): array
{
    $from = ' FROM tb_conta_bn_movimientos m JOIN tb_conta_bn_archivos a ON a.id = m.archivo_id';
    if ($peajesReady) {
        $from .= n360_bn_peajes_join(true);
    }
    $conditions = [];
    $params = [];
    if ($fileId !== null) {
        $conditions[] = 'm.archivo_id = ?';
        $params[] = $fileId;
    } else {
        $conditions[] = "m.tipo_fila = 'MOVIMIENTO' AND m.dia IS NOT NULL";
        if ($period) {
            $conditions[] = 'm.dia BETWEEN ? AND ?';
            array_push($params, ...$period);
        }
        // Solo contiene identificadores enteros procedentes del catálogo de archivos del alcance.
        $conditions[] = $included ? 'm.archivo_id IN (' . implode(',', array_map('intval', $included)) . ')' : '1 = 0';
    }
    return ['from' => $from, 'conditions' => $conditions, 'params' => $params, 'ready' => $peajesReady, 'individual' => $fileId !== null];
}

function n360_bn_peajes_report_key(array $period, array $selection): string
{
    $ids = array_unique(array_map('intval', [...$selection['included'], ...array_column($selection['options'], 'id')]));
    sort($ids, SORT_NUMERIC);
    return hash('sha256', json_encode([$period, $ids]));
}

function n360_bn_peajes_report(mysqli $conn, array $period, array $selection): array
{
    $scope = n360_bn_grid_scope(null, $period, $selection['included'], true);
    $scope['conditions'][] = 'p.codificacion IS NOT NULL';
    [$where, $params] = n360_bn_grid_filter_sql($scope, ['filters' => []]);
    $rows = $conn->execute_query(
        'SELECT m.dia, m.codificacion, m.nro_cheque, m.descripcion, m.cargos, m.abonos, m.fila_excel,
                m.archivo_id, a.archivo_nombre' . $scope['from'] . $where . ' ORDER BY m.dia, m.archivo_id, m.fila_excel',
        $params
    )->fetch_all(MYSQLI_ASSOC);

    $groups = $files = [];
    foreach ($rows as $row) {
        $key = serialize([$row['codificacion'], $row['nro_cheque'], $row['abonos']]);
        $groups[$key] ??= [
            'codificacion' => $row['codificacion'], 'nro_cheque' => $row['nro_cheque'],
            'abono_configurado' => $row['abonos'], 'movimientos' => 0,
            'cargos' => [0, 0], 'abonos' => [0, 0],
        ];
        ++$groups[$key]['movimientos'];
        n360_bn_add_amount($groups[$key]['cargos'], $row['cargos']);
        n360_bn_add_amount($groups[$key]['abonos'], $row['abonos']);
        $files[$row['archivo_id']] = true;
    }
    $summary = [];
    foreach ($groups as $group) {
        $group['cargos'] = n360_bn_amount_string($group['cargos']);
        $group['abonos'] = n360_bn_amount_string($group['abonos']);
        $summary[] = $group;
    }
    return [
        'desde' => $period[0], 'hasta' => $period[1], 'detalle' => $rows, 'resumen' => $summary,
        'total' => n360_bn_statement_summary($summary)['total'],
        'archivos' => count($files), 'solapes' => $selection['selectedOverlap'],
    ];
}

function n360_bn_grid_expression(string $column, bool $ready): string
{
    if ($column === 'archivo_nombre') {
        return 'a.archivo_nombre';
    }
    if ($column === 'peajes') {
        $label = $ready ? "CASE WHEN p.codificacion IS NOT NULL THEN 'Peajes' ELSE 'Sin asignar' END" : "'Sin asignar'";
        return "CASE WHEN m.tipo_fila = 'MOVIMIENTO' THEN $label END";
    }
    return $column === 'codificacion' ? 'BINARY m.codificacion' : 'm.' . $column;
}

function n360_bn_like(string $value): string
{
    return '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

function n360_bn_grid_value(string $type, $value): bool
{
    if (!is_string($value) || !preg_match('//u', $value)) {
        return false;
    }
    return match ($type) {
        'entero' => (bool)preg_match('/\A[0-9]{1,10}\z/D', $value),
        'importe' => (bool)preg_match('/\A-?[0-9]{1,16}(?:\.[0-9]{1,2})?\z/D', $value),
        'fecha' => (bool)preg_match('/\A([1-9]\d{3})-(\d{2})-(\d{2})\z/D', $value, $date)
            && checkdate((int)$date[2], (int)$date[3], (int)$date[1]),
        default => strlen($value) <= 65535,
    };
}

function n360_bn_clean_grid(array $raw, bool $individual): array
{
    $filters = [];
    foreach (N360_BN_GRID_TYPES as $column => $type) {
        if ($individual && $column === 'archivo_nombre') {
            continue;
        }
        $filter = $raw['filters'][$column] ?? null;
        if (!is_array($filter)) {
            continue;
        }
        $values = is_array($filter['values'] ?? null) ? $filter['values'] : [];
        if (count($values) > 1000) {
            throw new InvalidArgumentException('Reduce la selección de valores o usa un rango para filtrar la columna.');
        }
        $unique = [];
        foreach ($values as $value) {
            if ($value === null || n360_bn_grid_value($type, $value)) {
                $unique[serialize($value)] = $value;
            }
        }
        $values = array_values($unique);
        if ($values) {
            $filters[$column]['values'] = $values;
        }
        if ($type !== 'texto') {
            foreach (['min', 'max'] as $limit) {
                $value = $filter[$limit] ?? '';
                if ($value === '') {
                    continue;
                }
                if (!n360_bn_grid_value($type, $value)) {
                    throw new InvalidArgumentException('Ingresa un rango válido para la columna.');
                }
                $filters[$column][$limit] = $value;
            }
        }
    }
    $column = $raw['sort']['column'] ?? null;
    $direction = $raw['sort']['direction'] ?? null;
    $sort = is_string($column) && isset(N360_BN_GRID_TYPES[$column])
        && (!$individual || $column !== 'archivo_nombre') && in_array($direction, ['asc', 'desc'], true)
        ? ['column' => $column, 'direction' => $direction] : [];
    return ['filters' => $filters, 'sort' => $sort];
}

function n360_bn_grid_filter_sql(array $scope, array $grid, ?string $except = null): array
{
    $conditions = $scope['conditions'];
    $params = $scope['params'];
    foreach ($grid['filters'] as $column => $filter) {
        if ($column === $except) {
            continue;
        }
        $sql = n360_bn_grid_expression($column, $scope['ready']);
        $parameter = match (N360_BN_GRID_TYPES[$column]) {
            'importe' => 'CAST(? AS DECIMAL(18,2))', 'entero' => 'CAST(? AS UNSIGNED)',
            'fecha' => 'CAST(? AS DATE)', default => '?',
        };
        $values = $filter['values'] ?? [];
        if ($values) {
            $clauses = [];
            if (in_array(null, $values, true)) {
                $clauses[] = "$sql IS NULL";
            }
            $values = array_values(array_filter($values, static fn($value) => $value !== null));
            if ($values) {
                $clauses[] = "$sql IN (" . implode(',', array_fill(0, count($values), $parameter)) . ')';
                array_push($params, ...$values);
            }
            $conditions[] = '(' . implode(' OR ', $clauses) . ')';
        }
        foreach (['min' => '>=', 'max' => '<='] as $bound => $operator) {
            if (isset($filter[$bound])) {
                $conditions[] = "$sql $operator $parameter";
                $params[] = $filter[$bound];
            }
        }
    }
    return [' WHERE ' . implode(' AND ', $conditions), $params];
}

function n360_bn_grid_values(mysqli $conn, array $scope, array $grid, string $column, string $search, int $page): array
{
    if (!isset(N360_BN_GRID_TYPES[$column]) || ($scope['individual'] && $column === 'archivo_nombre')) {
        throw new InvalidArgumentException('El encabezado solicitado no es válido.');
    }
    [$where, $params] = n360_bn_grid_filter_sql($scope, $grid, $column);
    $expr = n360_bn_grid_expression($column, $scope['ready']);
    if ($search !== '') {
        $display = match ($column) {
            'dia' => "CONCAT($expr, ' ', DATE_FORMAT($expr, '%d/%m/%Y'))",
            'tipo_fila' => "CONCAT($expr, ' ', REPLACE($expr, '_', ' '))",
            default => "CAST($expr AS CHAR)",
        };
        $where .= " AND $display LIKE ? ESCAPE '!'";
        $params[] = n360_bn_like($search);
    }
    $rows = $conn->execute_query(
        "SELECT DISTINCT $expr AS valor" . $scope['from'] . $where . ' ORDER BY valor LIMIT 51 OFFSET ?',
        [...$params, ($page - 1) * 50]
    )->fetch_all(MYSQLI_ASSOC);
    $values = array_map(static fn($row) => $row['valor'] === null ? null : (string)$row['valor'], array_slice($rows, 0, 50));
    return ['values' => $values, 'next' => count($rows) > 50];
}

function n360_bn_grid_detail(mysqli $conn, array $scope, array $grid, int $page): array
{
    [$where, $params] = n360_bn_grid_filter_sql($scope, $grid);
    $sql = $scope['from'] . $where;
    $count = (int)$conn->execute_query('SELECT COUNT(*)' . $sql, $params)->fetch_row()[0];
    $pages = max(1, (int)ceil($count / 50));
    $page = min($page, $pages);
    $order = $scope['individual'] ? 'm.fila_excel' : 'm.dia, m.archivo_id, m.fila_excel';
    if ($grid['sort']) {
        $order = n360_bn_grid_expression($grid['sort']['column'], $scope['ready']) . ' ' .
            strtoupper($grid['sort']['direction']) . ', ' . $order;
    }
    $peajes = n360_bn_grid_expression('peajes', $scope['ready']);
    $rows = $conn->execute_query(
        "SELECT m.fila_excel, m.pagina_pdf, m.tipo_fila, m.codificacion, m.nro_cheque, m.descripcion,
                m.cargos, m.abonos, m.saldos, m.dia, a.archivo_nombre, a.id AS archivo_id, $peajes AS peajes" .
        $sql . ' ORDER BY ' . $order . ' LIMIT 50 OFFSET ?', [...$params, ($page - 1) * 50]
    )->fetch_all(MYSQLI_ASSOC);
    return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'count' => $count];
}

function n360_bn_consolidated_summary(mysqli $conn, array $scope, string $mode): array
{
    $bucket = match ($mode) {
        'anio' => 'LEFT(m.dia, 7)', 'todos' => 'LEFT(m.dia, 4)', default => 'm.dia',
    };
    [$where, $params] = n360_bn_grid_filter_sql($scope, ['filters' => []]);
    $rows = $conn->execute_query(
        "SELECT $bucket AS dia, COUNT(*) AS movimientos, COALESCE(SUM(m.cargos), 0.00) AS cargos,
                COALESCE(SUM(m.abonos), 0.00) AS abonos" . $scope['from'] . $where . " GROUP BY $bucket ORDER BY dia",
        $params
    )->fetch_all(MYSQLI_ASSOC);
    return n360_bn_statement_summary($rows);
}
