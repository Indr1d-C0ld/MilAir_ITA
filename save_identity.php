<?php
require_once __DIR__ . '/percorsi.php';
// Salva correzioni manuali dell'analista (reg/callsign/model_t) e/o carica manualmente
// una foto per un contatto identificato solo parzialmente, senza attendere il ciclo
// di scraping automatico. Risponde in JSON (chiamato via fetch da index.php).
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/analista_lib.php';
auth_bootstrap();

header('Content-Type: application/json; charset=utf-8');

function respond($ok, $data = []) {
    echo json_encode(array_merge(['ok' => $ok], $data));
    exit;
}

function sanitizeCode($value) {
    return preg_replace('/[^A-Za-z0-9_\-]/', '', strtoupper(trim($value)));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    respond(false, ['error' => 'metodo non consentito']);
}

// require_role() risponderebbe con una pagina HTML in caso di rifiuto: per un
// endpoint JSON è più corretto un errore JSON esplicito.
if ((ROLE_RANK[current_role()] ?? 0) < ROLE_RANK['collaboratore']) {
    http_response_code(is_logged_in() ? 403 : 401);
    respond(false, ['error' => 'accesso non autorizzato: effettua il login come collaboratore o admin']);
}
require_csrf();

$hex = sanitizeCode($_POST['hex'] ?? '');
if (!preg_match('/^[0-9A-F]{6}$/', $hex)) {
    http_response_code(400);
    respond(false, ['error' => 'hex non valido']);
}
$hexLower = strtolower($hex);

// Marche e nominativo: lettere, cifre e trattino, al massimo 12 caratteri (le marche più
// lunghe ne hanno 10). Altro testo finiva negli onclick della tabella e, lungo, costava
// secondi di CPU a ogni immagine di condivisione (ci_testo()).
$reg = strtoupper(trim(is_string($_POST['reg'] ?? null) ? $_POST['reg'] : ''));
$callsign = strtoupper(trim(is_string($_POST['callsign'] ?? null) ? $_POST['callsign'] : ''));
foreach (['reg' => $reg, 'callsign' => $callsign] as $campo => $valore) {
    if ($valore !== '' && !preg_match('/^[A-Z0-9-]{1,12}$/', $valore)) {
        http_response_code(400);
        respond(false, ['error' => "$campo non valido: solo lettere, cifre e trattino, al massimo 12 caratteri"]);
    }
}
// sanitizeCode() e non solo strtoupper/trim: $modelT finisce nel NOME DI FILE
// della foto modello (vedi $modelForPhoto più sotto), quindi deve essere ridotto
// ai soli caratteri sicuri. Senza, un valore come "../../EVIL" sopravviveva
// intatto fino a imagejpeg(), permettendo di scrivere .jpg fuori da photos/.
// La stessa sanificazione era già applicata al ramo 'current_model_t': la
// differenza fra i due era una svista, non una scelta.
$modelT = sanitizeCode($_POST['model_t'] ?? '');
$clearOverride = isset($_POST['clear_override']);

try {
    if ($clearOverride) correzione_togli(analista_db(), $hexLower);
    else correzione_imposta(analista_db(), $hexLower, ['reg' => $reg, 'callsign' => $callsign, 'model_t' => $modelT]);
    // Nessun campo compilato e nessuna rimozione: si stanno caricando solo foto,
    // la tabella delle correzioni non va toccata.
} catch (Exception $e) {
    http_response_code(500);
    error_log('save_identity.php: ' . $e->getMessage());
    respond(false, ['error' => 'salvataggio non riuscito']);
}

// ---------------------------------------------------------------------------
// Upload foto manuale (opzionale, indipendente dal salvataggio dell'identità)

function handleImageUpload($fieldName, $destDir, $destBasename, &$errors) {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return false;
    }
    $file = $_FILES[$fieldName];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = "$fieldName: errore di upload (codice " . $file['error'] . ')';
        return false;
    }
    if ($file['size'] > 8 * 1024 * 1024) {
        $errors[] = "$fieldName: file troppo grande (max 8MB)";
        return false;
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false) {
        $errors[] = "$fieldName: il file non è un'immagine valida";
        return false;
    }

    $image = null;
    switch ($info['mime']) {
        case 'image/jpeg': $image = @imagecreatefromjpeg($file['tmp_name']); break;
        case 'image/png':  $image = @imagecreatefrompng($file['tmp_name']); break;
        case 'image/gif':  $image = @imagecreatefromgif($file['tmp_name']); break;
        case 'image/webp': $image = @imagecreatefromwebp($file['tmp_name']); break;
        default:
            $errors[] = "$fieldName: formato non supportato (usa JPG, PNG, GIF o WEBP)";
            return false;
    }
    if (!$image) {
        $errors[] = "$fieldName: impossibile decodificare l'immagine";
        return false;
    }

    // Appiattisce eventuale trasparenza su sfondo bianco prima di salvare come JPEG
    $width = imagesx($image);
    $height = imagesy($image);
    $flat = imagecreatetruecolor($width, $height);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $image, 0, 0, 0, 0, $width, $height);
    imagedestroy($image);

    if (!is_dir($destDir)) {
        mkdir($destDir, 0775, true);
    }
    $destPath = $destDir . '/' . $destBasename . '.jpg';
    $ok = imagejpeg($flat, $destPath, 90);
    imagedestroy($flat);

    if (!$ok) {
        $errors[] = "$fieldName: impossibile salvare l'immagine sul server";
        return false;
    }
    return true;
}

$uploadErrors = [];
// La foto reale non si carica piu': arriva dalle fonti (ps_lib.php), senza copie sul server.
$modelForPhoto = $modelT !== '' ? $modelT : sanitizeCode($_POST['current_model_t'] ?? '');
$photoModelSaved = false;
if ($modelForPhoto !== '') {
    $photoModelSaved = handleImageUpload('photo_model', __DIR__ . '/photos', $modelForPhoto, $uploadErrors);
}

respond(true, [
    'hex' => $hexLower,
    'cleared' => $clearOverride,
    'photo_model_saved' => $photoModelSaved,
    'upload_errors' => $uploadErrors,
]);
