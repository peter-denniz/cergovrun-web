<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\HistoriaAkcie;
use Cergovrun\Admin\MediaAkcie;
use Cergovrun\Admin\NovinkyAkcie;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\PretekyAkcie;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\StrankyAkcie;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Admin\VlastneAkcie;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Subory;
use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Stranky;
use Cergovrun\Obsah\VlastnaFormular;
use Cergovrun\Obsah\VlastneStranky;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Úprava 8: vlastné stránky z blokov (Stránky › Nová stránka): vytvorenie, adresa a kolízie, sanitizácia textu, validácia
 * odkazu, poradie blokov, oprávnenia (admin / redaktor / hlavný admin), CSRF, zverejnenie, skrytie, zmazanie, História, menu.
 */
final class VlastneStrankyTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const KLUB = 'cergovrun.sk';
    private const HREBEN = 'behhrebenomcergova.cergovrun.sk';
    private const SUBOR = 'media/subory/cennik-a1b2c3d4.pdf';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-vlastne-test-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp);
        $u = new Pouzivatelia($this->db);
        $u->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        $u->vytvor('admin@example.sk', 'Adm', 'admin', Hesla::hash(self::HESLO));
        $u->vytvor('hlavny@example.sk', 'Hlav', 'hlavny_admin', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->db->exec("INSERT INTO adm_media (druh, nazov, typ, varianty, velkost, povodne_meno, popis)
            VALUES ('subor', 'cennik-a1b2c3d4', 'application/pdf', '[[0,0,\"cennik-a1b2c3d4.pdf\"]]', 100, 'cennik.pdf', 'Cenník 2027')");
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
        $nahlad = self::URL . 'index.php/nahlad/';
        $kniznica = new Kniznica($this->db, $this->tmp . '/media', new Spracovanie(), $this->hodiny());
        $media = new MediaAkcie($kniznica, new Galeria($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad);
        $novinky = new NovinkyAkcie(new Novinky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', self::URL, $media);
        $pretekyDb = new Preteky($this->db, $this->hodiny());
        $vlastne = new VlastneAkcie(new VlastneStranky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad,
            $novinky, $media, $pretekyDb);
        $stranky = new StrankyAkcie(new Stranky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad, $novinky, $vlastne);
        $preteky = new PretekyAkcie($pretekyDb, $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad, $media);
        $historia = new HistoriaAkcie(new Historia($this->db, $this->hodiny()), $zverejnenie, $relacia, '/admin/', null, 30);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, null, $preteky, $historia, null, null, $stranky);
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

    private function prihlas(string $email): void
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
    private function riadok(int $id): array|false
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE id = ? AND typ = 'vlastna'");
        $q->execute([$id]);
        return $q->fetch();
    }

    /** Admin vytvorí stránku; vráti id. */
    private function vytvor(string $web, string $nazov, string $slug = ''): int
    {
        $o = $this->post('vlastna_vytvor', ['web' => $web, 'nazov' => $nazov, 'slug' => $slug]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame(1, preg_match('~id=(\d+)~', (string) $o->hlavicky['Location'], $m));
        return (int) $m[1];
    }

    /**
     * POST editora so stránkou a blokmi.
     * @param list<array<string, string>> $bloky
     * @param array<string, string> $navyse
     */
    private function uloz(int $id, string $krok, array $bloky, string $nazov = 'Ubytovanie', array $navyse = []): Odpoved
    {
        $r = $this->riadok($id);
        self::assertIsArray($r);
        return $this->post('vlastna_uloz', ['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'nazov' => $nazov, 'uvod' => 'Úvod stránky',
            'b' => $bloky, 'krok' => $krok] + $navyse);
    }

    /** @return list<array<string, string>> */
    private static function bloky(): array
    {
        return [
            ['nadpis' => 'Chata', 'text' => "Prvý odsek\n\nDruhý & posledný", 'obrazok' => 'galeria/bezec-listie.jpg', 'alt' => '', 'odkaz_text' => 'Mapa',
                'odkaz' => 'https://mapy.cz/', 'subor' => self::SUBOR, 'subor_text' => ''],
            ['nadpis' => 'Strava', 'text' => '<p>Polievka <b>zdarma</b></p>', 'obrazok' => '', 'alt' => '', 'odkaz_text' => '', 'odkaz' => '/klub/', 'subor' => '', 'subor_text' => ''],
            ['nadpis' => '', 'text' => '', 'obrazok' => '', 'alt' => '', 'odkaz_text' => '', 'odkaz' => '', 'subor' => '', 'subor_text' => ''],
        ];
    }

    private function web(string $priecinok, string $cesta): string
    {
        $subor = $this->tmp . '/web/' . $priecinok . '/' . $cesta;
        return is_file($subor) ? (string) file_get_contents($subor) : '';
    }

    public function testVytvorenieAdresaAKolizie(): void
    {
        $this->prihlas('admin@example.sk');
        self::assertStringContainsString('+ Nová stránka', $this->get('stranky')->telo);
        self::assertStringContainsString('name="nazov"', $this->get('vlastna_nova')->telo);
        $id = $this->vytvor('klub', 'Letný tábor 2027');
        $r = $this->riadok($id);
        self::assertSame('koncept', $r['stav']);
        self::assertSame('klub/letny-tabor-2027', $r['kluc']);
        self::assertSame(['slug' => 'letny-tabor-2027', 'nazov' => 'Letný tábor 2027', 'uvod' => '', 'bloky' => []], json_decode((string) $r['data'], true));
        self::assertSame([], VlastneStranky::export($this->db), 'koncept nie je na webe');
        self::assertStringContainsString('Letný tábor 2027', $this->get('stranky')->telo);
        foreach ([['klub', 'novinky'], ['klub', 'admin'], ['klub', 'hreben'], ['klub', 'beh-hrebenom-cergova'], ['klub', 'letny-tabor-2027'],
            ['hreben', 'en'], ['klub', '../x'], ['klub', 'A b'], ['iny', 'abc']] as [$web, $slug]) {
            $o = $this->post('vlastna_vytvor', ['web' => $web, 'nazov' => 'X', 'slug' => $slug]);
            self::assertSame(422, $o->status, "{$web}/{$slug}");
        }
        // rovnaká adresa na inom webe je v poriadku
        $this->vytvor('hreben', 'Letný tábor 2027');
        // nový pretek nesmie dostať adresu vlastnej stránky klubu (aj konceptu), oba sú v <klub>/<slug>/
        $o = $this->post('pretek_vytvor', ['nazov' => 'Tábor', 'slug' => 'letny-tabor-2027', 'zdroj' => 'prazdny', 'trasa' => '']);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('vlastná stránka', $o->telo);
        // a vlastná stránka klubu nie adresu preteku
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Jarný beh', 'slug' => 'jarny-beh', 'zdroj' => 'prazdny', 'trasa' => ''])->status);
        self::assertSame(422, $this->post('vlastna_vytvor', ['web' => 'klub', 'nazov' => 'X', 'slug' => 'jarny-beh'])->status);
        self::assertSame(303, $this->post('vlastna_vytvor', ['web' => 'umirak', 'nazov' => 'X', 'slug' => 'jarny-beh'])->status);
    }

    public function testSanitizaciaTextu(): void
    {
        $t = VlastnaFormular::text('<p onclick="zle()">A<script>alert(1)</script> <a href="javascript:alert(1)">klik</a> <a href="https://x.sk/" onmouseover="z()">ok</a></p>'
            . '<h2>Nadpis</h2><ul><li>bod</li></ul><img src=x onerror=alert(1)><iframe src="https://zle.sk"></iframe><div>blok</div>');
        self::assertSame('<p>A klik <a href="https://x.sk/">ok</a></p>Nadpis<ul><li>bod</li></ul><p>blok</p>', $t);
        self::assertSame('<p>Riadok 1<br>Riadok 2</p><p>Odsek <b>tučne</b> &amp; a &lt; b</p>', VlastnaFormular::text("Riadok 1\r\nRiadok 2\n\nOdsek <b>tučne</b> & a < b"));
        self::assertSame('', VlastnaFormular::text("  \n "));
        // uložené cez formulár: text na webe je vyčistený
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Bezpečná');
        $b = self::bloky();
        $b[1]['text'] = '<p>Text<script>document.cookie</script> <a href="javascript:alert(1)">x</a> <b onclick="z()">tučne</b></p>';
        self::assertSame(303, $this->uloz($id, 'zverejnit', $b, 'Bezpečná')->status);
        $html = $this->web(self::KLUB, 'bezpecna/index.html');
        self::assertStringContainsString('<div class="vl-text"><p>Text x <b>tučne</b></p></div>', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('document.cookie', $html);
    }

    public function testValidaciaOdkazuObrazkaASuboru(): void
    {
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Odkazy');
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//zly.sk/', 'https://x.sk/"onclick="z', 'mailto:a@b.sk'] as $zly) {
            $b = self::bloky();
            $b[1]['odkaz'] = $zly;
            $o = $this->uloz($id, 'ulozit', $b);
            self::assertSame(422, $o->status, $zly);
            self::assertStringContainsString('nie javascript:', $o->telo);
        }
        $b = self::bloky();
        $b[0]['obrazok'] = 'media/cudzi.jpg';
        $b[0]['subor'] = 'media/subory/cudzi.pdf';
        $o = $this->uloz($id, 'ulozit', $b);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Vyberte obrázok z knižnice.', $o->telo);
        self::assertStringContainsString('Vyberte súbor z knižnice.', $o->telo);
        self::assertSame(303, $this->uloz($id, 'ulozit', self::bloky())->status);
        $data = json_decode((string) $this->riadok($id)['data'], true);
        self::assertCount(2, $data['bloky'], 'prázdny blok sa neuloží');
        self::assertSame('Cenník 2027', $data['bloky'][0]['subor_text'], 'text súboru z knižnice');
        self::assertNotSame('', $data['bloky'][0]['alt'], 'alt z popisu v knižnici');
        self::assertSame('<p>Prvý odsek</p><p>Druhý &amp; posledný</p>', $data['bloky'][0]['text']);
        self::assertSame('/klub/', $data['bloky'][1]['odkaz']);
    }

    public function testPoradieBlokovPridanieAOdstranenie(): void
    {
        $this->prihlas('redaktor@example.sk');
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Poradie');
        $verzia = (int) $this->riadok($id)['verzia'];
        $zaklad = ['id' => (string) $id, 'verzia' => (string) $verzia, 'nazov' => 'Poradie', 'uvod' => '', 'b' => self::bloky()];
        $o = $this->post('vlastna_uloz', $zaklad + ['akcia' => 'dole:0']);
        self::assertSame(200, $o->status);
        self::assertLessThan(strpos($o->telo, 'value="Chata"'), strpos($o->telo, 'value="Strava"'), 'Strava je po posune pred Chatou');
        self::assertStringContainsString('len vo formulári', $o->telo);
        self::assertSame($verzia, (int) $this->riadok($id)['verzia'], 'posun neukladá');
        $o = $this->post('vlastna_uloz', $zaklad + ['akcia' => 'pridat']);
        self::assertSame(4, substr_count($o->telo, '<fieldset class="blok">'));
        $o = $this->post('vlastna_uloz', $zaklad + ['akcia' => 'odobrat:0']);
        self::assertStringNotContainsString('value="Chata"', $o->telo);
        // uloženie v novom poradí
        $b = self::bloky();
        self::assertSame(303, $this->uloz($id, 'zverejnit', [$b[1], $b[0]], 'Poradie')->status);
        $html = $this->web(self::KLUB, 'poradie/index.html');
        self::assertLessThan(strpos($html, '<h2>Chata</h2>'), strpos($html, '<h2>Strava</h2>'));
        self::assertSame(2, substr_count($html, '<article class="vl-blok">'));
        self::assertStringContainsString('class="vl-bloky"', $html);
    }

    public function testOpravnenia(): void
    {
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Pravidlá');
        $this->prihlas('redaktor@example.sk');
        $zoznam = $this->get('stranky')->telo;
        self::assertStringContainsString('Pravidlá', $zoznam);
        self::assertStringNotContainsString('+ Nová stránka', $zoznam);
        self::assertSame(403, $this->get('vlastna_nova')->status);
        self::assertSame(403, $this->post('vlastna_vytvor', ['web' => 'klub', 'nazov' => 'R'])->status);
        $editor = $this->get('vlastna', ['id' => (string) $id])->telo;
        self::assertStringNotContainsString('Zmeniť adresu', $editor);
        self::assertStringNotContainsString('Zmazať stránku', $editor);
        self::assertStringContainsString('Prvé zverejnenie novej stránky robí admin', $editor);
        // redaktor mení obsah, ale koncept nezverejní a adresu nezmení (ani podstrčeným poľom slug)
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky(), 'Pravidlá', ['slug' => 'ina-adresa'])->status);
        $r = $this->riadok($id);
        self::assertSame('koncept', $r['stav']);
        self::assertSame('klub/pravidla', $r['kluc']);
        self::assertStringContainsString('Prvé zverejnenie', $this->sprava());
        self::assertSame(403, $this->post('vlastna_adresa', ['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'slug' => 'ina'])->status);
        self::assertSame(403, $this->post('vlastna_skryt', ['id' => (string) $id])->status);
        self::assertSame(403, $this->post('vlastna_zmazat', ['id' => (string) $id, 'potvrdit' => '1'])->status);
        // admin zverejní, potom redaktor zverejňuje zmeny
        $this->prihlas('admin@example.sk');
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky(), 'Pravidlá')->status);
        self::assertSame(403, $this->post('vlastna_zmazat', ['id' => (string) $id, 'potvrdit' => '1'])->status, 'zmazať smie len hlavný admin');
        $this->prihlas('redaktor@example.sk');
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky(), 'Pravidlá nové')->status);
        self::assertStringContainsString('Pravidlá nové', $this->web(self::KLUB, 'pravidla/index.html'));
        $this->prihlas('hlavny@example.sk');
        self::assertStringContainsString('Zmazať stránku', $this->get('vlastna', ['id' => (string) $id])->telo);
    }

    public function testCsrf(): void
    {
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Csrf');
        $verzia = (int) $this->riadok($id)['verzia'];
        foreach (['vlastna_vytvor' => ['web' => 'klub', 'nazov' => 'Iná'], 'vlastna_uloz' => ['id' => (string) $id, 'verzia' => (string) $verzia, 'nazov' => 'Zmena', 'krok' => 'ulozit'],
            'vlastna_skryt' => ['id' => (string) $id], 'vlastna_adresa' => ['id' => (string) $id, 'verzia' => (string) $verzia, 'slug' => 'zmena']] as $akcia => $post) {
            self::assertSame(403, $this->post($akcia, $post, false)->status, $akcia);
        }
        self::assertSame($verzia, (int) $this->riadok($id)['verzia']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM adm_obsah WHERE typ = 'vlastna'")->fetchColumn());
    }

    public function testZverejnenieNahladSkrytieAdresaZmazanieAVratenie(): void
    {
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('hreben', 'Ubytovanie');
        $o = $this->uloz($id, 'nahlad', self::bloky());
        self::assertSame(1, preg_match('~nahlad=([0-9a-f]{32})~', (string) $o->hlavicky['Location'], $m));
        $nahlad = (string) file_get_contents($this->tmp . '/nahlad/' . $m[1] . '/' . self::HREBEN . '/ubytovanie/index.html');
        self::assertStringContainsString('<h1 class="h2">Ubytovanie</h1>', $nahlad);
        self::assertStringContainsString('/ubytovanie/', $this->get('vlastna', ['id' => (string) $id, 'nahlad' => $m[1]])->telo);
        self::assertSame('', $this->web(self::HREBEN, 'ubytovanie/index.html'), 'náhľad nič nezverejní');
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky())->status);
        $html = $this->web(self::HREBEN, 'ubytovanie/index.html');
        self::assertStringContainsString('<title>Ubytovanie · Čergovrun</title>', $html);
        self::assertStringContainsString('<a class="ghost" href="https://cergovrun.sk/' . self::SUBOR . '" download>Cenník 2027</a>', $html);
        self::assertStringContainsString('<img src="https://cergovrun.sk/galeria/bezec-listie.jpg"', $html);
        self::assertFileExists($this->tmp . '/web/' . self::HREBEN . '/stranky/vlastna/vlastna.css');
        self::assertFileDoesNotExist($this->tmp . '/web/' . self::HREBEN . '/data/vlastne-stranky.json');
        // zmena adresy zverejnenej stránky: web sa zverejní znova
        $r = $this->riadok($id);
        self::assertSame(303, $this->post('vlastna_adresa', ['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'slug' => 'noclah'])->status);
        self::assertSame('', $this->web(self::HREBEN, 'ubytovanie/index.html'));
        self::assertStringContainsString('<h1 class="h2">Ubytovanie</h1>', $this->web(self::HREBEN, 'noclah/index.html'));
        self::assertSame('hreben/noclah', $this->riadok($id)['kluc']);
        // skryť
        self::assertSame(303, $this->post('vlastna_skryt', ['id' => (string) $id])->status);
        self::assertSame('koncept', $this->riadok($id)['stav']);
        self::assertSame('', $this->web(self::HREBEN, 'noclah/index.html'));
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky())->status);
        // zmazať (hlavný admin, s potvrdením), vrátiť z Histórie aj na web
        $this->prihlas('hlavny@example.sk');
        $this->post('vlastna_zmazat', ['id' => (string) $id]);
        self::assertNotFalse($this->riadok($id), 'bez potvrdenia sa nezmaže');
        self::assertSame(303, $this->post('vlastna_zmazat', ['id' => (string) $id, 'potvrdit' => '1'])->status);
        self::assertFalse($this->riadok($id));
        self::assertSame('', $this->web(self::HREBEN, 'noclah/index.html'));
        $hid = (int) $this->db->query("SELECT id FROM adm_historia WHERE typ = 'vlastna' AND akcia = 'zmazanie' ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertStringContainsString('Vlastná stránka: <a href="/admin/?a=historia&amp;polozka=' . $id . '"', $this->get('historia')->telo);
        self::assertSame(303, $this->post('historia_vrat', ['id' => (string) $hid, 'verzia' => '0'])->status, $this->sprava());
        self::assertSame('zverejnene', $this->riadok($id)['stav']);
        self::assertStringContainsString('<h1 class="h2">Ubytovanie</h1>', $this->web(self::HREBEN, 'noclah/index.html'));
    }

    public function testMenuTypStranka(): void
    {
        $vlastne = ['vlastna:5' => 'Ubytovanie (hreben/ubytovanie/)'];
        [$polozky, $chyby] = Nastavenia::overMenu([['typ' => 'stranka', 'stranka' => 'vlastna:5', 'sk' => 'Ubytovanie', 'en' => '']], $vlastne);
        self::assertSame([], $chyby);
        self::assertSame([['stranka' => 'vlastna:5', 'sk' => 'Ubytovanie', 'en' => '']], $polozky);
        self::assertNotSame([], Nastavenia::overMenu([['typ' => 'stranka', 'stranka' => 'vlastna:6', 'sk' => 'X', 'en' => '']], $vlastne)[1], 'nezverejnená stránka');
        self::assertNotSame([], Nastavenia::overMenu([['typ' => 'kotva', 'stranka' => 'vlastna:5', 'kotva' => 'x', 'sk' => 'X', 'en' => '']], $vlastne)[1]);
        // generátor: položka vedie na adresu stránky podľa id; skrytá/zmazaná (nie je v dátach) vypadne
        $data = $this->tmp . '/data';
        Subory::kopiruj($this->repo . '/data', $data);
        file_put_contents($data . '/vlastne-stranky.json', json_encode([['id' => 5, 'web' => 'hreben', 'slug' => 'noclah', 'nazov' => 'Nocľah', 'uvod' => '', 'bloky' => []]]));
        file_put_contents($data . '/nastavenia.json', json_encode(['menu' => ['klub' => [
            ['stranka' => 'novinky', 'sk' => 'Novinky', 'en' => ''], ['stranka' => 'vlastna:5', 'sk' => 'Spanie', 'en' => ''],
            ['stranka' => 'vlastna:9', 'sk' => 'Zmazaná', 'en' => '']]]], JSON_UNESCAPED_UNICODE));
        (new Generator($this->repo, $data))->zostav($this->tmp . '/gen');
        $html = (string) file_get_contents($this->tmp . '/gen/' . self::KLUB . '/index.html');
        self::assertStringContainsString('<a href="https://behhrebenomcergova.cergovrun.sk/noclah/">Spanie</a>', $html);
        self::assertStringNotContainsString('Zmazaná', $html);
        // cez Vzhľad webu: admin vidí zverejnené vlastné stránky vo výbere
        $this->prihlas('admin@example.sk');
        $id = $this->vytvor('klub', 'Do menu');
        self::assertSame(303, $this->uloz($id, 'zverejnit', self::bloky(), 'Do menu')->status);
        self::assertSame(['vlastna:' . $id => 'Do menu (klub/do-menu/)'], (new VlastneStranky($this->db, $this->hodiny()))->preMenu());
    }
}
