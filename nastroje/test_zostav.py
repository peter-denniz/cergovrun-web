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

    def test_galeria_ma_filter_roka_a_zoradenie(self):
        # stránka galeria/: ovládanie je v HTML (prístupne pomenované), JS ho zapína; fotky vykresľuje galeria.js z dát
        html = self.html("klub", "galeria/index.html")
        self.assertIn('id="gFilter" hidden', html)  # bez JS ostáva skryté
        self.assertIn('role="group" aria-label="Filter podľa roka"', html)
        self.assertIn('<label for="gZoradit"', html)
        self.assertRegex(html, r'id="gPocet" role="status" aria-live="polite"')
        self.assertIn("klub/galeria.js", html)
        js = (self.weby["klub"] / "stranky" / "klub" / "galeria.js").read_text(encoding="utf-8")
        for text in ("data-datum", "aria-pressed", "najnovsie", "najstarsie", "jeDatum"):
            self.assertIn(text, js)
        # úvod vždy ukazuje prvých 5 fotiek v poradí klubu, to zoradenie na galeria/ nemení
        self.assertIn("G.fotky.slice(0,5)", (self.weby["klub"] / "stranky" / "klub" / "uvod.js").read_text(encoding="utf-8"))

    def test_data_galerie_s_datumom_su_spatne_kompatibilne(self):
        # dátum fotky je voliteľný: chýba = správanie ako doteraz, ak je, má tvar RRRR-MM-DD[ HH:MM:SS]
        galeria = json.loads((zostav.KOREN / "data" / "galeria.json").read_text(encoding="utf-8"))
        tvar = re.compile(r"^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$")
        for f in galeria["fotky"]:
            self.assertTrue({"subor", "popis", "titulok", "vyrez"} <= set(f))
            if "datum" in f:
                self.assertRegex(f["datum"], tvar)
        if "datum" in galeria:
            self.assertRegex(galeria["datum"], tvar)
        # build prenesie galeria.json nezmenený
        zostavene = json.loads((self.weby["klub"] / "data" / "galeria.json").read_text(encoding="utf-8"))
        self.assertEqual(zostavene, galeria)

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


def zdroj_s_pretekom(koren: Path, slug="jarny-beh", trasa="umirak") -> Path:
    """Kópia šablón a dát repa s tretím pretekom (pridaným v administrácii) v data/preteky.json."""
    import shutil
    for p in ("spolocne", "stranky", "data", "galeria"):
        shutil.copytree(zostav.KOREN / p, koren / p)
    for p in ("weby.json", "weby.netlify.json"):
        shutil.copy(zostav.KOREN / p, koren / p)
    cesta = koren / "data" / "preteky.json"
    preteky = json.loads(cesta.read_text(encoding="utf-8"))
    novy = dict(preteky[1], slug=slug, nazov="Jarný beh <Čergov>", popis="Jarný beh & spol.", hlavny=False, trasa=trasa)
    cesta.write_text(json.dumps(preteky + [novy], ensure_ascii=False, indent=1), encoding="utf-8")
    return koren


class TestTextyStranok(unittest.TestCase):
    """Texty stránok z administrácie: stranky/polia.json (predvolené) a data/texty.json (prepisy)."""

    def test_polia_a_znacky_sedia(self):
        polia = zostav.nacitaj(zostav.KOREN / "stranky" / "polia.json")
        for sablona, d in polia["sablony"].items():
            text = (zostav.KOREN / "stranky" / sablona).read_text(encoding="utf-8")
            self.assertEqual(sorted(re.findall(r"\{\{t ([a-z0-9_]+)\}\}", text)), sorted(p["id"] for p in d["polia"]), sablona)

    def test_bez_prepisov_je_vystup_ako_predvolene_texty(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            (zdroj / "data" / "texty.json").write_text("{}", encoding="utf-8")
            hotove = zostav.zostav(Path(d) / "von", zdroj=zdroj)
            text = (hotove["klub"] / "index.html").read_text(encoding="utf-8")
            self.assertIn('<span class="lab">Bežecký klub · Čergovské pohorie</span>', text)
            self.assertIn("<p>Najlepšie pobehanie v širokom okolí. Veľa kopcov, lúk a výhľadov. Jednoducho <b>Čergov</b></p>", text)
            self.assertNotIn("{{", text)
            self.assertFalse((hotove["klub"] / "data" / "texty.json").exists())

    def test_prepis_textu_titulku_a_obrazka(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            texty = {"klub": {"index.html": {"titul": "Úvod <nový> & 'x'", "obrazok": "galeria/bezec-listie.jpg",
                                             "hero_stitok": "Nový štítok", "hero_text": "Text <b>tučne</b>", "preteky_nadpis": ""},
                              "404.html": {"nadpis": "Stratený"}},
                     "hreben": {"index.html": {"popis": "Nový popis"}, "404.html": {"nadpis": 5}},
                     "cudzí web": {"index.html": {"titul": "nič"}}}
            (zdroj / "data" / "texty.json").write_text(json.dumps(texty, ensure_ascii=False), encoding="utf-8")
            hotove = zostav.zostav(Path(d) / "von", zdroj=zdroj)
            text = (hotove["klub"] / "index.html").read_text(encoding="utf-8")
            self.assertIn("<title>Úvod &lt;nový&gt; &amp; &#x27;x&#x27;</title>", text)
            self.assertIn('<span class="lab">Nový&nbsp;štítok</span>', text)
            self.assertIn("<p>Text <b>tučne</b></p>", text)
            self.assertIn("<h2>Preteky</h2>", text)  # prázdny prepis = predvolený text
            self.assertIn('content="https://cergovrun.sk/galeria/bezec-listie.jpg"', text)
            self.assertIn("<h1>Stratený</h1>", (hotove["klub"] / "404.html").read_text(encoding="utf-8"))
            self.assertIn('content="Nový popis"', (hotove["hreben"] / "index.html").read_text(encoding="utf-8"))
            # nie-text (číslo) sa ignoruje, 404 iných webov sa nezmenila
            self.assertIn("<h1>Táto stránka sa na Čergove stratila.</h1>", (hotove["hreben"] / "404.html").read_text(encoding="utf-8"))
            self.assertIn("<h1>Táto stránka sa na Čergove stratila.</h1>", (hotove["umirak"] / "404.html").read_text(encoding="utf-8"))
            self.assertFalse((hotove["klub"] / "data" / "texty.json").exists())

    def test_neznama_znacka_v_sablone_je_chyba(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            sablona = zdroj / "stranky" / "404.html"
            sablona.write_text(sablona.read_text(encoding="utf-8").replace("{{t stitok}}", "{{t neexistuje}}"), encoding="utf-8")
            with self.assertRaises(KeyError):
                zostav.zostav(Path(d) / "von", zdroj=zdroj)


class TestNovyPretek(unittest.TestCase):
    """Pretek pridaný v administrácii (slug nie je kľúč webu) = web v podpriečinku klubu cergovrun.sk/<slug>/."""

    def test_slug(self):
        for ok in ("ab", "jarny-beh", "beh-2027", "a" * 40):
            self.assertTrue(zostav.je_slug(ok), ok)
        for zly in ("a", "a" * 41, "-ab", "ab-", "a--b", "../x", "a/b", "a\\b", "Ab", "jarný", "", None, 5, ".."):
            self.assertFalse(zostav.je_slug(zly), zly)

    def test_neplatny_slug_v_datach_je_chyba(self):
        stranky = zostav.nacitaj(zostav.KOREN / "stranky" / "stranky.json")
        with self.assertRaises(ValueError):
            zostav.nove_preteky(stranky, [{"slug": "../klub"}])
        with self.assertRaises(ValueError):
            zostav.nove_preteky(stranky, [{"slug": "_pretek"}])
        with self.assertRaises(ValueError):
            zostav.nove_preteky(stranky, [{"slug": "xy"}, {"slug": "xy"}])
        self.assertEqual(zostav.nove_preteky(stranky, [{"slug": "hreben"}, {"slug": "umirak"}]), [])

    def test_podpriecinok_klubu(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            hotove = zostav.zostav(Path(d) / "von", zdroj=zdroj)
            self.assertEqual(set(hotove), {"klub", "hreben", "umirak"})
            web = hotove["klub"] / "jarny-beh"
            text = (web / "index.html").read_text(encoding="utf-8")
            self.assertIn('data-web="jarny-beh"', text)
            self.assertIn("<title>Jarný beh &lt;Čergov&gt; · Čergovrun</title>", text)
            self.assertIn('content="Jarný beh &amp; spol."', text)
            self.assertIn('<meta property="og:url" content="https://cergovrun.sk/jarny-beh/">', text)
            self.assertNotIn("<base", text)  # vlastné kópie spoločných súborov, relatívne cesty od priečinka preteku
            for p in ("spolocne/styly.css", "spolocne/obsah.js", "data/preteky.json", "stranky/pretek/pretek.js", "stranky/pretek/pretek.css"):
                self.assertTrue((web / p).is_file(), p)
            self.assertFalse((web / "404.html").exists())
            self.assertFalse((web / ".htaccess").exists())
            self.assertTrue((hotove["klub"] / ".htaccess").exists())
            weby = json.loads(re.search(r'id="data-weby">(.*?)</script>', text).group(1))
            self.assertEqual(weby["jarny-beh"]["adresa"], "https://cergovrun.sk/jarny-beh/")
            # adresa je vo všetkých weboch (úvod klubu a prepínač pretekov na ňu odkazujú)
            self.assertIn('"jarny-beh": {"adresa": "https://cergovrun.sk/jarny-beh/"}', (hotove["hreben"] / "index.html").read_text(encoding="utf-8"))
            self.assertIn("https://cergovrun.sk/jarny-beh/", (hotove["klub"] / "index.html").read_text(encoding="utf-8"))

    def test_netlify_spoj(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            weby = zostav.nacitaj(zdroj / "weby.netlify.json")
            hotove = zostav.zostav(Path(d) / "_weby", zdroj=zdroj, weby=weby)
            koren = zostav.spoj(hotove, weby, Path(d) / "von")["cergovrun.netlify.app"]
            text = (koren / "jarny-beh" / "index.html").read_text(encoding="utf-8")
            self.assertIn('content="https://cergovrun.netlify.app/jarny-beh/"', text)

    def test_kolizia_s_priecinkom_klubu(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj", slug="novinky")
            with self.assertRaises(FileExistsError):
                zostav.zostav(Path(d) / "von", zdroj=zdroj)


if __name__ == "__main__":
    unittest.main()
