<?php
if (!defined('N360_PEAJES')) {
    http_response_code(404);
    exit;
}

const PJE_IMPORT_COLUMNS = [
    'AÑO' => 'AÑO|ANIO|YEAR', 'MES' => 'MES', 'RUC' => 'RUC',
    'TIPOCP' => 'TIPO CP|TIPO COMPROBANTE|TIPO DE COMPROBANTE|COMPROBANTE',
    'FECHA' => 'FECHA|FEC|DATE', 'NFACTURA' => 'N° FACTURA|N FACT|NUM FACTURA|FACTURA',
    'SERIE' => 'SERIE', 'NUMERO' => 'NUMERO|NRO|NUM', 'MONEDA' => 'MONEDA|MND|CURRENCY',
    'TC' => 'TC|TIPO CAMBIO|T CAMBIO', 'BASENOGRAVSOLES' => 'BASE NO GRAV. SOLES|BASE NO GRAV|BASE NOGRAV|BASE|BASE NO GRAVADA',
    'IMPORTE' => 'IMPORTE|SUBTOTAL|IMP', 'IGV' => 'IGV|IVA', 'TSD' => 'TSD',
    'TOTAL' => 'TOTAL|MONTO TOTAL|TOTAL S', 'APLICA_RETENCION' => 'APLICA RETENCION|RETENCION',
    'CODIGO_TIPOCOMPRA' => 'CODIGO TIPO COMPRA|TIPOCOMPRA|COD TIPOCOMPRA', 'CUENTA' => 'CUENTA',
    'IGV2' => 'IGV2', 'GLOSA' => 'GLOSA|DESCRIPCION|DETALLE', 'CODIGO' => 'CODIGO',
    'DETRACCION' => 'DETRACCION|DETRAC|DT', 'codTN1' => 'COD T.N° 1|COD TN1|TN1',
    'codTN2' => 'COD T.N° 2|COD TN2|TN2', 'NRO_PLACA' => 'NRO PLACA|PLACA|N PLACA',
    'CLASIFICACION' => 'CLASIFICACION|CLASE', 'CONTAR' => 'CONTAR|COUNT',
    'FORMULA' => 'FORMULA', 'VALIDACION' => 'VALIDACION|VALIDA|VALIDADO 1|VALIDADO',
    'GRUPO' => 'GRUPO|ESTADO', 'ESTACION_PEAJE' => 'ESTACION DE PEAJE|ESTACION|PEAJE|PROCESO',
    'RUTADOC' => 'COLUMNA2|RUTA|RUTA DEL DOCUMENTO', 'ULFILTRO' => 'ULTIMO FILTRO|UL. FILTRO|COMPROBACION',
    'EVALIDACION' => 'E.VALIDACION|EVALUACION DE VALIDACION', 'DECLARACION' => 'CODSISTEMAADN|DECLARACION COD',
    'FECHA_REGISTRO' => 'FECHA REGISTRO|FECHA DE REGISTRO|FEC REGISTRO',
    'DIA_REGISTRO' => 'DIA REGISTRO|DIA DE REGISTRO', 'USUARIO' => 'USUARIO|USER',
    'SERIE_REFERENCIA' => 'SERIE FACTURA REFERENCIA|COLUMNA PARA SERIE DE FACTURA REFERENCIA',
    'NUMERO_REFERENCIA' => 'NUMERO FACTURA REFERENCIA|COLUMNA DE NUMERO DE FACTURA REFERENCIA',
];
const PJE_IMPORT_AMOUNTS = ['BASENOGRAVSOLES', 'IMPORTE', 'IGV', 'TSD', 'TOTAL', 'DETRACCION'];

function pje_import_header_key(string $text): string {
    $text = strtr(mb_strtoupper($text, 'UTF-8'), ['Á'=>'A', 'É'=>'E', 'Í'=>'I', 'Ó'=>'O', 'Ú'=>'U', 'Ñ'=>'N']);
    return preg_replace('/[^A-Z0-9]/', '', $text);
}

function pje_import_map(array $cells): array {
    static $aliases;
    if ($aliases === null) {
        $aliases = [];
        foreach (PJE_IMPORT_COLUMNS as $field => $headers) {
            foreach (array_merge([$field, 'clm_pje_' . $field], explode('|', $headers)) as $header) {
                $aliases[pje_import_header_key($header)] = $field;
            }
        }
    }
    $map = [];
    foreach ($cells as $column => $label) {
        $field = $aliases[pje_import_header_key($label)] ?? null;
        if ($field !== null) {
            $map[$field] ??= $column;
        }
    }
    return $map;
}

function pje_import_date(string $text, bool $date1904): ?string {
    if (is_numeric($text) && (float)$text >= ($date1904 ? 0 : 1) && (float)$text < 2957000) {
        return gmdate('Y-m-d', ((int)$text - ($date1904 ? 24107 : 25569)) * 86400);
    }
    foreach (['Y-m-d', 'Y-m-d H:i:s', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y'] as $format) {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $text);
        if ($date && $date->format($format) === $text) {
            return $date->format('Y-m-d');
        }
    }
    return null;
}

function pje_import_document(string $series, string $number, string $label = ''): ?array {
    if (($series === '' || $number === '') && preg_match('/\A\s*([A-Z0-9]+)\s*-\s*([0-9]+)\s*\z/iD', $label, $parts)) {
        [, $series, $number] = $parts;
    }
    $series = strtoupper(trim($series));
    $number = trim($number);
    return preg_match('/\A[A-Z0-9]{1,49}\z/D', $series) && preg_match('/\A[0-9]{1,49}\z/D', $number)
        && strlen($series . '-' . $number) <= 50 ? [$series, $number] : null;
}

function pje_import_identity(string $ruc, int $type, array $parts): string {
    return $ruc . '|' . $type . '|' . $parts[0] . '|' . (ltrim($parts[1], '0') ?: '0');
}

function pje_import_plate(string $plate): string {
    return preg_replace('/[\s-]+/', '', strtoupper(trim($plate)));
}

function pje_import_amount(string $raw): string {
    if (!is_numeric($raw) && preg_match('/\A[+-]?\d+,\d{1,2}\z/D', $raw)) {
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw) || !is_finite((float)$raw) || abs(round((float)$raw, 2)) >= 100000000) {
        throw new InvalidArgumentException('Hay un importe fuera de rango o no numérico.');
    }
    return number_format((float)$raw, 2, '.', '');
}

function pje_import_row(array $values, array $map, bool $date1904): array {
    $row = [];
    foreach ($map as $field => $column) {
        if (isset($values[$column]) && trim($values[$column]) !== '') {
            $row[$field] = trim($values[$column]);
        }
    }
    $date = pje_import_date($row['FECHA'] ?? '', $date1904);
    $ruc = $row['RUC'] ?? '';
    $type = $row['TIPOCP'] ?? '';
    if (!preg_match('/\A\d{11}\z/D', $ruc) || !preg_match('/\A\d{1,2}\z/D', $type) || (int)$type <= 0 || !$date) {
        throw new InvalidArgumentException('Revisa el RUC, el tipo de comprobante y la fecha de emisión.');
    }
    $parts = pje_import_document($row['SERIE'] ?? '', $row['NUMERO'] ?? '', $row['NFACTURA'] ?? '');
    if ($parts === null) {
        throw new InvalidArgumentException('Indica una serie y número de comprobante válidos.');
    }
    $label = pje_import_document('', '', $row['NFACTURA'] ?? '');
    if (!empty($row['NFACTURA']) && ($label === null || pje_import_identity($ruc, (int)$type, $parts) !== pje_import_identity($ruc, (int)$type, $label))) {
        throw new InvalidArgumentException('El número de comprobante no coincide con su serie y número.');
    }
    [$row['SERIE'], $row['NUMERO']] = $parts;
    $row['RUC'] = $ruc;
    $row['TIPOCP'] = (int)$type;
    $row['NFACTURA'] = implode('-', $parts);
    $row['FECHA'] = $date;
    $row['AÑO'] ??= (int)substr($date, 0, 4);
    $row['MES'] ??= (int)substr($date, 5, 2);
    if (!preg_match('/\A\d{4}\z/D', (string)$row['AÑO']) || !preg_match('/\A\d{1,2}\z/D', (string)$row['MES'])
        || (int)$row['MES'] < 1 || (int)$row['MES'] > 12) {
        throw new InvalidArgumentException('El año o mes de registro no es válido.');
    }
    if (isset($row['FECHA_REGISTRO'])) {
        $row['FECHA_REGISTRO'] = pje_import_date($row['FECHA_REGISTRO'], $date1904);
        if (!$row['FECHA_REGISTRO']) {
            throw new InvalidArgumentException('La fecha de registro no es válida.');
        }
    }
    if (isset($row['NRO_PLACA'])) {
        $row['NRO_PLACA'] = strtoupper($row['NRO_PLACA']);
    }
    foreach (PJE_IMPORT_AMOUNTS as $field) {
        if (isset($row[$field])) {
            $row[$field] = pje_import_amount($row[$field]);
        }
    }
    if (in_array($row['TIPOCP'], [7, 8], true)) {
        $reference = pje_import_document($row['SERIE_REFERENCIA'] ?? '', $row['NUMERO_REFERENCIA'] ?? '');
        if ($reference === null) {
            throw new InvalidArgumentException('La nota necesita serie y número de la factura de referencia.');
        }
        [$row['SERIE_REFERENCIA'], $row['NUMERO_REFERENCIA']] = $reference;
        if (($row['NRO_PLACA'] ?? '') === '0') {
            unset($row['NRO_PLACA']);
        }
        $sign = $row['TIPOCP'] === 7 ? -1 : 1;
        if (!isset($row['TOTAL']) || $sign * (float)$row['TOTAL'] < 0 || $sign * (float)($row['DETRACCION'] ?? 0) < 0) {
            throw new InvalidArgumentException('Revisa el signo del total y de la detracción de la nota.');
        }
    } elseif (isset($row['SERIE_REFERENCIA']) || isset($row['NUMERO_REFERENCIA'])) {
        throw new InvalidArgumentException('Las columnas de referencia se usan en notas de crédito o débito.');
    }
    return $row;
}

function pje_import_issue(array &$report, bool $blocking, int $line, string $message): void {
    $key = $blocking ? 'errors' : 'warnings';
    $report[$key]++;
    if (count($report[$key . 'List']) < 100) {
        $report[$key . 'List'][] = ['line' => $line, 'message' => $message];
    }
}

function pje_import_read(string $path, string $sheet): array {
    require_once __DIR__ . '/peajes_importar_xlsx.php';
    $report = ['errors' => 0, 'warnings' => 0, 'errorsList' => [], 'warningsList' => [],
        'rows' => 0, 'documents' => 0, 'grouped' => 0, 'notes' => 0, 'total' => 0, 'detraccion' => 0, 'sample' => []];
    $map = [];
    $rows = [];
    $noteSample = [];
    $header = false;
    $required = ['RUC', 'TIPOCP', 'FECHA'];
    foreach (pje_import_xlsx_rows($path, $sheet) as $line => [$values, $errors, $date1904]) {
        if ($line <= 2) {
            $candidate = pje_import_map($values);
            if (!array_diff($required, array_keys($candidate)) &&
                (isset($candidate['NFACTURA']) || isset($candidate['SERIE'], $candidate['NUMERO']))) {
                $map += $candidate;
                $header = true;
                continue;
            }
        }
        if (!$header && $line >= 2) {
            throw new InvalidArgumentException('La hoja necesita los encabezados RUC, tipo de comprobante, fecha y número de comprobante.');
        }
        if (!$header || (!array_intersect($map, array_keys($values)) && !array_intersect($map, array_keys($errors)))) {
            continue;
        }
        if (++$report['rows'] > 50000) {
            throw new InvalidArgumentException('La hoja supera 50,000 filas. Divide la carga en archivos más pequeños.');
        }
        try {
            if (array_intersect($map, array_keys($errors))) {
                throw new InvalidArgumentException('El Excel tiene celdas con errores o fórmulas sin valor guardado.');
            }
            $row = pje_import_row($values, $map, $date1904);
            $rows[$line] = $row;
            $report['total'] += (int)round((float)($row['TOTAL'] ?? 0) * 100);
            $report['detraccion'] += (int)round((float)($row['DETRACCION'] ?? 0) * 100);
            $isNote = isset($row['SERIE_REFERENCIA']);
            if (($isNote && count($noteSample) < 10) || (!$isNote && count($report['sample']) < 30)) {
                $preview = [
                    'line' => $line, 'ruc' => $row['RUC'], 'type' => sprintf('%02d', $row['TIPOCP']),
                    'date' => $row['FECHA'], 'number' => $row['NFACTURA'], 'plate' => $row['NRO_PLACA'] ?? '',
                    'total' => $row['TOTAL'] ?? '', 'detraccion' => $row['DETRACCION'] ?? '',
                    'reference' => isset($row['SERIE_REFERENCIA']) ? $row['SERIE_REFERENCIA'] . '-' . $row['NUMERO_REFERENCIA'] : '',
                ];
                if ($isNote) {
                    $noteSample[] = $preview;
                } else {
                    $report['sample'][] = $preview;
                }
            }
        } catch (InvalidArgumentException $e) {
            pje_import_issue($report, true, $line, $e->getMessage());
        }
    }
    if (!$report['rows']) {
        throw new InvalidArgumentException('La hoja no contiene filas de peajes.');
    }
    $report['sample'] = array_merge($report['sample'], $noteSample);
    return [$rows, $report];
}

function pje_import_db_documents(mysqli $conn, array $rucs, array $wanted): array {
    if (!$rucs) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($rucs), '?'));
    $stmt = $conn->prepare("SELECT DISTINCT clm_pje_RUC, clm_pje_TIPOCP, clm_pje_SERIE, clm_pje_NUMERO, clm_pje_NFACTURA
        FROM tb_peajes WHERE clm_pje_RUC IN ($placeholders)");
    try {
        pje_bind_params($stmt, str_repeat('s', count($rucs)), $rucs);
        $stmt->execute();
        $stmt->bind_result($ruc, $type, $series, $number, $label);
        $found = [];
        while ($stmt->fetch()) {
            foreach ([pje_import_document('', '', (string)$label),
                pje_import_document((string)$series, (string)$number)] as $parts) {
                if ($parts !== null) {
                    $key = pje_import_identity((string)$ruc, (int)$type, $parts);
                    if (isset($wanted[$key])) {
                        $found[$key] = true;
                    }
                }
            }
        }
        return $found;
    } finally {
        $stmt->close();
    }
}

function pje_import_validate(mysqli $conn, array $rows, array &$report, bool $allowGrouped): void {
    $groups = [];
    $rucs = [];
    $refs = [];
    foreach ($rows as $line => $row) {
        $key = pje_import_identity($row['RUC'], $row['TIPOCP'], [$row['SERIE'], $row['NUMERO']]);
        $groups[$key][] = $line;
        $rucs[$row['RUC']] = $row['RUC'];
        if (isset($row['SERIE_REFERENCIA'])) {
            $report['notes']++;
            $refs[$line] = pje_import_identity($row['RUC'], 1, [$row['SERIE_REFERENCIA'], $row['NUMERO_REFERENCIA']]);
        }
    }
    $report['documents'] = count($groups);
    if ($refs) {
        $schema = pje_reference_columns($conn);
        if (array_diff(['clm_pje_SERIE_REFERENCIA', 'clm_pje_NUMERO_REFERENCIA'], $schema)) {
            pje_import_issue($report, true, 0, 'Falta instalar las dos columnas de referencia para importar notas.');
        }
    }

    $found = pje_import_db_documents($conn, array_values($rucs), $groups + array_fill_keys(array_values($refs), true));
    foreach ($groups as $key => $lines) {
        $first = $lines[0];
        $row = $rows[$first];
        $count = count($lines);
        if (isset($found[$key])) {
            pje_import_issue($report, true, $first, "{$row['NFACTURA']} ya existe en la base ({$count} filas en el archivo).");
        }
        if ($count > 1) {
            if (!$allowGrouped || $row['TIPOCP'] !== 1) {
                pje_import_issue($report, true, $first, "{$row['NFACTURA']} se repite en {$count} filas del Excel.");
            } else {
                $report['grouped']++;
                foreach ($lines as $line) {
                    if ($rows[$line]['FECHA'] !== $row['FECHA']) {
                        pje_import_issue($report, true, $line, "{$row['NFACTURA']} tiene fechas de emisión distintas.");
                    }
                }
            }
        }
    }

    $plates = [];
    foreach (pje_fetch_all($conn, 'SELECT clm_placas_PLACA FROM tb_placas WHERE clm_placas_PLACA IS NOT NULL') as $plateRow) {
        $plates[pje_import_plate((string)$plateRow['clm_placas_PLACA'])] = true;
    }
    foreach ($rows as $line => $row) {
        if (isset($refs[$line]) && !isset($groups[$refs[$line]]) && !isset($found[$refs[$line]])) {
            pje_import_issue($report, true, $line, 'No existe la factura de referencia para ese RUC.');
        }
        $plate = pje_import_plate($row['NRO_PLACA'] ?? '');
        if (($plate !== '' || !isset($refs[$line])) && ($plate === '' || !isset($plates[$plate]))) {
            pje_import_issue($report, false, $line, 'Placa vacía o sin coincidencia en el maestro.');
        }
        $purchase = (int)($row['CODIGO_TIPOCOMPRA'] ?? 0);
        $code = trim((string)($row['CODIGO'] ?? ''));
        $hasCode = (is_numeric($code) && (float)$code != 0)
            || (ctype_alnum($code) && !ctype_alpha($code) && !ctype_digit($code));
        $detr = (float)($row['DETRACCION'] ?? 0);
        $tn1 = (int)($row['codTN1'] ?? 0);
        $tn2 = (int)($row['codTN2'] ?? 0);
        if (($purchase === 1 && ($hasCode || $detr != 0 || $tn1 !== 0 || $tn2 !== 0))
            || ($purchase === 2 && (!$hasCode || $detr == 0 || $tn1 !== 26 || $tn2 !== 1))) {
            pje_import_issue($report, false, $line, 'Revisa el tipo de compra, código, detracción y códigos TN.');
        }
    }
}

function pje_import_write(mysqli $conn, array $rows, int $userId, string $user, string $code): void {
    $today = date('Y-m-d');
    $fields = [];
    foreach ($rows as $row) {
        $fields += $row;
    }
    $fields = array_keys($fields + array_fill_keys(['USUARIO', 'FECHA_REGISTRO', 'DIA_REGISTRO'], null));
    $columns = array_map(static fn($field) => 'clm_pje_' . $field, $fields);
    $columns = array_merge($columns, ['clm_pje_fechaimportacion', 'clm_pje_codimportacion', 'clm_pje_ID_USUARIO_IMPORTA']);
    $quote = chr(96);
    $colSql = $quote . implode($quote . ', ' . $quote, $columns) . $quote;
    $types = str_repeat('s', count($columns));
    $values = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
    $sql = "INSERT INTO tb_peajes ($colSql) VALUES ";

    foreach (array_chunk($rows, 200) as $chunk) {
        $params = [];
        foreach ($chunk as $row) {
            $row['USUARIO'] ??= $user;
            $row['FECHA_REGISTRO'] ??= $today;
            $row['DIA_REGISTRO'] ??= $today;
            foreach ($fields as $field) {
                $params[] = $row[$field] ?? null;
            }
            array_push($params, $today, $code, $userId);
        }
        $stmt = $conn->prepare($sql . implode(',', array_fill(0, count($chunk), $values)));
        try {
            pje_bind_params($stmt, str_repeat($types, count($chunk)), $params);
            $stmt->execute();
        } finally {
            $stmt->close();
        }
    }
    $stmt = $conn->prepare('INSERT INTO tb_importaciones (fecha, codigo_importacion, cantidad_importaciones, usuario) VALUES (?, ?, ?, ?)');
    try {
        $count = count($rows);
        $auditUser = mb_substr($user, 0, 50, 'UTF-8');
        $stmt->bind_param('ssis', $today, $code, $count, $auditUser);
        $stmt->execute();
    } finally {
        $stmt->close();
    }
}

