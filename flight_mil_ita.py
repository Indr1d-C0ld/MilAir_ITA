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


def segna_fonte(cosa: str, contatti: Optional[List[dict]]) -> None:
    f = RACCOLTA["fonti"].setdefault(cosa, {"ok": None, "falliti": 0, "n": 0})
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


def fetch_adsb(url: str, cosa: str) -> Optional[List[dict]]:
    """Una richiesta ad adsb.fi, con l'esito segnato nello stato della raccolta."""
    contatti = _fetch_adsb(url, cosa)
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
        for ac in fetch_adsb(API_ZONA.format(lat=lat, lon=lon, nm=nm), "zona") or []:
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


def da_adsb(ac: dict, is_mil: bool) -> "Aircraft":
    """Un contatto come lo da' adsb.fi (formato readsb) -> Aircraft.

    Solleva ValueError per un indirizzo che non e' ICAO (TIS-B/ADS-R con il
    prefisso «~», valori non esadecimali): i chiamanti saltano il contatto.
    """
    hx = str(ac.get("hex") or "").strip().lower()
    if not HEX_RE.match(hx):
        raise ValueError(f"hex non ICAO: {hx!r}")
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
        (ac.get("flight") or "").strip(),
        safe_float(ac.get("lat")),
        safe_float(ac.get("lon")),
        safe_int(ac.get("alt_baro")),
        safe_float(ac.get("gs")),
        safe_float(ac.get("seen_pos_timestamp") or ac.get("seen_timestamp")),
        (ac.get("r") or ac.get("reg") or "").strip() or None,
        str(ac.get("squawk")).strip() if ac.get("squawk") else None,
        on_ground,
        (ac.get("desc") or None),
        (ac.get("t") or None),
        (ac.get("category") or None),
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
        self.rilevati: List[dict] = []      # schemi riconosciuti in questo giro, da registrare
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
)
STAZIONE_VISTO = 60                        # secondi: oltre, il ricevitore non lo sente piu'
STAZIONE_STATISTICHE = 900                 # ogni quanto leggere stats.json (che riassume 15 minuti)


class Stazione:
    def __init__(self, db_path: str, conf_path: str):
        self.db_path, self.conf_path = db_path, conf_path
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
                            [(h, i, *v) for (h, i), v in self.voli.items()]))
        self.voli = {}
        self.azzera(None)

    def scrivi(self) -> None:
        try:
            conn = sqlite3.connect(self.db_path, timeout=30)
            try:
                with conn:
                    for q in STAZIONE_SCHEMA:
                        conn.execute(q)
                    for riga, celle, voli in self.attesa:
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
            finally:
                conn.close()
            self.attesa = []
        except sqlite3.Error as e:
            print(f"[WARN] Dati della stazione non scritti, riprovo: {e}", file=sys.stderr, flush=True)

    def ferma(self) -> None:
        self.chiudi()
        if self.attesa:
            self.scrivi()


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
    stazione = None if args.no_tracce else Stazione(args.tracce_db, percorso_dati("stazione.json"))
    try:
        ciclo(args, conn, polygons, zone, dopo, last_mil_alert, tracce, gps, stazione)
    finally:
        if stazione:
            stazione.ferma()
        if gps:
            gps.ferma()
        if tracce:
            tracce.scarica(time.time(), chiusura=True)
            tracce.salva_ram(time.time())


def ciclo(args, conn, polygons, zone, dopo, last_mil_alert, tracce, gps=None, stazione=None):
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
            except Exception:
                continue
            aircraft.append(a)
            militari.add(a.hex)

        # Voli d'interesse: solo con regole attive, e mai un contatto che il
        # giro militare ha gia' (o che adsb.fi marca militare: dbFlags bit 0)
        senza_zone = args.no_interesse or not zone
        regole = [] if senza_zone else regole_interesse(conn)
        if not senza_zone:
            watchlist.rileggi(conn)
        in_cerchio: Dict[str, dict] = {}        # voli riconosciuti in questo giro dalla Vigilanza
        if (regole or watchlist.gruppi) and not senza_zone and giro % max(1, args.interesse_ogni) == 0:
            generale = fetch_zone(zone)
            if gps:
                try:
                    gps.osserva(t0, generale)
                except Exception as e:      # un conteggio accessorio non deve fermare la raccolta
                    print(f"[WARN] Qualita' GPS: {e}", file=sys.stderr, flush=True)
            for ac in generale:
                try:
                    if safe_int(ac.get("dbFlags")) and safe_int(ac.get("dbFlags")) & 1:
                        continue
                    a = da_adsb(ac, False)
                except Exception:
                    continue
                if not a.hex or a.hex in militari:
                    continue
                # una regola scritta a mano vale prima della watchlist
                a.interest = lista_interesse(a, regole) or watchlist.lista(a, safe_int(ac.get("dbFlags")) or 0)
                if not a.interest and "comportamento" in watchlist.gruppi:
                    s = vigilanza.osserva(t0, a)
                    if s:
                        in_cerchio[a.hex] = s
                    if a.hex in vigilanza.segnalati:
                        a.interest = watchlist.gruppi["comportamento"]
                if a.interest:
                    aircraft.append(a)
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
            if tracce.rilevati and not args.no_schemi:
                try:
                    registra_schemi(conn, tracce.rilevati)
                    schemi_nuovi = True
                    print(f"{len(tracce.rilevati)} schemi: " + ", ".join(
                        f"{s['hex']} {s['callsign'] or '-'} {s['tipo']}" + (f" «{s['zona']}»" if s['zona'] else "")
                        for s in tracce.rilevati[:8]), flush=True)
                except sqlite3.Error as e:
                    print(f"[WARN] Schemi non registrati: {e}", file=sys.stderr, flush=True)
            if tracce.durate:
                try:
                    with conn:
                        conn.executemany("UPDATE schemi SET minuti = ? WHERE hex = ? AND rilevato_utc = ? AND tipo != 'area'",
                                         [(m, hx, q) for hx, q, m in tracce.durate])
                    tracce.durate = []
                except sqlite3.Error as e:
                    print(f"[WARN] Durata degli schemi non aggiornata: {e}", file=sys.stderr, flush=True)
            tracce.scarica(t0)
            tracce.salva_ram(t0)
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
        time.sleep(max(1, int(round(args.interval - (time.time() - t0)))))


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass
