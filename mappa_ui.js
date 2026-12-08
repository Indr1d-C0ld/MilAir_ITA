/* Barra dei controlli di map.php e heatmap.php.
 *
 * Una riga sempre visibile (periodi rapidi, conteggio, «Filtri») e un corpo che
 * si apre a richiesta. Su telefono, in orizzontale e nei riquadri stretti
 * dell'app Android il corpo parte chiuso, e cosi' la legenda: prima il pannello
 * aperto copriva mezza cartina, e nel doppio pannello dell'app quasi tutta.
 * Su schermo largo resta aperto come prima, e ricorda la scelta.
 */
(function () {
    'use strict';
    var dock = document.getElementById('dock');
    if (!dock) return;
    var apri = document.getElementById('dockApri');
    var stretto = window.matchMedia('(max-width: 760px), (max-height: 520px)');
    var CHIAVE = 'milair.dock';

    function ricordato() {
        try { return localStorage.getItem(CHIAVE); } catch (e) { return null; }
    }
    function imposta(chiuso, ricorda) {
        dock.classList.toggle('chiuso', chiuso);
        apri.setAttribute('aria-expanded', String(!chiuso));
        if (ricorda && !stretto.matches) {
            try { localStorage.setItem(CHIAVE, chiuso ? 'chiuso' : 'aperto'); } catch (e) { /* navigazione privata */ }
        }
    }
    imposta(stretto.matches ? true : ricordato() === 'chiuso', false);
    apri.addEventListener('click', function () { imposta(!dock.classList.contains('chiuso'), true); });
    // Ruotando il telefono o stringendo il riquadro, i filtri si richiudono
    var ascolta = function (e) { if (e.matches) imposta(true, false); };
    if (stretto.addEventListener) stretto.addEventListener('change', ascolta); else stretto.addListener(ascolta);

    // Il periodo rapido scelto resta evidenziato finche' non si tocca il cursore
    var rapidi = dock.querySelectorAll('.quick-buttons a');
    function evidenzia(scelto) {
        rapidi.forEach(function (a) { a.classList.toggle('attivo', a === scelto); });
    }
    rapidi.forEach(function (a) { a.addEventListener('click', function () { evidenzia(a); }); });
    ['timeSlider', 'timeUnit'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener(id === 'timeSlider' ? 'input' : 'change', function () { evidenzia(null); });
    });

    // Legenda: un tocco sul titolo la apre e la chiude
    var legenda = document.getElementById('mapLegend');
    if (legenda) {
        if (stretto.matches) legenda.classList.add('chiusa');
        legenda.addEventListener('click', function (e) {
            if (e.target.closest('h4')) legenda.classList.toggle('chiusa');
        });
    }
})();
