<?php
if (!defined('N360_ENCOMIENDAS')) exit('Acceso no permitido.');

final class EncInventoryBulkConflict extends RuntimeException {}

function enc_inventory_bulk_input(array $input): array {
    // Un único campo JSON evita superar max_input_vars con varias páginas de ID y versión.
    $raw = $input['seleccion'] ?? null;
    $items = is_string($raw) ? json_decode($raw,false,4) : null;
    if (!is_array($items) || !$items) {
        throw new InvalidArgumentException('Selecciona al menos un envío Kupos activo de los resultados filtrados.');
    }
    $versions = [];
    foreach ($items as $item) {
        if (!is_object($item) || !is_int($item->id ?? null) || $item->id<1 || isset($versions[$item->id])
            || !is_int($item->version ?? null) || $item->version<1) {
            throw new InvalidArgumentException('La selección contiene datos inválidos o envíos repetidos.');
        }
        $versions[$item->id] = $item->version;
    }
    ksort($versions,SORT_NUMERIC);
    $tracking = ['modo_seguimiento'=>$input['modo_seguimiento'] ?? null,
        'seguimiento_manual'=>$input['seguimiento_manual'] ?? null];
    $payments = $input['pagos'] ?? [];
    if (!is_array($payments) || array_diff_key($payments,ENC_INVENTORY_PAYMENT_OPTIONS)) {
        throw new InvalidArgumentException('Modalidad de pago no válida.');
    }
    foreach ($payments as $payment) {
        if (!is_array($payment) || !in_array($payment['modo_pago'] ?? null,['manual','kupos'],true)) {
            throw new InvalidArgumentException('Selecciona cómo guardar el pago de cada modalidad.');
        }
    }
    if ($tracking['modo_seguimiento']==='conservar' && !$payments) {
        throw new InvalidArgumentException('Elige al menos un cambio de seguimiento o pago.');
    }
    return ['versions'=>$versions,'tracking'=>$tracking,'payments'=>$payments];
}

function enc_inventory_bulk_rows(mysqli $conn,array $ids,bool $lock): array {
    $marks = implode(',',array_fill(0,count($ids),'?'));
    $rows = enc_fetch_all($conn,'SELECT * FROM view_enc_inventario WHERE id IN ('.$marks.') ORDER BY id'
        .($lock ? ' FOR UPDATE' : ''),str_repeat('i',count($ids)),$ids);
    $indexed = array_column($rows,null,'id');
    if (count($indexed)!==count($ids)) {
        throw new EncInventoryBulkConflict('Un envío ya no está disponible. No se guardó el lote. Actualiza la página.');
    }
    return $indexed;
}

// El tamaño del bloque acota las lecturas y las fotografías en memoria, no la selección.
function enc_inventory_bulk_chunk(mysqli $conn,array $selection,array $ids,int $userId,string $now): array {
    $before = enc_inventory_bulk_rows($conn,$ids,true);
    $groups = $changed = $modalities = [];
    foreach ($before as $id=>$row) {
        if ($row['tipo_origen']!=='KUPOS' || (int)$row['activo']!==1) {
            throw new InvalidArgumentException('La selección solo admite envíos Kupos activos. Actualiza la página.');
        }
        if (!array_key_exists('seguimiento_manual',$row)) {
            throw new InvalidArgumentException('La actualización del seguimiento manual está pendiente de instalación.');
        }
        if ((int)$row['version']!==$selection['versions'][$id]) {
            throw new EncInventoryBulkConflict('Cambió el envío '.$row['codigo_envio'].'. No se guardó el lote. Actualiza la página.');
        }
        // Deducir la modalidad de la fila bloqueada, igual que en el editor individual.
        $code = enc_inventory_modality($row);
        $modalities[$code] = true;
        $input = $selection['tracking'] + ($selection['payments'][$code] ?? ['modo_pago'=>'conservar']);
        $values = enc_inventory_manual_values($row,$input);
        if (!enc_inventory_changes(array_intersect_key($row,$values),$values)) continue;
        $key = enc_kupos_json($values);
        $groups[$key]['values'] = $values;
        $groups[$key]['ids'][] = $id;
        $changed[] = $id;
    }

    foreach ($groups as $group) {
        $values = $group['values'] + ['actualizado_por'=>$userId,'actualizado_en'=>$now];
        if (enc_inventory_update_group($conn,$group['ids'],$values)!==count($group['ids'])) {
            throw new EncInventoryBulkConflict('No se pudo actualizar toda la selección. Se canceló el lote. Actualiza la página.');
        }
    }
    $events = $updated = [];
    $fields = array_flip(['id','version','seguimiento_manual','estado_pago_manual','tipo_pago_manual']);
    $after = $changed ? enc_inventory_bulk_rows($conn,$changed,false) : [];
    foreach ($after as $id=>$row) {
        $events[] = ['inventario_id'=>$id,'accion'=>'EDICION_MASIVA','usuario_id'=>$userId,'lote_id'=>null,
            'fecha'=>$now,'datos_antes'=>enc_kupos_json(enc_inventory_snapshot($before[$id])),
            'datos_despues'=>enc_kupos_json(enc_inventory_snapshot($row))];
        $updated[] = array_intersect_key($row,$fields);
    }
    enc_inventory_insert_many($conn,'tb_hist_enc_inventario',$events);
    return [$modalities,$updated];
}

function enc_inventory_bulk_save(mysqli $conn,array $selection): array {
    $userId = enc_user_id();
    $now = enc_inventory_now();
    $modalities = $updated = [];
    if (!$conn->begin_transaction()) throw new RuntimeException('No se pudo iniciar el guardado.');
    try {
        // Recorrer los ID ordenados y mantener los bloqueos hasta confirmar toda la selección.
        foreach (array_chunk(array_keys($selection['versions']),500) as $ids) {
            [$codes,$rows] = enc_inventory_bulk_chunk($conn,$selection,$ids,$userId,$now);
            $modalities += $codes;
            foreach ($rows as $row) $updated[] = $row;
        }
        // CE y CP pueden estar en bloques distintos.
        if (array_diff_key($selection['payments'],$modalities)) {
            throw new InvalidArgumentException('El pago indicado no corresponde a los envíos seleccionados.');
        }
        if (!$conn->commit()) throw new RuntimeException('No se pudo confirmar el guardado.');
        return ['ok'=>true,'actualizados'=>$updated];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
