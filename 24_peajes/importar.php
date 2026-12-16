<?php
ob_start();
require_once __DIR__ . '/../layout/session_start_n360.php';
date_default_timezone_set('America/Lima');

define('N360_PEAJES', true);
require_once __DIR__ . '/lib/peajes_helpers.php';
require_once __DIR__ . '/lib/peajes_importar.php';

function pje_import_response(int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    ob_clean();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    pje_import_response(405, ['message' => 'Método no permitido.']);
}
if (!isset($_SESSION['usuario']) || !pje_can_import()) {
    $authenticated = isset($_SESSION['usuario']);
    if ($method === 'POST') {
        pje_import_response($authenticated ? 403 : 401, ['message' => $authenticated
            ? 'Se requiere permiso de escritura para importar peajes.' : 'Tu sesión venció. Inicia sesión nuevamente.']);
    }
    header('Location: ' . ($authenticated ? '../login/none_permisos.php?vista=Importar+peajes' : '../login/login.php'));
    exit;
}
header('Cache-Control: no-store');

if ($method === 'POST') {
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        pje_import_response(413, ['message' => 'El archivo supera el tamaño de carga permitido por el servidor.']);
    }
    $csrf = $_POST['csrf'] ?? '';
    if (!is_string($csrf) || !isset($_SESSION['pje_import_csrf']) || !hash_equals($_SESSION['pje_import_csrf'], $csrf)) {
        pje_import_response(419, ['message' => 'Recarga la página para renovar la sesión de importación.']);
    }

    $action = $_POST['action'] ?? '';
    $sheet = $_POST['sheet'] ?? '';
    if (!in_array($action, ['validate', 'import'], true) || !is_string($sheet) || strlen($sheet) > 124) {
        pje_import_response(400, ['message' => 'La acción o la hoja indicada no es válida.']);
    }
    $sheet = trim($sheet);
    $grouped = ($_POST['grouped'] ?? '') === '1';
    $userId = (int)$_SESSION['id_usuario'];
    $upload = $_FILES['file'] ?? [];
    $path = $upload['tmp_name'] ?? null;
    $name = $upload['name'] ?? null;
    if (in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        pje_import_response(413, ['message' => 'El archivo supera el tamaño de carga permitido.']);
    }
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
        || !is_string($name) || strcasecmp(pathinfo($name, PATHINFO_EXTENSION), 'xlsx') !== 0) {
        pje_import_response(400, ['message' => 'Selecciona un archivo Excel .xlsx.']);
    }
    if (filesize($path) > 32 * 1024 * 1024) {
        pje_import_response(413, ['message' => 'Selecciona un Excel de hasta 32 MB.']);
    }

    try {
        if (!class_exists(ZipArchive::class) || !class_exists(XMLReader::class) || !function_exists('simplexml_load_string')) {
            throw new RuntimeException('PHP requiere ZIP, XMLReader y SimpleXML para leer Excel.');
        }
        $signature = hash('sha256', json_encode([$userId, hash_file('sha256', $path), $sheet, $grouped], JSON_THROW_ON_ERROR));
        if ($action === 'import' && !hash_equals($_SESSION['pje_import_preview'] ?? '', $signature)) {
            pje_import_response(409, ['message' => 'Valida el archivo y las opciones seleccionadas antes de importar.']);
        }
        if ($action === 'validate') {
            unset($_SESSION['pje_import_preview']);
        }
        [$rows, $report] = pje_import_read($path, $sheet);
        if ($report['errors'] > 0) {
            pje_import_response(422, ['message' => 'Corrige los errores del Excel y vuelve a validar.', 'report' => $report]);
        }

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        define('ACCESS_GRANTED', true);
        require __DIR__ . '/../.c0nn3ct/db_securebd2.php';
        $conn->set_charset('utf8mb4');
        if ($action === 'validate') {
            pje_import_validate($conn, $rows, $report, $grouped);
            if ($report['errors'] === 0) {
                $_SESSION['pje_import_preview'] = $signature;
            }
            $conn->close();
            pje_import_response(200, ['message' => $report['errors'] ? 'Revisa los errores antes de importar.' : 'Validación completa.', 'report' => $report]);
        }

        $lockName = "SHA2(CONCAT(DATABASE(), ':peajes-importar'), 256)";
        $lock = pje_fetch_one($conn, "SELECT GET_LOCK($lockName, 5) AS acquired");
        if ((int)($lock['acquired'] ?? 0) !== 1) {
            pje_import_response(409, ['message' => 'Hay otra importación en curso. Intenta de nuevo en unos segundos.']);
        }
        $code = 'PJE-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(4)));
        try {
            $conn->begin_transaction();
            try {
                pje_import_validate($conn, $rows, $report, $grouped);
                $canSave = !$report['errors'] && (!$report['warnings'] || ($_POST['warnings'] ?? '') === '1');
                if ($canSave) {
                    pje_import_write($conn, $rows, $userId, (string)$_SESSION['usuario'], $code);
                    $conn->commit();
                } else {
                    $conn->rollback();
                }
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        } finally {
            $conn->query("DO RELEASE_LOCK($lockName)");
            $conn->close();
        }
        if (!$canSave) {
            pje_import_response(409, ['message' => 'Revisa la validación actual antes de confirmar la importación.', 'report' => $report]);
        }
        unset($_SESSION['pje_import_preview']);
        $_SESSION['pje_import_flash'] = "Se importaron " . number_format($report['rows']) . " filas. Código $code.";
        pje_import_response(200, ['saved' => true]);
    } catch (InvalidArgumentException $e) {
        pje_import_response(422, ['message' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('[Norte360 importar peajes] ' . get_class($e) . ' (' . $e->getCode() . ')');
        pje_import_response(500, ['message' => 'No se pudo completar la operación. Verifica la configuración de importación y vuelve a intentar.']);
    }
}

$_SESSION['pje_import_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['pje_import_csrf'];
$flash = $_SESSION['pje_import_flash'] ?? '';
unset($_SESSION['pje_import_flash']);
$history = [];
$historyError = '';
define('ACCESS_GRANTED', true);
require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';
try {
    $history = pje_fetch_all($conn, "SELECT fecha, codigo_importacion, cantidad_importaciones, usuario
        FROM tb_importaciones WHERE codigo_importacion LIKE 'PJE-%' ORDER BY id DESC LIMIT 12");
} catch (Throwable $e) {
    $historyError = 'No se pudo consultar el historial de importaciones.';
}

define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
require_once __DIR__ . '/../layout/sidebar_n360.php';
require_once __DIR__ . '/../layout/header_n360.php';
require_once __DIR__ . '/../layout/footer_n360.php';
require_once __DIR__ . '/../layout/content_n360.php';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Importar peajes | Norte360</title>
    <link rel="icon" href="<?= pje_h(n360_asset('img/norte360.png')) ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <?php foreach (['header', 'sidebar', 'main', 'footer', 'content', 'inventario_stock', 'peajes'] as $style): ?>
        <link rel="stylesheet" href="<?= pje_h(n360_asset('assets/css/' . $style . '_n360.css')) ?>">
    <?php endforeach; ?>
</head>
<body>
<?php n360_render_header(['title' => 'Peajes', 'subtitle' => 'Importación']); ?>
<?php n360_render_sidebar(); ?>
<main class="main-content n360-main n360-main--module">
    <?php n360_render_content_separator('top'); ?>
    <div class="n360-main__inner n360-stock-page pje-page">
        <section class="stock-hero pje-hero">
            <h1>Importar peajes</h1>
            <a class="stock-btn stock-btn--soft" href="index.php"><i class="bi bi-arrow-left"></i> Volver a Peajes</a>
        </section>

        <?php if ($flash !== ''): ?>
            <div class="alert alert-success" role="status"><?= pje_h($flash) ?></div>
        <?php endif; ?>
        <section class="card mb-3">
            <div class="card-body">
                <form id="pje-import-form" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf" value="<?= pje_h($csrf) ?>">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label for="pje-file" class="form-label">Plantilla Excel (.xlsx)</label>
                            <input id="pje-file" class="form-control" type="file" name="file" accept=".xlsx" required>
                        </div>
                        <div class="col-md-6">
                            <label for="pje-sheet" class="form-label">Nombre de la hoja</label>
                            <input id="pje-sheet" class="form-control" type="text" name="sheet" maxlength="31" placeholder="Primera hoja por defecto">
                        </div>
                    </div>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" id="pje-grouped" name="grouped" value="1">
                        <label class="form-check-label" for="pje-grouped">Facturas agrupadas</label>
                        <div class="form-text">Marca esta opción si el archivo trae varias pasadas de una misma factura. Incluye todas las pasadas de cada factura.</div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button type="submit" class="btn btn-outline-primary" id="pje-validate">Validar</button>
                        <button type="button" class="btn btn-primary" id="pje-confirm" disabled>Importar</button>
                    </div>
                </form>
            </div>
        </section>

        <div id="pje-import-status" role="status" aria-live="polite" hidden></div>
        <section id="pje-import-preview" class="card mb-3" hidden>
            <div class="card-body">
                <h2 class="h5">Validación del archivo</h2>
                <p id="pje-import-summary"></p>
                <div id="pje-import-issues"></div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <caption id="pje-preview-caption">Vista previa</caption>
                        <thead><tr>
                            <th>Fila</th><th>RUC</th><th>Tipo</th><th>Emisión</th><th>Comprobante</th>
                            <th>Placa</th><th>Total</th><th>Detracción</th><th>Factura de referencia</th>
                        </tr></thead>
                        <tbody id="pje-preview-rows"></tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="card">
            <div class="card-body">
                <h2 class="h5">Últimas importaciones</h2>
                <?php if ($historyError !== ''): ?>
                    <p class="text-danger mb-0"><?= pje_h($historyError) ?></p>
                <?php elseif (!$history): ?>
                    <p class="text-body-secondary mb-0">Aún no hay importaciones registradas.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Fecha</th><th>Código</th><th>Filas</th><th>Usuario</th></tr></thead>
                            <tbody><?php foreach ($history as $entry): ?>
                                <tr><td><?= pje_h($entry['fecha']) ?></td><td><?= pje_h($entry['codigo_importacion']) ?></td>
                                    <td><?= pje_h($entry['cantidad_importaciones']) ?></td><td><?= pje_h($entry['usuario']) ?></td></tr>
                            <?php endforeach; ?></tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php n360_render_content_separator('bottom'); ?>
</main>
<?php n360_render_footer(); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= pje_h(n360_asset('assets/js/peajes_importar.js')) ?>"></script>
</body>
</html>

