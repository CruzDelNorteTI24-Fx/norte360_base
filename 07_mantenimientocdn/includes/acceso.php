<?php
// Código de vista => capacidad específica. Cada una también permite consultar el módulo.
const MNT_PERMISOS = [
    'm-ver' => 'Consultar Mantenimiento',
    'm-actividades' => 'Administrar actividades',
    'm-programar' => 'Crear y editar programaciones',
    'm-proceso' => 'Iniciar trabajos',
    'm-finalizar' => 'Cerrar trabajos y asociar salidas',
    'm-anular' => 'Anular programaciones',
];

function mnt_consulta(): bool
{
    foreach (MNT_PERMISOS as $code => $_) {
        if (n360_puede_vista_en_modulo(8, $code)) return true;
    }
    return false;
}

function mnt_escritura(string $code): bool
{
    return isset(MNT_PERMISOS[$code]) && $code !== 'm-ver' &&
        (n360_is_admin() || (n360_puede_vista_en_modulo(8, $code) && !empty($_SESSION['mnt_escritura'][$code])));
}

function mnt_salida(): bool
{
    return mnt_escritura('m-finalizar') && (n360_puede_vista_en_modulo(3, 'a-register')
        || n360_puede_vista_en_modulo(3, 'a-formulreg'));
}

function mnt_menu(): array
{
    $groups = [
        'Panel general' => [
            'index' => ['Tablero', 'speedometer2'],
            'calendario' => ['Calendario mensual', 'calendar3'],
        ],
        'Planificación' => [
            'actividades' => ['Catálogo de actividades', 'list-check'],
            'programacion' => ['Programación', 'calendar-plus'],
        ],
        'Gestión de taller' => [
            'pendientes' => ['Pendientes', 'clock-history'],
            'en_proceso' => ['En proceso', 'tools'],
            'realizados' => ['Realizados', 'check2-circle'],
        ],
        'Historial y reportes' => [
            'historial_bus' => ['Historial por unidad', 'bus-front'],
            'historial_fecha' => ['Historial por fecha', 'calendar-range'],
        ],
    ];
    $menu = [];
    foreach ($groups as $title => $links) {
        $items = [];
        foreach ($links as $path => [$label, $icon]) {
            $items[] = ['titulo' => $label, 'icono' => 'bi bi-' . $icon,
                'url' => '07_mantenimientocdn/' . $path . '.php', 'modulo' => 8,
                'vistas' => array_keys(MNT_PERMISOS), 'vista_en_modulo' => true];
        }
        $menu[] = ['titulo' => $title, 'items' => $items];
    }
    return ['id' => 'mantenimiento_mecanico', 'titulo' => 'Mantenimiento',
        'icono' => 'bi bi-tools', 'modulo' => 8, 'grupos' => $menu];
}
