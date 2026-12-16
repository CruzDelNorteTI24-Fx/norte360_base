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
    $registros = $registrosConDetraccion = $movimientos = 0;
    $detraccion = $cargos = $abonos = [0, 0];

    foreach ($filas as $fila) {
        $registros += (int)$fila['registros'];
        $registrosConDetraccion += (int)$fila['registros_con_detraccion'];
        $movimientos += (int)$fila['movimientos'];
        n360_bn_add_amount($detraccion, $fila['detraccion']);
        n360_bn_add_amount($cargos, $fila['cargos']);
        n360_bn_add_amount($abonos, $fila['abonos']);
    }
    // Cada subtotal y el acumulado restan los dos importes visibles, incluso con estados pendientes.
    $diferencia = [
        $abonos[0] - $detraccion[0],
        $abonos[1] - $detraccion[1],
    ];

    return [
        'tipo' => $tipo, 'fecha' => $fecha, 'registros' => $registros,
        'registros_con_detraccion' => $registrosConDetraccion,
        'detraccion' => n360_bn_amount_string($detraccion),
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
        $fila += ['registros' => 0, 'registros_con_detraccion' => 0, 'detraccion' => '0.00',
            'movimientos' => 0, 'cargos' => '0.00', 'abonos' => '0.00'];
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
    // Leer las reglas en la misma transacción que los importes, incluso si no tuvieron movimientos.
    try {
        $configuracion = pje_fetch_all($conn,
            'SELECT codificacion,
                    CASE WHEN tiene_cheque = 1 THEN nro_cheque END AS nro_cheque,
                    CASE WHEN tiene_abono = 1 THEN abonos END AS abonos
             FROM tb_conta_bn_combinaciones_peajes
             WHERE activo = 1
             ORDER BY codificacion, tiene_cheque, nro_cheque, tiene_abono, abonos');
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() !== 1146) {
            throw $error;
        }
        if ($seleccion['included']) {
            throw new RuntimeException('La conciliación requiere la configuración de combinaciones de Peajes del Banco de la Nación.', 409);
        }
        $configuracion = null;
    }
    $banco = [];
    if ($seleccion['included']) {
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
                COUNT(CASE WHEN clm_pje_DETRACCION > 0 THEN 1 END) AS registros_con_detraccion,
                COALESCE(SUM(clm_pje_DETRACCION), 0.00) AS detraccion
         FROM tb_peajes
         WHERE clm_pje_FECHA BETWEEN ? AND ?
         GROUP BY clm_pje_FECHA', 'ss', $periodo);
    $archivos = $seleccion['includedArchives'];
    return ['filas' => pje_conciliacion_resumen($peajes, $banco, $archivos, $periodo),
        'archivos' => $archivos, 'configuracion_peajes' => $configuracion];
}
