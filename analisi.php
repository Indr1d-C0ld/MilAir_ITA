<?php
// analisi.php - Le analisi chieste al modello di casa: in coda, bozze da rileggere con le
// cose sospette evidenziate, approvate. Ognuno vede le sue; l'amministratore tutte, e solo
// lui approva. Un'analisi approvata la vedono tutti quelli che hanno un accesso.
require_once __DIR__ . '/percorsi.php';
require_once __DIR__ . '/auth.php';
auth_bootstrap();
require_role('collaboratore');
require_once __DIR__ . '/ia_lib.php';
require_once __DIR__ . '/ia_coda_lib.php';

$io = current_user();
$admin = is_admin_corrente();
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE);
$vede = fn(array $l) => $admin || (int)$l['utente'] === (int)$io['id'] || $l['stato'] === 'approvata';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    $s = fn(string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    if ($s('azione') === 'chiedi') {
        header('Content-Type: application/json; charset=utf-8');
        $r = ia_richiesta($_POST);
        $x = $r ? ia_testo($r) : null;
        if (!$x) { http_response_code(404); exit(json_script(['ok' => false, 'errore' => t('Testo non disponibile')])); }
        $id = ia_accoda($r['tipo'], $r['tipo'] === 'scheda' ? $r['hex'] : ($r['tipo'] === 'giorno' ? $r['giorno'] : ''), $x['titolo'], $x['testo'], (int)$io['id']);
        if (!$id) { http_response_code(429); exit(json_script(['ok' => false, 'errore' => t('La coda è piena: riprova più tardi.')])); }
        exit(json_script(['ok' => true, 'id' => $id]));
    }
    $id = (int)$s('id');
    $l = ia_db_riga('SELECT * FROM lavori WHERE id = :i', [':i' => $id]);
    $mia = $l && ($admin || (int)$l['utente'] === (int)$io['id']);
    if (!$mia) { http_response_code(404); exit(t('Pagina non trovata.')); }
    $fatto = '';
    $testo = trim(mb_strcut(mb_scrub(str_replace("\r\n", "\n", $s('risposta'))), 0, IA_MAX_RISPOSTA));
    switch ($s('azione')) {
        case 'salva':
            if ($l['stato'] === 'bozza' && $testo !== '') ia_db_fai('UPDATE lavori SET risposta = :r WHERE id = :i', [':r' => $testo, ':i' => $id]);
            break;
        case 'approva':
            if (!$admin || $l['stato'] !== 'bozza' || $testo === '') break;
            ia_db_fai("UPDATE lavori SET stato = 'approvata', risposta = :r, approvata_da = :d, approvata = :q WHERE id = :i", [':r' => $testo, ':d' => $io['username'], ':q' => time(), ':i' => $id]);
            break;
        case 'diario':
            // nella voce del Diario come sintesi: la pubblicazione resta un gesto a parte
            if (!$admin || $l['tipo'] !== 'giorno' || $testo === '' || !in_array($l['stato'], ['bozza', 'approvata'], true)) break;
            $db = new SQLite3(EVENTS_DB_PATH);
            $db->busyTimeout(5000);
            $st = $db->prepare('UPDATE diary_days SET narrative_md = :t, narrative_model = :m, narrative_generated_at = :q, updated_at = :q WHERE day = :g');
            foreach ([':t' => $testo, ':m' => $l['modello'], ':q' => gmdate('Y-m-d H:i:s') . ' UTC', ':g' => $l['oggetto']] as $k => $v) $st->bindValue($k, $v);
            $st->execute();
            if ($db->changes()) {
                ia_db_fai("UPDATE lavori SET stato = 'approvata', risposta = :r, approvata_da = :d, approvata = :q WHERE id = :i", [':r' => $testo, ':d' => $io['username'], ':q' => time(), ':i' => $id]);
                header('Location: diary.php?day=' . urlencode($l['oggetto']));
                exit;
            }
            break;
        case 'riprova':
            if (in_array($l['stato'], ['errore', 'bozza'], true)) ia_db_fai("UPDATE lavori SET stato = 'attesa', tentativi = 0, risposta = NULL, errore = NULL, finito = NULL WHERE id = :i", [':i' => $id]);
            break;
        case 'elimina':
            if ($l['stato'] === 'corso' || ($l['stato'] === 'approvata' && !$admin)) break;
            ia_db_fai('DELETE FROM lavori WHERE id = :i', [':i' => $id]);
            $fatto = 'elenco';
            break;
    }
    header('Location: analisi.php' . ($fatto ? '' : "?id=$id"));
    exit;
}

$nomiStato = ['attesa' => t('In coda'), 'corso' => t('In lavorazione'), 'bozza' => t('Bozza da rileggere'), 'approvata' => t('Approvata'), 'errore' => t('Non riuscita')];
$nomiTipo = ['scheda' => t('Contatto'), 'giorno' => t('Diario'), 'schemi' => t('Schemi di volo'), 'anomalie' => t('Anomalie'), 'campo' => t('Campo osservato')];
$pagina = fn(array $l) => match ($l['tipo']) { 'scheda' => 'scheda.php?hex=' . urlencode($l['oggetto']), 'giorno' => 'diary.php?day=' . urlencode($l['oggetto']), 'schemi' => 'schemi.php', 'campo' => 'campo.php', default => 'anomalie.php' };
$analista = ia_analista();
$uno = null;
$righe = [];
if ($id = (int)get_testo('id')) {
    $uno = ia_db_riga('SELECT * FROM lavori WHERE id = :i', [':i' => $id]);
    if (!$uno || !$vede($uno)) { http_response_code(404); $uno = null; $id = -1; }
} else {
    $r = ia_db_fai('SELECT id, tipo, oggetto, titolo, stato, chiesto, finito, modello, secondi, utente FROM lavori' . ($admin ? '' : " WHERE utente = :u OR stato = 'approvata'") . ' ORDER BY id DESC LIMIT 200', $admin ? [] : [':u' => (int)$io['id']]);
    while ($x = $r->fetchArray(SQLITE3_ASSOC)) $righe[] = $x;
}
$aspetta = $uno && in_array($uno['stato'], ['attesa', 'corso'], true);
?>
<!DOCTYPE html>
<html lang="<?= milair_en() ? 'en' : 'it' ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($aspetta): ?><meta http-equiv="refresh" content="15"><?php endif; ?>
    <title><?= t('Analisi') ?> – MILAIR ITA</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .muto { color: var(--tenue); font-size: 13px; max-width: 900px; }
        .scorri { overflow-x: auto; }
        .bozza { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.6; max-width: 900px; background: var(--pannello); border: 1px solid var(--bordo); border-radius: 6px; padding: 14px 16px; }
        .ia-titolo { color: var(--titolo); font-size: 1.1em; }
        .analisi-modulo { max-width: 900px; margin: 14px 0; }
        .analisi-modulo textarea { width: 100%; box-sizing: border-box; font: 13px/1.5 var(--mono); }
        .analisi-modulo div { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        pre.dati { white-space: pre-wrap; overflow-wrap: anywhere; max-width: 900px; font: 12px/1.45 var(--mono); }
    </style>
</head>
<body>
    <?php render_nav('analisi.php'); ?>
    <h2>🧠 <?= t('Analisi') ?></h2>
    <p class="muto"><?= match ($analista['stato']) {
        'pronto' => t('L\'analista di casa è acceso e pronto.'), 'lavora' => t('L\'analista di casa sta lavorando.'),
        'occupato' => t('L\'analista di casa è acceso, ma la scheda grafica è impegnata: le analisi aspettano.'),
        default => t('L\'analista di casa è spento: le analisi restano in coda finché non si riaccende.') } ?><?= $analista['modello'] ? ' ' . t('Modello:') . ' ' . $e($analista['modello']) . '.' : '' ?></p>
<?php if ($id && !$uno): ?>
    <p><?= t('Analisi non trovata.') ?></p>
<?php elseif ($uno): ?>
    <p><a href="analisi.php"><?= t('← Tutte le analisi') ?></a></p>
    <h3><a href="<?= $e($pagina($uno)) ?>"><?= $e($uno['titolo']) ?></a></h3>
    <p class="muto"><?= $e($nomiStato[$uno['stato']]) ?> · <?= t('chiesta il') ?> <?= ia_ora((int)$uno['chiesto']) ?><?= $uno['modello'] ? ' · ' . $e($uno['modello']) . ' · ' . (int)$uno['secondi'] . ' s' : '' ?><?= $uno['approvata_da'] ? ' · ' . t('approvata da') . ' ' . $e($uno['approvata_da']) : '' ?></p>
    <?php if ($uno['errore']): ?><p class="ia-avviso"><?= $e($uno['errore']) ?></p><?php endif; ?>
    <?php if ($uno['risposta']): $seg = ia_controlla($uno['risposta'], $uno['dati']); $err = count(array_filter($seg, fn($s) => $s[2] === 'errore')); ?>
    <p class="ia-avviso"><?= $seg ? t('Controllo automatico: %d valori che nei dati non ci sono, %d punti dubbi. Sono evidenziati nel testo; passaci sopra per il motivo.', $err, count($seg) - $err) : t('Controllo automatico: codici, orari e numeri citati si trovano tutti nei dati.') ?> <?= t('Il controllo non vede se un valore giusto è usato nel posto sbagliato: la rilettura resta tua.') ?></p>
    <div class="bozza"><?= ia_evidenzia($uno['risposta'], $seg) ?></div>
    <?php if ($seg): ?><details class="muto"><summary><?= t('Elenco delle segnalazioni') ?></summary><ul><?php foreach ($seg as [$i, $n, $g, $m]): ?><li><mark class="ia-<?= $g ?>"><?= $e(substr($uno['risposta'], $i, $n)) ?></mark> <?= $e($m) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
    <?php endif; ?>
    <?php if ($admin || (int)$uno['utente'] === (int)$io['id']): ?>
    <form method="post" action="analisi.php" class="analisi-modulo">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$uno['id'] ?>">
        <?php if ($uno['risposta'] && ($uno['stato'] === 'bozza' || $admin)): ?>
        <label class="muto" for="risposta"><?= t('Correggi il testo:') ?></label>
        <textarea id="risposta" name="risposta" rows="14"><?= $e($uno['risposta']) ?></textarea>
        <?php endif; ?>
        <div>
            <?php if ($uno['stato'] === 'bozza'): ?>
            <button type="submit" class="btn" name="azione" value="salva"><?= t('Salva e ricontrolla') ?></button>
            <?php if ($admin): ?><button type="submit" class="btn" name="azione" value="approva"><?= t('Approva') ?></button><?php endif; ?>
            <?php endif; ?>
            <?php if ($admin && $uno['tipo'] === 'giorno' && $uno['risposta']): ?><button type="submit" class="btn" name="azione" value="diario"><?= t('Approva e usa nel Diario') ?></button><?php endif; ?>
            <?php if (in_array($uno['stato'], ['bozza', 'errore'], true)): ?><button type="submit" class="btn" name="azione" value="riprova"><?= t('Rifai') ?></button><?php endif; ?>
            <?php if ($uno['stato'] !== 'corso' && ($admin || $uno['stato'] !== 'approvata')): ?><button type="submit" class="btn" name="azione" value="elimina" onclick="return confirm(this.dataset.c)" data-c="<?= t('Eliminare questa analisi?') ?>"><?= t('Elimina') ?></button><?php endif; ?>
        </div>
    </form>
    <?php endif; ?>
    <?php if ($admin || (int)$uno['utente'] === (int)$io['id']): // i dati possono contenere note e liste di chi l'ha chiesta ?>
    <details><summary><?= t('I dati e la domanda dati al modello') ?></summary><pre class="dati"><?= $e($uno['dati']) ?></pre></details>
    <?php endif; ?>
<?php elseif (!$righe): ?>
    <p class="muto"><?= t('Nessuna analisi. Si chiedono da «Copia per IA», nella scheda di un contatto, nel Diario, negli schemi e nelle anomalie, con «Analizza in casa».') ?></p>
<?php else: ?>
    <div class="scorri"><table>
        <thead><tr><th><?= t('Chiesta') ?></th><th><?= t('Tipo') ?></th><th><?= t('Analisi') ?></th><th><?= t('Stato') ?></th><th><?= t('Modello') ?></th></tr></thead>
        <tbody><?php foreach ($righe as $l): ?>
            <tr><td><?= ia_ora((int)$l['chiesto']) ?></td><td><?= $e($nomiTipo[$l['tipo']] ?? $l['tipo']) ?></td><td><a href="analisi.php?id=<?= (int)$l['id'] ?>"><?= $e($l['titolo']) ?></a></td><td><?= $e($nomiStato[$l['stato']] ?? $l['stato']) ?></td><td><?= $l['modello'] ? $e($l['modello']) . ', ' . (int)$l['secondi'] . ' s' : '—' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
<?php endif; ?>
</body>
</html>
