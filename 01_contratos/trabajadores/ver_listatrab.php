<?php
require_once __DIR__ . '/../../layout/session_start_n360.php';
if (!isset($_SESSION['usuario'])) {
    header("Location: ../../login/login.php");
    exit();
}
$permisos = ($_SESSION['permisos'] == 'all') ? [] : ($_SESSION['permisos'] ?? []);
$vistas = ($_SESSION['permisos'] == 'all') ? [] : ($_SESSION['vistas'] ?? []);
if ($_SESSION['web_rol'] !== 'Admin') {
    $modulo_actual = 6; // id_modulo de esta vista
    if (!in_array($modulo_actual, $_SESSION['permisos'])) {
        header("Location: ../../login/none_permisos.php");
        exit();
    }
}
$exito = isset($_SESSION['exito']) && $_SESSION['exito'] === true;
unset($_SESSION['exito']);
define('ACCESS_GRANTED', true);
require_once("../../.c0nn3ct/db_securebd2.php");
require_once(__DIR__ . "/../lib/planillas_contratos.php"); // ajusta la ruta si es necesario
// Función para calcular la edad actual
function calcularEdad($fechaNacimiento) {
    if (empty($fechaNacimiento) || $fechaNacimiento === '0000-00-00') {
        return '-';
    }

    try {
        $hoy = new DateTime();
        $fechaNac = new DateTime($fechaNacimiento);
        return $hoy->diff($fechaNac)->y;
    } catch (Throwable $e) {
        return '-';
    }
}

function rrhh_format_date($value) {
    if (empty($value) || $value === '0000-00-00') {
        return '-';
    }

    try {
        return (new DateTime($value))->format('d/m/Y');
    } catch (Throwable $e) {
        return '-';
    }
}

function rrhh_days_to_birthday($fechaNacimiento) {
    if (empty($fechaNacimiento) || $fechaNacimiento === '0000-00-00') {
        return 9999;
    }

    try {
        $hoy = new DateTime('today');
        $base = new DateTime($fechaNacimiento);
        $cumple = DateTime::createFromFormat('Y-m-d', $hoy->format('Y') . '-' . $base->format('m-d'));
        if (!$cumple) {
            return 9999;
        }
        if ($cumple < $hoy) {
            $cumple->modify('+1 year');
        }
        return (int)$hoy->diff($cumple)->days;
    } catch (Throwable $e) {
        return 9999;
    }
}

function rrhh_fetch_assoc_all(mysqli $conn, string $sql) {
    $rows = [];
    $res = $conn->query($sql);
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }
    return $rows;
}
// Config paginación
$limit = 200;
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$offset = ($page - 1) * $limit;
$param = "%$search%";
if ($search != '') {
    $sql = "SELECT SQL_CALC_FOUND_ROWS clm_tra_id, clm_tra_nombres, clm_tra_dni, clm_tra_sexo, clm_tra_fecha_nacimiento, clm_tra_tipo_trabajador, clm_tra_cargo, clm_tra_nlicenciaconducir, clm_tra_celular, clm_tra_identrevista
            FROM tb_trabajador
            WHERE clm_tra_nombres LIKE ? OR clm_tra_dni LIKE ?
            LIMIT $limit OFFSET $offset";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $param, $param);
} else {
    $sql = "SELECT SQL_CALC_FOUND_ROWS clm_tra_id, clm_tra_nombres, clm_tra_dni, clm_tra_sexo, clm_tra_fecha_nacimiento, clm_tra_tipo_trabajador, clm_tra_cargo, clm_tra_nlicenciaconducir, clm_tra_celular, clm_tra_identrevista
            FROM tb_trabajador
            LIMIT $limit OFFSET $offset";
    $stmt = $conn->prepare($sql);
}
$stmt->execute();
$resultado = $stmt->get_result();
$trabajadores = [];
while($row = $resultado->fetch_assoc()) {
    $row['edad_actual'] = calcularEdad($row['clm_tra_fecha_nacimiento']);
    $trabajadores[] = $row;
}
// Total rows
$totalRows = $conn->query("SELECT FOUND_ROWS()")->fetch_row()[0];
$totalPages = ceil($totalRows / $limit);
$ids_trab = array_map(fn($r) => (int)$r['clm_tra_id'], $trabajadores);
$mapa_contratos = contratos_estado_bulk($conn, $ids_trab);
$contratosActivos = 0;
foreach ($trabajadores as $trabajadorTmp) {
    $estadoContrato = strtoupper($mapa_contratos[(int)$trabajadorTmp['clm_tra_id']]['tabla_estado'] ?? 'INACTIVO');
    if ($estadoContrato === 'ACTIVO') {
        $contratosActivos++;
    }
}

$consultaLicencias = rrhh_fetch_assoc_all($conn, "
    SELECT clm_tra_id, clm_tra_nombres, clm_tra_dni, clm_tra_nlicenciaconducir, clm_tra_licfecha_expedicion
    FROM tb_trabajador
    WHERE clm_tra_nlicenciaconducir IS NOT NULL AND clm_tra_nlicenciaconducir <> ''
    ORDER BY clm_tra_licfecha_expedicion IS NULL, clm_tra_licfecha_expedicion ASC, clm_tra_nombres ASC
    LIMIT 120
");

$consultaCumpleanos = rrhh_fetch_assoc_all($conn, "
    SELECT clm_tra_id, clm_tra_nombres, clm_tra_dni, clm_tra_sexo, clm_tra_fecha_nacimiento
    FROM tb_trabajador
    WHERE clm_tra_fecha_nacimiento IS NOT NULL
      AND clm_tra_fecha_nacimiento >= '1900-01-01'
");
foreach ($consultaCumpleanos as &$cumpleRow) {
    $cumpleRow['dias_para_cumple'] = rrhh_days_to_birthday($cumpleRow['clm_tra_fecha_nacimiento'] ?? null);
}
unset($cumpleRow);
usort($consultaCumpleanos, fn($a, $b) => ($a['dias_para_cumple'] ?? 9999) <=> ($b['dias_para_cumple'] ?? 9999));
$consultaCumpleanos = array_slice($consultaCumpleanos, 0, 120);

$consultaCargos = rrhh_fetch_assoc_all($conn, "
    SELECT clm_tra_id, clm_tra_nombres, clm_tra_dni, clm_tra_tipo_trabajador, clm_tra_cargo
    FROM tb_trabajador
    WHERE (clm_tra_tipo_trabajador IS NOT NULL AND clm_tra_tipo_trabajador <> '')
       OR (clm_tra_cargo IS NOT NULL AND clm_tra_cargo <> '')
    ORDER BY clm_tra_tipo_trabajador ASC, clm_tra_cargo ASC, clm_tra_nombres ASC
    LIMIT 180
");

$consultaEmergencia = rrhh_fetch_assoc_all($conn, "
    SELECT
        e.clm_emerg_parentesco,
        e.clm_emerg_nombre,
        e.clm_emerg_celular,
        t.clm_tra_id,
        t.clm_tra_nombres,
        t.clm_tra_dni
    FROM tb_trabajador_emergencia e
    INNER JOIN tb_trabajador t ON e.clm_emerg_trabid = t.clm_tra_id
    ORDER BY t.clm_tra_nombres ASC, e.clm_emerg_nombre ASC
    LIMIT 180
");

$consultaCounts = [
    'licencias' => count($consultaLicencias),
    'cumpleanos' => count($consultaCumpleanos),
    'cargos' => count($consultaCargos),
    'emergencia' => count($consultaEmergencia),
];
define('N360_LAYOUT', true);
define('N360_BASE_URL', '../../');
require_once __DIR__ . '/../../layout/sidebar_n360.php';
require_once __DIR__ . '/../../layout/header_n360.php';
require_once __DIR__ . '/../../layout/footer_n360.php';
require_once __DIR__ . '/../../layout/content_n360.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Lista de Trabajadores | Norte 360°</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="../../img/norte360.png">      
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
    <!-- Bootstrap 5 CDN -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        body {
            background: #f0f2f5;
            font-family: 'Segoe UI', sans-serif;
            margin: 0;
        }
        .card {
            background: #fff;
            max-width: 700px;
            margin: 40px auto 20px auto;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 8px 20px rgba(0,0,0,0.08);
        }
        h2 {
            text-align: center;
            color: #2c3e50;
        }
        form {
            margin-bottom: 25px;
        }
        input[type=text] {
            width: 100%;
            padding: 14px;
            font-size: 16px;
            border: 1px solid #ccc;
            border-radius: 8px;
            box-sizing: border-box;
            margin-bottom: 15px;
        }
        button {
            background: #2980b9;
            color: white;
            padding: 12px 24px;
            font-size: 16px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            width: 100%;
        }
        button:hover {
            background: #1c5980;
        }
        .resultado {
            font-size: 16px;
            color: #34495e;
            line-height: 1.7;
        }
        section {
            margin-bottom: 30px;
            border-bottom: 1px solid #eee;
            padding-bottom: 15px;
        }
        section h3 {
            color: #2c3e50;
            margin-bottom: 10px;
            font-size: 18px;
        }
        ul {
            list-style: none;
            padding-left: 0;
        }
        ul li {
            margin-bottom: 8px;
        }
        .img-block {
            text-align: center;
            margin-top: 15px;
        }
        .img-block img {
            max-width: 100%;
            height: auto;
            max-height: 180px;
            border-radius: 6px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.1);
        }
        .img-block p {
            margin-bottom: 6px;
            font-weight: bold;
            color: #555;
        }
        .no-image {
            color: #aaa;
            font-style: italic;
        }
        .codigo {
            background: #ecf0f1;
            padding: 10px;
            border-radius: 6px;
            font-weight: bold;
            font-size: 18px;
            text-align: center;
        }
        .valid { color: #27ae60; font-weight: bold; text-align: center; margin-bottom: 15px; }
        .invalid { color: #c0392b; font-weight: bold; text-align: center; margin-bottom: 15px; }
        .logo-inicio {
    display: block;
    margin: 0 auto 20px auto;
    max-width: 200px;
    width: 100%;
    height: auto;
}
.metodos-extra {
    background: #fff;
    border-radius: 12px;
    padding: 25px 20px;
    margin: 40px auto 20px auto;
    max-width: 750px;
    box-shadow: 0 8px 20px rgba(0,0,0,0.08);
    text-align: center;
}
.metodos-extra h3 {
    font-size: 20px;
    margin-bottom: 25px;
    color: #2c3e50;
}
.opciones-validacion {
    display: flex;
    justify-content: center;
    flex-wrap: wrap;
    gap: 20px;
}
.card-opcion {
    background: #3498db;
    color: white;
    padding: 20px;
    border-radius: 10px;
    text-align: center;
    font-size: 17px;
    font-weight: bold;
    width: 180px;
    border: none;
    cursor: pointer;
    box-shadow: 0 4px 12px rgba(0,0,0,0.1);
    transition: background 0.3s, transform 0.3s;
}
.card-opcion:hover {
    background: #21618c;
    transform: scale(1.05);
}
hr {
    border: none;
    height: 2px;
    background: linear-gradient(to right, #3498db, yellow, #3498db);
    margin: 50px auto 30px auto;
    width: 80%;
    border-radius: 4px;
}
/* BOTÓN FLOTANTE DE SOPORTE */
.btn-flotante {
    position: fixed;
    bottom: 25px;
    right: 25px;
    background: #28a745;
    color: white;
    padding: 15px 20px;
    border-radius: 50px;
    font-size: 18px;
    text-decoration: none;
    box-shadow: 0 6px 12px rgba(0,0,0,0.2);
    transition: background 0.3s, transform 0.3s;
    z-index: 1000;
}
.btn-flotante:hover {
    background: #218838;
    transform: scale(1.1);
}
.main-header {
    background: #2c3e50;
    width: 100%;
    padding: 20px 30px;
    color: white;
    box-shadow: 0 4px 8px rgba(0,0,0,0.1);
    box-sizing: border-box;
}
.header-content {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    width: 100%;
    max-width: none;
    padding: 0 30px;
    box-sizing: border-box;
    gap: 20px;
    flex-wrap: wrap;
}
.logo-bloque {
    display: flex;
    align-items: center;
}
.logo-header {
    max-width: 60px;
    height: auto;
    width: auto;
}
.logo-header2 {
    max-width: 60px;
    height: auto;
    max-width: 300px;
}
.logo-header3 {
    align-items: center;
    max-width: 150px;
    height: auto;
    width: auto;
}
.separador-vertical {
    width: 4px;
    height: 50px;
    background: #ecf0f1;
    margin: 0 10px;
}
.main-footer {
    background: #2c3e50;
    color: white;
    padding: 30px 20px;
    font-size: 14px;
    width: 100%;
    box-sizing: border-box;
}
.footer-top {
    display: flex;
    align-items: flex-start;
    justify-content: center;
    gap: 20px;
    flex-wrap: wrap;
}
.footer-info {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
}
.footer-title {
    font-weight: bold;
    font-size: 16px;
    margin: 0 0 10px 0;
}
.footer-cajas {
    display: flex;
    gap: 15px;
}
.footer-box {
    padding: 10px;
    border-radius: 8px;
    width: 40px;
    height: 60px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.footer-box img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
}
.footer-copy {
    text-align: center;
    margin-top: 30px;
    font-size: 13px;
    color: #ccc;
}
@media (max-width: 600px) {
    .header-content {
        flex-direction: column;
        align-items: center;
        text-align: center;
        gap: 10px;
        padding: 10px 20px;
    }
    .separador-vertical {
        display: none;
    }
    .logo-header {
        display: none;
}
            .card, .metodos-extra {
                padding: 20px;
margin: 20px
            }
            h2 {
                font-size: 22px;
            }
            section h3 {
                font-size: 16px;
            }
        }
        @keyframes pulse {
    0% {
        transform: scale(1);
        box-shadow: 0 0 0 0 rgba(40, 167, 69, 0.7);
    }
    70% {
        transform: scale(1.08);
        box-shadow: 0 0 0 10px rgba(40, 167, 69, 0);
    }
    100% {
        transform: scale(1);
        box-shadow: 0 0 0 0 rgba(40, 167, 69, 0);
    }
}
.btn-flotante {
    animation: pulse 6s infinite;
}
@keyframes shimmer {
    0% {
        background-position: -200% 0;
    }
    100% {
        background-position: 200% 0;
    }
}
.btn-validar {
    background: linear-gradient(120deg, #2980b9 30%, #3498db 50%, #2980b9 70%);
    background-size: 200% auto;
    color: white;
    padding: 12px 24px;
    font-size: 16px;
    border: none;
    border-radius: 8px;
    cursor: pointer;
    width: 100%;
    animation: shimmer 4s infinite linear;
    transition: transform 0.3s ease;
}
.btn-validar:hover {
    transform: scale(1.05);
}
@keyframes movingLine {
  0% {
    background-position: -200% 0;
  }
  100% {
    background-position: 200% 0;
  }
}
.animated-border {
  background: linear-gradient(
    110deg,
    #2c3e50 10%,
    #34495e 50%,
    #2c3e50 90%
  );
  background-size: 300% 100%;
  animation: movingLine 6s linear infinite;
}
.catalogo-container {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 20px;
    padding-top: 20px;
}
.product-card {
    background: white;
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.08);
    display: flex;
    flex-direction: column;
    align-items: center;
    transition: transform 0.2s;
}
.product-card:hover {
    transform: scale(1.02);
}
.product-card img {
    max-width: 100%;
    max-height: 150px;
    border-radius: 8px;
    object-fit: cover;
    margin-bottom: 12px;
}
.product-card h4 {
    color: #2c3e50;
    font-size: 16px;
    margin-bottom: 8px;
    text-align: center;
}
.product-card p {
    font-size: 14px;
    color: #555;
    margin: 2px 0;
    text-align: center;
}
.pagination {
    text-align: center;
    margin-top: 30px;
}
.pagination a {
    margin: 0 5px;
    text-decoration: none;
    padding: 8px 12px;
    border-radius: 6px;
    background: #3498db;
    color: white;
    font-weight: bold;
    transition: background 0.3s;
}
.pagination a:hover {
    background: #21618c;
}
.pagination strong {
    margin: 0 5px;
    color: #2980b9;
}
.modal {
  display: none;
  position: fixed;
  z-index: 9999;
  left: 0;
  top: 0;
  width: 100%;
  height: 100%;
  background-color: rgba(0,0,0,0.5);
  overflow: auto;
}
.modal-content {
  background-color: #fff;
  margin: 5% auto;
  padding: 30px;
  border-radius: 12px;
  max-width: 900px;
  width: 90%;
  animation: fadeIn 0.3s ease;
  box-shadow: 0 8px 20px rgba(0,0,0,0.2);
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(-20px); }
  to { opacity: 1; transform: translateY(0); }
}
.cerrar {
  float: right;
  font-size: 24px;
  color: #aaa;
  font-weight: bold;
  cursor: pointer;
}
.cerrar:hover {
  color: #e74c3c;
}
/* Estilo tabla dentro del modal */
.modal-content table {
  width: 100%;
  border-collapse: collapse;
  margin-top: 20px;
}
.modal-content th, .modal-content td {
  padding: 10px 14px;
  text-align: left;
  border-bottom: 1px solid #ddd;
}
.modal-content th {
  background-color: #2c3e50;
  color: white;
}
.modal-content tr:hover {
  background-color: #f1f1f1;
}
#popup-exito {
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    background: rgba(0, 0, 0, 0.4);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 9999;
    animation: fadeIn 0.4s ease forwards;
}
#popup-exito .mensaje {
    background: linear-gradient(to left, #2ecc71, #27ae60);
    padding: 20px 40px;
    border-radius: 16px;
    box-shadow: 0 8px 30px rgba(0, 0, 0, 0.3);
    font-size: 20px;
    font-weight: bold;
    color: white;
    text-align: center;
    animation: scaleIn 0.4s ease forwards;
    transform: scale(0.8);
    opacity: 0;
}
@keyframes fadeIn {
    to {
        opacity: 1;
    }
}
@keyframes scaleIn {
    to {
        transform: scale(1);
        opacity: 1;
    }
}
@keyframes fadeOut {
    to {
        opacity: 0;
        transform: scale(0.9);
    }
}
.check-icon {
  width: 80px;
  height: 80px;
  stroke: #fff;
  stroke-width: 2;
  stroke-linecap: round;
  stroke-linejoin: round;
  background: #2ecc71;
  border-radius: 50%;
  padding: 10px;
  box-shadow: 0 0 15px rgba(0, 0, 0, 0.3);
  margin: 0 auto 10px auto;
  display: block;
}
.check-circle {
  stroke-dasharray: 157;
  stroke-dashoffset: 157;
  animation: drawCircle 0.6s ease-out forwards;
}
.check-mark {
  stroke-dasharray: 36;
  stroke-dashoffset: 36;
  animation: drawCheck 0.4s ease-out 0.5s forwards;
}
.texto-popup {
  margin-top: 10px;
  font-size: 18px;
  color: white;
  font-weight: bold;
  animation: fadeInText 0.4s ease-in 0.8s forwards;
  opacity: 0;
}
@keyframes drawCircle {
  to {
    stroke-dashoffset: 0;
  }
}
@keyframes drawCheck {
  to {
    stroke-dashoffset: 0;
  }
}
@keyframes fadeInText {
  to {
    opacity: 1;
  }
}
.formulario-entrevista {
    display: flex;
    flex-direction: column;
    gap: 15px;
}
.campo-form {
    display: flex;
    flex-direction: column;
}
.campo-form label {
    font-weight: bold;
    color: #2c3e50;
    margin-bottom: 6px;
}
.campo-form input,
.campo-form textarea {
    padding: 12px;
    border: 1px solid #ccc;
    border-radius: 10px;
    font-size: 15px;
    transition: border 0.3s;
}
.campo-form input:focus,
.campo-form textarea:focus {
    border-color: #3498db;
    outline: none;
    box-shadow: 0 0 5px rgba(52, 152, 219, 0.3);
}
.grupo-flex {
    display: flex;
    gap: 20px;
    flex-wrap: wrap;
}
.grupo-flex .campo-form {
    flex: 1;
}
    .filtros {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 20px;
      margin: 20px;
    }
    .filtros input, .filtros select {
      padding: 10px;
      border-radius: 8px;
      border: 1px solid #ccc;
      min-width: 180px;
    }
        .tabla-contenedor {
            overflow-x: auto;
            padding: 10px;
            display: flex;
            justify-content: center;
        padding: 10px;
        }
.tabla-scroll-x {
    width: 100%;
    overflow-x: auto;
    /* Opcional: para una sombra elegante debajo de la barra */
    box-shadow: 0 2px 8px rgba(52, 73, 94, 0.05);
    margin-bottom: 16px;
}
        table {
            width: 100%;
            border-collapse: collapse;
            background: white;
            border-radius: 12px;
            box-shadow: 0 8px 20px rgba(0,0,0,0.08);
            overflow: hidden;
            min-width: 600px;
        }
        th, td {
            padding: 14px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }
        th {
            background-color: #2c3e50;
            color: white;
        }
        tr:hover {
            background-color: #f1f1f1;
        }
        .volver-btn {
            display: inline-block;
            margin: 20px auto;
            background: linear-gradient(120deg, #2980b9, #3498db, #2980b9);
            background-size: 200% auto;
            color: white;
            padding: 12px 28px;
            border: none;
            border-radius: 8px;
            text-decoration: none;
            font-size: 16px;
            transition: transform 0.3s ease;
            animation: shimmer 3s infinite linear;
            text-align: center;
        }
        .volver-btn:hover {
            background: #1c5980;
        }
        @keyframes shimmer {
            0% {
                background-position: -200% 0;
            }
            100% {
                background-position: 200% 0;
            }
        }
        @media (max-width: 600px) {
        .tabla-contenedor {
            overflow-x: auto;
            justify-content: flex-start;
        }
        table {
            min-width: 100%;
        }
        }
.input-evaluacion {
  width: 100%;
  padding: 12px 14px;
  border: 1px solid #ccc;
  border-radius: 10px;
  font-size: 15px;
  transition: border 0.3s, box-shadow 0.3s;
  font-family: 'Segoe UI', sans-serif;
}
.input-evaluacion:focus {
  border-color: #3498db;
  box-shadow: 0 0 5px rgba(52, 152, 219, 0.4);
  outline: none;
}
#estadoSelect {
  appearance: none;
  background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg fill='%233498db' height='24' viewBox='0 0 24 24' width='24' xmlns='http://www.w3.org/2000/svg'%3E%3Cpath d='M7 10l5 5 5-5z'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 12px center;
  background-size: 20px;
}
.btn-cv-profesional {
    display: inline-block;
    background: linear-gradient(90deg, #1abc9c, #16a085);
    color: white;
    padding: 12px 28px;
    font-size: 16px;
    font-weight: bold;
    border-radius: 30px;
    text-decoration: none;
    box-shadow: 0 6px 14px rgba(22, 160, 133, 0.4);
    transition: all 0.3s ease;
    position: relative;
}
.btn-cv-profesional:hover {
    background: linear-gradient(90deg, #16a085, #1abc9c);
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(22, 160, 133, 0.5);
}
.icono-pdf {
    font-size: 20px;
    margin-right: 10px;
}
.nav-bar-pro {
    background: #34495e;
    box-shadow: inset 0 -2px 4px rgba(0,0,0,0.1);
    overflow-x: auto;
    white-space: nowrap;
}
.nav-list-pro {
    list-style: none;
    margin: 0;
    padding: 0 20px;
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 30px;
}
.nav-list-pro li a {
    color: white;
    font-weight: bold;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    border-radius: 30px;
    transition: background 0.3s, transform 0.3s;
    position: relative;
}
.nav-list-pro li a:hover {
    background: #2c3e50;
    transform: scale(1.05);
}
.nav-list-pro li a::after {
    content: '';
    position: absolute;
    height: 3px;
    background: #3498db;
    width: 0%;
    left: 50%;
    bottom: 4px;
    transition: all 0.3s ease-in-out;
    transform: translateX(-50%);
}
.nav-list-pro li a:hover::after {
    width: 60%;
}
@media (max-width: 768px) {
  .nav-list-pro {
    gap: 16px;
    padding: 10px;
  }
  .nav-list-pro li a {
    font-size: 14px;
    padding: 8px 12px;
  }
}
.subnav {
  display: flex;
  gap: 20px;
  padding: 12px 30px;
  background: #dff3f9;
  border-bottom: 3px solid #3498db;
  animation: fadeIn 0.3s ease;
}
.subnav a {
  color: #2c3e50;
  font-weight: 600;
  text-decoration: none;
  background: #ecf0f1;
  padding: 8px 16px;
  border-radius: 20px;
  transition: all 0.3s ease;
}
.subnav a:hover {
  background: #3498db;
  color: white;
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(-10px); }
  to { opacity: 1; transform: translateY(0); }
}
.usuario-barra {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 10px;
  color: white;
  font-weight: bold;
}
.usuario-barra img {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: white;
  padding: 2px;
}
.usuario-barra span {
  font-weight: bold;
  font-size: 15px;
  white-space: nowrap;
}
.usuario-dropdown {
  position: absolute;
  top: 100%;
  right: 30px;
  margin-top: 5px;
  background: white;
  color: #2c3e50;
  border-radius: 10px;
  box-shadow: 0 4px 12px rgba(0,0,0,0.15);
  padding: 15px 20px;
  min-width: 220px;
  display: none;
  z-index: 999;
  font-size: 15px;
  animation: fadeIn 0.3s ease-in-out;
    transition: all 0.3s ease-in-out;
}
.usuario-dropdown p {
  margin: 8px 0;
}
.usuario-barra {
  cursor: pointer;
  position: relative;
}
.btn-logout-dropdown {
  display: block;
  background: #e74c3c;
  color: white;
  text-align: center;
  padding: 10px 0;
  border-radius: 6px;
  text-decoration: none;
  font-weight: bold;
  transition: background 0.3s, transform 0.2s;
}
.btn-logout-dropdown:hover {
  background: #c0392b;
  transform: scale(1.03);
}
.menu-lateral {
  position: fixed;
  top: 0; /* Se fija desde la parte superior de la pantalla */
  left: 0;
  width: 250px;
  height: 100%; /* Que ocupe toda la altura */
  background: #f7f9fb;
  color: #2d3436;
  padding: 30px 20px;
  box-shadow: 4px 0 12px rgba(0,0,0,0.06);
  box-sizing: border-box;
  z-index: 900;
  overflow-y: auto; /* Para que el menú lateral pueda hacer scroll interno si hay muchos elementos */
  transition: transform .3s ease;
}
.menu-lateral h3 {
  font-size: 17px;
  margin-bottom: 20px;
  color: #0984e3;
  border-bottom: 2px solid #0984e3;
  padding-bottom: 10px;
  font-weight: 600;
}
.menu-lateral ul {
  list-style: none;
  padding: 0;
  margin: 0;
}
.menu-lateral ul li {
  margin-bottom: 14px;
}
.menu-lateral ul li a {
  color: #2d3436;
  text-decoration: none;
  font-weight: 500;
  font-size: 15px;
  display: flex;
  align-items: center;
  gap: 10px;
  transition: all 0.3s;
  padding: 8px 12px;
  border-radius: 6px;
}
.menu-lateral ul li a:hover {
  background: #dcdde1;
  color: #0984e3;
  transform: translateX(4px);
}
.menu-toggle {
  display: none;
  position: fixed;
  top: 100px;
  left: 20px;
  background: #0984e3;
  color: white;
  border: none;
  border-radius: 6px;
  padding: 10px 14px;
  font-size: 20px;
  z-index: 1001;
  box-shadow: 0 4px 12px rgba(0,0,0,0.2);
  cursor: pointer;
}
/* ---------- Escritorio ---------- */
@media (min-width: 992px) {
  /* Botón para ocultar (dentro del menú) */
  .sidebar-toggle-btn {
    position: absolute;
    top: 10px;
    right: 10px;
    border: 0;
    background: #e9eef5;
    color: #2c3e50;
    width: 34px;
    height: 34px;
    border-radius: 8px;
    display: grid;
    place-items: center;
    cursor: pointer;
    box-shadow: 0 2px 8px rgba(0,0,0,.08);
        padding: 0px 0px;
  }
  .sidebar-toggle-btn:hover { background: #dbe7f6; }
  /* Botón para mostrar (fuera, flotante en el borde izquierdo) */
  .sidebar-show-btn {
    position: fixed;
    top: 160px;           /* ajústalo si tu header es más alto/bajo */
    left: 10px;
    border: 0;
    background: #e9eef5;
    color: #2c3e50;
    width: 36px;
    height: 36px;
    border-radius: 8px;
    display: grid;
    place-items: center;
    cursor: pointer;
    box-shadow: 0 2px 10px rgba(0,0,0,.12);
    z-index: 1002;
    opacity: 0;                 /* oculto por defecto */
    pointer-events: none;       /* no clickeable por defecto */
    transition: opacity .2s ease;
    padding: 0px 0px;
  }
  .sidebar-show-btn:hover { background: #dbe7f6; }
  /* Cuando el body tiene el colapso activado */
  body.sidebar-collapsed .menu-lateral {
    transform: translateX(-100%);   /* se sale de pantalla a la izquierda */
  }
  body.sidebar-collapsed .main-content {
    margin-left: 0 !important;      /* el contenido ocupa todo */
  }
  body.sidebar-collapsed #sidebarShowBtn {
    opacity: 1;
    pointer-events: auto;
  }
}
/* ---------- Móvil/Tablet: no mostrar botón flotante de escritorio ---------- */
@media (max-width: 991px) {
  .sidebar-toggle-btn,
  .sidebar-show-btn { display: none !important; }
}
/* Responsive en móviles */
@media (max-width: 768px) {
  .menu-lateral {
    position: fixed; /* Mejor experiencia móvil */
    top: 0;
    left: 0;
    width: 250px;
    height: 100%;
    background: #fff; /* O el color de tu menú */
    box-shadow: 2px 0 5px rgba(0,0,0,0.1);
    transform: translateX(-100%);
    transition: transform 0.3s ease;
    z-index: 9;
  }
  .menu-lateral.active {
    transform: translateX(0);
  }
  .main-content {
    margin-left: 0 !important;
    transition: margin-left 0.3s ease;
  }
  .menu-toggle {
    position: fixed; /* Para que siempre sea visible */
    top: 15px;
    left: 15px;
    display: flex;
    flex-direction: column;
    justify-content: space-around;
    width: 30px;
    height: 30px;
    background: transparent;
    border: none;
    cursor: pointer;
    padding: 0;
    z-index: 10;
  }
  .menu-toggle span {
    width: 100%;
    height: 3px;
    background-color: #333; /* Cambia según tu paleta */
    border-radius: 2px;
    transition: all 0.3s ease-in-out;
    transform-origin: 1px;
  }
  /* ANIMACIÓN AL ACTIVAR (hamburger a X) */
  .menu-toggle.active span:nth-child(1) {
    transform: rotate(45deg) translate(5px, 5px);
  }
  .menu-toggle.active span:nth-child(2) {
    opacity: 0;
  }
  .menu-toggle.active span:nth-child(3) {
    transform: rotate(-45deg) translate(5px, -5px);
  }
}
.main-content {
    margin-left: 240px;
    padding: 30px;
}
    .grid-personal {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
      gap: 20px;
      padding: 10px;
    }
    .card-personal {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 4px 12px rgba(0,0,0,0.08);
      display: flex;
      flex-direction: column;
      align-items: center;
      transition: transform 0.2s;
      position: relative;
    }
    .card-personal:hover {
      transform: scale(1.02);
    }
    .card-personal h3 {
      color: #2c3e50;
      margin: 10px 0 6px 0;
      text-align: center;
      font-size: 18px;
    }
    .card-personal p {
      margin: 4px 0;
      font-size: 14px;
      color: #555;
      text-align: center;
    }
    .btn-ver {
      margin-top: 10px;
      background: #2980b9;
      color: white;
      padding: 8px 20px;
      border-radius: 20px;
      text-decoration: none;
      font-weight: bold;
      transition: background 0.3s;
      font-size: 14px;
    }
    .btn-ver:hover {
      background: #1c5980;
    }
    .icono-persona {
      font-size: 40px;
      background: #3498db;
      color: white;
      width: 70px;
      height: 70px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      margin-bottom: 10px;
    }
    @media (max-width: 768px) {
      .main-content {
        margin-left: 0;
        padding: 20px;
      }
    }
        .search-form { text-align: center; margin-bottom: 20px; }
    .search-input {
      padding: 10px; width: 60%; max-width: 400px;
      border-radius: 8px; border: 1px solid #ccc; font-size: 16px;
    }
    .search-btn {
      padding: 10px 20px; background: #3498db; color: white;
      border: none; border-radius: 8px; cursor: pointer; font-size: 16px;
    }
    .search-btn:hover { background: #2980b9; }
    .grid-personal {
      display: grid; grid-template-columns: repeat(auto-fill, minmax(260px,1fr));
      gap: 20px; margin-top: 20px;
    }
    .card-personal {
      background: white; border-radius: 12px; padding: 20px;
      box-shadow: 0 4px 12px rgba(0,0,0,0.08); text-align: center;
      transition: transform 0.2s;
    }
    .card-personal:hover { transform: scale(1.02); }
    .card-personal h3 { margin: 10px 0 5px; color: #2c3e50; }
    .card-personal p { margin: 4px 0; font-size: 14px; color: #555; }
    .btn-ver {
      display: inline-block; margin-top: 10px;
      background: #2980b9; color: white; padding: 8px 20px;
      border-radius: 20px; text-decoration: none; font-weight: bold;
      font-size: 14px;
    }
    .btn-ver:hover { background: #1c5980; }
    .pagination {
      text-align: center; margin: 30px 0;
    }
    .pagination a, .pagination strong {
      margin: 0 5px; text-decoration: none; padding: 8px 12px;
      border-radius: 6px; background: #3498db; color: white;
      font-weight: bold; transition: background 0.3s;
    }
    .pagination a:hover { background: #21618c; }
    .pagination strong { background: #2980b9; }
        .search-form { text-align: center; margin-bottom: 20px; }
        .search-input {
            padding: 10px; width: 60%; max-width: 400px;
            border-radius: 8px; border: 1px solid #ccc; font-size: 16px;
        }
table {
    width: 100%;
    min-width: 1200px;
    border-collapse: collapse;
    background: white;
    border-radius: 12px;
    box-shadow: 0 8px 20px rgba(0,0,0,0.08);
    /* max-width: 1000px; <-- QUITA esto */
    margin: 0 auto;
}
        th, td { padding: 14px; border-bottom: 1px solid #ddd; text-align: left; font-size: 13px;}
        th { background: #2c3e50; text-align: center; color: white; }
        tr:hover { background: #f1f1f1; }
        .pagination {
            text-align: center; margin: 30px 0;
        }
        .pagination a, .pagination strong {
            margin: 0 5px; text-decoration: none;
            padding: 8px 12px; border-radius: 6px;
            background: #3498db; color: white;
            font-weight: bold; transition: background 0.3s;
        }
        .pagination a:hover { background: #21618c; }
        .pagination strong { background: #2980b9; }
        .fw-bold {
    font-weight: 700 !important;
}
.ms-2 {
    margin-left: .5rem !important;
}
.col-acciones { white-space: nowrap; text-align: center; }
.btn-accion {
  display: inline-block;
  margin: 0 6px;
  background: #2980b9;
  color: #fff;
  padding: 8px 14px;
  border-radius: 20px;
  border: 0;
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
}
.btn-accion i { margin-right: 6px; }
.btn-accion:hover { filter: brightness(0.92); }
.btn-detalles { background: #2980b9; }
.btn-planillas { background: #16a085; }
.badge-vigente{
  display:inline-block;
  margin-left:8px;
  padding:2px 8px;
  font-size:12px;
  border-radius:12px;
  background:#27ae60;
  color:#fff;
  font-weight:700;
}
.estado-activo   { color:#27ae60; font-weight:700; }
.estado-inactivo { color:#c0392b; font-weight:700; }
.modal-actions{
  display:flex; gap:10px; justify-content:flex-end; margin-top:16px;
}
.btn-sec{
  background:#7f8c8d; color:#fff; border:0; border-radius:8px; padding:10px 14px; cursor:pointer; font-weight:600;
}
.btn-prim{
  background:#2980b9; color:#fff; border:0; border-radius:8px; padding:10px 14px; cursor:pointer; font-weight:700;
}
.btn-danger{
  background:#c0392b; color:#fff; border:0; border-radius:8px; padding:10px 14px; cursor:pointer; font-weight:700;
}
    </style>
    <link rel="stylesheet" href="<?= n360_asset('assets/css/header_n360.css') ?>">
<link rel="stylesheet" href="<?= n360_asset('assets/css/sidebar_n360.css') ?>">
<link rel="stylesheet" href="<?= n360_asset('assets/css/main_n360.css') ?>">
<link rel="stylesheet" href="<?= n360_asset('assets/css/footer_n360.css') ?>">
<link rel="stylesheet" href="<?= n360_asset('assets/css/content_n360.css') ?>">
<link rel="stylesheet" href="<?= n360_asset('assets/css/rrhh_tabla_trabajadores_n360.css') ?>">
</head>
<body>
<?php if ($exito): ?>
<div id="popup-exito">
  <div class="mensaje">
    <svg class="check-icon" viewBox="0 0 52 52">
      <circle class="check-circle" cx="26" cy="26" r="25" fill="none" />
      <path class="check-mark" fill="none" d="M14 27 l8 8 l16 -16" />
    </svg>
    <p class="texto-popup">¡Trabajador registrado correctamente!</p>
  </div>
</div>
<?php endif; ?>
<?php n360_render_header(); ?>
<?php n360_render_sidebar(); ?>
<div class="main-content n360-main n360-main--module">
<?php n360_render_content_separator('top'); ?>
<section class="rrhh-workers-hero">
  <div class="rrhh-workers-hero__copy">
    <span class="rrhh-workers-eyebrow"><i class="bi bi-people-fill"></i> RRHH - PERSONAL</span>
    <h1>Tabla de trabajadores</h1>
    <p>Vista operativa para consultar personal, contratos, licencias y datos de seguimiento sin salir de la tabla.</p>
  </div>
  <div class="rrhh-workers-hero__actions">
    <a href="../nregrcdn_h.php" class="rrhh-top-btn rrhh-top-btn--primary">
      <i class="bi bi-person-plus-fill"></i>
      <span>Nuevo</span>
    </a>
    <a href="../nlaskdrcdn_h.php" class="rrhh-top-btn">
      <i class="bi bi-search"></i>
      <span>Buscar trabajador</span>
    </a>
  </div>
</section>

<section class="rrhh-workers-kpis" aria-label="Resumen de trabajadores">
  <article class="rrhh-kpi">
    <span>Trabajadores</span>
    <strong><?= number_format((int)$totalRows) ?></strong>
  </article>
  <article class="rrhh-kpi rrhh-kpi--ok">
    <span>Contrato activo</span>
    <strong><?= number_format((int)$contratosActivos) ?></strong>
  </article>
  <article class="rrhh-kpi rrhh-kpi--warn">
    <span>Licencias</span>
    <strong><?= number_format((int)$consultaCounts['licencias']) ?></strong>
  </article>
  <article class="rrhh-kpi rrhh-kpi--info">
    <span>Emergencias</span>
    <strong><?= number_format((int)$consultaCounts['emergencia']) ?></strong>
  </article>
</section>

<section class="rrhh-worker-tools">
  <div class="rrhh-worker-search">
    <label for="buscador">Buscar</label>
    <div class="rrhh-search-box">
      <i class="bi bi-search"></i>
      <input type="text" id="buscador" placeholder="Nombre, DNI, cargo, licencia...">
    </div>
  </div>
  <div class="rrhh-worker-actions" aria-label="Consultas rápidas">
    <button type="button" class="rrhh-consulta-btn rrhh-consulta-btn--license" data-rrhh-modal-open="rrhhModalLicencias">
      <i class="bi bi-award-fill"></i><span>Licencias</span><small><?= number_format((int)$consultaCounts['licencias']) ?></small>
    </button>
    <button type="button" class="rrhh-consulta-btn rrhh-consulta-btn--birthday" data-rrhh-modal-open="rrhhModalCumpleanos">
      <i class="bi bi-calendar2-event-fill"></i><span>Cumpleaños</span><small><?= number_format((int)$consultaCounts['cumpleanos']) ?></small>
    </button>
    <button type="button" class="rrhh-consulta-btn rrhh-consulta-btn--job" data-rrhh-modal-open="rrhhModalCargos">
      <i class="bi bi-briefcase-fill"></i><span>Cargos</span><small><?= number_format((int)$consultaCounts['cargos']) ?></small>
    </button>
    <button type="button" class="rrhh-consulta-btn rrhh-consulta-btn--alert" data-rrhh-modal-open="rrhhModalEmergencia">
      <i class="bi bi-telephone-inbound-fill"></i><span>Emergencia</span><small><?= number_format((int)$consultaCounts['emergencia']) ?></small>
    </button>
    <button id="descargarPDF" type="button" class="rrhh-consulta-btn rrhh-consulta-btn--pdf">
      <i class="fa-solid fa-file-pdf"></i><span>PDF</span>
    </button>
  </div>
</section>

<section class="rrhh-workers-table-card">
  <div class="rrhh-table-head">
    <div>
      <h2>Personal registrado</h2>
      <p>Doble lectura rápida de estado contractual, cargo y datos base.</p>
    </div>
    <span class="rrhh-table-pill"><?= number_format(count($trabajadores)) ?> visibles</span>
  </div>
<div class="tabla-scroll-x rrhh-table-wrap">
<table>
    <thead>
        <tr>
            <th>ID</th>
            <th>Nombres y Apellidos</th>
            <th>DNI</th>
            <th>Edad</th>
            <th>Fecha Nacimiento</th>
            <th>Edad</th>
            <th>Tipo</th>
            <th>Cargo</th>
            <th>Licencia de Conducir</th>
            <th>Celular</th>
            <th>Origen de Entrevista</th>
            <th>Contrato</th>
            <th>Acciones</th>
        </tr>
    </thead>
<tbody>
    <?php foreach($trabajadores as $row): ?>
      <tr>
        <td><?= htmlspecialchars($row['clm_tra_id']) ?></td>
        <td><?= htmlspecialchars($row['clm_tra_nombres']) ?></td>
        <td><?= htmlspecialchars($row['clm_tra_dni']) ?></td>
        <td><?= htmlspecialchars($row['clm_tra_sexo']) ?></td>
        <td><?= htmlspecialchars($row['clm_tra_fecha_nacimiento']) ?></td>
        <td><?= $row['edad_actual'] ?> años</td>
        <td><?= htmlspecialchars($row['clm_tra_tipo_trabajador']) ?></td>
        <td><?= htmlspecialchars($row['clm_tra_cargo']) ?></td>
        <!-- Licencia de Conducir -->
        <td>
          <?php
            if (empty($row['clm_tra_nlicenciaconducir'])) {
                // Si no hay licencia
                echo '<span style="color:#888;font-style:italic;"><i class="fa-solid fa-circle-exclamation"></i> Sin licencia registrada</span>';
            } else {
                // Licencia presente
                echo htmlspecialchars($row['clm_tra_nlicenciaconducir']);
            }
          ?>
        </td>
        <td><?= htmlspecialchars($row['clm_tra_celular']) ?></td>
        <!-- Origen de Entrevista -->
        <td>
          <?php
            if (empty($row['clm_tra_identrevista'])) {
                echo '<span style="color:#888;"><i class="fa-solid fa-ban"></i> Directo</span>';
            } else {
                echo 'N° ' . htmlspecialchars($row['clm_tra_identrevista']);
            }
          ?>
        </td>
        <td>
          <?php
            $info = $mapa_contratos[(int)$row['clm_tra_id']] ?? ['tabla_estado' => 'INACTIVO'];
            $estadoTabla = strtoupper($info['tabla_estado'] ?? 'INACTIVO');
            if ($estadoTabla === 'ACTIVO') {
                echo '<span style="color:#27ae60;font-weight:bold;">ACTIVO</span>';
            } else {
                echo '<span style="color:#c0392b;font-weight:bold;">INACTIVO</span>';
            }
          ?>
        </td>
        <td class="col-acciones">
          <a href="detalle_trabajador.php?id=<?= (int)$row['clm_tra_id'] ?>" 
            class="btn-accion btn-detalles" title="Ver detalles">
            <i class="fa-solid fa-magnifying-glass"></i> Detalles
          </a>
          <button type="button"
                  class="btn-accion btn-planillas"
                  title="Ver historial de planillas"
                  onclick="abrirModalPlanillas(<?= (int)$row['clm_tra_id'] ?>,'<?= htmlspecialchars($row['clm_tra_nombres'], ENT_QUOTES) ?>')">
            <i class="fa-solid fa-file-contract"></i> Planillas
          </button>
        </td>
      </tr>
    <?php endforeach; ?>
</tbody>
</table>
</div>
<div class="pagination">
    <?php if($page > 1): ?>
        <a href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>">« Anterior</a>
    <?php endif; ?>
    <?php for($i=1; $i <= $totalPages; $i++): ?>
        <?php if($i == $page): ?>
            <strong><?= $i ?></strong>
        <?php else: ?>
            <a href="?page=<?= $i ?>&search=<?= urlencode($search) ?>"><?= $i ?></a>
        <?php endif; ?>
    <?php endfor; ?>
    <?php if($page < $totalPages): ?>
        <a href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>">Siguiente »</a>
    <?php endif; ?>
</div>
</section>
<?php $stmt->close(); $conn->close(); ?>
<div id="modalPlanillas" class="modal">
  <div class="modal-content">
    <span class="cerrar" onclick="cerrarModalPlanillas()">&times;</span>
    <h3 id="tituloPlanillas" style="margin-top:0;">Historial de Planillas</h3>
    <div id="contenedorPlanillas">
      <p>Cargando…</p>
    </div>
  </div>
</div>

<?php require __DIR__ . '/consultas_modales.php'; ?>

</div>
<?php n360_render_content_separator('bottom'); ?>
<?php n360_render_footer(); ?>
<script>
document.getElementById('descargarPDF').addEventListener('click', function () {
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({
        orientation: 'landscape',
        unit: 'pt',
        format: 'A4'
    });
    // Imágenes (asegúrate de la ruta)
    const logoDer = "../../img/norte360_black.png";     // Cambia si quieres otra
    const logoIzq = "../../img/IMG_3004.png";     // Cambia si quieres otra
    // Carga las dos imágenes (usa promesas para cargarlas antes de generar el PDF)
    Promise.all([
        getImageBase64(logoIzq),
        getImageBase64(logoDer)
    ]).then(function ([imgIzq, imgDer]) {
        // Izquierda
        doc.addImage(imgIzq, 'PNG', 40, 28, 90, 40); // (x, y, width, height)
        // Derecha
        doc.addImage(imgDer, 'PNG', doc.internal.pageSize.getWidth() - 130, 28, 90, 40);
        // Título
        doc.setFontSize(16);
        doc.setTextColor(44, 62, 80);
        doc.setFont('helvetica', 'bold');
        doc.text("Lista de Personal - Norte 360°", doc.internal.pageSize.getWidth() / 2, 55, {align: 'center'});
        doc.setLineWidth(1);
        doc.setDrawColor(44,62,80);
        doc.line(40, 78, doc.internal.pageSize.getWidth() - 40, 78);
        // Encabezado debajo de la línea
        doc.setFontSize(10);
        doc.setFont('helvetica', 'normal');
        doc.text("Generado: " + new Date().toLocaleString(), 40, 92);
        // Selecciona solo las columnas a exportar (sin 'Detalles')
        const table = document.querySelector('.tabla-scroll-x table');
        const headers = Array.from(table.querySelectorAll('thead th'))
                            .slice(0, -1) // omite el último (Detalles)
                            .map(th => th.textContent);
        const body = Array.from(table.querySelectorAll('tbody tr')).map(tr => {
            return Array.from(tr.querySelectorAll('td')).slice(0, -1).map(td => td.textContent.trim());
        });
        doc.autoTable({
            head: [headers],
            body: body,
            startY: 105,
            margin: { left: 40, right: 40 },
            theme: 'grid',
            headStyles: { fillColor: [44,62,80], textColor: [255,255,255], fontStyle: 'bold' },
            styles: { font: 'helvetica', fontSize: 8, cellPadding: 4 },
            didDrawPage: function (data) {
                let str = "Página " + doc.internal.getNumberOfPages();
                doc.setFontSize(8);
                doc.text(str, doc.internal.pageSize.getWidth() - 80, doc.internal.pageSize.getHeight() - 20);
                doc.text("Generado: " + new Date().toLocaleString(), 40, doc.internal.pageSize.getHeight() - 20);
            }
        });
        doc.save("lista-personal-norte360.pdf");
    });
    // Función para cargar la imagen y devolverla en base64
    function getImageBase64(url) {
        return new Promise(function (resolve) {
            var img = new window.Image();
            img.setAttribute('crossOrigin', 'anonymous');
            img.onload = function () {
                var canvas = document.createElement('canvas');
                canvas.width = img.width;
                canvas.height = img.height;
                var ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0);
                resolve(canvas.toDataURL('image/png'));
            };
            img.src = url;
        });
    }
});
</script>
<script>
function toggleDropdown() {
  const dropdown = document.getElementById("usuarioDropdown");
  dropdown.style.display = dropdown.style.display === "block" ? "none" : "block";
}
// Cierra si haces clic fuera
document.addEventListener("click", function (e) {
  const barra = document.querySelector(".usuario-barra");
  const dropdown = document.getElementById("usuarioDropdown");
  if (!barra.contains(e.target) && !dropdown.contains(e.target)) {
    dropdown.style.display = "none";
  }
});
</script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const buscador = document.getElementById('buscador');
    const filas = document.querySelectorAll('table tbody tr');
    buscador.addEventListener('input', function() {
        const filtro = this.value.toLowerCase();
        filas.forEach(fila => {
            const celdas = fila.querySelectorAll('td');
            let textoFila = '';
            celdas.forEach(celda => textoFila += celda.textContent.toLowerCase() + ' ');
            if (textoFila.includes(filtro)) {
                fila.style.display = "";
            } else {
                fila.style.display = "none";
            }
        });
    });
});
</script>
<script>
function abrirModalPlanillas(id, nombre) {
  const modal  = document.getElementById('modalPlanillas');
  const cont   = document.getElementById('contenedorPlanillas');
  const titulo = document.getElementById('tituloPlanillas');
  titulo.textContent = 'Historial de Planillas — ' + nombre + ' (ID ' + id + ')';
  cont.innerHTML = '<p>Cargando…</p>';
  modal.style.display = 'block';
  fetch('../api/planillas_historial.php?id=' + encodeURIComponent(id), { credentials: 'same-origin' })
    .then(r => r.json())
    .then(j => {
      if (!j.ok) {
        cont.innerHTML = '<p style="color:#c0392b;">' + (j.error || 'No se pudo cargar el historial.') + '</p>';
        return;
      }
      let html = '';
      if (!j.has_vigente) {
        html += '<div class="alerta-sin-vigente" style="padding:10px 14px;border-radius:8px;background:#fdecea;color:#c0392b;margin-bottom:10px;font-weight:600;">' +
                  'NO TIENE CONTRATO VIGENTE' +
                '</div>';
      }
      if (!j.data || j.data.length === 0) {
        html += '<p class="no-image">Sin registros de planilla.</p>';
      } else {
        html += '<div class="tabla-scroll-x"><table><thead><tr>' +
                  '<th>#</th><th>Fecha de Ingreso</th><th>Tipo</th><th>Estado</th><th>Fecha salida</th><th>Documento</th><th>Comentario</th>' +
                '</tr></thead><tbody>';
        j.data.forEach((it, idx) => {
          const estadoClase = (it.tabla_estado === 'ACTIVO') ? 'estado-activo' : 'estado-inactivo';
          const badge = it.is_vigente ? ' <span class="badge-vigente">VIGENTE</span>' : '';
          html += '<tr>' +
                    '<td>' + (idx + 1) + '</td>' +
                    '<td>' + (it.clm_pl_fechaingrespl || '') + '</td>' +
                    '<td>' + (it.clm_pl_tipo || '') + '</td>' +
                    '<td class="' + estadoClase + '">' + it.tabla_estado + badge + '</td>' +
                    '<td>' + (it.clm_pl_fechasalida || '') + '</td>' +
                    '<td>' + (it.clm_pl_doc ? ('<a href="' + it.clm_pl_doc + '" target="_blank">Ver</a>') : '<span style="color:#888;font-style:italic;">—</span>') + '</td>' +
                    '<td>' + (it.clm_pl_com ? it.clm_pl_com : '') + '</td>' +
                  '</tr>';
        });
        html += '</tbody></table></div>';
      }
      // Botones de acción
      html += '<div class="modal-actions">';
      html += '<button class="btn-sec" onclick="cerrarModalPlanillas()">Cerrar</button>';
      if (j.has_vigente) {
        html += '<button class="btn-danger" onclick="darDeBaja(' + id + ')">Dar de baja</button>';
      } else {
        html += '<button class="btn-prim" onclick="contratar(' + id + ')">Contratar</button>';
      }
      html += '</div>';
      cont.innerHTML = html;
    })
    .catch(() => {
      cont.innerHTML = '<p style="color:#c0392b;">Error de red al cargar el historial.</p>';
    });
}
function cerrarModalPlanillas() {
  document.getElementById('modalPlanillas').style.display = 'none';
}
async function postJSON(url, data) {
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    credentials: 'same-origin',
    body: JSON.stringify(data)
  });
  const text = await res.text();
  let json;
  try { json = JSON.parse(text); }
  catch {
    // Muestra el HTML/fatal del servidor para depurar
    throw new Error(`HTTP ${res.status}. Respuesta no-JSON: ${text.slice(0,200)}`);
  }
  if (!res.ok || json.ok === false) {
    throw new Error(json.error || `HTTP ${res.status}`);
  }
  return json;
}
// Placeholders de acción (ajusta a tus rutas reales)
async function darDeBaja(trabId) {
  if (!confirm('¿Dar de baja el contrato vigente?')) return;
  try {
    await postJSON('../api/planillas_baja.php', { trabid: trabId });
    alert('Baja realizada.');
    const t = document.getElementById('tituloPlanillas').textContent;
    const m = t.match(/—\s*(.+)\s*\(ID/); const nombre = m ? m[1].trim() : 'Trabajador';
    abrirModalPlanillas(trabId, nombre);
    // location.reload(); // si quieres refrescar toda la grilla
  } catch (e) { alert('Error: ' + e.message); }
}
async function contratar(trabId) {
  const tipo = prompt('Tipo de contrato: 1=PLANILLA, 2=RECIBO POR HONORARIOS', '1');
  if (tipo === null) return;
  const tipoInt = parseInt(tipo,10);
  if (![1,2].includes(tipoInt)) { alert('Tipo inválido'); return; }
  try {
    await postJSON('../api/planillas_contratar.php', { trabid: trabId, tipo: tipoInt });
    alert('Contrato creado.');
    const t = document.getElementById('tituloPlanillas').textContent;
    const m = t.match(/—\s*(.+)\s*\(ID/); const nombre = m ? m[1].trim() : 'Trabajador';
    abrirModalPlanillas(trabId, nombre);
    // location.reload();
  } catch (e) { alert('Error: ' + e.message); }
}
// Cerrar si clic fuera
window.addEventListener('click', function(e) {
  const m = document.getElementById('modalPlanillas');
  if (e.target === m) cerrarModalPlanillas();
});
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-rrhh-modal-open]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const modal = document.getElementById(btn.dataset.rrhhModalOpen);
      if (modal) {
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
      }
    });
  });

  document.querySelectorAll('[data-rrhh-modal-close]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const modal = btn.closest('.rrhh-modal');
      if (modal) {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
      }
    });
  });

  document.querySelectorAll('.rrhh-modal').forEach(function (modal) {
    modal.addEventListener('click', function (event) {
      if (event.target === modal) {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
      }
    });
  });

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.rrhh-modal.is-open').forEach(function (modal) {
      modal.classList.remove('is-open');
      modal.setAttribute('aria-hidden', 'true');
    });
  });
});
</script>
<script src="<?= n360_asset('assets/js/header_n360.js') ?>"></script>
<script src="<?= n360_asset('assets/js/sidebar_n360.js') ?>"></script>
</body>
</html>
