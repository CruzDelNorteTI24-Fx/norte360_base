<?php
require_once __DIR__ . '/session_audit_n360.php';

// La versión sobrevive a la purga de eventos y al desbloqueo de la cuenta.
function n360_web_version(int $userId, bool $legacy = false): string
{
    $stmt = n360_audit_db()->prepare("SELECT value AS secret,
        (SELECT value FROM audit_settings WHERE name = ?) AS revision
        FROM audit_settings WHERE name = 'session_key'");
    $stmt->execute(['web_access:' . $userId]);
    $row = $stmt->fetch();
    if (!$row || empty($row['secret'])) throw new RuntimeException('Registro de acceso no disponible.');
    if ($legacy && $row['revision'] === null) return '';
    // Al reemplazar la base privada, las sesiones nuevas tampoco recuperan una versión inicial.
    return hash_hmac('sha256', 'web:' . $userId . ':' . $row['revision'], $row['secret']);
}

function n360_web_require_user(): void
{
    if (isset($_SESSION['usuario']) && (int)($_SESSION['id_usuario'] ?? 0) > 0) return;
    http_response_code(401);
    exit('Inicia sesión para continuar.');
}

function n360_web_check_session(): void
{
    if (!isset($_SESSION['usuario']) && !isset($_SESSION['id_usuario'])) return;

    $id = (int)($_SESSION['id_usuario'] ?? 0);
    try {
        // Las sesiones anteriores a la migración siguen vigentes hasta el primer bloqueo.
        $legacy = !isset($_SESSION['n360_web_version']);
        if ($id > 0 && n360_web_version($id, $legacy) === ($_SESSION['n360_web_version'] ?? '')) return;
    } catch (Throwable $error) {
        http_response_code(503);
        header('Cache-Control: no-store');
        exit('No se pudo verificar el acceso web. Intenta nuevamente en unos momentos.');
    }

    $_SESSION = [];
    session_destroy();
    header('Cache-Control: no-store');
    $message = 'Tu sesión ya no está vigente. Vuelve a iniciar sesión.';
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
        || strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0
        || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty') {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'message' => $message], JSON_UNESCAPED_UNICODE));
    }

    $page = str_replace('\\', '/', (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root = str_replace('\\', '/', dirname(__DIR__));
    $levels = substr_count(substr($page, strlen($root) + 1), '/');
    header('Location: ' . str_repeat('../', $levels) . 'login/login.php?error=revoked', true, 303);
    exit;
}

// Leer la versión antes de confirmar el estado actual en MySQL. Si un administrador
// está bloqueando la cuenta, la lectura espera a que termine su transacción.
function n360_web_login_version(mysqli $conn, int $id): ?string
{
    $version = n360_web_version($id);
    $stmt = $conn->prepare('SELECT web_bloqueado FROM tb_usuarios WHERE id_usuario = ? LOCK IN SHARE MODE');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (string)($row['web_bloqueado'] ?? '') === '0' ? $version : null;
}
