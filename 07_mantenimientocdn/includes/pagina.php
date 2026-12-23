<?php
if (!isset($mntPagina)) exit;
ob_start();
date_default_timezone_set('America/Lima');
require_once __DIR__ . '/../../layout/session_start_n360.php';
require_once __DIR__ . '/../../layout/security_n360.php';
define('N360_LAYOUT', true);
define('N360_BASE_URL', '../');
require_once __DIR__ . '/../../layout/sidebar_n360.php';
if (!isset($_SESSION['usuario']) || (int)($_SESSION['id_usuario'] ?? 0) < 1) {
    header('Location: ../login/login.php');
    exit;
}
if (!mnt_consulta()) {
    header('Location: ../login/none_permisos.php?vista=Mantenimiento');
    exit;
}
require_once __DIR__ . '/../../layout/header_n360.php';
require_once __DIR__ . '/../../layout/footer_n360.php';
require_once __DIR__ . '/../../layout/content_n360.php';
require_once __DIR__ . '/datos.php';
header('Cache-Control: private, no-store');
n360_send_security_headers();
function mnt_h(string $text): string { return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$items = [];
foreach (mnt_menu()['grupos'] as $group) {
    foreach ($group['items'] as $item) $items[basename($item['url'], '.php')] = $item;
}
$title = $items[$mntPagina]['titulo'];
$errorMessage = '';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    define('ACCESS_GRANTED', true);
    require __DIR__ . '/../../.c0nn3ct/db_securebd2.php';
    $conn->set_charset('utf8mb4');
    $data = mnt_datos($conn, $mntPagina);
    $data['perms'] = array_values(array_filter(array_keys(MNT_PERMISOS), 'mnt_escritura'));
    $data['almacen'] = mnt_salida();
    $data['csrf'] = n360_csrf_token('mnt');
    $data['title'] = $title;
    $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(503);
    $errorMessage = $error instanceof DomainException ? $error->getMessage() :
        'No se pudieron consultar los datos. Verifica el esquema de Mantenimiento y vuelve a intentarlo.';
    error_log('Mantenimiento · ' . $mntPagina . ' · ' . get_class($error) . ' ' . $error->getCode());
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= mnt_h($title) ?> · Mantenimiento | Norte360</title>
<link rel="icon" href="<?= n360_asset('img/norte360.png') ?>">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<?php foreach (['header_n360','sidebar_n360','main_n360','footer_n360','content_n360'] as $css): ?>
<link rel="stylesheet" href="<?= n360_asset("assets/css/$css.css") ?>">
<?php endforeach ?>
<link rel="stylesheet" href="<?= n360_asset('assets/css/mantenimiento/modulo.css?rev=' . filemtime(__DIR__.'/../../assets/css/mantenimiento/modulo.css')) ?>">
</head>
<body class="n360-body">
<?php
n360_render_header(['title' => 'Mantenimiento', 'subtitle' => $title]);
n360_render_sidebar();
if (isset($conn) && $conn instanceof mysqli) $conn->close();
?>
<main class="main-content n360-main n360-main--module n360-main--compact-access mt-page" data-page="<?= mnt_h($mntPagina) ?>">
<div class="n360-main__inner">
<?php n360_render_content_separator('top'); ?>
<header class="mt-heading">
    <div class="mt-title">
        <span class="mt-kicker"><i class="bi bi-tools" aria-hidden="true"></i>Mantenimiento de flota</span>
        <h1><?= mnt_h($title) ?></h1>
        <div id="mt-context"></div>
    </div>
    <div class="mt-coach" aria-hidden="true"></div>
    <div id="mt-tools" class="mt-actions"></div>
</header>
<nav class="mt-tabs" aria-label="Mantenimiento">
<?php foreach ($items as $key => $item): ?>
    <a href="<?= mnt_h($key) ?>.php" <?= $key === $mntPagina ? 'aria-current="page"' : '' ?>><i class="<?= mnt_h($item['icono']) ?>"></i><?= mnt_h($item['titulo']) ?></a>
<?php endforeach ?>
</nav>
<?php if ($errorMessage): ?>
    <p class="mt-error" role="alert"><?= mnt_h($errorMessage) ?></p>
<?php else: ?>
    <div id="mt-status" role="status"></div>
    <div id="mt-metrics" class="mt-metrics" hidden></div>
    <div id="mt-filters" class="mt-filters"></div>
    <div id="mt-selection" class="mt-selection" hidden></div>
    <section id="mt-results" aria-label="Resultados"></section>
    <noscript>Activa JavaScript para consultar el módulo.</noscript>
    <dialog id="mt-dialog" aria-labelledby="mt-dialog-title"></dialog>
    <script id="mt-data" type="application/json"><?= $json ?></script>
<?php endif ?>
<?php n360_render_content_separator('bottom'); ?>
</div>
</main>
<?php n360_render_footer(); ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
<?php if (!$errorMessage): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
<script src="<?= n360_asset('assets/js/mantenimiento/modulo.js?rev=' . filemtime(__DIR__.'/../../assets/js/mantenimiento/modulo.js')) ?>"></script>
<?php endif ?>
</body>
</html>
