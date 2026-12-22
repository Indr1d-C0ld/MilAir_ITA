"""Test del logger (flight_mil_ita.py): solo funzioni pure, nessuna rete e nessun database reale.

    python3 -m unittest discover -s tests -v

Coprono i punti dove un errore falsa i dati senza farsi notare: conversione dei
contatti, indirizzi condivisi, regole, poligoni, serie di giorni e riconoscimento
degli schemi di volo (orbite, circuiti, rilievi a pettine, voli in cerchio).
"""
import json
import math
import os
import sys
import sqlite3
import tempfile
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import flight_mil_ita as f  # noqa: E402

L0, O0 = 42.0, 12.0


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


if __name__ == "__main__":
    unittest.main()
