<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/analista_lib.php';
auth_bootstrap();
require_role('collaboratore');

$isAjax = isset($_POST['ajax']) || isset($_GET['ajax']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'metodo non consentito']);
    } else {
        echo 'Metodo non consentito.';
    }
    exit;
}
require_csrf();

$hex = is_string($_POST['hex'] ?? null) ? strtolower(trim($_POST['hex'])) : '';
if (!preg_match('/^[0-9a-f]{6}$/', $hex)) $hex = '';   // solo un hex ICAO: finiva nella pagina dei preferiti
$action = $_POST['action'] ?? 'add';
$returnUrl = safe_local_url($_POST['return'] ?? '');

if (!$hex) {
    if ($isAjax) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'hex mancante']);
        exit;
    }
    header('Location: index.php');
    exit;
}

try {
    preferito_imposta(analista_db(), $hex, $action !== 'remove');

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'hex' => $hex, 'action' => $action]);
        exit;
    }
    header('Location: ' . $returnUrl);
    exit;
} catch (Exception $e) {
    http_response_code(500);
    if ($isAjax) {
        header('Content-Type: application/json');
        error_log('toggle_favorite.php: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'salvataggio non riuscito']);
        exit;
    }
    error_log('toggle_favorite.php: ' . $e->getMessage());
    die("Errore durante il salvataggio del preferito.");
}
