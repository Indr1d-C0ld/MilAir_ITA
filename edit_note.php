<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/analista_lib.php';
auth_bootstrap();
require_role('collaboratore');

$dbPath = EVENTS_DB_PATH;
try { $hex = analista_hex($_GET['hex'] ?? $_POST['hex'] ?? ''); } catch (InvalidArgumentException $e) { http_response_code(400); die('HEX mancante o non valido.'); }
// Pagina da cui si è arrivati (con i suoi filtri e la sua pagina): prima dopo il
// salvataggio si tornava sempre alla prima pagina di index.php senza filtri.
$returnUrl = safe_local_url($_GET['return'] ?? $_POST['return'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        nota_imposta(analista_db(), $hex, is_string($_POST['note'] ?? null) ? $_POST['note'] : '');
        header('Location: ' . $returnUrl);
        exit;
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        die(htmlspecialchars($e->getMessage()));
    } catch (Exception $e) {
        error_log('edit_note.php: ' . $e->getMessage());
        die("Errore durante il salvataggio della nota.");
    }
}

// Leggi nota esistente
$note = '';
try {
    $db = new SQLite3($dbPath, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);
    $stmt = $db->prepare("SELECT note FROM notes WHERE hex = ?");
    $stmt->bindValue(1, $hex);
    $res = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if ($res) $note = $res['note'];
} catch (Exception $e) { /* ignore */ }
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Modifica nota per <?= htmlspecialchars($hex) ?></title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <?php render_nav(); ?>
    <h2>Modifica nota per HEX <?= htmlspecialchars($hex) ?></h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= htmlspecialchars($returnUrl) ?>">
        <textarea name="note" rows="5" cols="50" maxlength="<?= NOTA_MAX ?>"><?= htmlspecialchars($note) ?></textarea><br>
        <small>La nota è pubblica: la legge chiunque visiti il sito, in tabella e nella scheda. Lascia vuoto e salva per rimuoverla.</small><br>
        <button type="submit">Salva</button>
        <a href="<?= htmlspecialchars($returnUrl) ?>" class="btn">Annulla</a>
    </form>
</body>
</html>