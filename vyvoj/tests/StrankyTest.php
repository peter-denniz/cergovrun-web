<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\NovinkyAkcie;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\StrankyAkcie;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Generator\Texty;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Stranky;
use Cergovrun\Obsah\StrankyFormular;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Úprava 7: úprava obsahu stránok (Stránky): zoznam a editor podľa polia.json, koncept, náhľad, zverejnenie, História s Vrátiť,
 * oprávnenia (redaktor smie), CSRF, validácia polí a to, že bez úprav je výstup webu nezmenený.
 */
final class StrankyTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const KLUB = 'cergovrun.sk';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-stranky-test-' . bin2hex(random_bytes(4));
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
        $zverejnenie = $this->zverejnenie();
        $novinky = new NovinkyAkcie(new Novinky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', self::URL, null);
        $stranky = new StrankyAkcie(new Stranky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/',
            self::URL . 'index.php/nahlad/', $novinky);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, null, null, null, null, null, $stranky);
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

    private function prihlas(string $email = 'redaktor@example.sk'): void
    {
        $this->relaciaData = [];
        $this->get('prihlasenie');
        self::assertSame(303, $this->post('prihlasenie', ['email' => $email, 'heslo' => self::HESLO])->status);
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    /** @return array<string, mixed>|false */
    private function riadok(string $kluc): array|false
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'stranka' AND kluc = ?");
        $q->execute([$kluc]);
        return $q->fetch();
    }

    /** @return array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>} */
    private function definicia(string $kluc): array
    {
        $g = new Generator($this->repo);
        return Texty::stranky($g->stranky(), $g->polia())[$kluc];
    }

    /** Hodnoty polí tak, ako ich pošle neupravený formulár (predvolené texty). @return array<string, string> */
    private function vychodzie(string $kluc): array
    {
        return StrankyFormular::predvolene($this->definicia($kluc)['polia'], (new Stranky($this->db, $this->hodiny()))->klubZaklad());
    }

    /**
     * Odoslanie formulára stránky so zmenenými poľami.
     * @param array<string, string> $zmeny
     */
    private function uloz(string $kluc, array $zmeny, string $krok = 'ulozit', ?int $verzia = null): Odpoved
    {
        $r = $this->riadok($kluc);
        return $this->post('stranka_uloz', ['k' => $kluc, 'verzia' => (string) ($verzia ?? ($r === false ? 0 : (int) $r['verzia'])), 'krok' => $krok,
            'p' => $zmeny + $this->vychodzie($kluc)]);
    }

    /** @return array<string, string> relatívna cesta => hash súboru zverejneného webu */
    private function web(): array
    {
        $von = [];
        if (!is_dir($this->tmp . '/web')) {
            return $von;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp . '/web', \FilesystemIterator::SKIP_DOTS)) as $f) {
            $von[str_replace('\\', '/', substr($f->getPathname(), strlen($this->tmp . '/web') + 1))] = hash_file('sha256', $f->getPathname());
        }
        ksort($von);
        return $von;
    }

    private function webSubor(string $cesta): string
    {
        return (string) file_get_contents($this->tmp . '/web/' . $cesta);
    }

    // ---------------------------------------------------------------- definícia a zoznam

    public function testDefiniciaMaVsetkyStrankyTrochWebov(): void
    {
        $g = new Generator($this->repo);
        $stranky = Texty::stranky($g->stranky(), $g->polia());
        foreach (['klub/index.html', 'klub/novinky/index.html', 'klub/vyzvy/index.html', 'klub/galeria/index.html', 'klub/klub/index.html', 'klub/404.html',
            'hreben/index.html', 'hreben/en/index.html', 'hreben/404.html', 'umirak/index.html', 'umirak/404.html'] as $kluc) {
            self::assertArrayHasKey($kluc, $stranky);
            self::assertSame(['titul', 'popis', 'obrazok'], array_slice(array_column($stranky[$kluc]['polia'], 'id'), 0, 3), $kluc);
        }
        // každá značka {{t pole}} v šablóne má pole v polia.json a naopak (polia nesmú ostať bez značky)
        foreach ($g->polia()['sablony'] as $sablona => $def) {
            $text = (string) file_get_contents($this->repo . '/stranky/' . $sablona);
            preg_match_all('/\{\{t ([a-z0-9_]+)\}\}/', $text, $m);
            $polia = array_column($def['polia'], 'id');
            sort($polia);
            $znacky = array_unique($m[1]);
            sort($znacky);
            self::assertSame($polia, $znacky, $sablona);
        }
        self::assertSame(['k_nazov', 'k_zalozenie', 'k_clenovia', 'k_ico', 'k_uvod', 'k_fotka', 'k_fotka_popis', 'k_fotka_titulok', 'k_pribeh',
            'k_poslanie', 'k_kontakt_meno', 'k_kontakt_telefon', 'k_kontakt_email', 'k_strava', 'k_facebook'],
            array_values(array_filter(array_column($stranky['klub/klub/index.html']['polia'], 'id'), static fn (string $i): bool => str_starts_with($i, 'k_'))));
    }

    public function testRedaktorVidiZoznamAEditorSPredvolenymiTextami(): void
    {
        $this->prihlas('redaktor@example.sk');
        $zoznam = $this->get('stranky');
        self::assertSame(200, $zoznam->status);
        foreach (['Úvod klubu', 'O klube', 'Beh hrebeňom Čergova (anglicky)', 'Stránka 404 (Umirak)', 'Klub (cergovrun.sk)', 'Čergovský umirak'] as $text) {
            self::assertStringContainsString($text, $zoznam->telo);
        }
        self::assertStringContainsString('?a=stranky', $zoznam->telo, 'položka menu Stránky');
        $editor = $this->get('stranka', ['k' => 'klub/klub/index.html']);
        self::assertSame(200, $editor->status);
        self::assertStringContainsString('name="p[k_kontakt_meno]"', $editor->telo);
        self::assertStringContainsString('value="Lukáš Višňovský"', $editor->telo);
        self::assertStringContainsString('Pevný rozvrh nemáme.', $editor->telo);
        self::assertStringContainsString('predvolené texty', $editor->telo);
        self::assertSame(404, $this->get('stranka', ['k' => 'klub/neexistuje.html'])->status);
        self::assertSame(404, $this->get('stranka', ['k' => '../../etc/passwd'])->status);
    }

    // ---------------------------------------------------------------- oprávnenia a CSRF

    public function testBezPrihlaseniaAleboBezCsrfNicSaNeuloží(): void
    {
        self::assertSame(303, $this->get('stranky')->status);
        self::assertSame(303, $this->get('stranka', ['k' => 'klub/index.html'])->status);
        $this->prihlas('redaktor@example.sk');
        $odpoved = $this->post('stranka_uloz', ['k' => 'klub/index.html', 'verzia' => '0', 'krok' => 'ulozit', 'p' => ['titul' => 'Hacknuté']], false);
        self::assertSame(403, $odpoved->status);
        self::assertFalse($this->riadok('klub/index.html'));
        self::assertSame(405, $this->get('stranka_uloz')->status);
    }

    public function testRedaktorAAdminSmuUpravit(): void
    {
        foreach (['redaktor@example.sk', 'admin@example.sk'] as $email) {
            $this->prihlas($email);
            self::assertSame(303, $this->uloz('klub/galeria/index.html', ['nadpis' => 'Fotky klubu ' . $email])->status);
            self::assertNotFalse($this->riadok('klub/galeria/index.html'));
            // odkaz na Históriu len tomu, kto na ňu má oprávnenie (inak by viedol na zamietnutý prístup)
            self::assertSame($email === 'admin@example.sk', str_contains($this->get('stranka', ['k' => 'klub/galeria/index.html'])->telo, 'História zmien tejto stránky'));
        }
    }

    // ---------------------------------------------------------------- uloženie, náhľad, zverejnenie

    public function testNezmenenyFormularNevytvoriRiadokAVystupOstaneRovnaky(): void
    {
        $this->zverejnenie()->zverejni();
        $pred = $this->web();
        self::assertNotSame([], $pred);
        $this->prihlas();
        foreach (['klub/index.html', 'klub/klub/index.html', 'klub/404.html', 'hreben/en/index.html'] as $kluc) {
            self::assertSame(303, $this->uloz($kluc, [], 'zverejnit')->status);
            self::assertStringContainsString('predvolené texty', $this->sprava());
            self::assertFalse($this->riadok($kluc), $kluc);
        }
        $this->zverejnenie()->zverejni();
        self::assertSame($pred, $this->web());
    }

    public function testKonceptNeMeniWebAZverejnenieZmeniLenTuStranku(): void
    {
        $this->zverejnenie()->zverejni();
        $pred = $this->web();
        $this->prihlas();
        $this->uloz('klub/index.html', ['titul' => 'Nový titulok úvodu', 'hero_stitok' => 'Bežíme spolu', 'hero_text' => 'Hore <b>kopcom</b>']);
        $r = $this->riadok('klub/index.html');
        self::assertSame('koncept', $r['stav']);
        self::assertSame($pred, $this->web(), 'koncept sa na web nedostane');

        $this->uloz('klub/index.html', ['titul' => 'Nový titulok úvodu', 'hero_stitok' => 'Bežíme spolu', 'hero_text' => 'Hore <b>kopcom</b>'], 'zverejnit');
        self::assertStringContainsString('Stránka je zverejnená', $this->sprava());
        $po = $this->web();
        $zmenene = array_keys(array_diff_assoc($po, $pred));
        self::assertSame([self::KLUB . '/index.html'], $zmenene, 'zmení sa len upravená stránka');
        $html = $this->webSubor(self::KLUB . '/index.html');
        self::assertStringContainsString('<title>Nový titulok úvodu</title>', $html);
        self::assertStringContainsString('<span class="lab">Bežíme spolu</span>', $html);
        self::assertStringContainsString('<p>Hore <b>kopcom</b></p>', $html);
        self::assertStringContainsString('<h2>Preteky</h2>', $html);
        self::assertStringNotContainsString('{{', $html);
        $r = $this->riadok('klub/index.html');
        self::assertSame('zverejnene', $r['stav']);
        self::assertNull($r['koncept']);
        self::assertSame(['titul' => 'Nový titulok úvodu', 'hero_stitok' => 'Bežíme spolu', 'hero_text' => 'Hore <b>kopcom</b>'], json_decode((string) $r['data'], true));
    }

    public function testUpravaZverejnenejStrankyJeKonceptAZahodenieHoVrati(): void
    {
        $this->prihlas();
        $this->uloz('klub/404.html', ['nadpis' => 'Stratil si sa'], 'zverejnit');
        self::assertStringContainsString('<h1>Stratil si sa</h1>', $this->webSubor(self::KLUB . '/404.html'));
        $this->uloz('klub/404.html', ['nadpis' => 'Stratil si sa', 'text' => 'Nový koncept textu']);
        $r = $this->riadok('klub/404.html');
        self::assertNotNull($r['koncept']);
        self::assertStringNotContainsString('Nový koncept textu', $this->webSubor(self::KLUB . '/404.html'));
        self::assertStringContainsString('neuverejnené zmeny', $this->get('stranka', ['k' => 'klub/404.html'])->telo);
        self::assertSame(303, $this->post('stranka_zahodit', ['k' => 'klub/404.html'])->status);
        self::assertNull($this->riadok('klub/404.html')['koncept']);
        self::assertSame('Stratil si sa', json_decode((string) $this->riadok('klub/404.html')['data'], true)['nadpis']);
    }

    public function testZahodenieNikdyNezverejnenejStrankyVratiPredvolene(): void
    {
        $this->prihlas();
        $this->uloz('klub/galeria/index.html', ['nadpis' => 'Fotky']);
        self::assertNotFalse($this->riadok('klub/galeria/index.html'));
        self::assertSame(303, $this->post('stranka_zahodit', ['k' => 'klub/galeria/index.html'])->status);
        self::assertFalse($this->riadok('klub/galeria/index.html'));
        self::assertStringContainsString('predvolené', $this->sprava());
    }

    public function testNahladObsahujeKonceptAWebSaNezmenil(): void
    {
        $this->prihlas();
        $odpoved = $this->uloz('klub/klub/index.html', ['hero_heslo' => 'Hore kopcom!', 'k_kontakt_meno' => 'Nový Kontakt'], 'nahlad');
        self::assertSame(303, $odpoved->status);
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', (string) ($odpoved->hlavicky['Location'] ?? ''), $m));
        $html = (string) file_get_contents($this->tmp . '/nahlad/' . $m[1] . '/' . self::KLUB . '/klub/index.html');
        self::assertStringContainsString('<span class="sar">Hore kopcom!</span>', $html);
        self::assertStringContainsString('Nový Kontakt', (string) file_get_contents($this->tmp . '/nahlad/' . $m[1] . '/' . self::KLUB . '/data/klub.json'));
        self::assertFalse(is_dir($this->tmp . '/web'), 'náhľad nič nezverejnil');
        $editor = $this->get('stranka', ['k' => 'klub/klub/index.html', 'nahlad' => $m[1]]);
        self::assertStringContainsString('otvoriť náhľad', $editor->telo);
        self::assertStringContainsString('/' . $m[1] . '/' . self::KLUB . '/klub/', $editor->telo);
    }

    public function testPoliaKlubaIduDoKlubJsonAFotkaUzNieJeUkazka(): void
    {
        $original = json_decode((string) file_get_contents($this->repo . '/data/klub.json'), true);
        self::assertTrue($original['fotka']['ukazka']);
        $inaFotka = null;
        foreach (scandir($this->repo . '/galeria') ?: [] as $f) {
            if (preg_match('/\.jpe?g$/i', $f) && 'galeria/' . $f !== $original['fotka']['subor']) {
                $inaFotka = 'galeria/' . $f;
                break;
            }
        }
        self::assertNotNull($inaFotka);
        $this->prihlas();
        $this->uloz('klub/klub/index.html', ['k_kontakt_meno' => 'Nová Osoba', 'k_clenovia' => '75', 'k_fotka' => $inaFotka, 'k_pribeh' => '<p>Začali sme <b>pri</b> kopci.</p>',
            'k_strava' => 'https://www.strava.com/clubs/nove', 'k_zalozenie' => '2018-12-01', 'dane_nadpis' => 'Daj nám 2 %'], 'zverejnit');
        $klub = json_decode($this->webSubor(self::KLUB . '/data/klub.json'), true);
        $ocakavane = $original;
        $ocakavane['kontakt']['meno'] = 'Nová Osoba';
        $ocakavane['clenovia'] = 75;
        $ocakavane['fotka']['subor'] = $inaFotka;
        $ocakavane['fotka']['ukazka'] = false;
        $ocakavane['pribeh'] = '<p>Začali sme <b>pri</b> kopci.</p>';
        $ocakavane['odkazy']['strava'] = 'https://www.strava.com/clubs/nove';
        $ocakavane['zalozenie'] = '2018-12-01';
        self::assertSame($ocakavane, $klub);
        self::assertStringContainsString('<h2>Daj nám 2 %</h2>', $this->webSubor(self::KLUB . '/klub/index.html'));
        // texty.json je len podklad pre generátor, na web sa nekopíruje
        foreach (glob($this->tmp . '/web/*/data') ?: [] as $d) {
            self::assertFileDoesNotExist($d . '/texty.json');
        }
    }

    public function testObrazokPriZdielaniAEnglishTitulok(): void
    {
        $this->prihlas();
        // anglická stránka vznikne, keď má pretek anglický text; má vlastné polia (titulok a popis EN)
        $this->db->exec("UPDATE adm_obsah SET data_en = '{\"nazov\":\"Ridge Run\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        $this->uloz('hreben/index.html', ['titul' => 'Beh po hrebeni', 'obrazok' => 'galeria/podium.jpg'], 'zverejnit');
        $this->uloz('hreben/en/index.html', ['titul' => 'Ridge run EN', 'popis' => 'English description'], 'zverejnit');
        $sk = $this->webSubor('behhrebenomcergova.cergovrun.sk/index.html');
        self::assertStringContainsString('<title>Beh po hrebeni</title>', $sk);
        self::assertStringContainsString('content="https://cergovrun.sk/galeria/podium.jpg"', $sk);
        self::assertStringNotContainsString('Ridge run EN', $sk);
        $en = $this->webSubor('behhrebenomcergova.cergovrun.sk/en/index.html');
        self::assertStringContainsString('<html lang="en"', $en);
        self::assertStringContainsString('<title>Ridge run EN</title>', $en);
        self::assertStringContainsString('content="English description"', $en);
        self::assertStringNotContainsString('Beh po hrebeni', $en);
        self::assertStringNotContainsString('Beh po hrebeni', $this->webSubor('cergovskyumirak.cergovrun.sk/index.html'));
    }

    public function testSpolocna404MaTextyPreKazdyWebZvlast(): void
    {
        $this->prihlas();
        $this->uloz('hreben/404.html', ['nadpis' => 'Hrebeň sa stratil'], 'zverejnit');
        self::assertStringContainsString('<h1>Hrebeň sa stratil</h1>', $this->webSubor('behhrebenomcergova.cergovrun.sk/404.html'));
        self::assertStringContainsString('<h1>Táto stránka sa na Čergove stratila.</h1>', $this->webSubor('cergovskyumirak.cergovrun.sk/404.html'));
        self::assertStringContainsString('<h1>Táto stránka sa na Čergove stratila.</h1>', $this->webSubor(self::KLUB . '/404.html'));
    }

    // ---------------------------------------------------------------- verzie a história

    public function testSubehNaRovnakejStranke(): void
    {
        $this->prihlas();
        $this->uloz('klub/galeria/index.html', ['nadpis' => 'Prvý']);
        $r = $this->riadok('klub/galeria/index.html');
        self::assertSame(303, $this->uloz('klub/galeria/index.html', ['nadpis' => 'Druhý'], 'ulozit', (int) $r['verzia'])->status);
        $odpoved = $this->uloz('klub/galeria/index.html', ['nadpis' => 'Tretí'], 'ulozit', (int) $r['verzia']);
        self::assertSame(409, $odpoved->status);
        self::assertStringContainsString('medzitým zmenil niekto iný', $odpoved->telo);
        self::assertStringContainsString('Tretí', $odpoved->telo, 'formulár ostane s tým, čo používateľ poslal');
        self::assertSame('Druhý', json_decode((string) $this->riadok('klub/galeria/index.html')['data'], true)['nadpis']);
        // formulár otvorený pred vznikom riadka (verzia 0) sa po cudzom uložení tiež odmietne
        self::assertSame(409, $this->uloz('klub/galeria/index.html', ['nadpis' => 'Štvrtý'], 'ulozit', 0)->status);
    }

    public function testHistoriaZaznamenaZmenyAVratitObnoviPredvolene(): void
    {
        $this->prihlas('admin@example.sk');
        $this->uloz('klub/404.html', ['text' => 'Prvý text 404'], 'zverejnit');
        self::assertStringContainsString('Prvý text 404', $this->webSubor(self::KLUB . '/404.html'));
        $id = (int) $this->riadok('klub/404.html')['id'];
        $akcie = $this->db->query("SELECT akcia FROM adm_historia WHERE typ = 'stranka' AND polozka_id = {$id} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['vytvorenie', 'zverejnenie'], $akcie, 'vytvorenie a zverejnenie sú v histórii');
        self::assertSame('?a=stranka&id=' . $id, \Cergovrun\Admin\SablonyHistoria::odkazPolozky('stranka', $id));
        self::assertSame(200, $this->get('stranka', ['id' => (string) $id])->status, 'odkaz z Histórie otvorí editor');

        // Vrátiť zmenu „zverejnenie“ = stav pred ňou (koncept), web sa vygeneruje bez úpravy
        $hid = (int) $this->db->query("SELECT id FROM adm_historia WHERE typ = 'stranka' AND akcia = 'zverejnenie' AND polozka_id = {$id}")->fetchColumn();
        $historia = new Historia($this->db, $this->hodiny());
        $verzia = (int) $this->riadok('klub/404.html')['verzia'];
        $this->zverejnenie()->zverejni(fn () => $historia->vrat($hid, $verzia, 1));
        self::assertSame('koncept', $this->riadok('klub/404.html')['stav']);
        self::assertStringNotContainsString('Prvý text 404', $this->webSubor(self::KLUB . '/404.html'));
        self::assertStringContainsString('Adresa neexistuje alebo sa presunula.', $this->webSubor(self::KLUB . '/404.html'));
    }

    // ---------------------------------------------------------------- validácia

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> [kľúč stránky, pole, nepovolená hodnota]
     */
    public static function neplatne(): array
    {
        return [
            'príliš dlhý titulok' => ['klub/index.html', 'titul', str_repeat('a', 91)],
            'zložené zátvorky' => ['klub/index.html', 'hero_stitok', 'Ahoj {{odkaz klub}}'],
            'viac riadkov v jednoriadkovom poli' => ['klub/index.html', 'hero_stitok', "prvý\ndruhý"],
            'blokové značky v odseku' => ['klub/index.html', 'hero_text', '<p>odsek</p><h2>nadpis</h2>'],
            'adresa bez http' => ['klub/klub/index.html', 'k_strava', 'javascript:alert(1)'],
            'adresa s medzerou' => ['klub/klub/index.html', 'k_facebook', 'https://a.sk/ x'],
            'obrázok mimo zoznamu' => ['klub/klub/index.html', 'k_fotka', '../../config/config.php'],
            'obrázok pri zdieľaní mimo zoznamu' => ['klub/index.html', 'obrazok', 'galeria/../app/x.jpg'],
            'číslo nie je číslo' => ['klub/klub/index.html', 'k_clenovia', '12abc'],
            'záporný počet' => ['klub/klub/index.html', 'k_clenovia', '-5'],
            'zlý dátum' => ['klub/klub/index.html', 'k_zalozenie', '2018-13-45'],
            'riadiaci znak' => ['klub/index.html', 'popis', "text\x07zvonček"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('neplatne')]
    public function testNeplatnaHodnotaSaNeulozi(string $kluc, string $pole, string $hodnota): void
    {
        $this->prihlas();
        $odpoved = $this->uloz($kluc, [$pole => $hodnota], 'zverejnit');
        self::assertSame(422, $odpoved->status, $pole);
        self::assertStringContainsString('ma-chybu', $odpoved->telo);
        self::assertFalse($this->riadok($kluc), 'nič sa nezapísalo');
        self::assertFalse(is_dir($this->tmp . '/web'), 'nič sa nezverejnilo');
    }

    public function testHtmlSaCistiAEscapujeSaPlatnyText(): void
    {
        [$data, , $chyby] = StrankyFormular::zFormulara(
            [['id' => 'a', 'nazov' => 'A', 'typ' => 'html', 'max' => 200, 'kam' => 'sablona', 'predvolene' => 'x'],
                ['id' => 'b', 'nazov' => 'B', 'typ' => 'text', 'max' => 50, 'kam' => 'sablona', 'predvolene' => 'y']],
            ['a' => 'Ahoj <b onclick="x()">svet</b><script>alert(1)</script>', 'b' => '  Tom & "Jerry" <3  '],
            ['a' => 'x', 'b' => 'y'],
            []
        );
        self::assertSame([], $chyby);
        self::assertSame(['a' => 'Ahoj <b>svet</b>', 'b' => 'Tom & "Jerry" <3'], $data);
        // do HTML ide text escapovaný, pevná medzera ako &nbsp;
        self::assertSame('Tom &amp; &quot;Jerry&quot; &lt;3&nbsp;1', \Cergovrun\Generator\Texty::vykresli('text', "Tom & \"Jerry\" <3\u{A0}1"));
        self::assertSame('Ahoj <b>svet</b>', \Cergovrun\Generator\Texty::vykresli('html', 'Ahoj <b>svet</b>'));
    }

    public function testOdkazNaSuborZKniznicePrezijeAZverejniSaNaAdresuKlubu(): void
    {
        $this->prihlas();
        $editor = $this->get('stranka', ['k' => 'klub/klub/index.html']);
        self::assertStringContainsString('<div class="nastroje" data-pre="f-dane_krok1" data-bez-nadpisu data-subory="[]" hidden></div>', $editor->telo, 'panel nad HTML poľom');
        self::assertStringContainsString('<script src="', $editor->telo);
        self::assertStringContainsString('editor.js', $editor->telo);
        self::assertStringNotContainsString('data-pre="f-dane_text"', $editor->telo, 'obyčajný text panel nemá');

        $krok = 'Vyplň <a href="media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a>, <a href="#klub-dane">kotva</a>, '
            . '<a href="media/subory/../config.php">zlé</a>, <a href="//evil.sk/">zlé2</a>, <a href="media/fotky/x.jpg">zlé3</a>.';
        $this->uloz('klub/klub/index.html', ['dane_krok1' => $krok], 'zverejnit');
        self::assertStringContainsString('Stránka je zverejnená', $this->sprava());
        $data = json_decode((string) $this->riadok('klub/klub/index.html')['data'], true);
        self::assertSame('Vyplň <a href="media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a>, <a href="#klub-dane">kotva</a>, zlé, zlé2, zlé3.', $data['dane_krok1']);
        $html = $this->webSubor(self::KLUB . '/klub/index.html');
        self::assertStringContainsString('<li>Vyplň <a href="https://cergovrun.sk/media/subory/vyhlasenie-2026-a1b2c3d4.pdf">Vyhlásenie</a>, <a href="https://cergovrun.sk/klub/#klub-dane">kotva</a>, zlé, zlé2, zlé3.</li>', $html);
        self::assertStringNotContainsString('config.php', $html);
    }

    public function testPrazdnePoleAleboRovnakeAkoPredvoleneNieJePrepis(): void
    {
        [$data, , $chyby] = StrankyFormular::zFormulara(
            [['id' => 'a', 'nazov' => 'A', 'typ' => 'text', 'max' => 50, 'kam' => 'sablona', 'predvolene' => 'Galéria'],
                ['id' => 'k_x', 'nazov' => 'X', 'typ' => 'text', 'max' => 50, 'kam' => 'klub', 'cesta' => ['kontakt', 'meno']]],
            ['a' => 'Galéria', 'k_x' => ''],
            ['a' => 'Galéria', 'k_x' => 'Lukáš'],
            []
        );
        self::assertSame([], $chyby);
        self::assertSame([], $data);
    }
}
