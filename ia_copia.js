// ia_copia.js - La finestra «Copia per IA» (ia_pulsante() in ia_lib.php).
// Il testo passa solo dagli appunti: negli indirizzi dei servizi non finisce niente.
(function () {
    'use strict';
    const C = window.IA_COPIA, $ = id => document.getElementById(id), f = $('iaFinestra');
    if (!C || !f) return;
    const tr = (s, ...v) => v.reduce((x, y) => x.replace('%s', y), C.frasi[s] || s);
    let giro = 0, attesa = 0;

    function scelte() {
        const p = new URLSearchParams(C.cosa);
        if ($('iaGiorni')) p.set('giorni', $('iaGiorni').value);
        p.set('domanda', $('iaDomanda').value);
        p.set('libera', $('iaLibera').value);
        p.set('extra', [...f.querySelectorAll('[name=iaExtra]:checked')].map(x => x.value).join(','));
        return p;
    }
    const pronto = si => {
        f.querySelectorAll('#iaCopia, #iaCasa').forEach(b => { b.disabled = !si; });
        f.querySelectorAll('.ia-servizio').forEach(a => a.setAttribute('aria-disabled', String(!si)));
    };
    async function carica() {
        const mio = ++giro;
        pronto(false);
        $('iaPeso').textContent = tr('Preparo il testo…');
        $('iaRiservato').hidden = !('sempre' in $('iaRiservato').dataset || f.querySelector('[data-riservato]:checked'));
        let r;
        try { r = await (await fetch('ia_testo.php', { method: 'POST', body: scelte() })).json(); } catch (e) { r = { ok: false }; }
        if (mio !== giro) return;                 // nel frattempo la scelta e' cambiata
        $('iaTesto').value = r.ok ? r.testo : '';
        $('iaTesto').scrollTop = 0;
        const n = x => x.toLocaleString(C.locale);
        $('iaPeso').textContent = r.ok ? tr('%s caratteri, circa %s token', n(r.caratteri), n(r.token)) : (r.errore || tr('Testo non disponibile'));
        pronto(!!r.ok);
    }
    // subito, dentro il clic: dopo un'attesa il browser rifiuta sia la copia sia la scheda nuova
    function copia() {
        const a = $('iaTesto');
        a.focus({ preventScroll: true });
        a.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { /* si prova sotto */ }
        if (navigator.clipboard) navigator.clipboard.writeText(a.value).catch(() => {});
        else if (!ok) { $('iaPeso').textContent = tr('Copia non riuscita: seleziona e copia a mano'); return; }
        $('iaPeso').textContent = tr('Copiato: ora incollalo nella chat');
    }

    $('iaApri').addEventListener('click', () => { f.showModal(); carica(); });
    $('iaChiudi').addEventListener('click', () => f.close());
    f.addEventListener('click', e => { if (e.target === f) f.close(); });
    f.addEventListener('change', e => { if (e.target.id !== 'iaLibera') carica(); });
    $('iaLibera').addEventListener('input', () => { pronto(false); clearTimeout(attesa); attesa = setTimeout(carica, 500); });
    $('iaCopia').addEventListener('click', copia);
    f.querySelectorAll('.ia-servizio').forEach(a => a.addEventListener('click', e => {
        if (a.getAttribute('aria-disabled') === 'true') { e.preventDefault(); return; }
        copia();
    }));
    if ($('iaCasa')) $('iaCasa').addEventListener('click', async () => {
        const p = scelte();
        p.set('azione', 'chiedi');
        p.set('ajax', '1');
        p.set('csrf_token', C.csrf);
        $('iaCasa').disabled = true;
        let r;
        try { r = await (await fetch('analisi.php', { method: 'POST', body: p })).json(); } catch (e) { r = { ok: false }; }
        const dove = $('iaPeso');
        dove.textContent = r.ok ? '' : (r.errore || r.error || tr('Richiesta non riuscita'));
        if (r.ok) {
            const l = document.createElement('a');
            l.href = 'analisi.php?id=' + encodeURIComponent(r.id);
            l.textContent = tr('In coda: apri le analisi');
            dove.append(l);
        }
        $('iaCasa').disabled = false;
    });
})();
