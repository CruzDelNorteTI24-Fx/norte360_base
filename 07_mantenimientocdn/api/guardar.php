<?php
ob_start();
require_once __DIR__ . '/../../layout/session_start_n360.php';
require_once __DIR__ . '/../../layout/security_n360.php';
define('N360_LAYOUT', true);
require_once __DIR__ . '/../../layout/sidebar_n360.php';
require_once __DIR__ . '/../includes/datos.php';
require_once __DIR__ . '/../includes/operaciones.php';
date_default_timezone_set('America/Lima');

function mnt_responder(int $status, string $message): void
{
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code($status);
    echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') mnt_responder(405, 'Usa POST.');
$user = (int)($_SESSION['id_usuario'] ?? 0);
if (!$user || !isset($_SESSION['usuario'])) mnt_responder(401, 'Inicia sesión de nuevo.');
if (!n360_verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null, 'mnt')) mnt_responder(403, 'Actualiza la página.');
$input = json_decode(file_get_contents('php://input'), true);
$action = $input['accion'] ?? '';
$actions = ['actividad' => 'm-actividades', 'programar' => 'm-programar', 'iniciar' => 'm-proceso',
    'finalizar' => 'm-finalizar', 'anular' => 'm-anular'];
if (!is_string($action) || !isset($actions[$action])) mnt_responder(422, 'Acción inválida.');
if (!mnt_escritura($actions[$action])) mnt_responder(403, 'No tienes permiso para esta acción.');
// PHP serializa las peticiones de una sesión. Evitar dos altas por doble envío del mismo formulario.
$key = $input['envio'] ?? null;
if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{10,80}$/D', $key)) mnt_responder(422, 'Envío inválido.');
if (isset($_SESSION['mnt_envios'][$key])) mnt_responder(409, 'Este envío ya se registró. Actualiza la página.');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$transaction = false;
try {
    define('ACCESS_GRANTED', true);
    require __DIR__ . '/../../.c0nn3ct/db_securebd2.php';
    $conn->set_charset('utf8mb4');
    mnt_validar_modulo($conn);
    $conn->begin_transaction();
    $transaction = true;
    $now = date('Y-m-d H:i:s');
    $message = 'Cambios guardados.';
    if ($action === 'actividad') {
        mnt_actividad($conn, $input);
    } elseif ($action === 'programar') {
        mnt_programar($conn, $input, $user, $now);
    } else {
        $message = mnt_transicion($conn, $action, $input, $user, $now);
    }
    $conn->commit();
    $transaction = false;
    $_SESSION['mnt_envios'][$key] = true;
    $_SESSION['mnt_envios'] = array_slice($_SESSION['mnt_envios'], -40, null, true);
    $status = 200;
} catch (Throwable $error) {
    if ($transaction) $conn->rollback();
    $known = $error instanceof DomainException;
    $status = $known ? ($error->getCode() === 409 ? 409 : 422) : 500;
    $message = $known ? $error->getMessage() : 'No se pudo completar la operación. Actualiza antes de reintentar.';
    if (!$known) error_log('Mantenimiento · ' . $action . ' · ' . get_class($error) . ' ' . $error->getCode());
} finally {
    if (isset($conn) && $conn instanceof mysqli) $conn->close();
}
mnt_responder($status, $message);
