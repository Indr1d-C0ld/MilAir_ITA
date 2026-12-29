#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Monitor ADS-B — voli militari (endpoint /v2/mil) e, a scelta, voli «d'interesse».

Interroga adsb.fi ogni --interval secondi, tiene i contatti dentro il
perimetro di polygons.json e li registra DIRETTAMENTE in events.db: evento,
giorno distinto, riepilogo per hex (con la serie di giorni consecutivi) e
identita'. Poi, se ha registrato qualcosa, lancia update_rarity.php e
alert_scan.php: la rarita' e gli avvisi cambiano solo quando arrivano
contatti nuovi, quindi non servono piu' i cron orario e ogni 5 minuti.

Prima i contatti passavano da un CSV (mil.csv) che csv_to_db.py rileggeva per
intero ogni 5 minuti, riscrivendo ogni volta migliaia di righe gia' importate
(16.556 aerei aggiornati per importare un solo evento nuovo). Ora ogni
contatto si scrive una volta, quando arriva, in una sola transazione.

VOLI D'INTERESSE. Alcuni voli non sono militari per adsb.fi ma interessano lo
stesso per la funzione che svolgono (voli di Stato, di governo, dei servizi, di
polizia...). Si seguono solo se in rules.php esiste almeno una regola
d'interesse attiva (tabella interest_rules: campo, pattern, lista): allora, oltre
a /v2/mil, a ogni giro si interroga il traffico generale sopra l'Italia (tre
cerchi da 250 NM, il massimo che l'API concede) e si registrano i soli contatti
che corrispondono a una regola, con il nome della lista nella colonna
`interest`. Senza regole attive non parte nessuna richiesta in piu'.

WATCHLIST. Oltre alle regole, un elenco di singoli velivoli non militari diviso in
gruppi (tabelle watchlist e watchlist_gruppi, importate con importa_watchlist.php):
un gruppo acceso vale come una lista d'interesse. Tre gruppi non hanno elenco: i
velivoli che adsb.fi segnala come interessanti, quelli statunitensi di operatori
che hanno chiesto riservatezza (LADD, PIA), e quelli che girano per un'ora a
quota costante sullo stesso posto (classe Vigilanza).

PRUA E TRACCE FITTE. Di ogni contatto si registra anche la prua (colonna
`track`). In piu', finche' un contatto resta in vista se ne tiene la posizione a
ogni giro (una al minuto invece di una ogni mezz'ora), IN MEMORIA: lo stato sta
in due file JSON in MILAIR_RAM (tmpfs, nessuna scrittura su disco), che la
mappa legge per la posizione viva e la traccia del volo in corso. Su disco
(tracce.db, accanto a events.db) finisce UNA riga compressa per volo, quando il
volo e' finito, e tutte le righe pronte in una sola transazione al massimo una
volta l'ora (--tracce-scarico) o alla chiusura del servizio.

SCHEMI. Sulle tracce in memoria si riconoscono, a ogni giro: l'ORBITA (il volo
gira in tondo su un punto), il CIRCUITO (ippodromo piu' largo: rifornitori,
radar volanti, pattugliamenti) e l'ingresso in un'AREA sorvegliata (un profilo
geografico con «avvisa» attivo, da geofilter.php). Ogni schema si scrive una
volta per volo nella tabella `schemi` di events.db (una riga, solo quando
succede), e alert_scan.php decide se farne un avviso.
"""

import argparse
import datetime as dt
import json
import math
import os
import re
import signal
import sys
import zlib
import time
import fcntl
import sqlite3
import subprocess
from dataclasses import dataclass
from typing import Dict, List, Optional, Tuple, Iterable

import requests

API_MIL = "https://opendata.adsb.fi/api/v2/mil"
API_ZONA = "https://opendata.adsb.fi/api/v3/lat/{lat}/lon/{lon}/dist/{nm}"
# Tre cerchi da 250 NM (il raggio massimo dell'API) che coprono tutto il
# perimetro di polygons.json: nord, centro-sud, Tirreno con Sardegna e Sicilia
# occidentale fino a Lampedusa (il vertice piu' lontano dista 231 NM da un centro).
ZONE_ITALIA = "44.5,10.5,250;39.0,16.0,250;38.5,12.0,250"
CAMPI_INTERESSE = ("hex", "callsign", "reg", "model_t")

HTTP_TIMEOUT = 15
HTTP_RETRIES = 2
HTTP_BACKOFF = 2.0

@dataclass
class Aircraft:
    hex: str
    flight: str
    lat: Optional[float]
    lon: Optional[float]
    alt_baro: Optional[int]
    gs: Optional[float]
    ts: Optional[float]
    reg: Optional[str] = None
    squawk: Optional[str] = None
    ground: Optional[bool] = None
    model_desc: Optional[str] = None
    model_t: Optional[str] = None
    category: Optional[str] = None
    is_mil: bool = False
    interest: Optional[str] = None   # nome della lista d'interesse; None = militare
    track: Optional[float] = None    # prua (rotta al suolo, gradi)
    seen_pos: Optional[float] = None  # secondi dall'ultima posizione ricevuta

def safe_int(val):
    try:
        return int(val)
    except (TypeError, ValueError):
        return None

def safe_float(val):
    try:
        f = float(val)
    except (TypeError, ValueError):
        return None
    # json.loads accetta 1e999: un infinito arrivava al PHP e json_encode falliva
    # (la mappa usciva vuota)
    return f if math.isfinite(f) else None

def safe_bool(val) -> Optional[bool]:
    if isinstance(val, bool):
        return val
    s = str(val).strip().lower()
    if s in ("true", "1", "yes"):
        return True
    if s in ("false", "0", "no"):
        return False
    return None

def now_utc_str() -> str:
    return dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%d %H:%M:%S UTC")

def load_polygons_from_geojson(path: str):
    with open(path, "r", encoding="utf-8") as f:
        return poligoni_geojson(json.load(f))


def poligoni_geojson(data):
    """Poligoni [(lat, lon)] da un GeoJSON gia' letto: FeatureCollection, Feature,
    Polygon o MultiPolygon (come geojson_polygons() di table_lib.php)."""
    polys = []
    if isinstance(data, dict) and data.get("type") in ("Feature", "Polygon", "MultiPolygon"):
        data = {"type": "FeatureCollection",
                "features": [data if data["type"] == "Feature" else {"geometry": data}]}
    if isinstance(data, dict) and data.get("type") == "FeatureCollection":
        for feat in data.get("features", []):
            geom = feat.get("geometry") or {}
            gtype = geom.get("type")
            coords = geom.get("coordinates", [])
            if gtype == "Polygon":
                polys.append([[(float(pt[1]), float(pt[0])) for pt in ring] for ring in coords])
            elif gtype == "MultiPolygon":
                for polycoords in coords:
                    polys.append([[(float(pt[1]), float(pt[0])) for pt in ring] for ring in polycoords])
    elif isinstance(data, dict) and "polygons" in data:
        for poly in data["polygons"]:
            polys.append([[(float(pt[0]), float(pt[1])) for pt in ring] for ring in poly])
    return polys

def point_in_ring(point, ring):
    x, y = point[1], point[0]
    inside = False
    n = len(ring)
    for i in range(n):
        yi, xi = ring[i][0], ring[i][1]
        yj, xj = ring[(i + 1) % n][0], ring[(i + 1) % n][1]
        if ((yi > y) != (yj > y)) and (x < (xj - xi) * (y - yi) / (yj - yi + 1e-12) + xi):
            inside = not inside
    return inside

def point_in_polygon(point, polygon):
    if not polygon:
        return False
    if not point_in_ring(point, polygon[0]):
        return False
    for hole in polygon[1:]:
        if point_in_ring(point, hole):
            return False
    return True

def in_any_polygon(lat, lon, polygons):
    if lat is None or lon is None:
        return False
    pt = (lat, lon)
    return any(point_in_polygon(pt, poly) for poly in polygons)

# Stato della raccolta, per chi la sorveglia da fuori (raccolta.json in RAM). Per ogni
# fonte: "ok" = ultima risposta con dentro dei velivoli, "falliti" = risposte mancate o
# vuote di fila. Una risposta vuota non e' un successo: l'elenco militare e' mondiale e
# non e' mai vuoto, e senza questa distinzione un guasto sembra un cielo tranquillo.
RACCOLTA: dict = {"avvio": 0, "fonti": {}, "db_errore": None}


def segna_fonte(cosa: str, contatti: Optional[List[dict]], dove: str = "fonti") -> None:
    f = RACCOLTA.setdefault(dove, {}).setdefault(cosa, {"ok": None, "falliti": 0, "n": 0})
    f["n"] = len(contatti or [])
    if contatti:
        f["ok"], f["falliti"] = int(time.time()), 0
    else:
        f["falliti"] += 1


def salva_raccolta(ram: Optional[str]) -> None:
    """A fine giro: se il ciclo si blocca, "agg" invecchia e si vede."""
    if not ram:
        return
    percorso = os.path.join(ram, "raccolta.json")
    try:
        with open(percorso + ".tmp", "w", encoding="utf-8") as f:
            json.dump({"agg": int(time.time()), **RACCOLTA}, f, separators=(",", ":"))
        os.replace(percorso + ".tmp", percorso)
    except OSError as e:
        print(f"[WARN] stato della raccolta non scritto: {e}", file=sys.stderr, flush=True)


def segna_zone() -> None:
    """Lo stato del traffico generale e' quello del cerchio messo peggio: con un indicatore solo,
    un cerchio muto non si vedeva finche' gli altri rispondevano."""
    zone = RACCOLTA.get("zone", {}).values()
    if zone:
        peggio = max(zone, key=lambda z: z["falliti"])
        RACCOLTA["fonti"]["zona"] = {"ok": peggio["ok"], "falliti": peggio["falliti"], "n": sum(z["n"] for z in zone)}


def fetch_adsb(url: str, cosa: str, zona: Optional[str] = None) -> Optional[List[dict]]:
    """Una richiesta ad adsb.fi, con l'esito segnato nello stato della raccolta."""
    contatti = _fetch_adsb(url, cosa)
    if zona:
        segna_fonte(zona, contatti, "zone")
        segna_zone()
    else:
        segna_fonte(cosa, contatti)
    return contatti


def _fetch_adsb(url: str, cosa: str) -> Optional[List[dict]]:
    """La richiesta (una al secondo al massimo, con ritentativi).
    Ritorna la lista dei contatti, o None se la richiesta e' fallita."""
    api_rate_guard()
    last_exc = None
    for attempt in range(HTTP_RETRIES + 1):
        try:
            r = requests.get(url, timeout=HTTP_TIMEOUT)
            r.raise_for_status()
            raw = r.json() or {}
            if isinstance(raw, dict) and "ac" in raw:
                data = raw["ac"]
            elif isinstance(raw, dict) and "aircraft" in raw:
                data = raw["aircraft"]
            elif isinstance(raw, list):
                data = raw
            else:
                return []
            return [ac for ac in (data or []) if isinstance(ac, dict)]
        except Exception as e:
            last_exc = e
            if attempt < HTTP_RETRIES:
                time.sleep(HTTP_BACKOFF * (attempt + 1))
    print(f"[WARN] Fetch {cosa} fallito {url} — {last_exc}", file=sys.stderr, flush=True)
    return None


def fetch_military() -> List[dict]:
    return fetch_adsb(API_MIL, "militare") or []


def leggi_zone(testo: str) -> List[Tuple[float, float, int]]:
    """"lat,lon,nm;lat,lon,nm" -> [(lat, lon, nm)]; il raggio non supera 250 NM."""
    zone = []
    for pezzo in testo.split(";"):
        parti = [p.strip() for p in pezzo.split(",")]
        if len(parti) != 3:
            continue
        try:
            zone.append((float(parti[0]), float(parti[1]), max(1, min(250, int(float(parti[2]))))))
        except ValueError:
            continue
    return zone


def fetch_zone(zone: List[Tuple[float, float, int]]) -> List[dict]:
    """Il traffico generale nelle zone, senza doppioni (i cerchi si sovrappongono)."""
    visti: Dict[str, dict] = {}
    for lat, lon, nm in zone:
        for ac in fetch_adsb(API_ZONA.format(lat=lat, lon=lon, nm=nm), "zona", f"{lat:g},{lon:g},{nm}") or []:
            hx = str(ac.get("hex") or "").lower()   # un hex numerico dall'API fermava il ciclo
            if hx and hx not in visti:
                visti[hx] = ac
    return list(visti.values())


# --- Regole d'interesse: lo stesso confronto di patternMatch() in geo_lib.php ---

def range_match(value: str, low: str, high: str) -> bool:
    if not value:
        return False                        # come in PHP: un campo vuoto non sta in nessun intervallo
    low, high = low.strip().rstrip("*").upper(), high.strip().rstrip("*").upper()
    if not low or not high:
        return False
    v_low = value[:len(low)] if len(value) >= len(low) else value.ljust(len(low), "0")
    v_high = value[:len(high)] if len(value) >= len(high) else value.ljust(len(high), "0")
    return v_low >= low and v_high <= high


def pattern_match(value: str, pattern: str) -> bool:
    """Prefisso, jolly '*' o intervallo "BASSO - ALTO" (spazi attorno al trattino)."""
    value = (value or "").strip().upper()
    pattern = (pattern or "").strip()
    m = re.match(r"^(\S+)\s+-\s+(\S+)$", pattern)
    if m:
        return range_match(value, m.group(1), m.group(2))
    pattern = pattern.upper()
    if "*" not in pattern:
        return value.startswith(pattern)
    return re.fullmatch(".*".join(re.escape(p) for p in pattern.split("*")), value) is not None


def regole_interesse(conn: sqlite3.Connection) -> List[Tuple[str, str, str]]:
    """Le regole attive (campo, pattern, lista), nell'ordine in cui valgono.
    Rilette a ogni giro: una regola aggiunta in rules.php vale dal minuto dopo."""
    try:
        return [(f, p, l) for f, p, l in conn.execute(
            "SELECT field, pattern, label FROM interest_rules WHERE enabled = 1 ORDER BY id")
            if f in CAMPI_INTERESSE and (p or "").strip()]
    except sqlite3.Error:
        return []


def lista_interesse(ac: "Aircraft", regole: List[Tuple[str, str, str]]) -> Optional[str]:
    valori = {"hex": ac.hex, "callsign": ac.flight, "reg": ac.reg or "", "model_t": ac.model_t or ""}
    for campo, pattern, lista in regole:
        if valori[campo] and pattern_match(valori[campo], pattern):
            return lista
    return None


# Indirizzi ICAO segnaposto, condivisi: transponder lasciati sull'indirizzo predefinito.
# Non sono rumore: 000001 lo usano elicotteri e velivoli militari italiani in
# esercitazione e a bassa quota (49 nominativi da agosto: IEI, IAM090x, ALA, ERMES,
# TIGER, RIVA...). Si registrano come gli altri, ma il velivolo e' il nominativo:
# silenzio e tracce vanno per (hex, nominativo). Come HEX_CONDIVISI in percorsi.php.
HEX_CONDIVISI = {"000000", "000001", "ffffff"}
HEX_RE = re.compile(r"^[0-9a-f]{6}$")


# Squawk d'emergenza: si registra subito, anche dentro il silenzio di 30 minuti per
# velivolo. Prima un 7700 dichiarato dopo la registrazione restava invisibile fino a
# mezz'ora (o per sempre, se rientrava prima). Chiave del velivolo -> ultimo squawk registrato.
SQUAWK_EMERGENZA = {"7500", "7600", "7700"}
ULTIMO_SQUAWK: Dict[str, str] = {}


def chiave_velivolo(hx: str, callsign: Optional[str]) -> str:
    """L'hex; per un indirizzo condiviso, hex/nominativo (due velivoli diversi)."""
    return f"{hx}/{(callsign or '').strip()}" if hx in HEX_CONDIVISI else hx


class NonIcao(ValueError):
    """Non e' un indirizzo ICAO (TIS-B, ADS-R): nel traffico generale capita di continuo, si salta e basta."""


def testo(v) -> Optional[str]:
    """Un campo di testo della fonte: un numero diventa testo, ogni altra cosa vale come assente.
    Con un «category» numerico il resto del programma, che ne guarda la prima lettera, si fermava."""
    if isinstance(v, bool) or not isinstance(v, (str, int, float)):
        return None
    return str(v).strip() or None


MALFORMATI: set = set()


def malformato(ac: dict, e: Exception) -> None:
    """Un contatto che non si riesce a trattare si salta e si dice, una volta per indirizzo."""
    hx = str(ac.get("hex"))[:12]
    if hx not in MALFORMATI and len(MALFORMATI) < 1000:
        MALFORMATI.add(hx)
        print(f"[WARN] contatto {hx!r} saltato: {type(e).__name__}: {e}", file=sys.stderr, flush=True)


def da_adsb(ac: dict, is_mil: bool) -> "Aircraft":
    """Un contatto come lo da' adsb.fi (formato readsb) -> Aircraft.

    Solleva NonIcao per un indirizzo che non e' ICAO (TIS-B/ADS-R con il
    prefisso «~», valori non esadecimali): i chiamanti saltano il contatto.
    """
    hx = str(ac.get("hex") or "").strip().lower()
    if not HEX_RE.match(hx):
        raise NonIcao(f"hex non ICAO: {hx!r}")
    # readsb/tar1090 non hanno un campo "ground": un aereo a terra ha
    # alt_baro == "ground".
    alt_raw = ac.get("alt_baro")
    if alt_raw == "ground":
        on_ground = True
    elif safe_int(alt_raw) is not None:
        on_ground = False
    else:
        on_ground = safe_bool(ac.get("ground"))
    return Aircraft(
        hx,
        testo(ac.get("flight")) or "",
        safe_float(ac.get("lat")),
        safe_float(ac.get("lon")),
        safe_int(ac.get("alt_baro")),
        safe_float(ac.get("gs")),
        safe_float(ac.get("seen_pos_timestamp") or ac.get("seen_timestamp")),
        testo(ac.get("r")) or testo(ac.get("reg")),
        testo(ac.get("squawk")) if ac.get("squawk") else None,
        on_ground,
        testo(ac.get("desc")),
        testo(ac.get("t")),
        testo(ac.get("category")),
        is_mil,
        None,
        # in volo la rotta al suolo; a terra spesso c'e' solo la prua vera
        safe_float(ac.get("track") if ac.get("track") is not None else ac.get("true_heading", ac.get("mag_heading"))),
        safe_float(ac.get("seen_pos")),
    )


def api_rate_guard():
    lockfile = "/tmp/adsbfi_api.lock"
    with open(lockfile, "a+") as f:
        fcntl.flock(f, fcntl.LOCK_EX)
        f.seek(0)
        try:
            last = float(f.read().strip())
        except Exception:
            last = 0.0
        now = time.time()
        delta = now - last
        if delta < 1.05:
            time.sleep(1.05 - delta)
        f.seek(0)
        f.truncate()
        f.write(str(time.time()))
        f.flush()
        fcntl.flock(f, fcntl.LOCK_UN)

def percorso_dati(nome: str) -> str:
    """Dove sta un database: MILAIR_DATI, /var/lib/milair, o la cartella dello
    script (le stesse regole di percorsi.php)."""
    base = os.environ.get("MILAIR_DATI") or ("/var/lib/milair" if os.path.isdir("/var/lib/milair")
                                              else os.path.dirname(os.path.abspath(__file__)))
    return os.path.join(base, nome)


SCHEMA = """
    CREATE TABLE IF NOT EXISTS events (
        first_seen_utc TEXT, hex TEXT, callsign TEXT, reg TEXT, model_t TEXT,
        lat REAL, lon REAL, alt_ft INTEGER, gs_kt REAL, squawk TEXT, ground TEXT,
        category TEXT,
        PRIMARY KEY (first_seen_utc, hex)
    );
    CREATE TABLE IF NOT EXISTS aircraft (
        hex TEXT PRIMARY KEY,
        first_seen_utc TEXT NOT NULL,
        last_seen_utc TEXT NOT NULL,
        seen_count INTEGER DEFAULT 0,
        max_consecutive_days INTEGER DEFAULT 0,
        callsign TEXT, reg TEXT, model_t TEXT,
        lat REAL, lon REAL, alt_ft INTEGER, gs_kt REAL, squawk TEXT, ground TEXT,
        category TEXT
    );
    CREATE TABLE IF NOT EXISTS daily_hex (
        hex TEXT, date TEXT, PRIMARY KEY (hex, date)
    );
    CREATE TABLE IF NOT EXISTS aircraft_identity (
        hex TEXT, callsign TEXT, reg TEXT, model_t TEXT,
        first_seen_utc TEXT, last_seen_utc TEXT,
        PRIMARY KEY (hex, callsign, reg)
    );
    CREATE TABLE IF NOT EXISTS notes (
        hex TEXT PRIMARY KEY, note TEXT
    );
    -- La chiave primaria di events e' (first_seen_utc, hex): copre le query
    -- per intervallo di date, ma NON quelle per solo hex (track.php,
    -- heatmap.php?hex=..., il Diario).
    CREATE INDEX IF NOT EXISTS idx_events_hex ON events(hex);
    -- Voli d'interesse (non militari seguiti per scelta): le regole si gestiscono
    -- in rules.php; `label` e' il nome della lista, che finisce in events.interest
    -- e aircraft.interest.
    CREATE TABLE IF NOT EXISTS interest_rules (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        field TEXT NOT NULL, pattern TEXT NOT NULL, label TEXT NOT NULL,
        description TEXT,
        enabled INTEGER NOT NULL DEFAULT 1,
        notify INTEGER NOT NULL DEFAULT 1
    );
    -- Schemi riconosciuti sulle tracce: una riga per schema e per volo.
    -- tipo: 'orbita', 'circuito', 'area' (zona = nome del profilo geografico).
    -- Watchlist dei velivoli non militari e i suoi gruppi: si riempie con
    -- importa_watchlist.php (stesso schema in watchlist_lib.php)
    CREATE TABLE IF NOT EXISTS watchlist (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        hex TEXT, reg TEXT, gruppo TEXT NOT NULL,
        operatore TEXT, tipo TEXT, tipo_icao TEXT,
        opaco INTEGER NOT NULL DEFAULT 0,
        affidabilita TEXT, note TEXT, link TEXT,
        origine TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS idx_watchlist_hex ON watchlist(hex);
    CREATE INDEX IF NOT EXISTS idx_watchlist_reg ON watchlist(reg);
    CREATE TABLE IF NOT EXISTS watchlist_gruppi (
        gruppo TEXT PRIMARY KEY, label TEXT NOT NULL, natura TEXT NOT NULL,
        colore TEXT NOT NULL, ordine INTEGER NOT NULL DEFAULT 0,
        enabled INTEGER NOT NULL DEFAULT 0, notify INTEGER NOT NULL DEFAULT 0,
        fascia INTEGER NOT NULL DEFAULT 2
    );
    CREATE TABLE IF NOT EXISTS schemi (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        rilevato_utc TEXT NOT NULL, hex TEXT NOT NULL, tipo TEXT NOT NULL,
        lat REAL, lon REAL, raggio_nm REAL, minuti INTEGER, quota_ft INTEGER,
        zona TEXT, callsign TEXT, interest TEXT, nota TEXT
    );
    CREATE INDEX IF NOT EXISTS idx_schemi_hex ON schemi(hex);
"""


def apri_db(path: str) -> sqlite3.Connection:
    # timeout=30: update_rarity.php e le pagine web possono tenere il lock per
    # qualche istante. Journal classico (non WAL): il database lo scrivono sia
    # questo processo sia Apache, e i file -wal/-shm resterebbero con il
    # proprietario sbagliato.
    conn = sqlite3.connect(path, timeout=30)
    conn.execute("PRAGMA journal_mode=DELETE")
    conn.execute("PRAGMA synchronous=NORMAL")
    conn.executescript(SCHEMA)
    for table in ("events", "aircraft"):
        cols = [r[1] for r in conn.execute(f"PRAGMA table_info({table})")]
        if "category" not in cols:
            conn.execute(f"ALTER TABLE {table} ADD COLUMN category TEXT")
        if "interest" not in cols:
            conn.execute(f"ALTER TABLE {table} ADD COLUMN interest TEXT")
        if "track" not in cols:
            conn.execute(f"ALTER TABLE {table} ADD COLUMN track REAL")
    # schemi: la nota dei casi probabilmente ordinari (attese, voli scuola)
    if "nota" not in [r[1] for r in conn.execute("PRAGMA table_info(schemi)")]:
        conn.execute("ALTER TABLE schemi ADD COLUMN nota TEXT")
    # profili geografici (li crea geofilter.php): la colonna che li rende aree sorvegliate
    if conn.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='geo_profiles'").fetchone():
        if "alert" not in [r[1] for r in conn.execute("PRAGMA table_info(geo_profiles)")]:
            conn.execute("ALTER TABLE geo_profiles ADD COLUMN alert INTEGER NOT NULL DEFAULT 0")
    conn.commit()
    return conn


def aree_sorvegliate(conn: sqlite3.Connection) -> List[Tuple[int, str, list]]:
    """I profili geografici con «avvisa» attivo: (id, nome, poligoni). Riletti a
    ogni giro, come le regole d'interesse."""
    aree = []
    try:
        for pid, nome, geojson in conn.execute("SELECT id, name, geojson FROM geo_profiles WHERE alert = 1"):
            try:
                poligoni = poligoni_geojson(json.loads(geojson))
            except Exception as e:          # un profilo malformato non ferma la raccolta
                print(f"[WARN] profilo geografico {pid} ignorato: {e}", file=sys.stderr, flush=True)
                continue
            if poligoni:
                aree.append((pid, nome, poligoni))
    except sqlite3.Error:
        pass
    return aree


def registra_schemi(conn: sqlite3.Connection, schemi: List[dict]) -> None:
    with conn:
        conn.executemany("""INSERT INTO schemi (rilevato_utc, hex, tipo, lat, lon, raggio_nm, minuti, quota_ft, zona, callsign, interest, nota)
                            VALUES (:quando, :hex, :tipo, :lat, :lon, :raggio, :minuti, :quota, :zona, :callsign, :interest, :nota)""",
                         [{"nota": None, **s} for s in schemi])


def serie_massima(date: List[str]) -> int:
    """La serie piu' lunga di giorni consecutivi, da date ISO in ordine."""
    if not date:
        return 0
    massima = attuale = 1
    for prima, dopo in zip(date, date[1:]):
        if (dt.date.fromisoformat(dopo) - dt.date.fromisoformat(prima)).days == 1:
            attuale += 1
            massima = max(massima, attuale)
        else:
            attuale = 1
    return massima


def registra(conn: sqlite3.Connection, righe: List[dict]) -> int:
    """Scrive i contatti nuovi, in una transazione. Le stesse regole del vecchio
    csv_to_db.py, applicate una volta sola per riga. Ritorna gli eventi nuovi."""
    nuovi = 0
    cur = conn.cursor()
    for r in righe:
        ts, hx = r["first_seen_utc"], r["hex"]
        valori = (r["callsign"] or None, r["reg"] or None, r["model_t"] or None, r["lat"], r["lon"],
                  r["alt_ft"], r["gs_kt"], r["squawk"] or None, r["ground"], r["category"] or None)
        callsign, reg, model, lat, lon, alt, gs, squawk, ground, category = valori
        interesse = r.get("interest") or None
        prua = r.get("track")

        # 1. evento storico
        cur.execute("""INSERT OR IGNORE INTO events (first_seen_utc, hex, callsign, reg, model_t, lat, lon,
                           alt_ft, gs_kt, squawk, ground, category, interest, track)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)""", (ts, hx) + valori + (interesse, prua))
        if cur.rowcount == 0:
            continue                      # gia' registrato: niente da fare
        nuovi += 1

        # 2. giorno distinto
        cur.execute("INSERT OR IGNORE INTO daily_hex VALUES (?,?)", (hx, ts[:10]))
        giorno_nuovo = cur.rowcount > 0

        # 3. riepilogo per hex
        if cur.execute("SELECT 1 FROM aircraft WHERE hex = ?", (hx,)).fetchone():
            # nominativo, marche e modello: l'ultimo noto (un giro senza nominativo non lo
            # cancella: 67 velivoli l'avevano perso); il resto e' l'istantanea di adesso
            cur.execute("""UPDATE aircraft SET last_seen_utc=?, seen_count=seen_count+?,
                               callsign=COALESCE(?, callsign), reg=COALESCE(?, reg), model_t=COALESCE(?, model_t),
                               lat=?, lon=?, alt_ft=?, gs_kt=?, squawk=?, ground=?,
                               category=COALESCE(?, category), interest=?, track=?
                           WHERE hex=?""" if hx not in HEX_CONDIVISI else
                        # indirizzo condiviso: niente dati del velivolo di prima, sarebbe un altro
                        """UPDATE aircraft SET last_seen_utc=?, seen_count=seen_count+?, callsign=?, reg=?, model_t=?,
                               lat=?, lon=?, alt_ft=?, gs_kt=?, squawk=?, ground=?, category=?, interest=?, track=? WHERE hex=?""", (ts, 1 if giorno_nuovo else 0) + valori + (interesse, prua, hx))
        else:
            cur.execute("""INSERT INTO aircraft (hex, first_seen_utc, last_seen_utc, seen_count, max_consecutive_days,
                               callsign, reg, model_t, lat, lon, alt_ft, gs_kt, squawk, ground, category, interest, track)
                           VALUES (?,?,?,1,0,?,?,?,?,?,?,?,?,?,?,?,?)""", (hx, ts, ts) + valori + (interesse, prua))
        if giorno_nuovo:
            date = [d for (d,) in cur.execute("SELECT date FROM daily_hex WHERE hex = ? ORDER BY date", (hx,))]
            cur.execute("UPDATE aircraft SET max_consecutive_days=? WHERE hex=?", (serie_massima(date), hx))

        # 4. identita' (hex + callsign + reg)
        if cur.execute("SELECT 1 FROM aircraft_identity WHERE hex = ? AND callsign IS ? AND reg IS ?",
                       (hx, callsign, reg)).fetchone():
            cur.execute("""UPDATE aircraft_identity SET last_seen_utc = ?, model_t = ?
                           WHERE hex = ? AND callsign IS ? AND reg IS ?""", (ts, model, hx, callsign, reg))
        else:
            cur.execute("""INSERT INTO aircraft_identity (hex, callsign, reg, model_t, first_seen_utc, last_seen_utc)
                           VALUES (?, ?, ?, ?, ?, ?)""", (hx, callsign, reg, model, ts, ts))
    conn.commit()
    return nuovi


def ultimi_visti(conn: sqlite3.Connection, secondi: int) -> Dict[str, float]:
    """Gli hex registrati negli ultimi `secondi`, con l'istante: dopo un riavvio
    del servizio il periodo di silenzio per hex riparte da qui, invece che da
    zero (che registrava di nuovo tutti i contatti appena visti)."""
    limite = (dt.datetime.now(dt.timezone.utc) - dt.timedelta(seconds=secondi)).strftime("%Y-%m-%d %H:%M:%S UTC")
    visti = {}
    for hx, cs, ts in conn.execute("""SELECT hex, CASE WHEN hex IN ('000000','000001','ffffff') THEN callsign END,
                                             MAX(first_seen_utc) FROM events WHERE first_seen_utc >= ? GROUP BY 1, 2""", (limite,)):
        visti[chiave_velivolo(hx, cs)] = dt.datetime.strptime(ts, "%Y-%m-%d %H:%M:%S UTC").replace(tzinfo=dt.timezone.utc).timestamp()
    return visti


# --- Tracce fitte: in memoria finche' il volo dura, su disco una riga per volo ---

TRACCIA_PAUSA = 600        # secondi senza posizioni nuove: il volo e' finito
TRACCIA_MAX_PUNTI = 720    # oltre (12 ore a un punto al minuto) si apre un altro tratto
TRACCIA_PASSO_NM = 0.25    # sotto questo spostamento (e 300 ft) il punto non si aggiunge
TRACCIA_POS_VECCHIA = 90   # una posizione piu' vecchia di cosi' non e' "adesso"

# Orbita e circuito: negli ultimi SCHEMA_FINESTRA secondi il volo ha percorso molta
# strada restando in poco spazio. R = distanza massima dal centro delle posizioni,
# L = strada percorsa: un volo dritto ha L = 2R, un giro completo L ~ 6R.
SCHEMA_FINESTRA = 2700     # secondi guardati (un ippodromo largo si chiude in 30-40 minuti)
SCHEMA_DURATA_MIN = 900    # ... di cui almeno questi coperti da posizioni
SCHEMA_PUNTI_MIN = 10
SCHEMA_STRADA_MIN = 40.0   # NM percorse nella finestra
SCHEMA_GIRI = 5.0          # L >= SCHEMA_GIRI * R
SCHEMA_RAGGIO_MAX = 45.0   # NM: oltre non e' piu' "sullo stesso posto"
SCHEMA_RAGGIO_ORBITA = 10.0  # NM: entro, orbita; oltre, circuito
SCHEMA_VELOCITA_MIN = 60   # kt: sotto e' un elicottero in hovering o un rullaggio
SCHEMA_QUOTA_MIN_MIL = 3000  # ft: i circuiti d'addestramento attorno alle basi non contano
SCHEMA_SALTO_MAX = 900     # kt tra due posizioni di fila: oltre, la traccia mescola piu' velivoli


def percorso_ram() -> Optional[str]:
    """La cartella in RAM (MILAIR_RAM o /run/milair). Senza, niente file vivi:
    scriverli nella cartella del codice vorrebbe dire una scrittura su disco al minuto."""
    base = os.environ.get("MILAIR_RAM") or ("/run/milair" if os.path.isdir("/run/milair") else "")
    return base if base and os.path.isdir(base) else None


def distanza_nm(lat1, lon1, lat2, lon2) -> float:
    p1, p2 = math.radians(lat1), math.radians(lat2)
    h = math.sin((p2 - p1) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(lon2 - lon1) / 2) ** 2
    return 2 * 3440.065 * math.asin(math.sqrt(h))


# Voli riservati: marche statunitensi di un operatore che ha chiesto riservatezza
# (PIA o LADD), su un tipo usato anche per ricognizione e trasporto discreto. Da
# solo non prova nulla, molti sono normali jet privati: lista a parte, neutra.
DB_INTERESTING, DB_PIA, DB_LADD = 2, 4, 8
RISERVATI_TIPI = ("C130", "C30J", "L382", "DH8", "B350", "BE20", "CL60", "GLEX", "GL5T", "C146", "D328")


class Watchlist:
    """I velivoli non militari da seguire, per hex o per marche, e i gruppi attivi.
    Si rilegge solo quando un'altra connessione ha scritto nel database."""

    def __init__(self) -> None:
        self.versione: Optional[int] = None
        self.gruppi: Dict[str, str] = {}                # gruppo attivo -> nome della lista
        self.per_hex: Dict[str, List[str]] = {}
        self.per_reg: Dict[str, List[str]] = {}
        self.senza_hex: set = set()                     # marche di cui non si sa ancora l'hex

    def rileggi(self, conn: sqlite3.Connection) -> None:
        try:
            versione = conn.execute("PRAGMA data_version").fetchone()[0]
            if versione == self.versione:
                return
            gruppi = dict(conn.execute("SELECT gruppo, label FROM watchlist_gruppi WHERE enabled = 1"))
            per_hex: Dict[str, List[str]] = {}
            per_reg: Dict[str, List[str]] = {}
            senza_hex = set()
            # l'elenco curato a mano vale prima di quello esteso
            for hx, reg, gruppo in (conn.execute("SELECT hex, reg, gruppo FROM watchlist ORDER BY origine = 'curata' DESC, id") if gruppi else ()):
                if hx:
                    per_hex.setdefault(hx.lower(), []).append(gruppo)
                elif reg:
                    per_reg.setdefault(reg.upper(), []).append(gruppo)
                    senza_hex.add(reg.upper())
            self.versione, self.gruppi, self.per_hex, self.per_reg, self.senza_hex = versione, gruppi, per_hex, per_reg, senza_hex
        except sqlite3.Error as e:
            print(f"[WARN] watchlist non riletta: {e}", file=sys.stderr, flush=True)

    def lista(self, ac: "Aircraft", flags: int) -> Optional[str]:
        """La lista d'interesse di questo contatto, o None."""
        reg = (ac.reg or "").upper()
        # le voci per sole marche sono dell'elenco curato: valgono prima
        for gruppo in self.per_reg.get(reg, []) + self.per_hex.get(ac.hex, []):
            if gruppo in self.gruppi:
                return self.gruppi[gruppo]
        if "riservati_usa" in self.gruppi and flags & (DB_PIA | DB_LADD):
            usa = re.match(r"N\d", reg) if reg else ("a00000" <= ac.hex <= "afffff")
            if usa and (ac.model_t or "").upper().startswith(RISERVATI_TIPI):
                return self.gruppi["riservati_usa"]
        if flags & DB_INTERESTING:
            return self.gruppi.get("segnalati_adsbfi")
        return None

    def impara(self, conn: sqlite3.Connection, aerei: Iterable["Aircraft"]) -> None:
        """Alla prima osservazione di marche senza hex, l'hex si salva."""
        for ac in aerei:
            reg = (ac.reg or "").upper()
            if reg in self.senza_hex:
                try:
                    with conn:
                        conn.execute("UPDATE watchlist SET hex = ? WHERE reg = ? AND hex IS NULL", (ac.hex.upper(), reg))
                    self.senza_hex.discard(reg)
                    print(f"Watchlist: {reg} ha hex {ac.hex}", flush=True)
                except sqlite3.Error as e:
                    print(f"[WARN] hex di {reg} non salvato: {e}", file=sys.stderr, flush=True)


# Voli qualunque che girano a lungo: un'ora a quota costante sullo stesso posto.
# Soglie piu' severe di quelle dei militari: qui dentro c'e' tutto il traffico civile.
CERCHIO_DURATA = 3600      # secondi guardati, tutti coperti da posizioni
CERCHIO_PUNTI_MIN = 40
CERCHIO_RAGGIO_MAX = 40.0  # NM dal centro
CERCHIO_STRADA_MIN = 60.0  # NM percorse
CERCHIO_GIRI = 8.0         # strada >= CERCHIO_GIRI * raggio: piu' di un giro intero
CERCHIO_QUOTA_MIN = 1500   # ft
CERCHIO_BUCHI_MAX = 0.1    # quota mancante o velocita' sotto soglia: tollerati fino al 10% dei punti
# Casi probabilmente ordinari: si riconoscono e si registrano come gli altri (nessun dato
# si perde), ma con una nota, e il loro avviso non va nel canale pubblico (alert_scan.php)
CERCHIO_QUOTA_SCUOLA = 2000            # ft: sotto, probabile circuito di traffico o volo scuola
CERCHIO_CATEGORIE_LINEA = ("A3", "A4", "A5")   # aerei di linea e cargo: in cerchio, probabile attesa
CERCHIO_QUOTA_SCARTO = 400  # ft dalla mediana, per l'85% dei punti: via alianti, circuiti di scuola, lanci
CERCHIO_OBLIO = 1200       # secondi senza vederlo, e si dimentica


class Vigilanza:
    """Le ultime posizioni del traffico generale, in RAM: riconosce orbite, circuiti
    e voli «a pettine» (rilievi) di velivoli che non sono in nessuna lista."""

    def __init__(self) -> None:
        self.punti: Dict[str, List[list]] = {}
        self.segnalati: Dict[str, dict] = {}            # hex -> schema riconosciuto

    @staticmethod
    def pettine(punti: List[list]) -> bool:
        """Almeno quattro tratti dritti, paralleli e alternati, che avanzano di lato.

        L'asse e' quello dominante dei tratti (prima: la prua del primo tratto, cioe'
        spesso il transito d'arrivo), e qualche tratto fuori asse (le virate di
        raccordo, un trasferimento) non annulla il resto: almeno il 60% dei tratti
        deve stare sull'asse. Prima nessun rilievo veniva mai riconosciuto.
        """
        tratti: List[List[list]] = []
        for p in punti:
            if p[5] is None:
                continue
            if tratti and abs((p[5] - tratti[-1][0][5] + 180) % 360 - 180) <= 15:
                tratti[-1].append(p)
            else:
                tratti.append([p])
        tratti = [t for t in tratti if len(t) >= 3]
        if len(tratti) < 4:
            return False
        scarto = lambda x, y: min(abs(x - y) % 180, 180 - abs(x - y) % 180)     # tra due direzioni, senza verso
        asse = max(range(0, 180, 5), key=lambda a: sum(1 for t in tratti if scarto(t[0][5] % 180, a) <= 15))
        paralleli = [t for t in tratti if scarto(t[0][5] % 180, asse) <= 20]
        if len(paralleli) < 4 or len(paralleli) < 0.6 * len(tratti):
            return False
        a, b = math.sin(math.radians(asse)), math.cos(math.radians(asse))
        lati = []
        for t in paralleli:
            la = sum(p[1] for p in t) / len(t)
            lo = sum(p[2] for p in t) / len(t)
            # scostamento perpendicolare all'asse, in NM
            lati.append((lo * math.cos(math.radians(la)) * b - la * a) * 60.0)
        versi = [abs((y[0][5] - x[0][5] + 180) % 360 - 180) > 155 for x, y in zip(paralleli, paralleli[1:])]
        passi = [y - x for x, y in zip(lati, lati[1:])]
        avanti = max(sum(1 for d in passi if d > 0.1), sum(1 for d in passi if d < -0.1))
        return sum(versi) >= 0.75 * len(versi) and avanti >= 0.75 * len(passi)

    @staticmethod
    def schema(punti: List[list]) -> Optional[dict]:
        if len(punti) < CERCHIO_PUNTI_MIN or punti[-1][0] - punti[0][0] < CERCHIO_DURATA - 120:
            return None
        # un punto senza quota o lento non azzera l'ora (prima bastava uno solo)
        buchi = sum(1 for p in punti if p[3] is None or (p[4] is not None and p[4] < SCHEMA_VELOCITA_MIN))
        if buchi > CERCHIO_BUCHI_MAX * len(punti):
            return None
        quote = [p[3] for p in punti if p[3] is not None]
        quota = sorted(quote)[len(quote) // 2]
        if quota < CERCHIO_QUOTA_MIN or sum(1 for q in quote if abs(q - quota) <= CERCHIO_QUOTA_SCARTO) < 0.85 * len(quote):
            return None
        lat = sum(p[1] for p in punti) / len(punti)
        lon = sum(p[2] for p in punti) / len(punti)
        raggio = max(distanza_nm(lat, lon, p[1], p[2]) for p in punti)
        strada = 0.0
        for a, b in zip(punti, punti[1:]):
            d, dt = distanza_nm(a[1], a[2], b[1], b[2]), b[0] - a[0]
            if dt >= 10 and d / (dt / 3600.0) > SCHEMA_SALTO_MAX:
                return None
            strada += d
        if raggio > CERCHIO_RAGGIO_MAX or strada < CERCHIO_STRADA_MIN or strada < CERCHIO_GIRI * raggio:
            return None
        tipo = "pettine" if Vigilanza.pettine(punti) else ("orbita" if raggio <= SCHEMA_RAGGIO_ORBITA else "circuito")
        return {"tipo": tipo, "lat": round(lat, 4), "lon": round(lon, 4), "raggio": round(raggio, 1),
                "minuti": int((punti[-1][0] - punti[0][0]) / 60), "quota": quota, "zona": None}

    def osserva(self, adesso: float, ac: "Aircraft") -> Optional[dict]:
        """Una posizione in piu'. Restituisce lo schema appena riconosciuto, una volta per volo."""
        if (ac.lat is None or ac.lon is None or ac.ground or ac.hex.startswith("~")
                or (ac.category or "")[:1] in ("B", "C")          # alianti, palloni, droni, veicoli a terra
                or (ac.seen_pos is not None and ac.seen_pos > TRACCIA_POS_VECCHIA)):
            return None
        t = int(adesso - (ac.seen_pos or 0))
        punti = self.punti.setdefault(ac.hex, [])
        if punti and t <= punti[-1][0]:
            return None
        if punti and t - punti[-1][0] > CERCHIO_OBLIO:
            punti.clear()
            self.segnalati.pop(ac.hex, None)
        punti.append([t, round(ac.lat, 5), round(ac.lon, 5), ac.alt_baro,
                      None if ac.gs is None else int(round(ac.gs)),
                      None if ac.track is None else int(round(ac.track)) % 360])
        while punti and punti[0][0] < t - CERCHIO_DURATA:
            punti.pop(0)
        if ac.hex in self.segnalati:
            return None
        s = self.schema(punti)
        if s:
            if (ac.category or "") in CERCHIO_CATEGORIE_LINEA:
                s["nota"] = "probabile attesa: aereo di linea o cargo (categoria " + ac.category + ")"
            elif s["quota"] is not None and s["quota"] < CERCHIO_QUOTA_SCUOLA:
                s["nota"] = "probabile circuito di traffico o volo scuola: sotto 2.000 ft"
            self.segnalati[ac.hex] = s
        return s

    def dimentica(self, adesso: float) -> None:
        for hx in [h for h, p in self.punti.items() if not p or p[-1][0] < adesso - CERCHIO_OBLIO]:
            del self.punti[hx]
            self.segnalati.pop(hx, None)


# Da dove parte e dove arriva un volo: il primo e l'ultimo punto della traccia contro le piste
# di aeroporti.json (OurAirports). «Certo»: basso e vicino alla pista. «Probabile»: piu' lontano,
# ma in salita dalla pista o in discesa verso di essa. Altrimenti niente: molti voli si perdono
# per copertura, e indovinare la base sarebbe peggio che tacere. Provate sui 2.837 voli del
# 22/12/2026: dove il volo dopo riparte da un posto noto, coincide 365 volte su 366 (certi) e
# 112 su 115 (probabili).
BASE_CERTA_NM, BASE_CERTA_FT = 2.5, 1000
BASE_PROBABILE_NM, BASE_PROBABILE_FT_NM, BASE_ANGOLO = 8.0, 400, 45


class Aeroporti:
    """[icao, nome, citta', paese, lat, lon, quota_ft, classe]; classe G grande, M medio, P piccolo, E eliporto."""

    def __init__(self, righe: Iterable[list] = ()):
        self.griglia: Dict[tuple, list] = {}
        for a in righe:
            self.griglia.setdefault((math.floor(a[4]), math.floor(a[5])), []).append(a)

    @classmethod
    def da_file(cls, percorso: str) -> "Aeroporti":
        try:
            with open(percorso, "r", encoding="utf-8") as f:
                return cls(json.load(f))
        except Exception as e:
            print(f"[WARN] aeroporti non letti, niente basi e rotte: {e}", file=sys.stderr, flush=True)
            return cls()

    def trova(self, punto: list, arrivo: bool) -> Tuple[Optional[str], Optional[int]]:
        """(codice, 1 certo / 0 probabile) per un estremo della traccia, o (None, None)."""
        _, lat, lon, alt, _, prua = punto
        migliore = None
        for y in (-1, 0, 1):
            for x in (-1, 0, 1):
                for a in self.griglia.get((math.floor(lat) + y, math.floor(lon) + x), ()):
                    nm = distanza_nm(lat, lon, a[4], a[5])
                    if nm > BASE_PROBABILE_NM:
                        continue
                    sopra = 0 if alt is None else alt - a[6]      # senza quota: e' a terra
                    minore = a[7] in "PE"
                    if nm <= BASE_CERTA_NM and sopra <= BASE_CERTA_FT:
                        certo = 1
                    elif not minore and alt is not None and prua is not None and sopra <= BASE_PROBABILE_FT_NM * nm + 1000:
                        verso = math.degrees(math.atan2((a[5] - lon) * math.cos(math.radians(lat)), a[4] - lat))
                        if not arrivo:
                            verso += 180
                        if abs((prua - verso + 180) % 360 - 180) > BASE_ANGOLO:
                            continue
                        certo = 0
                    else:
                        continue
                    voto = (-certo, nm + (1 if minore else 0))    # a parita', la pista maggiore
                    if migliore is None or voto < migliore[0]:
                        migliore = (voto, a[0], certo)
        return (migliore[1], migliore[2]) if migliore else (None, None)

    def volo(self, hx: str, inizio: int, interest: Optional[str], punti: List[list]) -> tuple:
        """La riga della tabella `voli`. volato = 0 se e' rimasto a terra (prove, rullaggi)."""
        volato = int(any(p[3] is not None and (p[4] or 0) >= 40 for p in punti))
        da, a = (self.trova(punti[0], False), self.trova(punti[-1], True)) if volato else ((None, None), (None, None))
        return (hx, inizio, punti[-1][0], interest) + da + a + (volato,)


VOLI_SCHEMA = """CREATE TABLE IF NOT EXISTS voli (
                     hex TEXT NOT NULL, inizio INTEGER NOT NULL, fine INTEGER NOT NULL, interest TEXT,
                     da TEXT, da_certo INTEGER, a TEXT, a_certo INTEGER, volato INTEGER NOT NULL,
                     PRIMARY KEY (hex, inizio)) WITHOUT ROWID"""


class Tracce:
    """Un punto = [epoch, lat, lon, alt_ft, gs_kt, prua]. Un volo comincia dentro
    il perimetro e si segue finche' resta in vista, anche fuori (dove va, da dove
    rientra). Finito il volo, la traccia aspetta in memoria lo scarico su disco."""

    def __init__(self, db_path: str, ram: Optional[str], scarico: int, giorni: int,
                 aeroporti: Optional[Aeroporti] = None):
        self.aeroporti = aeroporti or Aeroporti()
        self.db_path, self.scarico, self.giorni = db_path, scarico, giorni
        self.f_tracce = os.path.join(ram, "tracce-vive.json") if ram else None
        self.f_posizioni = os.path.join(ram, "posizioni-vive.json") if ram else None
        self.vivi: Dict[str, dict] = {}     # hex -> {"i": inizio, "u": ultimo visto, "int": lista, "p": [punti]}
        self.chiuse: List[dict] = []        # voli finiti, da scaricare: {"hex", "i", "int", "p", "c": chiuso alle}
        self.cambiato = False
        self.rilevati: List[dict] = []      # schemi riconosciuti in questo giro
        self.da_registrare: List[dict] = []     # ... e quelli non ancora scritti, anche dei giri prima
        self.durate: List[tuple] = []       # (hex, rilevato_utc, minuti): durata vera di uno schema, a volo finito
        # Dopo un riavvio del servizio si riparte da dov'eravamo (la RAM resta)
        if self.f_tracce and os.path.isfile(self.f_tracce):
            try:
                with open(self.f_tracce, "r", encoding="utf-8") as f:
                    stato = json.load(f)
                self.vivi = {h: v for h, v in (stato.get("voli") or {}).items() if v.get("p")}
                self.chiuse = [c for c in (stato.get("chiuse") or []) if c.get("p")]
            except Exception as e:
                print(f"[WARN] tracce vive non rilette: {e}", file=sys.stderr, flush=True)

    @staticmethod
    def orbita(punti: List[list], militare: bool) -> Optional[dict]:
        """Orbita o circuito nell'ultimo tratto della traccia?

        Si provano finestre da SCHEMA_DURATA_MIN a SCHEMA_FINESTRA secondi, a passi di 5
        minuti, e vale la piu' corta che regge: prima la finestra era sempre di 45 minuti,
        e il transito d'arrivo gonfiava il raggio (30 NM invece di 6) o nascondeva tre
        orbite strette."""
        if len(punti) < SCHEMA_PUNTI_MIN:
            return None
        recenti = punti[-120:]
        fine = punti[-1][0]
        for durata in range(SCHEMA_DURATA_MIN, SCHEMA_FINESTRA + 1, 300):
            o = Tracce._orbita_finestra([p for p in recenti if p[0] >= fine - durata], militare)
            if o:
                return o
        return None

    @staticmethod
    def _orbita_finestra(finestra: List[list], militare: bool) -> Optional[dict]:
        if len(finestra) < SCHEMA_PUNTI_MIN:
            return None
        fine = finestra[-1][0]
        if fine - finestra[0][0] < SCHEMA_DURATA_MIN - 60:
            return None
        if any(p[4] is not None and p[4] < SCHEMA_VELOCITA_MIN for p in finestra):
            return None
        # Un indirizzo fittizio (000001 e simili) e' trasmesso da piu' velivoli
        # insieme: le loro posizioni alternate sembrano un circuito, ma tra un
        # punto e il successivo ci sarebbe un salto che nessun aereo puo' fare.
        for a, b in zip(finestra, finestra[1:]):
            dt = b[0] - a[0]
            if dt >= 10 and distanza_nm(a[1], a[2], b[1], b[2]) / (dt / 3600.0) > SCHEMA_SALTO_MAX:
                return None
        quote = [p[3] for p in finestra if p[3] is not None]
        quota = int(sum(quote) / len(quote)) if quote else None
        if militare and quota is not None and quota < SCHEMA_QUOTA_MIN_MIL:
            return None
        lat = sum(p[1] for p in finestra) / len(finestra)
        lon = sum(p[2] for p in finestra) / len(finestra)
        raggio = max(distanza_nm(lat, lon, p[1], p[2]) for p in finestra)
        strada = sum(distanza_nm(a[1], a[2], b[1], b[2]) for a, b in zip(finestra, finestra[1:]))
        if strada < SCHEMA_STRADA_MIN or raggio > SCHEMA_RAGGIO_MAX or strada < SCHEMA_GIRI * raggio:
            return None
        # Centro e raggio da mostrare: quelli dell'85% dei punti piu' vicini. Le ultime
        # posizioni del transito d'arrivo spostavano il centro e gonfiavano il raggio
        # (un'orbita di 5 NM risultava di 12, e quindi «circuito»).
        distanze = [distanza_nm(lat, lon, p[1], p[2]) for p in finestra]
        soglia = sorted(distanze)[int(0.85 * (len(distanze) - 1))]
        nucleo = [p for p, d in zip(finestra, distanze) if d <= soglia]
        lat = sum(p[1] for p in nucleo) / len(nucleo)
        lon = sum(p[2] for p in nucleo) / len(nucleo)
        raggio = max(distanza_nm(lat, lon, p[1], p[2]) for p in nucleo)
        return {"tipo": "orbita" if raggio <= SCHEMA_RAGGIO_ORBITA else "circuito",
                "lat": round(lat, 4), "lon": round(lon, 4), "raggio": round(raggio, 1),
                "minuti": int((fine - finestra[0][0]) / 60), "quota": quota, "zona": None}

    def _schemi(self, ac: "Aircraft", volo: dict, aree: list) -> None:
        """Gli schemi di questo volo dopo l'ultima posizione: ognuno una volta sola per volo."""
        fatti = volo.setdefault("s", [])
        base = {"quando": now_utc_str(), "hex": ac.hex, "callsign": ac.flight or None, "interest": ac.interest}
        if "giro" not in fatti:
            o = self.orbita(volo["p"], militare=not ac.interest)
            if o:
                # Un rilievo a pettine passa anche il test del circuito: si guardano le
                # ultime due ore del volo (prima i voli in lista non lo provavano mai)
                fine = volo["p"][-1][0]
                if Vigilanza.pettine([p for p in volo["p"] if p[0] >= fine - 7200]):
                    o["tipo"] = "pettine"
                fatti.append("giro")
                # per la durata vera, a volo finito (Tracce.durata)
                volo["g"] = {"q": base["quando"], "lat": o["lat"], "lon": o["lon"], "r": o["raggio"], "m": o["minuti"]}
                self.rilevati.append({**base, **o})
        for pid, nome, poligoni in aree:
            chiave = f"area{pid}"
            if chiave not in fatti and in_any_polygon(ac.lat, ac.lon, poligoni):
                fatti.append(chiave)
                self.rilevati.append({**base, "tipo": "area", "lat": round(ac.lat, 4), "lon": round(ac.lon, 4),
                                      "raggio": None, "minuti": None, "quota": ac.alt_baro, "zona": nome})

    def durata(self, hx: str, volo: dict) -> None:
        """A volo finito, quanto e' durato davvero il suo schema: dal primo all'ultimo punto
        entro il doppio del raggio dal centro (almeno 3 NM in piu'). Prima «minuti» era la
        finestra al momento del riconoscimento: un'orbita di tre ore risultava di 15 minuti."""
        g = volo.get("g")
        if not g or not volo.get("p"):
            return
        limite = max(2 * g["r"], g["r"] + 3)
        dentro = [p[0] for p in volo["p"] if distanza_nm(g["lat"], g["lon"], p[1], p[2]) <= limite]
        if len(dentro) >= 2:
            minuti = int((dentro[-1] - dentro[0]) / 60)
            if minuti > g["m"]:
                self.durate.append((hx, g["q"], minuti))

    def adotta(self, hx: str, punti: List[list], lista: Optional[str], schema: Optional[dict] = None,
               quando: Optional[str] = None) -> None:
        """Comincia un volo da posizioni gia' raccolte; il suo schema e' gia' riconosciuto."""
        if hx not in self.vivi and punti:
            self.vivi[hx] = {"i": punti[0][0], "u": punti[-1][0], "int": lista, "p": list(punti), "s": ["giro"]}
            if schema and quando:       # per la durata vera a volo finito, come gli altri schemi
                self.vivi[hx]["g"] = {"q": quando, "lat": schema["lat"], "lon": schema["lon"], "r": schema["raggio"], "m": schema["minuti"]}

    def aggiorna(self, adesso: float, aerei: Iterable["Aircraft"], dentro: set, aree: list = ()) -> None:
        self.rilevati = []
        for ac in aerei:
            if not ac.hex or ac.lat is None or ac.lon is None:
                continue
            if ac.seen_pos is not None and ac.seen_pos > TRACCIA_POS_VECCHIA:
                continue
            volo = self.vivi.get(ac.hex)
            if (volo is not None and ac.hex in HEX_CONDIVISI and ac.flight
                    and volo.get("cs") and ac.flight != volo["cs"]):
                # Indirizzo condiviso (000001...), nominativo diverso: e' un altro
                # velivolo. La traccia di prima si chiude qui.
                del self.vivi[ac.hex]
                if len(volo["p"]) >= 2:
                    self.chiuse.append({"hex": ac.hex, "i": volo["i"], "int": volo.get("int"), "p": volo["p"],
                                        "c": int(adesso), "cs": volo["cs"]})
                self.durata(ac.hex, volo)
                self.cambiato = True
                volo = None
            if volo is None:
                if ac.hex not in dentro:
                    continue                # un volo si comincia a seguire solo sopra l'Italia
                volo = self.vivi[ac.hex] = {"i": int(adesso), "u": int(adesso), "int": ac.interest, "p": []}
            if ac.hex in HEX_CONDIVISI and ac.flight and not volo.get("cs"):
                volo["cs"] = ac.flight      # il nominativo del velivolo che usa l'indirizzo condiviso
            t = int(adesso - (ac.seen_pos or 0))
            punti = volo["p"]
            if punti:
                ultimo = punti[-1]
                dt = t - ultimo[0]
                if dt >= 10 and distanza_nm(ultimo[1], ultimo[2], ac.lat, ac.lon) / (dt / 3600.0) > SCHEMA_SALTO_MAX:
                    # Salto impossibile: con lo stesso indirizzo (uno fittizio,
                    # come 000001) sta trasmettendo un altro velivolo. La traccia
                    # di prima si chiude qui; la nuova si apre solo sopra l'Italia.
                    del self.vivi[ac.hex]
                    if len(punti) >= 2:
                        self.chiuse.append({"hex": ac.hex, "i": volo["i"], "int": volo.get("int"), "p": punti, "c": int(adesso),
                                            "cs": volo.get("cs")})
                    self.durata(ac.hex, volo)
                    self.cambiato = True
                    if ac.hex not in dentro:
                        continue
                    volo = self.vivi[ac.hex] = {"i": int(adesso), "u": int(adesso), "int": ac.interest, "p": []}
                    if ac.hex in HEX_CONDIVISI and ac.flight:
                        volo["cs"] = ac.flight
                    punti = volo["p"]
            volo["u"] = int(adesso)
            if punti:
                ultimo = punti[-1]
                if t <= ultimo[0]:
                    continue
                fermo = distanza_nm(ultimo[1], ultimo[2], ac.lat, ac.lon) < TRACCIA_PASSO_NM
                if fermo and abs((ac.alt_baro or 0) - (ultimo[3] or 0)) < 300:
                    continue                # fermo sul piazzale o in hovering: niente punti uguali
            punti.append([t, round(ac.lat, 5), round(ac.lon, 5), ac.alt_baro,
                          None if ac.gs is None else int(round(ac.gs)),
                          None if ac.track is None else int(round(ac.track)) % 360])
            self.cambiato = True
            self._schemi(ac, volo, aree)

        for hx in [h for h, v in self.vivi.items()
                   if adesso - v["u"] > TRACCIA_PAUSA or len(v["p"]) >= TRACCIA_MAX_PUNTI]:
            volo = self.vivi.pop(hx)
            if len(volo["p"]) >= 2:
                self.chiuse.append({"hex": hx, "i": volo["i"], "int": volo.get("int"), "p": volo["p"], "c": int(adesso),
                                    "cs": volo.get("cs")})
            self.durata(hx, volo)
            self.cambiato = True

    def salva_ram(self, adesso: float) -> None:
        """Lo stato in RAM, per la mappa e per ripartire dopo un riavvio del servizio."""
        if not self.f_tracce or not self.cambiato:
            return
        try:
            for percorso, dati in (
                (self.f_tracce, {"agg": int(adesso), "voli": self.vivi, "chiuse": self.chiuse}),
                (self.f_posizioni, {"agg": int(adesso), "pos": {h: v["p"][-1] for h, v in self.vivi.items() if v["p"]}}),
            ):
                with open(percorso + ".tmp", "w", encoding="utf-8") as f:
                    json.dump(dati, f, separators=(",", ":"))
                os.replace(percorso + ".tmp", percorso)
            self.cambiato = False
        except OSError as e:
            print(f"[WARN] tracce vive non scritte: {e}", file=sys.stderr, flush=True)

    def recupera_voli(self) -> int:
        """Partenze e arrivi dei voli gia' in archivio che non li hanno ancora (una volta, all'avvio)."""
        if not self.aeroporti.griglia or not os.path.isfile(self.db_path):
            return 0
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                if not conn.execute("SELECT 1 FROM sqlite_master WHERE name = 'tracce'").fetchone():
                    return 0
                with conn:
                    conn.execute(VOLI_SCHEMA)
                    righe = [self.aeroporti.volo(h, i, n, json.loads(zlib.decompress(d))) for h, i, n, d in conn.execute(
                        """SELECT t.hex, t.inizio, t.interest, t.dati FROM tracce t
                           LEFT JOIN voli v ON v.hex = t.hex AND v.inizio = t.inizio WHERE v.hex IS NULL""")]
                    conn.executemany("INSERT OR REPLACE INTO voli VALUES (?,?,?,?,?,?,?,?,?)", righe)
                if righe:
                    print(f"Basi e rotte: {len(righe)} voli dell'archivio", flush=True)
                return len(righe)
            finally:
                conn.close()
        except Exception as e:
            print(f"[WARN] partenze e arrivi non ricavati: {e}", file=sys.stderr, flush=True)
            return 0

    def scarica(self, adesso: float, chiusura: bool = False) -> None:
        """Su disco, in una transazione: i voli finiti quando il piu' vecchio aspetta
        da `scarico` secondi; alla chiusura del servizio tutto, anche i voli in corso
        (un riavvio della macchina svuota la RAM). Un volo in corso scritto cosi' ha
        la stessa chiave (hex, inizio) di quando finira': la riga completa lo sostituisce."""
        righe = list(self.chiuse)
        if chiusura:
            righe += [{"hex": h, "i": v["i"], "int": v.get("int"), "p": v["p"]} for h, v in self.vivi.items() if len(v["p"]) >= 2]
        elif not righe or adesso - min(c.get("c", adesso) for c in righe) < self.scarico:
            return
        if not righe:
            return
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            conn.execute("PRAGMA journal_mode=DELETE")
            conn.execute("PRAGMA synchronous=NORMAL")
            with conn:
                conn.execute("""CREATE TABLE IF NOT EXISTS tracce (
                                    hex TEXT NOT NULL, inizio INTEGER NOT NULL, fine INTEGER NOT NULL,
                                    punti INTEGER NOT NULL, interest TEXT, dati BLOB NOT NULL,
                                    PRIMARY KEY (hex, inizio)) WITHOUT ROWID""")
                conn.executemany("INSERT OR REPLACE INTO tracce VALUES (?,?,?,?,?,?)", [
                    (c["hex"], c["i"], c["p"][-1][0], len(c["p"]), c.get("int"),
                     zlib.compress(json.dumps(c["p"], separators=(",", ":")).encode(), 9)) for c in righe])
                conn.execute(VOLI_SCHEMA)
                conn.executemany("INSERT OR REPLACE INTO voli VALUES (?,?,?,?,?,?,?,?,?)",
                                 [self.aeroporti.volo(c["hex"], c["i"], c.get("int"), c["p"]) for c in righe])
                # le tracce scadono, partenze e arrivi restano: poche decine di byte per volo
                if self.giorni > 0:
                    conn.execute("DELETE FROM tracce WHERE fine < ?", (int(adesso) - self.giorni * 86400,))
            conn.close()
            print(f"Tracce: {len(righe)} voli su disco ({sum(len(c['p']) for c in righe)} punti)", flush=True)
            self.chiuse = []
            self.cambiato = True
        except sqlite3.Error as e:
            # restano in memoria (e nel file in RAM): si riprova al prossimo scarico
            print(f"[WARN] Scarico delle tracce fallito, riprovo: {e}", file=sys.stderr, flush=True)


# --- Qualita' del GPS: dove gli aerei perdono precisione ---------------------
# NIC < 7 o NACp < 8: sotto i minimi chiesti all'ADS-B in volo (14 CFR 91.227). In
# condizioni normali capita a un aereo su cento; quando capita a molti nello stesso posto
# e nella stessa ora, il segnale satellitare e' probabilmente disturbato.
GPS_NIC, GPS_NACP = 7, 8
GPS_CATEGORIE = ("A2", "A3", "A4", "A5")   # non i leggeri (A1) e gli elicotteri: strumenti spesso modesti
GPS_RICORDO = 1800                         # secondi: oltre, un aereo che ricompare riparte da zero
GPS_GIORNI = 90                            # le celle-ora senza degradi scadono; le altre restano
GPS_SCHEMA = """CREATE TABLE IF NOT EXISTS gps (
                    ora INTEGER NOT NULL, lat INTEGER NOT NULL, lon INTEGER NOT NULL,
                    aerei INTEGER NOT NULL, scarsi INTEGER NOT NULL, persi INTEGER NOT NULL,
                    PRIMARY KEY (ora, lat, lon)) WITHOUT ROWID"""


class QualitaGps:
    """Conta, per ora e per cella di un grado, gli aerei visti, quelli con la posizione
    degradata per almeno due giri di fila (scarsi) e, fra questi, quelli che prima
    l'avevano buona (persi): chi arriva gia' degradato puo' esserlo da migliaia di km.
    Usa il traffico generale gia' scaricato per i voli d'interesse, nessuna richiesta in
    piu'. Su disco vanno solo i conteggi, una volta l'ora: mai quali aerei erano."""

    def __init__(self, db_path: str):
        self.db_path = db_path
        self.ora: Optional[int] = None
        self.celle: Dict[Tuple[int, int], Tuple[set, set, set]] = {}
        self.stato: Dict[str, list] = {}   # hex -> [ultimo giro, giri scarsi di fila, prima era buona?]
        self.attesa: List[tuple] = []

    @staticmethod
    def misura(ac: dict) -> Optional[Tuple[float, float, bool]]:
        """(lat, lon, degradato), o None se l'aereo non e' un buon testimone."""
        if ac.get("type") != "adsb_icao" or ac.get("version") != 2 or ac.get("category") not in GPS_CATEGORIE:
            return None
        lat, lon, nic, nacp = ac.get("lat"), ac.get("lon"), ac.get("nic"), ac.get("nac_p")
        if not all(isinstance(v, (int, float)) for v in (lat, lon, nic, nacp, ac.get("alt_baro"))):
            return None                     # senza posizione, o a terra (alt_baro = "ground")
        if (ac.get("seen_pos") or 0) > 60:
            return None
        return lat, lon, nic < GPS_NIC or nacp < GPS_NACP

    def osserva(self, adesso: float, aerei: Iterable[dict]) -> None:
        ora = int(adesso // 3600)
        if self.ora is not None and ora != self.ora:
            self.chiudi()
        self.ora = ora
        for ac in aerei:
            m = self.misura(ac)
            hx = str(ac.get("hex") or "").lower()
            if m is None or not hx:
                continue
            lat, lon, scarso = m
            st = self.stato.get(hx)
            if st is None or adesso - st[0] > GPS_RICORDO:
                st = self.stato[hx] = [adesso, 0, False]
            st[0] = adesso
            visti, scarsi, persi = self.celle.setdefault((math.floor(lat), math.floor(lon)), (set(), set(), set()))
            visti.add(hx)
            if not scarso:
                st[1], st[2] = 0, True
                continue
            st[1] += 1
            if st[1] >= 2:
                scarsi.add(hx)
                if st[2]:
                    persi.add(hx)
                    st[2] = False           # l'ha persa qui: nelle celle seguenti e' solo degradato
        for hx in [h for h, st in self.stato.items() if adesso - st[0] > GPS_RICORDO]:
            del self.stato[hx]
        if self.attesa:
            self.scrivi()

    def chiudi(self) -> None:
        """L'ora e' finita: i conteggi vanno su disco."""
        self.attesa += [(self.ora, la, lo, len(v), len(s), len(p)) for (la, lo), (v, s, p) in self.celle.items()]
        self.celle = {}

    def scrivi(self) -> None:
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                with conn:
                    conn.execute(GPS_SCHEMA)
                    # la stessa ora due volte (riavvio): gli aerei sono in parte gli stessi, vale il conto piu' alto
                    conn.executemany("""INSERT INTO gps VALUES (?,?,?,?,?,?) ON CONFLICT (ora, lat, lon) DO UPDATE SET
                                        aerei = MAX(aerei, excluded.aerei), scarsi = MAX(scarsi, excluded.scarsi),
                                        persi = MAX(persi, excluded.persi)""", self.attesa)
                    conn.execute("DELETE FROM gps WHERE scarsi = 0 AND ora < ?", (max(r[0] for r in self.attesa) - GPS_GIORNI * 24,))
            finally:
                conn.close()
            self.attesa = []
        except sqlite3.Error as e:
            print(f"[WARN] Qualita' GPS non scritta, riprovo: {e}", file=sys.stderr, flush=True)

    def ferma(self) -> None:
        if self.ora is not None:
            self.chiudi()
        if self.attesa:
            self.scrivi()


# --- Manovre attorno al campo -------------------------------------------------
# Indizi ricavati dalla sola traccia, mai certezze: senza il contatto con la pista
# dichiarato dal transponder («ground») un touch and go resta «probabile».
MAN_CONTATTO_FT, MAN_BASSO_FT, MAN_RIPRESA_FT = 100, 500, 300
MAN_FITTO = 40                      # secondi: oltre, il punto piu' basso puo' essere sfuggito
MAN_LENTO_KT, MAN_LENTO_S = 35, 60  # sotto questa velocita', in aria, vola solo un elicottero


def scarto_prua(a: float, b: float) -> float:
    return (a - b + 180) % 360 - 180


class Manovre:
    """Punti [epoch, lat, lon, alt_ft, gs_kt, prua] con la quota gia' corretta per la pressione;
    alt None = a terra. piste = [{"nome": "03/21", "a": [lat, lon], "b": [lat, lon]}], a = soglia del primo numero."""

    def __init__(self, ap: list, piste: List[dict]):
        self.ap, self.piste, self.k = ap, [], math.cos(math.radians(ap[4]))
        for p in piste:
            a, b = self.xy(*p["a"]), self.xy(*p["b"])
            nomi, prua = p["nome"].split("/"), math.degrees(math.atan2(b[0] - a[0], b[1] - a[1])) % 360
            self.piste += [(nomi[0], a, prua, math.dist(a, b)), (nomi[-1], b, (prua + 180) % 360, math.dist(a, b))]

    def xy(self, lat: float, lon: float) -> Tuple[float, float]:
        return (lon - self.ap[5]) * 60 * self.k, (lat - self.ap[4]) * 60      # NM

    def alto(self, p: list) -> int:
        return 0 if p[3] is None else p[3] - self.ap[6]

    def dista(self, p: list) -> float:
        return math.hypot(*self.xy(p[1], p[2]))

    def pista(self, p: list, tolleranza: float = 20, fianco: float = 0.35) -> Optional[tuple]:
        """La pista su cui e' allineato, con la distanza dalla soglia (negativa se gia' oltre)."""
        if p[5] is None or (p[4] or 0) < 40:
            return None
        x, y = self.xy(p[1], p[2])
        o = []
        for nome, (sx, sy), prua, lunga in self.piste:
            u = (math.sin(math.radians(prua)), math.cos(math.radians(prua)))
            avanti, lato = (x - sx) * u[0] + (y - sy) * u[1], (x - sx) * u[1] - (y - sy) * u[0]
            if abs(scarto_prua(p[5], prua)) <= tolleranza and abs(lato) <= fianco and avanti <= lunga + 0.5:
                o.append((abs(lato), nome, -avanti))
        return min(o)[1:] if o else None                        # fra piste parallele, la piu' in asse

    def trova(self, P: List[list]) -> Tuple[Optional[str], List[dict]]:
        """(pista usata, manovre) di un passaggio."""
        m = self.lente(P)
        bassi = self.tratti_bassi(P)
        pista = None
        for n, (i, j) in enumerate(bassi):
            su = next((x[0] for x in map(self.pista, P[max(0, i - 2):j + 2]) if x), None)
            pista = su or pista
            prima = any(self.alto(p) > MAN_BASSO_FT for p in P[:i]) or (i > 0 and self.dista(P[0]) > 2)
            dopo = P[j + 1:]
            if not prima:
                continue
            m += self.allineato(P, i)
            if not dopo or not any(self.alto(p) >= MAN_RIPRESA_FT for p in dopo[:12]):
                continue                                    # e' un atterraggio: lo dice gia' il tipo
            tratto = P[i:j + 1]
            terra = [p for p in tratto if p[3] is None]
            fermo = self.sosta(P, i, j)
            # piano fino a terra, o perso di vista a lungo vicino al suolo: si e' fermato
            piano = min((p[4] for p in tratto if p[4] is not None), default=99) <= 30
            buco = P[j + 1][0] - P[j][0] if P[j][3] is None or self.alto(P[j]) <= 150 else 0
            fitto = all(b[0] - a[0] <= MAN_FITTO for a, b in zip(P[max(0, i - 1):j + 1], P[max(0, i - 1) + 1:j + 2]))
            minimo = min(tratto, key=self.alto)
            r = {"t": minimo[0], "pista": su, "ft": max(0, self.alto(minimo))}
            if fermo >= 30 or piano or buco > 150:
                m.append({**r, "tipo": "scalo", "certo": int(bool(terra))})
            elif terra:
                m.append({**r, "tipo": "touch_and_go", "certo": 1})
            elif self.alto(minimo) <= MAN_CONTATTO_FT:
                m.append({**r, "tipo": "touch_and_go", "certo": 0})
            else:
                m.append({**r, "tipo": "passaggio_basso", "certo": int(fitto)})
        giri = [(a, b) for a, b in zip(bassi, bassi[1:]) if 90 <= P[b[0]][0] - P[a[1]][0] <= 900
                and any(self.alto(p) >= MAN_RIPRESA_FT for p in P[a[1]:b[0]])
                and max(self.dista(p) for p in P[a[1]:b[0] + 1]) <= 6]
        if giri:
            m.append({"t": P[giri[0][0][0]][0], "tipo": "giri_campo", "certo": 1, "n": len(giri), "pista": pista})
        m += self.attese(P, bassi)
        return pista, sorted(m, key=lambda x: x["t"])

    def tratti_bassi(self, P: List[list]) -> List[Tuple[int, int]]:
        """I tratti in cui e' sceso sul campo: vicino e sotto MAN_BASSO_FT."""
        t, i = [], None
        for n, p in enumerate(P + [None]):
            giu = p is not None and self.dista(p) <= 1.5 and self.alto(p) <= MAN_BASSO_FT
            if giu and i is None:
                i = n
            elif not giu and i is not None:
                t.append((i, n - 1))
                i = None
        return t

    def sosta(self, P: List[list], i: int, j: int) -> int:
        """Secondi passati fermo, o quasi, vicino al suolo."""
        s = 0
        for a, b in zip(P[i:j + 1], P[i + 1:j + 1]):
            d = distanza_nm(a[1], a[2], b[1], b[2]) / max(1, b[0] - a[0]) * 3600
            if d <= 15 and self.alto(a) <= 200 and self.alto(b) <= 200:
                s += b[0] - a[0]
        return s

    def lente(self, P: List[list]) -> List[dict]:
        """Volo stazionario o lentissimo: solo un elicottero ci riesce. Non conta la fine di un atterraggio."""
        o, i = [], None
        for n in range(len(P)):
            a, b = P[n], P[n + 1] if n + 1 < len(P) else None
            piano = False
            if b is not None and a[3] is not None and b[3] is not None and 0 < b[0] - a[0] <= 600:
                v = distanza_nm(a[1], a[2], b[1], b[2]) / (b[0] - a[0]) * 3600
                piano = (v <= MAN_LENTO_KT and min(a[4] if a[4] is not None else 99, b[4] if b[4] is not None else 99) <= MAN_LENTO_KT
                         and min(self.alto(a), self.alto(b)) >= 50 and not any(self.dista(p) <= 1.3 and self.alto(p) <= 400 for p in (a, b)))
            if piano and i is None:
                i = n
            elif not piano and i is not None:
                s = P[n][0] - P[i][0]
                if s >= MAN_LENTO_S:
                    q = [self.alto(p) for p in P[i:n + 1]]
                    c = P[(i + n) // 2]
                    if o and P[i][0] - o[-1]["t"] - o[-1]["s"] <= 300:      # riprese vicine: la stessa esercitazione
                        o[-1].update(s=P[n][0] - o[-1]["t"], volte=o[-1]["volte"] + 1)
                    else:
                        o.append({"t": P[i][0], "tipo": "stazionario", "certo": 1, "s": s, "volte": 1,
                                  "ft": int(sum(q) / len(q)), "nm": round(self.dista(c), 1)})
                i = None
        return o

    def allineato(self, P: List[list], i: int) -> List[dict]:
        """Avvicinamento diretto: allineato alla pista da almeno 4 NM, scendendo con regolarita'."""
        fila, nome = [], None
        for p in reversed(P[:i + 1]):
            x = self.pista(p, 15, 0.5)
            if not x or (nome and x[0] != nome):
                if fila or P[i][0] - p[0] > 60:
                    break
                continue
            nome = x[0]
            fila.append((x[1], self.alto(p), p[0]))
        if len(fila) < 4 or fila[-1][0] < 4 or fila[-1][0] - fila[0][0] < 3:
            return []
        pendenza = (fila[-1][1] - fila[0][1]) / (fila[-1][0] - fila[0][0])
        if not 150 <= pendenza <= 600 or any(b[1] < a[1] - 200 for a, b in zip(fila, fila[1:])):
            return []
        return [{"t": fila[-1][2], "tipo": "avvicinamento", "certo": 1, "pista": nome, "nm": round(fila[-1][0], 1)}]

    def attese(self, P: List[list], bassi: List[Tuple[int, int]]) -> List[dict]:
        """Orbite vicino al campo: almeno un giro e mezzo dalla stessa parte senza scendere in pista."""
        occupati = {n for i, j in bassi for n in range(i, j + 1)}
        o, giro, i, prec = [], 0.0, None, None
        for n, p in enumerate(P + [None]):
            ok = p is not None and n not in occupati and p[5] is not None and (p[4] or 0) >= 50 and self.dista(p) <= 10
            passo = scarto_prua(p[5], prec[5]) if ok and prec is not None and p[0] - prec[0] <= 90 else None
            # un giro si misura solo con punti fitti; una virata dall'altra parte lo chiude
            if passo is not None and abs(passo) < 120 and (abs(passo) <= 12 or giro * passo >= 0):
                giro, i = giro + passo, n - 1 if i is None else i
            else:
                if i is not None and abs(giro) >= 540:
                    z = P[i:n]
                    o.append({"t": z[0][0], "tipo": "attesa", "certo": 1, "s": z[-1][0] - z[0][0], "n": int(abs(giro) // 360),
                              "ft": int(sum(map(self.alto, z)) / len(z)), "nm": round(sum(map(self.dista, z)) / len(z), 1)})
                giro, i = 0.0, None
            prec = p if ok else None
        return o


# --- Il campo osservato: chi passa basso attorno a un aeroporto ----------------
# campo.json in MILAIR_DATI, facoltativo:
#   {"icao": "LIPZ", "piste": [{"nome": "04/22", "a": [lat, lon], "b": [lat, lon]}]}
# ("piste", facoltativo, con la soglia del primo numero e quella opposta; "avvisi": true, facoltativo,
# annuncia chi entra nella zona con la scheda tecnica, vedi campo_avvisa.php; oppure
# {"classi": ["mil", "int"], "salta": ["prefissi di hex, nominativo, marche o modello"]}). L'idea e' di AboveTustin
# (github.com/kevinabrandon/AboveTustin, licenza MIT): una zona attorno a un punto, e di chi
# la attraversa si tiene il momento in cui e' passato piu' vicino. Il traffico e' quello che
# il giro ha gia' scaricato; soltanto mentre un militare o un velivolo seguito e' vicino e
# basso si chiede in piu', ogni CAMPO_FITTO secondi, la sola zona del campo: con un punto al
# minuto un touch and go passa inosservato. La pressione per correggere le quote viene dal METAR.
#
# Dei privati (aerei leggeri, chi vola con le marche, chi ha chiesto riservatezza) si tiene
# solo il conto: ne' hex, ne' marche, ne' orario preciso arrivano mai sul disco.
CAMPO_RAGGIO_NM, CAMPO_QUOTA_FT = 5.0, 3000        # la zona; la quota e' sopra quella del campo
CAMPO_CONTESTO_NM, CAMPO_CONTESTO_FT = 15.0, 10000 # quanto si guarda prima e dopo, per capire arrivi e partenze
CAMPO_PAUSA = 300                                  # secondi senza un punto nuovo: il passaggio e' finito
CAMPO_BUCO = 180                                   # oltre, fra due punti non si interpola
CAMPO_FITTO = 10                                   # secondi fra due letture quando c'e' qualcuno da seguire
CAMPO_METAR = "https://aviationweather.gov/api/data/metar?ids={icao}&format=json&hours={ore}"
CAMPO_GIORNI_CIVILI = 90                           # poi dei civili restano solo i conteggi
CAMPO_USCITO = 120                                 # secondi fuori dalla zona, e la scheda si aggiorna
# La telemetria dei militari e dei velivoli seguiti, con i nomi di readsb. Ogni gruppo e' una lettura
# sola, quella piu' vicina al campo: il vento non si mescola con la quota di un altro momento.
CAMPO_TELEMETRIA = {
    "volo": ("alt_geom", "baro_rate", "geom_rate", "ias", "tas", "mach", "roll", "mag_heading", "true_heading"),
    "aria": ("wd", "ws", "oat"),
    "auto": ("nav_qnh", "nav_altitude_mcp", "nav_altitude_fms", "nav_heading", "nav_modes"),
    "segnale": ("type", "nic", "nac_p"),
}
CAMPO_SCHEMA = (
    """CREATE TABLE IF NOT EXISTS campo_passaggi (
        icao TEXT NOT NULL, hex TEXT NOT NULL, inizio INTEGER NOT NULL, fine INTEGER NOT NULL,
        tipo TEXT NOT NULL, certo INTEGER NOT NULL, classe TEXT NOT NULL, interest TEXT,
        callsign TEXT, reg TEXT, model_t TEXT,
        vic_t INTEGER NOT NULL, vic_nm REAL NOT NULL, vic_ft INTEGER, min_ft INTEGER, gs INTEGER,
        pista TEXT, qnh INTEGER, manovre TEXT, dati BLOB, tel TEXT, PRIMARY KEY (icao, hex, inizio)) WITHOUT ROWID""",
    """CREATE TABLE IF NOT EXISTS campo_ore (
        icao TEXT NOT NULL, ora INTEGER NOT NULL, classe TEXT NOT NULL, tipo TEXT NOT NULL,
        n INTEGER NOT NULL, PRIMARY KEY (icao, ora, classe, tipo)) WITHOUT ROWID""",
    "CREATE TABLE IF NOT EXISTS campo_stato (icao TEXT PRIMARY KEY, dal INTEGER, civili_dal INTEGER)",
)
# Un volo con il nominativo di una compagnia (tre lettere e un numero), non con le marche.
CAMPO_COMPAGNIA = re.compile(r"^[A-Z]{3}\d[A-Z0-9]{0,4}$")


class Campo:
    def __init__(self, db_path: str, conf_path: str, aeroporti: "Aeroporti", ram: Optional[str], scarico: int = 3600):
        self.db_path, self.conf_path, self.aeroporti, self.scarico = db_path, conf_path, aeroporti, scarico
        self.f_vivo = os.path.join(ram, "campo-vivo.json") if ram else None
        self.letta: Optional[float] = None
        self.ap: Optional[list] = None              # la riga di aeroporti.json
        self.vivi: Dict[str, dict] = {}
        self.attesa: List[dict] = []                # passaggi finiti, da scrivere
        self.man: Optional[Manovre] = None
        self.meteo: List[tuple] = []                # [(epoch, qnh, vento da, nodi)], dal piu' vecchio
        self.prossimo_metar = 0.0
        self.recupero: Optional[float] = None       # quando (ri)provare a leggere l'archivio; None = fatto
        self.ultimi: tuple = (set(), {})            # militari e liste d'interesse dell'ultimo giro
        self.avvisi: Optional[dict] = None          # chi annunciare, da campo.json; None = nessuno
        self.annunci: List[Tuple[str, str]] = []    # (fase, "hex-inizio") di questo giro
        self.figli: List[subprocess.Popen] = []

    def configura(self, adesso: float) -> bool:
        """Rilegge campo.json se e' cambiato: nessun riavvio per accendere, spegnere o cambiare campo."""
        try:
            m = os.path.getmtime(self.conf_path)
        except OSError:
            if self.ap:
                self.scarica(adesso, True)
            self.letta = self.ap = None
            self.vivi = {}
            return False
        if m != self.letta:
            if self.ap:
                self.scarica(adesso, True)
            self.letta, self.ap, self.vivi = m, None, {}
            try:
                with open(self.conf_path, encoding="utf-8") as f:
                    conf = json.load(f)
                icao = str(conf.get("icao") or "").strip().upper()
                self.ap = next((a for q in self.aeroporti.griglia.values() for a in q if a[0] == icao), None)
                if not self.ap:
                    print(f"[WARN] campo.json: aeroporto {icao!r} sconosciuto", file=sys.stderr, flush=True)
                else:
                    self.man = Manovre(self.ap, conf.get("piste") or [])
                    a = conf.get("avvisi")
                    self.avvisi = a if isinstance(a, dict) else {} if a else None
            except (OSError, ValueError, AttributeError, KeyError, TypeError) as e:
                self.ap = None
                print(f"[WARN] campo.json non leggibile: {e}", file=sys.stderr, flush=True)
            if self.ap:
                self.meteo, self.prossimo_metar = [], 0.0
                self.riprendi()
                self.recupero = adesso
        return self.ap is not None

    def riprendi(self) -> None:
        """Dopo un riavvio del servizio: i passaggi in corso e quelli non ancora scritti."""
        try:
            with open(self.f_vivo or "", encoding="utf-8") as f:
                s = json.load(f)
            if s.get("icao") == self.ap[0]:
                self.vivi, self.attesa = dict(s.get("vivi") or {}), list(s.get("attesa") or [])
        except (OSError, ValueError, AttributeError):
            pass

    # -- pressione: la quota trasmessa e' riferita a 1013 hPa, e di un campo puo' sbagliare centinaia di piedi --
    def metar(self, ore: int) -> List[tuple]:
        try:
            r = requests.get(CAMPO_METAR.format(icao=self.ap[0], ore=ore), timeout=(3, 8 if ore < 24 else 40))
            r.raise_for_status()
            righe = [(safe_int(m.get("obsTime")), safe_float(m.get("altim")), safe_int(m.get("wdir")), safe_int(m.get("wspd"))) for m in r.json()]
            return sorted(x for x in righe if x[0] and x[1] and 900 < x[1] < 1080)
        except Exception as e:
            print(f"[WARN] METAR non letto: {e}", file=sys.stderr, flush=True)
            return []

    def aggiorna_meteo(self, adesso: float) -> None:
        if adesso < self.prossimo_metar:
            return
        nuovi = self.metar(3)
        self.prossimo_metar = adesso + (1800 if nuovi else 600)
        if nuovi:
            self.meteo = [x for x in self.meteo if adesso - 86400 < x[0] < nuovi[0][0]] + nuovi

    def qnh(self, t: float) -> Optional[int]:
        x = min(self.meteo, key=lambda m: abs(m[0] - t), default=None)
        return int(round(x[1])) if x and abs(x[0] - t) <= 7200 else None

    def corretti(self, punti: List[list]) -> Tuple[List[list], Optional[int]]:
        q = self.qnh(punti[0][0])
        piu = 0 if q is None else int(round((q - 1013.25) * 27.3))
        return [[*p[:3], None if p[3] is None else p[3] + piu, *p[4:]] for p in punti], q

    # -- geometria --
    def sopra(self, alt: Optional[int]) -> int:
        """Quota sopra il campo, da quella barometrica; senza quota e' a terra (come nelle tracce)."""
        return 0 if alt is None else max(0, alt - self.ap[6])

    def dista(self, p: list) -> float:
        return distanza_nm(p[1], p[2], self.ap[4], self.ap[5])

    def vicino(self, a: list, b: list) -> list:
        """Il punto del tratto a-b piu' vicino al campo: una posizione al minuto salterebbe il momento buono."""
        k = math.cos(math.radians(self.ap[4]))
        ax, ay = (a[2] - self.ap[5]) * k, a[1] - self.ap[4]
        dx, dy = (b[2] - a[2]) * k, b[1] - a[1]
        q = dx * dx + dy * dy
        f = 0.0 if q == 0 else max(0.0, min(1.0, -(ax * dx + ay * dy) / q))
        alt = a[3] if b[3] is None else b[3] if a[3] is None else int(round(a[3] + f * (b[3] - a[3])))
        return [int(round(a[0] + f * (b[0] - a[0]))), a[1] + f * (b[1] - a[1]), a[2] + f * (b[2] - a[2]), alt,
                (a if f < 0.5 else b)[4], None]

    # -- la scheda tecnica: chi entra nella zona, chi ne e' uscito --
    @staticmethod
    def telemetria(v: dict, g: dict, t: int, d: float, alt: Optional[int]) -> None:
        tel = v.setdefault("tel", {})
        for nome, campi in CAMPO_TELEMETRIA.items():
            x = {k: g[k] for k in campi if isinstance(g.get(k), (int, float, str, list)) and g[k] not in ("", [])}
            if x and d <= tel.get(nome, {}).get("d", 999):
                tel[nome] = {"t": t, "d": round(d, 1), "ft": alt, **x}
        roll, rateo = safe_float(g.get("roll")), safe_int(g.get("baro_rate", g.get("geom_rate")))
        if alt is not None and roll is not None and abs(roll) > abs(tel.get("roll", 0)):
            tel["roll"] = round(roll, 1)
        if alt is not None and rateo is not None:
            tel["su"], tel["giu"] = max(tel.get("su", 0), rateo), min(tel.get("giu", 0), rateo)
        sq = str(g.get("squawk") or "").strip()
        if sq and sq not in tel.setdefault("sq", []) and len(tel["sq"]) < 6:
            tel["sq"].append(sq)

    def in_zona(self, p: list) -> bool:
        if p[3] is None or self.dista(p) > CAMPO_RAGGIO_NM:
            return False
        return self.sopra(self.corretti([p])[0][0][3]) <= CAMPO_QUOTA_FT

    def da_annunciare(self, v: dict) -> bool:
        # dei privati non si annuncia mai niente, qualunque cosa dica campo.json
        if self.avvisi is None or v["classe"] == "gen" or v["classe"] not in (self.avvisi.get("classi") or ("mil", "int")):
            return False
        salta = self.avvisi.get("salta")
        salta = [str(x).upper() for x in salta if x] if isinstance(salta, list) else []
        nomi = [str(v.get(k) or "").upper() for k in ("hex", "callsign", "reg", "model_t")]
        return not any(n.startswith(x) for x in salta for n in nomi)

    def annuncia(self) -> None:
        """Ingresso: la prima volta nella zona, in volo. Aggiorna: ne e' uscito da un po', ma e' ancora nei dintorni."""
        for v in self.vivi.values():
            p, fase = v["p"][-1], None
            if self.in_zona(p):
                if not v.get("av") and any(x[3] is not None and (x[4] or 0) >= 40 for x in v["p"]) and self.da_annunciare(v):
                    fase = "ingresso"
                if v.get("av") or fase:
                    v["av"], v["z"] = 1, p[0]
            elif v.get("av") == 1 and p[0] - v["z"] >= CAMPO_USCITO:
                v["av"], fase = 2, "aggiorna"
            if fase:
                v["r"] = self.passaggio(v["p"])         # quel che si sa finora
                self.annunci.append((fase, f"{v['hex']}-{v['p'][0][0]}"))

    def lancia_annunci(self) -> None:
        """Li consegna campo_avvisa.php, senza aspettarlo: qui si legge ogni pochi secondi."""
        self.figli = [f for f in self.figli if f.poll() is None]
        script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "campo_avvisa.php")
        for fase, chi in self.annunci:
            try:
                self.figli.append(subprocess.Popen(["nice", "-n", "10", "php", script, fase, chi], stdin=subprocess.DEVNULL))
            except OSError as e:
                print(f"[WARN] Scheda del campo non annunciata: {e}", file=sys.stderr, flush=True)
        self.annunci = []

    def passaggio(self, punti: List[list]) -> Optional[dict]:
        """Che cosa ha fatto attorno al campo, o None se non e' passato nella zona (o non ha volato)."""
        punti, qnh = self.corretti(punti)
        if not any(p[3] is not None and (p[4] or 0) >= 40 for p in punti):
            return None
        tutti = list(punti) + [self.vicino(a, b) for a, b in zip(punti, punti[1:])
                               if b[0] - a[0] <= CAMPO_BUCO and a[3] is not None and b[3] is not None]
        zona = [(self.dista(p), p) for p in tutti]
        zona = [(d, p) for d, p in zona if d <= CAMPO_RAGGIO_NM and self.sopra(p[3]) <= CAMPO_QUOTA_FT]
        if not zona:
            return None
        icao = self.ap[0]
        basso = lambda p: self.dista(p) <= BASE_CERTA_NM and self.sopra(p[3]) <= BASE_CERTA_FT
        (da, da_c), (a, a_c) = self.aeroporti.trova(punti[0], False), self.aeroporti.trova(punti[-1], True)
        terra = any(p[3] is None and d <= BASE_CERTA_NM for d, p in zona)
        fuori = any(not basso(p) for p in punti)
        pista, manovre = self.man.trova(punti)
        certo = 1
        if da == icao and a == icao and (fuori or terra):
            tipo, certo = "locale", int(bool(da_c and a_c))
        elif da == icao and a != icao and fuori:
            tipo, certo = "partenza", int(bool(da_c))
        elif a == icao and da != icao and fuori:
            tipo, certo = "arrivo", int(bool(a_c))
        elif terra or any(x["tipo"] == "touch_and_go" for x in manovre):
            tipo, certo = "toccata", int(terra)
        elif any(d <= BASE_CERTA_NM and self.sopra(p[3]) <= BASE_CERTA_FT for d, p in zona):
            tipo = "basso"
        else:
            tipo = "transito"
        d, p = min(zona, key=lambda x: x[0])
        volo = [x[3] for _, x in zona if x[3] is not None]
        return {"tipo": tipo, "certo": certo, "vic_t": p[0], "vic_nm": round(d, 1), "vic_ft": p[3],
                "min_ft": min(volo) if volo else None, "gs": p[4], "pista": pista, "qnh": qnh, "manovre": manovre}

    # -- a ogni giro --
    @staticmethod
    def classe(ac: "Aircraft", militare: bool, interest: Optional[str], flags: int) -> str:
        """mil, int (watchlist e regole), civ (compagnie ed elicotteri di enti), gen: privati, solo contati."""
        if militare or flags & 1:
            return "mil"
        if interest:
            return "int"
        cs, reg = re.sub(r"[^A-Z0-9]", "", ac.flight.upper()), re.sub(r"[^A-Z0-9]", "", (ac.reg or "").upper())
        if flags & (DB_PIA | DB_LADD) or not cs or not reg or cs == reg:
            return "gen"
        if CAMPO_COMPAGNIA.match(cs) or (ac.category == "A7" and re.search(r"\d", cs) and not reg.endswith(cs)):
            return "civ"
        return "gen"

    def osserva(self, adesso: float, grezzi: Iterable[dict], militari: set, interessi: Dict[str, str]) -> None:
        if not self.configura(adesso):
            RACCOLTA.pop("campo", None)
            return
        if self.recupero is not None and adesso >= self.recupero:
            self.recupero = None if self.recupera(adesso) is not None else adesso + 900
        self.aggiorna_meteo(adesso)
        self.ultimi = (militari, interessi)
        visti = set()
        for g in grezzi:
            lat, lon = safe_float(g.get("lat")), safe_float(g.get("lon"))
            if lat is None or lon is None or abs(lat - self.ap[4]) > 0.3 or distanza_nm(lat, lon, self.ap[4], self.ap[5]) > CAMPO_CONTESTO_NM:
                continue
            try:
                ac = da_adsb(g, False)
            except Exception:
                continue
            chiave = chiave_velivolo(ac.hex, ac.flight)
            if chiave in visti or (ac.alt_baro is None and not ac.ground) or (ac.seen_pos or 0) > TRACCIA_POS_VECCHIA:
                continue
            if self.sopra(ac.alt_baro) > CAMPO_CONTESTO_FT:
                continue
            visti.add(chiave)
            self.uno(adesso, chiave, ac, self.classe(ac, ac.hex in militari, interessi.get(ac.hex), safe_int(g.get("dbFlags")) or 0),
                     interessi.get(ac.hex), g)
        for k in [k for k, v in self.vivi.items() if adesso - v["u"] > CAMPO_PAUSA]:
            self.chiudi(k, adesso)
        self.annuncia()
        RACCOLTA["campo"] = {"icao": self.ap[0], "vivi": len(self.vivi)}
        self.scarica(adesso)
        self.salva_ram(adesso)
        self.lancia_annunci()

    def occupato(self, adesso: float) -> bool:
        """C'e' un militare o un velivolo seguito in volo, vicino e basso?"""
        if not self.ap:
            return False
        for v in self.vivi.values():
            p = v["p"][-1]
            if (v["classe"] in ("mil", "int") and adesso - v["u"] <= 90 and p[3] is not None
                    and self.dista(p) <= 10 and self.sopra(p[3]) <= 5000):
                return True
        return False

    def giro_fitto(self, adesso: float) -> None:
        """La sola zona del campo, fra un giro e l'altro. Se va male pazienza: c'e' il giro normale."""
        try:
            api_rate_guard()
            r = requests.get(API_ZONA.format(lat=round(self.ap[4], 2), lon=round(self.ap[5], 2), nm=int(CAMPO_CONTESTO_NM)), timeout=(3, 5))
            r.raise_for_status()
            j = r.json()
            self.osserva(adesso, [a for a in (j.get("ac") or j.get("aircraft") or []) if isinstance(a, dict)], *self.ultimi)
        except Exception as e:
            print(f"[WARN] Campo, lettura fitta: {e}", file=sys.stderr, flush=True)

    def uno(self, adesso: float, chiave: str, ac: "Aircraft", classe: str, interest: Optional[str],
             g: Optional[dict] = None) -> None:
        punto = [int(adesso - (ac.seen_pos or 0)), round(ac.lat, 5), round(ac.lon, 5), None if ac.ground else ac.alt_baro,
                 None if ac.gs is None else int(round(ac.gs)), None if ac.track is None else int(round(ac.track)) % 360]
        v = self.vivi.get(chiave)
        if v:
            u = v["p"][-1]
            dt = punto[0] - u[0]
            if dt <= 0:
                return
            passo = distanza_nm(u[1], u[2], punto[1], punto[2])
            if dt >= 10 and passo / (dt / 3600.0) > SCHEMA_SALTO_MAX:       # un altro velivolo con lo stesso indirizzo
                self.chiudi(chiave, adesso)
                v = None
            elif passo < TRACCIA_PASSO_NM and abs((punto[3] or 0) - (u[3] or 0)) < 300 and (punto[3] is None or dt < 45):
                if punto[3] is not None:
                    v["u"] = int(adesso)                                    # in stazionario: un punto al minuto basta
                return                                                      # fermo a terra: se dura, il passaggio e' finito
        if not v:
            v = self.vivi[chiave] = {"hex": ac.hex, "u": 0, "classe": "gen", "p": []}
        v["p"].append(punto)
        v["u"] = int(adesso)
        # la classe puo' solo migliorare: il nominativo a volte arriva dopo la posizione
        if "gen civ int mil".index(classe) >= "gen civ int mil".index(v["classe"]):
            v["classe"] = classe
        if v["classe"] != "gen":
            v.update({k: x for k, x in (("callsign", ac.flight), ("reg", ac.reg), ("model_t", ac.model_t), ("int", interest)) if x})
        if g and v["classe"] in ("mil", "int"):
            self.telemetria(v, g, punto[0], self.dista(punto), punto[3])

    def chiudi(self, chiave: str, adesso: float) -> None:
        v = self.vivi.pop(chiave)
        r = self.passaggio(v["p"])
        if not r:
            return
        r.update({"classe": v["classe"], "c": int(adesso)})
        if v["classe"] == "gen":
            r = {"classe": "gen", "tipo": r["tipo"], "vic_t": r["vic_t"] // 3600 * 3600, "c": r["c"]}   # niente che dica chi era
        else:
            r.update({k: v.get(k) for k in ("hex", "callsign", "reg", "model_t", "int", "p", "tel")})
            if self.da_annunciare(v):
                self.annunci.append(("uscita", f"{v['hex']}-{v['p'][0][0]}"))
        self.attesa.append(r)

    # -- su disco --
    @staticmethod
    def schema(conn) -> None:
        for q in CAMPO_SCHEMA:
            conn.execute(q)
        if "tel" not in [r[1] for r in conn.execute("PRAGMA table_info(campo_passaggi)")]:      # nata prima della telemetria
            conn.execute("ALTER TABLE campo_passaggi ADD COLUMN tel TEXT")

    def righe(self, conn, passaggi: List[dict]) -> None:
        for r in passaggi:
            if r["classe"] != "gen":
                conn.execute("""INSERT OR REPLACE INTO campo_passaggi (icao, hex, inizio, fine, tipo, certo, classe, interest, callsign, reg, model_t,
                                vic_t, vic_nm, vic_ft, min_ft, gs, pista, qnh, manovre, dati, tel) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""", (
                    self.ap[0], r["hex"], r["p"][0][0], r["p"][-1][0], r["tipo"], r["certo"], r["classe"], r.get("int"),
                    r.get("callsign"), r.get("reg"), r.get("model_t"), r["vic_t"], r["vic_nm"], r["vic_ft"], r["min_ft"], r["gs"],
                    r["pista"], r["qnh"], json.dumps(r["manovre"], separators=(",", ":")) if r["manovre"] else None,
                    zlib.compress(json.dumps(r["p"], separators=(",", ":")).encode(), 9),
                    json.dumps(r["tel"], separators=(",", ":")) if r.get("tel") else None))
            conn.execute("""INSERT INTO campo_ore VALUES (?,?,?,?,1) ON CONFLICT (icao, ora, classe, tipo) DO UPDATE SET n = n + 1""",
                         (self.ap[0], r["vic_t"] // 3600, r["classe"], r["tipo"]))

    def scarica(self, adesso: float, subito: bool = False) -> None:
        """In una transazione, quando il piu' vecchio aspetta da un'ora: pochi scritti sul disco."""
        if not self.attesa or not (subito or adesso - self.attesa[0]["c"] >= self.scarico):
            return
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                with conn:
                    self.schema(conn)
                    self.righe(conn, self.attesa)
                    conn.execute("DELETE FROM campo_passaggi WHERE classe = 'civ' AND fine < ?", (int(adesso) - CAMPO_GIORNI_CIVILI * 86400,))
            finally:
                conn.close()
            self.attesa = []
        except sqlite3.Error as e:
            print(f"[WARN] Passaggi sul campo non scritti, riprovo: {e}", file=sys.stderr, flush=True)

    def recupera(self, adesso: float) -> Optional[int]:
        """La prima volta per questo campo: i passaggi dei voli gia' in archivio (militari e d'interesse).
        None = da riprovare: senza le pressioni passate le quote sarebbero sbagliate per sempre."""
        if not os.path.isfile(self.db_path):
            return 0
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                with conn:
                    self.schema(conn)
                    if conn.execute("SELECT 1 FROM campo_stato WHERE icao = ?", (self.ap[0],)).fetchone():
                        return 0
                    trovati, dal = [], None
                    if conn.execute("SELECT 1 FROM sqlite_master WHERE name = 'tracce'").fetchone():
                        dal = conn.execute("SELECT MIN(inizio) FROM tracce").fetchone()[0]
                        if dal and dal > adesso - 15 * 86400:
                            self.meteo = self.metar(400)    # la fonte tiene circa due settimane
                            if not self.meteo:
                                return None
                        for hx, interest, dati in conn.execute("SELECT hex, interest, dati FROM tracce"):
                            tratto: List[list] = []
                            for p in json.loads(zlib.decompress(dati)) + [None]:
                                dentro = p is not None and self.dista(p) <= CAMPO_CONTESTO_NM and self.sopra(p[3]) <= CAMPO_CONTESTO_FT
                                if tratto and (not dentro or p[0] - tratto[-1][0] > 2 * CAMPO_PAUSA):
                                    r = self.passaggio(tratto)
                                    if r:
                                        trovati.append({**r, "hex": hx, "classe": "int" if interest else "mil", "int": interest, "p": tratto})
                                    tratto = []
                                if dentro:
                                    tratto.append(p)
                    self.righe(conn, trovati)
                    conn.execute("INSERT INTO campo_stato VALUES (?,?,?)", (self.ap[0], dal or int(adesso), int(adesso)))
                print(f"Campo {self.ap[0]}: {len(trovati)} passaggi dall'archivio", flush=True)
                return len(trovati)
            finally:
                conn.close()
        except (sqlite3.Error, ValueError, zlib.error) as e:
            print(f"[WARN] Passaggi in archivio non ricavati: {e}", file=sys.stderr, flush=True)
            return None

    def salva_ram(self, adesso: float) -> None:
        if not self.f_vivo or not self.ap:
            return
        try:
            with open(self.f_vivo + ".tmp", "w", encoding="utf-8") as f:
                json.dump({"agg": int(adesso), "icao": self.ap[0], "meteo": self.meteo[-1] if self.meteo else None, "vivi": self.vivi, "attesa": self.attesa}, f, separators=(",", ":"))
            os.replace(self.f_vivo + ".tmp", self.f_vivo)
        except OSError as e:
            print(f"[WARN] campo non scritto in RAM: {e}", file=sys.stderr, flush=True)

    def ferma(self) -> None:
        if self.ap:
            self.scarica(time.time(), True)
            self.salva_ram(time.time())


# --- La stazione di casa: un ricevitore ADS-B nostro (readsb/tar1090) ---------
# Un ausilio, non una fonte: quel che riceve arriva gia' ad adsb.fi, e qui serve a dire a
# quali voli abbiamo contribuito e come sta la stazione. Facoltativa: c'e' solo se esiste
# MILAIR_DATI/stazione.json, che non sta nel repo ({"url": "http://IP/tar1090", ...}).
# Attenzione: le celle ricevute raccontano dove sta l'antenna. Le pagine le mostrano solo
# a chi dice "visibile" (stazione_lib.php; di base gli amministratori).
STAZIONE_SCHEMA = (
    """CREATE TABLE IF NOT EXISTS stazione_voli (
        hex TEXT NOT NULL, inizio INTEGER NOT NULL, primo INTEGER NOT NULL, ultimo INTEGER NOT NULL,
        giri INTEGER NOT NULL, con_pos INTEGER NOT NULL, rssi REAL, PRIMARY KEY (hex, inizio)) WITHOUT ROWID""",
    """CREATE TABLE IF NOT EXISTS stazione_ore (
        ora INTEGER PRIMARY KEY, giri INTEGER NOT NULL, risposte INTEGER NOT NULL, velivoli INTEGER NOT NULL,
        con_pos INTEGER NOT NULL, insieme INTEGER NOT NULL, militari INTEGER NOT NULL, seguiti INTEGER NOT NULL,
        messaggi INTEGER, posizioni INTEGER, forti INTEGER, segnale REAL, rumore REAL)""",
    """CREATE TABLE IF NOT EXISTS stazione_celle (
        giorno INTEGER NOT NULL, lat INTEGER NOT NULL, lon INTEGER NOT NULL,
        passaggi INTEGER NOT NULL, quota_min INTEGER, PRIMARY KEY (giorno, lat, lon)) WITHOUT ROWID""",
    """CREATE TABLE IF NOT EXISTS stazione_campo (
        ora INTEGER NOT NULL, icao TEXT NOT NULL, velivoli INTEGER NOT NULL, quota_min INTEGER,
        PRIMARY KEY (ora, icao)) WITHOUT ROWID""",
)
STAZIONE_VISTO = 60                        # secondi: oltre, il ricevitore non lo sente piu'
STAZIONE_STATISTICHE = 900                 # ogni quanto leggere stats.json (che riassume 15 minuti)


class Stazione:
    def __init__(self, db_path: str, conf_path: str, campo: Optional[Campo] = None):
        self.db_path, self.conf_path, self.campo = db_path, conf_path, campo
        self.letta: Optional[float] = None
        self.url: Optional[str] = None
        self.voli: Dict[Tuple[str, int], list] = {}     # (hex, inizio del volo) -> [primo, ultimo, giri, con_pos, rssi]
        self.ultima_stat = 0.0
        self.attesa: List[tuple] = []                   # [(ora, riga dell'ora, celle, voli)] da scrivere
        self.azzera(None)

    def azzera(self, ora: Optional[int]) -> None:
        self.ora = ora
        self.giri = self.risposte = self.insieme = 0
        self.hex, self.pos, self.mil, self.seg = set(), set(), set(), set()
        self.celle: Dict[Tuple[int, int], list] = {}    # mezzo grado -> [velivoli, quota minima]
        self.stat: List[dict] = []
        self.bassi: List = [set(), None]                # velivoli nella zona del campo, quota minima

    def configura(self) -> bool:
        """Rilegge stazione.json se e' cambiato: nessun riavvio per accenderla o spegnerla."""
        try:
            m = os.path.getmtime(self.conf_path)
        except OSError:
            self.letta = self.url = None
            return False
        if m != self.letta:
            self.letta, self.url = m, None
            try:
                with open(self.conf_path, encoding="utf-8") as f:
                    url = str(json.load(f).get("url") or "").rstrip("/")
                if url.startswith(("http://", "https://")):
                    self.url = url
            except (OSError, ValueError, AttributeError) as e:
                print(f"[WARN] stazione.json non leggibile: {e}", file=sys.stderr, flush=True)
        return self.url is not None

    def leggi(self, nome: str) -> Optional[dict]:
        try:
            r = requests.get(f"{self.url}/data/{nome}", timeout=(2, 4), allow_redirects=False)
            r.raise_for_status()
            j = r.json()
            return j if isinstance(j, dict) else None
        except Exception:
            return None                                 # si vede da "falliti" in raccolta.json

    def osserva(self, adesso: float, militari: set, vivi: Dict[str, dict]) -> None:
        ora = int(adesso // 3600)
        if self.ora is not None and ora != self.ora:
            self.chiudi()
        if self.attesa:
            self.scrivi()
        if not self.configura():
            RACCOLTA["fonti"].pop("stazione", None)
            return
        self.ora = ora
        self.giri += 1
        j = self.leggi("aircraft.json")
        elenco = j.get("aircraft") if j else None
        # un file fermo (readsb morto, il web server no) non e' una risposta
        if not isinstance(elenco, list) or abs(adesso - (safe_float(j.get("now")) or 0)) > 300:
            segna_fonte("stazione", None)
            return
        # a differenza dell'elenco militare, un cielo vuoto qui e' una risposta buona
        segna_fonte("stazione", elenco or [{}])
        RACCOLTA["fonti"]["stazione"]["n"] = len(elenco)
        self.risposte += 1
        sentiti = 0
        for a in elenco:
            try:
                hx, visto = str(a.get("hex") or "").lower(), safe_float(a.get("seen"))
                if not hx or visto is None or visto > STAZIONE_VISTO:
                    continue
                self.uno(adesso, hx, a, militari, vivi)
                sentiti += 1
            except Exception:
                continue
        self.insieme = max(self.insieme, sentiti)
        if adesso - self.ultima_stat >= STAZIONE_STATISTICHE:
            s = (self.leggi("stats.json") or {}).get("last15min")
            if isinstance(s, dict):
                self.ultima_stat = adesso
                self.stat.append(s)

    def uno(self, adesso: float, hx: str, a: dict, militari: set, vivi: Dict[str, dict]) -> None:
        self.hex.add(hx)
        if hx in militari:
            self.mil.add(hx)
        lat, lon = safe_float(a.get("lat")), safe_float(a.get("lon"))
        sp = safe_float(a.get("seen_pos"))
        # le posizioni calcolate dalla rete (MLAT) o ritrasmesse non le abbiamo ricevute noi
        con_pos = (lat is not None and lon is not None and sp is not None and sp <= STAZIONE_VISTO
                   and str(a.get("type") or "").startswith("adsb") and "lat" not in (a.get("mlat") or []))
        if con_pos:
            self.pos.add(hx)
            c = self.celle.setdefault((math.floor(lat * 2), math.floor(lon * 2)), [set(), None])
            c[0].add(hx)
            q = safe_int(a.get("alt_baro"))
            if a.get("alt_baro") == "ground":
                q = 0
            if q is not None:
                c[1] = q if c[1] is None else min(c[1], q)
                ap = self.campo.ap if self.campo else None
                if ap and q - ap[6] <= CAMPO_QUOTA_FT and distanza_nm(lat, lon, ap[4], ap[5]) <= CAMPO_RAGGIO_NM:
                    self.bassi[0].add(hx)
                    self.bassi[1] = q if self.bassi[1] is None else min(self.bassi[1], q)
        volo = vivi.get(hx)
        if volo is None:
            return
        # indirizzo condiviso (000001...): vale solo se e' lo stesso velivolo
        if hx in HEX_CONDIVISI and str(a.get("flight") or "").strip().upper() != str(volo.get("cs") or "").upper():
            return
        self.seg.add(hx)
        t, rssi = int(adesso), safe_float(a.get("rssi"))
        v = self.voli.setdefault((hx, volo["i"]), [t, t, 0, 0, None])
        v[1] = t
        v[2] += 1
        v[3] += 1 if con_pos else 0
        if rssi is not None:
            v[4] = rssi if v[4] is None else max(v[4], rssi)

    def chiudi(self) -> None:
        """L'ora e' finita: i conteggi vanno su disco, tutti insieme."""
        if self.ora is None or not self.giri:
            return
        def somma(leggi):
            x = [v for v in (safe_int(leggi(s)) for s in self.stat) if v is not None]
            return sum(x) if x else None
        def media(leggi):
            x = [v for v in (safe_float(leggi(s)) for s in self.stat) if v is not None]
            return round(sum(x) / len(x), 1) if x else None
        locale = lambda s, k: (s.get("local") or {}).get(k)
        riga = (self.ora, self.giri, self.risposte, len(self.hex), len(self.pos), self.insieme, len(self.mil), len(self.seg),
                somma(lambda s: s.get("messages_valid", s.get("messages"))), somma(lambda s: s.get("position_count_total")),
                somma(lambda s: locale(s, "strong_signals")), media(lambda s: locale(s, "signal")), media(lambda s: locale(s, "noise")))
        self.attesa.append((riga, [(self.ora // 24, la, lo, len(v), q) for (la, lo), (v, q) in self.celle.items()],
                            [(h, i, *v) for (h, i), v in self.voli.items()],
                            [(self.ora, self.campo.ap[0], len(self.bassi[0]), self.bassi[1])] if self.bassi[0] and self.campo.ap else []))
        self.voli = {}
        self.azzera(None)

    def scrivi(self) -> None:
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                with conn:
                    for q in STAZIONE_SCHEMA:
                        conn.execute(q)
                    for riga, celle, voli, bassi in self.attesa:
                        # la stessa ora due volte (riavvio): i giri si sommano, i velivoli no
                        conn.execute("""INSERT INTO stazione_ore VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT (ora) DO UPDATE SET
                            giri = giri + excluded.giri, risposte = risposte + excluded.risposte,
                            velivoli = MAX(velivoli, excluded.velivoli), con_pos = MAX(con_pos, excluded.con_pos),
                            insieme = MAX(insieme, excluded.insieme), militari = MAX(militari, excluded.militari),
                            seguiti = MAX(seguiti, excluded.seguiti),
                            messaggi = COALESCE(messaggi + excluded.messaggi, messaggi, excluded.messaggi),
                            posizioni = COALESCE(posizioni + excluded.posizioni, posizioni, excluded.posizioni),
                            forti = COALESCE(forti + excluded.forti, forti, excluded.forti),
                            segnale = COALESCE(excluded.segnale, segnale), rumore = COALESCE(excluded.rumore, rumore)""", riga)
                        conn.executemany("""INSERT INTO stazione_celle VALUES (?,?,?,?,?) ON CONFLICT (giorno, lat, lon) DO UPDATE SET
                            passaggi = passaggi + excluded.passaggi,
                            quota_min = MIN(COALESCE(quota_min, excluded.quota_min), COALESCE(excluded.quota_min, quota_min))""", celle)
                        conn.executemany("""INSERT INTO stazione_voli VALUES (?,?,?,?,?,?,?) ON CONFLICT (hex, inizio) DO UPDATE SET
                            ultimo = excluded.ultimo, giri = giri + excluded.giri, con_pos = con_pos + excluded.con_pos,
                            rssi = MAX(COALESCE(rssi, excluded.rssi), COALESCE(excluded.rssi, rssi))""", voli)
                        conn.executemany("""INSERT INTO stazione_campo VALUES (?,?,?,?) ON CONFLICT (ora, icao) DO UPDATE SET
                            velivoli = MAX(velivoli, excluded.velivoli), quota_min = MIN(quota_min, excluded.quota_min)""", bassi)
            finally:
                conn.close()
            self.attesa = []
        except sqlite3.Error as e:
            print(f"[WARN] Dati della stazione non scritti, riprovo: {e}", file=sys.stderr, flush=True)

    def ferma(self) -> None:
        self.chiudi()
        if self.attesa:
            self.scrivi()


SCHEMI_IN_ATTESA = 500      # con il database fermo a lungo: i piu' recenti


def lancia_dopo(script: List[str]) -> None:
    """Gli script da eseguire dopo una registrazione, in ordine: la rarita'
    (update_rarity.php) e poi gli avvisi (alert_scan.php, incrementale con un
    checkpoint sul rowid), che usano la rarita' appena calcolata. Quello che
    stampano finisce nel giornale del servizio: tacciono se non c'e' nulla da dire."""
    for s in script:
        if not os.path.isfile(s):
            continue
        try:
            r = subprocess.run(["nice", "-n", "10", "php", s], capture_output=True, text=True, timeout=180)
            uscita = (r.stdout + r.stderr).strip()
            if r.returncode != 0:
                print(f"[WARN] {os.path.basename(s)}: uscita {r.returncode}: {uscita[:300]}", file=sys.stderr, flush=True)
            elif uscita:
                print(uscita[:500], flush=True)
        except Exception as e:
            print(f"[WARN] {os.path.basename(s)} non eseguito: {e}", file=sys.stderr, flush=True)


def main():
    qui = os.path.dirname(os.path.abspath(__file__))
    ap = argparse.ArgumentParser(description="Monitor ADS-B: voli militari e, a scelta, voli d'interesse")
    ap.add_argument("--interval", type=int, default=60)
    ap.add_argument("--db", type=str, default=percorso_dati("events.db"))
    ap.add_argument("--mil-cooldown", type=int, default=1800,
                    help="secondi di silenzio per hex dopo una registrazione")
    ap.add_argument("--polygons-file", type=str, default=os.path.join(qui, "polygons.json"))
    ap.add_argument("--dopo", type=str, default="update_rarity.php,alert_scan.php",
                    help="script PHP (nella cartella del logger) da lanciare dopo ogni registrazione, separati da virgole")
    ap.add_argument("--zone", type=str, default=ZONE_ITALIA,
                    help="zone del traffico generale per i voli d'interesse: lat,lon,NM separate da ';' (max 250 NM)")
    ap.add_argument("--interesse-ogni", type=int, default=1,
                    help="ogni quanti giri cercare i voli d'interesse (1 = a ogni giro)")
    ap.add_argument("--no-interesse", action="store_true",
                    help="mai il traffico generale, anche se ci sono regole d'interesse attive")
    ap.add_argument("--tracce-db", type=str, default=percorso_dati("tracce.db"))
    ap.add_argument("--tracce-scarico", type=int, default=3600,
                    help="secondi fra uno scarico e l'altro delle tracce finite su disco")
    ap.add_argument("--tracce-giorni", type=int, default=365,
                    help="giorni di tracce fitte da conservare (0 = sempre)")
    ap.add_argument("--no-tracce", action="store_true", help="niente tracce fitte: solo i contatti")
    ap.add_argument("--no-schemi", action="store_true",
                    help="niente riconoscimento di orbite, circuiti e ingressi nelle aree sorvegliate")
    args = ap.parse_args()
    zone = leggi_zone(args.zone)
    dopo = [os.path.join(qui, n.strip()) for n in args.dopo.split(",") if n.strip()]

    polygons = load_polygons_from_geojson(args.polygons_file) if args.polygons_file else []
    conn = apri_db(args.db)
    last_mil_alert: Dict[str, float] = ultimi_visti(conn, args.mil_cooldown)
    print(f"Monitor aerei militari — avvio {now_utc_str()}, database {args.db}, "
          f"{len(last_mil_alert)} hex in silenzio dagli ultimi {args.mil_cooldown // 60} minuti", flush=True)

    tracce = None if args.no_tracce else Tracce(args.tracce_db, percorso_ram(), args.tracce_scarico, args.tracce_giorni,
                                              Aeroporti.da_file(os.path.join(qui, "aeroporti.json")))
    if tracce:
        tracce.recupera_voli()

    # systemd ferma il servizio con SIGTERM: si esce dal ciclo e si scarica tutto
    def ferma(*_):
        raise KeyboardInterrupt
    signal.signal(signal.SIGTERM, ferma)

    gps = None if args.no_tracce else QualitaGps(args.tracce_db)
    campo = Campo(args.tracce_db, percorso_dati("campo.json"), tracce.aeroporti, percorso_ram()) if tracce else None
    stazione = None if args.no_tracce else Stazione(args.tracce_db, percorso_dati("stazione.json"), campo)
    try:
        ciclo(args, conn, polygons, zone, dopo, last_mil_alert, tracce, gps, stazione, campo)
    finally:
        if campo:
            campo.ferma()
        if stazione:
            stazione.ferma()
        if gps:
            gps.ferma()
        if tracce:
            tracce.scarica(time.time(), chiusura=True)
            tracce.salva_ram(time.time())


def ciclo(args, conn, polygons, zone, dopo, last_mil_alert, tracce, gps=None, stazione=None, campo=None):
    giro = 0
    ram = percorso_ram()
    RACCOLTA["avvio"] = int(time.time())
    watchlist = Watchlist()
    vigilanza = Vigilanza()
    while True:
        t0 = time.time()
        merged = fetch_military()
        aircraft: List[Aircraft] = []
        militari = set()
        for ac in merged:
            try:
                a = da_adsb(ac, True)
            except NonIcao:
                continue
            except Exception as e:
                malformato(ac, e)
                continue
            aircraft.append(a)
            militari.add(a.hex)

        # Voli d'interesse: solo con regole attive, e mai un contatto che il
        # giro militare ha gia' (o che adsb.fi marca militare: dbFlags bit 0)
        senza_zone = args.no_interesse or not zone
        regole = [] if senza_zone else regole_interesse(conn)
        if not senza_zone:
            watchlist.rileggi(conn)
        generale: List[dict] = []
        in_cerchio: Dict[str, dict] = {}        # voli riconosciuti in questo giro dalla Vigilanza
        if (regole or watchlist.gruppi) and not senza_zone and giro % max(1, args.interesse_ogni) == 0:
            generale = fetch_zone(zone)
            if gps:
                try:
                    gps.osserva(t0, generale)
                except Exception as e:      # un conteggio accessorio non deve fermare la raccolta
                    print(f"[WARN] Qualita' GPS: {e}", file=sys.stderr, flush=True)
            for ac in generale:
                # tutto il trattamento di un velivolo sta qui dentro: uno malformato si salta, e
                # non ferma la raccolta di tutti gli altri a ogni giro
                try:
                    flags = safe_int(ac.get("dbFlags")) or 0
                    if flags & 1:
                        # l'elenco dei militari non ha risposto: quelli che si vedono da qui sono
                        # comunque militari. Se ha risposto, li ha gia' lui
                        if not merged:
                            a = da_adsb(ac, True)
                            aircraft.append(a)
                            militari.add(a.hex)
                        continue
                    a = da_adsb(ac, False)
                    if not a.hex or a.hex in militari:
                        continue
                    # una regola scritta a mano vale prima della watchlist
                    a.interest = lista_interesse(a, regole) or watchlist.lista(a, flags)
                    if not a.interest and "comportamento" in watchlist.gruppi:
                        s = vigilanza.osserva(t0, a)
                        if s:
                            in_cerchio[a.hex] = s
                        if a.hex in vigilanza.segnalati:
                            a.interest = watchlist.gruppi["comportamento"]
                    if a.interest:
                        aircraft.append(a)
                except NonIcao:
                    continue
                except Exception as e:
                    malformato(ac, e)
            vigilanza.dimentica(t0)
            if watchlist.senza_hex:
                watchlist.impara(conn, aircraft)
        giro += 1

        dentro = {ac.hex for ac in aircraft
                  if not polygons or (ac.lat and ac.lon and in_any_polygon(ac.lat, ac.lon, polygons))}
        schemi_nuovi = False
        if tracce:
            # un volo riconosciuto adesso ha gia' un'ora di storia: la traccia parte da li'
            quando = now_utc_str()
            for hx in in_cerchio:
                if hx in dentro:
                    tracce.adotta(hx, vigilanza.punti[hx][:-1], watchlist.gruppi.get("comportamento"), in_cerchio[hx], quando)
            tracce.aggiorna(t0, aircraft, dentro, [] if args.no_schemi else aree_sorvegliate(conn))
            tracce.rilevati += [{"quando": quando, "hex": ac.hex, "callsign": ac.flight or None, "interest": ac.interest, **in_cerchio[ac.hex]}
                                for ac in aircraft if ac.hex in in_cerchio and ac.hex in dentro]
            if not args.no_schemi:
                # si riconoscono una volta per volo: quelli non scritti restano in lista (prima si perdevano)
                tracce.da_registrare = (tracce.da_registrare + tracce.rilevati)[-SCHEMI_IN_ATTESA:]
            if tracce.da_registrare:
                try:
                    registra_schemi(conn, tracce.da_registrare)
                    schemi_nuovi = True
                    print(f"{len(tracce.da_registrare)} schemi: " + ", ".join(
                        f"{s['hex']} {s['callsign'] or '-'} {s['tipo']}" + (f" «{s['zona']}»" if s['zona'] else "")
                        for s in tracce.da_registrare[:8]), flush=True)
                    tracce.da_registrare = []
                except sqlite3.Error as e:
                    print(f"[WARN] {len(tracce.da_registrare)} schemi non registrati, riprovo al prossimo giro: {e}", file=sys.stderr, flush=True)
            if tracce.durate and not tracce.da_registrare:      # la durata va su una riga gia' scritta
                try:
                    with conn:
                        conn.executemany("UPDATE schemi SET minuti = ? WHERE hex = ? AND rilevato_utc = ? AND tipo != 'area'",
                                         [(m, hx, q) for hx, q, m in tracce.durate])
                    tracce.durate = []
                except sqlite3.Error as e:
                    print(f"[WARN] Durata degli schemi non aggiornata: {e}", file=sys.stderr, flush=True)
            tracce.scarica(t0)
            tracce.salva_ram(t0)
            if campo:
                try:
                    campo.osserva(t0, merged + generale, militari, {a.hex: a.interest for a in aircraft if a.interest})
                except Exception as e:      # come sopra
                    print(f"[WARN] Campo: {e}", file=sys.stderr, flush=True)
            if stazione:
                try:
                    stazione.osserva(time.time(), militari, tracce.vivi)
                except Exception as e:      # un ausilio non deve fermare la raccolta
                    print(f"[WARN] Stazione: {e}", file=sys.stderr, flush=True)
        aircraft = [ac for ac in aircraft if ac.hex in dentro]

        now_str = now_utc_str()
        righe: List[dict] = []
        for ac in aircraft:
            now_ts = time.time()
            chiave = chiave_velivolo(ac.hex, ac.flight)
            squawk = (ac.squawk or "").strip()
            emergenza_nuova = squawk in SQUAWK_EMERGENZA and ULTIMO_SQUAWK.get(chiave) != squawk
            if not ac.hex or (now_ts - last_mil_alert.get(chiave, 0) < args.mil_cooldown and not emergenza_nuova):
                continue
            # None solo per i valori assenti: quota 0 ft e velocita' 0 kt sono validi
            righe.append({
                "first_seen_utc": now_str, "hex": ac.hex,
                "callsign": ac.flight, "reg": ac.reg or "",
                "model_t": ac.model_t or "",
                "lat": ac.lat, "lon": ac.lon,
                "alt_ft": ac.alt_baro, "gs_kt": ac.gs,
                "squawk": ac.squawk or "",
                "ground": None if ac.ground is None else str(ac.ground),
                "category": ac.category or "",
                "interest": ac.interest,
                "track": ac.track,
            })
            last_mil_alert[chiave] = now_ts
            ULTIMO_SQUAWK[chiave] = squawk

        if righe:
            try:
                nuovi = registra(conn, righe)
                RACCOLTA["db_errore"] = None
                if nuovi:
                    print(f"{nuovi} contatti registrati: " + ", ".join(f"{r['hex']} {r['callsign'] or '-'}" + (f" [{r['interest']}]" if r.get("interest") else "") for r in righe[:8])
                          + (" …" if len(righe) > 8 else ""), flush=True)
                    lancia_dopo(dopo)
                    schemi_nuovi = False        # gli avvisi li ha gia' guardati questo lancio
            except sqlite3.Error as e:
                conn.rollback()
                RACCOLTA["db_errore"] = RACCOLTA["db_errore"] or int(time.time())
                # non persi: tolti dal silenzio, si ritentano al giro successivo
                for r in righe:
                    last_mil_alert.pop(chiave_velivolo(r["hex"], r["callsign"]), None)
                    ULTIMO_SQUAWK.pop(chiave_velivolo(r["hex"], r["callsign"]), None)
                print(f"[WARN] Scrittura su database fallita, riprovo al prossimo giro: {e}", file=sys.stderr, flush=True)

        if schemi_nuovi:
            lancia_dopo(dopo)                   # uno schema senza contatti nuovi: l'avviso parte lo stesso

        # pulizia: hex in silenzio scaduti, perche' il dizionario non cresca senza fine
        soglia = time.time() - args.mil_cooldown
        for hx in [h for h, t in last_mil_alert.items() if t < soglia]:
            del last_mil_alert[hx]
            ULTIMO_SQUAWK.pop(hx, None)

        salva_raccolta(ram)
        attendi(campo, t0 + args.interval)


def attendi(campo: Optional[Campo], fino: float) -> None:
    """Il sonno fra un giro e l'altro; a passi brevi se sul campo c'e' qualcuno da seguire."""
    time.sleep(min(1, max(0.0, fino - time.time())) or 1)
    while (resto := fino - time.time()) > 0:
        if campo and resto > CAMPO_FITTO + 5 and campo.occupato(time.time()):
            time.sleep(CAMPO_FITTO)
            campo.giro_fitto(time.time())
        else:
            time.sleep(resto)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass
