import json, re, sys, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
import zostav

class TestPredpona(unittest.TestCase):
    def test_jednoduche(self):
        self.assertEqual(zostav.predpona_css(".a{color:red}", "v-x"), "#v-x .a{color:red}")

    def test_zoznam(self):
        self.assertEqual(zostav.predpona_css(".a, .b>p{x:1}", "v-x"), "#v-x .a,#v-x .b>p{x:1}")

    def test_koren_vynechany(self):
        self.assertEqual(zostav.predpona_css(":root{--a:1}\nhtml{x:1}\nbody::before{y:2}\nhtml,.c{z:3}", "v-x"), "#v-x .c{z:3}")

    def test_media(self):
        out = zostav.predpona_css("@media(max-width:800px){.a{x:1}body{y:1}}", "v-x")
        self.assertIn("@media(max-width:800px){", out)
        self.assertIn("#v-x .a{x:1}", out)
        self.assertNotIn("body", out)

    def test_komentar(self):
        self.assertEqual(zostav.predpona_css("/* {x} */.a{x:1}", "v-x"), "#v-x .a{x:1}")

class TestZostav(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.ciel = Path(cls.tmp.name)
        cls.weby = zostav.zostav(cls.ciel)
        cls.stranky = zostav.nacitaj(zostav.KOREN / "stranky" / "stranky.json")
        cls.adresy = zostav.nacitaj(zostav.KOREN / "weby.json")

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def html(self, web, vystup="index.html"):
        return (self.weby[web] / vystup).read_text(encoding="utf-8")

    def test_tri_weby(self):
        self.assertEqual(set(self.weby), {"klub", "hreben", "umirak"})
        folder_names = {p.name for p in self.weby["klub"].parent.iterdir() if p.is_dir()}
        self.assertEqual(folder_names, {"cergovrun.sk", "behhrebenomcergova.cergovrun.sk", "cergovskyumirak.cergovrun.sk"})

    def test_samostatne(self):
        for web, folder in self.weby.items():
            self.assertTrue((folder / "spolocne" / "styly.css").exists())
            self.assertTrue((folder / "spolocne" / "obsah.js").exists())
            self.assertTrue((folder / "spolocne" / "mapa.js").exists())
            self.assertTrue((folder / "data" / "preteky.json").exists())
            self.assertFalse((folder / "spolocne" / "ram.html").exists())

    def test_ziadne_znacky(self):
        for web in self.weby:
            for s in self.stranky[web]["stranky"]:
                text = self.html(web, s["vystup"])
                self.assertNotIn("{{", text)
                self.assertIn(f'data-web="{web}"', text)

    def test_odkazy_podla_webov(self):
        self.assertIn(self.adresy["hreben"]["adresa"], self.html("klub", "index.html"))
        self.assertIn(self.adresy["umirak"]["adresa"], self.html("klub", "index.html"))
        self.assertIn(self.adresy["klub"]["adresa"] + "novinky/", self.html("hreben", "index.html"))
        self.assertNotIn('href="#pretek-', self.html("klub"))

    def test_base_v_podpriecinku(self):
        self.assertIn('<base href="../">', self.html("klub", "novinky/index.html"))
        self.assertNotIn("<base", self.html("klub"))

    def test_css_uzavrete(self):
        text = self.weby["hreben"] / "stranky" / "pretek" / "pretek.css"
        for line in text.read_text(encoding="utf-8").splitlines():
            if line and not line.startswith("@") and line != "}":
                self.assertTrue(line.startswith("#v-pretek "))

    def test_popis_a_nahlad_pri_zdielani(self):
        klub = self.adresy["klub"]["adresa"]
        for web in self.weby:
            for s in self.stranky[web]["stranky"]:
                text = self.html(web, s["vystup"])
                self.assertIn('<meta name="description" content="', text)
                self.assertIn('<link rel="icon" href="spolocne/grafika/favicon.svg"', text)
                # og:image musí byť absolútna adresa obrázka, ktorý v hotovom klube existuje
                obr = re.search(r'<meta property="og:image" content="([^"]+)"', text).group(1)
                self.assertTrue(obr.startswith(klub), obr)
                self.assertTrue((self.weby["klub"] / obr[len(klub):]).exists(), obr)
        self.assertIn(f'<meta property="og:url" content="{klub}novinky/">', self.html("klub", "novinky/index.html"))
        hreben = self.adresy["hreben"]["adresa"]
        self.assertIn(f'<meta property="og:url" content="{hreben}">', self.html("hreben"))
        self.assertTrue((self.weby["klub"] / "spolocne" / "grafika" / "favicon.svg").exists())

    def test_stranka_404(self):
        for web, folder in self.weby.items():
            text = self.html(web, "404.html")
            self.assertIn('<base href="/">', text)
            self.assertIn('<meta name="robots" content="noindex">', text)
            self.assertIn(self.adresy["klub"]["adresa"], text)
            self.assertEqual((folder / ".htaccess").read_text(encoding="utf-8"), "ErrorDocument 404 /404.html\n")
        self.assertNotIn("noindex", self.html("klub"))

    def test_404_v_podpriecinku(self):
        # na Netlify je pretek v /beh-hrebenom-cergova/, base stránky 404 musí ukazovať tam
        weby = zostav.nacitaj(zostav.KOREN / "weby.netlify.json")
        with tempfile.TemporaryDirectory() as d:
            out = zostav.zostav(Path(d), weby=weby)
            text = (out["hreben"] / "404.html").read_text(encoding="utf-8")
            self.assertIn('<base href="/beh-hrebenom-cergova/">', text)

    def test_iny_web_na_subdomene(self):
        with tempfile.TemporaryDirectory() as d:
            w = json.loads(json.dumps(self.adresy))
            w["hreben"]["adresa"] = "https://hreben.example.sk/"
            out = zostav.zostav(Path(d), weby=w)
            text = (out["klub"] / "index.html").read_text(encoding="utf-8")
            self.assertIn("https://hreben.example.sk/", text)
            self.assertNotIn(self.adresy["hreben"]["adresa"], text)

    def test_nahlad(self):
        with tempfile.TemporaryDirectory() as d:
            out = zostav.zostav(Path(d), nahlad=True)
            text = (out["klub"] / "index.html").read_text(encoding="utf-8")
            for web in ("klub", "hreben", "umirak"):
                self.assertIn(f'http://localhost:{self.stranky[web]["nahlad"]}/', text)

class TestSpoj(unittest.TestCase):
    def test_netlify_jeden_priecinok(self):
        # klub na koreni, preteky v podpriečinkoch podľa adries vo weby.netlify.json
        weby = zostav.nacitaj(zostav.KOREN / "weby.netlify.json")
        with tempfile.TemporaryDirectory() as d:
            hotove = zostav.zostav(Path(d) / "_weby", weby=weby)
            von = zostav.spoj(hotove, weby, Path(d))
            self.assertEqual(list(von), ["cergovrun.netlify.app"])
            koren = von["cergovrun.netlify.app"]
            for cesta in ("index.html", "novinky/index.html", "beh-hrebenom-cergova/index.html",
                          "cergovsky-umirak/index.html", "beh-hrebenom-cergova/data/trate.json"):
                self.assertTrue((koren / cesta).exists(), cesta)
            self.assertIn('data-web="umirak"', (koren / "cergovsky-umirak/index.html").read_text(encoding="utf-8"))
            self.assertIn("https://cergovrun.netlify.app/beh-hrebenom-cergova/", (koren / "index.html").read_text(encoding="utf-8"))

    def test_kolizia(self):
        # dva weby na tej istej adrese sa nesmú prepísať
        weby = zostav.nacitaj(zostav.KOREN / "weby.netlify.json")
        weby["umirak"]["adresa"] = weby["hreben"]["adresa"]
        with tempfile.TemporaryDirectory() as d:
            hotove = zostav.zostav(Path(d) / "_weby", weby=weby)
            with self.assertRaises(FileExistsError):
                zostav.spoj(hotove, weby, Path(d))


if __name__ == "__main__":
    unittest.main()
