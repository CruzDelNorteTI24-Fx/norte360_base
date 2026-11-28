<?php
if (!defined('N360_BN')) {
    http_response_code(404);
    exit;
}

const N360_BN_FILE_LIMIT = 8 * 1024 * 1024;
const N360_BN_ROW_LIMIT = 50000;
const N360_BN_SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const N360_BN_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const N360_BN_COLUMNS = [
    'A' => 'pagina_pdf', 'B' => 'tipo_fila', 'C' => 'codificacion', 'D' => 'nro_cheque', 'E' => 'descripcion',
    'F' => 'cargos', 'G' => 'abonos', 'H' => 'saldos', 'I' => 'dia',
];

function n360_bn_read_upload(array $upload): array
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('El archivo supera el tamaño de carga permitido.');
    }
    $path = $upload['tmp_name'] ?? null;
    $name = $upload['name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) || !is_string($name)) {
        throw new InvalidArgumentException('Selecciona un archivo Excel .xlsx válido.');
    }
    $name = basename(str_replace('\\', '/', $name));
    if (!preg_match('/\A[^\x00-\x1F\x7F]{1,250}\.xlsx\z/iu', $name)) {
        throw new InvalidArgumentException('El nombre debe ser válido y terminar en .xlsx.');
    }
    $bytes = filesize($path);
    if (!$bytes || $bytes > N360_BN_FILE_LIMIT) {
        throw new InvalidArgumentException('Selecciona un Excel de hasta 8 MB con contenido.');
    }
    $original = file_get_contents($path, false, null, 0, N360_BN_FILE_LIMIT + 1);
    if (!is_string($original) || strlen($original) !== $bytes) {
        throw new InvalidArgumentException('El archivo no se pudo leer completo. Vuelve a seleccionarlo.');
    }
    return [
        'path' => $path, 'nombre' => $name, 'bytes' => $bytes,
        'original' => $original, 'sha256' => hash('sha256', $original),
    ];
}

function n360_bn_xlsx_part(ZipArchive $zip, string $name, int $limit): string
{
    $entry = $zip->statName($name);
    if (!$entry || $entry['size'] > $limit) {
        throw new InvalidArgumentException('El Excel está incompleto o excede el tamaño admitido de sus hojas.');
    }
    $xml = $zip->getFromIndex($entry['index'], $limit + 1);
    if (!is_string($xml) || strlen($xml) !== $entry['size'] || strpos($xml, "\0") !== false
        || stripos($xml, '<!DOCTYPE') !== false) {
        throw new InvalidArgumentException('El contenido interno del Excel no es válido.');
    }
    return $xml;
}

function n360_bn_xlsx_metadata(ZipArchive $zip, string $name): SimpleXMLElement
{
    $xml = simplexml_load_string(n360_bn_xlsx_part($zip, $name, 1024 * 1024), 'SimpleXMLElement', LIBXML_NONET);
    if (!$xml) {
        throw new InvalidArgumentException('El contenido interno del Excel no es válido.');
    }
    return $xml;
}

function n360_bn_sheet_path(ZipArchive $zip): string
{
    $types = n360_bn_xlsx_metadata($zip, '[Content_Types].xml');
    $xlsx = false;
    foreach ($types->Override as $override) {
        if ((string)$override['PartName'] === '/xl/workbook.xml'
            && (string)$override['ContentType'] === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml') {
            $xlsx = true;
        }
    }
    if (!$xlsx) {
        throw new InvalidArgumentException('Usa el formato Excel .xlsx.');
    }
    $book = n360_bn_xlsx_metadata($zip, 'xl/workbook.xml');
    $sheetId = '';
    foreach ($book->sheets->sheet ?? [] as $sheet) {
        if ((string)$sheet['name'] === 'Movimientos') {
            $sheetId = (string)$sheet->attributes(N360_BN_REL_NS)['id'];
            break;
        }
    }
    if ($sheetId === '') {
        throw new InvalidArgumentException('El Excel debe incluir una hoja llamada Movimientos.');
    }
    $rels = n360_bn_xlsx_metadata($zip, 'xl/_rels/workbook.xml.rels');
    foreach ($rels->Relationship as $rel) {
        if ((string)$rel['Id'] === $sheetId
            && (string)$rel['Type'] === N360_BN_REL_NS . '/worksheet'
            && (string)$rel['TargetMode'] !== 'External'
            && preg_match('~\A(?:/xl/)?(worksheets/[a-zA-Z0-9_.-]+\.xml)\z~D', (string)$rel['Target'], $target)) {
            return 'xl/' . $target[1];
        }
    }
    throw new InvalidArgumentException('No se pudo localizar la hoja Movimientos dentro del Excel.');
}

function n360_bn_open_xml(string $xml): XMLReader
{
    $reader = new XMLReader();
    if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET)) {
        throw new InvalidArgumentException('El contenido interno del Excel no es válido.');
    }
    return $reader;
}

function n360_bn_xlsx_text(DOMElement $element): string
{
    $value = '';
    foreach ($element->childNodes as $node) {
        if ($node->namespaceURI !== N360_BN_SHEET_NS) {
            continue;
        }
        if ($node->localName === 't') {
            $value .= $node->textContent;
        } elseif ($node->localName === 'r') {
            foreach ($node->childNodes as $run) {
                if ($run->namespaceURI === N360_BN_SHEET_NS && $run->localName === 't') {
                    $value .= $run->textContent;
                }
            }
        }
    }
    return $value;
}

function n360_bn_xlsx_strings(ZipArchive $zip): array
{
    if ($zip->locateName('xl/sharedStrings.xml') === false) {
        return [];
    }
    $strings = [];
    $reader = n360_bn_open_xml(n360_bn_xlsx_part($zip, 'xl/sharedStrings.xml', 12 * 1024 * 1024));
    try {
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1
                && $reader->namespaceURI === N360_BN_SHEET_NS && $reader->localName === 'si') {
                $entry = $reader->expand();
                if (!$entry instanceof DOMElement || count($strings) >= 200000) {
                    throw new InvalidArgumentException('La tabla de textos del Excel no es válida o excede el límite admitido.');
                }
                $strings[] = n360_bn_xlsx_text($entry);
            }
        }
    } finally {
        $reader->close();
    }
    return $strings;
}

function n360_bn_xlsx_cells(DOMElement $row, int $number, array $strings): array
{
    $values = [];
    foreach ($row->childNodes as $cell) {
        if ($cell->namespaceURI !== N360_BN_SHEET_NS || $cell->localName !== 'c') {
            continue;
        }
        $raw = $cell->getElementsByTagNameNS(N360_BN_SHEET_NS, 'v')->item(0);
        $inline = $cell->getElementsByTagNameNS(N360_BN_SHEET_NS, 'is')->item(0);
        $type = $cell->getAttribute('t');
        if ($type === 'e' || $cell->getElementsByTagNameNS(N360_BN_SHEET_NS, 'f')->length) {
            throw new InvalidArgumentException("Fila {$number}. Usa valores en lugar de fórmulas o celdas con errores.");
        }
        $value = $raw ? $raw->textContent : '';
        if ($type === 's' && $value !== '') {
            if (!ctype_digit($value) || !isset($strings[(int)$value])) {
                throw new InvalidArgumentException("Fila {$number}. Hay una referencia de texto inválida.");
            }
            $value = $strings[(int)$value];
        } elseif ($type === 'inlineStr' && $inline instanceof DOMElement) {
            $value = n360_bn_xlsx_text($inline);
        }
        if ($value === '') {
            continue;
        }
        $address = $cell->getAttribute('r');
        if (!preg_match('/\A([A-I])' . $number . '\z/D', $address, $column) || isset($values[$column[1]])) {
            throw new InvalidArgumentException("Fila {$number}. Las columnas deben corresponder al formato del Banco de la Nación.");
        }
        $values[$column[1]] = $value;
    }
    return $values;
}

function n360_bn_decimal(?string $value, int $number, string $label): ?string
{
    if ($value === null || trim($value) === '') {
        return null;
    }
    if (!preg_match('/\A([+-]?)(\d{1,16})(?:\.(\d{1,30}))?\z/D', trim($value), $parts)) {
        throw new InvalidArgumentException("Fila {$number}. {$label} debe ser un importe numérico.");
    }
    $whole = (int)$parts[2];
    $fraction = str_pad($parts[3] ?? '', 3, '0');
    $cents = (int)substr($fraction, 0, 2) + ((int)$fraction[2] >= 5 ? 1 : 0);
    $whole += intdiv($cents, 100);
    $cents %= 100;
    if (strlen((string)$whole) > 16) {
        throw new InvalidArgumentException("Fila {$number}. {$label} excede el importe admitido.");
    }
    $sign = $parts[1] === '-' && ($whole !== 0 || $cents !== 0) ? '-' : '';
    return $sign . $whole . '.' . str_pad((string)$cents, 2, '0', STR_PAD_LEFT);
}

function n360_bn_xlsx_row(array $cells, int $number): array
{
    $type = $cells['B'] ?? '';
    if (!in_array($type, ['SALDO_ANTERIOR', 'MOVIMIENTO', 'TOTAL'], true)) {
        throw new InvalidArgumentException("Fila {$number}. El tipo debe ser SALDO_ANTERIOR, MOVIMIENTO o TOTAL.");
    }
    $page = isset($cells['A']) ? filter_var($cells['A'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]) : null;
    if ($page === false) {
        throw new InvalidArgumentException("Fila {$number}. La página PDF debe ser un número entero positivo.");
    }
    $date = null;
    $day = trim($cells['I'] ?? '');
    if ($day !== '' || $type === 'MOVIMIENTO') {
        if (!preg_match('~\A(\d{2})/(\d{2})/([1-9]\d{3})\z~D', $day, $parts)
            || !checkdate((int)$parts[2], (int)$parts[1], (int)$parts[3])) {
            throw new InvalidArgumentException("Fila {$number}. La fecha debe ser válida y tener formato DD/MM/AAAA.");
        }
        $date = $parts[3] . '-' . $parts[2] . '-' . $parts[1];
    }
    if (strlen($cells['C'] ?? '') > 255 || strlen($cells['D'] ?? '') > 255 || strlen($cells['E'] ?? '') > 65535) {
        throw new InvalidArgumentException("Fila {$number}. La codificación, el cheque o la descripción excede la longitud admitida.");
    }
    return [
        'fila_excel' => $number, 'pagina_pdf' => $page, 'tipo_fila' => $type,
        'codificacion' => $cells['C'] ?? null, 'nro_cheque' => $cells['D'] ?? null, 'descripcion' => $cells['E'] ?? null,
        'cargos' => n360_bn_decimal($cells['F'] ?? null, $number, 'Cargos'),
        'abonos' => n360_bn_decimal($cells['G'] ?? null, $number, 'Abonos'),
        'saldos' => n360_bn_decimal($cells['H'] ?? null, $number, 'Saldos'), 'dia' => $date,
    ];
}

function n360_bn_read_xlsx(string $path): array
{
    if (!class_exists(ZipArchive::class) || !class_exists(XMLReader::class)
        || !class_exists(DOMElement::class) || !function_exists('simplexml_load_string')) {
        throw new RuntimeException('La lectura de Excel requiere las extensiones PHP ZIP, XMLReader, DOM y SimpleXML.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new InvalidArgumentException('No se pudo abrir el archivo Excel .xlsx.');
    }
    $previousErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = null;
    try {
        $sheet = n360_bn_sheet_path($zip);
        $strings = n360_bn_xlsx_strings($zip);
        $reader = n360_bn_open_xml(n360_bn_xlsx_part($zip, $sheet, 32 * 1024 * 1024));
        $rows = [];
        $counts = ['SALDO_ANTERIOR' => 0, 'MOVIMIENTO' => 0, 'TOTAL' => 0];
        $from = $until = null;
        $previousRow = 0;
        $inData = $hasHeader = false;
        while ($reader->read()) {
            if ($reader->namespaceURI !== N360_BN_SHEET_NS) {
                continue;
            }
            if ($reader->depth === 1 && $reader->localName === 'sheetData') {
                $inData = $reader->nodeType === XMLReader::ELEMENT && !$reader->isEmptyElement;
            }
            if (!$inData || $reader->depth !== 2 || $reader->localName !== 'row' || $reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $number = (int)$reader->getAttribute('r');
            $element = $reader->expand();
            if (!$element instanceof DOMElement || $number <= $previousRow || $number > 1048576) {
                throw new InvalidArgumentException('La numeración de filas de Movimientos no es válida.');
            }
            $previousRow = $number;
            $values = n360_bn_xlsx_cells($element, $number, $strings);
            if ($number === 1) {
                ksort($values);
                if (array_map('trim', $values) !== N360_BN_COLUMNS) {
                    throw new InvalidArgumentException('Los nueve encabezados de la hoja Movimientos deben coincidir con el formato del Banco de la Nación.');
                }
                $hasHeader = true;
            } elseif ($values) {
                if (!$hasHeader || count($rows) >= N360_BN_ROW_LIMIT) {
                    throw new InvalidArgumentException('La hoja debe tener encabezados en la fila 1 y hasta 50.000 filas de datos.');
                }
                $row = n360_bn_xlsx_row($values, $number);
                $rows[] = $row;
                ++$counts[$row['tipo_fila']];
                if ($row['tipo_fila'] === 'MOVIMIENTO') {
                    $day = $row['dia'];
                    $from = $from === null ? $day : min($from, $day);
                    $until = $until === null ? $day : max($until, $day);
                }
            }
        }
        if (libxml_get_last_error() !== false) {
            throw new InvalidArgumentException('La hoja Movimientos contiene XML inválido.');
        }
        if (!$hasHeader || !$counts['MOVIMIENTO']) {
            throw new InvalidArgumentException('La hoja Movimientos debe contener el encabezado y al menos un movimiento.');
        }
        return ['rows' => $rows, 'counts' => $counts, 'desde' => $from, 'hasta' => $until];
    } finally {
        if ($reader instanceof XMLReader) {
            $reader->close();
        }
        $zip->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
}
