"""Test dell'analista locale (analista/analista.py): niente SSH, niente Ollama."""
import importlib.util
import json
import os
import subprocess
import unittest
from unittest import mock

_f = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "analista", "analista.py")
_s = importlib.util.spec_from_file_location("analista", _f)
a = importlib.util.module_from_spec(_s)
_s.loader.exec_module(a)
a.log = lambda *x: None
CONF = a.BASE | {"ssh": "server", "modello": "prova:1"}
SBAGLIO = [{"testo": "33FF01", "grado": "errore", "motivo": "codice che nei dati non c'è"}]


class Analizza(unittest.TestCase):
    def prova(self, risposte, controlli):
        c = iter(controlli)
        with mock.patch.object(a, "chiedi", side_effect=risposte) as q:
            return a.analizza(CONF, "dati", lambda t: next(c)), q

    def test_buona_subito(self):
        r, q = self.prova(["Bene."], [[]])
        self.assertEqual((r, q.call_count), ("Bene.", 1))

    def test_corretta(self):
        r, q = self.prova(["Il 33FF01 vola.", "Il 33FFEA vola."], [SBAGLIO, []])
        self.assertEqual(r, "Il 33FFEA vola.")
        self.assertIn("33FF01", q.call_args_list[1].args[1][-1]["content"])

    def test_correzione_inutile_o_mutilata(self):
        self.assertEqual(self.prova(["Il 33FF01 vola.", "Il 33FF02 vola."], [SBAGLIO, SBAGLIO])[0], "Il 33FF01 vola.")
        self.assertEqual(self.prova(["Il 33FF01 vola a lungo.", "Vola."], [SBAGLIO, []])[0], "Il 33FF01 vola a lungo.")


class Giro(unittest.TestCase):
    def giro(self, preso, **analizza):
        server = mock.Mock(side_effect=lambda *x, **k: preso if x[0] == "prendi" else "")
        with mock.patch.object(a, "spazio_in_vram", return_value=True), mock.patch.object(a, "analizza", **analizza):
            return a.giro(CONF, server, 0), server

    def test_niente_da_fare(self):
        fatto, server = self.giro("")
        self.assertFalse(fatto)
        self.assertEqual(server.call_count, 1)

    def test_consegna_e_guasto(self):
        lavoro = json.dumps({"id": 7, "titolo": "x", "dati": "y"})
        for come, atteso in (({"return_value": "Testo."}, "risposta"), ({"side_effect": OSError("Ollama fermo")}, "errore"), ({"return_value": ""}, "errore")):
            fatto, server = self.giro(lavoro, **come)
            self.assertTrue(fatto)
            self.assertEqual(server.call_args.args, ("consegna", 7))
            self.assertIn(atteso, json.loads(server.call_args.kwargs["dati"]))

    def test_scheda_grafica_occupata(self):
        server = mock.Mock()
        with mock.patch.object(a, "spazio_in_vram", return_value=False):
            self.assertFalse(a.giro(CONF, server, 0))
        server.assert_called_once_with("occupato")

    def test_ssh(self):
        with mock.patch.object(a.subprocess, "run", return_value=subprocess.CompletedProcess([], 0, " {} \n", "")) as r:
            self.assertEqual(a.Server(CONF)("prendi", "--modello", "a b; rm"), "{}")
        self.assertEqual(r.call_args.args[0][-1], "php /var/www/html/milair_ita/ia_coda.php prendi --modello 'a b; rm'")
        with mock.patch.object(a.subprocess, "run", return_value=subprocess.CompletedProcess([], 255, "", "chiuso")):
            self.assertRaises(RuntimeError, a.Server(CONF), "prendi")


if __name__ == "__main__":
    unittest.main()
