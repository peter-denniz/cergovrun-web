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
use Cergovrun\Admin\PretekyAkcie;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\Roly;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Generator\Generator;
use Cergovrun\Generator\NovyPretek;
use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Nastavenia;
use Cergovrun\Obsah\Pretek;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Krok 5 úprav: nový pretek z administrácie (web v podpriečinku klubu cergovrun.sk/<slug>/). Slug (diakritika,
 * kolízie, vyhradené adresy, traversal), koncept sa negeneruje, zverejnenie do podpriečinka, skrytie a zmazanie
 * (len hlavný admin, s potvrdením, ostane v histórii), ochrana pretekov s vlastným webom (hreben, umirak).
 */
final class NovyPretekTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-novy-pretek-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp);
        $u = new Pouzivatelia($this->db);
        $u->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        $u->vytvor('admin@example.sk', 'Adm', 'admin', Hesla::hash(self::HESLO));
        $u->vytvor('hlavny@example.sk', 'Hlavný', 'hlavny_admin', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->relaciaData = [];
    }

    protected function tearDown(): void
    {
        Subory::zmaz($this->tmp);
    }

    // ---------------------------------------------------------------- slug (čisté funkcie)

    public function testSlugZNazvuBezDiakritiky(): void
    {
        self::assertSame('jarny-beh-cergova-2027', NovyPretek::slugZNazvu('Jarný beh Čergova 2027!'));
        self::assertSame('zltohnedy-kon-uplne-dlhy-nazov-preteku-v', NovyPretek::slugZNazvu('Žltohnedý kôň – úplne dlhý názov preteku v horách Čergova'));
        self::assertLessThanOrEqual(40, strlen(NovyPretek::slugZNazvu(str_repeat('ábc ', 30))));
        self::assertSame('', NovyPretek::slugZNazvu('!!!'));
    }

    public function testPlatnySlug(): void
    {
        foreach (['ab', 'jarny-beh', 'beh-2027', str_repeat('a', 40)] as $ok) {
            self::assertTrue(NovyPretek::jeSlug($ok), $ok);
        }
        foreach (['a', str_repeat('a', 41), '-ab', 'ab-', 'a--b', '../x', '..', 'a/b', 'a\\b', 'Ab', 'jarný', 'a b', "ab\0", 'a.b', '', null, 5] as $zly) {
            self::assertFalse(NovyPretek::jeSlug($zly), var_export($zly, true));
        }
    }

    public function testVyhradeneAKolizie(): void
    {
        $g = new Generator($this->repo);
        $stranky = $g->stranky();
        $weby = $g->weby();
        foreach (['admin', 'app', 'galeria', 'klub', 'vyzvy', 'en', 'novinky', 'data', 'assets', 'spolocne', 'stranky', 'media', 'hreben', 'umirak', '404'] as $r) {
            self::assertNotNull(NovyPretek::chybaSlugu($r, $stranky, $weby, []), "vyhradené: {$r}");
        }
        self::assertStringContainsString('už existuje', (string) NovyPretek::chybaSlugu('jarny-beh', $stranky, $weby, ['jarny-beh']));
        self::assertStringContainsString('2 až 40', (string) NovyPretek::chybaSlugu('../klub', $stranky, $weby, []));
        self::assertNull(NovyPretek::chybaSlugu('jarny-beh', $stranky, $weby, ['hreben', 'umirak']));
    }

    public function testOpravnenia(): void
    {
        self::assertTrue(Roly::smie('admin', 'preteky'));
        self::assertFalse(Roly::smie('redaktor', 'preteky'));
        self::assertFalse(Roly::smie('admin', 'preteky_zmazat'));
        self::assertTrue(Roly::smie('hlavny_admin', 'preteky_zmazat'));
    }

    // ---------------------------------------------------------------- administrácia

    public function testVytvorenieZPrazdnejSablonyJeKonceptANieJeNaWebe(): void
    {
        $this->prihlas();
        self::assertStringContainsString('Vytvoriť koncept', $this->get('pretek_novy')->telo);
        $o = $this->post('pretek_vytvor', ['nazov' => 'Jarný beh Čergova', 'slug' => '', 'zdroj' => 'prazdny', 'trasa' => '']);
        self::assertSame(303, $o->status, $o->telo);
        $r = $this->riadok('jarny-beh-cergova');
        self::assertSame('koncept', $r['stav']);
        self::assertSame('jarny-beh-cergova', $r['web']);
        self::assertGreaterThan((int) $this->riadok('umirak')['poradie'], (int) $r['poradie'], 'na koniec, pozadie webu kreslia prvé dva preteky');
        $data = json_decode((string) $r['data'], true);
        self::assertSame('jarny-beh-cergova', $data['slug']);
        self::assertSame('hreben', $data['trasa'], 'prázdna šablóna = prvá trasa');
        self::assertFalse($data['hlavny']);
        self::assertSame(['cisla', 'zvyraznenie', 'vysledky'], array_keys($data['karta']));
        // editor otvorí nový pretek s výberom trasy, kartou a anglickými poľami (šablóna má EN)
        $e = $this->get('pretek', ['id' => (string) $r['id']])->telo;
        self::assertStringContainsString('name="trasa"', $e);
        self::assertStringContainsString('name="karta[zvyraznenie][meno]"', $e);
        self::assertStringContainsString('name="nazov_en"', $e);
        self::assertStringNotContainsString('pretek_stiahnut', $e, 'koncept sa nedá skryť, na webe nie je');
        self::assertStringNotContainsString('pretek_zmazat', $e, 'admin nemá tlačidlo zmazať (len hlavný admin)');
        // koncept sa pri zverejnení iného obsahu negeneruje
        $this->zverejnenie()->zverejni();
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/index.html');
        self::assertDirectoryDoesNotExist($this->tmp . '/web/cergovrun.sk/jarny-beh-cergova');
        self::assertStringNotContainsString('jarny-beh-cergova', (string) file_get_contents($this->tmp . '/web/cergovrun.sk/data/preteky.json'));
    }

    public function testKopiaZverejnenieDoPodpriecinkaASkrytie(): void
    {
        $this->prihlas();
        $hreben = $this->riadok('hreben');
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Nočný beh', 'slug' => 'nocny-beh', 'zdroj' => (string) $hreben['id'], 'trasa' => 'umirak'])->status);
        $r = $this->riadok('nocny-beh');
        $data = json_decode((string) $r['data'], true);
        $povodne = json_decode((string) $hreben['data'], true);
        self::assertSame('Nočný beh', $data['nazov']);
        self::assertSame('', $data['logo']);
        self::assertFalse($data['hlavny']);
        self::assertSame('umirak', $data['trasa']);
        self::assertSame($povodne['propozicie'], $data['propozicie']);
        self::assertSame(array_keys($povodne), array_keys($data), 'rovnaký tvar ako pôvodný pretek');
        self::assertNull($r['data_en'], 'anglické texty sa nekopírujú');

        // zverejniť z editora (nezmenený formulár aj s kartou a trasou)
        $m = Pretek::doFormulara($data, null);
        $o = $this->post('pretek_uloz', self::postZModelu($m, 'zverejnit', (int) $r['id'], (int) $r['verzia']));
        self::assertSame(303, $o->status);
        self::assertSame('Pretek je zverejnený na webe.', $this->relaciaData['sprava'] ?? '');
        self::assertSame((string) $r['data'], (string) $this->riadok('nocny-beh')['data'], 'nezmenený formulár = rovnaký objekt');
        $web = $this->tmp . '/web/cergovrun.sk/nocny-beh';
        $html = (string) file_get_contents($web . '/index.html');
        self::assertStringContainsString('data-web="nocny-beh"', $html);
        self::assertStringContainsString('<title>Nočný beh · Čergovrun</title>', $html);
        self::assertStringContainsString('content="https://cergovrun.sk/nocny-beh/"', $html);
        self::assertFileExists($web . '/spolocne/styly.css');
        self::assertDirectoryDoesNotExist($this->tmp . '/web/nocny-beh');
        self::assertStringContainsString('"nocny-beh": {"adresa": "https://cergovrun.sk/nocny-beh/"}',
            (string) file_get_contents($this->tmp . '/web/cergovrun.sk/index.html'));

        // skryť z webu: stav koncept, priečinok zmizne
        self::assertSame(303, $this->post('pretek_stiahnut', ['id' => (string) $r['id']])->status);
        self::assertSame('koncept', $this->riadok('nocny-beh')['stav']);
        self::assertDirectoryDoesNotExist($web);
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/index.html');
    }

    public function testChybySluguARoly(): void
    {
        $this->prihlas();
        foreach (['novinky', '../klub', 'hreben', 'admin', 'a', 'Jarny', 'beh-hrebenom-cergova', 'cergovsky-umirak'] as $slug) {
            $o = $this->post('pretek_vytvor', ['nazov' => 'Test', 'slug' => $slug, 'zdroj' => 'prazdny', 'trasa' => '']);
            self::assertSame(422, $o->status, $slug);
            self::assertStringContainsString('chyba-pola', $o->telo);
        }
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Test', 'slug' => 'test-beh', 'zdroj' => 'prazdny', 'trasa' => ''])->status);
        self::assertSame(422, $this->post('pretek_vytvor', ['nazov' => 'Test 2', 'slug' => 'test-beh', 'zdroj' => 'prazdny', 'trasa' => ''])->status, 'duplicitný slug');
        self::assertSame(422, $this->post('pretek_vytvor', ['nazov' => '<b>x</b>', 'slug' => 'iny', 'zdroj' => 'prazdny', 'trasa' => ''])->status);
        self::assertSame(422, $this->post('pretek_vytvor', ['nazov' => 'X', 'slug' => 'iny', 'zdroj' => 'prazdny', 'trasa' => '../trat'])->status);
        self::assertSame(422, $this->post('pretek_vytvor', ['nazov' => 'X', 'slug' => 'iny', 'zdroj' => '999999', 'trasa' => ''])->status);
        self::assertSame(403, $this->post('pretek_vytvor', ['nazov' => 'X', 'slug' => 'iny2', 'zdroj' => 'prazdny'], false)->status, 'bez CSRF');
        $this->prihlas('redaktor@example.sk');
        self::assertSame(403, $this->get('pretek_novy')->status);
        self::assertSame(403, $this->post('pretek_vytvor', ['nazov' => 'X', 'slug' => 'iny3', 'zdroj' => 'prazdny'])->status);
    }

    public function testZmazanieLenHlavnyAdminSPotvrdenimAOstaneVHistorii(): void
    {
        $this->prihlas();
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Zimný beh', 'slug' => 'zimny-beh', 'zdroj' => 'prazdny', 'trasa' => ''])->status);
        $r = $this->riadok('zimny-beh');
        $this->zverejnenie()->zverejni(fn () => (new Preteky($this->db, $this->hodiny()))->oznacZverejnene((int) $r['id'], 1));
        $web = $this->tmp . '/web/cergovrun.sk/zimny-beh';
        self::assertFileExists($web . '/index.html');
        self::assertSame(403, $this->post('pretek_zmazat', ['id' => (string) $r['id'], 'potvrdit' => '1'])->status, 'admin nesmie zmazať');

        $this->prihlas('hlavny@example.sk');
        self::assertStringContainsString('pretek_zmazat', $this->get('pretek', ['id' => (string) $r['id']])->telo);
        $this->post('pretek_zmazat', ['id' => (string) $r['id']]);
        self::assertNotFalse($this->riadokAleboFalse('zimny-beh'), 'bez potvrdenia sa nemaže');
        self::assertSame(303, $this->post('pretek_zmazat', ['id' => (string) $r['id'], 'potvrdit' => '1'])->status);
        self::assertFalse($this->riadokAleboFalse('zimny-beh'));
        self::assertDirectoryDoesNotExist($web, 'priečinok zmizne s novým zverejnením klubu');
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/novinky/index.html', 'zvyšok klubu ostane');
        $q = $this->db->prepare("SELECT akcia, pred FROM adm_historia WHERE entita = 'obsah' AND polozka_id = ? ORDER BY id");
        $q->execute([$r['id']]);
        $h = $q->fetchAll();
        self::assertSame(['vytvorenie', 'zverejnenie', 'zmazanie'], array_column($h, 'akcia'));
        self::assertStringContainsString('zimny-beh', (string) end($h)['pred'], 'stav pred zmazaním je v histórii');
    }

    public function testNahladKonceptuVPodpriecinkuKlubu(): void
    {
        $this->prihlas();
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Letný beh', 'slug' => 'letny-beh', 'zdroj' => 'prazdny', 'trasa' => 'umirak'])->status);
        $r = $this->riadok('letny-beh');
        $m = Pretek::doFormulara(json_decode((string) $r['data'], true), null);
        $o = $this->post('pretek_uloz', self::postZModelu($m, 'nahlad', (int) $r['id'], (int) $r['verzia']));
        self::assertSame(303, $o->status);
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', (string) ($o->hlavicky['Location'] ?? ''), $p), 'presmerovanie s id náhľadu');
        $subor = $this->tmp . '/nahlad/' . $p[1] . '/cergovrun.sk/letny-beh/index.html';
        self::assertFileExists($subor);
        self::assertStringContainsString('content="' . self::URL . 'index.php/nahlad/' . $p[1] . '/cergovrun.sk/letny-beh/"', (string) file_get_contents($subor));
        $e = $this->get('pretek', ['id' => (string) $r['id'], 'nahlad' => $p[1]])->telo;
        self::assertStringContainsString('index.php/nahlad/' . $p[1] . '/cergovrun.sk/letny-beh/', $e);
        self::assertSame('koncept', $this->riadok('letny-beh')['stav'], 'náhľad nič nezverejní');
    }

    public function testZmazanyPretekSaVratiZHistorie(): void
    {
        $this->prihlas('hlavny@example.sk');
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Jesenný beh', 'slug' => 'jesenny-beh', 'zdroj' => 'prazdny', 'trasa' => ''])->status);
        $r = $this->riadok('jesenny-beh');
        $this->zverejnenie()->zverejni(fn () => (new Preteky($this->db, $this->hodiny()))->oznacZverejnene((int) $r['id'], 1));
        self::assertSame(303, $this->post('pretek_zmazat', ['id' => (string) $r['id'], 'potvrdit' => '1'])->status);
        $web = $this->tmp . '/web/cergovrun.sk/jesenny-beh/index.html';
        self::assertFileDoesNotExist($web);
        $hid = (int) $this->db->query("SELECT MAX(id) FROM adm_historia WHERE akcia = 'zmazanie' AND polozka_id = " . (int) $r['id'])->fetchColumn();
        // to isté, čo tlačidlo Vrátiť v Histórii (HistoriaAkcie): zverejnený stav pred zmazaním sa vráti v transakcii zverejnenia
        $this->zverejnenie()->zverejni(fn () => (new Historia($this->db, $this->hodiny()))->vrat($hid, 0, 1));
        self::assertSame('zverejnene', $this->riadok('jesenny-beh')['stav']);
        self::assertFileExists($web);
    }

    public function testPretekySVlastnymWebomSaNeskryvajuANemazu(): void
    {
        $this->prihlas('hlavny@example.sk');
        $hreben = $this->riadok('hreben');
        $e = $this->get('pretek', ['id' => (string) $hreben['id']])->telo;
        self::assertStringNotContainsString('pretek_zmazat', $e);
        self::assertStringNotContainsString('pretek_stiahnut', $e);
        $this->post('pretek_stiahnut', ['id' => (string) $hreben['id']]);
        self::assertSame('zverejnene', $this->riadok('hreben')['stav']);
        $this->post('pretek_zmazat', ['id' => (string) $hreben['id'], 'potvrdit' => '1']);
        self::assertNotFalse($this->riadokAleboFalse('hreben'));
        self::assertStringStartsWith('!', (string) ($this->relaciaData['sprava'] ?? ''));
    }

    public function testMenuASekcieNovehoPreteku(): void
    {
        $n = new Nastavenia($this->db, $this->hodiny());
        $n->ulozMenu('jarny-beh-2027', [['stranka' => 'uvod', 'sk' => 'Domov', 'en' => '']], 1);
        self::assertSame('Domov', $n->menu('jarny-beh-2027')[0]['sk']);
        $conf = (new Generator($this->repo))->konfiguraciaWebu('jarny-beh-2027');
        self::assertSame('cergovrun.sk/jarny-beh-2027', $conf['priecinok']);
        self::assertSame('pretek/pretek.html', $conf['stranky'][0]['sablona']);
        self::assertArrayHasKey('en', $conf);
        self::assertNull((new Generator($this->repo))->konfiguraciaWebu('../klub'));
        self::assertSame('cergovrun.sk/jarny-beh-2027', $this->zverejnenie()->priecinokWebu('jarny-beh-2027'));
        self::assertSame('behhrebenomcergova.cergovrun.sk', $this->zverejnenie()->priecinokWebu('hreben'));
    }

    // ---------------------------------------------------------------- pomocné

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
        $preteky = new PretekyAkcie(new Preteky($this->db, $this->hodiny()), $this->zverejnenie(), $this->repo, $relacia, '/admin/',
            self::URL . 'index.php/nahlad/');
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

    /** @return array<string, mixed> */
    private function riadok(string $slug): array
    {
        $r = $this->riadokAleboFalse($slug);
        self::assertIsArray($r, "pretek {$slug}");
        return $r;
    }

    /** @return array<string, mixed>|false */
    private function riadokAleboFalse(string $slug): array|false
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'pretek' AND kluc = ?");
        $q->execute([$slug]);
        return $q->fetch();
    }

    /** Model formulára → polia POST (ako ich pošle prehliadač, aj s kartou). @return array<string, mixed> */
    private static function postZModelu(array $m, string $krok, int $id, int $verzia): array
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
        $post['karta'] = $m['karta'];
        return $post;
    }
}
