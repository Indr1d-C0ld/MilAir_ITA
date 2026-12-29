<?php
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/analista_lib.php';
auth_bootstrap();
require_role('collaboratore');

$isAjax = isset($_POST['ajax']) || isset($_GET['ajax']);
$emojiList = CONTRASSEGNI;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['emoji'])) {
    require_csrf();
    try { $hex = analista_hex($_POST['hex'] ?? ''); } catch (InvalidArgumentException $e) { $hex = ''; }
    $returnUrl = safe_local_url($_POST['return'] ?? '');
    $emoji = $_POST['emoji'];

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

    if ($emoji === '' || in_array($emoji, $emojiList, true)) {
        try {
            contrassegno_imposta(analista_db(), $hex, $emoji);
        } catch (Exception $e) {
            if ($isAjax) {
                http_response_code(500);
                header('Content-Type: application/json');
                error_log('toggle_marker.php: ' . $e->getMessage());
                echo json_encode(['ok' => false, 'error' => 'salvataggio non riuscito']);
                exit;
            }
            error_log('toggle_marker.php: ' . $e->getMessage());
            die("Errore durante il salvataggio del contrassegno.");
        }
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'hex' => $hex, 'emoji' => $emoji]);
            exit;
        }
        header('Location: ' . $returnUrl);
        exit;
    } elseif ($isAjax) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'emoji non valida']);
        exit;
    }
}

if ($isAjax) {
    // Elenco emoji disponibili, per popolare il picker inline lato client (sola lettura)
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'emojiList' => $emojiList]);
    exit;
}

$hex = get_testo('hex');
$returnUrl = safe_local_url($_GET['return'] ?? '');
if (!$hex) {
    header('Location: index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Contrassegna HEX <?= htmlspecialchars($hex) ?></title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <?php render_nav(); ?>
    <h2>Contrassegna <?= htmlspecialchars($hex) ?></h2>
    <p>Scegli un'emoji:</p>
    <form method="post" action="toggle_marker.php">
        <?= csrf_field() ?>
        <input type="hidden" name="hex" value="<?= htmlspecialchars($hex) ?>">
        <input type="hidden" name="return" value="<?= htmlspecialchars($returnUrl) ?>">
        <?php foreach ($emojiList as $emoji): ?>
            <button type="submit" name="emoji" value="<?= $emoji ?>" style="font-size:2em;margin:5px;"><?= $emoji ?></button>
        <?php endforeach; ?>
        <br><br>
        <button type="submit" name="emoji" value="" style="font-size:1.2em;">Rimuovi</button>
        <a href="<?= htmlspecialchars($returnUrl) ?>" class="btn">Annulla</a>
    </form>
</body>
</html>
