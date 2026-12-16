<?php
// Punto de entrada común para páginas, acciones, descargas y API de Norte360.
require_once __DIR__ . '/web_access_n360.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
n360_web_check_session();
