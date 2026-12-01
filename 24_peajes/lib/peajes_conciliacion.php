<?php
if (!defined('N360_PEAJES')) {
    exit('Acceso no permitido.');
}

define('N360_BN', true);
require_once __DIR__ . '/../../01_contabilidad/bn_consulta_db.php';
require_once __DIR__ . '/../../01_contabilidad/bn_resumen.php';

function pje_conciliacion_dias(string $desde, string $hasta): int {
    return (new DateTimeImmutable($desde))->diff(new DateTimeImmutable($hasta))->days + 1;
}

function pje_conciliacion_cobertura(array $archivos, string $desde, string $hasta): int {
    $dias = 0;
    foreach ($archivos as $archivo) {
        if ($archivo['periodo_desde'] > $hasta) {
            break;
        }
        $inicio = max($desde, $archivo['periodo_desde']);
        $fin = min($hasta, $archivo['periodo_hasta']);
        if ($inicio <= $fin) {
            $dias += pje_conciliacion_dias($inicio, $fin);
        }
    }
    return $dias;
}

function pje_conciliacion_totales(array $filas, string $tipo, string $fecha, int $diasCubiertos, int $diasPeriodo): array {
    $registros = $movimientos = 0;
    $total = $detraccion = $totalCubierto = $cargos = $abonos = [0, 0];

    foreach ($filas as $fila) {
        $registros += (int)$fila['registros'];
        $movimientos += (int)$fila['movimientos'];
        n360_bn_add_amount($total, $fila['total']);
        n360_bn_add_amount($detraccion, $fila['detraccion']);
        n360_bn_add_amount($totalCubierto, $fila['total_cubierto']);
        n360_bn_add_amount($cargos, $fila['cargos']);
        n360_bn_add_amount($abonos, $fila['abonos']);
    }
    $diferencia = [
        $totalCubierto[0] - $abonos[0] + $cargos[0],
        $totalCubierto[1] - $abonos[1] + $cargos[1],
    ];

    return [
        'tipo' => $tipo, 'fecha' => $fecha, 'registros' => $registros,
        'total' => n360_bn_amount_string($total), 'detraccion' => n360_bn_amount_string($detraccion),
        'total_cubierto' => $diasCubiertos ? n360_bn_amount_string($totalCubierto) : null,
        'movimientos' => $diasCubiertos ? $movimientos : null,
        'cargos' => $diasCubiertos ? n360_bn_amount_string($cargos) : null,
        'abonos' => $diasCubiertos ? n360_bn_amount_string($abonos) : null,
        'diferencia' => $diasCubiertos ? n360_bn_amount_string($diferencia) : null,
        'cobertura' => $diasCubiertos === 0 ? 'sin_estado' : ($diasCubiertos === $diasPeriodo ? 'completa' : 'parcial'),
    ];
}

function pje_conciliacion_resumen(array $peajes, array $banco, array $archivos, array $periodo): array {
    [$desde, $hasta] = $periodo;
    $porDia = [];
    foreach ($peajes as $fila) {
        $porDia[$fila['fecha']] = $fila;
    }
    foreach ($banco as $fila) {
        $dia = $fila['fecha'];
        $porDia[$dia] = array_merge($porDia[$dia] ?? [], $fila);
    }
    ksort($porDia, SORT_STRING);
    $diarios = $meses = [];
    foreach ($porDia as $fecha => $fila) {
        $diasCubiertos = pje_conciliacion_cobertura($archivos, $fecha, $fecha);
        $fila += ['registros' => 0, 'total' => '0.00', 'detraccion' => '0.00', 'movimientos' => 0, 'cargos' => '0.00', 'abonos' => '0.00'];
        $fila['total_cubierto'] = $diasCubiertos ? $fila['total'] : null;
        $diario = pje_conciliacion_totales([$fila], 'dia', $fecha, $diasCubiertos, 1);
        $diarios[] = $diario;
        $meses[substr($fecha, 0, 7)][] = $diario;
    }

    $resumen = [];
    foreach ($meses as $mes => $filas) {
        $inicioMes = new DateTimeImmutable($mes . '-01');
        $inicio = max($desde, $inicioMes->format('Y-m-d'));
        $fin = min($hasta, $inicioMes->format('Y-m-t'));
        array_push($resumen, ...$filas);
        $resumen[] = pje_conciliacion_totales($filas, 'mes', $mes,
            pje_conciliacion_cobertura($archivos, $inicio, $fin), pje_conciliacion_dias($inicio, $fin));
    }
    $resumen[] = pje_conciliacion_totales($diarios, 'total', '',
        pje_conciliacion_cobertura($archivos, $desde, $hasta), pje_conciliacion_dias($desde, $hasta));
    return $resumen;
}

function pje_conciliacion_datos(mysqli $conn, array $periodo, array $elegidos, ?string $alcance): array {
    $seleccion = n360_bn_consolidation($conn, $periodo, $elegidos);
    if ($seleccion['options']) {
        $clave = n360_bn_peajes_report_key($periodo, $seleccion);
        if ($alcance === null || !hash_equals($clave, $alcance) || $seleccion['selectedOverlap']) {
            $aviso = $seleccion['selectedOverlap'] ? 'Elige estados de cuenta que no se superpongan.'
                : ($alcance === null ? '' : 'La lista de estados de cuenta cambió. Revisa tu selección.');
            return ['seleccion' => [
                'opciones' => $seleccion['options'], 'alcance' => $clave,
                'elegidos' => $seleccion['selected'], 'aviso' => $aviso,
            ]];
        }
    }
    $banco = [];
    if ($seleccion['included']) {
        if (!n360_bn_peajes_ready($conn)) {
            throw new RuntimeException('La conciliación requiere la configuración de combinaciones de Peajes del Banco de la Nación.', 409);
        }
        $scope = n360_bn_grid_scope(null, $periodo, $seleccion['included'], true);
        $scope['conditions'][] = 'p.codificacion IS NOT NULL';
        [$where, $params] = n360_bn_grid_filter_sql($scope, ['filters' => []]);
        $result = $conn->execute_query(
            'SELECT m.dia AS fecha, COUNT(*) AS movimientos,
                    COALESCE(SUM(m.cargos), 0.00) AS cargos, COALESCE(SUM(m.abonos), 0.00) AS abonos' .
            $scope['from'] . $where . ' GROUP BY m.dia', $params
        );
        $banco = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
    }
    $peajes = pje_fetch_all($conn,
        'SELECT clm_pje_FECHA AS fecha, COUNT(*) AS registros,
                COALESCE(SUM(clm_pje_TOTAL), 0.00) AS total, COALESCE(SUM(clm_pje_DETRACCION), 0.00) AS detraccion
         FROM tb_peajes
         WHERE clm_pje_FECHA BETWEEN ? AND ?
         GROUP BY clm_pje_FECHA', 'ss', $periodo);
    $archivos = $seleccion['includedArchives'];
    return ['filas' => pje_conciliacion_resumen($peajes, $banco, $archivos, $periodo),
        'archivos' => $archivos];
}
