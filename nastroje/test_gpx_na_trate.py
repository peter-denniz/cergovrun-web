"""Testy nástroja gpx_na_trate (unittest)."""

import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import gpx_na_trate as g  # noqa: E402

KOREN = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FIXTURES = os.path.join(os.path.dirname(os.path.abspath(__file__)), "fixtures", "gpx")

# Šesť bodov pozdĺž poludníka: každých 0,001° zemepisnej šírky = 0,11119492664 km (R = 6371).
RUCNY_GPX = """<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1" creator="test" xmlns="http://www.topografix.com/GPX/1/1">
 <metadata><time>2021-10-23T07:04:09Z</time></metadata>
 <trk><name>Skúška</name><trkseg>
  <trkpt lat="49.000" lon="20.0"><ele>100.5</ele><time>2021-10-23T07:04:09Z</time></trkpt>
  <trkpt lat="49.001" lon="20.0"><ele>101.5</ele></trkpt>
  <trkpt lat="49.002" lon="20.0"><ele>102.4</ele></trkpt>
  <trkpt lat="49.003" lon="20.0"><ele>103.6</ele></trkpt>
  <trkpt lat="49.004" lon="20.0"><ele>104.0</ele></trkpt>
  <trkpt lat="49.005" lon="20.0"><ele>105.49</ele>
   <extensions><gpxtpx:TrackPointExtension xmlns:gpxtpx="x"><gpxtpx:hr>150</gpxtpx:hr></gpxtpx:TrackPointExtension></extensions>
  </trkpt>
 </trkseg></trk>
</gpx>"""


class TestBodyGpx(unittest.TestCase):
    def test_trkpt_a_ele(self):
        b = g.body_gpx(RUCNY_GPX)
        self.assertEqual(len(b), 6)
        self.assertEqual(b[0], (49.0, 20.0, 100.5))
        self.assertEqual(b[5], (49.005, 20.0, 105.49))

    def test_bez_mennehopriestoru_a_gpx10(self):
        for xml in ('<gpx><trk><trkseg><trkpt lat="1" lon="2"><ele>3</ele></trkpt></trkseg></trk></gpx>',
                    '<gpx xmlns="http://www.topografix.com/GPX/1/0"><trk><trkseg>'
                    '<trkpt lat="1" lon="2"><ele>3</ele></trkpt></trkseg></trk></gpx>'):
            self.assertEqual(g.body_gpx(xml), [(1.0, 2.0, 3.0)])

    def test_rtept_ak_nie_su_trkpt(self):
        xml = '<gpx><rte><rtept lat="1" lon="2"><ele>3</ele></rtept></rte></gpx>'
        self.assertEqual(g.body_gpx(xml), [(1.0, 2.0, 3.0)])

    def test_bytes(self):
        self.assertEqual(len(g.body_gpx(RUCNY_GPX.encode("utf-8"))), 6)

    def test_chyba_bez_ele(self):
        with self.assertRaises(g.ChybaGpx):
            g.body_gpx('<gpx><trk><trkseg><trkpt lat="1" lon="2"/></trkseg></trk></gpx>')

    def test_chyba_zle_hodnoty(self):
        for lat, lon, ele in (("x", "2", "3"), ("1", "2", "nan"), ("91", "2", "3"), ("1", "181", "3"),
                              ("1", "2", "")):
            xml = ('<gpx><trk><trkseg><trkpt lat="%s" lon="%s"><ele>%s</ele></trkpt></trkseg></trk></gpx>'
                   % (lat, lon, ele))
            with self.assertRaises(g.ChybaGpx, msg=(lat, lon, ele)):
                g.body_gpx(xml)

    def test_odmietne_doctype_a_entity(self):
        zaklad = '<gpx><trk><trkseg><trkpt lat="1" lon="2"><ele>3</ele></trkpt></trkseg></trk></gpx>'
        for hlavicka in ('<!DOCTYPE gpx>', '<!doctype gpx>',
                         '<!DOCTYPE gpx [<!ENTITY x "y">]>', '<!ENTITY x "y">'):
            with self.assertRaises(g.ChybaGpx, msg=hlavicka):
                g.body_gpx('<?xml version="1.0"?>' + hlavicka + zaklad)
            with self.assertRaises(g.ChybaGpx, msg=hlavicka):
                g.body_gpx(('<?xml version="1.0"?>' + hlavicka + zaklad).encode("utf-8"))

    def test_odmietne_zly_koren_a_nexml(self):
        with self.assertRaises(g.ChybaGpx):
            g.body_gpx('<kml><trkpt lat="1" lon="2"><ele>3</ele></trkpt></kml>')
        with self.assertRaises(g.ChybaGpx):
            g.body_gpx("toto nie je xml")

    def test_odmietne_utf16(self):
        with self.assertRaises(g.ChybaGpx):
            g.body_gpx("<gpx/>".encode("utf-16"))


class TestTrasa(unittest.TestCase):
    def test_vsetky_body_ked_je_malo(self):
        t = g.trasa(g.body_gpx(RUCNY_GPX))
        # výška: 100.5 -> 101 (polovica nahor), 101.5 -> 102, 102.4 -> 102, 103.6 -> 104, 104.0 -> 104, 105.49 -> 105
        self.assertEqual(t, [
            [0, 49.0, 20.0, 101],
            [0.111, 49.001, 20.0, 102],
            [0.222, 49.002, 20.0, 102],
            [0.334, 49.003, 20.0, 104],
            [0.445, 49.004, 20.0, 104],
            [0.556, 49.005, 20.0, 105],
        ])
        self.assertIsInstance(t[0][0], int)
        self.assertIsInstance(t[0][3], int)

    def test_redukcia_krok_a_posledny_bod(self):
        # 6 bodov, ciel 2 -> krok 3 -> indexy 0, 3 a posledný 5
        t = g.trasa(g.body_gpx(RUCNY_GPX), ciel=2)
        self.assertEqual([b[0] for b in t], [0, 0.334, 0.556])
        # ciel 3 -> krok 2 -> indexy 0, 2, 4 a posledný 5
        t = g.trasa(g.body_gpx(RUCNY_GPX), ciel=3)
        self.assertEqual([b[0] for b in t], [0, 0.222, 0.445, 0.556])
        # posledný bod už je medzi vybranými (ciel 5 -> krok 1 -> všetky; ciel 1 -> krok 6 -> 0 a 5)
        t = g.trasa(g.body_gpx(RUCNY_GPX), ciel=1)
        self.assertEqual([b[0] for b in t], [0, 0.556])

    def test_cele_km_ako_int(self):
        # 1° zemepisnej šírky = 111.195 km (R = 6371)
        body = [(0.0, 0.0, 0.0), (0.0, 0.0, 0.0), (1.0, 0.0, 0.0)]
        t = g.trasa(body)
        self.assertEqual(t[-1][0], 111.195)
        # nulová vzdialenosť = celé km 0, v JSON bez ".0"
        self.assertEqual(json.dumps(g.trasa([(0.0, 0.0, 1.0), (0.0, 0.0, 2.0)])), "[[0, 0.0, 0.0, 1], [0, 0.0, 0.0, 2]]")

    def test_menej_ako_dva_body(self):
        with self.assertRaises(g.ChybaGpx):
            g.trasa([(1.0, 2.0, 3.0)])

    def test_fixture_ukazka(self):
        with open(os.path.join(FIXTURES, "ukazka.gpx"), "rb") as f:
            body = g.body_gpx(f.read())
        self.assertEqual(len(body), 500)
        with open(os.path.join(FIXTURES, "ukazka.trasa.json"), encoding="utf-8") as f:
            ocakavane = json.load(f)
        self.assertGreaterEqual(len(ocakavane), 50)
        t = g.trasa(body)
        self.assertLess(len(t), len(body))
        self.assertEqual(t, ocakavane)
        with open(os.path.join(FIXTURES, "ukazka.trasa.json"), encoding="utf-8") as f:
            self.assertEqual(json.dumps(t, separators=(",", ":")) + "\n", f.read())


class TestVycisti(unittest.TestCase):
    def test_odstrani_cas_extensions_metadata(self):
        vystup = g.vycisti_gpx(RUCNY_GPX, "Moja <trasa> & spol")
        for zakazane in ("<time", "extensions", "hr>", "metadata", "gpxtpx"):
            self.assertNotIn(zakazane, vystup)
        self.assertIn("<name>Moja &lt;trasa&gt; &amp; spol</name>", vystup)
        self.assertIn('version="1.1"', vystup)

    def test_vycisteny_gpx_dava_rovnaku_trasu(self):
        vycisteny = g.vycisti_gpx(RUCNY_GPX, "x")
        self.assertEqual(g.body_gpx(vycisteny), g.body_gpx(RUCNY_GPX))
        self.assertEqual(g.trasa(g.body_gpx(vycisteny)), g.trasa(g.body_gpx(RUCNY_GPX)))

    def test_odmietne_doctype(self):
        with self.assertRaises(g.ChybaGpx):
            g.vycisti_gpx('<!DOCTYPE gpx>' + RUCNY_GPX, "x")


class TestZapisTrate(unittest.TestCase):
    PODOBA = ('{\n "_popis": "Ž popis",\n "hreben": [[0,1.5,2.5,3],[1.25,1.5,2.5,4]],\n'
              ' "umirak": [[0,9.0,8.0,7]]\n}\n')

    def test_format(self):
        data = {"_popis": "Ž popis", "hreben": [[0, 1.5, 2.5, 3], [1.25, 1.5, 2.5, 4]], "umirak": [[0, 9.0, 8.0, 7]]}
        self.assertEqual(g.format_trate(data), self.PODOBA)

    def test_zapis_zachova_ostatne_kluce_a_format(self):
        with tempfile.TemporaryDirectory() as d:
            cesta = os.path.join(d, "trate.json")
            with open(cesta, "w", encoding="utf-8", newline="\n") as f:
                f.write(self.PODOBA)
            g.zapis_trate(cesta, "hreben", [[0, 5.0, 6.0, 7], [2, 5.5, 6.5, 8]])
            with open(cesta, "rb") as f:
                surove = f.read()
            self.assertFalse(surove.startswith(b"\xef\xbb\xbf"))
            self.assertNotIn(b"\r", surove)
            self.assertTrue(surove.endswith(b"}\n"))
            self.assertEqual(surove.decode("utf-8"),
                             '{\n "_popis": "Ž popis",\n "hreben": [[0,5.0,6.0,7],[2,5.5,6.5,8]],\n'
                             ' "umirak": [[0,9.0,8.0,7]]\n}\n')

    def test_novy_kluc_na_koniec(self):
        with tempfile.TemporaryDirectory() as d:
            cesta = os.path.join(d, "trate.json")
            with open(cesta, "w", encoding="utf-8", newline="\n") as f:
                f.write(self.PODOBA)
            g.zapis_trate(cesta, "nova", [[0, 1.0, 2.0, 3]])
            self.assertEqual(list(g.nacitaj_trate(cesta)), ["_popis", "hreben", "umirak", "nova"])

    def test_cli_cele_hrany(self):
        with tempfile.TemporaryDirectory() as d:
            vstup = os.path.join(d, "v.gpx")
            with open(vstup, "w", encoding="utf-8") as f:
                f.write(RUCNY_GPX)
            cesta = os.path.join(d, "trate.json")
            with open(cesta, "w", encoding="utf-8", newline="\n") as f:
                f.write(self.PODOBA)
            ciel = os.path.join(d, "c.gpx")
            self.assertEqual(g.main(["umirak", vstup, "--vycisti", ciel, "--trate", cesta]), 0)
            self.assertEqual(g.nacitaj_trate(cesta)["umirak"], g.trasa(g.body_gpx(RUCNY_GPX)))
            self.assertEqual(g.nacitaj_trate(cesta)["hreben"], [[0, 1.5, 2.5, 3], [1.25, 1.5, 2.5, 4]])
            with open(ciel, encoding="utf-8") as f:
                self.assertNotIn("<time", f.read())
            # chybný vstup: návratový kód 1 a trate.json sa nezmení
            zle = os.path.join(d, "z.gpx")
            with open(zle, "w", encoding="utf-8") as f:
                f.write("<!DOCTYPE gpx>" + RUCNY_GPX)
            with open(cesta, "rb") as f:
                pred = f.read()
            self.assertEqual(g.main(["umirak", zle, "--trate", cesta]), 1)
            with open(cesta, "rb") as f:
                self.assertEqual(f.read(), pred)


class TestRepo(unittest.TestCase):
    """Kontrola skutočných súborov v repe: trate.json zodpovedá gpx/<kľúč>.gpx a má pôvodný formát."""

    def test_trate_json_ma_presny_format(self):
        cesta = os.path.join(KOREN, "data", "trate.json")
        with open(cesta, "rb") as f:
            surove = f.read()
        self.assertEqual(surove.decode("utf-8"), g.format_trate(json.loads(surove.decode("utf-8"))))

    def test_trate_json_zodpovedaju_gpx(self):
        data = g.nacitaj_trate(os.path.join(KOREN, "data", "trate.json"))
        for kluc in ("hreben", "umirak"):
            cesta = os.path.join(KOREN, "gpx", kluc + ".gpx")
            if not os.path.exists(cesta):
                self.skipTest("chýba " + cesta)
            with open(cesta, "rb") as f:
                text = f.read()
            for zakazane in (b"<time", b"extensions", b"<hr", b"atemp"):
                self.assertNotIn(zakazane, text, (kluc, zakazane))
            self.assertEqual(g.trasa(g.body_gpx(text)), data[kluc], kluc)


if __name__ == "__main__":
    unittest.main()
