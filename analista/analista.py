#!/usr/bin/env python3
"""Analista locale di MilAir ITA: un computer con un modello Ollama lavora per il server.

Chiama il server via SSH, aspetta un lavoro (ia_coda.php prendi), lo da' al modello in ascolto
solo su questo computer, fa rileggere al modello gli errori trovati dal controllo automatico e
riconsegna una bozza. Non apre porte e non serve che il server sappia dove si trova.

Solo libreria standard. Configurazione in ~/.config/milair-analista.json (vedi esempio.json);
installazione con installa.sh; prova con: analista.py --una-volta
"""
import json
import os
import shlex
import signal
import subprocess
import sys
import time
import urllib.request

CONF = os.path.expanduser(os.environ.get("MILAIR_ANALISTA", "~/.config/milair-analista.json"))
BASE = {"ssh": "", "cartella": "/var/www/html/milair_ita", "ollama": "http://127.0.0.1:11434", "modello": "",
        "contesto": 24576, "risposta": 1600, "vram_libera_mb": 9500, "attesa_s": 600}
ISTRUZIONI = ("Sei un analista di dati ADS-B. Lavori solo sui dati che ricevi: li riferisci con precisione e non "
              "aggiungi nulla di tuo. Scrivi in modo asciutto. Restituisci solo il testo richiesto, in Markdown.")


def log(*x):
    print(*x, flush=True)


class Server:
    def __init__(self, conf):
        self.ssh, self.php = conf["ssh"], conf["cartella"].rstrip("/") + "/ia_coda.php"

    def __call__(self, *argomenti, dati=None, scadenza=60):
        remoto = " ".join(map(shlex.quote, ["php", self.php, *map(str, argomenti)]))
        # BatchMode: senza terminale una domanda di ssh resterebbe appesa per sempre
        cmd = ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=15", "-o", "ServerAliveInterval=30", "-o", "ServerAliveCountMax=3", self.ssh, remoto]
        r = subprocess.run(cmd, input=dati, capture_output=True, text=True, timeout=scadenza)
        if r.returncode:
            raise RuntimeError(f"ssh {argomenti[0]}: uscita {r.returncode} {r.stderr.strip()[-300:]}")
        return r.stdout.strip()


def chiedi(conf, messaggi):
    corpo = {"model": conf["modello"], "messages": messaggi, "stream": False, "think": False, "keep_alive": "2m",
             "options": {"num_ctx": conf["contesto"], "num_predict": conf["risposta"], "temperature": 0.2, "top_p": 0.9}}
    q = urllib.request.Request(conf["ollama"].rstrip("/") + "/api/chat", json.dumps(corpo).encode(), {"Content-Type": "application/json"})
    with urllib.request.urlopen(q, timeout=600) as r:
        d = json.load(r)
    testo = (d.get("message") or {}).get("content", "").strip()
    if testo.startswith("```") and testo.endswith("```"):       # tutto dentro un blocco di codice
        testo = testo.split("\n", 1)[-1].rsplit("```", 1)[0].strip()
    if d.get("done_reason") == "length":
        testo += "\n\n[interrotta: troppo lunga]"
    return testo


def correzione(segnalazioni):
    voci = "\n".join(f"- «{s['testo']}»: {s['motivo']}" for s in segnalazioni[:25])
    return ("Un controllo automatico ha confrontato il tuo testo con i dati. Questi punti non trovano riscontro:\n" + voci +
            "\n\nRiscrivi il testo intero: correggi ogni punto con il valore che sta nei dati, oppure togli la frase. "
            "Non aggiungere altro e non commentare le correzioni.")


def analizza(conf, dati, controlla):
    """La risposta migliore fra la prima e, se il controllo trova qualcosa, la correzione."""
    messaggi = [{"role": "system", "content": ISTRUZIONI}, {"role": "user", "content": dati}]
    testo = chiedi(conf, messaggi)
    if not testo:
        return ""
    peso = lambda ss: sum(3 if s["grado"] == "errore" else 1 for s in ss)
    trovate = controlla(testo)
    log(f"   controllo: {len(trovate)} segnalazioni")
    if trovate:
        nuovo = chiedi(conf, messaggi + [{"role": "assistant", "content": testo}, {"role": "user", "content": correzione(trovate)}])
        dopo = controlla(nuovo) if nuovo else trovate
        log(f"   dopo la correzione: {len(dopo)}")
        # una «correzione» che dimezza il testo o non migliora niente si butta
        if nuovo and peso(dopo) < peso(trovate) and len(nuovo) > len(testo) * 0.5:
            testo = nuovo
    return testo


def spazio_in_vram(conf):
    """La scheda e' libera? Se il modello e' gia' caricato, o non c'e' nvidia-smi, si' ."""
    try:
        with urllib.request.urlopen(conf["ollama"].rstrip("/") + "/api/ps", timeout=10) as r:
            if any(m.get("name") == conf["modello"] for m in json.load(r).get("models", [])):
                return True
        r = subprocess.run(["nvidia-smi", "--query-gpu=memory.free", "--format=csv,noheader,nounits"], capture_output=True, text=True, timeout=15)
        return r.returncode != 0 or max(int(x) for x in r.stdout.split()) >= conf["vram_libera_mb"]
    except FileNotFoundError:
        return True


def giro(conf, server, attesa):
    """Un lavoro, se c'e'. True se ha lavorato."""
    if not spazio_in_vram(conf):
        server("occupato")
        time.sleep(60 if attesa else 0)
        return False
    preso = server("prendi", "--attendi", attesa, "--modello", conf["modello"], scadenza=attesa + 90)
    if not preso:
        return False
    lavoro = json.loads(preso)
    log(f"lavoro {lavoro['id']}: {lavoro['titolo']}")
    inizio = time.monotonic()
    try:
        testo = analizza(conf, lavoro["dati"], lambda t: json.loads(server("controlla", lavoro["id"], dati=t)))
        esito = {"risposta": testo, "modello": conf["modello"], "secondi": round(time.monotonic() - inizio)} if testo else {"errore": "il modello non ha scritto niente"}
    except Exception as e:                                      # comunque vada il lavoro si riconsegna
        esito = {"errore": f"{type(e).__name__}: {e}"[:300]}
    server("consegna", lavoro["id"], dati=json.dumps(esito, ensure_ascii=False))
    log("   " + (esito.get("errore") or f"consegnato in {esito['secondi']} s"))
    return True


def main():
    with open(CONF, encoding="utf-8") as f:
        conf = BASE | json.load(f)
    if not conf["ssh"] or not conf["modello"]:
        sys.exit(f"{CONF}: mancano «ssh» o «modello»")
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    server = Server(conf)
    if "--una-volta" in sys.argv:
        return giro(conf, server, 0) or log("nessun lavoro")
    pausa = 15
    while True:
        try:
            giro(conf, server, conf["attesa_s"])
            pausa = 15
        except Exception as e:                                  # rete assente, server spento, Ollama fermo
            log(f"!! {type(e).__name__}: {str(e)[:300]}; riprovo fra {pausa} s")
            time.sleep(pausa)
            pausa = min(pausa * 2, 600)


if __name__ == "__main__":
    main()
