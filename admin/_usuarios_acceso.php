<?php
if (!defined('N360_ADMIN_CATALOG')) {
    http_response_code(403);
    exit;
}

function n360_access_response(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function n360_admin_change_access(mysqli $conn): void
{
    $actor = (int)($_SESSION['id_usuario'] ?? 0);
    $token = $_POST['csrf_token'] ?? null;
    if ($actor < 1 || ($_SESSION['web_rol'] ?? '') !== 'Admin' || !is_string($token)
        || !n360_verify_csrf($token, 'usuarios_acceso')) {
        n360_access_response(403, 'Solicitud no autorizada. Recarga la página.');
    }
    $id = filter_var($_POST['id_usuario'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = $_POST['accion'] ?? '';
    if (!$id || !in_array($action, ['bloquear', 'desbloquear'], true)) {
        n360_access_response(400, 'Usuario o acción inválidos.');
    }
    if ($id === $actor) {
        n360_access_response(403, 'No puedes cambiar tu propio acceso.');
    }

    $block = $action === 'bloquear' ? 1 : 0;
    try {
        $db = n360_audit_db();
        if (!$conn->begin_transaction()) throw new RuntimeException();
        // Bloquear ambas filas en el mismo orden evita que dos administradores
        // se quiten el acceso mutuamente con solicitudes simultáneas.
        $stmt = $conn->prepare('SELECT id_usuario, usuario, web_rol, web_bloqueado
            FROM tb_usuarios WHERE id_usuario IN (?, ?) ORDER BY id_usuario FOR UPDATE');
        $stmt->bind_param('ii', $actor, $id);
        $stmt->execute();
        $users = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), null, 'id_usuario');
        $stmt->close();
        if (($users[$actor]['web_rol'] ?? '') !== 'Admin' || (string)$users[$actor]['web_bloqueado'] !== '0') {
            $conn->rollback();
            n360_access_response(403, 'Tu cuenta no tiene autorización para esta acción.');
        }
        if (!isset($users[$id]) || (string)$users[$id]['web_bloqueado'] !== (string)(1 - $block)) {
            $conn->rollback();
            n360_access_response(409, 'La cuenta cambió o ya no existe. Recarga la página.');
        }

        $stmt = $conn->prepare('UPDATE tb_usuarios SET web_bloqueado = ? WHERE id_usuario = ?');
        $stmt->bind_param('ii', $block, $id);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException();
        $stmt->close();

        // Publicar la revocación antes de liberar las filas. Si SQLite no permite
        // guardar el cambio, se revierte MySQL y se informa al administrador.
        $eventId = n360_audit_transaction($db, static function () use ($db, $block, $users, $actor, $id) {
            $now = time();
            if ($block) {
                $version = $db->prepare('INSERT INTO audit_settings (name, value) VALUES (?, ?)
                    ON CONFLICT(name) DO UPDATE SET value = excluded.value');
                $version->execute(['web_access:' . $id, bin2hex(random_bytes(16))]);
                $close = $db->prepare('UPDATE audit_sessions SET closed_at = ? WHERE user_id = ? AND closed_at IS NULL');
                $close->execute([$now, $id]);
            }
            $admin = '#' . $actor . ' @' . n360_audit_text($users[$actor]['usuario'], 120);
            n360_audit_event($db, $now, $block ? 'web_block' : 'web_unblock', $admin,
                [$id, n360_audit_text($users[$id]['usuario'], 120)], n360_audit_session_key($db),
                'admin', 'admin/usuarios.php', n360_audit_client());
            return $db->lastInsertId();
        });
        if (!$conn->commit()) throw new RuntimeException();
    } catch (Throwable $error) {
        try {
            if (isset($eventId)) {
                $db->prepare("UPDATE audit_events SET kind = 'web_uncertain' WHERE id = ?")->execute([$eventId]);
            }
        } catch (Throwable $ignored) {
            error_log('Norte360: no se pudo marcar el evento de acceso web sin confirmar.');
        }
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        n360_access_response(503, 'No se pudo confirmar el cambio. Recarga la página y verifica el estado.');
    }
    n360_access_response(200, $block ? 'Acceso web bloqueado.' : 'Acceso web habilitado.');
}
