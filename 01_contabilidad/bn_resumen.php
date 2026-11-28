<?php
if (!defined('N360_BN')) {
    http_response_code(404);
    exit;
}

// Cada par conserva dos bloques de céntimos para sumar importes que excederían un entero.
const N360_BN_CENT_BLOCK = 1000000000;

function n360_bn_add_amount(array &$sum, ?string $amount): void
{
    if ($amount === null) {
        return;
    }
    $digits = str_replace('.', '', ltrim($amount, '-'));
    $split = max(0, strlen($digits) - 9);
    $sign = $amount[0] === '-' ? -1 : 1;
    $sum[0] += $sign * (int)substr($digits, 0, $split);
    $sum[1] += $sign * (int)substr($digits, $split);
}

function n360_bn_amount_string(array $sum): string
{
    [$high, $low] = $sum;
    $high += intdiv($low, N360_BN_CENT_BLOCK);
    $low %= N360_BN_CENT_BLOCK;
    if ($high > 0 && $low < 0) {
        --$high;
        $low += N360_BN_CENT_BLOCK;
    } elseif ($high < 0 && $low > 0) {
        ++$high;
        $low -= N360_BN_CENT_BLOCK;
    }
    $sign = $high < 0 || $low < 0 ? '-' : '';
    $digits = $high === 0
        ? str_pad((string)abs($low), 3, '0', STR_PAD_LEFT)
        : abs($high) . str_pad((string)abs($low), 9, '0', STR_PAD_LEFT);
    return $sign . substr($digits, 0, -2) . '.' . substr($digits, -2);
}

function n360_bn_statement_summary(array $days): array
{
    $movements = 0;
    $charges = $credits = [0, 0];
    foreach ($days as $day) {
        $movements += (int)$day['movimientos'];
        n360_bn_add_amount($charges, $day['cargos']);
        n360_bn_add_amount($credits, $day['abonos']);
    }
    return [
        'dias' => $days,
        'total' => [
            'movimientos' => $movements,
            'cargos' => n360_bn_amount_string($charges),
            'abonos' => n360_bn_amount_string($credits),
        ],
    ];
}

function n360_bn_preview_summary(array $rows): array
{
    $days = [];
    foreach ($rows as $row) {
        if ($row['tipo_fila'] !== 'MOVIMIENTO' || $row['dia'] === null) {
            continue;
        }
        $date = $row['dia'];
        $days[$date] ??= ['dia' => $date, 'movimientos' => 0, 'cargos' => [0, 0], 'abonos' => [0, 0], 'saldos' => null];
        ++$days[$date]['movimientos'];
        n360_bn_add_amount($days[$date]['cargos'], $row['cargos']);
        n360_bn_add_amount($days[$date]['abonos'], $row['abonos']);
        if ($row['saldos'] !== null) {
            $days[$date]['saldos'] = $row['saldos'];
        }
    }
    ksort($days, SORT_STRING);
    foreach ($days as $date => $day) {
        $days[$date]['cargos'] = n360_bn_amount_string($day['cargos']);
        $days[$date]['abonos'] = n360_bn_amount_string($day['abonos']);
    }
    return n360_bn_statement_summary(array_values($days));
}
