"""Test del logger (flight_mil_ita.py): solo funzioni pure, nessuna rete e nessun database reale.

    python3 -m unittest discover -s tests -v

Coprono i punti dove un errore falsa i dati senza farsi notare: conversione dei
contatti, indirizzi condivisi, regole, poligoni, serie di giorni e riconoscimento
degli schemi di volo (orbite, circuiti, rilievi a pettine, voli in cerchio).
"""
import json
import math
import os
import shutil
import sys
import sqlite3
import tempfile
import unittest
import zlib

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import flight_mil_ita as f  # noqa: E402

L0, O0 = 42.0, 12.0
T0 = 1797900000


def nm(dx, dy, lat0=L0, lon0=O0):
    """Spostamento in NM (est, nord) -> lat, lon."""
    return lat0 + dy / 60.0, lon0 + dx / (60.0 * math.cos(math.radians(lat0)))


def punto(t, lat, lon, alt=15000, gs=250, prua=90):
    return [t, lat, lon, alt, gs, prua]


def orbita(minuti, r=5.0, vel=250, transito=0, t0=1_000_000):
    """Transito verso est, poi giri di raggio r: un punto al minuto."""
    punti = []
    for m in range(transito + minuti):
        if m < transito:
            lat, lon = nm(-(transito - m) * vel / 60.0 - r, 0); prua = 90
        else:
            a = (m - transito) * (vel / 60.0) / r
            lat, lon = nm(-r * math.cos(a), r * math.sin(a)); prua = math.degrees(-a) % 360
        punti.append(punto(t0 + m * 60, lat, lon, gs=vel, prua=prua))
    return punti


def pettine(righe=12, lungh=10.0, passo=1.0, vel=150, t0=1_000_000):
    punti, t, y = [], t0, 0.0
    for k in range(righe):
        verso = 1 if k % 2 == 0 else -1
        for i in range(int(lungh / (vel / 60.0)) + 1):
            x = i * vel / 60.0 if verso == 1 else lungh - i * vel / 60.0
            lat, lon = nm(x, y); punti.append(punto(t, lat, lon, alt=8000, gs=vel, prua=90 if verso == 1 else 270)); t += 60
        y += passo
        lat, lon = nm(lungh if verso == 1 else 0, y); punti.append(punto(t, lat, lon, alt=8000, gs=vel, prua=0)); t += 60
    return punti


class Contatti(unittest.TestCase):
    def test_hex_non_icao_scartati(self):
        for hx in ("~3c4dd8", "zzzzzz", "", "3c4dd"):
            with self.assertRaises(ValueError):
                f.da_adsb({"hex": hx}, True)

    def test_indirizzo_condiviso_registrato(self):
        a = f.da_adsb({"hex": "000001", "flight": "IEI1576 ", "lat": 41.9, "lon": 12.5}, True)
        self.assertEqual((a.hex, a.flight), ("000001", "IEI1576"))

    def test_hex_numerico_e_maiuscolo(self):
        self.assertEqual(f.da_adsb({"hex": 123456}, True).hex, "123456")
        self.assertEqual(f.da_adsb({"hex": "3C4DD8"}, True).hex, "3c4dd8")

    def test_infiniti_scartati(self):
        self.assertIsNone(f.safe_float("1e999"))
        self.assertIsNone(f.safe_float("nan"))
        self.assertEqual(f.safe_float("12.5"), 12.5)
        a = f.da_adsb({"hex": "3c4dd8", "gs": 1e999, "alt_baro": "ground"}, True)
        self.assertIsNone(a.gs)
        self.assertTrue(a.ground)

    def test_nominativi_insoliti_conservati(self):
        # nessun nominativo e' spazzatura: «paravento» o tattici si registrano come arrivano
        for cs in ("@@@@@@@@", "00000000", "MM 55078"):
            self.assertEqual(f.da_adsb({"hex": "3c4dd8", "flight": cs}, True).flight, cs.strip())

    def test_campi_di_testo_di_un_altro_tipo(self):
        # mai visto, ma un «category» numerico fermava il servizio a ogni giro
        a = f.da_adsb({"hex": "3c4dd8", "category": 3, "t": 747, "desc": ["x"], "flight": 1234, "r": {}, "reg": " MM1 ", "squawk": 7700}, True)
        self.assertEqual((a.category, a.model_t, a.model_desc, a.flight, a.reg, a.squawk), ("3", "747", None, "1234", "MM1", "7700"))
        self.assertIsNone(f.da_adsb({"hex": "3c4dd8", "category": True}, True).category)

    def test_chiave_velivolo(self):
        self.assertEqual(f.chiave_velivolo("000001", "RIVA10"), "000001/RIVA10")
        self.assertEqual(f.chiave_velivolo("33ffea", "IAM4619"), "33ffea")


class Regole(unittest.TestCase):
    def test_prefisso_jolly_intervallo(self):
        self.assertTrue(f.pattern_match("IAM1495", "IAM"))
        self.assertTrue(f.pattern_match("vegas44", "VEGA*"))
        self.assertFalse(f.pattern_match("XVEGA1", "VEGA*"))
        self.assertTrue(f.pattern_match("33FF01", "330000 - 33FFFF"))
        self.assertFalse(f.pattern_match("340000", "330000 - 33FFFF"))


    def test_campo_vuoto_fuori_dagli_intervalli(self):
        self.assertFalse(f.pattern_match("", "0 - 9"))
        self.assertFalse(f.pattern_match(None, "0000 - 0777"))


class Archivio(unittest.TestCase):
    def setUp(self):
        self.d = tempfile.TemporaryDirectory()
        self.c = f.apri_db(os.path.join(self.d.name, "events.db"))

    def tearDown(self):
        self.c.close(); self.d.cleanup()

    def riga(self, ts, hx, cs, reg=""):
        return {"first_seen_utc": ts, "hex": hx, "callsign": cs, "reg": reg, "model_t": "", "lat": 42.0, "lon": 12.0, "alt_ft": 1000,
                "gs_kt": 100, "squawk": "", "ground": "False", "category": "", "interest": None, "track": 90}

    def test_nominativo_noto_conservato_ma_non_sugli_indirizzi_condivisi(self):
        for hx, atteso in (("33ffea", ("IAM1", "MM1")), ("000001", (None, None))):
            f.registra(self.c, [self.riga("2026-12-20 10:00:00 UTC", hx, "IAM1", "MM1")])
            f.registra(self.c, [self.riga("2026-12-20 11:00:00 UTC", hx, "")])
            self.assertEqual(self.c.execute("SELECT callsign, reg FROM aircraft WHERE hex=?", (hx,)).fetchone(), atteso)

    def test_profilo_malformato_non_ferma_la_raccolta(self):
        buono = '{"type":"Polygon","coordinates":[[[11,41],[13,41],[13,43],[11,43],[11,41]]]}'
        self.c.execute("CREATE TABLE geo_profiles (id INTEGER PRIMARY KEY, name TEXT, geojson TEXT, alert INTEGER)")
        for g in ('{"type":"Polygon","coordinates":[[[13]]]}', '{"type":"FeatureCollection","features":[null]}', "non json", buono):
            self.c.execute("INSERT INTO geo_profiles (name, geojson, alert) VALUES ('x', ?, 1)", (g,))
        self.assertEqual(len(f.aree_sorvegliate(self.c)), 1)


class BasiERotte(unittest.TestCase):
    A = f.Aeroporti([["AAAA", "Uno", "", "IT", 42.0, 12.0, 100, "M"], ["BBBB", "Due", "", "IT", 42.0, 13.0, 0, "G"],
                     ["PPPP", "Pista piccola", "", "IT", 42.02, 12.0, 100, "P"]])

    def test_certo_probabile_e_niente(self):
        t = self.A.trova
        self.assertEqual(t([0, 42.0, 12.01, 600, 90, 90], True), ("AAAA", 1))
        self.assertEqual(t([0, 42.0, 12.01, None, 10, None], False), ("AAAA", 1))     # a terra
        self.assertEqual(t([0, 42.0, 12.9, 2000, 140, 90], True), ("BBBB", 0))        # in avvicinamento
        self.assertEqual(t([0, 42.0, 12.9, 2000, 140, 270], True), (None, None))      # se ne allontana...
        self.assertEqual(t([0, 42.0, 12.9, 2000, 140, 270], False), ("BBBB", 0))      # ... quindi ne e' partito
        self.assertEqual(t([0, 42.0, 12.01, 9000, 300, 90], True), (None, None))      # passa alto
        self.assertEqual(t([0, 43.5, 12.0, 600, 90, 90], True), (None, None))         # nessuna pista vicina

    def test_a_terra_non_e_un_volo(self):
        self.assertEqual(self.A.volo("33ffea", 0, None, [[0, 42.0, 12.0, None, 5, 0], [60, 42.0, 12.01, None, 12, 0]])[4:], (None, None, None, None, 0))

    def test_scarico_e_recupero(self):
        with tempfile.TemporaryDirectory() as d:
            db = os.path.join(d, "t.db")
            p = [[0, 42.0, 12.0, 300, 90, 90], [600, 42.0, 12.5, 9000, 250, 90], [1200, 42.0, 13.0, 200, 90, 90]]
            t = f.Tracce(db, None, 0, 365, self.A)
            t.chiuse = [{"hex": "33ffea", "i": 0, "int": None, "p": p, "c": 0}]
            t.scarica(1300.0)
            c = sqlite3.connect(db)
            atteso = [("33ffea", 0, 1200, None, "AAAA", 1, "BBBB", 1, 1)]
            self.assertEqual(c.execute("SELECT * FROM voli").fetchall(), atteso)
            c.execute("DELETE FROM voli"); c.commit()
            self.assertEqual((t.recupera_voli(), t.recupera_voli()), (1, 0))          # una volta sola
            self.assertEqual(c.execute("SELECT * FROM voli").fetchall(), atteso)
            c.close()

    def test_elenco_degli_aeroporti(self):
        a = f.Aeroporti.da_file(os.path.join(os.path.dirname(f.__file__), "aeroporti.json"))
        self.assertEqual(a.trova([0, 41.654, 12.445, None, 0, None], True), ("LIRE", 1))


class Gps(unittest.TestCase):
    @staticmethod
    def ac(hx, nic=8, nacp=9, **altro):
        return {"hex": hx, "type": "adsb_icao", "version": 2, "category": "A3", "lat": 44.5, "lon": -1.5, "alt_baro": 30000, "nic": nic, "nac_p": nacp, **altro}

    def test_testimoni(self):
        m = f.QualitaGps.misura
        self.assertEqual(m(self.ac("a")), (44.5, -1.5, False))
        self.assertTrue(m(self.ac("a", nic=6))[2])
        self.assertTrue(m(self.ac("a", nacp=7))[2])
        for no in ({"type": "mlat"}, {"version": 0}, {"category": "A1"}, {"alt_baro": "ground"}, {"lat": None}, {"nic": None}, {"seen_pos": 90}):
            self.assertIsNone(m(self.ac("a", **no)), no)

    def test_conteggi_e_scrittura(self):
        with tempfile.TemporaryDirectory() as d:
            db = os.path.join(d, "t.db")
            g = f.QualitaGps(db)
            for i in range(4):              # a buono; b lo perde; c arriva gia' degradato; d un solo giro scarso
                g.osserva(7200 + i * 60, [self.ac("a"), self.ac("b", nic=8 if i < 2 else 0), self.ac("c", nacp=0), self.ac("d", nic=0 if i == 1 else 8)])
            g.osserva(10800, [self.ac("a")])
            c = sqlite3.connect(db)
            self.assertEqual(c.execute("SELECT * FROM gps").fetchall(), [(2, 44, -2, 4, 2, 1)])
            g.ferma()
            h = f.QualitaGps(db)            # riavvio nella stessa ora: niente doppi conteggi
            h.osserva(10900, [self.ac("a")]); h.ferma()
            self.assertEqual(c.execute("SELECT * FROM gps WHERE ora = 3").fetchall(), [(3, 44, -2, 1, 0, 0)])
            c.close()


class Geometria(unittest.TestCase):
    def test_punto_nel_poligono(self):
        quadrato = [[11.0, 41.0], [13.0, 41.0], [13.0, 43.0], [11.0, 43.0], [11.0, 41.0]]
        self.assertTrue(f.point_in_ring((12.0, 42.0), quadrato))
        self.assertFalse(f.point_in_ring((14.0, 42.0), quadrato))

    def test_distanza(self):
        self.assertAlmostEqual(f.distanza_nm(42.0, 12.0, 43.0, 12.0), 60.0, delta=0.5)

    def test_serie_massima(self):
        self.assertEqual(f.serie_massima(["2026-12-01", "2026-12-02", "2026-12-04", "2026-12-05", "2026-12-06"]), 3)
        self.assertEqual(f.serie_massima([]), 0)


class Schemi(unittest.TestCase):
    def riconosci(self, punti, militare=True):
        for i in range(1, len(punti) + 1):            # incrementale, come nel logger
            o = f.Tracce.orbita(punti[:i], militare)
            if o:
                return o
        return None

    def test_orbite_strette_dopo_un_transito(self):
        o = self.riconosci(orbita(23, transito=20))
        self.assertIsNotNone(o)
        self.assertEqual(o["tipo"], "orbita")
        self.assertLess(o["raggio"], 7)

    def test_volo_dritto_niente(self):
        punti = [punto(1_000_000 + m * 60, *nm(m * 250 / 60.0, 0)) for m in range(60)]
        self.assertIsNone(self.riconosci(punti))

    def test_quota_bassa_militare_niente(self):
        punti = [p[:3] + [1500] + p[4:] for p in orbita(30)]
        self.assertIsNone(self.riconosci(punti, militare=True))

    def test_pettine(self):
        self.assertTrue(f.Vigilanza.pettine(pettine()))
        self.assertFalse(f.Vigilanza.pettine(orbita(60)))

    def test_pettine_con_transito_davanti(self):
        transito = [punto(999_000 + m * 60, *nm(-30 + m * 2, -5), prua=45) for m in range(15)]
        self.assertTrue(f.Vigilanza.pettine(transito + pettine()))

    def test_durata_a_volo_finito(self):
        with tempfile.TemporaryDirectory() as d:
            t = f.Tracce(os.path.join(d, "t.db"), None, 3600, 365)
            for m, p in enumerate(orbita(180, transito=10)):
                ac = f.da_adsb({"hex": "33ffea", "flight": "TEST1", "lat": p[1], "lon": p[2], "alt_baro": 15000,
                                "gs": 250, "track": p[5], "seen_pos": 1}, True)
                t.aggiorna(1_000_000 + m * 60, [ac], {"33ffea"})
            t.aggiorna(1_000_000 + 190 * 60 + 700, [], set())
            self.assertEqual(len(t.durate), 1)
            self.assertGreaterEqual(t.durate[0][2], 170)

    def test_durata_dei_voli_in_cerchio(self):
        with tempfile.TemporaryDirectory() as d:
            t = f.Tracce(os.path.join(d, "t.db"), None, 3600, 365)
            p = orbita(60)
            t.adotta("300100", p, "Voli in cerchio", {"lat": L0, "lon": O0, "raggio": 5.0, "minuti": 59}, "2026-12-20 10:00:00 UTC")
            t.vivi["300100"]["p"] = orbita(150)
            t.durata("300100", t.vivi["300100"])
            self.assertEqual(t.durate, [("300100", "2026-12-20 10:00:00 UTC", 149)])

    def test_traccia_spezzata_al_cambio_di_nominativo(self):
        with tempfile.TemporaryDirectory() as d:
            t = f.Tracce(os.path.join(d, "t.db"), None, 3600, 365)
            ac = lambda cs, m: f.da_adsb({"hex": "000001", "flight": cs, "lat": 43.7 + m / 100, "lon": 10.5,
                                          "alt_baro": 2000, "gs": 100, "seen_pos": 1}, True)
            for m, cs in enumerate(["RIVA10", "RIVA10", "TIGER02", "TIGER02"]):
                t.aggiorna(1000 + m * 60, [ac(cs, m)], {"000001"})
            self.assertEqual(t.vivi["000001"]["cs"], "TIGER02")
            self.assertEqual([c["cs"] for c in t.chiuse], ["RIVA10"])


class VoliInCerchio(unittest.TestCase):
    def cerchio(self, alt=6000, cat="A1", minuti=65):
        v = f.Vigilanza()
        s = None
        for m, p in enumerate(orbita(minuti, r=4.0, vel=120)):
            ac = f.Aircraft(hex="4d207a", flight="TEST", lat=p[1], lon=p[2], alt_baro=alt, gs=120, ts=None, reg=None,
                            squawk=None, ground=False, model_desc=None, model_t=None, category=cat, is_mil=False,
                            interest=None, track=p[5], seen_pos=1)
            s = v.osserva(1_000_000 + m * 60, ac) or s
        return s

    def test_riconosciuto(self):
        s = self.cerchio()
        self.assertIsNotNone(s)
        self.assertNotIn("nota", s)

    def test_attesa_e_volo_scuola_registrati_con_nota(self):
        # nessun dato si perde: si riconoscono comunque, con una nota
        self.assertIn("attesa", self.cerchio(cat="A3")["nota"])
        self.assertIn("scuola", self.cerchio(alt=1700)["nota"])


class StatoRaccolta(unittest.TestCase):
    def setUp(self):
        f.RACCOLTA.update(avvio=0, fonti={}, db_errore=None)
        self.vero = f._fetch_adsb

    def tearDown(self):
        f._fetch_adsb = self.vero

    def test_guasto_e_risposta_vuota_non_sono_successi(self):
        f._fetch_adsb = lambda url, cosa: [{"hex": "300001"}]
        self.assertEqual(len(f.fetch_military()), 1)
        ok = f.RACCOLTA["fonti"]["militare"]["ok"]
        self.assertTrue(ok)
        for risposta in (None, []):
            f._fetch_adsb = lambda url, cosa: risposta
            self.assertEqual(f.fetch_military(), [])
        self.assertEqual(f.RACCOLTA["fonti"]["militare"], {"ok": ok, "falliti": 2, "n": 0})

    def test_file_in_ram(self):
        with tempfile.TemporaryDirectory() as d:
            f.segna_fonte("militare", [{}])
            f.salva_raccolta(d)
            with open(os.path.join(d, "raccolta.json"), encoding="utf-8") as h:
                j = json.load(h)
            self.assertEqual(os.listdir(d), ["raccolta.json"])
            self.assertEqual(j["fonti"]["militare"]["n"], 1)
            self.assertGreater(j["agg"], 0)
        f.salva_raccolta(None)


    def test_un_cerchio_muto_si_vede(self):
        risposte = {"1": [{"hex": "300001"}], "2": None}
        f._fetch_adsb = lambda url, cosa: risposte[url.split("/lat/")[1][0]] if "/lat/" in url else []
        for _ in range(3):
            self.assertEqual(len(f.fetch_zone([(1.0, 9.0, 50), (2.0, 9.0, 50)])), 1)
        zona = f.RACCOLTA["fonti"]["zona"]
        self.assertEqual((zona["ok"], zona["falliti"], zona["n"]), (None, 3, 1))
        self.assertEqual([z["falliti"] for z in f.RACCOLTA["zone"].values()], [0, 3])
        risposte["2"] = [{"hex": "300002"}]
        f.fetch_zone([(1.0, 9.0, 50), (2.0, 9.0, 50)])
        self.assertEqual((f.RACCOLTA["fonti"]["zona"]["falliti"], f.RACCOLTA["fonti"]["zona"]["n"]), (0, 2))


class Ciclo(unittest.TestCase):
    """Il giro intero della raccolta, con una fonte finta: che cosa si registra e che cosa resta da ritentare."""

    def setUp(self):
        self.d = tempfile.mkdtemp()
        self.db = os.path.join(self.d, "events.db")
        self.conn = f.apri_db(self.db)
        self.conn.execute("INSERT INTO watchlist_gruppi (gruppo, label, natura, colore, enabled) VALUES ('comportamento', 'Voli in cerchio', 'x', '#fff', 1)")
        self.conn.commit()
        self.veri = {n: getattr(f, n) for n in ("_fetch_adsb", "attendi", "registra_schemi", "percorso_ram")}
        self.orbita, self.osserva = f.Tracce.orbita, f.Vigilanza.osserva
        f.percorso_ram = lambda: self.d
        f.RACCOLTA.clear(); f.RACCOLTA.update(avvio=0, fonti={}, db_errore=None)
        f.ULTIMO_SQUAWK.clear(); f.MALFORMATI.clear()
        self.tracce = f.Tracce(os.path.join(self.d, "tracce.db"), None, 3600, 0)

    def tearDown(self):
        for n, v in self.veri.items():
            setattr(f, n, v)
        f.Tracce.orbita, f.Vigilanza.osserva = staticmethod(self.orbita), self.osserva
        self.conn.close(); shutil.rmtree(self.d)
        f.RACCOLTA.clear(); f.RACCOLTA.update(avvio=0, fonti={}, db_errore=None)

    def gira(self, *giri):
        """Un giro per ogni (militari, traffico generale); None = la fonte non risponde."""
        resto = list(giri)
        f._fetch_adsb = lambda url, cosa: resto[0][0 if cosa == "militare" else 1]

        def attendi(campo, fino):
            resto.pop(0)
            if not resto:
                raise KeyboardInterrupt
        f.attendi = attendi
        args = f.argparse.Namespace(no_interesse=False, interesse_ogni=1, no_schemi=False, mil_cooldown=1800, interval=60)
        with self.assertRaises(KeyboardInterrupt):
            f.ciclo(args, self.conn, [], [(42.0, 12.0, 250)], [], {}, self.tracce)

    @staticmethod
    def ac(hx, cs, **altro):
        return {"hex": hx, "flight": cs, "lat": 42.0, "lon": 12.0, "alt_baro": 9000, "gs": 200, "track": 90, "seen_pos": 0, **altro}

    def registrati(self):
        return sorted(r[0] for r in self.conn.execute("SELECT hex FROM events"))

    def test_un_contatto_malformato_non_ferma_gli_altri(self):
        vera = self.osserva

        def osserva(v, t, a):
            if a.hex == "300001":
                raise TypeError("dato impossibile")
            return vera(v, t, a)
        f.Vigilanza.osserva = osserva
        self.conn.execute("INSERT INTO watchlist (hex, gruppo, origine) VALUES ('300003', 'comportamento', 'curata')"); self.conn.commit()
        self.gira(([self.ac("33ffea", "IAM1", category=7), {"hex": "33ffeb", "lat": {}, "flight": []}],
                   [self.ac("300001", "ROTTO"), self.ac("300002", "NUM", category=3), self.ac("~30000", "TISB"), self.ac("300003", "SEGUITO")]))
        self.assertEqual(self.registrati(), ["300003", "33ffea", "33ffeb"])
        self.assertEqual(f.MALFORMATI, {"300001"})

    def test_militari_dai_cerchi_se_il_loro_elenco_tace(self):
        zona = [self.ac("33ffea", "IAM1", dbFlags=1), self.ac("300002", "CIVILE")]
        self.gira(([self.ac("33aaaa", "ALTRO")], zona))
        self.assertEqual(self.registrati(), ["33aaaa"])        # l'elenco risponde: vale lui
        self.gira((None, zona))
        self.assertEqual(self.registrati(), ["33aaaa", "33ffea"])
        self.assertIsNone(self.conn.execute("SELECT interest FROM events WHERE hex = '33ffea'").fetchone()[0])

    def test_schemi_non_scritti_si_ritentano(self):
        f.Tracce.orbita = staticmethod(lambda punti, militare: {"tipo": "orbita", "lat": 42.0, "lon": 12.0, "raggio": 3.0, "minuti": 15, "quota": 9000, "zona": None})
        vera, prove = self.veri["registra_schemi"], []

        def registra(conn, schemi):
            prove.append(len(schemi))
            if len(prove) < 3:
                raise sqlite3.OperationalError("database is locked")
            vera(conn, schemi)
        f.registra_schemi = registra
        self.tracce.durate = [("33ffea", "x", 99)]
        giro = ([self.ac("33ffea", "IAM1")], [])
        self.gira(giro, giro)
        self.assertEqual((prove, len(self.tracce.da_registrare), len(self.tracce.durate)), ([1, 1], 1, 1))
        self.gira(giro, giro)
        self.assertEqual((prove, self.tracce.da_registrare, self.tracce.durate), ([1, 1, 1], [], []))
        self.assertEqual([tuple(r) for r in self.conn.execute("SELECT hex, callsign, tipo FROM schemi")], [("33ffea", "IAM1", "orbita")])


class StazioneDiCasa(unittest.TestCase):
    T = 1_800_000_000 - 1_800_000_000 % 3600 + 60

    def prepara(self, d, conf='{"url": "http://stazione.test/tar1090/"}'):
        f.RACCOLTA.update(avvio=0, fonti={}, db_errore=None)
        if conf is not None:
            with open(os.path.join(d, "stazione.json"), "w") as h:
                h.write(conf)
        s = f.Stazione(os.path.join(d, "t.db"), os.path.join(d, "stazione.json"))
        self.cielo, self.eta = [], 0
        s.leggi = lambda n: ({"now": self.adesso - self.eta, "aircraft": self.cielo} if n == "aircraft.json" else
                             {"last15min": {"messages_valid": 900, "position_count_total": 90,
                                            "local": {"signal": -7.0, "noise": -23.0, "strong_signals": 9}}})
        return s

    def giro(self, s, m, mil=(), vivi=None):
        self.adesso = self.T + m * 60
        s.osserva(self.adesso, set(mil), vivi or {})

    @staticmethod
    def ac(hx, **k):
        return {"hex": hx, "type": "adsb_icao", "seen": 1, "seen_pos": 1, "lat": 43.2, "lon": 11.7, "alt_baro": 9000, "rssi": -12.0, **k}

    def test_senza_configurazione_non_chiede_niente(self):
        with tempfile.TemporaryDirectory() as d:
            for conf in (None, "non json", '{"url": "file:///etc/passwd"}', "[]"):
                s = self.prepara(d, conf)
                s.leggi = lambda n: self.fail("nessuna richiesta attesa")
                self.giro(s, 0)
                self.assertNotIn("stazione", f.RACCOLTA["fonti"])

    def test_voli_ore_e_celle(self):
        with tempfile.TemporaryDirectory() as d:
            s = self.prepara(d)
            vivi = {"33ffea": {"i": 500}, "000001": {"i": 700, "cs": "RIVA10"}}
            for m in range(4):
                self.cielo = [self.ac("33FFEA", rssi=-12.0 + m), self.ac("4ca123", alt_baro=2000 + m),
                              self.ac("4ca999", type="mlat", mlat=["lat", "lon"]), self.ac("4caaaa", seen=200),
                              self.ac("000001", flight="TIGER02 ")]
                self.giro(s, m, ["33ffea"], vivi)
            self.cielo = [self.ac("000001", flight="RIVA10  ")]
            self.giro(s, 4, [], vivi)
            s.ferma()
            c = sqlite3.connect(s.db_path)
            self.assertEqual(c.execute("SELECT hex, inizio, giri, con_pos, rssi FROM stazione_voli ORDER BY hex").fetchall(),
                             [("000001", 700, 1, 1, -12.0), ("33ffea", 500, 4, 4, -9.0)])
            self.assertEqual(c.execute("SELECT giri, risposte, velivoli, con_pos, insieme, militari, seguiti, messaggi, segnale FROM stazione_ore").fetchall(),
                             [(5, 5, 4, 3, 4, 1, 2, 900, -7.0)])
            self.assertEqual(c.execute("SELECT lat, lon, passaggi, quota_min FROM stazione_celle").fetchall(), [(86, 23, 3, 2000)])
            # la stessa ora dopo un riavvio: i giri si sommano, i velivoli no
            s2 = f.Stazione(s.db_path, s.conf_path)
            s2.leggi = s.leggi
            self.cielo = [self.ac("33ffea")]
            self.giro(s2, 10, ["33ffea"], vivi)
            s2.ferma()
            self.assertEqual(c.execute("SELECT giri, velivoli FROM stazione_ore").fetchall(), [(6, 4)])
            self.assertEqual(c.execute("SELECT giri, ultimo - primo FROM stazione_voli WHERE hex = '33ffea'").fetchone(), (5, 600))
            c.close()

    def test_ricevitore_spento_o_fermo(self):
        with tempfile.TemporaryDirectory() as d:
            s = self.prepara(d)
            self.giro(s, 0)                                     # cielo vuoto: risposta buona
            self.assertEqual(f.RACCOLTA["fonti"]["stazione"]["falliti"], 0)
            self.eta = 3600                                     # file vecchio di un'ora
            self.giro(s, 1)
            s.leggi = lambda n: None
            self.giro(s, 2)
            self.assertEqual(f.RACCOLTA["fonti"]["stazione"]["falliti"], 2)
            self.assertEqual((s.giri, s.risposte), (3, 1))


class CampoOsservato(unittest.TestCase):
    """Un campo inventato a livello del mare, pista 18/36 lunga 1,6 NM centrata su 42 N, 12 E."""
    AP = ["LXXX", "Prova", "", "IT", 42.0, 12.0, 0, "M"]
    PISTE = [{"nome": "18/36", "a": [42.0 + 0.8 / 60, 12.0], "b": [42.0 - 0.8 / 60, 12.0]}]

    def setUp(self):
        self.d = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.d, True)
        self.db, self.conf = os.path.join(self.d, "tracce.db"), os.path.join(self.d, "campo.json")
        with open(self.conf, "w") as fh:
            json.dump({"icao": "LXXX", "piste": self.PISTE}, fh)

    def campo(self, qnh=1013.25):
        c = f.Campo(self.db, self.conf, f.Aeroporti([self.AP]), self.d)
        c.metar = lambda ore: [(T0, qnh, 180, 5)]
        return c

    @staticmethod
    def punto(t, nord, est, ft, kt, prua):
        """Un punto a tante miglia dal campo."""
        return [T0 + t, 42.0 + nord / 60, 12.0 + est / 60 / math.cos(math.radians(42)), ft, kt, prua]

    def giro(self, t, minimo, passo=10):
        """Un circuito a sinistra sulla 18, con il punto basso a t + 100 secondi: finale, pista, controbase."""
        rotta = [(0, 5, 0, 1500, 180), (100, 0, 0, minimo, 180), (130, -1.2, 0, 600, 180), (150, -1.6, .8, 900, 90),
                 (200, 0, 1.4, 1000, 0), (260, 3, 1.4, 1000, 0), (290, 4, .6, 1000, 270), (300, 4, 0, 1000, 180)]
        o = []
        for (a, b) in zip(rotta, rotta[1:]):
            for x in range(a[0], b[0], passo):
                q = (x - a[0]) / (b[0] - a[0])
                o.append(self.punto(t + x, *(a[i] + q * (b[i] - a[i]) for i in (1, 2)), int(a[3] + q * (b[3] - a[3])), 120, b[4]))
        return o

    def via(self, t):
        """Se ne va verso nord: senza, l'ultimo punto sarebbe in finale, cioe' un arrivo probabile."""
        return [self.punto(t + i * 30, 5 + i, 0, 1500, 120, 0) for i in range(1, 5)]

    def ac(self, p, hx="33ff01", cs="IAM1", reg="MM1", **altro):
        return {"hex": hx, "flight": cs, "r": reg, "t": "C130", "lat": p[1], "lon": p[2], "alt_baro": "ground" if p[3] is None else p[3],
                "gs": p[4], "track": p[5], "seen_pos": 0, **altro}

    def vola(self, c, punti, militari=("33ff01",), interessi=None, **altro):
        for p in punti:
            c.osserva(p[0], [self.ac(p, **altro)], set(militari), interessi or {})
        c.osserva(punti[-1][0] + 400, [], set(), {})
        c.scarica(punti[-1][0] + 400, True)

    def tutto(self, q):
        conn = sqlite3.connect(self.db)
        try:
            return conn.execute(q).fetchall()
        finally:
            conn.close()

    def test_senza_configurazione_non_fa_niente(self):
        os.remove(self.conf)
        c = self.campo()
        c.osserva(T0, [self.ac(self.punto(0, 1, 0, 500, 120, 180))], {"33ff01"}, {})
        self.assertFalse(c.occupato(T0))
        self.assertFalse(os.path.exists(self.db))

    def test_touch_and_go_probabile_certo_e_giri(self):
        man = f.Manovre(self.AP, self.PISTE)
        P = self.giro(0, 40) + self.giro(300, 40) + self.giro(600, 40)
        pista, m = man.trova(P)
        self.assertEqual(pista, "18")
        self.assertEqual([(x["tipo"], x["certo"]) for x in m if x["tipo"] == "touch_and_go"], [("touch_and_go", 0)] * 3)
        self.assertEqual([x["n"] for x in m if x["tipo"] == "giri_campo"], [2])
        for p in P:
            if p[3] < 60:
                p[3] = None                 # il transponder dichiara di essere a terra
        self.assertEqual([x["certo"] for x in man.trova(P)[1] if x["tipo"] == "touch_and_go"], [1] * 3)

    def test_passaggio_basso_non_e_un_contatto(self):
        m = f.Manovre(self.AP, self.PISTE).trova(self.giro(0, 300))[1]
        self.assertIn(("passaggio_basso", 1), [(x["tipo"], x["certo"]) for x in m])
        self.assertNotIn("touch_and_go", [x["tipo"] for x in m])

    def test_avvicinamento_diretto_e_atterraggio(self):
        P = [self.punto(i * 10, 8 - i * .33, 0, int((8 - i * .33) * 318), 120, 180) for i in range(24)] + [self.punto(250, 0, 0, None, 70, 180), self.punto(260, -.3, 0, None, 40, 180)]
        m = f.Manovre(self.AP, self.PISTE).trova(P)[1]
        self.assertEqual([(x["tipo"], x["pista"]) for x in m], [("avvicinamento", "18")])

    def test_stazionario_e_scalo_di_un_elicottero(self):
        P = [self.punto(0, 6, 0, 1000, 110, 180), self.punto(60, 5, 0, 1000, 20, 180)] + [self.punto(60 + i * 45, 5, 0, 1000, 3, 180) for i in range(1, 7)]
        P += [self.punto(420, 3, 0, 800, 110, 180), self.punto(500, .5, 0, 60, 25, 180), self.punto(520, .5, 0, None, 5, 180), self.punto(600, 1.5, 0, 700, 90, 0), self.punto(660, 4, 0, 900, 110, 0)]
        m = {x["tipo"]: x for x in f.Manovre(self.AP, self.PISTE).trova(P)[1]}
        self.assertEqual(set(m), {"stazionario", "scalo"})
        self.assertEqual((m["stazionario"]["s"], m["stazionario"]["nm"]), (270, 5.0))

    def test_piste_parallele(self):
        est = lambda m: 12.0 + m / 60 / math.cos(math.radians(42))
        due = self.PISTE + [{"nome": "18L/36R", "a": [42.0 + 0.8 / 60, est(.2)], "b": [42.0 - 0.8 / 60, est(.2)]}]
        man = f.Manovre(self.AP, due)
        self.assertEqual([man.pista(self.punto(0, 1, x, 300, 120, 180))[0] for x in (0.02, .18)], ["18", "18L"])
        self.assertEqual(man.pista(self.punto(0, -1, .19, 300, 120, 0))[0], "36R")

    def test_attesa_in_quota(self):
        P = [self.punto(i * 10, 4 + 1.5 * math.cos(i * .2), 1.5 * math.sin(i * .2), 2500, 110, (90 + math.degrees(i * .2)) % 360) for i in range(70)]
        self.assertEqual([(x["tipo"], x["n"]) for x in f.Manovre(self.AP, self.PISTE).trova(P)[1]], [("attesa", 2)])

    def test_pressione_corretta(self):
        """Con 1033 hPa la quota trasmessa e' 540 piedi troppo bassa: un passaggio a 600 sembrava un contatto."""
        c = self.campo(1033)
        self.vola(c, self.giro(0, 60) + self.via(300))
        tipo, minimo, qnh, m = self.tutto("SELECT tipo, min_ft, qnh, manovre FROM campo_passaggi")[0]
        self.assertEqual((tipo, qnh), ("basso", 1033))
        self.assertGreater(minimo, 550)
        self.assertNotIn("touch_and_go", m or "")

    def test_dei_privati_resta_solo_il_conto(self):
        c = self.campo()
        P = self.giro(0, 40) + self.via(300)
        for cs, reg, altro in (("IABCD", "I-ABCD", {}), ("", "", {}), ("DEABC", "D-EABC", {}), ("ABC12", "N1", {"dbFlags": 8})):
            self.vola(c, P, militari=(), hx="300abc", cs=cs, reg=reg, **altro)
        self.assertEqual(self.tutto("SELECT * FROM campo_passaggi"), [])
        self.assertEqual(self.tutto("SELECT classe, tipo, n FROM campo_ore"), [("gen", "toccata", 4)])
        with open(self.db, "rb") as fh:
            self.assertNotIn(b"300abc", fh.read())
        # finche' e' in volo, in RAM non ci sono ne' marche ne' nominativo
        c.osserva(T0 + 5000, [self.ac(self.punto(0, 1, 0, 500, 90, 180), hx="300abc", cs="IABCD", reg="I-ABCD")], set(), {})
        with open(os.path.join(self.d, "campo-vivo.json")) as fh:
            self.assertNotIn("ABCD", fh.read())

    def test_compagnie_militari_e_seguiti(self):
        c = self.campo()
        for hx, mil, interessi, atteso in (("300001", (), {}, "civ"), ("33ff01", ("33ff01",), {}, "mil"), ("300002", (), {"300002": "Ricerca"}, "int")):
            self.vola(c, self.giro(0, 40), militari=mil, interessi=interessi, hx=hx, cs="RYR12", reg="EI-X")
            self.assertEqual(self.tutto(f"SELECT classe, callsign FROM campo_passaggi WHERE hex = '{hx}'"), [(atteso, "RYR12")])

    def test_arrivo_partenza_transito(self):
        c = self.campo()
        arrivo = [self.punto(i * 30, 7 - i, 0, 2100 - i * 300, 120, 180) for i in range(8)]
        self.vola(c, arrivo, hx="33ff01")
        self.vola(c, [self.punto(i * 30, -i, 0, 100 + i * 400, 120, 180) for i in range(8)], militari=("33ff02",), hx="33ff02")
        self.vola(c, [self.punto(i * 60, 3, -9 + i * 3, 2500, 180, 90) for i in range(7)], militari=("33ff03",), hx="33ff03")
        self.vola(c, [self.punto(i * 60, 3, -9 + i * 3, 9000, 180, 90) for i in range(7)], militari=("33ff04",), hx="33ff04")
        self.assertEqual(self.tutto("SELECT hex, tipo, vic_nm FROM campo_passaggi ORDER BY hex")[0][:2], ("33ff01", "arrivo"))
        self.assertEqual([(r[0], r[1]) for r in self.tutto("SELECT hex, tipo FROM campo_passaggi ORDER BY hex")],
                         [("33ff01", "arrivo"), ("33ff02", "partenza"), ("33ff03", "transito")])
        self.assertEqual(self.tutto("SELECT vic_nm FROM campo_passaggi WHERE hex = '33ff03'"), [(3.0,)])

    def test_lettura_fitta_solo_quando_serve(self):
        c = self.campo()
        c.osserva(T0, [self.ac(self.punto(0, 5, 0, 1500, 120, 180))], {"33ff01"}, {})
        self.assertTrue(c.occupato(T0 + 10))
        self.assertFalse(c.occupato(T0 + 200))                  # non si vede piu'
        os.remove(os.path.join(self.d, "campo-vivo.json"))
        c = self.campo()
        c.osserva(T0, [self.ac(self.punto(0, 5, 0, 1500, 120, 180), cs="IABCD", reg="I-ABCD")], set(), {})
        self.assertFalse(c.occupato(T0 + 10))                   # per un privato niente richieste in piu'

    def test_riavvio_e_recupero_dall_archivio(self):
        conn = sqlite3.connect(self.db)
        conn.execute("CREATE TABLE tracce (hex TEXT, inizio INTEGER, fine INTEGER, punti INTEGER, interest TEXT, dati BLOB)")
        P = self.giro(0, 40) + self.via(300)
        conn.execute("INSERT INTO tracce VALUES ('33ff09',?,?,?,NULL,?)", (T0, P[-1][0], len(P), zlib.compress(json.dumps(P).encode())))
        conn.commit(), conn.close()
        c = self.campo()
        c.osserva(T0 + 9000, [self.ac(self.punto(0, 5, 0, 1500, 120, 180))], {"33ff01"}, {})
        self.assertEqual(self.tutto("SELECT hex, tipo FROM campo_passaggi"), [("33ff09", "toccata")])
        d = self.campo()                                        # un altro avvio: riprende, e non recupera due volte
        d.osserva(T0 + 9010, [], set(), {})
        self.assertEqual(list(d.vivi), ["33ff01"])
        self.assertEqual(self.tutto("SELECT COUNT(*) FROM campo_passaggi"), [(1,)])

    # -- gli annunci, per la scheda tecnica --
    def annunci(self, c, conf=True):
        with open(self.conf, "w") as fh:
            json.dump({"icao": "LXXX", "piste": self.PISTE, "avvisi": conf}, fh)
        fatti = []
        def tieni():
            fatti.extend(c.annunci)
            c.annunci = []
        c.lancia_annunci = tieni
        return fatti

    def lungo(self, durata=600):
        """Attraversa la zona da sud a nord a 120 kt, poi resta nei dintorni."""
        return [self.punto(t, -10 + t / 30, 0, 2000, 120, 0) for t in range(0, durata, 30)]

    def test_annunci_ingresso_uscita_e_fine(self):
        c = self.campo()
        fatti = self.annunci(c)
        self.vola(c, self.lungo(690))
        chi = f"33ff01-{T0}"
        self.assertEqual(fatti, [("ingresso", chi), ("aggiorna", chi), ("uscita", chi)])

    def test_senza_avvisi_nessun_annuncio(self):
        c = self.campo()
        fatti = self.annunci(c, False)
        self.vola(c, self.lungo())
        self.assertEqual(fatti, [])

    def test_annunci_mai_per_privati_ne_per_chi_si_salta(self):
        c = self.campo()
        fatti = self.annunci(c, {"classi": ["mil", "int", "civ", "gen"], "salta": ["c130"]})
        self.vola(c, self.lungo())                                              # militare, ma C130 si salta
        self.vola(c, self.lungo(), militari=(), hx="33ff0a", cs="IABCD", reg="I-ABCD", t="C172")
        self.assertEqual(fatti, [])

    def test_a_terra_non_e_un_ingresso(self):
        c = self.campo()
        fatti = self.annunci(c)
        for t in range(0, 300, 30):
            c.osserva(T0 + t, [self.ac(self.punto(t, 0.01 * (t // 30), 0, None, 12, 0))], {"33ff01"}, {})
        self.assertEqual(fatti, [])

    def test_un_riavvio_non_ripete_l_ingresso(self):
        c = self.campo()
        fatti = self.annunci(c)
        for p in self.lungo(330):
            c.osserva(p[0], [self.ac(p)], {"33ff01"}, {})
        self.assertEqual([x[0] for x in fatti], ["ingresso"])
        d = self.campo()
        altri = self.annunci(d)
        p = self.punto(340, 1.4, 0, 2000, 120, 0)
        d.osserva(p[0], [self.ac(p)], {"33ff01"}, {})
        self.assertEqual(altri, [])

    def test_telemetria_del_punto_piu_vicino(self):
        c = self.campo()
        self.annunci(c)
        for p in self.lungo(690):
            lontano = abs(p[1] - 42) * 60
            g = self.ac(p, squawk="4001" if p[0] < T0 + 300 else "7700", baro_rate=int(-64 * lontano), nic=8, nac_p=10, type="adsb_icao",
                        **({"wd": 200, "ws": 10 + round(lontano), "oat": 4} if lontano > 2.5 else {}))
            c.osserva(p[0], [g], {"33ff01"}, {})
        c.osserva(T0 + 1200, [], set(), {})
        c.scarica(T0 + 1200, True)
        tel = json.loads(self.tutto("SELECT tel FROM campo_passaggi")[0][0])
        self.assertEqual((tel["volo"]["d"], tel["volo"]["baro_rate"]), (0.0, 0))
        self.assertEqual(tel["aria"]["ws"], 13)                                 # il vento c'era solo oltre 2 miglia: vale il piu' vicino
        self.assertEqual((tel["sq"], tel["su"], tel["giu"]), (["4001", "7700"], 0, -768))

    def test_tabella_nata_senza_telemetria(self):
        conn = sqlite3.connect(self.db)
        with conn:
            for q in f.CAMPO_SCHEMA:
                conn.execute(q.replace(" tel TEXT,", ""))
        conn.close()
        self.vola(self.campo(), self.lungo(), squawk="4001")
        self.assertEqual(self.tutto("SELECT tel IS NULL FROM campo_passaggi"), [(0,)])


if __name__ == "__main__":
    unittest.main()
