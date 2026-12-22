<?php
define('ACCESS_GRANTED', true);

require_once __DIR__ . '/../layout/security_n360.php';
require_once __DIR__ . '/../layout/session_audit_n360.php';
n360_send_security_headers();
n360_start_secure_session();

function n360_login_photo_data_uri($blob): string {
    if (!is_string($blob) || $blob === '') {
        return '';
    }

    $mime = 'image/jpeg';
    if (function_exists('getimagesizefromstring')) {
        $info = @getimagesizefromstring($blob);
        if (is_array($info) && !empty($info['mime'])) {
            $mime = (string)$info['mime'];
        }
    }

    return 'data:' . $mime . ';base64,' . base64_encode($blob);
}

function n360_login_redirect_error(string $usuario = '', string $error = '1'): void {
    if ($error === '1') {
        n360_login_rate_register_failure($usuario);
    }

    header('Location: login.php?error=' . rawurlencode($error));
    exit();
}

function n360_login_column_exists(mysqli $conn, string $table, string $column): bool {
    $stmt = $conn->prepare("
        SELECT 1
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ss', $table, $column);
    if (!$stmt->execute()) {
        $stmt->close();
        return false;
    }

    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $exists;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit();
}

$usuario = trim((string)($_POST['usuario'] ?? ''));
$clave = trim((string)($_POST['clave'] ?? ''));
$csrfToken = (string)($_POST['csrf_token'] ?? '');

if (!n360_verify_csrf($csrfToken, 'login')) {
    n360_audit_login_failure('csrf');
    n360_login_redirect_error('', 'csrf');
}

if ($usuario === '' || $clave === '') {
    n360_audit_login_failure('incompleto');
    n360_login_redirect_error($usuario);
}

$rateStatus = n360_login_rate_status($usuario);
if (!empty($rateStatus['blocked'])) {
    n360_audit_login_failure('bloqueado');
    n360_login_redirect_error('', 'blocked');
}

require_once __DIR__ . '/../.c0nn3ct/db_securebd2.php';

$claveHash = hash('sha256', $clave);
$permisoUnidadesSelect = n360_login_column_exists($conn, 'tb_usuarios', 'prmso3nunidades')
    ? 'u.prmso3nunidades'
    : '0';

$stmt = $conn->prepare("
    SELECT
        u.id_usuario,
        u.usuario,
        u.contrasena,
        u.nombre,
        u.DNI,
        u.clm_usuarios_sede,
        u.web_rol,
        u.prmso3nvivo,
        {$permisoUnidadesSelect} AS prmso3nunidades,
        s.clm_sedes_name AS sede_nombre,
        u.clm_tra_imagen AS foto_usuario
    FROM tb_usuarios u
    LEFT JOIN tb_sedes s ON s.clm_sedes_id = u.clm_usuarios_sede
    LEFT JOIN tb_trabajador t ON t.clm_tra_id = (
        SELECT t2.clm_tra_id
        FROM tb_trabajador t2
        WHERE t2.clm_tra_dni = u.DNI
          AND t2.clm_tra_imagen IS NOT NULL
          AND t2.clm_tra_imagen <> ''
        ORDER BY t2.clm_tra_id DESC
        LIMIT 1
    )
    WHERE u.usuario = ?
    LIMIT 1
");

if (!$stmt) {
    n360_audit_login_failure('error_interno');
    n360_login_redirect_error($usuario);
}

$stmt->bind_param('s', $usuario);
$stmt->execute();
$resultado = $stmt->get_result();

if ($resultado->num_rows !== 1) {
    n360_audit_login_failure('credenciales');
    n360_login_redirect_error($usuario);
}

$fila = $resultado->fetch_assoc();
$stmt->close();
$claveBd = (string)($fila['contrasena'] ?? '');

if (!hash_equals($claveBd, $claveHash)) {
    n360_audit_login_failure('credenciales', (int)$fila['id_usuario'], (string)$fila['usuario']);
    n360_login_redirect_error($usuario);
}

n360_login_rate_clear($usuario);
try {
    $webVersion = n360_web_login_version($conn, (int)$fila['id_usuario']);
} catch (Throwable $error) {
    n360_audit_login_failure('error_interno');
    n360_login_redirect_error('', 'unavailable');
}
if ($webVersion === null) {
    n360_audit_login_failure('bloqueo_web', (int)$fila['id_usuario'], (string)$fila['usuario']);
    n360_login_redirect_error('', 'web_blocked');
}

$_SESSION = [];
session_regenerate_id(true);

$_SESSION['id_usuario'] = $fila['id_usuario'];
$_SESSION['n360_web_version'] = $webVersion;
$_SESSION['usuario'] = $fila['usuario'];
$_SESSION['web_rol'] = $fila['web_rol'];
$_SESSION['nombre'] = $fila['nombre'];
$_SESSION['DNI'] = $fila['DNI'];
$_SESSION['clm_usuarios_sede'] = $fila['clm_usuarios_sede'];
$_SESSION['clm_usuarios_sede_nombre'] = trim((string)($fila['sede_nombre'] ?? '')) !== ''
    ? $fila['sede_nombre']
    : $fila['clm_usuarios_sede'];
$_SESSION['prmso3nvivo'] = (int)($fila['prmso3nvivo'] ?? 0) === 1 ? 1 : 0;
$_SESSION['n360_live_perm'] = $_SESSION['prmso3nvivo'];
$_SESSION['n360_live_perm_checked'] = true;
$_SESSION['prmso3nunidades'] = (int)($fila['prmso3nunidades'] ?? 0) === 1 ? 1 : 0;
$_SESSION['n360_units_perm'] = $_SESSION['prmso3nunidades'];
$_SESSION['n360_units_perm_checked'] = true;

$_SESSION['n360_user_photo_checked'] = true;
$fotoPerfil = n360_login_photo_data_uri($fila['foto_usuario'] ?? null);
if ($fotoPerfil !== '') {
    $_SESSION['n360_user_photo'] = $fotoPerfil;
} else {
    unset($_SESSION['n360_user_photo']);
}

n360_audit_login_success();

if ($fila['web_rol'] === 'Admin') {
    $_SESSION['permisos'] = 'all';
    $_SESSION['vista_redirect'] = 'index.php';
    header('Location: ../index.php');
    exit();
}

$idUsuario = (int)$fila['id_usuario'];
$_SESSION['conta_bn_puede_importar'] = false;
$_SESSION['peajes_puede_importar'] = false;
$stmtPermiso = $conn->prepare('SELECT id_modulo, vista_redirect, tipo_permiso FROM tb_permisos WHERE id_usuario = ?');

if (!$stmtPermiso) {
    header('Location: none_permisos.php');
    exit();
}

$stmtPermiso->bind_param('i', $idUsuario);
$stmtPermiso->execute();
$resPermiso = $stmtPermiso->get_result();

if ($resPermiso->num_rows <= 0) {
    $_SESSION['permisos'] = [];
    $_SESSION['vistas'] = [];
    header('Location: none_permisos.php');
    exit();
}

$permisos = [];
$vistas = [];
require_once __DIR__ . '/../07_mantenimientocdn/includes/acceso.php';
$_SESSION['mnt_escritura'] = [];
$accesoMantenimiento = false;

while ($permiso = $resPermiso->fetch_assoc()) {
    $permisos[] = $permiso['id_modulo'];
    $vistas[] = $permiso['vista_redirect'];
    if ((int)$permiso['id_modulo'] === 8 && isset(MNT_PERMISOS[$permiso['vista_redirect']])) {
        $accesoMantenimiento = true;
        if (in_array($permiso['tipo_permiso'], ['escritura', 'lectura/escritura'], true)) {
            $_SESSION['mnt_escritura'][$permiso['vista_redirect']] = true;
        }
    }
    if ((int)$permiso['id_modulo'] === 12 && $permiso['vista_redirect'] === 'conta-banco-nacion'
        && $permiso['tipo_permiso'] === 'lectura/escritura') {
        $_SESSION['conta_bn_puede_importar'] = true;
    }
    if ((int)$permiso['id_modulo'] === 4 && $permiso['vista_redirect'] === 'peajes-importar'
        && $permiso['tipo_permiso'] === 'lectura/escritura') {
        $_SESSION['peajes_puede_importar'] = true;
    }
}

$_SESSION['permisos'] = $permisos;
$_SESSION['vistas'] = $vistas;

foreach ($permisos as $index => $modulo) {
    $vista = $vistas[$index];

    if ($modulo == 1) {
        if ($vista == 'checklist-limpieza') {
            header('Location: ../checklistlimpieza.php');
            exit();
        }
        if ($vista == 'checklist-carro') {
            header('Location: ../checklistcarro.php');
            exit();
        }
    } elseif ($modulo == 6) {
        if ($vista == 'r-gen') {
            header('Location: ../01_contratos/nregrcdn_h.php');
            exit();
        }
        if ($vista == 'z-gen') {
            header('Location: ../01_contratos/trabajadores/ver_listatrab.php');
            exit();
        }
        if ($vista == 'e-gen') {
            header('Location: ../01_entrevistas/reentrev.php');
            exit();
        }
        if ($vista == 'rrhh-registeralm') {
            header('Location: ../01_contratos/registro_almacen.php');
            exit();
        }
    } elseif ($modulo == 5) {
        if ($vista == 'c-limp') {
            header('Location: ../index.php');
            exit();
        }
        if ($vista == 'c-sab') {
            header('Location: ../01_amantenimiento/lista_cheklist.php');
            exit();
        }
        if ($vista == 'c-lalu') {
            header('Location: ../01_amantenimiento/lista_cheklist.php');
            exit();
        }
        if ($vista == 'check-datafecha') {
            header('Location: ../01_amantenimiento/checklist_datafecha.php');
            exit();
        }
    } elseif ($modulo == 4) {
        header('Location: ../24_peajes/index.php');
        exit();        
    } elseif ($modulo == 13) {
        header('Location: ../13_3ncomiendas/index.php');
        exit();        
    } elseif ($modulo == 9) {
        header('Location: ../01_fcombustible/historial_combustible.php');
        exit();        
    } elseif ($modulo == 12) {
        if ($vista === 'conta-banco-nacion') {
            header('Location: ../01_contabilidad/bn_estado_cuenta.php');
            exit();
        }
        header('Location: ../index.php');
        exit();        
    } elseif ($modulo == 10) {
        if ($vista == 'f-consalbus-ver' || $vista == 'f-consalbus-aprobar') {
            header('Location: ../01_flota/consolidado_salidas_buses.php');
            exit();
        }
        if ($vista == 'f-flotayoperaciones') {
            header('Location: ../index.php');
            exit();
        }
        if ($vista == 'f-placas') {
            header('Location: ../01_flota/gest_plac.php');
            exit();
        }
        if ($vista == 'f-fichas-informativas') {
            header('Location: ../01_flota/fichas_informativas.php');
            exit();
        }
        if ($vista == 'f-progcond') {
            header('Location: ../01_flota/programacion_condt.php');
            exit();
        }
        if ($vista == 'f-proghor') {
            header('Location: ../01_flota/programacion_horarios.php');
            exit();
        }
        if ($vista == 'f-conimp' || $vista == 'f-contcondtors-ver') {
            header('Location: ../01_flota/control_conductores_salidas.php');
            exit();
        }
    }
}

if ($accesoMantenimiento) {
    header('Location: ../07_mantenimientocdn/index.php');
    exit();
}
header('Location: none_permisos.php');
exit();
