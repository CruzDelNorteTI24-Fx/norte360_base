<?php
ob_start();
define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
define('N360_BN', true);

require_once __DIR__ . '/../layout/security_n360.php';
require_once __DIR__ . '/../layout/sidebar_n360.php';
require_once __DIR__ . '/bn_estado_cuenta_db.php';
require_once __DIR__ . '/bn_consulta_db.php';

n360_start_secure_session();
n360_send_security_headers();
date_default_timezone_set('America/Lima');

function n360_bn_report_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function n360_bn_report_json(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método no permitido.');
}
$dataRequest = ($_GET['accion'] ?? '') === 'datos';
if (empty($_SESSION['usuario']) || (int)($_SESSION['id_usuario'] ?? 0) <= 0) {
    if ($dataRequest) {
        n360_bn_report_json(['error' => 'La sesión expiró. Vuelve a iniciar sesión.'], 401);
    }
    header('Location: ../login/login.php');
    exit;
}
if (!n360_is_admin()) {
    if ($dataRequest) {
        n360_bn_report_json(['error' => 'El reporte de configuración de Peajes requiere el rol Admin.'], 403);
    }
    http_response_code(403);
    exit('El reporte de configuración de Peajes requiere el rol Admin.');
}

$year = filter_var($_GET['anio'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 9999]]);
$month = filter_var($_GET['mes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$monthStart = (new DateTimeImmutable())->setDate($year ?: (int)date('Y'), $month ?: (int)date('n'), 1);
$back = ['config' => 'peajes'];
if ($year) {
    $back['anio'] = $year;
}
if ($month) {
    $back['mes'] = $month;
}
$hasDates = $dataRequest || array_key_exists('desde', $_GET) || array_key_exists('hasta', $_GET);
$from = is_string($_GET['desde'] ?? null) ? $_GET['desde'] : ($hasDates ? '' : $monthStart->format('Y-m-d'));
$until = is_string($_GET['hasta'] ?? null) ? $_GET['hasta'] : ($hasDates ? '' : $monthStart->modify('last day of this month')->format('Y-m-d'));
$period = [$from, $until];
$error = '';
if ($hasDates && (!n360_bn_grid_value('fecha', $from) || !n360_bn_grid_value('fecha', $until) || $from > $until)) {
    $error = 'Elige fechas válidas. La fecha de inicio debe ser anterior o igual a la fecha de fin.';
    if ($dataRequest) {
        n360_bn_report_json(['error' => $error], 422);
    }
    http_response_code(422);
}
$chosen = [];
foreach ((array)($_GET['incluir'] ?? []) as $value) {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id) {
        $chosen[$id] = $id;
    }
}

$ready = false;
$selection = null;
$scopeKey = '';
if ($error === '') {
    try {
        if ($dataRequest) {
            session_write_close();
        }
        define('ACCESS_GRANTED', true);
        require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn->set_charset('utf8mb4');
        $ready = n360_bn_peajes_ready($conn);
        if (!$ready) {
            $error = 'Instala la tabla de combinaciones de Peajes para generar el reporte.';
            if ($dataRequest) {
                n360_bn_report_json(['error' => $error], 409);
            }
        } elseif ($hasDates) {
            $selection = n360_bn_consolidation($conn, $period, $chosen);
            $scopeKey = n360_bn_peajes_report_key($period, $selection);
            if ($dataRequest) {
                $scope = $_GET['alcance'] ?? null;
                if (!is_string($scope) || !hash_equals($scopeKey, $scope)) {
                    n360_bn_report_json(['error' => 'Vuelve a consultar las fechas para actualizar la selección de estados de cuenta.'], 409);
                }
                n360_bn_report_json(n360_bn_peajes_report($conn, $period, $selection));
            }
        }
    } catch (Throwable $failure) {
        $missing = $failure instanceof mysqli_sql_exception && (int)$failure->getCode() === 1146;
        $error = $missing ? 'El reporte requiere las tablas de estados de cuenta y de combinaciones de Peajes.'
            : 'No se pudo consultar el reporte de Peajes.';
        if (!$missing) {
            error_log('[Norte360 BN PDF Peajes] ' . get_class($failure) . ' (' . $failure->getCode() . ')');
        }
        if ($dataRequest) {
            n360_bn_report_json(['error' => $error], $missing ? 409 : 500);
        }
        http_response_code($missing ? 409 : 500);
    }
}

require_once __DIR__ . '/../layout/header_n360.php';
require_once __DIR__ . '/../layout/footer_n360.php';
require_once __DIR__ . '/../layout/content_n360.php';

$username = (string)($_SESSION['nombre'] ?? $_SESSION['usuario']);
$pdfReady = $selection !== null && ($selection['included'] || $selection['options']);
$selectedIds = array_map('intval', $selection['selected'] ?? []);
$withoutOverlap = count($selection['included'] ?? []) - count($selectedIds);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reporte PDF de Peajes | Norte360</title>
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
<?php n360_render_header(['title' => 'Reporte PDF de Peajes', 'subtitle' => 'Contabilidad']); ?>
<?php n360_render_sidebar(); ?>
<main class="main-content n360-main n360-main--module n360-main--compact-access">
    <div class="n360-main__inner trace-shell bn-page">
        <?php n360_render_content_separator('top'); ?>
        <header class="trace-hero bn-hero">
            <div class="trace-hero__mark"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i></div>
            <div class="trace-hero__copy">
                <span class="trace-kicker">Banco de la Nación</span>
                <h1>Reporte PDF de Peajes</h1>
                <p>Resumen y detalle de los movimientos que coinciden con las combinaciones configuradas.</p>
            </div>
            <a class="trace-hero__action" href="bn_estado_cuenta.php?<?= n360_bn_report_html(http_build_query($back)) ?>#bn-peajes">
                <i class="bi bi-arrow-left" aria-hidden="true"></i> Configurar Peajes
            </a>
        </header>

        <section class="trace-panel bn-panel" id="bn-report-period" tabindex="-1" aria-labelledby="bn-report-title">
            <div class="trace-panel__head"><h2 id="bn-report-title">Fecha del movimiento</h2></div>
            <form class="bn-inline-form" id="bn-report-dates" method="get" action="bn_reporte_peajes.php#bn-report-period">
                <?php foreach (array_diff_key($back, ['config' => true]) as $name => $value): ?>
                    <input type="hidden" name="<?= $name ?>" value="<?= $value ?>">
                <?php endforeach; ?>
                <label for="bn-report-from">Fecha de inicio</label>
                <input class="form-control" type="date" id="bn-report-from" name="desde"
                       value="<?= n360_bn_report_html($from) ?>" required>
                <label for="bn-report-until">Fecha de fin</label>
                <input class="form-control" type="date" id="bn-report-until" name="hasta"
                       value="<?= n360_bn_report_html($until) ?>" required>
                <button type="submit" class="trace-row-btn trace-row-btn--primary">Consultar</button>
            </form>
            <?php if ($error !== ''): ?>
                <p class="bn-peajes-filter-error" role="alert"><?= n360_bn_report_html($error) ?></p>
            <?php endif; ?>

            <?php if ($pdfReady): ?>
                <form class="bn-overlaps" id="bn-report-export" data-endpoint="bn_reporte_peajes.php?accion=datos"
                      data-files="<?= $withoutOverlap ?>" data-user="<?= n360_bn_report_html($username) ?>">
                    <input type="hidden" name="desde" value="<?= n360_bn_report_html($from) ?>">
                    <input type="hidden" name="hasta" value="<?= n360_bn_report_html($until) ?>">
                    <input type="hidden" name="alcance" value="<?= $scopeKey ?>">
                    <?php if ($selection['options']): ?>
                        <fieldset>
                            <legend>Estados de cuenta con fechas superpuestas</legend>
                            <p>Elige cuáles incluir. Los estados de cuenta sin cruce se incluyen automáticamente.</p>
                            <div class="bn-overlap-list">
                                <?php foreach ($selection['options'] as $file): ?>
                                    <?php $id = (int)$file['id']; ?>
                                    <label>
                                        <input type="checkbox" name="incluir[]" value="<?= $id ?>"<?= in_array($id, $selectedIds, true) ? ' checked' : '' ?>>
                                        <span><strong><?= n360_bn_report_html($file['archivo_nombre']) ?></strong>
                                            <small><?= n360_bn_report_html($file['periodo_desde'] . ' al ' . $file['periodo_hasta']) ?></small>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    <?php endif; ?>
                    <div class="trace-actions">
                        <button type="submit" class="trace-row-btn trace-row-btn--primary" disabled>
                            <i class="bi bi-download" aria-hidden="true"></i> Descargar PDF
                        </button>
                    </div>
                    <p class="bn-validation" id="bn-report-status" role="status" aria-live="polite"></p>
                    <noscript><p>Activa JavaScript para generar el PDF.</p></noscript>
                </form>
            <?php elseif ($selection !== null): ?>
                <p class="trace-empty">No hay estados de cuenta importados para estas fechas.</p>
            <?php endif; ?>
        </section>
        <?php n360_render_content_separator('bottom'); ?>
    </div>
</main>
<?php n360_render_footer(); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
<?php if ($pdfReady): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.4/jspdf.plugin.autotable.min.js"></script>
    <script src="<?= n360_asset('assets/js/formatos/plantillas/n360_pdf_a4.js') ?>"></script>
    <script src="<?= n360_asset('assets/js/formatos/reportes/bn_peajes_pdf.js?reporte=1') ?>"></script>
<?php endif; ?>
</body>
</html>
