<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\MediaAkcie;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\PretekyAkcie;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Formatovac;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Pretek;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Typy;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Krok 7: úprava pretekov v administrácii (formulár, koncept, verzia, náhľad, zverejnenie), roly a CSRF,
 * anglická verzia Behu hrebeňom (`/en/`, prázdne EN pole ukáže SK text) a to, že bez EN je výstup webu nezmenený.
 */
final class PretekyTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const HREBEN = 'behhrebenomcergova.cergovrun.sk';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];
    private bool $sKniznicou = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-preteky-test-' . bin2hex(random_bytes(4));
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
        $zverejnenie = new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad');
        $media = null;
        if ($this->sKniznicou) {
            $kniznica = new Kniznica($this->db, $this->tmp . '/media', new Spracovanie(), $this->hodiny());
            $media = new MediaAkcie($kniznica, new Galeria($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/',
                self::URL . 'index.php/nahlad/');
        }
        $preteky = new PretekyAkcie(new Preteky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/',
            self::URL . 'index.php/nahlad/', $media);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, null, $preteky);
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

    /** @return array<string, mixed> riadok adm_obsah preteku */
    private function riadok(string $slug): array
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'pretek' AND kluc = ?");
        $q->execute([$slug]);
        return $q->fetch();
    }

    /** @return array<string, mixed> */
    private function original(string $slug): array
    {
        foreach (json_decode((string) file_get_contents($this->repo . '/data/preteky.json'), true) as $p) {
            if ($p['slug'] === $slug) {
                return $p;
            }
        }
        self::fail("pretek {$slug}");
    }

    /** Model formulára → polia POST (ako ich pošle prehliadač). @return array<string, mixed> */
    private static function postZModelu(array $m, string $krok = 'ulozit', int $id = 0, int $verzia = 0): array
    {
        $post = ['id' => (string) $id, 'verzia' => (string) $verzia, 'krok' => $krok];
        foreach ($m['sk'] as $k => $v) {
            $post[$k] = $v;
        }
        foreach ($m['en'] as $k => $v) {
            $post[$k . '_en'] = $v;
        }
        foreach ($m['zoznamy'] as $z => $riadky) {
            $post[$z] = $riadky;
        }
        $post['rekordy'] = $m['rekordy'];
        $post['archiv'] = $m['archiv'];
        return $post;
    }

    private function formularPreteku(string $slug, array $zmeny = [], array $enZmeny = []): array
    {
        $r = $this->riadok($slug);
        $pracovny = (new Preteky($this->db, $this->hodiny()))->najdi((int) $r['id']);
        $m = Pretek::doFormulara($pracovny['data'], $pracovny['data_en']);
        foreach ($zmeny as $k => $v) {
            $m['sk'][$k] = $v;
        }
        foreach ($enZmeny as $k => $v) {
            $m['en'][$k] = $v;
        }
        return self::postZModelu($m, 'ulozit', (int) $r['id'], (int) $r['verzia']);
    }

    private function webSubor(string $web, string $cesta): ?string
    {
        $subor = $this->tmp . '/web/' . $web . '/' . $cesta;
        return is_file($subor) ? (string) file_get_contents($subor) : null;
    }

    // ---------------------------------------------------------------- formulár ↔ objekt

    public function testNezmenenyFormularDaBajtovoRovnakyObjekt(): void
    {
        foreach (['hreben', 'umirak'] as $slug) {
            $povodny = $this->original($slug);
            $m = Pretek::doFormulara($povodny, null);
            [$data, $en, , $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, true, []);
            self::assertSame([], $chyby, $slug);
            self::assertSame(Formatovac::kompaktne($povodny), Formatovac::kompaktne($data), $slug);
            self::assertSame([], $en);
        }
    }

    public function testAnglickeTextyPrejduFormularomAMajuRovnakyTvarAkoSk(): void
    {
        $povodny = $this->original('hreben');
        $m = Pretek::doFormulara($povodny, null);
        $m['en']['popis'] = 'The longest mountain race.';
        $m['zoznamy']['cisla'][1]['popis_en'] = 'm of ascent';
        $m['zoznamy']['propozicie'][0]['nazov_en'] = 'Entry fee';
        $m['zoznamy']['propozicie'][0]['hodnota_en'] = '36 EUR';
        [$data, $en, , $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, true, []);
        self::assertSame([], $chyby);
        self::assertSame(Formatovac::kompaktne($povodny), Formatovac::kompaktne($data), 'slovenská časť sa nezmenila');
        self::assertSame('The longest mountain race.', $en['popis']);
        self::assertSame([[], ['popis' => 'm of ascent'], [], []], $en['cisla']);
        self::assertSame(['nazov' => 'Entry fee', 'hodnota' => '36 EUR'], $en['propozicie'][0]);
        self::assertArrayNotHasKey('harmonogram', $en);
        // späť do formulára: EN riadky sedia k SK riadkom
        $znova = Pretek::doFormulara($data, $en);
        self::assertSame('m of ascent', $znova['zoznamy']['cisla'][1]['popis_en']);
        self::assertSame('', $znova['zoznamy']['cisla'][0]['popis_en']);
        // pretek bez EN verzie anglické polia ignoruje
        [, $bezEn] = Pretek::zFormulara(self::postZModelu($m), $povodny, false, []);
        self::assertNull($bezEn);
    }

    public function testPrazdnyRiadokSaZahodiAZmazanyRiadokOdnesieAjEnText(): void
    {
        $povodny = $this->original('hreben');
        $m = Pretek::doFormulara($povodny, null);
        $m['zoznamy']['cisla'][0]['popis_en'] = 'km';
        $m['zoznamy']['cisla'][1] = array_fill_keys(array_keys($m['zoznamy']['cisla'][1]), '');
        $m['zoznamy']['cisla'][] = array_fill_keys(array_keys($m['zoznamy']['cisla'][1]), '');
        [$data, $en, , $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, true, []);
        self::assertSame([], $chyby);
        self::assertCount(3, $data['cisla']);
        self::assertSame('150', $data['cisla'][2]['hodnota']);
        self::assertSame([['popis' => 'km'], [], []], $en['cisla']);
    }

    public function testNeplatneVstupyAProtiXss(): void
    {
        $povodny = $this->original('hreben');
        $m = Pretek::doFormulara($povodny, null);
        $m['sk']['popis'] = '<script>alert(1)</script>';
        $m['en']['stav'] = 'Race &amp; run';
        $m['sk']['registracia'] = 'javascript:alert(1)';
        $m['sk']['gpx'] = 'media/subory/cudzi.gpx';
        $m['sk']['datum'] = '2026-02-30';
        $m['sk']['itra'] = 'x';
        $m['zoznamy']['propozicie'][0]['hodnota'] = '<img src=x onerror=alert(1)>';
        $m['zoznamy']['obcerstvovacky'][0]['km_trasy'] = 'šesť';
        $m['zoznamy']['harmonogram'][0]['popis'] = '';
        $m['rekordy']['muzi']['rok'] = '20x6';
        $m['archiv'][0]['vysledky'] = 'ftp://x';
        $m['archiv'][1]['datum'] = 'včera';
        [$data, , $model, $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, true, ['media/subory/dobry.gpx']);
        self::assertNull($data);
        foreach (['popis', 'stav_en', 'registracia', 'gpx', 'datum', 'itra', 'propozicie.0.hodnota', 'obcerstvovacky.0.km_trasy',
            'harmonogram.0.popis', 'rekordy.muzi.rok', 'archiv.0.vysledky', 'archiv.1.datum'] as $k) {
            self::assertArrayHasKey($k, $chyby, $k);
        }
        self::assertSame('<script>alert(1)</script>', $model['sk']['popis'], 'formulár sa vráti s tým, čo používateľ poslal');
        // GPX z knižnice je povolený, len ak je v zozname
        $m['sk']['gpx'] = 'media/subory/dobry.gpx';
        self::assertArrayNotHasKey('gpx', Pretek::zFormulara(self::postZModelu($m), $povodny, true, ['media/subory/dobry.gpx'])[3]);
    }

    public function testNovyRiadokPridanyVNaviac(): void
    {
        $povodny = $this->original('umirak');
        $m = Pretek::doFormulara($povodny, null);
        $m['zoznamy']['doprava'][] = ['nazov' => 'Vlak', 'hodnota' => 'nie je', 'nazov_en' => '', 'hodnota_en' => ''];
        $m['archiv'][] = ['rocnik' => '2027', 'datum' => '2027-06-26', 'v_cieli' => '50', 'vitaz_meno' => 'A', 'vitaz_cas' => '2:30:00',
            'vitazka_meno' => 'B', 'vitazka_cas' => '3:00:00', 'vysledky' => ''];
        [$data, , , $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, false, []);
        self::assertSame([], $chyby);
        self::assertSame(['nazov' => 'Vlak', 'hodnota' => 'nie je'], end($data['doprava']));
        self::assertSame(2027, end($data['archiv'])['rocnik']);
        self::assertSame(['meno' => 'A', 'cas' => '2:30:00'], end($data['archiv'])['vitaz']);
    }

    // ---------------------------------------------------------------- roly, CSRF, metódy

    public function testRedaktorNemaPristupAAnonymPresmerovany(): void
    {
        $id = (int) $this->riadok('hreben')['id'];
        foreach (PretekyAkcie::AKCIE as $akcia => [$metody]) {
            $this->relaciaData = [];
            $o = $metody === ['GET'] ? $this->get($akcia, ['id' => (string) $id]) : $this->post($akcia, ['id' => (string) $id], false);
            self::assertContains($o->status, [303, 403], "{$akcia} bez prihlásenia");
        }
        $this->prihlas('redaktor@example.sk');
        foreach (PretekyAkcie::AKCIE as $akcia => [$metody]) {
            $o = $metody === ['GET'] ? $this->get($akcia, ['id' => (string) $id]) : $this->post($akcia, ['id' => (string) $id]);
            self::assertSame(403, $o->status, "{$akcia} redaktor");
        }
        // redaktor v menu Pretekov nevidí
        self::assertStringNotContainsString('?a=preteky', $this->get('prehlad')->telo);
    }

    public function testAdminVidiMenuAZoznamAEditor(): void
    {
        $this->prihlas();
        self::assertStringContainsString('?a=preteky', $this->get('prehlad')->telo);
        $z = $this->get('preteky');
        self::assertSame(200, $z->status);
        self::assertStringContainsString('Beh hrebeňom Čergova', $z->telo);
        self::assertStringContainsString('Čergovský umirak', $z->telo);
        $r = $this->riadok('hreben');
        $e = $this->get('pretek', ['id' => (string) $r['id']]);
        self::assertSame(200, $e->status);
        self::assertStringContainsString('name="csrf"', $e->telo);
        self::assertStringContainsString('name="popis_en"', $e->telo, 'Beh hrebeňom má anglické polia');
        self::assertStringContainsString('riadky.js', $e->telo);
        $u = $this->get('pretek', ['id' => (string) $this->riadok('umirak')['id']]);
        self::assertStringNotContainsString('name="popis_en"', $u->telo, 'Čergovský umirak nemá anglickú verziu');
        self::assertSame(404, $this->get('pretek', ['id' => '99999'])->status);
        self::assertSame(404, $this->get('pretek', ['id' => 'x'])->status);
    }

    public function testPostBezCsrfAGetNaPostAkcii(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        foreach (['pretek_uloz', 'pretek_zahodit'] as $akcia) {
            self::assertSame(403, $this->post($akcia, ['id' => (string) $r['id']], false)->status, $akcia);
            self::assertSame(405, $this->get($akcia)->status, $akcia);
        }
        self::assertSame(405, $this->post('pretek', ['id' => (string) $r['id']])->status);
        self::assertSame(1, (int) $this->riadok('hreben')['verzia'], 'nič sa nezmenilo');
    }

    // ---------------------------------------------------------------- ukladanie a zverejnenie

    public function testGpxZKniznicejeVyberAOmylNepresvedcuje(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $e = $this->get('pretek', ['id' => (string) $r['id']]);
        self::assertStringContainsString('<select id="f-gpx_subor" name="gpx_subor">', $e->telo);
        self::assertStringNotContainsString('<datalist', $e->telo);
        // súbor mimo knižnice sa ignoruje, platí textové pole
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['gpx_subor' => 'media/subory/cudzi.gpx', 'gpx' => '']));
        self::assertSame(303, $o->status, $o->telo);
        $koncept = json_decode((string) $this->riadok('hreben')['koncept'], true);
        self::assertSame('', $koncept['gpx'] ?? '');
    }

    private function pridajGpxDoKniznice(): string
    {
        $this->db->exec("INSERT INTO adm_media (druh, nazov, typ, varianty, velkost, povodne_meno, popis)
            VALUES ('subor', 'trasa-s-2-bodmi-a318aec5', 'application/gpx+xml', '[[0,0,\"trasa-s-2-bodmi-a318aec5.gpx\"]]', 100, 'trasa.gpx', 'trasa s 2 bodmi')");
        $this->sKniznicou = true;
        // súbor musí byť aj na disku: pri uložení preteku sa z neho prepočíta trať na mape
        Subory::priecinok($this->tmp . '/media/subory');
        file_put_contents($this->tmp . '/media/subory/trasa-s-2-bodmi-a318aec5.gpx',
            '<gpx xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg><trkpt lat="49.1" lon="21.1"><ele>1000</ele></trkpt>'
            . '<trkpt lat="49.2" lon="21.2"><ele>1100</ele></trkpt></trkseg></trk></gpx>');
        return 'media/subory/trasa-s-2-bodmi-a318aec5.gpx';
    }

    public function testCestaZKniznicePrijataVPoliAdresy(): void
    {
        $cesta = $this->pridajGpxDoKniznice();
        $this->prihlas();
        // formulár ponúka súbor z knižnice a pole adresy je obyčajný text (nie type=url, bez pattern)
        $e = $this->get('pretek', ['id' => (string) $this->riadok('hreben')['id']]);
        self::assertStringContainsString('<option value="' . $cesta . '">', $e->telo);
        self::assertMatchesRegularExpression('/<input id="f-gpx" type="text" name="gpx"(?![^>]*pattern)[^>]*>/', $e->telo);

        // Petrov prípad: relatívna cesta do knižnice len v poli adresy, nič nevybraté v zozname
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['gpx' => $cesta, 'gpx_subor' => '']));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame($cesta, json_decode((string) $this->riadok('hreben')['koncept'], true)['gpx']);

        // vybraný súbor z knižnice + neplatná adresa v poli: uloží sa súbor
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['gpx' => 'toto nie je adresa', 'gpx_subor' => $cesta]));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame($cesta, json_decode((string) $this->riadok('hreben')['koncept'], true)['gpx']);

        // cesta, ktorá v knižnici nie je, alebo nebezpečná, sa odmietne
        foreach (['media/subory/ina.gpx', 'media/subory/../../config/config.php', 'javascript:alert(1)', '/etc/passwd'] as $zla) {
            $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['gpx' => $zla, 'gpx_subor' => '']));
            self::assertSame(422, $o->status, $zla);
            self::assertStringContainsString('Zadajte adresu', $o->telo, $zla);
        }
        // http(s) adresa ďalej prejde
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['gpx' => 'https://example.sk/trasa.gpx', 'gpx_subor' => '']));
        self::assertSame(303, $o->status, $o->telo);
    }

    public function testZFormularaPrijmeAjKniznicuVoTvareCestaPopis(): void
    {
        $povodny = $this->original('hreben');
        $m = Pretek::doFormulara($povodny, null);
        $m['sk']['gpx'] = 'media/subory/dobry.gpx';
        [$data, , , $chyby] = Pretek::zFormulara(self::postZModelu($m), $povodny, false, ['media/subory/dobry.gpx' => 'Dobrá trať']);
        self::assertSame([], $chyby);
        self::assertSame('media/subory/dobry.gpx', $data['gpx']);
        $m['sk']['gpx'] = 'Dobrá trať';
        self::assertArrayHasKey('gpx', Pretek::zFormulara(self::postZModelu($m), $povodny, false, ['media/subory/dobry.gpx' => 'Dobrá trať'])[3], 'popis nie je cesta');
    }

    public function testUlozenieJeKonceptAWebSaZmeniAzPoZverejneni(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['stav' => 'Registrácia 2027 sa otvorí 1. 9.']));
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringContainsString('Zmeny sú uložené ako koncept', $this->sprava());
        $po = $this->riadok('hreben');
        self::assertSame('zverejnene', $po['stav']);
        self::assertNotNull($po['koncept']);
        self::assertSame($r['data'], $po['data'], 'zverejnená verzia sa nezmenila');
        self::assertSame(2, (int) $po['verzia']);
        // zverejnenie iného preteku neprepustí cudzí koncept
        self::assertSame(303, $this->post('pretek_uloz', array_replace($this->formularPreteku('umirak'), ['krok' => 'zverejnit']))->status);
        $web = (string) $this->webSubor(self::HREBEN, 'data/preteky.json');
        self::assertStringNotContainsString('Registrácia 2027', $web);

        $po = $this->riadok('hreben');
        $o = $this->post('pretek_uloz', array_replace($this->formularPreteku('hreben'), ['krok' => 'zverejnit', 'verzia' => (string) $po['verzia']]));
        self::assertSame(303, $o->status);
        self::assertSame('Pretek je zverejnený na webe.', $this->sprava());
        self::assertStringContainsString('Registrácia 2027 sa otvorí 1. 9.', (string) $this->webSubor(self::HREBEN, 'data/preteky.json'));
        $po = $this->riadok('hreben');
        self::assertNull($po['koncept']);
        self::assertStringContainsString('Registrácia 2027', (string) $po['data']);
    }

    public function testSuvisleUlozenieStarouVerziouMa409AZahodenieZmien(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $form = $this->formularPreteku('hreben', ['stav' => 'Prvá úprava']);
        self::assertSame(303, $this->post('pretek_uloz', $form)->status);
        $o = $this->post('pretek_uloz', array_replace($form, ['stav' => 'Druhá úprava'])); // stará verzia
        self::assertSame(409, $o->status);
        self::assertStringContainsString('zmenil niekto iný', $o->telo);
        self::assertStringContainsString('Druhá úprava', $o->telo, 'používateľ nepríde o text');

        self::assertSame(303, $this->post('pretek_zahodit', ['id' => (string) $r['id']])->status);
        self::assertNull($this->riadok('hreben')['koncept']);
        self::assertSame(303, $this->post('pretek_zahodit', ['id' => (string) $r['id']])->status);
        self::assertSame('Pretek nemá neuverejnené zmeny.', substr($this->sprava(), 1));
    }

    public function testChybaVFormulariVratiFormularSChybamiBezZapisu(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $o = $this->post('pretek_uloz', $this->formularPreteku('hreben', ['popis' => '<b>x</b>', 'datum' => '']));
        self::assertSame(422, $o->status);
        self::assertStringContainsString('class="chyba-pola"', $o->telo);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $o->telo, 'vrátené hodnoty sú escapované');
        self::assertSame($r['verzia'], $this->riadok('hreben')['verzia']);
    }

    // ---------------------------------------------------------------- anglická verzia

    public function testBezAnglickychTextovNeVznikneEnAVystupSaNezmeni(): void
    {
        $this->prihlas();
        $form = $this->formularPreteku('hreben', ['stav' => 'Nový stav']);
        $this->post('pretek_uloz', $form);
        $po = $this->riadok('hreben');
        self::assertSame(303, $this->post('pretek_uloz', array_replace($form, ['krok' => 'zverejnit', 'verzia' => (string) $po['verzia']]))->status);
        self::assertNull($this->webSubor(self::HREBEN, 'en/index.html'));
        self::assertFileDoesNotExist($this->tmp . '/web/' . self::HREBEN . '/data/' . Typy::EN_PRETEKY);
        self::assertNotNull($this->webSubor(self::HREBEN, 'index.html'));
        self::assertStringNotContainsString('id="data-preteky"', (string) $this->webSubor(self::HREBEN, 'index.html'));
        // EN je opt-in: pri exporte bez EN súbor nevznikne
        $ciel = $this->tmp . '/export';
        (new Export($this->db))->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::EN_PRETEKY);
    }

    public function testEnStrankaSaVygenerujeAPrazdnePoleUkazeSkText(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $m = Pretek::doFormulara(json_decode((string) $r['data'], true), null);
        $m['en']['popis'] = 'The longest mountain race in the range.';
        $m['en']['nazov'] = '';
        $m['zoznamy']['cisla'][1]['popis_en'] = 'm of ascent';
        $m['zoznamy']['harmonogram'][2]['popis_en'] = 'Start';
        $post = self::postZModelu($m, 'zverejnit', (int) $r['id'], (int) $r['verzia']);
        $o = $this->post('pretek_uloz', $post);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Pretek je zverejnený na webe.', $this->sprava());

        $en = $this->webSubor(self::HREBEN, 'en/index.html');
        self::assertNotNull($en, 'EN stránka sa vygenerovala');
        self::assertStringContainsString('<html lang="en"', $en);
        self::assertStringContainsString('content="en_US"', $en);
        self::assertStringContainsString('<base href="../">', $en);
        self::assertStringContainsString('https://cergovrun.sk/', $en, 'odkazy na klub ostávajú');
        self::assertStringContainsString('<title>Beh hrebeňom Čergova (Ridge Run of Čergov)', $en);
        self::assertSame(1, preg_match('~<script type="application/json" id="data-preteky">(.*?)</script>~s', $en, $s));
        $preteky = json_decode($s[1], true, 64, JSON_THROW_ON_ERROR);
        $h = $preteky[0];
        $sk = $this->original('hreben');
        self::assertSame('hreben', $h['slug']);
        self::assertSame('The longest mountain race in the range.', $h['popis'], 'vyplnené EN pole');
        self::assertSame($sk['podnadpis'], $h['podnadpis'], 'prázdne EN pole = SK text');
        self::assertSame($sk['nazov'], $h['nazov']);
        self::assertSame('m of ascent', $h['cisla'][1]['popis']);
        self::assertSame($sk['cisla'][0], $h['cisla'][0]);
        self::assertSame('Start', $h['harmonogram'][2]['popis']);
        self::assertSame($sk['harmonogram'][1], $h['harmonogram'][1]);
        self::assertSame($sk['gpx'], $h['gpx'], 'adresy sa neprekladajú');
        self::assertSame($this->original('umirak'), $preteky[1], 'pretek bez EN ostáva celý SK');

        // slovenská stránka sa nezmenila a EN súbor nie je medzi verejnými dátami
        $skStranka = (string) $this->webSubor(self::HREBEN, 'index.html');
        self::assertStringContainsString('<html lang="sk"', $skStranka);
        self::assertStringNotContainsString('id="data-preteky"', $skStranka);
        self::assertFileDoesNotExist($this->tmp . '/web/' . self::HREBEN . '/data/' . Typy::EN_PRETEKY);
        $dataSk = json_decode((string) $this->webSubor(self::HREBEN, 'data/preteky.json'), true);
        self::assertSame($sk['popis'], $dataSk[0]['popis'], 'data/preteky.json ostáva slovenské');
        // Čergovský umirak EN stránku nemá
        self::assertNull($this->webSubor('cergovskyumirak.cergovrun.sk', 'en/index.html'));
        // EN texty sú v DB v data_en a export ich zapíše do preteky.en.json
        self::assertNotNull($this->riadok('hreben')['data_en']);
        self::assertNull($this->riadok('umirak')['data_en']);
    }

    public function testNahladEnKonceptuAEnZoZverejnenejVerzieNezmiznePriInomZverejneni(): void
    {
        $this->prihlas();
        $r = $this->riadok('hreben');
        $m = Pretek::doFormulara(json_decode((string) $r['data'], true), null);
        $m['en']['popis'] = 'First English text.';
        $this->post('pretek_uloz', self::postZModelu($m, 'zverejnit', (int) $r['id'], (int) $r['verzia']));
        self::assertStringContainsString('First English text.', (string) $this->webSubor(self::HREBEN, 'en/index.html'));

        // nový EN text len ako koncept + náhľad: web ostane, náhľad má nový text
        $r = $this->riadok('hreben');
        $m['en']['popis'] = 'Draft English text.';
        $o = $this->post('pretek_uloz', self::postZModelu($m, 'nahlad', (int) $r['id'], (int) $r['verzia']));
        self::assertSame(303, $o->status);
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', $o->hlavicky['Location'], $pid), $o->hlavicky['Location']);
        $nahlad = (string) file_get_contents($this->tmp . '/nahlad/' . $pid[1] . '/' . self::HREBEN . '/en/index.html');
        self::assertStringContainsString('Draft English text.', $nahlad);
        self::assertStringNotContainsString('First English text.', $nahlad);
        self::assertStringContainsString('First English text.', (string) $this->webSubor(self::HREBEN, 'en/index.html'), 'web sa nezmenil');
        $po = $this->riadok('hreben');
        self::assertStringContainsString('First English text.', (string) $po['data_en']);
        self::assertStringContainsString('Draft English text.', (string) $po['koncept_en']);

        // editor ukáže odkazy na náhľad SK aj EN
        $e = $this->get('pretek', ['id' => (string) $r['id'], 'nahlad' => $pid[1]]);
        self::assertStringContainsString($pid[1] . '/' . self::HREBEN . '/en/', $e->telo);

        // koncept EN nepreniká pri zverejnení iného preteku
        $this->post('pretek_uloz', array_replace($this->formularPreteku('umirak'), ['krok' => 'zverejnit']));
        self::assertStringContainsString('First English text.', (string) $this->webSubor(self::HREBEN, 'en/index.html'));
        // zahodenie zmien zahodí aj EN koncept
        self::assertSame(303, $this->post('pretek_zahodit', ['id' => (string) $r['id']])->status);
        self::assertNull($this->riadok('hreben')['koncept_en']);
    }

    public function testPretekBezEnVerzieIgnorujeAnglickePolia(): void
    {
        $this->prihlas();
        $r = $this->riadok('umirak');
        $post = $this->formularPreteku('umirak') + ['popis_en' => 'Should be ignored'];
        self::assertSame(303, $this->post('pretek_uloz', array_replace($post, ['krok' => 'zverejnit']))->status);
        self::assertNull($this->riadok('umirak')['data_en']);
        self::assertNull($this->webSubor('cergovskyumirak.cergovrun.sk', 'en/index.html'));
        self::assertSame($r['id'], $this->riadok('umirak')['id']);
    }

    // ---------------------------------------------------------------- generátor

    public function testVlozenaEnDataNemozuUkoncitZnackuScript(): void
    {
        $zdrojDat = $this->tmp . '/data';
        Subory::priecinok($zdrojDat);
        foreach (['preteky.json', 'novinky.json', 'klub.json', 'trate.json', 'galeria.json', 'vybehy.json'] as $f) {
            copy($this->repo . '/data/' . $f, $zdrojDat . '/' . $f);
        }
        file_put_contents($zdrojDat . '/' . Typy::EN_PRETEKY, json_encode([['slug' => 'hreben', 'popis' => '</script><b>x</b> & <!-- y']]));
        (new Generator($this->repo, $zdrojDat))->zostav($this->tmp . '/gen');
        $en = (string) file_get_contents($this->tmp . '/gen/' . self::HREBEN . '/en/index.html');
        self::assertStringNotContainsString('</script><b>', $en);
        self::assertStringNotContainsString('<!-- y', $en);
        self::assertSame(1, preg_match('~id="data-preteky">(.*?)</script>~s', $en, $s));
        self::assertSame('</script><b>x</b> & <!-- y', json_decode($s[1], true)[0]['popis']);
    }
}
