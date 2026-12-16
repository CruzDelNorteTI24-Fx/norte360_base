<?php
define('N360_ADMIN_CATALOG', true);
require_once __DIR__ . '/_admin_catalogos.php';
require_once __DIR__ . '/../layout/security_n360.php';
n360_send_security_headers();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/_usuarios_acceso.php';
    n360_admin_change_access($conn);
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}
$csrf = n360_csrf_token('usuarios_acceso');
$hasAccessColumn = n360_admin_has_column($conn, 'tb_usuarios', 'web_bloqueado');
$accessSelect = $hasAccessColumn ? 'u.web_bloqueado' : 'NULL';

$permisoLiveSelect = n360_admin_has_column($conn, 'tb_usuarios', 'prmso3nvivo')
    ? 'COALESCE(u.prmso3nvivo, 0)'
    : '0';
$permisoUnidadesSelect = n360_admin_has_column($conn, 'tb_usuarios', 'prmso3nunidades')
    ? 'COALESCE(u.prmso3nunidades, 0)'
    : '0';

$usuarios = n360_admin_query_all($conn, "
    SELECT
        u.id_usuario,
        u.usuario,
        u.nombre,
        u.DNI,
        u.web_rol,
        {$accessSelect} AS web_bloqueado,
        u.clm_usuarios_sede,
        u.clm_tra_imagen AS foto_usuario,
        {$permisoLiveSelect} AS prmso3nvivo,
        {$permisoUnidadesSelect} AS prmso3nunidades,
        s.clm_sedes_name AS sede_nombre,
        (
            SELECT t2.clm_tra_imagen
            FROM tb_trabajador t2
            WHERE t2.clm_tra_dni = u.DNI
              AND t2.clm_tra_imagen IS NOT NULL
              AND t2.clm_tra_imagen <> ''
            ORDER BY t2.clm_tra_id DESC
            LIMIT 1
        ) AS foto_trabajador
    FROM tb_usuarios u
    LEFT JOIN tb_sedes s ON s.clm_sedes_id = u.clm_usuarios_sede
    ORDER BY u.web_rol = 'Admin' DESC, u.nombre ASC, u.usuario ASC
");

$permisosPorUsuario = n360_admin_permissions_by_user($conn);
$admins = array_filter($usuarios, static fn($user) => (string)($user['web_rol'] ?? '') === 'Admin');
$conFoto = array_filter($usuarios, static fn($user) => !empty($user['foto_usuario']) || !empty($user['foto_trabajador']));

n360_admin_render_head('Usuarios', 'assets/css/admin_usuarios_n360.css');
?>
<?php n360_render_header(['title' => 'Usuarios', 'subtitle' => 'Administracion']); ?>
<?php n360_render_sidebar(); ?>

<main class="main-content n360-main n360-main--module n360-main--compact-access" role="main">
    <div class="n360-main__inner admin-cat-shell">
        <?php n360_render_content_separator('top'); ?>

        <section class="admin-cat-hero">
            <div>
                <span class="admin-cat-kicker"><i class="bi bi-people-fill" aria-hidden="true"></i> Administracion - Maestros</span>
                <h1>Usuarios</h1>
                <p>Gestiona el acceso a Norte360 Web y consulta los permisos de cada usuario.</p>
            </div>
        </section>

        <section class="admin-cat-kpis">
            <article class="admin-cat-kpi"><span>Usuarios</span><strong><?= count($usuarios) ?></strong></article>
            <article class="admin-cat-kpi"><span>Administradores</span><strong><?= count($admins) ?></strong></article>
            <article class="admin-cat-kpi"><span>Con foto</span><strong><?= count($conFoto) ?></strong></article>
            <article class="admin-cat-kpi"><span>Asignaciones</span><strong><?= array_sum(array_map('count', $permisosPorUsuario)) ?></strong></article>
        </section>

        <section class="admin-cat-panel">
            <div class="admin-cat-panel__head">
                <div>
                    <h2>Usuarios registrados</h2>
                    <p>El bloqueo web conserva los permisos y el acceso a la aplicación de escritorio.</p>
                </div>
                <a class="users-history" href="auditoria_sesiones.php?tab=bloqueos"><i class="bi bi-clock-history" aria-hidden="true"></i> Historial de bloqueos</a>
            </div>
            <?php if (!$hasAccessColumn): ?>
                <p class="admin-cat-note" role="alert">Falta instalar la columna web_bloqueado en la base del sitio.</p>
            <?php endif; ?>
            <div class="users-notice" role="status" id="users-notice"></div>
            <div class="admin-cat-table-wrap">
                <table class="admin-cat-table users-table">
                    <thead>
                        <tr>
                            <th>Usuario</th>
                            <th>Estado web</th>
                            <th>Acción</th>
                            <th>Rol</th>
                            <th>DNI</th>
                            <th>Sede</th>
                            <th>Permisos</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$usuarios): ?>
                        <tr><td colspan="7" class="admin-cat-empty">No se encontraron usuarios.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($usuarios as $usuario): ?>
                        <?php
                        $userId = (int)($usuario['id_usuario'] ?? 0);
                        $blocked = (int)$usuario['web_bloqueado'] === 1;
                        $self = $userId === (int)$_SESSION['id_usuario'];
                        $nombre = trim((string)($usuario['nombre'] ?? ''));
                        $username = trim((string)($usuario['usuario'] ?? ''));
                        $displayName = $nombre !== '' ? $nombre : $username;
                        $photo = n360_admin_photo_data_uri($usuario['foto_usuario'] ?: ($usuario['foto_trabajador'] ?? ''));
                        $isAdmin = (string)($usuario['web_rol'] ?? '') === 'Admin';
                        $permisos = $permisosPorUsuario[$userId] ?? [];
                        $permisosDirectos = [];
                        if ((int)($usuario['prmso3nvivo'] ?? 0) === 1) {
                            $permisosDirectos[] = 'Norte360 Live';
                        }
                        if ((int)($usuario['prmso3nunidades'] ?? 0) === 1) {
                            $permisosDirectos[] = 'Unidades activas';
                        }
                        ?>
                        <tr>
                            <td>
                                <div class="admin-cat-user">
                                    <span class="admin-cat-avatar">
                                        <?php if ($photo !== ''): ?>
                                            <img src="<?= $photo ?>" alt="Foto de <?= n360_admin_h($displayName) ?>">
                                        <?php else: ?>
                                            <?= n360_admin_h(n360_admin_initials($displayName)) ?>
                                        <?php endif; ?>
                                    </span>
                                    <span>
                                        <strong><?= n360_admin_h($displayName) ?></strong>
                                        <span>@<?= n360_admin_h($username) ?> · ID <?= $userId ?></span>
                                    </span>
                                </div>
                            </td>
                            <td>
                                <?php if ($hasAccessColumn): ?>
                                    <span class="admin-cat-chip users-state" data-blocked="<?= (int)$blocked ?>"><?= $blocked ? 'Bloqueado' : 'Habilitado' ?></span>
                                <?php else: ?>Pendiente<?php endif; ?>
                            </td>
                            <td>
                                <?php if ($self): ?>
                                    <span class="admin-cat-chip admin-cat-chip--muted">Tu cuenta</span>
                                <?php elseif ($hasAccessColumn): ?>
                                    <button type="button" class="users-action" data-id="<?= $userId ?>"
                                        data-user="<?= n360_admin_h('@' . $username) ?>" data-blocked="<?= (int)$blocked ?>" aria-haspopup="dialog">
                                        <i class="bi <?= $blocked ? 'bi-unlock' : 'bi-lock' ?>" aria-hidden="true"></i>
                                        <span><?= $blocked ? 'Desbloquear' : 'Bloquear' ?></span>
                                    </button>
                                <?php endif; ?>
                            </td>
                            <td><span class="admin-cat-chip <?= $isAdmin ? 'admin-cat-chip--admin' : '' ?>"><?= n360_admin_h($usuario['web_rol'] ?? 'Usuario') ?></span></td>
                            <td><?= n360_admin_h($usuario['DNI'] ?? 'No registrado') ?></td>
                            <td><?= n360_admin_h($usuario['sede_nombre'] ?: ($usuario['clm_usuarios_sede'] ?? 'No asignada')) ?></td>
                            <td>
                                <div class="admin-cat-chip-list">
                                    <?php if ($isAdmin): ?>
                                        <span class="admin-cat-chip admin-cat-chip--admin">Acceso administrador</span>
                                    <?php elseif (!$permisos): ?>
                                        <span class="admin-cat-chip admin-cat-chip--muted">Sin asignaciones</span>
                                    <?php else: ?>
                                        <?php foreach ($permisos as $permiso): ?>
                                            <span class="admin-cat-chip">
                                                <?= n360_admin_h($permiso['module']) ?> · <?= n360_admin_h($permiso['view']) ?>
                                            </span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <?php foreach ($permisosDirectos as $permisoDirecto): ?>
                                        <span class="admin-cat-chip"><?= n360_admin_h($permisoDirecto) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php n360_render_content_separator('bottom'); ?>
    </div>
</main>

<dialog id="users-dialog" aria-labelledby="users-title" aria-describedby="users-detail">
    <form method="post" action="usuarios.php">
        <input type="hidden" name="csrf_token" value="<?= n360_admin_h($csrf) ?>">
        <input type="hidden" name="id_usuario">
        <input type="hidden" name="accion">
        <h2 id="users-title"></h2>
        <p id="users-detail"></p>
        <p class="users-error" role="alert"></p>
        <div class="users-controls">
            <button type="button" autofocus>Cancelar</button>
            <button type="submit"></button>
        </div>
    </form>
</dialog>
<script src="<?= n360_asset('assets/js/admin_usuarios_n360.js') ?>"></script>
<?php n360_render_footer(); ?>
<?php n360_admin_render_close(); ?>
<?php $conn->close(); ?>
