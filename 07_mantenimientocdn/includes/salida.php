<?php
// Tanto el formulario de Almacén como su API han validado la sesión antes de llegar aquí.
if (!defined('ACCESS_GRANTED')) exit;
require_once __DIR__ . '/../../layout/sidebar_n360.php';
require_once __DIR__ . '/datos.php';

function mnt_contexto_salida(mysqli $conn, int $id, bool $lock = false): array
{
    if ($id < 1 || !mnt_salida()) throw new InvalidArgumentException('No tienes permiso para enlazar esta salida.');
    mnt_validar_modulo($conn);
    $work = mnt_query($conn, "SELECT c.mant_corr_id AS id, c.mant_corr_code AS codigo,
        c.mant_corr_idplaca AS bus, b.clm_placas_BUS AS numero, b.clm_placas_PLACA AS placa
        FROM tb_mant_correlativo c JOIN tb_placas b ON b.clm_placas_id=c.mant_corr_idplaca
        WHERE c.mant_corr_id=? AND COALESCE(c.mant_corr_notasalidaid,0)=0 AND b.clm_placas_ESTADO='Activo'
        AND EXISTS (SELECT 1 FROM tb_mant_programaciones p WHERE p.clm_mant_prog_correlativo_id=c.mant_corr_id
            AND p.clm_mant_prog_idplaca=c.mant_corr_idplaca AND p.clm_mant_prog_estado='En proceso')" .
        ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$work) throw new RuntimeException('El trabajo ya tiene nota o no está disponible. Actualiza Mantenimiento.', 409);
    return $work[0];
}

function mnt_enlazar_salida(mysqli $conn, int $id, int $bus, int $nota): void
{
    $work = mnt_contexto_salida($conn, $id, true);
    if ((int)$work['bus'] !== $bus || $bus < 1 || $nota < 1) {
        throw new RuntimeException('La unidad de la nota no coincide con el mantenimiento.', 409);
    }
    $stmt = $conn->prepare('UPDATE tb_mant_correlativo SET mant_corr_notasalidaid=?
        WHERE mant_corr_id=? AND mant_corr_idplaca=? AND COALESCE(mant_corr_notasalidaid,0)=0');
    try {
        $stmt->bind_param('iii', $nota, $id, $bus);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('La nota no se pudo enlazar. Actualiza.', 409);
    } finally {
        $stmt->close();
    }
}
