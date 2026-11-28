<?php
if (!defined('N360_BN')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/bn_resumen.php';

function n360_bn_save(mysqli $conn, array $file, array $sheet, int $userId): array
{
    $conn->begin_transaction();
    try {
        $metadata = $conn->prepare(
            'INSERT INTO tb_conta_bn_archivos
                (archivo_nombre, archivo_sha256, archivo_bytes, archivo_original, periodo_desde, periodo_hasta,
                 total_filas, total_movimientos, creado_por)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $blob = null;
            $totalRows = count($sheet['rows']);
            $metadata->bind_param(
                'ssibssiii',
                $file['nombre'], $file['sha256'], $file['bytes'], $blob, $sheet['desde'], $sheet['hasta'],
                $totalRows, $sheet['counts']['MOVIMIENTO'], $userId
            );
            for ($offset = 0; $offset < $file['bytes']; $offset += 65536) {
                if (!$metadata->send_long_data(3, substr($file['original'], $offset, 65536))) {
                    throw new RuntimeException('No se pudo enviar el archivo original.');
                }
            }
            $metadata->execute();
            $id = (int)$metadata->insert_id;
        } finally {
            $metadata->close();
        }

        $stored = $conn->execute_query(
            'SELECT OCTET_LENGTH(archivo_original) AS bytes, SHA2(archivo_original, 256) AS hash
             FROM tb_conta_bn_archivos WHERE id = ?', [$id]
        )->fetch_assoc();
        if (!$stored || (int)$stored['bytes'] !== $file['bytes'] || !hash_equals($file['sha256'], (string)$stored['hash'])) {
            throw new RuntimeException('La copia guardada no coincide con el Excel original.');
        }

        foreach (array_chunk($sheet['rows'], 100) as $batch) {
            $params = [];
            foreach ($batch as $row) {
                array_push(
                    $params, $id, $row['fila_excel'], $row['pagina_pdf'], $row['tipo_fila'], $row['codificacion'],
                    $row['nro_cheque'], $row['descripcion'], $row['cargos'], $row['abonos'], $row['saldos'], $row['dia']
                );
            }
            $values = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
            $conn->execute_query(
                'INSERT INTO tb_conta_bn_movimientos
                    (archivo_id, fila_excel, pagina_pdf, tipo_fila, codificacion, nro_cheque, descripcion, cargos, abonos, saldos, dia)
                 VALUES ' . $values, $params
            );
        }
        $conn->commit();
        return ['id' => $id, 'repetido' => false];
    } catch (Throwable $error) {
        $conn->rollback();
        if ($error instanceof mysqli_sql_exception && (int)$error->getCode() === 1062) {
            $existing = $conn->execute_query(
                'SELECT id FROM tb_conta_bn_archivos WHERE archivo_sha256 = ?', [$file['sha256']]
            )->fetch_assoc();
            if ($existing) {
                return ['id' => (int)$existing['id'], 'repetido' => true];
            }
        }
        throw $error;
    }
}

function n360_bn_monthly_counts(mysqli $conn, int $year): array
{
    $result = $conn->execute_query(
        'SELECT MONTH(periodo_desde) AS mes, COUNT(*) AS total
         FROM tb_conta_bn_archivos
         WHERE periodo_desde >= ? AND periodo_hasta <= ?
           AND MONTH(periodo_desde) = MONTH(periodo_hasta)
         GROUP BY MONTH(periodo_desde)', [$year . '-01-01', $year . '-12-31']
    );
    $counts = [];
    while ($month = $result->fetch_assoc()) {
        $counts[(int)$month['mes']] = (int)$month['total'];
    }
    return $counts;
}

function n360_bn_history(mysqli $conn, int $page, int $limit, array $period = []): array
{
    $where = $period ? ' WHERE a.periodo_desde >= ? AND a.periodo_hasta <= ?' : '';
    $count = (int)$conn->execute_query(
        'SELECT COUNT(*) FROM tb_conta_bn_archivos a' . $where, $period
    )->fetch_row()[0];
    $pages = max(1, (int)ceil($count / $limit));
    $page = min($page, $pages);
    $result = $conn->execute_query(
        'SELECT a.id, archivo_nombre, periodo_desde, periodo_hasta, total_filas, total_movimientos, a.creado_en,
                a.creado_por, u.usuario AS autor
         FROM tb_conta_bn_archivos a
         LEFT JOIN tb_usuarios u ON u.id_usuario = a.creado_por' . $where .
        ' ORDER BY a.id DESC LIMIT ? OFFSET ?', [...$period, $limit, ($page - 1) * $limit]
    );
    return ['rows' => $result->fetch_all(MYSQLI_ASSOC), 'page' => $page, 'pages' => $pages];
}

function n360_bn_saved_summary(mysqli $conn, int $id): array
{
    $result = $conn->execute_query(
        "SELECT d.dia, d.movimientos, d.cargos, d.abonos, saldo.saldos
         FROM (
             SELECT dia, COUNT(*) AS movimientos,
                    COALESCE(SUM(cargos), 0.00) AS cargos, COALESCE(SUM(abonos), 0.00) AS abonos,
                    MAX(CASE WHEN saldos IS NOT NULL THEN fila_excel END) AS fila_saldo
             FROM tb_conta_bn_movimientos
             WHERE archivo_id = ? AND tipo_fila = 'MOVIMIENTO' AND dia IS NOT NULL
             GROUP BY dia
         ) d
         LEFT JOIN tb_conta_bn_movimientos saldo ON saldo.archivo_id = ? AND saldo.fila_excel = d.fila_saldo
         ORDER BY d.dia",
        [$id, $id]
    );
    return n360_bn_statement_summary($result->fetch_all(MYSQLI_ASSOC));
}

function n360_bn_file_info(mysqli $conn, int $id): ?array
{
    return $conn->execute_query(
        'SELECT id, archivo_nombre, total_filas, total_movimientos FROM tb_conta_bn_archivos WHERE id = ?', [$id]
    )->fetch_assoc();
}

function n360_bn_original(mysqli $conn, int $id): ?array
{
    $file = $conn->execute_query(
        'SELECT archivo_nombre, archivo_original, archivo_bytes, archivo_sha256 FROM tb_conta_bn_archivos WHERE id = ?', [$id]
    )->fetch_assoc();
    if ($file && (strlen($file['archivo_original']) !== (int)$file['archivo_bytes']
        || !hash_equals($file['archivo_sha256'], hash('sha256', $file['archivo_original'])))) {
        throw new RuntimeException('El Excel guardado no superó la comprobación de integridad.');
    }
    return $file;
}
