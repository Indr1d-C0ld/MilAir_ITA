<?php
/**
 * Escape per contesto (incluso da auth.php e dalle pagine pubbliche che non lo caricano,
 * come condividi.php e diario_condividi.php), da usare ovunque al posto di htmlspecialchars/json_encode a mano.
 *   h()           testo o attributo HTML; accetta null e byte UTF-8 non validi
 *   h_js()        un valore come argomento JS dentro un attributo on*="" (es. onclick="f(<?= h_js($x) ?>)"):
 *                 htmlspecialchars da solo non basta, perché il browser decodifica &#039; prima di eseguire
 *   json_script() JSON da scrivere dentro <script>: mai «</script>» o «<!--», mai «false» per un byte
 *                 non valido o un INF (prima una sola riga sporca lasciava «const x = ;» e la pagina vuota)
 */
function h(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function h_js(mixed $v): string {
    return h(json_encode((string)$v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE));
}

const JSON_SCRIPT = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

function json_script(mixed $v): string {
    $j = json_encode($v, JSON_SCRIPT);
    if ($j === false) {
        error_log('MilAir: json_script non riuscito: ' . json_last_error_msg());
        return 'null';
    }
    return $j;
}
