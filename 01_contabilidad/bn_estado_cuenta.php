<?php
ob_start();
define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
define('N360_BN', true);

require_once __DIR__ . '/../layout/security_n360.php';
require_once __DIR__ . '/../layout/sidebar_n360.php';
require_once __DIR__ . '/bn_xlsx.php';
require_once __DIR__ . '/bn_estado_cuenta_db.php';
require_once __DIR__ . '/bn_consulta_db.php';

n360_start_secure_session();
n360_send_security_headers();
date_default_timezone_set('America/Lima');

function n360_bn_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function n360_bn_day(?string $iso): string
{
    return $iso === null ? '' : implode('/', array_reverse(explode('-', $iso)));
}

function n360_bn_page(array $params = [], string $section = ''): string
{
    $query = $params ? '?' . http_build_query($params) : '';
    return n360_bn_h('bn_estado_cuenta.php' . $query . $section);
}

function n360_bn_json(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function n360_bn_month_bounds(int $year, int $month): array
{
    $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    return [$start->format('Y-m-d'), $start->modify('last day of this month')->format('Y-m-d')];
}

function n360_bn_table_head(array $columns, array $numeric, ?array $grid = null): void
{
    ?>
    <thead><tr>
        <?php foreach ($columns as $key => $label): ?>
            <?php $direction = ($grid['sort']['column'] ?? null) === $key ? $grid['sort']['direction'] : null; ?>
            <th scope="col" data-bn-column="<?= n360_bn_h($key) ?>"<?= in_array($key, $numeric, true) ? ' class="text-end"' : '' ?>
                <?= $direction === null ? '' : 'aria-sort="' . ($direction === 'asc' ? 'ascending' : 'descending') . '"' ?>>
                <?php if ($grid === null): ?>
                    <?= n360_bn_h($label) ?>
                <?php else: ?>
                    <button type="button" class="bn-column-filter<?= isset($grid['filters'][$key]) ? ' is-filtered' : '' ?>"
                            data-bn-filter="<?= $key ?>" data-bn-type="<?= N360_BN_GRID_TYPES[$key] ?>"
                            data-bn-label="<?= n360_bn_h($label) ?>" aria-haspopup="dialog"
                            aria-label="<?= n360_bn_h('Filtrar ' . $label . (isset($grid['filters'][$key]) ? ', filtro activo' : '')) ?>">
                        <?= n360_bn_h($label) ?>
                        <i class="bi <?= $direction === null ? 'bi-funnel' : ($direction === 'asc' ? 'bi-sort-up' : 'bi-sort-down') ?>" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
            </th>
        <?php endforeach; ?>
    </tr></thead>
    <?php
}

function n360_bn_summary_table(?array $summary = null, ?string $consolidated = null): void
{
    $periodLabel = match ($consolidated) { 'anio' => 'Mes', 'todos' => 'Año', default => 'Día' };
    $columns = ['dia' => $periodLabel, 'movimientos' => 'Movimientos', 'cargos' => 'Cargos', 'abonos' => 'Abonos'];
    if ($consolidated === null) {
        $columns['saldos'] = 'Saldo informado';
    }
    $numeric = ['movimientos', 'cargos', 'abonos', 'saldos'];
    ?>
    <table class="trace-table bn-table bn-sheet-table bn-daily-table">
        <?php n360_bn_table_head($columns, $numeric); ?>
        <tbody<?= $summary === null ? ' id="bn-preview-summary-rows"' : '' ?>>
        <?php foreach ($summary['dias'] ?? [] as $day): ?>
            <tr>
                <th scope="row" class="bn-cell--dia"><?= n360_bn_h($consolidated === 'todos' ? $day['dia'] : n360_bn_day($day['dia'])) ?></th>
                <td class="text-end"><?= number_format((int)$day['movimientos']) ?></td>
                <td class="text-end"><?= n360_bn_h($day['cargos']) ?></td>
                <td class="text-end"><?= n360_bn_h($day['abonos']) ?></td>
                <?php if ($consolidated === null): ?><td class="text-end"><?= n360_bn_h($day['saldos'] ?? '—') ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <th scope="row">Total del período</th>
            <td class="text-end" data-bn-total="movimientos"><?= $summary === null ? '' : number_format($summary['total']['movimientos']) ?></td>
            <td class="text-end" data-bn-total="cargos"><?= n360_bn_h($summary['total']['cargos'] ?? '') ?></td>
            <td class="text-end" data-bn-total="abonos"><?= n360_bn_h($summary['total']['abonos'] ?? '') ?></td>
            <?php if ($consolidated === null): ?><td class="text-end">—</td><?php endif; ?>
        </tr></tfoot>
    </table>
    <?php
}

function n360_bn_render_tabs(string $prefix, string $active, string $label, ?array $params = null): void
{
    ?>
    <div class="bn-tabs" role="tablist" aria-label="<?= n360_bn_h($label) ?>">
        <?php foreach (['resumen' => 'Resumen', 'detallado' => 'Detallado'] as $tab => $title): ?>
            <?php
            $id = $prefix . '-' . $tab;
            $selected = $active === $tab;
            $tag = $params === null ? 'button' : 'a';
            ?>
            <<?= $tag ?> <?= $params === null ? 'type="button"' : 'href="' . n360_bn_page($params + ['tabla' => $tab], '#bn-movimientos') . '"' ?>
                id="<?= $id ?>-tab" role="tab" aria-controls="<?= $id ?>"
                aria-selected="<?= $selected ? 'true' : 'false' ?>" tabindex="<?= $selected || $params !== null ? '0' : '-1' ?>">
                <?= $title ?>
            </<?= $tag ?>>
        <?php endforeach; ?>
    </div>
    <?php
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $method === 'POST' ? ($_POST['accion'] ?? '') : ($_GET['accion'] ?? '');
$preview = $method === 'POST' && $action === 'validar';
$download = $method === 'GET' && $action === 'descargar';
$facet = $method === 'GET' && $action === 'valores';
$saveFilters = $method === 'POST' && $action === 'filtros';
$savePeajes = $method === 'POST' && $action === 'configurar_peajes';
$showConfig = $savePeajes || ($_GET['config'] ?? '') === 'peajes';

if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Método no permitido.');
}

$userId = (int)($_SESSION['id_usuario'] ?? 0);
if (empty($_SESSION['usuario']) || $userId <= 0) {
    if ($preview || $facet || $saveFilters) {
        n360_bn_json(['error' => 'La sesión expiró. Vuelve a iniciar sesión.'], 401);
    }
    header('Location: ../login/login.php');
    exit;
}
if (!n360_puede_vista_en_modulo(12, 'conta-banco-nacion')) {
    if ($preview || $facet || $saveFilters) {
        n360_bn_json(['error' => 'No tienes acceso a la vista Banco de la Nación.'], 403);
    }
    header('Location: ../login/none_permisos.php?vista=Banco%20de%20la%20Naci%C3%B3n');
    exit;
}
$canImport = n360_is_admin() || ($_SESSION['conta_bn_puede_importar'] ?? false) === true;
$canConfigure = n360_is_admin();
if ($showConfig && !$canConfigure) {
    http_response_code(403);
    exit('La configuración de Peajes requiere el rol Admin.');
}

$errorMessage = '';
$notice = '';
$file = $sheet = null;
$offsetPage = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$historyPage = filter_var($_GET['historial'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$fileId = filter_var($_GET['archivo'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$csrf = $canImport ? n360_csrf_token('conta_bn') : '';
[$currentYear, $currentMonth] = array_map('intval', explode('-', date('Y-n')));
$selectedYear = filter_var($_GET['anio'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 9999]]) ?: $currentYear;
$selectedMonth = filter_var($_GET['mes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: null;
$archiveTab = ($_GET['tabla'] ?? (isset($_GET['pagina']) ? 'detallado' : 'resumen')) === 'detallado' ? 'detallado' : 'resumen';
$mode = in_array($_GET['consolidado'] ?? null, ['mes', 'anio', 'todos'], true) ? $_GET['consolidado'] : null;
$consolidatedMonth = $selectedMonth ?? $currentMonth;
$chosen = [];
foreach ((array)($_GET['incluir'] ?? []) as $value) {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id) {
        $chosen[$id] = $id;
    }
}
$gridKey = $_GET['filtro'] ?? '';
$gridKey = is_string($gridKey) && preg_match('/\A[0-9a-f]{24}\z/D', $gridKey) ? $gridKey : '';
$grid = $_SESSION['conta_bn_grid'][$gridKey] ?? ['filters' => [], 'sort' => []];
if ($mode === null) {
    unset($grid['filters']['archivo_nombre']);
    if (($grid['sort']['column'] ?? null) === 'archivo_nombre') {
        $grid['sort'] = [];
    }
}
$configFilters = [];
foreach (['codigo_buscar', 'cheque_buscar', 'abono_exacto', 'abono_desde', 'abono_hasta'] as $key) {
    $configFilters[$key] = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
}
$configFilters['codigo_revision'] = is_string($_GET['codigo_revision'] ?? null) ? $_GET['codigo_revision'] : '';
$configFilterError = '';
$configPage = filter_var($_GET['codigo_pagina'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$previousPage = filter_var($_GET['revision_pagina'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;

if ($saveFilters) {
    if ($fileId === null && $mode === null) {
        n360_bn_json(['error' => 'Selecciona un estado de cuenta o un consolidado.'], 422);
    }
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !n360_verify_csrf($token, 'conta_bn_filtros')) {
        n360_bn_json(['error' => 'Actualiza la vista antes de aplicar los filtros.'], 419);
    }
    try {
        $raw = $_POST['estado'] ?? null;
        if (!is_string($raw) || strlen($raw) > 1000000) {
            throw new InvalidArgumentException('Reduce la selección de valores o usa un rango.');
        }
        $state = n360_bn_clean_grid((array)json_decode($raw, true, 24, JSON_THROW_ON_ERROR), $mode === null);
        $key = '';
        if ($state['filters'] || $state['sort']) {
            $key = bin2hex(random_bytes(12));
            $_SESSION['conta_bn_grid'][$key] = $state;
            $_SESSION['conta_bn_grid'] = array_slice($_SESSION['conta_bn_grid'], -12, null, true);
        }
        n360_bn_json(['filtro' => $key]);
    } catch (InvalidArgumentException | JsonException $error) {
        n360_bn_json(['error' => $error instanceof JsonException ? 'El filtro enviado no es válido.' : $error->getMessage()], 422);
    }
}

if ($savePeajes) {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !n360_verify_csrf($token, 'conta_bn_peajes')) {
        http_response_code(419);
        exit('Actualiza la pantalla antes de cambiar la asignación de Peajes.');
    }
}

if ($method === 'POST' && !$savePeajes) {
    if (!$canImport) {
        if ($preview) {
            n360_bn_json(['error' => 'Tu permiso de Contabilidad solo permite consultar y descargar.'], 403);
        }
        http_response_code(403);
        exit('Tu permiso de Contabilidad solo permite consultar y descargar.');
    }
    $token = $_POST['csrf_token'] ?? null;
    if (!$_POST && !$_FILES) {
        http_response_code(413);
        $errorMessage = 'La carga supera el tamaño admitido por el servidor o llegó vacía.';
    } elseif (!is_string($token) || !n360_verify_csrf($token, 'conta_bn')) {
        if ($preview) {
            n360_bn_json(['error' => 'Actualiza la página antes de validar el archivo.'], 419);
        }
        http_response_code(419);
        $errorMessage = 'Actualiza la página antes de importar el archivo.';
    } elseif ($action !== 'validar' && $action !== 'importar') {
        http_response_code(400);
        $errorMessage = 'Selecciona una acción válida para el archivo.';
    } else {
        if ($preview) {
            session_write_close();
        }
        try {
            $file = n360_bn_read_upload((array)($_FILES['archivo_bn'] ?? []));
            if (!$preview) {
                $expected = $_POST['archivo_sha256'] ?? null;
                if (!is_string($expected) || !hash_equals($file['sha256'], $expected)) {
                    throw new InvalidArgumentException('El archivo cambió o falta validarlo. Vuelve a seleccionarlo y valida antes de importar.');
                }
            }
            $sheet = n360_bn_read_xlsx($file['path']);
            if ($preview) {
                n360_bn_json([
                    'sha256' => $file['sha256'], 'filas' => count($sheet['rows']), 'conteo' => $sheet['counts'],
                    'desde' => n360_bn_day($sheet['desde']), 'hasta' => n360_bn_day($sheet['hasta']),
                    'resumen' => n360_bn_preview_summary($sheet['rows']),
                    'muestra' => array_slice($sheet['rows'], 0, 6),
                ]);
            }
        } catch (InvalidArgumentException $error) {
            if ($preview) {
                n360_bn_json(['error' => $error->getMessage()], 422);
            }
            http_response_code(422);
            $errorMessage = $error->getMessage();
        } catch (Throwable $error) {
            error_log('[Norte360 BN] Lectura del Excel: ' . get_class($error));
            $errorMessage = 'No se pudo leer el Excel. Verifica que el servidor tenga habilitada la lectura de archivos .xlsx.';
            if ($preview) {
                n360_bn_json(['error' => $errorMessage], 500);
            }
            http_response_code(500);
        }
    }
}

$history = $detail = null;
$monthlyCounts = [];
$peajesReady = false;
$consolidation = null;
$codes = null;
$previousPeajes = ['rows' => [], 'next' => false];
if ($errorMessage === '') {
    try {
        define('ACCESS_GRANTED', true);
        require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn->set_charset('utf8mb4');
        if ($download) {
            $original = $fileId ? n360_bn_original($conn, $fileId) : null;
            if (!$original) {
                http_response_code(404);
                exit('El Excel solicitado no está disponible.');
            }
            $name = $original['archivo_nombre'];
            $ascii = preg_replace('/[^a-zA-Z0-9._ -]/', '_', $name);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
            header('Content-Length: ' . $original['archivo_bytes']);
            echo $original['archivo_original'];
            exit;
        }
        if ($method === 'POST' && !$savePeajes) {
            $saved = n360_bn_save($conn, $file, $sheet, $userId);
            $fileId = $saved['id'];
            $offsetPage = 1;
            $historyPage = 1;
            $archiveTab = 'resumen';
            $selectedYear = (int)substr($sheet['desde'], 0, 4);
            $selectedMonth = null;
            $mode = null;
            $gridKey = '';
            $grid = ['filters' => [], 'sort' => []];
            $notice = $saved['repetido']
                ? 'Este mismo Excel ya fue importado. Se muestra la carga existente.'
                : 'Excel importado. Se guardaron el archivo original y ' . number_format(count($sheet['rows'])) . ' filas.';
            header('Content-Location: bn_estado_cuenta.php?archivo=' . $fileId . '&anio=' . $selectedYear);
        }
        if ($mode !== null || $fileId || $showConfig) {
            $peajesReady = n360_bn_peajes_ready($conn);
        }
        if ($showConfig) {
            $previousPeajes = n360_bn_previous_peajes($conn, $previousPage);
        }
        if ($showConfig && $peajesReady) {
            try {
                [$configConditions, $configValues] = n360_bn_peajes_conditions($configFilters);
            } catch (InvalidArgumentException $error) {
                http_response_code(422);
                $configFilterError = $error->getMessage();
            }
            if ($configFilterError === '') {
                if ($savePeajes) {
                    try {
                        $raw = $_POST['combinacion'] ?? null;
                        $state = $_POST['combinacion_activa'] ?? null;
                        if (!is_string($raw) || strlen($raw) > 4096 || !in_array($state, ['0', '1'], true)) {
                            throw new InvalidArgumentException('Selecciona una combinación en Configurar Peajes.');
                        }
                        $combination = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                        if (!is_array($combination)) {
                            throw new InvalidArgumentException('Selecciona una combinación válida.');
                        }
                        n360_bn_set_peajes($conn, $combination, $state === '1', $userId);
                        $notice = $state === '1' ? 'Combinación asignada a Peajes.' : 'Combinación retirada de Peajes.';
                    } catch (InvalidArgumentException | JsonException $error) {
                        http_response_code(422);
                        $errorMessage = $error instanceof JsonException ? 'Selecciona una combinación válida.' : $error->getMessage();
                    }
                }
                $codes = n360_bn_find_codes($conn, $configConditions, $configValues, $configPage);
            }
        } elseif ($savePeajes) {
            http_response_code(409);
        }
        $scope = null;
        $metadata = null;
        if ($mode !== null) {
            $period = match ($mode) {
                'mes' => n360_bn_month_bounds($selectedYear, $consolidatedMonth),
                'anio' => [$selectedYear . '-01-01', $selectedYear . '-12-31'],
                default => [],
            };
            $consolidation = n360_bn_consolidation($conn, $period, $chosen);
            $scope = n360_bn_grid_scope(null, $period, $consolidation['included'], $peajesReady);
        } elseif ($fileId) {
            $metadata = n360_bn_file_info($conn, $fileId);
            if ($metadata) {
                $scope = n360_bn_grid_scope($fileId, [], [], $peajesReady);
            } else {
                http_response_code(404);
                $errorMessage = 'No se encontró la carga solicitada.';
            }
        }
        if ($facet) {
            if ($scope === null) {
                n360_bn_json(['error' => 'Selecciona un estado de cuenta o un consolidado.'], 404);
            }
            $column = is_string($_GET['columna'] ?? null) ? $_GET['columna'] : '';
            $search = is_string($_GET['valor_buscar'] ?? null) ? trim($_GET['valor_buscar']) : '';
            $facetPage = filter_var($_GET['valor_pagina'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
            n360_bn_json(n360_bn_grid_values($conn, $scope, $grid, $column, $search, $facetPage));
        }
        $monthlyCounts = n360_bn_monthly_counts($conn, $selectedYear);
        $history = n360_bn_history($conn, $historyPage, 20, $selectedMonth === null ? [] : n360_bn_month_bounds($selectedYear, $selectedMonth));
        if ($scope !== null) {
            $detail = n360_bn_grid_detail($conn, $scope, $grid, $offsetPage);
            $detail['file'] = $metadata;
            $detail['summary'] = $mode === null
                ? n360_bn_saved_summary($conn, $fileId)
                : n360_bn_consolidated_summary($conn, $scope, $mode);
        }
    } catch (Throwable $error) {
        $missing = $error instanceof mysqli_sql_exception && (int)$error->getCode() === 1146;
        if ($facet) {
            $message = $error instanceof InvalidArgumentException ? $error->getMessage() : 'No se pudieron consultar los valores.';
            n360_bn_json(['error' => $message], $error instanceof InvalidArgumentException ? 422 : ($missing ? 409 : 500));
        }
        http_response_code($missing ? 409 : 500);
        $errorMessage = $missing
            ? 'La vista requiere la migración de estados de cuenta en la base de datos.'
            : 'No se pudo completar la operación. Intenta nuevamente.';
        if (!$missing) {
            error_log('[Norte360 BN] Operación en base de datos: ' . get_class($error) . ' (' . $error->getCode() . ')');
        }
        if ($download) {
            header('Content-Type: text/plain; charset=utf-8');
            exit($errorMessage);
        }
    }
}

require_once __DIR__ . '/../layout/header_n360.php';
require_once __DIR__ . '/../layout/footer_n360.php';
require_once __DIR__ . '/../layout/content_n360.php';

$rowColumns = [
    'fila_excel' => 'Fila Excel', 'dia' => 'Día', 'tipo_fila' => 'Tipo', 'pagina_pdf' => 'Pág. PDF',
    'codificacion' => 'Codificación', 'nro_cheque' => 'N.º cheque', 'descripcion' => 'Descripción',
    'cargos' => 'Cargos', 'abonos' => 'Abonos', 'saldos' => 'Saldo',
];
$rowTypes = ['SALDO_ANTERIOR' => 'Saldo anterior', 'MOVIMIENTO' => 'Movimiento', 'TOTAL' => 'Total'];
$amountColumns = ['cargos', 'abonos', 'saldos'];
$showImport = $canImport && ($history !== null || $method === 'POST');
$monthNames = [
    1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
    'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
];
$monthStates = [
    'loaded' => ['Cargado', 'bi-check-circle-fill'],
    'missing' => ['Sin cargar', 'bi-exclamation-circle'],
    'future' => ['Próximo', 'bi-calendar'],
];
$historyQuery = ['anio' => $selectedYear];
if ($selectedMonth !== null) {
    $historyQuery['mes'] = $selectedMonth;
}
$detailBase = $historyQuery + ['historial' => $history['page'] ?? 1];
if ($mode === null) {
    $detailBase['archivo'] = $fileId;
} else {
    $detailBase += ['consolidado' => $mode, 'mes' => $consolidatedMonth];
    if (!empty($consolidation['selected'])) {
        $detailBase['incluir'] = $consolidation['selected'];
    }
}
$detailParams = $gridKey === '' ? $detailBase : $detailBase + ['filtro' => $gridKey];
$detailColumns = $rowColumns + ['peajes' => 'Clasificación'];
if ($mode !== null) {
    $detailColumns = ['archivo_nombre' => 'Archivo de origen'] + $detailColumns;
}
$configPageQuery = $historyQuery + ['config' => 'peajes'];
$configQuery = $configPageQuery + array_filter($configFilters, static fn(string $value) => $value !== '');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Banco de la Nación | Norte360</title>
    <link rel="icon" href="<?= n360_asset('img/norte360.png') ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/header_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/sidebar_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/main_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/footer_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/content_n360.css') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/contabilidad_trazabilidad_n360.css?ubicacion=2&consulta=1') ?>">
    <link rel="stylesheet" href="<?= n360_asset('assets/css/contabilidad_bn_n360.css?diseno=7') ?>">
</head>
<body>
<?php n360_render_header(['title' => 'Banco de la Nación', 'subtitle' => 'Contabilidad']); ?>
<?php n360_render_sidebar(); ?>
<main class="main-content n360-main n360-main--module n360-main--compact-access">
    <div class="n360-main__inner trace-shell bn-page">
        <?php n360_render_content_separator('top'); ?>
        <header class="trace-hero bn-hero">
            <div class="trace-hero__mark"><i class="bi bi-bank" aria-hidden="true"></i></div>
            <div class="trace-hero__copy">
                <span class="trace-kicker">Banco de la Nación</span>
                <h1>Estados de cuenta</h1>
                <p>Cuenta corriente en soles</p>
            </div>
            <?php if ($showImport): ?>
                <a class="trace-hero__action" href="#bn-cargar">
                    <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Importar Excel
                </a>
            <?php endif; ?>
        </header>

        <?php if ($notice !== ''): ?>
            <div class="trace-alert bn-alert-success" role="status">
                <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                <span><?= n360_bn_h($notice) ?></span>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="trace-alert" role="alert">
                <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                <span><?= n360_bn_h($errorMessage) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($showConfig && $history !== null): ?>
            <section class="trace-panel bn-panel" id="bn-peajes" aria-labelledby="bn-peajes-title" tabindex="-1">
                <div class="trace-panel__head">
                    <div>
                        <h2 id="bn-peajes-title">Configurar Peajes</h2>
                        <p>Asigna a Peajes una combinación de codificación, número de cheque y abonos.</p>
                    </div>
                    <div class="trace-panel-tools">
                        <?php if ($peajesReady): ?>
                            <a class="trace-row-btn trace-row-btn--primary"
                               href="bn_reporte_peajes.php?<?= n360_bn_h(http_build_query($historyQuery)) ?>">
                                <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Reporte PDF de Peajes
                            </a>
                        <?php endif; ?>
                        <a class="trace-row-btn" href="<?= n360_bn_page($historyQuery, '#bn-historial') ?>">Volver al historial</a>
                    </div>
                </div>
                <?php if ($previousPeajes['rows'] || $previousPage > 1): ?>
                    <details class="bn-peajes-review"<?= $previousPage > 1 || $configFilters['codigo_revision'] !== '' ? ' open' : '' ?>>
                        <summary>Asignaciones anteriores por código</summary>
                        <p>Busca un código anterior y elige las combinaciones que correspondan a Peajes.</p>
                        <div class="trace-actions">
                            <?php foreach ($previousPeajes['rows'] as $entry): ?>
                                <a class="trace-row-btn" href="<?= n360_bn_page($configPageQuery + ['codigo_revision' => $entry['codigo']], '#bn-peajes') ?>">
                                    Revisar <code><?= n360_bn_h($entry['codigo']) ?></code>
                                </a>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($previousPage > 1 || $previousPeajes['next']): ?>
                            <nav class="bn-pagination" aria-label="Páginas de asignaciones anteriores">
                                <?php if ($previousPage > 1): ?><a class="trace-row-btn" href="<?= n360_bn_page($configQuery + ['revision_pagina' => $previousPage - 1], '#bn-peajes') ?>">Anterior</a><?php endif; ?>
                                <span>Página <?= $previousPage ?></span>
                                <?php if ($previousPeajes['next']): ?><a class="trace-row-btn" href="<?= n360_bn_page($configQuery + ['revision_pagina' => $previousPage + 1], '#bn-peajes') ?>">Siguiente</a><?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
                <?php if (!$peajesReady): ?>
                    <p class="trace-empty">La configuración de Peajes requiere instalar la tabla de combinaciones.</p>
                <?php else: ?>
                    <?php if ($configFilters['codigo_revision'] !== ''): ?>
                        <p class="bn-peajes-review-code">Revisando el código <code><?= n360_bn_h($configFilters['codigo_revision']) ?></code></p>
                    <?php endif; ?>
                    <form class="bn-peajes-filters" method="get" action="<?= n360_bn_page([], '#bn-peajes') ?>">
                        <input type="hidden" name="config" value="peajes">
                        <input type="hidden" name="anio" value="<?= $selectedYear ?>">
                        <?php if ($selectedMonth !== null): ?><input type="hidden" name="mes" value="<?= $selectedMonth ?>"><?php endif; ?>
                        <?php if ($configFilters['codigo_revision'] !== ''): ?>
                            <input type="hidden" name="codigo_revision" value="<?= n360_bn_h($configFilters['codigo_revision']) ?>">
                        <?php endif; ?>
                        <div>
                            <label for="bn-code-search">Codificación</label>
                            <input class="form-control" type="search" id="bn-code-search" name="codigo_buscar"
                                   value="<?= n360_bn_h($configFilters['codigo_buscar']) ?>">
                        </div>
                        <div>
                            <label for="bn-peajes-cheque-search">N.º de cheque</label>
                            <input class="form-control" type="search" id="bn-peajes-cheque-search" name="cheque_buscar"
                                   value="<?= n360_bn_h($configFilters['cheque_buscar']) ?>">
                        </div>
                        <fieldset class="bn-peajes-amounts">
                            <legend>Abonos</legend>
                            <div class="bn-peajes-amount-fields">
                                <?php foreach (['abono_exacto' => 'Exacto', 'abono_desde' => 'Desde', 'abono_hasta' => 'Hasta'] as $key => $label): ?>
                                    <div>
                                        <label for="bn-peajes-<?= $key ?>"><?= $label ?></label>
                                        <input class="form-control" type="text" inputmode="decimal" maxlength="20" id="bn-peajes-<?= $key ?>"
                                               name="<?= $key ?>" value="<?= n360_bn_h($configFilters[$key]) ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <div class="trace-actions">
                            <button class="trace-row-btn trace-row-btn--primary" type="submit">Buscar</button>
                            <?php if ($configQuery !== $configPageQuery): ?>
                                <a class="trace-row-btn" href="<?= n360_bn_page($configPageQuery, '#bn-peajes') ?>">Limpiar filtros</a>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php if ($configFilterError !== ''): ?>
                        <p class="bn-peajes-filter-error" role="alert"><?= n360_bn_h($configFilterError) ?></p>
                    <?php elseif (!empty($codes['rows'])): ?>
                        <div class="trace-table-wrap" tabindex="0" role="region" aria-label="Codificaciones importadas">
                            <table class="trace-table bn-table bn-code-table">
                                <thead><tr>
                                    <th scope="col">Codificación</th>
                                    <th scope="col">N.º de cheque</th>
                                    <th scope="col" class="text-end">Abonos</th>
                                    <th scope="col">Clasificación</th>
                                    <th scope="col">Acción</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($codes['rows'] as $entry): ?>
                                    <?php
                                    $active = (int)$entry['activo'] === 1;
                                    $combination = ['codigo' => $entry['codigo'], 'nro_cheque' => $entry['nro_cheque'], 'abonos' => $entry['abonos']];
                                    ?>
                                    <tr>
                                        <th scope="row"><code><?= n360_bn_h($entry['codigo']) ?></code></th>
                                        <td class="text-nowrap"><code><?= n360_bn_h($entry['nro_cheque'] ?? '—') ?></code></td>
                                        <td class="text-end text-nowrap"><?= n360_bn_h($entry['abonos'] ?? '—') ?></td>
                                        <td><?= $active ? 'Peajes' : 'Sin asignar' ?></td>
                                        <td>
                                            <form method="post" action="<?= n360_bn_page($configQuery + ['codigo_pagina' => $configPage], '#bn-peajes') ?>">
                                                <input type="hidden" name="accion" value="configurar_peajes">
                                                <input type="hidden" name="csrf_token" value="<?= n360_bn_h(n360_csrf_token('conta_bn_peajes')) ?>">
                                                <input type="hidden" name="combinacion" value="<?= n360_bn_h(json_encode($combination, JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                                                <input type="hidden" name="combinacion_activa" value="<?= $active ? '0' : '1' ?>">
                                                <button class="trace-row-btn<?= $active ? '' : ' trace-row-btn--primary' ?>" type="submit">
                                                    <?= $active ? 'Retirar de Peajes' : 'Asignar a Peajes' ?>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="trace-empty">No se encontraron movimientos con estos filtros.</p>
                    <?php endif; ?>
                    <?php if ($codes !== null && ($configPage > 1 || $codes['next'])): ?>
                        <nav class="bn-pagination" aria-label="Páginas de codificaciones">
                            <?php if ($configPage > 1): ?><a class="trace-row-btn" href="<?= n360_bn_page($configQuery + ['codigo_pagina' => $configPage - 1], '#bn-peajes') ?>">Anterior</a><?php endif; ?>
                            <span>Página <?= $configPage ?></span>
                            <?php if ($codes['next']): ?><a class="trace-row-btn" href="<?= n360_bn_page($configQuery + ['codigo_pagina' => $configPage + 1], '#bn-peajes') ?>">Siguiente</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($showImport): ?>
            <section class="trace-panel bn-panel" id="bn-cargar" tabindex="-1" aria-labelledby="bn-import-title">
                <div class="trace-panel__head">
                    <h2 id="bn-import-title">Importar estado de cuenta</h2>
                </div>
                <form class="bn-form" id="bn-import" action="<?= n360_bn_page(['anio' => $selectedYear]) ?>" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= n360_bn_h($csrf) ?>">
                    <input type="hidden" name="accion" value="importar">
                    <input type="hidden" name="archivo_sha256" value="">
                    <div class="bn-form-row">
                        <div class="bn-file-field">
                            <label for="bn-file" class="form-label">Archivo Excel</label>
                            <input class="form-control" id="bn-file" type="file" name="archivo_bn" accept=".xlsx"
                                   aria-describedby="bn-help" required>
                        </div>
                        <div class="trace-actions">
                            <button id="bn-validate" class="trace-btn trace-btn--soft" type="button" disabled>
                                <i class="bi bi-clipboard-check" aria-hidden="true"></i> Validar Excel
                            </button>
                            <button id="bn-confirm" class="trace-btn trace-btn--primary" type="submit" disabled>
                                <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i> Importar
                            </button>
                        </div>
                    </div>
                    <div class="bn-help" id="bn-help">Hoja Movimientos · Archivo .xlsx de hasta 8 MB</div>
                    <p id="bn-validation" class="bn-validation" role="status" aria-live="polite"></p>
                    <div class="bn-preview" id="bn-preview" hidden>
                        <?php n360_bn_render_tabs('bn-preview', 'resumen', 'Vista previa de movimientos'); ?>
                        <div id="bn-preview-resumen" class="trace-table-wrap bn-sheet-scroll" role="tabpanel" tabindex="0" aria-labelledby="bn-preview-resumen-tab">
                            <?php n360_bn_summary_table(); ?>
                        </div>
                        <div id="bn-preview-detallado" class="trace-table-wrap bn-sheet-scroll" role="tabpanel" tabindex="0" aria-labelledby="bn-preview-detallado-tab" hidden>
                            <table class="trace-table bn-table bn-sheet-table bn-movement-table">
                                <caption id="bn-preview-sample-caption"></caption>
                                <?php n360_bn_table_head($rowColumns, $amountColumns); ?>
                                <tbody id="bn-preview-rows"></tbody>
                            </table>
                        </div>
                    </div>
                    <noscript><p class="mt-3">Activa JavaScript para validar el Excel antes de importarlo.</p></noscript>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($history !== null): ?>
            <section class="trace-panel bn-panel" id="bn-control-mensual" tabindex="-1" aria-labelledby="bn-monthly-title">
                <div class="trace-panel__head">
                    <h2 id="bn-monthly-title">Control mensual</h2>
                    <form class="bn-year-control" action="<?= n360_bn_page([], '#bn-control-mensual') ?>" method="get">
                        <label for="bn-anio">Año</label>
                        <input class="form-control" type="number" name="anio" id="bn-anio" inputmode="numeric"
                               min="1000" max="9999" value="<?= $selectedYear ?>" required>
                        <button class="trace-row-btn" type="submit">Consultar</button>
                    </form>
                </div>
                <ul class="bn-month-grid">
                    <?php foreach ($monthNames as $month => $name): ?>
                        <?php
                        $fileCount = $monthlyCounts[$month] ?? 0;
                        $future = $selectedYear > $currentYear || ($selectedYear === $currentYear && $month > $currentMonth);
                        $state = $fileCount > 0 ? 'loaded' : ($future ? 'future' : 'missing');
                        [$status, $icon] = $monthStates[$state];
                        ?>
                        <li class="bn-month bn-month--<?= $state ?>">
                            <?php if ($fileCount > 0): ?>
                                <a class="bn-month-card" href="<?= n360_bn_page(['anio' => $selectedYear, 'mes' => $month], '#bn-historial') ?>"<?= $selectedMonth === $month ? ' aria-current="true"' : '' ?>>
                            <?php else: ?>
                                <div class="bn-month-card">
                            <?php endif; ?>
                                    <strong><?= n360_bn_h($name) ?></strong>
                                    <span class="bn-month-status"><i class="bi <?= $icon ?>" aria-hidden="true"></i> <?= n360_bn_h($status) ?></span>
                                    <?php if ($fileCount > 0): ?>
                                        <small><?= number_format($fileCount) ?> <?= $fileCount === 1 ? 'archivo' : 'archivos' ?></small>
                                    <?php endif; ?>
                            <?= $fileCount > 0 ? '</a>' : '</div>' ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <section class="trace-panel bn-panel" aria-labelledby="bn-history-title" id="bn-historial" tabindex="-1">
                <div class="trace-panel__head">
                    <h2 id="bn-history-title">Historial de importaciones</h2>
                    <div class="trace-panel-tools">
                        <?php if ($selectedMonth !== null): ?>
                            <span class="trace-count"><?= n360_bn_h($monthNames[$selectedMonth]) ?> <?= $selectedYear ?></span>
                            <a class="trace-row-btn" href="<?= n360_bn_page(['anio' => $selectedYear], '#bn-historial') ?>">
                                Ver todos los archivos
                            </a>
                        <?php endif; ?>
                        <a class="trace-row-btn trace-row-btn--primary"
                           href="<?= n360_bn_page($historyQuery + ['consolidado' => $selectedMonth === null ? 'anio' : 'mes'], '#bn-consolidado') ?>">
                            <i class="bi bi-table" aria-hidden="true"></i> Consolidado
                        </a>
                        <?php if ($canConfigure): ?>
                            <a class="trace-row-btn" href="<?= n360_bn_page($historyQuery + ['config' => 'peajes'], '#bn-peajes') ?>">
                                <i class="bi bi-gear" aria-hidden="true"></i> Configurar Peajes
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!$history['rows']): ?>
                    <p class="trace-empty"><?= $selectedMonth === null ? 'Aún no hay estados de cuenta importados.' : 'No hay estados de cuenta cargados para este mes.' ?></p>
                <?php else: ?>
                    <div class="trace-table-wrap" tabindex="0" role="region" aria-labelledby="bn-history-title">
                        <table class="trace-table bn-table bn-history-table">
                            <thead>
                            <tr><th scope="col">Archivo</th><th scope="col">Período</th>
                                <th scope="col" class="text-end">Movimientos</th><th scope="col">Cargado por</th>
                                <th scope="col">Fecha de carga</th><th scope="col">Acciones</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($history['rows'] as $entry): ?>
                                <?php
                                $selected = (int)$entry['id'] === $fileId;
                                [$uploadedDate, $uploadedTime] = explode(' ', $entry['creado_en'], 2);
                                ?>
                                <tr<?= $selected ? ' class="bn-selected"' : '' ?>>
                                    <th scope="row" class="bn-filename">
                                        <span class="bn-file-name">
                                            <i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i>
                                            <strong><?= n360_bn_h($entry['archivo_nombre']) ?></strong>
                                        </span>
                                    </th>
                                    <td class="text-nowrap">
                                        <?= n360_bn_h(n360_bn_day($entry['periodo_desde'])) ?> al <?= n360_bn_h(n360_bn_day($entry['periodo_hasta'])) ?>
                                        <?php if (substr($entry['periodo_desde'], 0, 7) !== substr($entry['periodo_hasta'], 0, 7)): ?>
                                            <small>Período de varios meses</small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><strong><?= number_format((int)$entry['total_movimientos']) ?></strong></td>
                                    <td><?= n360_bn_h($entry['autor'] ?? ('Usuario ' . $entry['creado_por'])) ?></td>
                                    <td class="text-nowrap"><?= n360_bn_h(n360_bn_day($uploadedDate)) ?><small><?= n360_bn_h($uploadedTime) ?></small></td>
                                    <td>
                                        <div class="trace-actions">
                                            <a class="trace-row-btn<?= $selected ? ' trace-row-btn--primary' : '' ?>" href="<?= n360_bn_page($historyQuery + ['archivo' => $entry['id'], 'historial' => $history['page']], '#bn-movimientos') ?>"<?= $selected ? ' aria-current="true"' : '' ?>>
                                                <i class="bi bi-table" aria-hidden="true"></i> Ver estado
                                            </a>
                                            <a class="trace-row-btn" href="<?= n360_bn_page(['accion' => 'descargar', 'archivo' => $entry['id']]) ?>">
                                                <i class="bi bi-download" aria-hidden="true"></i> Descargar Excel
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php if ($history['pages'] > 1): ?>
                    <nav class="bn-pagination" aria-label="Páginas de importaciones">
                        <?php if ($history['page'] > 1): ?>
                            <a class="trace-row-btn" href="<?= n360_bn_page($historyQuery + ['historial' => $history['page'] - 1], '#bn-historial') ?>">
                                <i class="bi bi-chevron-left" aria-hidden="true"></i> Anterior
                            </a>
                        <?php endif; ?>
                        <span>Página <?= $history['page'] ?> de <?= $history['pages'] ?></span>
                        <?php if ($history['page'] < $history['pages']): ?>
                            <a class="trace-row-btn" href="<?= n360_bn_page($historyQuery + ['historial' => $history['page'] + 1], '#bn-historial') ?>">
                                Siguiente <i class="bi bi-chevron-right" aria-hidden="true"></i>
                            </a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($consolidation !== null): ?>
            <section class="trace-panel bn-panel" id="bn-consolidado" aria-labelledby="bn-consolidated-title" tabindex="-1">
                <div class="trace-panel__head">
                    <h2 id="bn-consolidated-title">Consolidado</h2>
                    <span class="trace-count"><?= number_format(count($consolidation['included'])) ?> archivos incluidos</span>
                </div>
                <form class="bn-inline-form" id="bn-consolidation-form" method="get" action="<?= n360_bn_page([], '#bn-consolidado') ?>">
                    <label for="bn-consolidation-mode">Período</label>
                    <select class="form-select" name="consolidado" id="bn-consolidation-mode">
                        <?php foreach (['mes' => 'Mes', 'anio' => 'Año', 'todos' => 'Todos los años'] as $value => $label): ?>
                            <option value="<?= $value ?>"<?= $mode === $value ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="bn-consolidation-year">Año</label>
                    <input class="form-control" id="bn-consolidation-year" name="anio" type="number" min="1000" max="9999" value="<?= $selectedYear ?>" required>
                    <label for="bn-consolidation-month">Mes</label>
                    <select class="form-select" id="bn-consolidation-month" name="mes">
                        <?php foreach ($monthNames as $number => $name): ?>
                            <option value="<?= $number ?>"<?= $consolidatedMonth === $number ? ' selected' : '' ?>><?= $name ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="trace-row-btn trace-row-btn--primary" type="submit">Consultar</button>
                </form>
                <?php if ($consolidation['options']): ?>
                    <form class="bn-overlaps" method="get" action="<?= n360_bn_page([], '#bn-consolidado') ?>">
                        <input type="hidden" name="anio" value="<?= $selectedYear ?>">
                        <input type="hidden" name="mes" value="<?= $consolidatedMonth ?>">
                        <input type="hidden" name="consolidado" value="<?= $mode ?>">
                        <fieldset>
                            <legend>Archivos con fechas superpuestas</legend>
                            <p>Elige los archivos que quieres sumar. Los archivos sin cruce se incluyen automáticamente.</p>
                            <div class="bn-overlap-list">
                                <?php $selectedArchives = array_map('intval', $consolidation['selected']); ?>
                                <?php foreach ($consolidation['options'] as $entry): ?>
                                    <label>
                                        <input type="checkbox" name="incluir[]" value="<?= (int)$entry['id'] ?>"<?= in_array((int)$entry['id'], $selectedArchives, true) ? ' checked' : '' ?>>
                                        <span><strong><?= n360_bn_h($entry['archivo_nombre']) ?></strong>
                                            <small><?= n360_bn_h(n360_bn_day($entry['periodo_desde']) . ' al ' . n360_bn_day($entry['periodo_hasta'])) ?></small>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <button class="trace-row-btn" type="submit">Aplicar selección</button>
                        <?php if ($consolidation['selectedOverlap']): ?>
                            <p class="bn-overlap-note" role="status">Los archivos incluidos tienen fechas en común. Revisa la selección antes de usar los totales.</p>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($detail !== null): ?>
            <section class="trace-panel bn-panel" aria-labelledby="bn-detail-title" id="bn-movimientos" tabindex="-1">
                <div class="trace-panel__head">
                    <div>
                        <h2 id="bn-detail-title"><?= $mode === null ? 'Estado de cuenta' : 'Movimientos consolidados' ?></h2>
                        <p class="bn-filename"><?= n360_bn_h(match ($mode) {
                            'mes' => $monthNames[$consolidatedMonth] . ' ' . $selectedYear,
                            'anio' => (string)$selectedYear,
                            'todos' => 'Todos los años',
                            default => $detail['file']['archivo_nombre'],
                        }) ?></p>
                    </div>
                    <?php if ($mode === null): ?>
                        <div class="trace-panel-tools">
                            <span class="trace-count"><?= number_format((int)$detail['file']['total_filas']) ?> filas</span>
                            <a class="trace-row-btn" href="<?= n360_bn_page(['accion' => 'descargar', 'archivo' => $fileId]) ?>">
                                <i class="bi bi-download" aria-hidden="true"></i> Descargar Excel
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
                <div id="bn-archive-tables" data-bn-context="<?= n360_bn_page($detailParams) ?>"
                     data-bn-csrf="<?= n360_bn_h(n360_csrf_token('conta_bn_filtros')) ?>"
                     data-bn-grid="<?= n360_bn_h(json_encode($grid, JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                    <?php n360_bn_render_tabs('bn-archivo', $archiveTab, $mode === null ? 'Estado de cuenta' : 'Consolidado', $detailParams + ['pagina' => $detail['page']]); ?>
                    <div id="bn-archivo-resumen" class="trace-table-wrap bn-sheet-scroll" role="tabpanel" tabindex="0"
                         aria-labelledby="bn-archivo-resumen-tab"<?= $archiveTab === 'resumen' ? '' : ' hidden' ?>>
                        <?php n360_bn_summary_table($detail['summary'], $mode); ?>
                    </div>
                    <div id="bn-archivo-detallado" role="tabpanel" aria-labelledby="bn-archivo-detallado-tab"<?= $archiveTab === 'detallado' ? '' : ' hidden' ?>>
                        <div class="bn-grid-bar">
                            <span><?= number_format($detail['count']) ?> filas<?= $grid['filters'] ? ' con los filtros aplicados' : '' ?></span>
                            <?php if ($grid['filters'] || $grid['sort']): ?>
                                <a class="trace-row-btn" href="<?= n360_bn_page($detailBase + ['tabla' => 'detallado'], '#bn-movimientos') ?>">Limpiar filtros y orden</a>
                            <?php endif; ?>
                        </div>
                        <div class="trace-table-wrap bn-sheet-scroll" tabindex="0" role="region" aria-label="Filas del estado de cuenta">
                            <table class="trace-table bn-table bn-sheet-table bn-movement-table">
                                <?php n360_bn_table_head($detailColumns, $amountColumns, $grid); ?>
                                <tbody>
                                <?php if (!$detail['rows']): ?>
                                    <tr><td class="trace-empty" colspan="<?= count($detailColumns) ?>">No hay filas para esta consulta.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($detail['rows'] as $row): ?>
                                    <?php $summaryRow = $row['tipo_fila'] !== 'MOVIMIENTO'; ?>
                                    <tr<?= $summaryRow ? ' class="bn-summary-row"' : '' ?>>
                                        <?php foreach ($detailColumns as $key => $label): ?>
                                            <?php $value = match ($key) {
                                                'dia' => n360_bn_day($row[$key]),
                                                'tipo_fila' => $rowTypes[$row[$key]],
                                                default => $row[$key],
                                            }; ?>
                                            <td class="bn-cell--<?= $key ?><?= in_array($key, $amountColumns, true) ? ' text-end text-nowrap' : '' ?>">
                                                <?php if ($summaryRow && $key === 'tipo_fila'): ?>
                                                    <span class="trace-status bn-summary-type"><?= n360_bn_h($value) ?></span>
                                                <?php elseif ($key === 'peajes' && $value === 'Peajes'): ?>
                                                    <span class="trace-status is-active">Peajes</span>
                                                <?php else: ?>
                                                    <?= n360_bn_h($value) ?>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($detail['pages'] > 1): ?>
                            <?php $detailPageParams = $detailParams + ['tabla' => 'detallado']; ?>
                            <nav class="bn-pagination" aria-label="Páginas de movimientos">
                                <?php if ($detail['page'] > 1): ?>
                                    <a class="trace-row-btn" href="<?= n360_bn_page($detailPageParams + ['pagina' => $detail['page'] - 1], '#bn-movimientos') ?>">
                                        <i class="bi bi-chevron-left" aria-hidden="true"></i> Anterior
                                    </a>
                                <?php endif; ?>
                                <span>Página <?= $detail['page'] ?> de <?= $detail['pages'] ?></span>
                                <?php if ($detail['page'] < $detail['pages']): ?>
                                    <a class="trace-row-btn" href="<?= n360_bn_page($detailPageParams + ['pagina' => $detail['page'] + 1], '#bn-movimientos') ?>">
                                        Siguiente <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                    </a>
                                <?php endif; ?>
                            </nav>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <dialog class="bn-filter-dialog" id="bn-filter-dialog" aria-labelledby="bn-filter-title">
                <form id="bn-filter-form">
                    <div class="bn-filter-head">
                        <h2 id="bn-filter-title">Filtrar columna</h2>
                        <button class="trace-row-btn" type="button" data-bn-filter-close aria-label="Cerrar filtro">×</button>
                    </div>
                    <div class="bn-filter-content">
                        <label for="bn-filter-order">Orden</label>
                        <select class="form-select" id="bn-filter-order">
                            <option value="">Orden original</option>
                            <option value="asc">Ascendente</option>
                            <option value="desc">Descendente</option>
                        </select>
                        <div class="bn-filter-range" id="bn-filter-range" hidden>
                            <div><label for="bn-filter-min">Desde</label><input class="form-control" id="bn-filter-min"></div>
                            <div><label for="bn-filter-max">Hasta</label><input class="form-control" id="bn-filter-max"></div>
                        </div>
                        <div class="bn-filter-search">
                            <label for="bn-filter-search">Buscar valores</label>
                            <div>
                                <input class="form-control" type="search" id="bn-filter-search">
                                <button class="trace-row-btn" id="bn-filter-search-button" type="button">Buscar</button>
                            </div>
                        </div>
                        <p class="bn-filter-status" id="bn-filter-status" role="status"></p>
                        <div class="bn-filter-values" id="bn-filter-values" aria-label="Valores del encabezado"></div>
                        <div class="bn-filter-paging">
                            <button class="trace-row-btn" id="bn-filter-more" type="button" hidden>Ver más valores</button>
                            <span id="bn-filter-selected" aria-live="polite"></span>
                        </div>
                        <p class="bn-filter-error" id="bn-filter-error" role="alert"></p>
                    </div>
                    <div class="bn-filter-actions">
                        <button class="trace-row-btn" id="bn-filter-clear" type="button">Limpiar columna</button>
                        <button class="trace-row-btn trace-row-btn--primary" type="submit">Aplicar</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>
        <?php n360_render_content_separator('bottom'); ?>
    </div>
</main>
<?php n360_render_footer(); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/contabilidad_bn_n360.js?tablas=1') ?>"></script>
<script src="<?= n360_asset('assets/js/contabilidad_bn_filtros_n360.js?consulta=1') ?>"></script>
</body>
</html>
