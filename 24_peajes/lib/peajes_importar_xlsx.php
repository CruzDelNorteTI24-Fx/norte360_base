<?php
if (!defined('N360_PEAJES')) {
    http_response_code(404);
    exit;
}

function pje_import_xlsx_meta(ZipArchive $zip, string $name): SimpleXMLElement {
    $entry = $zip->statName($name);
    $xml = $entry && $entry['size'] <= 1048576 ? $zip->getFromName($name) : false;
    if (!is_string($xml) || strpos($xml, "\0") !== false || stripos($xml, '<!DOCTYPE') !== false
        || !($data = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET))) {
        throw new InvalidArgumentException('La estructura del Excel no es válida.');
    }
    return $data;
}

function pje_import_xlsx_reader(ZipArchive $zip, string $path, string $name, int $limit): XMLReader {
    $entry = $zip->statName($name);
    $reader = new XMLReader();
    if (!$entry || $entry['size'] > $limit || !$reader->open('zip://' . $path . '#' . $name, 'UTF-8', LIBXML_NONET)) {
        throw new InvalidArgumentException('El contenido de la hoja supera el tamaño admitido o es inválido.');
    }
    return $reader;
}

function pje_import_xlsx_elements(XMLReader $reader, string $element, int $depth): Generator {
    libxml_clear_errors();
    try {
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new InvalidArgumentException('El contenido interno del Excel no es válido.');
            }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $element && $reader->depth === $depth) {
                $node = simplexml_load_string($reader->readOuterXml(), SimpleXMLElement::class, LIBXML_NONET);
                if ($node === false) {
                    throw new InvalidArgumentException('No se pudo leer una fila o texto del Excel.');
                }
                yield $node;
            }
        }
        if (libxml_get_last_error() !== false) {
            throw new InvalidArgumentException('El Excel está incompleto o contiene XML inválido.');
        }
    } finally {
        $reader->close();
        libxml_clear_errors();
    }
}

function pje_import_xlsx_text(SimpleXMLElement $element): string {
    $text = (string)$element->t;
    foreach ($element->r as $run) {
        $text .= (string)$run->t;
    }
    return $text;
}

function pje_import_xlsx_rows(string $path, string $requestedSheet): Generator {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new InvalidArgumentException('Selecciona un archivo Excel .xlsx válido.');
    }
    $previousErrors = libxml_use_internal_errors(true);
    try {
        $book = pje_import_xlsx_meta($zip, 'xl/workbook.xml');
        $rels = pje_import_xlsx_meta($zip, 'xl/_rels/workbook.xml.rels');
        $relationNamespace = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $sheetId = '';
        foreach ($book->sheets->sheet ?? [] as $sheet) {
            if ($requestedSheet === '' || strcasecmp((string)$sheet['name'], $requestedSheet) === 0) {
                $sheetId = (string)$sheet->attributes($relationNamespace)['id'];
                break;
            }
        }
        $sheetPath = '';
        foreach ($rels->Relationship as $rel) {
            if ($sheetId !== '' && (string)$rel['Id'] === $sheetId && (string)$rel['Type'] === $relationNamespace . '/worksheet'
                && (string)$rel['TargetMode'] !== 'External'
                && preg_match('~\A(?:/xl/)?(worksheets/[A-Za-z0-9_.-]+\.xml)\z~D', (string)$rel['Target'], $target)) {
                $sheetPath = 'xl/' . $target[1];
                break;
            }
        }
        if ($sheetPath === '') {
            throw new InvalidArgumentException('No se encontró la hoja indicada en el Excel.');
        }

        $strings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $reader = pje_import_xlsx_reader($zip, $path, 'xl/sharedStrings.xml', 32 * 1024 * 1024);
            foreach (pje_import_xlsx_elements($reader, 'si', 1) as $entry) {
                $strings[] = pje_import_xlsx_text($entry);
            }
        }
        $date1904 = in_array((string)($book->workbookPr['date1904'] ?? ''), ['1', 'true'], true);
        $reader = pje_import_xlsx_reader($zip, $path, $sheetPath, 220 * 1024 * 1024);
        foreach (pje_import_xlsx_elements($reader, 'row', 2) as $row) {
            $values = [];
            $errors = [];
            foreach ($row->c as $cell) {
                $column = rtrim((string)$cell['r'], '0123456789');
                $type = (string)$cell['t'];
                $value = (string)$cell->v;
                if ($type === 'inlineStr') {
                    $value = pje_import_xlsx_text($cell->is);
                } elseif ($type === 's' && $value !== '') {
                    if (!ctype_digit($value) || !array_key_exists((int)$value, $strings)) {
                        throw new InvalidArgumentException('Hay una referencia de texto inválida en el Excel.');
                    }
                    $value = $strings[(int)$value];
                }
                if ($type === 'e' || (isset($cell->f) && !isset($cell->v))) {
                    $errors[$column] = true;
                } elseif ($value !== '') {
                    $values[$column] = $value;
                }
            }
            yield (int)$row['r'] => [$values, $errors, $date1904];
        }
    } finally {
        $zip->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
}

