<?php
define('ACCESS_GRANTED', true);
require_once __DIR__ . '/../layout/session_start_n360.php';
n360_web_require_user();
require_once("../.c0nn3ct/db_securebd2.php");

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $_SESSION['prellenar_trabajador'] = [
        'nombre' => $_POST['nombre'] ?? '',
        'dni' => $_POST['dni'] ?? '',
        'sexo' => $_POST['sexo'] ?? '',
        'celular' => $_POST['celular'] ?? '',
        'cargo' => $_POST['cargo'] ?? '',
        'id_entrevista' => $_POST['id_entrevista'] ?? '',
        'puesto' => 'Personal' ?? ''
        
    ];

    header("Location: ../01_contratos/nregrcdn_h.php?desde=entrevista");
    exit();
} else {
    echo "❌ Método no permitido.";
}

?>
