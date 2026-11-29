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

    def test_odkaz_na_subor_a_kotva_v_texte_stranky(self):
        """Text z editora: media/subory/… ide na adresu klubu, #id na adresu stránky (stránka má <base>); iné odkazy ostanú."""
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            krok = ('Vyplň <a href="media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a>, <a href="#klub-dane">kotva</a> ' +
                    'a <a href="https://example.sk/media/subory/x.pdf">cudzí</a>.')
            texty = {"klub": {"klub/index.html": {"dane_krok1": krok}, "index.html": {"hero_text": '<a href="media/subory/x.pdf">x</a>'}}}
            (zdroj / "data" / "texty.json").write_text(json.dumps(texty, ensure_ascii=False), encoding="utf-8")
            hotove = zostav.zostav(Path(d) / "von", zdroj=zdroj)
            text = (hotove["klub"] / "klub" / "index.html").read_text(encoding="utf-8")
            self.assertIn('<base href="../">', text)
            self.assertIn('<li>Vyplň <a href="https://cergovrun.sk/media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a>, ', text)
            self.assertIn('<a href="https://cergovrun.sk/klub/#klub-dane">kotva</a>', text)
            self.assertIn('<a href="https://example.sk/media/subory/x.pdf">cudzí</a>', text)
            self.assertIn('<a href="https://cergovrun.sk/media/subory/x.pdf">x</a>', (hotove["klub"] / "index.html").read_text(encoding="utf-8"))

    def test_odkaz_na_subor_vo_vlastnej_stranke_inom_webu(self):
        with tempfile.TemporaryDirectory() as d:
            zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
            vlastne = [{"id": 1, "web": "hreben", "slug": "cennik", "nazov": "Cenník", "uvod": "", "bloky": [
                {"nadpis": "", "text": '<p><a href="media/subory/cennik-1.pdf">PDF</a> <a href="#ceny">ceny</a></p>'}]}]
            (zdroj / "data" / "vlastne-stranky.json").write_text(json.dumps(vlastne, ensure_ascii=False), encoding="utf-8")
            text = (zostav.zostav(Path(d) / "von", zdroj=zdroj)["hreben"] / "cennik" / "index.html").read_text(encoding="utf-8")
            self.assertIn('<div class="vl-text"><p><a href="https://cergovrun.sk/media/subory/cennik-1.pdf">PDF</a> '
                          '<a href="https://behhrebenomcergova.cergovrun.sk/cennik/#ceny">ceny</a></p></div>', text)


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


VLASTNE = [
    {"id": 7, "web": "hreben", "slug": "ubytovanie", "nazov": "Ubytovanie <pri> trati", "uvod": "Kde spať & čo jesť.", "bloky": [
        {"nadpis": "Chata", "text": "<p>Teplá <b>voda</b> a <a href=\"https://example.com/\">mapa</a>.</p>", "obrazok": "media/chata.jpg",
         "alt": "Chata \"pod\" hrebeňom", "odkaz_text": "", "odkaz": "/klub/", "subor": "media/subory/cennik.pdf", "subor_text": "Cenník"},
        {"nadpis": "", "text": "", "obrazok": "", "alt": "len alt", "odkaz_text": "len text", "odkaz": "", "subor": "", "subor_text": ""},
        {"nadpis": "Len {{nadpis}}", "text": 5},
    ]},
    {"id": 8, "web": "klub", "slug": "prazdna", "nazov": "", "uvod": "", "bloky": []},
]


class TestVlastneStranky(unittest.TestCase):
    """Vlastné stránky z blokov (data/vlastne-stranky.json) na <web>/<slug>/."""

    def zostav_s(self, d, vlastne):
        zdroj = zdroj_s_pretekom(Path(d) / "zdroj")
        (zdroj / "data" / "vlastne-stranky.json").write_text(json.dumps(vlastne, ensure_ascii=False), encoding="utf-8")
        return zostav.zostav(Path(d) / "von", zdroj=zdroj)

    def test_stranka_z_blokov(self):
        with tempfile.TemporaryDirectory() as d:
            hotove = self.zostav_s(d, VLASTNE)
            text = (hotove["hreben"] / "ubytovanie" / "index.html").read_text(encoding="utf-8")
            self.assertIn("<title>Ubytovanie &lt;pri&gt; trati · Čergovrun</title>", text)
            self.assertIn('<meta name="description" content="Kde spať &amp; čo jesť.">', text)
            self.assertIn('<meta property="og:url" content="https://behhrebenomcergova.cergovrun.sk/ubytovanie/">', text)
            self.assertIn('<meta property="og:image" content="https://cergovrun.sk/media/chata.jpg">', text)
            self.assertIn('<base href="../">', text)
            self.assertIn('<h1 class="h2">Ubytovanie &lt;pri&gt; trati</h1>', text)
            self.assertIn('<p class="vl-uvod">Kde spať &amp; čo jesť.</p>', text)
            self.assertIn('<img src="https://cergovrun.sk/media/chata.jpg" alt="Chata &quot;pod&quot; hrebeňom"', text)
            self.assertIn('<div class="vl-text"><p>Teplá <b>voda</b> a <a href="https://example.com/">mapa</a>.</p></div>', text)
            self.assertIn('<a class="ghost" href="/klub/">/klub/</a> <a class="ghost" href="https://cergovrun.sk/media/subory/cennik.pdf" download>Cenník</a>', text)
            self.assertIn("<h2>Len {{nadpis}}</h2>", text)  # text z dát sa nevykladá ako značka
            self.assertEqual(text.count('<article class="vl-blok">'), 2)  # blok len s alt a textom odkazu sa nevypíše
            self.assertNotIn("len alt", text)
            self.assertTrue((hotove["hreben"] / "stranky" / "vlastna" / "vlastna.css").read_text(encoding="utf-8").startswith("#v-vlastna "))
            self.assertFalse((hotove["hreben"] / "data" / "vlastne-stranky.json").exists())
            prazdna = (hotove["klub"] / "prazdna" / "index.html").read_text(encoding="utf-8")
            self.assertIn('<h1 class="h2">prazdna</h1>', prazdna)
            self.assertNotIn("vl-bloky", prazdna)
            self.assertNotIn("vl-uvod", prazdna)
            self.assertFalse((hotove["umirak"] / "ubytovanie").exists())

    def test_bez_suboru_alebo_prazdny_zoznam(self):
        with tempfile.TemporaryDirectory() as d:
            hotove = self.zostav_s(d, [])
            self.assertFalse((hotove["klub"] / "stranky" / "vlastna").exists())

    def test_neplatna_adresa_je_chyba(self):
        for zle in ([{"web": "klub", "slug": "novinky"}], [{"web": "klub", "slug": "galeria"}], [{"web": "hreben", "slug": "en"}],
                    [{"web": "klub", "slug": "../x"}], [{"web": "_vlastna", "slug": "ab"}], [{"web": "iny", "slug": "ab"}],
                    [{"web": "klub", "slug": "ab"}, {"web": "klub", "slug": "ab"}]):
            with tempfile.TemporaryDirectory() as d, self.assertRaises(ValueError, msg=zle):
                self.zostav_s(d, zle)

    def test_rovnaky_slug_na_inom_webe_a_kolizia_s_pretekom(self):
        with tempfile.TemporaryDirectory() as d:
            hotove = self.zostav_s(d, [{"web": "klub", "slug": "ab"}, {"web": "hreben", "slug": "ab"}])
            self.assertTrue((hotove["klub"] / "ab" / "index.html").is_file())
            self.assertTrue((hotove["hreben"] / "ab" / "index.html").is_file())
        with tempfile.TemporaryDirectory() as d, self.assertRaises(FileExistsError):
            self.zostav_s(d, [{"web": "klub", "slug": "jarny-beh"}])  # tretí pretek má tú istú adresu


if __name__ == "__main__":
    unittest.main()
