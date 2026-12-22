<?php
if (!defined('N360_LAYOUT')) exit;

function mnt_num($raw, int $min = 0): int
{
    if ((!is_int($raw) && !is_string($raw)) || !preg_match('/^\d{1,10}$/D', (string)$raw)
        || (int)$raw < $min || (int)$raw > 2147483647) {
        throw new DomainException('Revisa los identificadores y los valores numéricos.');
    }
    return (int)$raw;
}

function mnt_texto($value, int $max, bool $required = false): string
{
    if (!is_string($value) || mb_strlen($value) > $max || ($required && trim($value) === '')) {
        throw new DomainException("Revisa los campos de texto. Límite de $max caracteres.");
    }
    return trim($value);
}

function mnt_unidades(mysqli $conn, array $ids): array
{
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = mnt_query($conn, "SELECT clm_placas_id,clm_placas_PLACA FROM tb_placas
        WHERE clm_placas_ESTADO='Activo' AND clm_placas_id IN ($marks) ORDER BY clm_placas_id FOR UPDATE", $ids);
    if (count($rows) !== count($ids)) throw new DomainException('Selecciona unidades activas y distintas.');
    return $rows;
}

function mnt_actividad(mysqli $conn, array $data): void
{
    $id = mnt_num($data['id'] ?? 0);
    $name = mnt_texto($data['nombre'] ?? '', 200, true);
    $desc = mnt_texto($data['descripcion'] ?? '', 4000);
    $level = $data['nivel'] ?? '';
    if (!in_array($level, ['Alta','Media','Baja'], true)) throw new DomainException('Criticidad inválida.');
    $days = mnt_num($data['dias'] ?? 0);
    $km = mnt_num($data['km'] ?? 0);
    if (!$days && !$km) throw new DomainException('Configura un intervalo en días o kilómetros.');
    $ids = [];
    $scope = $data['ambito'] ?? '';
    if ($scope === 'Buses seleccionados') {
        if (empty($data['buses']) || !is_array($data['buses'])) throw new DomainException('Selecciona las unidades.');
        $ids = array_map(fn($n) => mnt_num($n, 1), array_values($data['buses']));
        mnt_unidades($conn, $ids);
    } elseif ($scope !== 'Todos los buses') {
        throw new DomainException('Indica a qué unidades se aplica.');
    }
    $values = [$name,$desc,$level,$days,$km,$scope,json_encode($ids)];
    if ($id) {
        $old = mnt_actividades($conn, $id)[0] ?? null;
        if (!$old || $old['version'] !== ($data['version'] ?? '')) {
            throw new DomainException('La actividad cambió. Actualiza la página antes de editar.', 409);
        }
        mnt_query($conn, 'UPDATE tb_mant_actividades SET clm_mant_act_actividad=?, clm_mant_act_descripcion=?,
            clm_mant_act_criticidad=?, clm_mant_act_periodo_dias=?, clm_mant_act_periodo_km=?,
            clm_mant_act_ambito=?, clm_mant_act_buses=? WHERE clm_mant_act_id=?', [...$values,$id]);
    } else {
        mnt_query($conn, 'INSERT INTO tb_mant_actividades (clm_mant_act_actividad, clm_mant_act_descripcion,
            clm_mant_act_criticidad, clm_mant_act_periodo_dias, clm_mant_act_periodo_km, clm_mant_act_ambito,
            clm_mant_act_buses) VALUES (?,?,?,?,?,?,?)', $values);
    }
}

function mnt_bloquear(mysqli $conn, array $versions, string $status): array
{
    if (!$versions) throw new DomainException('Selecciona trabajos.');
    $ids = array_map(fn($n) => mnt_num($n, 1), array_keys($versions));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = mnt_query($conn, MNT_SELECT . " WHERE p.clm_mant_prog_id IN ($marks)
        ORDER BY p.clm_mant_prog_id FOR UPDATE", $ids);
    $conflict = new DomainException('La selección cambió. Actualiza la página y vuelve a seleccionarla.', 409);
    if (count($rows) !== count($ids)) throw $conflict;
    foreach ($rows as $row) {
        if ($row['estado'] !== $status || $row['anulado'] || mnt_version($row) !== $versions[$row['id']]) throw $conflict;
        if ($row['bus'] !== $rows[0]['bus']) throw new DomainException('Selecciona trabajos de una sola unidad.');
    }
    return $rows;
}

function mnt_programar(mysqli $conn, array $data, int $user, string $now): void
{
    $id = mnt_num($data['id'] ?? 0);
    $bus = mnt_num($data['bus'] ?? 0, 1);
    $plate = mnt_unidades($conn, [$bus])[0]['clm_placas_PLACA'];
    $date = mnt_fecha($data['fecha'] ?? null);
    $km = mnt_num($data['km'] ?? 0);
    $act = mnt_num($data['actividad'] ?? 0);
    if ($act) {
        $info = mnt_actividades($conn, $act)[0] ?? null;
        if (!$info || ($info['ambito'] !== 'Todos los buses' && !in_array($bus, $info['buses'], true))) {
            throw new DomainException('La actividad no se aplica a esa unidad.');
        }
        $name = $info['nombre'];
    } else {
        $name = mnt_texto($data['nombre'] ?? '', 200, true);
    }
    $params = [$bus,$plate,$act,$name,$date,$km];
    if ($id) {
        $old = mnt_bloquear($conn, [$id => $data['version'] ?? ''], 'Programado')[0];
        mnt_query($conn, 'UPDATE tb_mant_programaciones SET clm_mant_prog_idplaca=?, clm_mant_prog_placa=?,
            clm_mant_prog_actividad_id=?,clm_mant_prog_actividad=?,clm_mant_prog_fecha=?,clm_mant_prog_km=?,
            clm_mant_prog_fecha_anterior=?,clm_mant_prog_reprogrametiduser=? WHERE clm_mant_prog_id=?',
            [...$params, $old['fecha'] === $date ? $old['anterior'] : $old['fecha'], $user, $id]);
    } else {
        mnt_query($conn, "INSERT INTO tb_mant_programaciones (clm_mant_prog_idplaca,clm_mant_prog_placa,
            clm_mant_prog_actividad_id,clm_mant_prog_actividad,clm_mant_prog_fecha,clm_mant_prog_km,
            clm_mant_prog_created_at,clm_mant_prog_creatediduser,clm_mant_prog_estado)
            VALUES (?,?,?,?,?,?,?,?,'Programado')", [...$params,$now,$user]);
    }
}

function mnt_transicion(mysqli $conn, string $action, array $data, int $user, string $now): string
{
    $versions = $data['seleccion'] ?? null;
    if (!is_array($versions) || !$versions) throw new DomainException('Selecciona trabajos.');
    $bus = mnt_num($data['bus'] ?? 0, 1);
    // Serializar inicios y cierres del mismo bus antes de consultar su último kilometraje.
    if (!mnt_query($conn, 'SELECT clm_placas_id FROM tb_placas WHERE clm_placas_id=? FOR UPDATE', [$bus])) {
        throw new DomainException('Unidad no encontrada.');
    }
    $rows = mnt_bloquear($conn, $versions, $action === 'finalizar' ? 'En proceso' : 'Programado');
    if ((int)$rows[0]['bus'] !== $bus) throw new DomainException('La unidad ha cambiado.', 409);
    $ids = array_column($rows, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $obs = mnt_texto($data['observacion'] ?? '', 4000);
    if ($action === 'anular') {
        mnt_query($conn, "UPDATE tb_mant_programaciones SET clm_mant_prog_estado='Anulado',
            clm_mant_prog_anulado=1,clm_mant_prog_anuletiduser=?,clm_mant_prog_fechahora_anulado=?,
            clm_mant_prog_observacion=COALESCE(NULLIF(?,''),clm_mant_prog_observacion)
            WHERE clm_mant_prog_id IN ($marks)", [$user,$now,$obs,...$ids]);
        return 'Programación anulada.';
    }
    $km = mnt_num($data['km'] ?? '', 1);
    if ($action === 'iniciar') {
        $person = mnt_texto($data['responsable'] ?? '', 50, true);
        $ref = mnt_query($conn, 'SELECT km_actual FROM vw_km_actual_vehiculo WHERE clm_placas_id=?', [$bus]);
        if ($km <= (int)($ref[0]['km_actual'] ?? 0)) {
            throw new DomainException('El kilometraje debe superar el del último mantenimiento realizado.');
        }
        mnt_query($conn, 'INSERT INTO tb_mant_correlativo
            (mant_corr_idplaca, mant_corr_fecha, mant_corr_responsable, mant_corr_observacion) VALUES (?,?,?,?)',
            [$bus,$now,$person,$obs]);
        $group = $conn->insert_id;
        $code = sprintf('MNT-%s-%04d', date('Ym'), $group);
        mnt_query($conn, 'UPDATE tb_mant_correlativo SET mant_corr_code=? WHERE mant_corr_id=?', [$code,$group]);
        mnt_query($conn, "UPDATE tb_mant_programaciones SET clm_mant_prog_estado='En proceso',
            clm_mant_prog_fechahora_inprocess=?,clm_mant_prog_inprocessetiduser=?,clm_mant_prog_correlativo_id=?,
            clm_mant_prog_km_inprocess=?,clm_mant_prog_responsable=?,clm_mant_prog_observacion=?
            WHERE clm_mant_prog_id IN ($marks)", [$now,$user,$group,$km,$person,$obs,...$ids]);
        return "Trabajo iniciado · $code";
    }
    $group = $rows[0]['grupo'];
    foreach ($rows as $row) {
        if ($row['grupo'] !== $group) throw new DomainException('Cierra un correlativo a la vez.');
        if ($km < (int)($row['entrada'] ?? $row['km'])) throw new DomainException('El kilometraje final es inferior al inicial.');
    }
    mnt_query($conn, "UPDATE tb_mant_programaciones SET clm_mant_prog_estado='Realizado',
        clm_mant_prog_fechahora_realizado=?,clm_mant_prog_realizadetiduser=?,clm_mant_prog_km_final=?,
        clm_mant_prog_observacion=COALESCE(NULLIF(?,''),clm_mant_prog_observacion)
        WHERE clm_mant_prog_id IN ($marks)", [$now,$user,$km,$obs,...$ids]);
    if ($group && !mnt_query($conn, "SELECT clm_mant_prog_id FROM tb_mant_programaciones
        WHERE clm_mant_prog_correlativo_id=? AND clm_mant_prog_estado='En proceso' LIMIT 1 FOR UPDATE", [$group])) {
        mnt_query($conn, 'UPDATE tb_mant_correlativo SET mant_corr_realiz=1 WHERE mant_corr_id=? AND mant_corr_idplaca=?', [$group,$bus]);
    }
    return 'Cierre registrado.';
}
