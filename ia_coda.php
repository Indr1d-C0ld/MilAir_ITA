<?php
// ia_coda.php - Il lato server dell'analista locale, solo da riga di comando (via SSH):
//   prendi [--attendi S] [--modello M]   il prossimo lavoro in JSON, o niente; aspetta fino a S secondi
//   occupato                             l'analista c'e' ma la scheda grafica serve ad altro
//   controlla ID    < risposta           le segnalazioni su una risposta, in JSON, senza salvarla
//   consegna ID     < JSON               {"risposta", "modello", "secondi"} oppure {"errore"}
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0007);
require_once __DIR__ . '/ia_lib.php';
require_once __DIR__ . '/ia_coda_lib.php';

$opz = function (string $n, string $altrimenti = '') use ($argv): string {
    $i = array_search("--$n", $argv, true);
    return $i !== false ? (string)($argv[$i + 1] ?? $altrimenti) : $altrimenti;
};
$id = (int)($argv[2] ?? 0);
switch ($argv[1] ?? '') {
    case 'prendi':
        $fine = time() + min(900, (int)$opz('attendi', '0'));
        $modello = mb_substr($opz('modello'), 0, 80) ?: null;
        $segno = 0;
        do {
            // una riga al minuto basta a dire che e' vivo; fra una e l'altra solo letture
            if (time() - $segno >= 60) { ia_segna_vivo('pronto', $modello); $segno = time(); }
            // se chi aspettava se n'e' andato (ssh chiuso) ci si ferma prima di prendergli un lavoro
            if (@fwrite(STDOUT, ' ') === false) exit;
            if (ia_db()->querySingle("SELECT 1 FROM lavori WHERE stato = 'attesa' OR (stato = 'corso' AND preso < " . (time() - IA_SCADENZA_S) . ') LIMIT 1') && ($l = ia_prendi())) {
                ia_segna_vivo('lavora', $modello);
                echo json_encode($l, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
                exit;
            }
            if (time() >= $fine) break;
            sleep(3);
        } while (true);
        exit;
    case 'occupato':
        ia_segna_vivo('occupato', null);
        exit;
    case 'controlla':
        $r = ia_db_riga('SELECT dati FROM lavori WHERE id = :i', [':i' => $id]) ?? exit(1);
        $testo = (string)stream_get_contents(STDIN);
        echo json_encode(array_map(fn($s) => ['testo' => substr($testo, $s[0], $s[1]), 'grado' => $s[2], 'motivo' => $s[3]], ia_controlla($testo, $r['dati'])), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        exit;
    case 'consegna':
        $x = json_decode((string)stream_get_contents(STDIN), true);
        $ok = is_array($x) && ia_consegna($id, $x);
        ia_segna_vivo('pronto', is_array($x) ? ($x['modello'] ?? null) : null);
        exit($ok ? 0 : 1);
}
fwrite(STDERR, "uso: ia_coda.php prendi [--attendi S] [--modello M] | occupato | controlla ID | consegna ID\n");
exit(2);
