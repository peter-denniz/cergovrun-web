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
use Cergovrun\Admin\Tokeny;
use Cergovrun\Admin\VzhladAkcie;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Generator\Vzhlad;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Typy;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Krok 4 úprav administrácie: poradie a skrytie sekcií hlavnej stránky (klub, Beh hrebeňom, Umirak). Rozklad šablóny
 * bez straty bajtov, poradie, skrytie (atribút hidden), neznáme id, predvolené nastavenie = výstup bez zmeny,
 * upozornenie na kotvy menu, ukladanie cez administráciu s históriou a Vrátiť.
 */
final class SekcieTest extends DbTestCase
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
        $this->tmp = sys_get_temp_dir() . '/cergovrun-sekcie-test-' . bin2hex(random_bytes(4));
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

    private function sablona(string $cesta): string
    {
        return (string) file_get_contents($this->repo . '/stranky/' . $cesta);
    }

    /** @param list<array{0:string, 1?:bool}> $r dvojice [id, zobraz = true] */
    private static function nast(array $r): array
    {
        return array_map(static fn (array $p): array => ['id' => $p[0], 'zobraz' => $p[1] ?? true], $r);
    }

    /** @return list<string> id sekcií v poradí, v akom sú v HTML (podľa id atribútu section) */
    private static function poradie(string $html): array
    {
        preg_match_all('~<section\b[^>]*\bid="([^"]+)"~', $html, $m);
        return $m[1];
    }

    // ---------------------------------------------------------------- čisté funkcie

    public function testRozkladJeBezStratyBajtov(): void
    {
        foreach (['klub/uvod.html', 'pretek/pretek.html'] as $s) {
            $obsah = $this->sablona($s);
            $r = Vzhlad::rozloz($obsah);
            self::assertNotNull($r, $s);
            self::assertSame($obsah, $r['pred'] . implode('', array_column($r['bloky'], 'text')) . $r['zadok'] . $r['po'], $s);
        }
    }

    public function testIdSekciiSuZoSablonyAMajuSlovenskeNazvy(): void
    {
        $klub = Vzhlad::idSekcii($this->sablona('klub/uvod.html'));
        $pretek = Vzhlad::idSekcii($this->sablona('pretek/pretek.html'));
        self::assertSame(['preteky', 'novinky', 'challenge', 'galeria'], $klub);
        self::assertSame(['trat', 'info', 'vysledky', 'partneri'], $pretek);
        $vsetky = [...$klub, ...$pretek];
        sort($vsetky);
        $nazvy = array_keys(Vzhlad::NAZVY_SEKCII);
        sort($nazvy);
        self::assertSame($nazvy, $vsetky, 'každá sekcia šablóny má názov po slovensky a naopak');
        // úvodný panel je pevný a medzi presúvateľnými nie je
        $r = Vzhlad::rozloz($this->sablona('klub/uvod.html'));
        self::assertSame(['hero', true], [$r['bloky'][0]['id'], $r['bloky'][0]['pevna']]);
    }

    public function testPredvolenePoradieAVsetkoViditelneJeBajtovoRovnake(): void
    {
        foreach (['klub/uvod.html' => ['preteky', 'novinky', 'challenge', 'galeria'], 'pretek/pretek.html' => ['trat', 'info', 'vysledky', 'partneri']] as $s => $ids) {
            $obsah = $this->sablona($s);
            self::assertSame($obsah, Vzhlad::sekcie($obsah, self::nast(array_map(static fn (string $i): array => [$i], $ids))), $s);
        }
    }

    public function testPoradieSekciiSaZmeniAKomentarJeSVyzvou(): void
    {
        $obsah = $this->sablona('klub/uvod.html');
        $von = Vzhlad::sekcie($obsah, self::nast([['galeria'], ['challenge'], ['preteky'], ['novinky']]));
        self::assertSame(['galeria', 'challenge', 'preteky', 'novinky'], self::poradie($von));
        self::assertMatchesRegularExpression('~<!-- Upútavka na výzvu[^>]*-->\s*<section class="band wrap" id="challenge">~u', $von, 'komentár ide so sekciou');
        self::assertStringContainsString('<section class="hero wrap">', $von);
        self::assertLessThan(strpos($von, 'id="galeria"'), strpos($von, 'class="hero wrap"'), 'úvodný panel ostáva prvý');
        self::assertSame(strlen($obsah), strlen($von), 'sekcie sa len presunuli (rovnaká dĺžka)');
        // obsah sekcií sa nepoškodil: každá sekcia je v pôvodnom znení
        foreach (['preteky', 'novinky', 'challenge', 'galeria'] as $id) {
            preg_match('~<section[^>]*id="' . $id . '".*?</section>~s', $obsah, $a);
            self::assertStringContainsString($a[0], $von, $id);
        }
        // stránka preteku
        $pretek = Vzhlad::sekcie($this->sablona('pretek/pretek.html'), self::nast([['partneri'], ['vysledky'], ['info'], ['trat']]));
        self::assertSame(['v-pretek', 'partneri', 'vysledky', 'info', 'trat'], self::poradie($pretek));
    }

    public function testSkrytaSekciaMaHiddenAOstavaVHtml(): void
    {
        $obsah = $this->sablona('klub/uvod.html');
        $von = Vzhlad::sekcie($obsah, self::nast([['preteky'], ['novinky', false], ['challenge'], ['galeria', false]]));
        self::assertStringContainsString('<section class="band wrap" id="novinky" hidden>', $von);
        self::assertStringContainsString('<section class="band wrap" id="galeria" hidden>', $von);
        self::assertStringContainsString('<section class="band wrap" id="preteky">', $von);
        self::assertStringContainsString('id="uNovinky"', $von, 'prvky ostávajú, lebo ich plní uvod.js');
        self::assertSame(2, substr_count($von, ' hidden>'));
        self::assertStringNotContainsString('<section class="hero wrap" hidden', $von);
    }

    public function testNeznameIdSaIgnorujuAChybajuceSekcieSuNaSvojomMieste(): void
    {
        $obsah = $this->sablona('klub/uvod.html');
        // neznáme id, úvodný panel aj opakované id sa zahodia
        $von = Vzhlad::sekcie($obsah, self::nast([['neexistuje'], ['hero'], ['galeria'], ['galeria', false], ['preteky']]));
        self::assertSame(['preteky', 'novinky', 'challenge', 'galeria'], self::poradie(Vzhlad::sekcie($obsah, [])), 'prázdne nastavenie nič nemení');
        // známe: galeria, preteky; novinky (pôvodne 2.) a challenge (pôvodne 3.) sa vložia na svoje miesto
        self::assertSame(['galeria', 'novinky', 'challenge', 'preteky'], self::poradie($von));
        self::assertStringNotContainsString(' hidden>', $von, 'druhý výskyt galérie so zobraz=false sa ignoruje, nové sekcie sú viditeľné');
    }

    public function testNerozpoznanaSablonaSaNemeni(): void
    {
        self::assertSame('<p>bez main</p>', Vzhlad::sekcie('<p>bez main</p>', self::nast([['a', false]])));
        $nevyvazena = '<main><section id="a"><div></div></main>';
        self::assertSame($nevyvazena, Vzhlad::sekcie($nevyvazena, self::nast([['a', false]])));
        $dvojite = '<main><section id="a"></section><section id="a"></section></main>';
        self::assertSame([], Vzhlad::idSekcii($dvojite));
        self::assertSame($dvojite, Vzhlad::sekcie($dvojite, self::nast([['a', false]])));
    }

    public function testSekcieZDatZahodiaNespravneTvary(): void
    {
        self::assertNull(Vzhlad::sekcieZDat(null));
        self::assertNull(Vzhlad::sekcieZDat([]));
        self::assertNull(Vzhlad::sekcieZDat(['a' => 1]));
        self::assertNull(Vzhlad::sekcieZDat([['id' => 'Zle Id!'], 'x', ['zobraz' => true], ['id' => 5]]));
        self::assertSame([['id' => 'novinky', 'zobraz' => false], ['id' => 'galeria', 'zobraz' => true]],
            Vzhlad::sekcieZDat([['id' => 'novinky', 'zobraz' => false], ['id' => 'novinky'], ['id' => 'galeria']]));
    }

    public function testOverSekcie(): void
    {
        $platne = ['preteky', 'novinky', 'challenge', 'galeria'];
        $ok = Nastavenia::overSekcie([['id' => 'galeria', 'zobraz' => '1'], ['id' => 'preteky'], ['id' => 'novinky', 'zobraz' => '1'], ['id' => 'challenge', 'zobraz' => '1']], $platne);
        self::assertSame([], $ok[1]);
        self::assertSame([['id' => 'galeria', 'zobraz' => true], ['id' => 'preteky', 'zobraz' => false], ['id' => 'novinky', 'zobraz' => true],
            ['id' => 'challenge', 'zobraz' => true]], $ok[0]);
        self::assertNotSame([], Nastavenia::overSekcie([['id' => 'x'], ['id' => 'preteky']], $platne)[1], 'neznáme id');
        self::assertNotSame([], Nastavenia::overSekcie([['id' => 'preteky'], ['id' => 'preteky']], $platne)[1], 'opakované id');
        self::assertNotSame([], Nastavenia::overSekcie([['id' => 'preteky']], $platne)[1], 'chýbajúce sekcie');
        self::assertNotSame([], Nastavenia::overSekcie('nie pole', $platne)[1]);
    }

    public function testUpozorneniaNaKotvyMenuNaSkrytuSekciu(): void
    {
        $nazvy = ['klub' => 'Klub', 'hreben' => 'Hrebeň', 'umirak' => 'Umirak'];
        $menu = ['klub' => Vzhlad::predvoleneMenu(), 'hreben' => Vzhlad::predvoleneMenu(), 'umirak' => Vzhlad::predvoleneMenu()];
        $u = Vzhlad::kotvyNaSkryte(['klub' => ['preteky']], $menu, $nazvy);
        self::assertCount(3, $u, 'predvolené menu má položku Preteky = #preteky v každom z troch webov');
        self::assertStringContainsString('Preteky', $u[0]);
        self::assertSame([], Vzhlad::kotvyNaSkryte(['klub' => ['novinky', 'galeria']], $menu, $nazvy), 'novinky a galéria v menu kotvu nemajú');
        // položka typu kotva na úvod klubu a na stránku preteku
        $m = ['klub' => [['typ' => 'kotva', 'stranka' => 'uvod', 'kotva' => 'galeria', 'sk' => 'Fotky', 'en' => ''],
            ['typ' => 'kotva', 'stranka' => 'hreben', 'kotva' => 'trat', 'sk' => 'Trať', 'en' => ''],
            ['typ' => 'kotva', 'stranka' => 'klub', 'kotva' => 'galeria', 'sk' => 'Iná stránka', 'en' => ''],
            ['typ' => 'odkaz', 'stranka' => '', 'url' => '/#galeria', 'sk' => 'Vlastný', 'en' => '']]];
        $u = Vzhlad::kotvyNaSkryte(['klub' => ['galeria'], 'hreben' => ['trat']], $m, $nazvy);
        self::assertCount(2, $u);
        self::assertStringContainsString('Fotky', $u[0]);
        self::assertStringContainsString('Trať', $u[1]);
    }

    // ---------------------------------------------------------------- generátor s nastaveniami

    /** @param array<string, list<array{id:string, zobraz:bool}>> $sekcie web => sekcie; vráti koreň vygenerovaných webov */
    private function generuj(array $sekcie, ?array $vyzva = null): string
    {
        $data = $this->tmp . '/data';
        Subory::kopiruj($this->repo . '/data', $data, ['README.md']);
        if ($sekcie !== []) {
            file_put_contents($data . '/' . Typy::NASTAVENIA, json_encode(['sekcie' => $sekcie], JSON_UNESCAPED_UNICODE));
        }
        if ($vyzva !== null) {
            file_put_contents($data . '/' . Typy::VYZVA, json_encode($vyzva, JSON_UNESCAPED_UNICODE));
        }
        $ciel = $this->tmp . '/gen';
        (new Generator($this->repo, $data))->zostav($ciel);
        return $ciel;
    }

    public function testGeneratorBezNastaveniaDaPovodnyVystupAPredvolenePoradieTiez(): void
    {
        $bez = $this->generuj([]);
        $klubBez = (string) file_get_contents($bez . '/' . self::KLUB . '/index.html');
        Subory::zmaz($this->tmp . '/gen');
        Subory::zmaz($this->tmp . '/data');
        $predvolene = $this->generuj(['klub' => self::nast([['preteky'], ['novinky'], ['challenge'], ['galeria']]),
            'hreben' => self::nast([['trat'], ['info'], ['vysledky'], ['partneri']])]);
        self::assertSame($klubBez, (string) file_get_contents($predvolene . '/' . self::KLUB . '/index.html'));
        self::assertStringNotContainsString(' hidden>', $klubBez);
        // nastavenie `sekcie` nie je v hotovom webe (dáta sa kopírujú bez nastavenia.json)
        self::assertFileDoesNotExist($predvolene . '/' . self::KLUB . '/data/' . Typy::NASTAVENIA);
    }

    public function testGeneratorPouzijeNastaveniePreKazdyWebSamostatne(): void
    {
        $gen = $this->generuj([
            'klub' => self::nast([['galeria'], ['preteky'], ['novinky', false], ['challenge']]),
            'umirak' => self::nast([['partneri', false], ['vysledky'], ['info'], ['trat']]),
        ]);
        $klub = (string) file_get_contents($gen . '/' . self::KLUB . '/index.html');
        self::assertSame(['galeria', 'preteky', 'novinky', 'challenge'], self::poradie($klub));
        self::assertStringContainsString('id="novinky" hidden>', $klub);
        $umirak = (string) file_get_contents($gen . '/' . self::UMIRAK . '/index.html');
        self::assertSame(['v-pretek', 'partneri', 'vysledky', 'info', 'trat'], self::poradie($umirak));
        self::assertStringContainsString('id="partneri" hidden>', $umirak);
        $hreben = (string) file_get_contents($gen . '/' . self::HREBEN . '/index.html');
        self::assertSame(['v-pretek', 'trat', 'info', 'vysledky', 'partneri'], self::poradie($hreben), 'Beh hrebeňom nemá nastavenie');
        // ostatné stránky klubu (novinky, O klube, …) sa nemenia
        self::assertStringNotContainsString(' hidden>', (string) file_get_contents($gen . '/' . self::KLUB . '/novinky/index.html'));
    }

    public function testSkrytaVyzvaSAktivnouVyzvouNespadne(): void
    {
        $gen = $this->generuj(['klub' => self::nast([['preteky'], ['novinky'], ['challenge', false], ['galeria']])],
            ['nazov' => 'Behaj Test', 'text' => 'Text výzvy.']);
        $klub = (string) file_get_contents($gen . '/' . self::KLUB . '/index.html');
        self::assertStringContainsString('id="challenge" hidden>', $klub);
        $vyzvy = (string) file_get_contents($gen . '/' . self::KLUB . '/vyzvy/index.html');
        self::assertStringContainsString('Behaj Test', $vyzvy, 'stránka výzvy sa mení ďalej');
    }

    // ---------------------------------------------------------------- administrácia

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

    private function webSubor(string $web, string $cesta): string
    {
        return (string) file_get_contents($this->tmp . '/web/' . $web . '/' . $cesta);
    }

    /** Riadky formulára sekcií: [id => zobraz] v poradí. @param array<string, bool> $r */
    private static function formular(array $r): array
    {
        $von = [];
        foreach ($r as $id => $zobraz) {
            $von[] = $zobraz ? ['id' => $id, 'zobraz' => '1'] : ['id' => $id];
        }
        return $von;
    }

    private function ulozSekcie(string $web, array $r, string $akcia = 'uloz'): Odpoved
    {
        return $this->post('vzhlad_sekcie', ['web' => $web, 'akcia' => $akcia, 'sekcia' => self::formular($r)]);
    }

    private function sekcieVDb(string $web): ?array
    {
        $q = $this->db->prepare('SELECT hodnota FROM adm_nastavenia WHERE kluc = ?');
        $q->execute([Nastavenia::KLUC_SEKCIE . $web]);
        $t = $q->fetchColumn();
        return is_string($t) ? json_decode($t, true) : null;
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    public function testUlozeniePoradiaAViditelnostiZverejniWeb(): void
    {
        $this->prihlas();
        $o = $this->ulozSekcie('klub', ['novinky' => true, 'preteky' => true, 'galeria' => false, 'challenge' => true]);
        self::assertSame(303, $o->status);
        self::assertStringStartsNotWith('!', $this->sprava());
        self::assertSame([['id' => 'novinky', 'zobraz' => true], ['id' => 'preteky', 'zobraz' => true],
            ['id' => 'galeria', 'zobraz' => false], ['id' => 'challenge', 'zobraz' => true]], $this->sekcieVDb('klub'));
        $klub = $this->webSubor(self::KLUB, 'index.html');
        self::assertSame(['novinky', 'preteky', 'galeria', 'challenge'], self::poradie($klub), 'galéria je podľa formulára tretia (a skrytá)');
        self::assertStringContainsString('id="galeria" hidden>', $klub);
        self::assertNull($this->sekcieVDb('hreben'), 'ostatné weby ostávajú bez nastavenia');
        // Pozor: „Preteky“ v predvolenom menu vedie na #preteky, ktoré tu ostalo viditeľné → bez upozornenia
        self::assertStringNotContainsString('Pozor', $this->sprava());
    }

    public function testSkrytieSekcieSKotvouVMenuUpozorni(): void
    {
        $this->prihlas();
        $this->ulozSekcie('klub', ['preteky' => false, 'novinky' => true, 'challenge' => true, 'galeria' => true]);
        self::assertStringContainsString('Pozor', $this->sprava());
        self::assertStringContainsString('Preteky', $this->sprava());
        $html = $this->get('vzhlad', ['web' => 'klub'])->telo;
        self::assertStringContainsString('odkaz v menu bude ukazovať na skrytú sekciu', $html);
        self::assertStringContainsString('Zmeny poradia sekcií', $html);
    }

    public function testPredvolenePoradieNevytvoriNastavenie(): void
    {
        $this->prihlas();
        $this->ulozSekcie('klub', ['galeria' => true, 'preteky' => true, 'novinky' => true, 'challenge' => true]);
        self::assertNotNull($this->sekcieVDb('klub'));
        // návrat k poradiu zo šablóny a všetko viditeľné = nastavenie sa zmaže
        $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true, 'challenge' => true, 'galeria' => true]);
        self::assertNull($this->sekcieVDb('klub'));
        $klub = $this->webSubor(self::KLUB, 'index.html');
        self::assertSame(['preteky', 'novinky', 'challenge', 'galeria'], self::poradie($klub));
        self::assertStringNotContainsString(' hidden>', $klub);
        // bez zmeny od začiatku sa nič nezapíše do DB ani do histórie
        $pocet = (int) $this->db->query("SELECT COUNT(*) FROM adm_historia WHERE entita = 'nastavenia' AND kluc = 'vzhlad.sekcie.umirak'")->fetchColumn();
        $this->ulozSekcie('umirak', ['trat' => true, 'info' => true, 'vysledky' => true, 'partneri' => true]);
        self::assertNull($this->sekcieVDb('umirak'));
        self::assertSame($pocet, (int) $this->db->query("SELECT COUNT(*) FROM adm_historia WHERE entita = 'nastavenia' AND kluc = 'vzhlad.sekcie.umirak'")->fetchColumn());
    }

    public function testNeznameIdAChybajuceSekcieSaNeulozia(): void
    {
        $this->prihlas();
        $o = $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true, 'neexistuje' => true, 'galeria' => true]);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('neexistuje', $o->telo);
        self::assertNull($this->sekcieVDb('klub'));
        $o = $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true]);
        self::assertSame(422, $o->status);
        self::assertNull($this->sekcieVDb('klub'));
        // id sekcie jedného webu nejde použiť na druhom
        $o = $this->ulozSekcie('umirak', ['preteky' => true, 'novinky' => true, 'challenge' => true, 'galeria' => true]);
        self::assertSame(422, $o->status);
        self::assertNull($this->sekcieVDb('umirak'));
    }

    public function testPosunHoreDoleLenPrepocitaFormularAneuklada(): void
    {
        $this->prihlas();
        $o = $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true, 'challenge' => true, 'galeria' => true], 'dole:0');
        self::assertSame(200, $o->status);
        self::assertNull($this->sekcieVDb('klub'));
        // v náhľade je Novinky pred Preteky
        self::assertMatchesRegularExpression('~<ol class="nahlad-poradia">.*Novinky.*Preteky~us', $o->telo);
        self::assertMatchesRegularExpression('~name="sekcia\[0\]\[id\]" value="novinky".*name="sekcia\[1\]\[id\]" value="preteky"~us', $o->telo);
        // prvý riadok nejde hore, posledný dole (tlačidlá sú vypnuté aj na serveri bez zmeny)
        $o = $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true, 'challenge' => true, 'galeria' => true], 'hore:0');
        self::assertMatchesRegularExpression('~name="sekcia\[0\]\[id\]" value="preteky"~u', $o->telo);
        // náhľad po zmene zaškrtnutia
        $o = $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => false, 'challenge' => true, 'galeria' => true], 'nahlad');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('<s>Novinky</s> (skrytá)', $o->telo);
        self::assertNull($this->sekcieVDb('klub'));
    }

    public function testVratitPoradieAVratitPovodne(): void
    {
        $this->prihlas();
        $this->ulozSekcie('umirak', ['info' => true, 'trat' => true, 'vysledky' => false, 'partneri' => true]);
        $this->ulozSekcie('umirak', ['partneri' => true, 'info' => true, 'trat' => true, 'vysledky' => true]);
        $n = new Nastavenia($this->db, $this->hodiny());
        $h = $n->historia(Nastavenia::KLUC_SEKCIE . 'umirak');
        self::assertCount(2, $h);
        // vrátiť stav pred poslednou zmenou = prvé uloženie
        $this->post('vzhlad_vratit', ['web' => 'umirak', 'id' => (string) $h[0]['id']]);
        self::assertSame([['id' => 'info', 'zobraz' => true], ['id' => 'trat', 'zobraz' => true],
            ['id' => 'vysledky', 'zobraz' => false], ['id' => 'partneri', 'zobraz' => true]], $this->sekcieVDb('umirak'));
        self::assertSame(['v-pretek', 'info', 'trat', 'vysledky', 'partneri'], self::poradie($this->webSubor(self::UMIRAK, 'index.html')));
        // vrátiť pôvodné poradie zo šablóny
        $this->ulozSekcie('umirak', ['info' => true], 'reset');
        self::assertNull($this->sekcieVDb('umirak'));
        self::assertSame(['v-pretek', 'trat', 'info', 'vysledky', 'partneri'], self::poradie($this->webSubor(self::UMIRAK, 'index.html')));
        self::assertStringNotContainsString(' hidden>', $this->webSubor(self::UMIRAK, 'index.html'));
    }

    public function testRedaktorNemaPristupAPostVyzadujeCsrf(): void
    {
        $this->prihlas('redaktor@example.sk');
        self::assertSame(403, $this->ulozSekcie('klub', ['preteky' => true, 'novinky' => true, 'challenge' => true, 'galeria' => false])->status);
        $this->prihlas();
        self::assertSame(403, $this->post('vzhlad_sekcie', ['web' => 'klub', 'akcia' => 'reset'], false)->status, 'bez CSRF');
        self::assertSame(405, $this->get('vzhlad_sekcie')->status);
        self::assertNull($this->sekcieVDb('klub'));
    }

    public function testObrazovkaUkazeSekcieAExportObsahujeNastavenie(): void
    {
        $this->prihlas();
        $html = $this->get('vzhlad', ['web' => 'hreben'])->telo;
        self::assertStringContainsString('Sekcie hlavnej stránky', $html);
        self::assertStringContainsString('Traťové rekordy a archív výsledkov', $html);
        self::assertStringContainsString('name="sekcia[0][id]" value="trat"', $html);
        $this->ulozSekcie('hreben', ['trat' => true, 'info' => true, 'vysledky' => true, 'partneri' => false]);
        self::assertSame(['sekcie' => ['hreben' => [['id' => 'trat', 'zobraz' => true], ['id' => 'info', 'zobraz' => true],
            ['id' => 'vysledky', 'zobraz' => true], ['id' => 'partneri', 'zobraz' => false]]]], Nastavenia::pre($this->db));
    }
}
