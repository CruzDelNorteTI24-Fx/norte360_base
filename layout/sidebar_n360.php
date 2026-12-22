<?php
if (!defined('N360_LAYOUT')) {
    exit('Acceso no permitido.');
}

require_once __DIR__ . '/../07_mantenimientocdn/includes/acceso.php';

function n360_base_url(string $path = ''): string {
    $base = defined('N360_BASE_URL') ? N360_BASE_URL : './';
    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function n360_is_admin(): bool {
    return ($_SESSION['web_rol'] ?? '') === 'Admin';
}

function n360_permisos(): array {
    return ($_SESSION['permisos'] ?? []) === 'all'
        ? []
        : (array)($_SESSION['permisos'] ?? []);
}

function n360_vistas(): array {
    return ($_SESSION['permisos'] ?? []) === 'all'
        ? []
        : (array)($_SESSION['vistas'] ?? []);
}

function n360_puede_modulo(int $idModulo): bool {
    if ($idModulo <= 0) return true;

    return n360_is_admin() || in_array($idModulo, n360_permisos());
}

function n360_puede_vista(string $vista): bool {
    return n360_is_admin() || in_array($vista, n360_vistas());
}

function n360_puede_vista_en_modulo(int $idModulo, string $vista): bool {
    if (n360_is_admin()) return true;

    $vistas = n360_vistas();
    foreach (n360_permisos() as $index => $modulo) {
        if ((int)$modulo === $idModulo && ($vistas[$index] ?? null) === $vista) return true;
    }

    return false;
}

function n360_puede_alguna_vista(array $vistas): bool {
    if (n360_is_admin()) return true;

    foreach ($vistas as $vista) {
        if (n360_puede_vista((string)$vista)) {
            return true;
        }
    }

    return false;
}

function n360_puede_item(array $item): bool {
    if (n360_is_admin()) return true;

    if (!empty($item['publico'])) {
        return true;
    }

    if (!empty($item['admin'])) {
        return false;
    }

    if (!empty($item['vistas'])) {
        if (!empty($item['vista_en_modulo'])) {
            foreach ($item['vistas'] as $vista) {
                if (n360_puede_vista_en_modulo((int)$item['modulo'], $vista)) return true;
            }
            return false;
        }
        return n360_puede_alguna_vista((array)$item['vistas']);
    }

    if (!empty($item['vista'])) {
        if (!empty($item['vista_en_modulo'])) {
            return n360_puede_vista_en_modulo((int)$item['modulo'], $item['vista']);
        }
        return n360_puede_vista($item['vista']);
    }

    if (!empty($item['modulo'])) {
        return n360_puede_modulo((int)$item['modulo']);
    }

    return false;
}

function n360_menu_config(): array {
    return [
            [
                'id' => 'panel',
                'titulo' => 'Panel principal',
                'icono' => 'bi bi-speedometer2',
                'modulo' => 0,
                'direct_url' => 'index.php',
                'grupos' => [
                    [
                        'titulo' => 'Inicio',
                        'items' => [
                            [
                                'titulo' => 'Panel principal',
                                'icono' => 'bi bi-house-door-fill',
                                'url' => 'index.php',
                                'publico' => true
                            ],
                        ]
                    ],
                ]
            ],
            [
                'id' => 'admin',
                'titulo' => 'Administracion',
                'icono' => 'bi bi-shield-lock-fill',
                'modulo' => 0,
                'grupos' => [
                    [
                        'titulo' => 'Sistema',
                        'items' => [
                            [
                                'titulo' => 'Permisos y accesos',
                                'icono' => 'bi bi-person-lock',
                                'url' => 'admin/permisos_mapa.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Auditoría de sesiones',
                                'icono' => 'bi bi-clock-history',
                                'url' => 'admin/auditoria_sesiones.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Formatos',
                                'icono' => 'bi bi-file-earmark-pdf-fill',
                                'url' => 'admin/documentacion.php',
                                'admin' => true
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Maestros',
                        'items' => [
                            [
                                'titulo' => 'Oficinas',
                                'icono' => 'bi bi-building',
                                'url' => 'admin/oficinas.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Controles de productos',
                                'icono' => 'bi bi-sliders',
                                'url' => 'admin/controles_productos.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Categorías',
                                'icono' => 'bi bi-tags',
                                'url' => 'admin/categorias.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Oficinas de Encomiendas',
                                'icono' => 'bi bi-signpost-2',
                                'url' => 'admin/encomiendas_oficinas.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Espacios',
                                'icono' => 'bi bi-grid-1x2-fill',
                                'url' => 'admin/espacios.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Anaqueles',
                                'icono' => 'bi bi-boxes',
                                'url' => 'admin/anaqueles.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Usuarios',
                                'icono' => 'bi bi-people-fill',
                                'url' => 'admin/usuarios.php',
                                'admin' => true
                            ],
                            [
                                'titulo' => 'Patrimonio',
                                'icono' => 'bi bi-gem',
                                'url' => 'admin/patrimonio.php',
                                'admin' => true
                            ],
                        ]
                    ],
                ]
            ],
            [
                'id' => 'rrhh',
                'titulo' => 'Recursos Humanos',
                'icono' => 'bi bi-people-fill',
                'modulo' => 6,
                'grupos' => [
                    [
                        'titulo' => 'Entrevistas',
                        'items' => [
                            [
                                'titulo' => 'Nueva entrevista',
                                'icono' => 'bi bi-clipboard-plus-fill',
                                'url' => '01_entrevistas/reentrev.php',
                                'vistas' => ['r-gen'],
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Ver entrevistas',
                                'icono' => 'bi bi-clipboard-data-fill',
                                'url' => '01_entrevistas/bvisentrevisaf.php',
                                'vistas' => ['r-gen'],                                
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Etapas de entrevistas',
                                'icono' => 'bi bi-kanban-fill',
                                'url' => '01_entrevistas/propukanban.php',
                                'vistas' => ['r-gen'],                                
                                'modulo' => 6
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Procesos',
                        'items' => [
                            [
                                'titulo' => 'Capacitaciones',
                                'icono' => 'bi bi-mortarboard-fill',
                                'url' => '01_contratos/ncapacitaciones.php',
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Solicitud para trabajador',
                                'icono' => 'bi bi-file-earmark-person-fill',
                                'url' => '01_contratos/tbvistacontratadosent.php',
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Registro de almacen',
                                'icono' => 'bi bi-box-arrow-in-down',
                                'url' => '01_contratos/registro_almacen.php',
                                'vistas' => ['rrhh-registeralm'],
                                'modulo' => 6
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Personal',
                        'items' => [
                            [
                                'titulo' => 'Nuevo trabajador',
                                'icono' => 'bi bi-person-plus-fill',
                                'url' => '01_contratos/nregrcdn_h.php',
                                'vistas' => ['e-gen', 'r-gen', 'z-gen'],
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Buscar trabajador',
                                'icono' => 'bi bi-search',
                                'url' => '01_contratos/nlaskdrcdn_h.php',
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Trabajadores',
                                'icono' => 'bi bi-people-fill',
                                'url' => '01_contratos/trabajadores/ver_personal.php',
                                'modulo' => 6
                            ],
                            [
                                'titulo' => 'Tabla de trabajadores',
                                'icono' => 'bi bi-table',
                                'url' => '01_contratos/trabajadores/ver_listatrab.php',
                                'modulo' => 6
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Documentación',
                        'items' => [
                            [
                                'titulo' => 'Actas de uniformes',
                                'icono' => 'bi bi-file-earmark-text-fill',
                                'url' => '01_contratos/actas_uniformes.php',
                                'vistas' => ['rrhh-registeralm'],
                                'modulo' => 6
                            ],
                        ]
                    ],
                ]
            ],
            [
                'id' => 'mantenimiento',
                'titulo' => 'Calidad',
                'icono' => 'bi bi-shield-check',
                'modulo' => 5,
                'grupos' => [
                    [
                        'titulo' => 'Generar checklist',
                        'items' => [
                            [
                                'titulo' => 'Nueva limpieza',
                                'icono' => 'bi bi-droplet-fill',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=1',
                                'vistas' => ['c-limp', 'c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Nuevo alcoholimetro',
                                'icono' => 'bi bi-clipboard2-pulse-fill',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=3',
                                'vistas' => ['c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Nueva fumigacion',
                                'icono' => 'bi bi-shield-check',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=4',
                                'vistas' => ['c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Nuevo embarque',
                                'icono' => 'bi bi-box-arrow-in-right',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=2',
                                'vistas' => ['c-sab'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Nueva operación',
                                'icono' => 'bi bi-box-arrow-in-right',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=5',
                                'vistas' => ['c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Nueva limpieza SEMANAL',
                                'icono' => 'bi bi-droplet-fill',
                                'url' => '01_amantenimiento/limpieza/mantcdn.php?id_tipo=6',
                                'vistas' => ['c-limp', 'c-lalu'],
                                'modulo' => 5
                            ],                            
                        ]
                    ],
                    [
                        'titulo' => 'Gestion',
                        'items' => [
                            [
                                'titulo' => 'Ver checklist',
                                'icono' => 'bi bi-ui-checks-grid',
                                'url' => '01_amantenimiento/lista_cheklist.php',
                                'vistas' => ['c-limp', 'c-sab', 'c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Fechas de checklist',
                                'icono' => 'bi bi-calendar2-event-fill',
                                'url' => '01_amantenimiento/checklist_datafecha.php',
                                'vistas' => ['check-datafecha'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Reportes por unidad',
                                'icono' => 'bi bi-file-earmark-pdf-fill',
                                'url' => '01_amantenimiento/checklist_reportes.php',
                                'admin' => true,
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Análisis CheckList',
                                'icono' => 'bi bi-bar-chart-line-fill',
                                'url' => '01_amantenimiento/checklist_analisis.php',
                                'admin' => true,
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Consolidado checklist',
                                'icono' => 'bi bi-clipboard2-data-fill',
                                'url' => '01_amantenimiento/checklist_consolidado.php',
                                'vistas' => ['c-limp', 'c-sab', 'c-lalu'],
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Calendario checklist',
                                'icono' => 'bi bi-calendar-check-fill',
                                'url' => '01_amantenimiento/calendario_cheklist.php',
                                'admin' => true,
                                'modulo' => 5
                            ],
                            [
                                'titulo' => 'Gestion checklist',
                                'icono' => 'bi bi-tags-fill',
                                'url' => '01_amantenimiento/gestionar_checklists.php',
                                'admin' => true,
                                'modulo' => 5
                            ],
                        ]
                    ],
                ]
            ],
            mnt_menu(),
            [
                'id' => 'inventario',
                'titulo' => 'Inventario',
                'icono' => 'bi bi-box-seam-fill',
                'modulo' => 3,
                'grupos' => [
                    [
                        'titulo' => 'Catálogo',
                        'items' => [
                            [
                                'titulo' => 'Código de barra',
                                'icono' => 'bi bi-upc-scan',
                                'url' => '01_almacen/scanner.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Anaqueles y etiquetas',
                                'icono' => 'bi bi-grid-3x3-gap-fill',
                                'url' => '01_almacen/anaqueles_etiquetas.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Trazabilidad de etiquetas',
                                'icono' => 'bi bi-upc-scan',
                                'url' => '01_almacen/trazabilidad_etiquetas.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Catálogo productos',
                                'icono' => 'bi bi-card-list',
                                'url' => '01_almacen/gen_np9823.php',
                                'admin' => true,
                                'modulo' => 3
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Stock',
                        'items' => [
                            [
                                'titulo' => 'Inventario',
                                'icono' => 'bi bi-clipboard-data-fill',
                                'url' => '01_almacen/inventario.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Historial de stocks',
                                'icono' => 'bi bi-clock-history',
                                'url' => '01_almacen/historial_stock.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Kardex',
                                'icono' => 'bi bi-journal-text',
                                'url' => '01_almacen/kardex.php',
                                'admin' => true,
                                'modulo' => 3
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Operación',
                        'items' => [
                            [
                                'titulo' => 'Registrar movimiento',
                                'icono' => 'bi bi-box-arrow-in-down',
                                'url' => '01_almacen/formulario_movalm.php',
                                'vistas' => ['a-register', 'a-formulreg'],
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Movimientos de almacen',
                                'icono' => 'bi bi-arrow-left-right',
                                'url' => '01_almacen/movimientos_ofi.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Notas de almacen',
                                'icono' => 'bi bi-receipt-cutoff',
                                'url' => '01_almacen/notas_almacen.php',
                                'modulo' => 3
                            ],
                            [
                                'titulo' => 'Auditoria de almacen',
                                'icono' => 'bi bi-clipboard2-check-fill',
                                'url' => '01_almacen/auditoria.php',
                                'vista' => 'a-auditoria',
                                'modulo' => 3
                            ],
                        ]
                    ],
                ]
            ],
            [
                'id' => 'contabilidad',
                'titulo' => 'Contabilidad',
                'icono' => 'bi bi-calculator-fill',
                'modulo' => 12,
                'grupos' => [
                    [
                        'titulo' => 'Activos fijos',
                        'items' => [
                            [
                                'titulo' => 'Registro de activos',
                                'icono' => 'bi bi-pc-display-horizontal',
                                'url' => '01_contabilidad/registro_activos.php',
                                'modulo' => 12,
                                'vista' => 'conta-registeralm'
                            ],
                            [
                                'titulo' => 'Trazabilidad de activos',
                                'icono' => 'bi bi-upc-scan',
                                'url' => '01_contabilidad/trazabilidad_activos.php',
                                'modulo' => 12
                            ],
                        ],
                    ],
                    [
                        'titulo' => 'Requerimientos',
                        'items' => [
                            [
                                'titulo' => 'Cotizaciones y requerimientos',
                                'icono' => 'bi bi-receipt-cutoff',
                                'url' => '01_contabilidad/requerimientos_cotizaciones.php',
                                'modulo' => 12,
                                'vista' => 'conta-permrequerim'
                            ],
                        ],
                    ],
                    [
                        'titulo' => 'Bancos',
                        'items' => [
                            [
                                'titulo' => 'Banco de la Nación',
                                'icono' => 'bi bi-bank',
                                'url' => '01_contabilidad/bn_estado_cuenta.php',
                                'modulo' => 12,
                                'vista' => 'conta-banco-nacion',
                                'vista_en_modulo' => true
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'combustible',
                'titulo' => 'Combustible',
                'icono' => 'bi bi-fuel-pump-fill',
                'modulo' => 9,
                'grupos' => [
                    [
                        'titulo' => 'CONTROL DE COMBUSTIBLE',
                        'items' => [
                            ['titulo' => 'Registro de combustible', 'icono' => 'bi bi-fuel-pump', 'url' => '01_fcombustible/registro_combustible.php', 'modulo' => 9, 'vista' => 'registdialga-combust'],
                            ['titulo' => 'Historial de combustible', 'icono' => 'bi bi-clock-history', 'url' => '01_fcombustible/historial_combustible.php', 'modulo' => 9],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'peajes',
                'titulo' => 'Peajes',
                'icono' => 'bi bi-signpost-2-fill',
                'modulo' => 4,
                'grupos' => [
                    [
                        'titulo' => 'Control de peajes',
                        'items' => [
                            [
                                'titulo' => 'Vista general',
                                'icono' => 'bi bi-receipt-cutoff',
                                'url' => '24_peajes/index.php',
                                'modulo' => 4
                            ],
                            [
                                'titulo' => 'Resumen por placa',
                                'icono' => 'bi bi-bus-front-fill',
                                'url' => '24_peajes/resumen_placas.php',
                                'modulo' => 4
                            ],
                            [
                                'titulo' => 'Control fisico',
                                'icono' => 'bi bi-clipboard2-check-fill',
                                'url' => '24_peajes/control_fisico.php',
                                'modulo' => 4
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'encomiendas',
                'titulo' => 'Encomiendas',
                'icono' => 'bi bi-box-seam-fill',
                'modulo' => 13,
                'grupos' => [
                    [
                        'titulo' => 'Operación de encomiendas',
                        'items' => [
                            [
                                'titulo' => 'Registro control encomienda',
                                'icono' => 'bi bi-send-plus-fill',
                                'url' => '13_3ncomiendas/registro.php',
                                'modulo' => 13,
                                'vista' => 'enc-register'
                            ],
                            [
                                'titulo' => 'Tracking',
                                'icono' => 'bi bi-signpost-split-fill',
                                'url' => '13_3ncomiendas/tracking.php',
                                'modulo' => 13,
                                'vista' => 'enc-tracking'
                            ],
                            [
                                'titulo' => 'Inventario de encomiendas',
                                'icono' => 'bi bi-list-check',
                                'url' => '13_3ncomiendas/inventario.php',
                                'modulo' => 13,
                                'vista' => 'enc-tracking'
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'flota',
                'titulo' => 'Flota y Operaciones',
                'icono' => 'bi bi-bus-front-fill',
                'modulo' => 10,
                'grupos' => [
                    [
                        'titulo' => 'Programación',
                        'items' => [
                            [
                                'titulo' => 'Relación de conductores',
                                'icono' => 'bi bi-person-vcard-fill',
                                'url' => '01_flota/programacion_condt.php',
                                'vista' => 'f-progcond'
                            ],
                            [
                                'titulo' => 'Programación de horarios',
                                'icono' => 'bi bi-calendar2-week-fill',
                                'url' => '01_flota/programacion_horarios.php',
                                'vista' => 'f-proghor'
                            ],
                            [
                                'titulo' => 'Consolidado de salidas',
                                'icono' => 'bi bi-calendar2-check-fill',
                                'url' => '01_flota/consolidado_salidas_buses.php',
                                'vistas' => ['f-consalbus', 'f-proghist', 'f-consalbus-ver', 'f-consalbus-aprobar'],
                                'modulo' => 10
                            ],
                            [
                                'titulo' => 'Control conductores',
                                'icono' => 'bi bi-person-vcard-fill',
                                'url' => '01_flota/control_conductores_salidas.php',
                                'vistas' => ['f-conimp', 'f-contcondtors-ver'],
                                'modulo' => 10
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Analisis gerencial',
                        'items' => [
                            [
                                'titulo' => 'Historial gerencial',
                                'icono' => 'bi bi-bar-chart-line-fill',
                                'url' => '01_flota/gest_prog_horarios.php',
                                'vista' => 'f-proghist'
                            ],
                            [
                                'titulo' => 'Analisis de viajes',
                                'icono' => 'bi bi-clipboard-data-fill',
                                'url' => '01_flota/analisis_viajes.php',
                                'vistas' => ['f-consalbus', 'f-proghist'],
                                'modulo' => 10
                            ],
                        ]
                    ],
                    [
                        'titulo' => 'Vehículos',
                        'items' => [
                            [
                                'titulo' => 'Gestionar placas',
                                'icono' => 'bi bi-truck-front-fill',
                                'url' => '01_flota/gest_plac.php',
                                'vistas' => ['f-placas', 'f-flotas']
                            ],
                            [
                                'titulo' => 'Fichas informativas',
                                'icono' => 'bi bi-card-image',
                                'url' => '01_flota/fichas_informativas.php',
                                'vista' => 'f-fichas-informativas'
                            ],
                        ]
                    ],
                ]
            ],
    ];
}

require_once __DIR__ . '/quick_scan_n360.php';
require_once __DIR__ . '/bus_lookup_n360.php';

function n360_render_sidebar(): void {
    require_once __DIR__ . '/session_audit_n360.php';
    n360_audit_track_page();
    $menu = n360_menu_config();
    $currentUri = str_replace('\\', '/', $_SERVER['REQUEST_URI'] ?? '');

    echo '<button class="sidebar-mobile-btn" type="button" onclick="n360ToggleSidebarMobile()" data-sidebar-mobile-toggle aria-controls="sidebarN360" aria-expanded="false" aria-label="Abrir menu"><i class="bi bi-list"></i></button>';
    echo '<button class="sidebar-show-btn" id="sidebarShowBtn" type="button" onclick="n360ToggleSidebarDesktop()"><i class="bi bi-chevron-right"></i></button>';

    echo '<aside class="sidebar-n360" id="sidebarN360">';

    echo '
        <button class="sidebar-collapse-btn" type="button" onclick="n360ToggleSidebarDesktop()">
            <i class="bi bi-chevron-left"></i>
        </button>

        <div class="sidebar-brand">
            <img src="'.htmlspecialchars(n360_base_url('img/norte360_black.png')).'" alt="Norte 360">
            <div>
                <strong>Norte 360°</strong>
                <span>Panel operativo</span>
            </div>
        </div>

        <div class="sidebar-road-signature" aria-hidden="true">
            <div class="sidebar-road-line"></div>
            <div class="sidebar-bus">
                <span class="sidebar-bus-window sidebar-bus-window--front"></span>
                <span class="sidebar-bus-window sidebar-bus-window--back"></span>
                <span class="sidebar-bus-light"></span>
                <span class="sidebar-bus-wheel sidebar-bus-wheel--front"></span>
                <span class="sidebar-bus-wheel sidebar-bus-wheel--back"></span>
            </div>
        </div>

        <div class="sidebar-search">
            <input type="text" id="sidebarSearch" placeholder="Buscar vista...">
        </div>
    ';

    foreach ($menu as $modulo) {
        if (!n360_puede_modulo((int)$modulo['modulo'])) {
            continue;
        }

        $itemsVisibles = 0;

        foreach ($modulo['grupos'] as $grupo) {
            foreach ($grupo['items'] as $item) {
                if (n360_puede_item($item)) {
                    $itemsVisibles++;
                }
            }
        }

        if ($itemsVisibles === 0) {
            continue;
        }

        $moduloId = htmlspecialchars($modulo['id']);
        $titulo = htmlspecialchars($modulo['titulo']);
        $icono = htmlspecialchars($modulo['icono']);
        $directUrl = trim((string)($modulo['direct_url'] ?? ''));

        if ($directUrl !== '') {
            $url = n360_base_url($directUrl);
            $directUrlNormal = str_replace('\\', '/', $directUrl);
            $active = strpos($currentUri, $directUrlNormal) !== false ? ' active' : '';

            echo '
                <div class="sidebar-module sidebar-module--direct" data-module="'.$moduloId.'">
                    <a class="sidebar-module-btn sidebar-module-link'.$active.'"
                       href="'.htmlspecialchars($url).'">
                        <span class="module-left">
                            <span class="module-icon"><i class="'.$icono.'"></i></span>
                            <span class="module-title">'.$titulo.'</span>
                        </span>
                    </a>
                </div>
            ';
            continue;
        }


        echo '
            <div class="sidebar-module" data-module="'.$moduloId.'">
                <button class="sidebar-module-btn" type="button" onclick="n360ToggleModule(\''.$moduloId.'\')">
                    <span class="module-left">
                        <span class="module-icon"><i class="'.$icono.'"></i></span>
                        <span class="module-title">'.$titulo.'</span>
                    </span>
                    <span class="module-count">'.$itemsVisibles.'</span>
                    <span class="module-arrow"><i class="bi bi-chevron-down"></i></span>
                </button>

                <div class="sidebar-module-content">
        ';

        foreach ($modulo['grupos'] as $grupo) {
            $itemsHtml = '';

            foreach ($grupo['items'] as $item) {
                if (!n360_puede_item($item)) {
                    continue;
                }

                $url = n360_base_url($item['url']);
                $itemUrlNormal = str_replace('\\', '/', $item['url']);
                $active = strpos($currentUri, $itemUrlNormal) !== false ? ' active' : '';

                $itemsHtml .= '
                    <a class="sidebar-link'.$active.'" 
                       href="'.htmlspecialchars($url).'"
                       data-search="'.htmlspecialchars(mb_strtolower($item['titulo'], 'UTF-8')).'">
                        <i class="'.htmlspecialchars($item['icono']).'"></i>
                        <span>'.htmlspecialchars($item['titulo']).'</span>
                    </a>
                ';
            }

            if ($itemsHtml !== '') {
                echo '<div class="sidebar-group">';
                echo '<div class="sidebar-group-title">'.htmlspecialchars($grupo['titulo']).'</div>';
                echo $itemsHtml;
                echo '</div>';
            }
        }

        echo '
                </div>
            </div>
        ';
    }

    echo '</aside>';
    echo '<div class="sidebar-overlay" id="sidebarOverlay" onclick="n360ToggleSidebarMobile()" aria-hidden="true"></div>';

    if (function_exists('n360_render_quick_scan')) {
        n360_render_quick_scan();
    }

    if (function_exists('n360_render_bus_lookup')) {
        n360_render_bus_lookup();
    }
}
