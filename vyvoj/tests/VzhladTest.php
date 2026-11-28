<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\SablonaVzhladu;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Admin\VzhladAkcie;
use Cergovrun\Generator\Subory;
use Cergovrun\Generator\Vzhlad;
use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Typy;
use Cergovrun\Obsah\Zverejnenie;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Krok 11: Vzhľad webu. Ukladanie a validácia (adresy len http/https, prázdne hodnoty, poradie), vykreslenie menu a pätičky
 * v SK aj EN, prepínač jazyka, roly a CSRF, história s Vrátiť a to, že bez nastavení je výstup nezmenený.
 */
final class VzhladTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const KLUB = 'cergovrun.sk';
    private const HREBEN = 'behhrebenomcergova.cergovrun.sk';
    private const UMIRAK = 'cergovskyumirak.cergovrun.sk';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-vzhlad-test-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp);
        $u = new Pouzivatelia($this->db);
        $u->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        $u->vytvor('admin@example.sk', 'Adm', 'admin', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->relaciaData = [];
    }

    protected function tearDown(): void
    {
        Subory::zmaz($this->tmp);
    }

    private function zverejnenie(): Zverejnenie
    {
        return new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad');
    }

    private function app(): Aplikacia
    {
        $posta = new class implements Posta {
            public function posli(string $komu, string $predmet, string $text): void
            {
            }
        };
        $relacia = new Relacia($this->relaciaData, static function (): void {
        }, $this->hodiny());
        $pouzivatelia = new Pouzivatelia($this->db);
        $vzhlad = new VzhladAkcie(new Nastavenia($this->db, $this->hodiny()), $this->zverejnenie(), $this->repo, $relacia, '/admin/');
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, null, null, null, $vzhlad);
    }

    /** @param array<string, string> $get */
    private function get(string $akcia, array $get = []): Odpoved
    {
        return $this->app()->spracuj(new Poziadavka('GET', ['a' => $akcia] + $get, [], '10.0.0.1'));
    }

    /** @param array<string, mixed> $post */
    private function post(string $akcia, array $post = [], bool $sCsrf = true): Odpoved
    {
        if ($sCsrf) {
            $post['csrf'] = (string) ($this->relaciaData['csrf'] ?? '');
        }
        return $this->app()->spracuj(new Poziadavka('POST', ['a' => $akcia], $post, '10.0.0.1'));
    }

    private function prihlas(string $email = 'admin@example.sk'): void
    {
        $this->relaciaData = [];
        $this->get('prihlasenie');
        self::assertSame(303, $this->post('prihlasenie', ['email' => $email, 'heslo' => self::HESLO])->status);
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    private function webSubor(string $web, string $cesta): ?string
    {
        $subor = $this->tmp . '/web/' . $web . '/' . $cesta;
        return is_file($subor) ? (string) file_get_contents($subor) : null;
    }

    /** @return list<string> texty odkazov v menu hotovej stránky */
    private function menu(string $html): array
    {
        self::assertSame(1, preg_match('~<nav aria-label="[^"]*" id="menu">(.*?)</nav>~s', $html, $m));
        preg_match_all('~<a\b[^>]*>([^<]*)</a>~', $m[1], $a);
        return array_map(static fn (string $t): string => html_entity_decode($t, ENT_QUOTES | ENT_HTML5), $a[1]);
    }

    /** @return array<string, array<string, string>> */
    private static function riadky(array ...$r): array
    {
        $von = [];
        foreach ($r as $i => $polozka) {
            $von[$i] = ['stranka' => $polozka[0], 'sk' => $polozka[1], 'en' => $polozka[2] ?? ''];
        }
        return $von;
    }

    private function ulozMenu(string $web, array $riadky, string $akcia = 'uloz'): Odpoved
    {
        return $this->post('vzhlad_menu', ['web' => $web, 'akcia' => $akcia, 'polozka' => $riadky]);
    }

    private function nastaveniaVDb(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM adm_nastavenia WHERE kluc LIKE 'vzhlad.%'")->fetchColumn();
    }

    // ---------------------------------------------------------------- čisté funkcie

    /** @return array<string, array{0:string, 1:bool}> */
    public static function adresy(): array
    {
        return [
            'https' => ['https://www.facebook.com/x', true],
            'http' => ['http://example.sk/a?b=1#c', true],
            'veľké písmená' => ['HTTPS://example.sk', true],
            'javascript' => ['javascript:alert(1)', false],
            'data' => ['data:text/html,<script>', false],
            'mailto' => ['mailto:a@b.sk', false],
            'ftp' => ['ftp://example.sk', false],
            'bez schémy' => ['//example.sk/x', false],
            'relatívna' => ['/admin/', false],
            'bez hostiteľa' => ['https://', false],
            'medzera' => ['https://example.sk/a b', false],
            'úvodzovka' => ['https://example.sk/"onclick="x', false],
            'zalomenie' => ["https://example.sk/\nx", false],
            'zátvorka' => ['https://example.sk/<b>', false],
            'prázdna' => ['', false],
            'príliš dlhá' => ['https://example.sk/' . str_repeat('a', 300), false],
        ];
    }

    #[DataProvider('adresy')]
    public function testAdresaJeLenHttpAHttps(string $url, bool $platna): void
    {
        self::assertSame($platna, Vzhlad::jeUrl($url));
    }

    public function testNeplatneUlozeneDataSaZahodiaAPrazdneNieSuNastavene(): void
    {
        self::assertNull(Vzhlad::menuZDat(null));
        self::assertNull(Vzhlad::menuZDat([]));
        self::assertNull(Vzhlad::menuZDat(['a' => 1]));
        self::assertNull(Vzhlad::menuZDat([['stranka' => 'neexistuje', 'sk' => 'X']]));
        self::assertSame([['stranka' => 'novinky', 'sk' => 'Novinky', 'en' => '']], Vzhlad::menuZDat([5, ['stranka' => 'novinky'], ['stranka' => 'x']]));
        self::assertNull(Vzhlad::patikaZDat(null));
        self::assertNull(Vzhlad::patikaZDat([]));
        self::assertNull(Vzhlad::patikaZDat(['siete' => ['facebook' => 'javascript:alert(1)'], 'odkazy' => [['sk' => 'x', 'url' => 'ftp://x']]]));
        $p = Vzhlad::patikaZDat(['text' => ['sk' => 'Ahoj'], 'siete' => ['strava' => 'https://strava.com/x', 'facebook' => 'zle']]);
        self::assertSame('Ahoj', $p['text']['sk']);
        self::assertSame('', $p['siete']['facebook']);
        self::assertSame('https://strava.com/x', $p['siete']['strava']);
    }

    public function testOverMenuPrazdneDuplicitaDlzkaANeznamaStranka(): void
    {
        [, $chyby] = Nastavenia::overMenu([]);
        self::assertStringContainsString('aspoň jednu položku', $chyby[0]);
        [, $chyby] = Nastavenia::overMenu(self::riadky(['', '', ''], ['', 'x']));
        self::assertCount(1, $chyby, 'prázdne riadky sa preskočia, ostane „aspoň jedna“');

        [$polozky, $chyby] = Nastavenia::overMenu(self::riadky(['novinky', ' Novinky ', ''], ['', ''], ['preteky', 'Preteky', 'Races']));
        self::assertSame([], $chyby);
        self::assertSame([['stranka' => 'novinky', 'sk' => 'Novinky', 'en' => ''], ['stranka' => 'preteky', 'sk' => 'Preteky', 'en' => 'Races']], $polozky);

        [, $chyby] = Nastavenia::overMenu(self::riadky(['novinky', 'A'], ['novinky', 'B']));
        self::assertStringContainsString('už raz', implode(' ', $chyby));
        [, $chyby] = Nastavenia::overMenu(self::riadky(['hack', 'A']));
        self::assertStringContainsString('neznáma stránka', implode(' ', $chyby));
        [, $chyby] = Nastavenia::overMenu(self::riadky(['novinky', '']));
        self::assertStringContainsString('slovenský názov je povinný', implode(' ', $chyby));
        [, $chyby] = Nastavenia::overMenu(self::riadky(['novinky', str_repeat('x', 41)]));
        self::assertStringContainsString('najviac 40', implode(' ', $chyby));
        [, $chyby] = Nastavenia::overMenu(self::riadky(['novinky', "a\nb"]));
        self::assertStringContainsString('nepovolené znaky', implode(' ', $chyby));
        $vela = [];
        foreach (array_keys(Vzhlad::STRANKY) as $k) {
            $vela[] = [$k, 'x'];
        }
        $vela[] = ['novinky', 'x'];
        [, $chyby] = Nastavenia::overMenu(self::riadky(...$vela));
        self::assertStringContainsString('najviac 8', implode(' ', $chyby));
        [, $chyby] = Nastavenia::overMenu('nie pole');
        self::assertNotSame([], $chyby);
    }

    public function testOverPatikuPrazdnaAdresyAOdkazy(): void
    {
        [$p, $chyby] = Nastavenia::overPatiku([]);
        self::assertNull($p, 'všetko prázdne = pätička zo šablón');
        self::assertSame([], $chyby);

        [$p, $chyby] = Nastavenia::overPatiku(['facebook' => 'javascript:alert(1)', 'instagram' => 'https://instagram.com/x', 'strava' => 'ftp://x',
            'text_sk' => '© Čergovrun', 'odkaz' => [['sk' => 'Web', 'url' => 'data:text/html,x'], ['sk' => 'Len názov'], ['url' => 'https://a.sk']]]);
        self::assertNull($p);
        self::assertCount(5, $chyby, implode("\n", $chyby));
        self::assertStringContainsString('Facebook: adresa musí začínať http://', $chyby[0]);
        self::assertStringContainsString('Odkaz 2: treba názov aj adresu', implode(' ', $chyby));
        self::assertStringContainsString('Odkaz 3: treba názov aj adresu', implode(' ', $chyby));

        [$p, $chyby] = Nastavenia::overPatiku(['text_sk' => ' © Čergovrun ', 'text_en' => '', 'kontakt_sk' => 'Meno · +421', 'facebook' => 'https://fb.com/x',
            'odkaz' => [['sk' => 'Zásady', 'en' => 'Policy', 'url' => 'https://a.sk/z'], ['sk' => '', 'en' => '', 'url' => '']]]);
        self::assertSame([], $chyby);
        self::assertSame('© Čergovrun', $p['text']['sk']);
        self::assertSame([['sk' => 'Zásady', 'en' => 'Policy', 'url' => 'https://a.sk/z']], $p['odkazy']);

        [, $chyby] = Nastavenia::overPatiku(['text_sk' => str_repeat('x', 201)]);
        self::assertStringContainsString('najviac 200', $chyby[0]);
    }

    public function testOdkazyPatickyPrijmuRelativneCestyAKotvy(): void
    {
        $platne = [['sk' => 'Klub', 'url' => '/klub/'], ['sk' => 'Dane', 'url' => 'klub/#klub-dane'], ['sk' => 'Kotva', 'url' => '#preteky'],
            ['sk' => 'Web', 'url' => 'https://a.sk/x']];
        [$p, $chyby] = Nastavenia::overPatiku(['odkaz' => $platne]);
        self::assertSame([], $chyby);
        self::assertSame(['/klub/', 'klub/#klub-dane', '#preteky', 'https://a.sk/x'], array_column($p['odkazy'], 'url'));
        self::assertCount(4, Vzhlad::patikaZDat($p)['odkazy'], 'uložený tvar sa načíta späť');

        foreach (['javascript:alert(1)', '//evil.example', '/x:y', 'data:text/html,x', '/a b'] as $zle) {
            [$p, $chyby] = Nastavenia::overPatiku(['odkaz' => [['sk' => 'X', 'url' => $zle]]]);
            self::assertNull($p, $zle);
            self::assertStringContainsString('Odkaz 1: adresa musí začínať http:// alebo https:// alebo byť cesta na webe', implode(' ', $chyby), $zle);
        }
        self::assertSame([], Vzhlad::patikaZDat(['text' => ['sk' => 'a'], 'odkazy' => [['sk' => 'X', 'url' => '//evil.example']]])['odkazy'], 'neplatné z uložených dát preč');

        $h = Vzhlad::patika("<footer>\n<div class=\"foot\"></div>\n</footer>", Vzhlad::patikaZDat(['text' => ['sk' => 'a'], 'odkazy' => [['sk' => 'Dane', 'url' => 'klub/#klub-dane']]]), 'sk', []);
        self::assertStringContainsString('<a href="klub/#klub-dane" rel="noopener">Dane</a>', $h);
    }

    public function testPredvolenaPatickaZodpovedaStatickejPaticke(): void
    {
        $p = Vzhlad::patikaZDat(SablonaVzhladu::predvolenaPatika());
        self::assertNotNull($p, 'všetky predvolené adresy prejdú validáciou');
        self::assertSame(['O nás', '2 % dane', 'Beh hrebeňom Čergova', 'Čergovský umirak'], array_column($p['odkazy'], 'sk'));
        $h = Vzhlad::patika((string) file_get_contents(dirname(__DIR__, 2) . '/stranky/klub/uvod.html'), $p, 'sk', ['klub' => ['adresa' => 'https://cergovrun.sk/']]);
        self::assertStringContainsString('https://www.instagram.com/beh_hrebenom_cergova/', $h);
        self::assertStringNotContainsString('zasrun', $h);
        self::assertStringNotContainsString('Pridaj sa', $h);
    }

    public function testNavMenuSkAEnEscapujeAPrepinac(): void
    {
        $weby = ['klub' => ['adresa' => 'https://cergovrun.sk/'], 'hreben' => ['adresa' => 'https://h.cergovrun.sk/']];
        $html = "<header><nav aria-label=\"Hlavné menu\" id=\"menu\">\n   <a href=\"x\">Stare</a>\n  </nav></header>";
        $polozky = [['stranka' => 'novinky', 'sk' => 'Správy <b> & {{web}}', 'en' => 'News "x"'], ['stranka' => 'hreben', 'sk' => 'Hrebeň', 'en' => '']];

        $sk = Vzhlad::nav($html, $polozky, 'sk', $weby, '');
        self::assertStringContainsString('aria-label="Hlavné menu"', $sk);
        self::assertStringContainsString('<a href="https://cergovrun.sk/novinky/">Správy &lt;b&gt; &amp; {{web}}</a><a href="https://h.cergovrun.sk/">Hrebeň</a>', $sk);
        self::assertStringNotContainsString('Stare', $sk);
        self::assertStringNotContainsString('class="lang"', $sk);

        $en = Vzhlad::nav($html, $polozky, 'en', $weby, 'sk');
        self::assertStringContainsString('aria-label="Main menu"', $en);
        self::assertStringContainsString('>News &quot;x&quot;</a><a href="https://h.cergovrun.sk/">Ridge Run of Čergov</a>
  </nav><a class="lang" href="./" hreflang="sk"', $en, 'prázdny EN názov = základný anglický; prepínač za menu');

        // bez položiek ostane menu zo šablóny, len pribudne prepínač
        $len = Vzhlad::nav($html, null, 'sk', $weby, 'en');
        self::assertStringContainsString("<a href=\"x\">Stare</a>\n  </nav><a class=\"lang\" href=\"en/\" hreflang=\"en\"", $len);
        self::assertStringContainsString("</a>\n  </nav>", $len, 'pôvodné odsadenie ostalo');
        // stránka bez menu (napr. neznáma šablóna) sa nezmení
        self::assertSame('<p>x</p>', Vzhlad::nav('<p>x</p>', $polozky, 'sk', $weby, 'en'));
    }

    // ---------------------------------------------------------------- odkazy a kotvy v menu

    /** @return array<string, array{0:string, 1:bool}> */
    public static function adresyMenu(): array
    {
        return [
            'https' => ['https://www.example.sk/a?b=1', true],
            'cesta' => ['/klub/', true],
            'relatívna' => ['klub/#klub-dane', true],
            'kotva' => ['#preteky', true],
            'javascript' => ['javascript:alert(1)', false],
            'JavaScript veľkými' => ['JaVaScRiPt:alert(1)', false],
            'schéma za lomítkom' => ['/x/javascript:alert(1)', false],
            'data' => ['data:text/html,x', false],
            'mailto' => ['mailto:a@b.sk', false],
            'bez schémy s hostom' => ['//evil.example/x', false],
            'úvodzovka' => ['/a"onmouseover="x', false],
            'medzera' => ['/a b', false],
            'zalomenie' => ["/a\nb", false],
            'spätné lomítko' => ['/\\evil.example', false],
            'prázdna' => ['', false],
            'príliš dlhá' => ['/' . str_repeat('a', 300), false],
        ];
    }

    #[DataProvider('adresyMenu')]
    public function testAdresaMenuJeHttpHttpsAleboRelativnaCesta(string $adresa, bool $platna): void
    {
        self::assertSame($platna, Vzhlad::jeAdresaMenu($adresa));
    }

    /** @return array<string, array{0:string, 1:bool}> */
    public static function kotvy(): array
    {
        return [
            'klub-dane' => ['klub-dane', true],
            'číslice' => ['d2', true],
            'veľké písmená' => ['Klub', false],
            'diakritika' => ['daň', false],
            'medzera' => ['a b', false],
            'mriežka' => ['#klub', false],
            'podčiarkovník' => ['a_b', false],
            'pomlčka na kraji' => ['-a', false],
            'dvojitá pomlčka' => ['a--b', false],
            'prázdna' => ['', false],
            'príliš dlhá' => [str_repeat('a', 61), false],
        ];
    }

    #[DataProvider('kotvy')]
    public function testKotvaMaLenMalePismenaCisliceAPomlcky(string $kotva, bool $platna): void
    {
        self::assertSame($platna, Vzhlad::jeKotva($kotva));
    }

    public function testStaryFormatBezTypuSaNezmeniANovePolozkyMajuTypAPolia(): void
    {
        $stary = [['stranka' => 'novinky', 'sk' => 'Novinky', 'en' => 'News']];
        self::assertSame($stary, Vzhlad::menuZDat($stary), 'položka bez typu ostane s troma kľúčmi (export a uložené dáta sa nemenia)');
        $nove = [
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => 'https://example.sk/x', 'sk' => 'Eshop', 'en' => 'Shop'],
        ];
        self::assertSame($nove, Vzhlad::menuZDat($nove));
        // neplatné sa zahodia: zlá kotva, javascript:, odkaz bez názvu, neznámy druh
        self::assertNull(Vzhlad::menuZDat([
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'Zla Kotva', 'sk' => 'x'],
            ['typ' => 'odkaz', 'url' => 'javascript:alert(1)', 'sk' => 'x'],
            ['typ' => 'odkaz', 'url' => 'https://example.sk/', 'sk' => ''],
            ['typ' => 'iny', 'stranka' => 'klub', 'sk' => 'x'],
        ]));
    }

    public function testOverMenuOdkazAKotva(): void
    {
        [$polozky, $chyby] = Nastavenia::overMenu([
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => ' klub-dane ', 'url' => 'ignoruje sa', 'sk' => '2 %', 'en' => 'Tax 2 %'],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-clenstvo', 'sk' => 'Členstvo'],
            ['typ' => 'odkaz', 'stranka' => 'novinky', 'url' => 'https://example.sk/a', 'kotva' => 'x', 'sk' => 'Eshop'],
            ['typ' => 'odkaz', 'url' => '/klub/', 'sk' => 'Cesta'],
            ['typ' => 'odkaz', 'url' => '', 'sk' => ''],
            ['typ' => 'kotva', 'stranka' => '', 'kotva' => ''],
            ['typ' => 'stranka', 'stranka' => 'klub', 'sk' => 'O klube'],
        ]);
        self::assertSame([], $chyby, 'kotvy na tej istej stránke a stránka + kotva na nej nie sú duplicita');
        self::assertSame([
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => 'Tax 2 %'],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-clenstvo', 'sk' => 'Členstvo', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => 'https://example.sk/a', 'sk' => 'Eshop', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => '/klub/', 'sk' => 'Cesta', 'en' => ''],
            ['stranka' => 'klub', 'sk' => 'O klube', 'en' => ''],
        ], $polozky);

        foreach ([
            [['typ' => 'odkaz', 'url' => 'javascript:alert(1)', 'sk' => 'x'], 'odkaz musí začínať'],
            [['typ' => 'odkaz', 'url' => '//evil.example', 'sk' => 'x'], 'odkaz musí začínať'],
            [['typ' => 'odkaz', 'url' => 'https://example.sk', 'sk' => ''], 'slovenský názov je povinný'],
            [['typ' => 'odkaz', 'url' => '', 'sk' => 'Bez adresy'], 'odkaz musí začínať'],
            [['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'Zla Kotva', 'sk' => 'x'], 'kotva smie mať len'],
            [['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => '', 'sk' => 'x'], 'kotva smie mať len'],
            [['typ' => 'kotva', 'stranka' => '', 'kotva' => 'klub-dane', 'sk' => 'x'], 'vyberte stránku'],
            [['typ' => 'kotva', 'stranka' => 'hack', 'kotva' => 'klub-dane', 'sk' => 'x'], 'neznáma stránka'],
            [['typ' => 'hack', 'stranka' => 'klub', 'sk' => 'x'], 'neznámy druh'],
        ] as [$riadok, $ocakavane]) {
            [, $chyby] = Nastavenia::overMenu([$riadok]);
            self::assertStringContainsString($ocakavane, implode(' ', $chyby), json_encode($riadok, JSON_UNESCAPED_UNICODE));
        }
    }

    public function testNavVykresliOdkazAKotvuSEscapovanimASkEnNazvami(): void
    {
        $weby = ['klub' => ['adresa' => 'https://cergovrun.sk/'], 'hreben' => ['adresa' => 'https://h.cergovrun.sk/']];
        $html = "<header><nav aria-label=\"Hlavné menu\" id=\"menu\">\n   <a href=\"x\">Stare</a>\n  </nav></header>";
        $polozky = [
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => 'Tax 2 %'],
            ['typ' => 'kotva', 'stranka' => 'preteky', 'kotva' => 'x', 'sk' => 'Preteky', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => 'https://example.sk/a?x=1&y="2"', 'sk' => 'Eshop <b>', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => '/klub/', 'sk' => 'Cesta', 'en' => 'Path'],
        ];
        $sk = Vzhlad::nav($html, $polozky, 'sk', $weby, '');
        self::assertStringContainsString('<a href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', $sk);
        self::assertStringContainsString('<a href="https://cergovrun.sk/#x">Preteky</a>', $sk, 'kotva nahradí pôvodnú #kotvu stránky Preteky');
        self::assertStringContainsString('<a href="https://example.sk/a?x=1&amp;y=&quot;2&quot;">Eshop &lt;b&gt;</a>', $sk);
        self::assertStringContainsString('<a href="/klub/">Cesta</a>', $sk);
        $en = Vzhlad::nav($html, $polozky, 'en', $weby, '');
        self::assertStringContainsString('<a href="https://cergovrun.sk/klub/#klub-dane">Tax 2 %</a>', $en);
        self::assertStringContainsString('<a href="https://cergovrun.sk/#x">Preteky</a>', $en, 'kotva bez EN názvu: slovenský názov, nie anglický názov stránky');
        self::assertStringContainsString('&lt;b&gt;</a><a href="/klub/">Path</a>', $en);
    }

    public function testUlozenieOdkazuAKotvyZverejniHoVSkAEnAAjNaVsetkychWeboch(): void
    {
        $this->prihlas();
        $this->db->exec("UPDATE adm_obsah SET data_en = '{\"popis\":\"The ridge race.\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        $polozky = [
            ['typ' => 'stranka', 'stranka' => 'novinky', 'sk' => 'Správy', 'en' => 'News'],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => 'Tax 2 %'],
            ['typ' => 'odkaz', 'url' => 'https://example.sk/a?b=1&c=2', 'sk' => 'Eshop', 'en' => 'Shop'],
        ];
        $o = $this->ulozMenu('hreben', $polozky);
        self::assertSame(303, $o->status, $o->telo);
        $sk = (string) $this->webSubor(self::HREBEN, 'index.html');
        self::assertSame(['Správy', '2 %', 'Eshop'], $this->menu($sk));
        self::assertStringContainsString('<a href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', $sk);
        self::assertStringContainsString('<a href="https://example.sk/a?b=1&amp;c=2">Eshop</a>', $sk);
        self::assertSame(['News', 'Tax 2 %', 'Shop'], $this->menu((string) $this->webSubor(self::HREBEN, 'en/index.html')));

        // uložené v DB aj v exporte v rozšírenom tvare; stránka webu ostáva v starom tvare
        $q = (string) $this->db->query("SELECT hodnota FROM adm_nastavenia WHERE kluc = 'vzhlad.menu.hreben'")->fetchColumn();
        $ulozene = json_decode($q, true);
        self::assertSame($polozky[1], $ulozene[1]);
        self::assertSame(['typ' => 'odkaz', 'stranka' => '', 'url' => 'https://example.sk/a?b=1&c=2', 'sk' => 'Eshop', 'en' => 'Shop'], $ulozene[2]);
        self::assertSame(['stranka', 'sk', 'en'], array_keys($ulozene[0]));

        // „na všetkých troch weboch“; prázdny EN názov kotvy a odkazu neprepíše EN názov, ktorý už má iný web
        $o = $this->post('vzhlad_menu', ['web' => 'klub', 'akcia' => 'uloz', 'vsetky' => '1', 'polozka' => [
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %'],
            ['typ' => 'odkaz', 'url' => 'https://example.sk/a?b=1&c=2', 'sk' => 'Eshop'],
        ]]);
        self::assertSame(303, $o->status, $o->telo);
        foreach ([self::KLUB, self::HREBEN] as $w) {
            self::assertSame(['2 %', 'Eshop'], $this->menu((string) $this->webSubor($w, 'index.html')), $w);
        }
        self::assertSame(['Tax 2 %', 'Shop'], $this->menu((string) $this->webSubor(self::HREBEN, 'en/index.html')));
    }

    public function testZvyrazneniePolozkyJeVDatachLenKedyJeZapnuteAVypisujeTriedu(): void
    {
        // formulár: len „1“ zapne; položky bez zaškrtnutia ostanú v starom tvare
        [$polozky, $chyby] = Nastavenia::overMenu([
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'zvyraznit' => '1'],
            ['typ' => 'stranka', 'stranka' => 'novinky', 'sk' => 'Novinky', 'zvyraznit' => '0'],
            ['typ' => 'odkaz', 'url' => '/x/', 'sk' => 'Vlastný <b>', 'zvyraznit' => '1'],
            ['typ' => 'stranka', 'stranka' => 'galeria', 'sk' => 'Galéria', 'zvyraznit' => '1'],
        ]);
        self::assertSame([], $chyby);
        self::assertSame(['typ', 'stranka', 'kotva', 'sk', 'en', 'zvyraznit'], array_keys($polozky[0]));
        self::assertSame(['stranka', 'sk', 'en'], array_keys($polozky[1]));
        self::assertTrue($polozky[2]['zvyraznit']);
        self::assertTrue($polozky[3]['zvyraznit']);
        // uložené dáta: len presné true; iné hodnoty sa zahodia
        $z = Vzhlad::menuZDat([
            ['stranka' => 'klub', 'sk' => 'K', 'en' => '', 'zvyraznit' => true],
            ['stranka' => 'novinky', 'sk' => 'N', 'en' => '', 'zvyraznit' => 'ano'],
            ['stranka' => 'galeria', 'sk' => 'G', 'en' => '', 'zvyraznit' => false],
        ]);
        self::assertSame(['stranka', 'sk', 'en', 'zvyraznit'], array_keys($z[0]));
        self::assertSame(['stranka', 'sk', 'en'], array_keys($z[1]));
        self::assertSame(['stranka', 'sk', 'en'], array_keys($z[2]));

        $weby = ['klub' => ['adresa' => 'https://cergovrun.sk/']];
        $html = "<header><nav aria-label=\"Hlavné menu\" id=\"menu\">\n   <a href=\"x\">Stare</a>\n  </nav></header>";
        $sk = Vzhlad::nav($html, $polozky, 'sk', $weby, '');
        self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', $sk);
        self::assertStringContainsString('<a href="https://cergovrun.sk/novinky/">Novinky</a>', $sk);
        self::assertStringContainsString('<a class="zvyraznene" href="/x/">Vlastný &lt;b&gt;</a>', $sk, 'názov sa escapuje');
        self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/galeria/">Galéria</a>', $sk);
        $en = Vzhlad::nav($html, $polozky, 'en', $weby, '');
        self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', $en);
    }

    public function testPredvolenyMenuObsahujeZvyraznene2PercentaAkoRamHtml(): void
    {
        $predvolene = Vzhlad::predvoleneMenu();
        $posledna = $predvolene[count($predvolene) - 1];
        self::assertSame('2 %', $posledna['sk']);
        self::assertTrue($posledna['zvyraznit']);
        $ram = (string) file_get_contents(dirname(__DIR__, 2) . '/spolocne/ram.html');
        self::assertStringContainsString('<a class="zvyraznene" href="{{odkaz klub klub/#klub-dane}}">2 %</a>', $ram);
        // rovnaký tvar (trieda pred href) vyrobí generátor z predvoleného menu; bajtovú zhodu celej stránky stráži zlatý test
        $html = Vzhlad::nav('<nav aria-label="Hlavné menu" id="menu"></nav>', [$posledna], 'sk', ['klub' => ['adresa' => '/']], '');
        self::assertStringContainsString('<a class="zvyraznene" href="/klub/#klub-dane">2 %</a>', $html);
    }

    public function testUlozenieZvyrazneniaAJehoZachovaniePriPresunuAPreVsetkyWeby(): void
    {
        $this->prihlas();
        $o = $this->ulozMenu('hreben', [
            ['typ' => 'stranka', 'stranka' => 'novinky', 'sk' => 'Správy', 'en' => 'News'],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => 'Tax 2 %', 'zvyraznit' => '1'],
        ]);
        self::assertSame(303, $o->status, $o->telo);
        $ulozene = json_decode((string) $this->db->query("SELECT hodnota FROM adm_nastavenia WHERE kluc = 'vzhlad.menu.hreben'")->fetchColumn(), true);
        self::assertSame(['stranka', 'sk', 'en'], array_keys($ulozene[0]));
        self::assertTrue($ulozene[1]['zvyraznit']);
        self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', (string) $this->webSubor(self::HREBEN, 'index.html'));
        self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/klub/#klub-dane">Tax 2 %</a>', (string) $this->webSubor(self::HREBEN, 'en/index.html'));
        self::assertStringNotContainsString('<a class="zvyraznene" href="https://cergovrun.sk/novinky/">', (string) $this->webSubor(self::HREBEN, 'index.html'));

        // formulár po uložení ukáže zaškrtnutie len pri zvýraznenej položke
        $f = $this->get('vzhlad', ['web' => 'hreben']);
        self::assertSame(1, preg_match_all('~name="polozka\[\d+\]\[zvyraznit\]" value="1" checked~', $f->telo));
        self::assertSame(2, preg_match_all('~name="polozka\[\d+\]\[zvyraznit\]" value="1"~', $f->telo));

        // presun ↓ zachová zaškrtnutie pri položke (formulár sa len vykreslí znova)
        $o = $this->post('vzhlad_menu', ['web' => 'hreben', 'akcia' => 'hore:1', 'polozka' => [
            ['typ' => 'stranka', 'stranka' => 'novinky', 'sk' => 'Správy', 'en' => 'News'],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'en' => 'Tax 2 %', 'zvyraznit' => '1'],
        ]]);
        self::assertMatchesRegularExpression('~name="polozka\[0\]\[zvyraznit\]" value="1" checked~', $o->telo);

        // „na všetkých weboch“ prenesie zvýraznenie na všetky tri weby
        $o = $this->post('vzhlad_menu', ['web' => 'klub', 'akcia' => 'uloz', 'vsetky' => '1', 'polozka' => [
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %', 'zvyraznit' => '1'],
            ['typ' => 'stranka', 'stranka' => 'novinky', 'sk' => 'Novinky'],
        ]]);
        self::assertSame(303, $o->status, $o->telo);
        foreach ([self::KLUB, self::HREBEN] as $w) {
            self::assertStringContainsString('<a class="zvyraznene" href="https://cergovrun.sk/klub/#klub-dane">2 %</a>', (string) $this->webSubor($w, 'index.html'), $w);
        }
        // odškrtnutie zvýraznenie odstráni
        $o = $this->ulozMenu('klub', [['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'klub-dane', 'sk' => '2 %']]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringNotContainsString('zvyraznene', (string) $this->webSubor(self::KLUB, 'index.html'));
    }

    public function testNeplatnyOdkazAKotvaSaNeulozia(): void
    {
        $this->prihlas();
        foreach ([['typ' => 'odkaz', 'url' => 'javascript:alert(1)', 'sk' => 'X'], ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'Zla kotva', 'sk' => 'X']] as $riadok) {
            $o = $this->ulozMenu('klub', [$riadok]);
            self::assertSame(422, $o->status);
            self::assertSame(0, $this->nastaveniaVDb());
            self::assertStringNotContainsString('javascript:alert(1)">', $o->telo, 'neplatný odkaz sa nevykreslí ako href');
        }
    }

    public function testFormularMaDruhPolozkyAEscapujeOdkaz(): void
    {
        $this->prihlas();
        $o = $this->ulozMenu('klub', [['typ' => 'odkaz', 'url' => 'https://example.sk/"><script>', 'sk' => 'X']]);
        self::assertSame(422, $o->status);
        self::assertStringNotContainsString('<script>', $o->telo);
        self::assertStringContainsString('name="polozka[0][typ]"', $o->telo);
        self::assertStringContainsString('<option value="odkaz" selected>Vlastný odkaz</option>', $o->telo);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $o->telo);
    }

    // ---------------------------------------------------------------- roly, CSRF, metódy

    public function testRolyCsrfAMetody(): void
    {
        $akcie = ['vzhlad', 'vzhlad_menu', 'vzhlad_patika', 'vzhlad_vratit'];
        $this->relaciaData = [];
        self::assertSame(303, $this->get('vzhlad')->status, 'bez prihlásenia');
        $this->prihlas('redaktor@example.sk');
        foreach ($akcie as $a) {
            $o = $a === 'vzhlad' ? $this->get($a) : $this->post($a, ['web' => 'klub']);
            self::assertSame(403, $o->status, "redaktor {$a}");
        }
        self::assertSame(0, $this->nastaveniaVDb());

        $this->prihlas();
        self::assertSame(200, $this->get('vzhlad')->status);
        foreach (['vzhlad_menu', 'vzhlad_patika', 'vzhlad_vratit'] as $a) {
            self::assertSame(403, $this->post($a, ['web' => 'klub', 'akcia' => 'reset'], false)->status, "bez CSRF {$a}");
            self::assertSame(405, $this->get($a)->status, "GET {$a}");
        }
        self::assertSame(405, $this->post('vzhlad')->status);
        self::assertSame(0, $this->nastaveniaVDb());
    }

    // ---------------------------------------------------------------- obrazovka

    public function testObrazovkaUkazeMenuZoSablonyAFormularySCsrfAEscapovanymVystupom(): void
    {
        $this->prihlas();
        $o = $this->get('vzhlad');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Menu webu: Klub', $o->telo);
        self::assertStringContainsString('zo šablóny', $o->telo);
        self::assertSame(4, substr_count($o->telo, 'name="csrf"'), 'odhlásenie, formulár menu, formulár sekcií a formulár pätičky');
        self::assertStringContainsString('value="O klube"', $o->telo);
        self::assertStringContainsString('aria-current="page"', $o->telo);
        // iný web, neznámy web = prvý
        self::assertStringContainsString('Menu webu: Beh hrebeňom Čergova', $this->get('vzhlad', ['web' => 'hreben'])->telo);
        self::assertStringContainsString('Menu webu: Klub', $this->get('vzhlad', ['web' => '<script>'])->telo);

        $this->ulozMenu('klub', self::riadky(['novinky', '"><script>alert(1)</script>']));
        $telo = $this->get('vzhlad')->telo;
        self::assertStringNotContainsString('<script>alert', $telo);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $telo);
    }

    // ---------------------------------------------------------------- ukladanie menu a generovanie

    public function testUlozenieMenaZverejniHoLenNaTomtoWebeVPoradiAVSkNazvoch(): void
    {
        $this->prihlas();
        $this->zverejnenie()->zverejni();
        $povodneHreben = (string) $this->webSubor(self::HREBEN, 'index.html');
        self::assertSame(['Preteky', 'Novinky', 'Výzvy', 'Galéria', 'O klube', '2 %'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));

        $o = $this->ulozMenu('klub', self::riadky(['novinky', 'Správy', 'News'], ['preteky', 'Preteky'], ['hreben', 'Beh hrebeňom'], ['klub', 'Klub']));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Menu webu Klub (cergovrun.sk) je uložené a zverejnené. Ostatné weby majú vlastné menu.', $this->sprava());
        foreach (['index.html', 'novinky/index.html', 'klub/index.html', '404.html'] as $strana) {
            self::assertSame(['Správy', 'Preteky', 'Beh hrebeňom', 'Klub'], $this->menu((string) $this->webSubor(self::KLUB, $strana)), $strana);
        }
        self::assertStringContainsString('<a href="https://behhrebenomcergova.cergovrun.sk/">Beh hrebeňom</a>', (string) $this->webSubor(self::KLUB, 'index.html'));
        self::assertSame($povodneHreben, $this->webSubor(self::HREBEN, 'index.html'), 'iný web sa nezmenil, ani bajt');
        self::assertSame(1, $this->nastaveniaVDb());
        // nastavenia nie sú medzi verejnými dátami
        self::assertFileDoesNotExist($this->tmp . '/web/' . self::KLUB . '/data/' . Typy::NASTAVENIA);

        // menu inému webu
        self::assertSame(303, $this->ulozMenu('hreben', self::riadky(['uvod', 'Domov']))->status);
        self::assertSame(['Domov'], $this->menu((string) $this->webSubor(self::HREBEN, 'index.html')));
        self::assertSame(['Správy', 'Preteky', 'Beh hrebeňom', 'Klub'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
    }

    public function testMenuNaVsetkychWebochNaraz(): void
    {
        $this->prihlas();
        $o = $this->post('vzhlad_menu', ['web' => 'klub', 'akcia' => 'uloz', 'vsetky' => '1',
            'polozka' => self::riadky(['galeria', 'Galéria'], ['preteky', 'Preteky'])]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Menu je uložené a zverejnené na všetkých weboch.', $this->sprava());
        self::assertSame(3, $this->nastaveniaVDb());
        foreach ([self::KLUB, self::HREBEN] as $w) {
            self::assertSame(['Galéria', 'Preteky'], $this->menu((string) $this->webSubor($w, 'index.html')), $w);
        }
    }
    public function testPoradieSaMeniTlacidlamiBezUlozeniaAUlozeniePouzijePoslanePoradie(): void
    {
        $this->prihlas();
        $rr = self::riadky(['preteky', 'Preteky'], ['novinky', 'Novinky'], ['klub', 'O klube']);
        $o = $this->ulozMenu('klub', $rr, 'hore:1');
        self::assertSame(200, $o->status);
        self::assertSame(0, $this->nastaveniaVDb(), 'posun len vykreslí formulár');
        self::assertLessThan(strpos($o->telo, 'value="Preteky"'), strpos($o->telo, 'value="Novinky"'), 'Novinky sú teraz pred Preteky');
        self::assertStringContainsString('Poradie je zmenené len vo formulári', $o->telo);

        $o = $this->ulozMenu('klub', $rr, 'dole:1');
        self::assertLessThan(strpos($o->telo, 'value="Novinky"'), strpos($o->telo, 'value="O klube"'));
        $o = $this->ulozMenu('klub', $rr, 'odobrat:0');
        self::assertStringNotContainsString('value="Preteky"', $o->telo);
        $o = $this->ulozMenu('klub', $rr, 'pridat');
        self::assertStringContainsString('name="polozka[3][stranka]"', $o->telo);
        // krajné polohy a neplatné indexy nič nerozbijú
        self::assertSame(200, $this->ulozMenu('klub', $rr, 'hore:0')->status);
        self::assertSame(200, $this->ulozMenu('klub', $rr, 'dole:2')->status);
        self::assertSame(200, $this->ulozMenu('klub', $rr, 'odobrat:99')->status);
        self::assertSame(0, $this->nastaveniaVDb());

        self::assertSame(303, $this->ulozMenu('klub', self::riadky(['klub', 'O klube'], ['preteky', 'Preteky']))->status);
        $q = $this->db->query("SELECT hodnota FROM adm_nastavenia WHERE kluc = 'vzhlad.menu.klub'")->fetchColumn();
        self::assertSame('[{"stranka":"klub","sk":"O klube","en":""},{"stranka":"preteky","sk":"Preteky","en":""}]', $q);
    }

    public function testNeplatneMenuSaNeulozi(): void
    {
        $this->prihlas();
        foreach ([
            [[], 'aspoň jednu položku'],
            [self::riadky(['novinky', 'A'], ['novinky', 'B']), 'už raz'],
            [self::riadky(['hack', 'A']), 'neznáma stránka'],
            [self::riadky(['novinky', '']), 'povinný'],
        ] as [$riadky, $text]) {
            $o = $this->ulozMenu('klub', $riadky);
            self::assertSame(422, $o->status);
            self::assertStringContainsString($text, $o->telo);
        }
        self::assertSame(0, $this->nastaveniaVDb());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM adm_historia WHERE entita = 'nastavenia'")->fetchColumn());
    }

    public function testVratenieMenaZoSablonyDaBajtovoPovodnyVystup(): void
    {
        $this->prihlas();
        $this->zverejnenie()->zverejni();
        $povodne = [];
        foreach ([self::KLUB => 'index.html', self::HREBEN => 'index.html', self::UMIRAK => 'index.html'] as $web => $s) {
            $povodne[$web] = $this->webSubor($web, $s);
        }
        $this->ulozMenu('klub', self::riadky(['novinky', 'Správy']));
        $this->post('vzhlad_patika', ['web' => 'klub', 'text_sk' => 'Moja pätička']);
        self::assertNotSame($povodne[self::KLUB], $this->webSubor(self::KLUB, 'index.html'));
        self::assertNotSame($povodne[self::HREBEN], $this->webSubor(self::HREBEN, 'index.html'));

        self::assertSame(303, $this->ulozMenu('klub', [], 'reset')->status);
        self::assertSame(303, $this->post('vzhlad_patika', ['web' => 'klub', 'akcia' => 'reset'])->status);
        self::assertSame(0, $this->nastaveniaVDb());
        foreach ($povodne as $web => $html) {
            self::assertSame($html, $this->webSubor($web, 'index.html'), $web . ': po vrátení šablón ako na začiatku');
        }
    }

    // ---------------------------------------------------------------- pätička

    public function testPatickaJeSpolocnaProTriWebyEscapovanaAVSkAjEn(): void
    {
        $this->prihlas();
        $this->db->exec("UPDATE adm_obsah SET data_en = '{\"popis\":\"The ridge race.\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        $o = $this->post('vzhlad_patika', ['web' => 'klub', 'text_sk' => '© 2026 Čergovrun <b>{{web}}</b>', 'text_en' => '© 2026 Cergovrun club',
            'kontakt_sk' => 'Kontakt: Lukáš', 'kontakt_en' => 'Contact: Lukas', 'adresa_sk' => 'Čergov 1, Prešov',
            'facebook' => 'https://www.facebook.com/x?a=1&b=2', 'instagram' => 'https://instagram.com/cergovrun', 'strava' => 'https://strava.com/clubs/CergovRun',
            'odkaz' => [['sk' => 'Zásady', 'en' => 'Privacy', 'url' => 'https://cergovrun.sk/zasady/']]]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Pätička je uložená a zverejnená na všetkých weboch.', $this->sprava());

        foreach ([[self::KLUB, 'index.html'], [self::KLUB, 'novinky/index.html'], [self::KLUB, 'klub/index.html'], [self::KLUB, 'vyzvy/index.html'],
            [self::HREBEN, 'index.html'], [self::UMIRAK, 'index.html']] as [$web, $strana]) {
            $h = (string) $this->webSubor($web, $strana);
            self::assertSame(1, substr_count($h, '<footer'), "{$web}/{$strana}");
            self::assertStringContainsString('<span>© 2026 Čergovrun &lt;b&gt;{{web}}&lt;/b&gt;</span>', $h, "{$web}/{$strana}");
            self::assertStringContainsString('<span class="kontakt">Kontakt: Lukáš</span>', $h);
            self::assertStringContainsString('<span class="adresa">Čergov 1, Prešov</span>', $h);
            self::assertStringContainsString('<a href="https://www.facebook.com/x?a=1&amp;b=2" rel="noopener" aria-label="Facebook">Facebook</a>', $h);
            self::assertStringContainsString("Facebook</a>\n  <a href=\"https://instagram.com/cergovrun\" rel=\"noopener\" aria-label=\"Instagram\">Instagram</a>\n  "
                . '<a href="https://strava.com/clubs/CergovRun" rel="noopener" aria-label="Strava">Strava</a>', $h, 'každá sieť zvlášť, nie zlepené');
            self::assertStringNotContainsString('class="siete"', $h);
            self::assertStringContainsString('<a href="https://cergovrun.sk/zasady/" rel="noopener">Zásady</a>', $h);
            self::assertStringNotContainsString('Čergov v nohách. Šicko do kopca.', $h, 'pôvodná pätička je preč');
        }
        // úvod klubu nemá „Späť na úvod“, ostatné stránky áno; veľký nadpis úvodu ostal
        $uvod = (string) $this->webSubor(self::KLUB, 'index.html');
        self::assertStringNotContainsString('Späť na úvod', $uvod);
        self::assertStringContainsString('<footer class="wrap" id="v-home-foot">', $uvod);
        self::assertStringContainsString('<div class="big">Vidíme sa na Čergove.</div>', $uvod);
        self::assertStringContainsString('<a href="https://cergovrun.sk/">Späť na úvod</a>', (string) $this->webSubor(self::HREBEN, 'index.html'));

        // anglická stránka: EN texty, EN odkaz a EN „späť“
        $en = (string) $this->webSubor(self::HREBEN, 'en/index.html');
        self::assertStringContainsString('<span>© 2026 Cergovrun club</span>', $en);
        self::assertStringContainsString('<span class="kontakt">Contact: Lukas</span>', $en);
        self::assertStringContainsString('<span class="adresa">Čergov 1, Prešov</span>', $en, 'bez EN textu SK');
        self::assertStringContainsString('rel="noopener">Privacy</a>', $en);
        self::assertStringContainsString('>Back to home</a>', $en);
    }

    public function testNeulozenaPatickaPredvyplniSiete(): void
    {
        $this->prihlas();
        $t = $this->get('vzhlad')->telo;
        self::assertStringContainsString('name="instagram" value="https://www.instagram.com/beh_hrebenom_cergova/"', $t);
        self::assertStringContainsString('name="strava" value="https://www.strava.com/clubs/CergovRun"', $t);
        self::assertStringContainsString('name="facebook" value="https://www.facebook.com/people/', $t);
        self::assertStringNotContainsString('zasrun', $t);
        self::assertSame(0, $this->nastaveniaVDb(), 'predvyplnenie nič neukladá');
    }

    public function testNeplatnaPatickaSaNeulozi(): void
    {
        $this->prihlas();
        $o = $this->post('vzhlad_patika', ['web' => 'klub', 'text_sk' => 'Ahoj', 'facebook' => 'javascript:alert(1)', 'strava' => 'https://strava.com/x']);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Facebook: adresa musí začínať http:// alebo https://', $o->telo);
        self::assertStringContainsString('value="Ahoj"', $o->telo, 'ostatné polia sa nestratia');
        self::assertStringContainsString('value="https://strava.com/x"', $o->telo);
        self::assertStringNotContainsString('javascript:', $o->telo);
        self::assertSame(0, $this->nastaveniaVDb());

        // prázdny formulár = pätičky zo šablón
        $o = $this->post('vzhlad_patika', ['web' => 'klub']);
        self::assertSame(303, $o->status);
        self::assertStringContainsString('pôvodné pätičky zo šablón', $this->sprava());
        self::assertSame(0, $this->nastaveniaVDb());
    }

    // ---------------------------------------------------------------- anglická verzia a prepínač

    public function testEnStrankaMaAnglickeMenuAPrepinacJeLenNaStrankachSEn(): void
    {
        $this->prihlas();
        $this->zverejnenie()->zverejni();
        foreach ([self::KLUB, self::HREBEN, self::UMIRAK] as $web) {
            self::assertStringNotContainsString('class="lang"', (string) $this->webSubor($web, 'index.html'), 'bez EN textov nie je čo prepínať');
        }

        $this->db->exec("UPDATE adm_obsah SET data_en = '{\"popis\":\"The ridge race.\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        $this->zverejnenie()->zverejni();
        $sk = (string) $this->webSubor(self::HREBEN, 'index.html');
        $en = (string) $this->webSubor(self::HREBEN, 'en/index.html');
        self::assertStringContainsString('<a class="lang" href="en/" hreflang="en" lang="en" aria-label="English version">EN</a>', $sk);
        self::assertStringContainsString('aria-label="Hlavné menu"', $sk);
        self::assertSame(['Preteky', 'Novinky', 'Výzvy', 'Galéria', 'O klube', '2 %'], $this->menu($sk));
        self::assertStringContainsString('</nav><a class="lang" href="en/"', $sk, 'prepínač je za menu (viditeľný aj na mobile)');
        self::assertStringContainsString('<a class="lang" href="./" hreflang="sk" lang="sk" aria-label="Slovenská verzia">SK</a>', $en);
        self::assertStringContainsString('<base href="../">', $en);
        self::assertStringContainsString('aria-label="Main menu"', $en);
        self::assertSame(['Races', 'News', 'Challenges', 'Gallery', 'About the club', '2 %'], $this->menu($en), 'EN menu bez nastavení = anglické predvolené');
        self::assertStringContainsString('Čergovrun · Čergov in our legs. All uphill.', $en);
        self::assertStringContainsString('<html lang="en"', $en);
        self::assertStringNotContainsString('Čergov v nohách. Šicko do kopca.', $en);
        self::assertStringContainsString('Čergov v nohách. Šicko do kopca.', $sk, 'SK pätička ostala');
        // iné stránky prepínač nemajú
        foreach ([[self::KLUB, 'index.html'], [self::UMIRAK, 'index.html'], [self::HREBEN, '404.html']] as [$web, $strana]) {
            self::assertStringNotContainsString('class="lang"', (string) $this->webSubor($web, $strana), "{$web}/{$strana}");
        }
    }

    public function testEnVerziuZapneAjAnglickyNazovVMenuBezEnTextovPreteku(): void
    {
        $this->prihlas();
        self::assertSame(303, $this->ulozMenu('hreben', self::riadky(['preteky', 'Preteky', 'Races'], ['novinky', 'Novinky']))->status);
        $sk = (string) $this->webSubor(self::HREBEN, 'index.html');
        $en = (string) $this->webSubor(self::HREBEN, 'en/index.html');
        self::assertStringContainsString('</nav><a class="lang" href="en/"', $sk);
        self::assertSame(['Races', 'News'], $this->menu($en), 'chýbajúci EN názov = základný anglický');
        self::assertStringContainsString('<html lang="en"', $en);
        // anglický názov v menu klubu EN nezapne (klub anglickú stránku nemá)
        self::assertSame(303, $this->ulozMenu('klub', self::riadky(['preteky', 'Preteky', 'Races']))->status);
        self::assertStringNotContainsString('class="lang"', (string) $this->webSubor(self::KLUB, 'index.html'));
        // menu na všetkých weboch z klubu (bez EN názvov) nezmaže EN názvy Behu hrebeňom
        $o = $this->post('vzhlad_menu', ['web' => 'klub', 'akcia' => 'uloz', 'vsetky' => '1',
            'polozka' => self::riadky(['novinky', 'Novinky'], ['preteky', 'Preteky'])]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame(['News', 'Races'], $this->menu((string) $this->webSubor(self::HREBEN, 'en/index.html')));
        $q = $this->db->query("SELECT hodnota FROM adm_nastavenia WHERE kluc = 'vzhlad.menu.hreben'")->fetchColumn();
        self::assertSame('[{"stranka":"novinky","sk":"Novinky","en":""},{"stranka":"preteky","sk":"Preteky","en":"Races"}]', $q);
    }

    public function testEnMenuPouzijeNazovEnAZakladnyAnglickyNazov(): void
    {
        $this->prihlas();
        $this->db->exec("UPDATE adm_obsah SET data_en = '{\"popis\":\"The ridge race.\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        $o = $this->ulozMenu('hreben', self::riadky(['novinky', 'Správy', 'Club news'], ['galeria', 'Fotky'], ['klub', 'Klub', 'About <us>']));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame(['Správy', 'Fotky', 'Klub'], $this->menu((string) $this->webSubor(self::HREBEN, 'index.html')));
        self::assertSame(['Club news', 'Gallery', 'About <us>'], $this->menu((string) $this->webSubor(self::HREBEN, 'en/index.html')));
        self::assertStringContainsString('About &lt;us&gt;', (string) $this->webSubor(self::HREBEN, 'en/index.html'));
        // klub nemá nastavené menu, ostalo zo šablóny
        self::assertSame(['Preteky', 'Novinky', 'Výzvy', 'Galéria', 'O klube', '2 %'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
    }

    // ---------------------------------------------------------------- história a export

    public function testZmenyMenaSaZapisuDoHistorieAVratitObnoviPredoslyStav(): void
    {
        $this->prihlas();
        $this->ulozMenu('klub', self::riadky(['novinky', 'Prvé']));
        $this->posun(60);
        $this->ulozMenu('klub', self::riadky(['preteky', 'Druhé']));
        $this->posun(60);
        $this->ulozMenu('klub', self::riadky(['preteky', 'Druhé'])); // bez zmeny sa nezapíše
        $n = new Nastavenia($this->db, $this->hodiny());
        $h = $n->historia(Nastavenia::KLUC_MENU . 'klub');
        self::assertCount(2, $h);
        self::assertSame('Adm', $h[0]['kto']);
        self::assertSame('uprava', $h[0]['akcia']);

        // vrátiť poslednú zmenu = menu „Prvé“
        $o = $this->post('vzhlad_vratit', ['web' => 'klub', 'id' => (string) $h[0]['id']]);
        self::assertSame(303, $o->status);
        self::assertSame('Predošlý stav je vrátený a zverejnený na webe.', $this->sprava());
        self::assertSame(['Prvé'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
        $h = $n->historia(Nastavenia::KLUC_MENU . 'klub');
        self::assertCount(3, $h);
        self::assertSame('vratenie', $h[0]['akcia']);
        // vrátiť prvú zmenu (pred ňou nebolo nič) = späť menu zo šablóny
        $prva = end($h);
        self::assertSame(303, $this->post('vzhlad_vratit', ['web' => 'klub', 'id' => (string) $prva['id']])->status);
        self::assertSame(0, $this->nastaveniaVDb());
        self::assertSame(['Preteky', 'Novinky', 'Výzvy', 'Galéria', 'O klube', '2 %'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
        // vrátenie vrátenia je možné
        $posledna = $n->historia(Nastavenia::KLUC_MENU . 'klub')[0];
        self::assertSame(303, $this->post('vzhlad_vratit', ['web' => 'klub', 'id' => (string) $posledna['id']])->status);
        self::assertSame(['Prvé'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
        // neexistujúci a nečíselný záznam
        self::assertSame(303, $this->post('vzhlad_vratit', ['web' => 'klub', 'id' => '99999'])->status);
        self::assertSame('!Záznam histórie neexistuje.', $this->sprava());
        self::assertSame(303, $this->post('vzhlad_vratit', ['web' => 'klub', 'id' => 'x'])->status);
        // História zmien obsahu (krok 9) tieto záznamy nezobrazuje
        self::assertSame([], (new \Cergovrun\Obsah\Historia($this->db, $this->hodiny()))->zoznam());
    }

    public function testChybaGenerovaniaNezmeniNastavenia(): void
    {
        $this->prihlas();
        $this->db->exec("DELETE FROM adm_obsah WHERE typ = 'klub'"); // export zlyhá: chýba klub.json
        $o = $this->ulozMenu('klub', self::riadky(['novinky', 'Správy']));
        self::assertSame(303, $o->status);
        self::assertStringStartsWith('!Zmena sa neuložila', $this->sprava());
        self::assertSame(0, $this->nastaveniaVDb());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM adm_historia WHERE entita = 'nastavenia'")->fetchColumn());
    }

    public function testExportZapiseNastaveniaLenKedyJeNiecoNastavene(): void
    {
        $ciel = $this->tmp . '/export';
        (new Export($this->db))->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::NASTAVENIA);

        $n = new Nastavenia($this->db, $this->hodiny());
        $n->ulozMenu('klub', [['stranka' => 'novinky', 'sk' => 'Správy', 'en' => 'News']], null);
        $n->ulozPatiku(Nastavenia::overPatiku(['text_sk' => 'Pätička', 'facebook' => 'https://fb.com/x'])[0], null);
        (new Export($this->db))->spusti($ciel);
        $e = json_decode((string) file_get_contents($ciel . '/' . Typy::NASTAVENIA), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame([['stranka' => 'novinky', 'sk' => 'Správy', 'en' => 'News']], $e['menu']['klub']);
        self::assertSame('Pätička', $e['patika']['text']['sk']);
        self::assertSame('https://fb.com/x', $e['patika']['siete']['facebook']);

        // po zrušení nastavení súbor zmizne aj z existujúceho priečinka
        $n->ulozMenu('klub', null, null);
        $n->ulozPatiku(null, null);
        (new Export($this->db))->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::NASTAVENIA);
    }

    public function testNepoctiveUlozenaHodnotaNeznicíGenerovanie(): void
    {
        $this->db->exec("INSERT INTO adm_nastavenia (kluc, hodnota, upravene) VALUES ('vzhlad.menu.klub', 'nie je json', NOW()), ('vzhlad.patika', '[1,2]', NOW())");
        $this->zverejnenie()->zverejni();
        self::assertSame(['Preteky', 'Novinky', 'Výzvy', 'Galéria', 'O klube', '2 %'], $this->menu((string) $this->webSubor(self::KLUB, 'index.html')));
        self::assertStringContainsString('Čergov v nohách. Šicko do kopca.', (string) $this->webSubor(self::KLUB, 'klub/index.html'));
    }

    public function testVzhladMaJednuListuSTlacidlamiTrochCasti(): void
    {
        $this->prihlas();
        $t = $this->get('vzhlad')->telo;
        self::assertSame(1, substr_count($t, '<aside class="lista"'));
        self::assertStringContainsString('<button type="submit" form="f-menu" name="akcia" value="uloz" class="hlavne">Uložiť a zverejniť menu</button>', $t);
        self::assertStringContainsString('<button type="submit" form="f-menu" name="akcia" value="reset" class="nebezpecne">', $t);
        self::assertStringContainsString('<button type="submit" form="f-patika" name="akcia" value="uloz" class="hlavne">Uložiť a zverejniť pätičku</button>', $t);
        self::assertStringContainsString('id="f-menu"', $t);
        self::assertStringContainsString('id="f-patika"', $t);
        // skryté prvé tlačidlo (Enter = Uložiť) ostáva vo formulári
        self::assertStringContainsString('<button type="submit" name="akcia" value="uloz" tabindex="-1" aria-hidden="true"', $t);
    }
}
