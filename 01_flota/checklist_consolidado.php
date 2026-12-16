<?php
require_once __DIR__ . '/../layout/session_start_n360.php';

if (!isset($_SESSION['usuario'])) {
    header('Location: ../login/login.php');
    exit();
}

header('Location: ../01_amantenimiento/checklist_consolidado.php');
exit();
