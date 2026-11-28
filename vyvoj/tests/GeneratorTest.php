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
