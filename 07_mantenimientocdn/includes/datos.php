<?php
if (!defined('N360_LAYOUT')) exit;

function mnt_query(mysqli $conn, string $sql, array $params = []): array
{
    $stmt = $conn->prepare($sql);
    try {
        if ($params) $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        if (!$stmt->field_count) return [];
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally {
        $stmt->close();
    }
}

function mnt_validar_modulo(mysqli $conn): void
{
    $row = mnt_query($conn, 'SELECT nombre_modulo FROM tb_modulos WHERE id_modulo=8');
    if (mb_strtolower(trim($row[0]['nombre_modulo'] ?? '')) !== 'mantenimiento') {
        throw new DomainException('Revisa el catálogo de módulos. El código 8 debe corresponder a Mantenimiento.');
    }
}

function mnt_fecha($value): string
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $p)
        || !checkdate((int)$p[2], (int)$p[3], (int)$p[1]) || (int)$p[1] < 1000) {
        throw new DomainException('Selecciona una fecha válida.');
    }
    return $value;
}

function mnt_version(array $row): string
{
    return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
}

function mnt_actividades(mysqli $conn, int $id = 0): array
{
    $rows = mnt_query($conn, 'SELECT clm_mant_act_id AS id, clm_mant_act_actividad AS nombre,
        clm_mant_act_descripcion AS descripcion, clm_mant_act_criticidad AS nivel,
        clm_mant_act_periodo_dias AS dias, clm_mant_act_periodo_km AS km,
        clm_mant_act_ambito AS ambito, clm_mant_act_buses AS buses FROM tb_mant_actividades ' .
        ($id ? 'WHERE clm_mant_act_id=? FOR UPDATE' : 'ORDER BY clm_mant_act_actividad'), $id ? [$id] : []);
    foreach ($rows as &$row) {
        $row['version'] = mnt_version($row);
        $ids = json_decode((string)$row['buses'], true);
        $row['buses'] = is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }
    return $rows;
}

// Misma proyección para consultar y para comprobar cambios desde Python u otra pestaña.
const MNT_SELECT = 'SELECT p.clm_mant_prog_id AS id, p.clm_mant_prog_idplaca AS bus,
    p.clm_mant_prog_actividad_id AS actividad, p.clm_mant_prog_actividad AS nombre,
    p.clm_mant_prog_fecha AS fecha, p.clm_mant_prog_km AS km, p.clm_mant_prog_estado AS estado,
    p.clm_mant_prog_correlativo_id AS grupo, p.clm_mant_prog_observacion AS observacion,
    p.clm_mant_prog_responsable AS responsable, p.clm_mant_prog_fechahora_inprocess AS inicio,
    p.clm_mant_prog_km_inprocess AS entrada, p.clm_mant_prog_fechahora_realizado AS fin,
    p.clm_mant_prog_km_final AS salida, p.clm_mant_prog_fechahora_anulado AS anulacion,
    p.clm_mant_prog_fecha_anterior AS anterior, p.clm_mant_prog_anulado AS anulado,
    c.mant_corr_code AS codigo, c.mant_corr_fecha AS fechaGrupo, c.mant_corr_notasalidaid AS nota,
    c.mant_corr_observacion AS observacionInicial, c.mant_corr_responsable AS encargado
    FROM tb_mant_programaciones p LEFT JOIN tb_mant_correlativo c
        ON c.mant_corr_id=p.clm_mant_prog_correlativo_id AND c.mant_corr_idplaca=p.clm_mant_prog_idplaca ';

function mnt_datos(mysqli $conn, string $page): array
{
    mnt_validar_modulo($conn);
    $now = date('Y-m-d H:i:s');
    $data = ['page' => $page, 'today' => substr($now, 0, 10), 'now' => $now, 'rows' => [], 'acts' => [],
        'buses' => mnt_query($conn, "SELECT clm_placas_id AS id, clm_placas_BUS AS numero,
            clm_placas_PLACA AS placa, (clm_placas_ESTADO='Activo') AS activo
            FROM tb_placas ORDER BY clm_placas_BUS,clm_placas_PLACA")];
    if (in_array($page, ['actividades', 'programacion'], true)) {
        $data['acts'] = mnt_actividades($conn);
        if ($page === 'actividades') return $data;
    }
    $where = '';
    if ($page === 'pendientes') {
        $where = " WHERE p.clm_mant_prog_estado='Programado'";
        // Es la lectura del último cierre, no el odómetro de Flota.
        foreach (mnt_query($conn, 'SELECT clm_placas_id, km_actual FROM vw_km_actual_vehiculo') as $km) {
            $data['ultimo'][$km['clm_placas_id']] = $km['km_actual'];
        }
    } elseif ($page === 'en_proceso') {
        $where = " WHERE p.clm_mant_prog_estado='En proceso'";
    } elseif ($page === 'realizados') {
        $where = " WHERE p.clm_mant_prog_estado='Realizado'";
    } elseif ($page === 'index') {
        $where = " WHERE p.clm_mant_prog_estado IN ('Programado','En proceso','Realizado')";
    }
    $rows = mnt_query($conn, MNT_SELECT . $where . ' ORDER BY p.clm_mant_prog_fecha, p.clm_mant_prog_id');
    foreach ($rows as &$row) {
        $row['version'] = mnt_version($row);
    }
    $data['rows'] = $rows;
    return $data;
}
