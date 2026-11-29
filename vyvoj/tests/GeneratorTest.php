<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Generator\Css;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Py;
use Cergovrun\Generator\Sablona;
use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Import;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Generátor v PHP (krok 4). Zlaté súbory: zostav.py a PHP generátor sa spustia vždy čerstvo do dvoch dočasných
 * priečinkov a porovná sa zoznam priečinkov, súborov aj obsah bajt po bajte (z data/ aj z DB po importe).
 */
final class GeneratorTest extends DbTestCase
{
    private string $koren;
    /** @var list<string> */
    private array $docasne = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->koren = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->docasne as $d) {
            Subory::zmaz($d);
        }
        parent::tearDown();
    }

    // ---------- jednotlivé funkcie (rovnaké prípady ako nastroje/test_zostav.py) ----------

    public function testPredponaCss(): void
    {
        self::assertSame('#v-x .a{color:red}', Css::predpona('.a{color:red}', 'v-x'));
        self::assertSame('#v-x .a,#v-x .b>p{x:1}', Css::predpona('.a, .b>p{x:1}', 'v-x'));
        self::assertSame('#v-x .c{z:3}', Css::predpona(":root{--a:1}\nhtml{x:1}\nbody::before{y:2}\nhtml,.c{z:3}", 'v-x'));
        self::assertSame('#v-x .a{x:1}', Css::predpona('/* {x} */.a{x:1}', 'v-x'));
        $media = Css::predpona('@media(max-width:800px){.a{x:1}body{y:1}}', 'v-x');
        self::assertSame("@media(max-width:800px){\n#v-x .a{x:1}\n}", $media);
        self::assertSame('@keyframes k{0%{a:1}}', Css::predpona('@keyframes k{0%{a:1}}', 'v-x'));
        self::assertSame("#v-x bodyx{a:1}\n@import url(x.css);", Css::predpona("bodyx{a:1}\n@import url(x.css);", 'v-x'));
    }

    public function testNeuzavretyBlok(): void
    {
        $this->expectException(RuntimeException::class);
        Css::predpona('.a{x:1', 'v-x');
    }

    public function testPythonPomocky(): void
    {
        self::assertSame('&amp;&lt;&gt;&quot;&#x27;', Py::escape('&<>"\''));
        self::assertSame("a\x00", Py::strip("\f\u{A0} a\x00\n"), 'strip ako Python: \f a NBSP preč, \0 ostáva');
        self::assertSame('{"a": {"adresa": "https://x/é"}, "b": [1, true, null]}', Py::jsonDumps(['a' => ['adresa' => 'https://x/é'], 'b' => [1, true, null]]));
        self::assertSame(['netloc' => 'localhost:8001', 'path' => '/'], Py::urlsplit('http://localhost:8001/'));
        self::assertSame(['netloc' => 'x.sk', 'path' => ''], Py::urlsplit('https://x.sk'));
        self::assertTrue(Py::pravda('0'));
        self::assertFalse(Py::pravda(''));
        self::assertSame('/z/a/spolocne/b.css', Subory::cesta('/z/a', 'stranky/../spolocne/b.css'));
    }

    public function testDopln(): void
    {
        $weby = ['klub' => ['adresa' => 'https://k/']];
        self::assertSame('<a href="https://k/a&amp;b">1</a>', Sablona::dopln('<a href="{{ odkaz klub a&b }}">{{x}}</a>', ['x' => '1'], $weby));
        self::assertSame('https://k/g/x.jpg', Sablona::absolutna($weby, 'klub g/x.jpg'));
        foreach (['{{nic}}', '{{odkaz iny}}', '{{x y}}'] as $zla) {
            try {
                Sablona::dopln($zla, ['x' => '1'], $weby);
                self::fail("Značka {$zla} mala skončiť chybou");
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    // ---------- zlaté súbory: zhoda so zostav.py ----------

    /** @return array<string, array{list<string>}> */
    public static function rezimy(): array
    {
        return [
            'weby.json' => [[]],
            'nahlad' => [['--nahlad']],
            'netlify adresy' => [['--adresy', 'weby.netlify.json']],
            'netlify spoj' => [['--adresy', 'weby.netlify.json', '--spoj']],
            'nahlad spoj' => [['--nahlad', '--spoj']],
        ];
    }

    /**
     * @param list<string> $prepinace
     */
    #[DataProvider('rezimy')]
    public function testZhodaSoZostavPy(array $prepinace): void
    {
        $python = $this->python($prepinace);
        $php = $this->novyPriecinok();
        $this->php(new Generator($this->koren), $php, $prepinace);
        $this->porovnaj($python, $php);
    }

    /**
     * import data/ -> DB -> export -> generovanie musí dať to isté ako zostav.py nad data/.
     * @param list<string> $prepinace
     */
    #[DataProvider('rezimy')]
    public function testZhodaZDatabazy(array $prepinace): void
    {
        (new Import($this->db))->spusti($this->koren . '/data');
        $data = $this->novyPriecinok();
        (new Export($this->db))->spusti($data);
        $python = $this->python($prepinace);
        $php = $this->novyPriecinok();
        $this->php(new Generator($this->koren, $data), $php, $prepinace);
        $this->porovnaj($python, $php);
    }

    /**
     * Pretek pridaný v administrácii (tretí pretek v data/preteky.json): zostav.py --zdroj a PHP generátor dajú
     * bajtovo to isté vo všetkých režimoch (web v podpriečinku klubu, adresa vo všetkých weboch).
     * @param list<string> $prepinace
     */
    #[DataProvider('rezimy')]
    public function testZhodaSNovymPretekom(array $prepinace): void
    {
        $zdroj = $this->zdrojSPretekom('jarny-beh');
        $python = $this->python([...$prepinace, '--zdroj', $zdroj]);
        $php = $this->novyPriecinok();
        $this->php(new Generator($zdroj), $php, $prepinace);
        $this->porovnaj($python, $php);
        $najdene = glob($php . '/*/jarny-beh/index.html') ?: [];
        self::assertCount(1, $najdene, 'nový pretek je v podpriečinku webu klubu');
    }

    /**
     * Prepisy textov stránok (data/texty.json, Stránky v administrácii): zostav.py a PHP generátor dajú bajtovo to isté
     * vo všetkých režimoch aj s upravenými textami, titulkom, popisom, obrázkom a HTML poľom; texty.json sa na web nekopíruje.
     * @param list<string> $prepinace
     */
    #[DataProvider('rezimy')]
    public function testZhodaSPrepismiTextov(array $prepinace): void
    {
        $zdroj = $this->zdrojSTextami();
        $python = $this->python([...$prepinace, '--zdroj', $zdroj]);
        $php = $this->novyPriecinok();
        $this->php(new Generator($zdroj), $php, $prepinace);
        $this->porovnaj($python, $php);
        $index = (string) file_get_contents((glob($php . '/cergovrun.sk/index.html') ?: glob($php . '/*/index.html'))[0]);
        self::assertStringContainsString('Úvod &lt;nový&gt; &amp; &#x27;spol.&#x27;', $index);
        self::assertStringContainsString('<span class="lab">Nový štítok&nbsp;1</span>', $index);
        self::assertStringContainsString('<p>Nový <b>text</b> pod logom</p>', $index);
        self::assertStringNotContainsString('Bežecký klub · Čergovské pohorie', $index);
        self::assertStringContainsString('<h2>Preteky</h2>', $index, 'neupravené pole ostáva predvolené');
        // odkaz na súbor z knižnice (media/subory/…) ide na adresu webu klubu, kotva na adresu stránky (stránka má <base>)
        $klubStranka = (string) file_get_contents((glob($php . '/cergovrun.sk/klub/index.html') ?: glob($php . '/*/klub/index.html'))[0]);
        self::assertMatchesRegularExpression('~<li>Vyplň <a href="https?://[^"]+/media/subory/vyhlasenie-2026-a1b2c3d4\.pdf">Vyhlásenie</a> alebo <a href="https?://[^"]+/klub/#klub-dane">kotvu</a>\.</li>~', $klubStranka);
        self::assertCount(0, glob($php . '/*/data/texty.json') ?: [], 'prepisy sa na web nekopírujú');
    }

    /**
     * Vlastné stránky z blokov (data/vlastne-stranky.json, úprava 8): zostav.py a PHP generátor dajú bajtovo to isté
     * vo všetkých režimoch (stránka na Behu hrebeňom aj na klube, prázdny a čiastočný blok, escapovanie, {{…}} v texte).
     * @param list<string> $prepinace
     */
    #[DataProvider('rezimy')]
    public function testZhodaSVlastnymiStrankami(array $prepinace): void
    {
        $zdroj = $this->zdrojSPretekom('jarny-beh');
        file_put_contents("{$zdroj}/data/vlastne-stranky.json", json_encode(self::VLASTNE, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $python = $this->python([...$prepinace, '--zdroj', $zdroj]);
        $php = $this->novyPriecinok();
        $this->php(new Generator($zdroj), $php, $prepinace);
        $this->porovnaj($python, $php);
        $najdene = [...(glob($php . '/*/ubytovanie/index.html') ?: []), ...(glob($php . '/*/*/ubytovanie/index.html') ?: [])];
        self::assertCount(1, $najdene);
        $html = (string) file_get_contents($najdene[0]);
        self::assertStringContainsString('<h1 class="h2">Ubytovanie &lt;pri&gt; trati</h1>', $html);
        self::assertStringContainsString('<h2>Len {{nadpis}}</h2>', $html);
        self::assertMatchesRegularExpression('~<a href="https?://[^"]+/media/subory/cennik-1\.pdf">cenník</a>, <a href="https?://[^"]+/ubytovanie/#ceny">ceny</a>~', $html);
        self::assertSame(2, substr_count($html, '<article class="vl-blok">'));
        self::assertCount(0, glob($php . '/*/data/vlastne-stranky.json') ?: [], 'dáta vlastných stránok sa na web nekopírujú');
    }

    public function testVlastnaStrankaNeplatnaAdresa(): void
    {
        foreach ([[['web' => 'klub', 'slug' => 'novinky']], [['web' => 'hreben', 'slug' => 'en']], [['web' => 'klub', 'slug' => '../x']],
            [['web' => '_vlastna', 'slug' => 'ab']], [['web' => 'klub', 'slug' => 'ab'], ['web' => 'klub', 'slug' => 'ab']]] as $zle) {
            $zdroj = $this->zdrojSPretekom('jarny-beh');
            file_put_contents("{$zdroj}/data/vlastne-stranky.json", json_encode($zle));
            try {
                (new Generator($zdroj))->zostav($this->novyPriecinok());
                self::fail('chýba chyba pre ' . json_encode($zle));
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('vlastn', $e->getMessage());
            }
        }
    }

    private const VLASTNE = [
        ['id' => 7, 'web' => 'hreben', 'slug' => 'ubytovanie', 'nazov' => 'Ubytovanie <pri> trati', 'uvod' => 'Kde spať & čo jesť.', 'bloky' => [
            ['nadpis' => 'Chata', 'text' => '<p>Teplá <b>voda</b> a <a href="https://example.com/">mapa</a>, <a href="media/subory/cennik-1.pdf">cenník</a>, <a href="#ceny">ceny</a>.</p>', 'obrazok' => 'media/chata.jpg',
                'alt' => 'Chata "pod" hrebeňom', 'odkaz_text' => '', 'odkaz' => '/klub/', 'subor' => 'media/subory/cennik.pdf', 'subor_text' => 'Cenník'],
            ['nadpis' => '', 'text' => '', 'obrazok' => '', 'alt' => 'len alt', 'odkaz_text' => 'len text', 'odkaz' => '', 'subor' => '', 'subor_text' => ''],
            ['nadpis' => 'Len {{nadpis}}', 'text' => 5, 'subor' => 'media/subory/trat.gpx'],
        ]],
        ['id' => 8, 'web' => 'klub', 'slug' => 'prazdna', 'nazov' => '', 'uvod' => "Riadok\nďalší 'x'", 'bloky' => []],
    ];

    /** Kópia šablón a dát repa s data/texty.json (prepisy textov stránok). */
    private function zdrojSTextami(): string
    {
        $zdroj = $this->novyPriecinok();
        foreach (['spolocne', 'stranky', 'data', 'galeria'] as $p) {
            Subory::kopiruj("{$this->koren}/{$p}", "{$zdroj}/{$p}");
        }
        foreach (['weby.json', 'weby.netlify.json'] as $p) {
            copy("{$this->koren}/{$p}", "{$zdroj}/{$p}");
        }
        $texty = [
            'klub' => [
                'index.html' => ['titul' => "Úvod <nový> & 'spol.'", 'popis' => 'Nový popis "úvodu"', 'obrazok' => 'galeria/bezec-listie.jpg',
                    'hero_stitok' => "Nový štítok\u{A0}1", 'hero_text' => 'Nový <b>text</b> pod logom', 'novinky_odkaz' => ''],
                '404.html' => ['text' => 'Nenašlo sa <nič>.'],
                'klub/index.html' => ['dane_krok2' => 'IČO je:', 'dane_krok1' => 'Vyplň <a href="media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a> alebo <a href="#klub-dane">kotvu</a>.'],
            ],
            'hreben' => ['index.html' => ['titul' => 'Beh nový'], '404.html' => ['nadpis' => 'Hrebeň sa stratil']],
            'neexistujuci-web' => ['index.html' => ['titul' => 'nič']],
        ];
        file_put_contents("{$zdroj}/data/texty.json", json_encode($texty, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $zdroj;
    }

    public function testNovyPretekVPodpriecinkuKlubu(): void
    {
        $zdroj = $this->zdrojSPretekom('jarny-beh');
        $ciel = $this->novyPriecinok();
        $von = (new Generator($zdroj))->zverejni($ciel);
        self::assertSame(['klub', 'hreben', 'umirak'], array_keys($von), 'nový pretek nie je samostatný web, vymení sa s klubom');
        $web = "{$ciel}/cergovrun.sk/jarny-beh";
        $html = (string) file_get_contents("{$web}/index.html");
        self::assertStringContainsString('data-web="jarny-beh"', $html);
        self::assertStringContainsString('<meta property="og:url" content="https://cergovrun.sk/jarny-beh/">', $html);
        self::assertStringContainsString('<link rel="stylesheet" href="spolocne/styly.css">', $html);
        self::assertStringNotContainsString('<base', $html);
        foreach (['spolocne/obsah.js', 'spolocne/grafika/favicon.svg', 'data/preteky.json', 'data/trate.json', 'stranky/pretek/pretek.js', 'stranky/pretek/pretek.css'] as $p) {
            self::assertFileExists("{$web}/{$p}");
        }
        self::assertFileDoesNotExist("{$web}/404.html");
        self::assertFileDoesNotExist("{$web}/.htaccess");
        self::assertFileDoesNotExist("{$web}/en/index.html", 'bez anglických textov nie je EN stránka');
        self::assertDirectoryDoesNotExist("{$ciel}/jarny-beh");
        self::assertStringContainsString('"jarny-beh": {"adresa": "https://cergovrun.sk/jarny-beh/"}',
            (string) file_get_contents("{$ciel}/behhrebenomcergova.cergovrun.sk/index.html"));
        // pretek zmizne z dát -> po ďalšom zverejnení zmizne aj jeho priečinok (klub sa vymení celý)
        copy("{$this->koren}/data/preteky.json", "{$zdroj}/data/preteky.json");
        (new Generator($zdroj))->zverejni($ciel);
        self::assertDirectoryDoesNotExist($web);
        self::assertFileExists("{$ciel}/cergovrun.sk/index.html");
    }

    public function testNovyPretekAnglickaStranka(): void
    {
        $zdroj = $this->zdrojSPretekom('jarny-beh');
        file_put_contents("{$zdroj}/data/preteky.en.json", json_encode([['slug' => 'jarny-beh', 'nazov' => 'Spring Run']]));
        $ciel = $this->novyPriecinok();
        (new Generator($zdroj))->zostav($ciel);
        $en = (string) file_get_contents("{$ciel}/cergovrun.sk/jarny-beh/en/index.html");
        self::assertStringContainsString('<html lang="en" data-web="jarny-beh">', $en);
        self::assertStringContainsString('<title>Spring Run · Čergovrun</title>', $en);
        self::assertStringContainsString('<base href="../">', $en);
        self::assertStringContainsString('https://cergovrun.sk/jarny-beh/en/', $en);
        self::assertStringContainsString('<a class="lang" href="en/"', (string) file_get_contents("{$ciel}/cergovrun.sk/jarny-beh/index.html"));
    }

    public function testNovyPretekMenuASekcie(): void
    {
        $zdroj = $this->zdrojSPretekom('jarny-beh');
        file_put_contents("{$zdroj}/data/nastavenia.json", json_encode([
            'menu' => ['jarny-beh' => [['stranka' => 'novinky', 'sk' => 'Správy z behu', 'en' => '']]],
            'sekcie' => ['jarny-beh' => [['id' => 'partneri', 'zobraz' => false], ['id' => 'trat', 'zobraz' => true]]],
        ], JSON_UNESCAPED_UNICODE));
        $ciel = $this->novyPriecinok();
        (new Generator($zdroj))->zostav($ciel);
        $html = (string) file_get_contents("{$ciel}/cergovrun.sk/jarny-beh/index.html");
        self::assertStringContainsString('>Správy z behu</a>', $html);
        self::assertMatchesRegularExpression('/<section class="band wrap" id="partneri" hidden/', $html);
        $hreben = (string) file_get_contents("{$ciel}/behhrebenomcergova.cergovrun.sk/index.html");
        self::assertStringNotContainsString('Správy z behu', $hreben, 'menu nového preteku sa týka len jeho webu');
        self::assertStringNotContainsString('id="partneri" hidden', $hreben);
    }

    public function testNovyPretekNeplatnySlugAleboKolizia(): void
    {
        foreach (['../klub', 'novinky'] as $slug) {
            $zdroj = $this->zdrojSPretekom($slug);
            try {
                (new Generator($zdroj))->zostav($this->novyPriecinok());
                self::fail("slug {$slug} mal skončiť chybou");
            } catch (RuntimeException $e) {
                self::assertMatchesRegularExpression('/neplatný slug|už obsadil/', $e->getMessage());
            }
        }
    }

    // ---------- zverejnenie: výmena premenovaním ----------

    public function testZverejnenieVymeniLenWeby(): void
    {
        $ciel = $this->novyPriecinok();
        Subory::zapis("{$ciel}/cergovrun.sk/stary.txt", 'x');
        Subory::zapis("{$ciel}/iny/subor.txt", 'ostane');
        $von = (new Generator($this->koren))->zverejni($ciel);
        self::assertSame(['klub', 'hreben', 'umirak'], array_keys($von));
        self::assertFileDoesNotExist("{$ciel}/cergovrun.sk/stary.txt");
        self::assertFileExists("{$ciel}/cergovrun.sk/index.html");
        self::assertFileExists("{$ciel}/iny/subor.txt");
        $zvysky = array_filter(scandir($ciel), static fn (string $n): bool => str_starts_with($n, '.'));
        self::assertSame(['.', '..'], array_values($zvysky), 'po zverejnení neostanú dočasné priečinky');
    }

    public function testChybaNezmeniCiel(): void
    {
        $zdroj = $this->novyPriecinok();
        foreach (['spolocne', 'stranky', 'data', 'galeria'] as $p) {
            Subory::kopiruj("{$this->koren}/{$p}", "{$zdroj}/{$p}");
        }
        copy("{$this->koren}/weby.json", "{$zdroj}/weby.json");
        unlink("{$zdroj}/stranky/pretek/pretek.html");
        $ciel = $this->novyPriecinok();
        Subory::zapis("{$ciel}/cergovrun.sk/index.html", 'stary web');
        try {
            (new Generator($zdroj))->zverejni($ciel);
            self::fail('Chýbajúca šablóna mala skončiť chybou');
        } catch (RuntimeException) {
            self::assertSame('stary web', file_get_contents("{$ciel}/cergovrun.sk/index.html"));
            self::assertSame(['.', '..', 'cergovrun.sk'], scandir($ciel));
        }
    }

    public function testCliOdmietneRepo(): void
    {
        $php = PHP_BINARY;
        // relatívne cesty: php.exe na Windows neotvorí argument s diakritikou mimo kódovej stránky
        foreach (['.', 'data'] as $ciel) {
            [$kod, , $chyba] = $this->spusti([$php, 'app/generuj.php', $ciel]);
            self::assertSame(1, $kod);
            self::assertStringContainsString('mimo repa', $chyba);
        }
    }

    // ---------- pomocné ----------

    /** Kópia šablón a dát repa s tretím pretekom $slug v data/preteky.json (ako zdroj_s_pretekom v test_zostav.py). */
    private function zdrojSPretekom(string $slug): string
    {
        $zdroj = $this->novyPriecinok();
        foreach (['spolocne', 'stranky', 'data', 'galeria'] as $p) {
            Subory::kopiruj("{$this->koren}/{$p}", "{$zdroj}/{$p}");
        }
        foreach (['weby.json', 'weby.netlify.json'] as $p) {
            copy("{$this->koren}/{$p}", "{$zdroj}/{$p}");
        }
        $preteky = Py::citajJson("{$zdroj}/data/preteky.json");
        $preteky[] = ['slug' => $slug, 'nazov' => 'Jarný beh <Čergov>', 'popis' => 'Jarný beh & spol.', 'hlavny' => false] + $preteky[1];
        file_put_contents("{$zdroj}/data/preteky.json", json_encode($preteky, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $zdroj;
    }

    private function novyPriecinok(): string
    {
        $d = sys_get_temp_dir() . '/cergovrun-gen-' . bin2hex(random_bytes(4));
        mkdir($d);
        $this->docasne[] = $d;
        return str_replace('\\', '/', $d);
    }

    /** Spustí `python nastroje/zostav.py --ciel <dočasný> ...` a vráti priečinok s výstupom. */
    private function python(array $prepinace): string
    {
        $ciel = $this->novyPriecinok();
        [$kod, , $chyba] = $this->spusti(['python', $this->koren . '/nastroje/zostav.py', '--ciel', $ciel, ...$prepinace]);
        if ($kod !== 0) {
            self::fail("zostav.py skončil kódom {$kod}: {$chyba}");
        }
        return $ciel;
    }

    /** To isté ako generuj.php s prepínačmi zostav.py (--nahlad, --adresy, --spoj). */
    private function php(Generator $generator, string $ciel, array $prepinace): void
    {
        $i = array_search('--adresy', $prepinace, true);
        $weby = $i === false ? null : $generator->weby($this->koren . '/' . $prepinace[$i + 1]);
        $generator->zverejni($ciel, in_array('--nahlad', $prepinace, true), $weby, in_array('--spoj', $prepinace, true));
    }

    /** @return array{int, string, string} */
    private function spusti(array $prikaz): array
    {
        $env = getenv() + ['PYTHONIOENCODING' => 'utf-8'];
        $proces = proc_open($prikaz, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rury, $this->koren, $env);
        if (!is_resource($proces)) {
            self::fail('Príkaz sa nepodarilo spustiť: ' . $prikaz[0]);
        }
        $vystup = stream_get_contents($rury[1]);
        $chyba = stream_get_contents($rury[2]);
        fclose($rury[1]);
        fclose($rury[2]);
        return [proc_close($proces), (string) $vystup, (string) $chyba];
    }

    /** Zoznam priečinkov a súborov (aj .htaccess) a obsah bajt po bajte. */
    private function porovnaj(string $python, string $php): void
    {
        $a = $this->obsah($python);
        $b = $this->obsah($php);
        self::assertGreaterThan(50, count($a), 'zostav.py vytvoril podozrivo málo súborov');
        self::assertSame(array_keys($a), array_keys($b), 'zoznam súborov a priečinkov sa líši');
        foreach ($a as $cesta => $hash) {
            self::assertSame($hash, $b[$cesta], "obsah sa líši: {$cesta}");
        }
    }

    /** @return array<string, string> relatívna cesta => SHA-256 (priečinok = 'dir') */
    private function obsah(string $koren): array
    {
        $von = [];
        $polozky = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($koren, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($polozky as $p) {
            $rel = str_replace('\\', '/', substr($p->getPathname(), strlen($koren) + 1));
            $von[$rel] = $p->isDir() ? 'dir' : hash_file('sha256', $p->getPathname());
        }
        ksort($von, SORT_STRING);
        return $von;
    }
}
