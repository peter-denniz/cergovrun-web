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
use Cergovrun\Admin\Tokeny;
use Cergovrun\Generator\Subory;
use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Pretek;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Zverejnenie;
use Cergovrun\Zalohy\Zalohy;
use DomainException;

/**
 * Krok 9: história zmien (zápis pri každej zmene v tej istej transakcii), Vrátiť (článok, galéria, pretek aj s EN,
 * zmazaný koncept), kontrola verzie, roly a CSRF nových akcií, stiahnutie zálohy len pre hlavného admina.
 */
final class HistoriaTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const HREBEN = 'behhrebenomcergova.cergovrun.sk';
    private const SLUG = 'hreben';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-historia-test-' . bin2hex(random_bytes(4));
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
        $kniznica = new Kniznica($this->db, $this->tmp . '/media', new Spracovanie(), $this->hodiny());
        $zverejnenie = new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad', [], $kniznica);
        $nahlad = self::URL . 'index.php/nahlad/';
        $media = new MediaAkcie($kniznica, new Galeria($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad);
        $novinky = new NovinkyAkcie(new Novinky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', self::URL, $media);
        $preteky = new PretekyAkcie(new Preteky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad, $media);
        $zalohy = new Zalohy($this->db, $this->tmp . '/zalohy', $this->tmp . '/media', $this->hodiny());
        $historia = new HistoriaAkcie(new Historia($this->db, $this->hodiny()), $zverejnenie, $relacia, '/admin/', $zalohy);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), $novinky, $media, $preteky, $historia);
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

    /** @return array<string, mixed> */
    private function riadok(int $id): array
    {
        $q = $this->db->prepare('SELECT * FROM adm_obsah WHERE id = ?');
        $q->execute([$id]);
        $r = $q->fetch();
        self::assertIsArray($r, "riadok {$id}");
        return $r;
    }

    /** @return list<array<string, mixed>> záznamy histórie položky od najstaršieho */
    private function historia(int $id): array
    {
        $q = $this->db->prepare('SELECT * FROM adm_historia WHERE polozka_id = ? ORDER BY id');
        $q->execute([$id]);
        return $q->fetchAll();
    }

    private function vrat(int $hid, int $verzia): Odpoved
    {
        return $this->post('historia_vrat', ['id' => (string) $hid, 'verzia' => (string) $verzia]);
    }

    private function webSubor(string $web, string $cesta): ?string
    {
        $subor = $this->tmp . '/web/' . $web . '/' . $cesta;
        return is_file($subor) ? (string) file_get_contents($subor) : null;
    }

    private function clanok(array $zmena = []): array
    {
        return $zmena + [
            'id' => '', 'verzia' => '0', 'krok' => 'ulozit',
            'nazov' => 'Prvá verzia článku', 'datum' => '2026-12-05', 'kategoria' => 'Klub',
            'perex' => 'Perex prvej verzie.', 'obrazok' => 'galeria/cesta-jesen.jpg',
            'obrazok_popis' => 'Lesná cesta', 'obsah' => "<p>Text <b>prvej</b> verzie.</p>",
        ];
    }

    private function idZPresmerovania(Odpoved $o): int
    {
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame(1, preg_match('/[?&]id=(\d+)/', $o->hlavicky['Location'], $m), $o->hlavicky['Location']);
        return (int) $m[1];
    }

    // ---------------------------------------------------------------- článok

    public function testKazdaZmenaClankuMaZaznamSoStavomPred(): void
    {
        $this->prihlas('redaktor@example.sk');
        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok()));
        $r = $this->riadok($id);
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'krok' => 'zverejnit']));
        $r = $this->riadok($id);
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'nazov' => 'Rozpracované']));
        $this->post('novinka_zahodit', ['id' => (string) $id]);
        $this->post('novinka_stiahnut', ['id' => (string) $id]);
        $this->post('novinka_zmazat', ['id' => (string) $id]);

        $h = $this->historia($id);
        self::assertSame(['vytvorenie', 'uprava', 'zverejnenie', 'uprava', 'zahodenie', 'stiahnutie', 'zmazanie'], array_column($h, 'akcia'));
        self::assertNull($h[0]['pred'], 'pri vytvorení položka predtým neexistovala');
        $redaktor = (int) $this->db->query("SELECT id FROM adm_pouzivatelia WHERE email = 'redaktor@example.sk'")->fetchColumn();
        foreach ($h as $z) {
            self::assertSame($redaktor, (int) $z['kto']);
            self::assertSame('novinka', $z['typ']);
        }
        self::assertSame('Prvá verzia článku', $h[1]['nazov']);
        // stav pred zverejnením = koncept, pred zahodením = zverejnený s konceptom „Rozpracované“
        $predZverejnenim = json_decode((string) $h[2]['pred'], true);
        self::assertSame('koncept', $predZverejnenim['stav']);
        $predZahodenim = json_decode((string) $h[4]['pred'], true);
        self::assertSame('zverejnene', $predZahodenim['stav']);
        self::assertStringContainsString('Rozpracované', (string) $predZahodenim['koncept']);
        // redaktor históriu nevidí
        self::assertSame(403, $this->get('historia')->status);
    }

    public function testVratenieClankuObnoviPredchadzajuciStavAJWeb(): void
    {
        $this->prihlas();
        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok(['krok' => 'zverejnit'])));
        $prva = $this->riadok($id);
        self::assertSame('zverejnene', $prva['stav']);
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $prva['verzia'], 'krok' => 'zverejnit',
            'nazov' => 'Druhá verzia článku', 'obsah' => '<p>Iný text; s bodkočiarkou</p>']));
        self::assertStringContainsString('Druhá verzia článku', (string) $this->webSubor('cergovrun.sk', 'data/novinky.json'));

        // posledná úprava (pred ňou bol zverejnený článok v prvej verzii)
        $h = $this->historia($id);
        self::assertSame(['vytvorenie', 'zverejnenie', 'uprava', 'zverejnenie'], array_column($h, 'akcia'));
        $uprava = $h[2];
        $teraz = $this->riadok($id);
        $o = $this->vrat((int) $uprava['id'], (int) $teraz['verzia']);
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringContainsString('web je znova zverejnený', $this->sprava());

        $po = $this->riadok($id);
        self::assertSame($prva['data'], $po['data'], 'data bajtovo ako v prvej verzii');
        self::assertNull($po['koncept']);
        self::assertSame('zverejnene', $po['stav']);
        self::assertSame((int) $teraz['verzia'] + 1, (int) $po['verzia']);
        $web = (string) $this->webSubor('cergovrun.sk', 'data/novinky.json');
        self::assertStringContainsString('Prvá verzia článku', $web);
        self::assertStringNotContainsString('Druhá verzia článku', $web);

        // vrátenie je tiež zmena v histórii a dá sa vrátiť späť
        $vratenie = $this->historia($id)[count($this->historia($id)) - 1];
        self::assertSame('vratenie', $vratenie['akcia']);
        self::assertSame((int) $uprava['id'], (int) $vratenie['vratene_z']);
        self::assertSame(303, $this->vrat((int) $vratenie['id'], (int) $po['verzia'])->status);
        self::assertSame($teraz['data'], $this->riadok($id)['data']);
        self::assertStringContainsString('Druhá verzia článku', (string) $this->webSubor('cergovrun.sk', 'data/novinky.json'));

        // obrazovka histórie (filter podľa položky) a detail
        $zoznam = $this->get('historia', ['polozka' => (string) $id]);
        self::assertSame(200, $zoznam->status);
        self::assertStringContainsString('vrátenie', $zoznam->telo);
        self::assertStringContainsString('name="verzia" value="' . $this->riadok($id)['verzia'] . '"', $zoznam->telo);
        self::assertSame(200, $this->get('historia_detail', ['id' => (string) $uprava['id']])->status);
        self::assertSame(404, $this->get('historia_detail', ['id' => '999999'])->status);
        $inyTyp = $this->get('historia', ['typ' => 'pretek']);
        self::assertStringNotContainsString('Prvá verzia článku', $inyTyp->telo);
    }

    public function testVratenieKonceptuNezverejniWebAZmazanyKonceptSaVrati(): void
    {
        $this->prihlas();
        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok()));
        $r = $this->riadok($id);
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'nazov' => 'Koncept 2']));
        $pred = $this->riadok($id);
        $this->post('novinka_zmazat', ['id' => (string) $id]);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM adm_obsah WHERE id = {$id}")->fetchColumn());

        $zmazanie = $this->historia($id)[count($this->historia($id)) - 1];
        self::assertSame('zmazanie', $zmazanie['akcia']);
        self::assertSame(409, $this->vrat((int) $zmazanie['id'], 5)->status, 'neexistujúca položka má verziu 0');
        $o = $this->vrat((int) $zmazanie['id'], 0);
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringContainsString('na webe sa nič nemení', $this->sprava());
        $po = $this->riadok($id);
        self::assertSame($pred['data'], $po['data']);
        self::assertSame('koncept', $po['stav']);
        self::assertGreaterThan((int) $pred['verzia'], (int) $po['verzia']);
        self::assertNull($this->webSubor('cergovrun.sk', 'data/novinky.json'), 'koncept nezverejňuje web');

        // záznam vytvorenia sa vrátiť nedá
        self::assertSame(409, $this->vrat((int) $this->historia($id)[0]['id'], (int) $po['verzia'])->status);
    }

    public function testStaraVerziaChybaUlozeniaAZverejneniaNezapisuHistoriu(): void
    {
        $this->prihlas();
        $id = $this->idZPresmerovania($this->post('novinka_uloz', $this->clanok()));
        $r = $this->riadok($id);
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia'], 'nazov' => 'Druhá']));
        $pocet = count($this->historia($id));

        // uloženie so starou verziou: 409 a žiadny záznam
        self::assertSame(409, $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $r['verzia']]))->status);
        self::assertCount($pocet, $this->historia($id));

        // vrátenie so starou verziou: 409, stav ani história sa nezmenia
        $teraz = $this->riadok($id);
        self::assertSame(409, $this->vrat((int) $this->historia($id)[1]['id'], (int) $teraz['verzia'] - 1)->status);
        self::assertSame($teraz['data'], $this->riadok($id)['data']);
        self::assertCount($pocet, $this->historia($id));

        // zlyhané zverejnenie (chýba obsah klubu): článok ostane koncept, záznam zverejnenia nevznikne
        $this->db->exec("DELETE FROM adm_obsah WHERE typ = 'klub'");
        $this->post('novinka_uloz', $this->clanok(['id' => (string) $id, 'verzia' => (string) $teraz['verzia'], 'nazov' => 'Druhá', 'krok' => 'zverejnit']));
        self::assertSame('koncept', $this->riadok($id)['stav']);
        self::assertNotContains('zverejnenie', array_column($this->historia($id), 'akcia'));
    }

    public function testVratenieOdmietneObsahSoZmazanouFotkou(): void
    {
        $novinky = new Novinky($this->db, $this->hodiny());
        $data = ['slug' => 'test-fotka', 'datum' => '2026-12-01', 'nazov' => 'S fotkou', 'perex' => '', 'kategoria' => 'Klub',
            'obrazok' => 'media/0123456789abcdef-960.jpg', 'obrazok_popis' => 'x', 'obsah' => '<p>a</p>'];
        $id = $novinky->vytvor($data, 1);
        $novinky->uloz($id, ['obrazok' => 'galeria/cesta-jesen.jpg'] + $data, 1, 1);
        $historia = new Historia($this->db, $this->hodiny());
        $uprava = $this->historia($id)[1];
        try {
            $historia->vrat((int) $uprava['id'], (int) $this->riadok($id)['verzia'], 1);
            self::fail('vrátenie s fotkou, ktorá nie je v knižnici, malo zlyhať');
        } catch (DomainException $e) {
            self::assertStringContainsString('0123456789abcdef-960.jpg', $e->getMessage());
        }
        self::assertStringContainsString('galeria/cesta-jesen.jpg', (string) $this->riadok($id)['data']);
    }

    public function testStareZaznamySaVycistia(): void
    {
        $novinky = new Novinky($this->db, $this->hodiny());
        $id = $novinky->vytvor(['slug' => 'stary', 'datum' => '2025-01-01', 'nazov' => 'Starý', 'perex' => '', 'kategoria' => '',
            'obrazok' => '', 'obrazok_popis' => '', 'obsah' => ''], 1);
        $this->posun(400 * 86400);
        $novinky->zmaz($id, 1);
        self::assertSame(1, (new Historia($this->db, $this->hodiny()))->vycisti(365));
        self::assertSame(['zmazanie'], array_column($this->historia($id), 'akcia'));
    }

    // ---------------------------------------------------------------- galéria

    public function testVratenieGalerieObnoviPredchadzajuciStavAJWeb(): void
    {
        $this->prihlas();
        $album = (new Galeria($this->db, $this->hodiny()))->najdi();
        $povodny = $this->riadok($album['id']);
        $fotky = $album['data']['fotky'];
        $fotky[0]['popis'] = 'Zmenený popis prvej fotky';
        unset($fotky[1]);
        $o = $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => 'zverejnit', 'fotky' => array_values($fotky)]);
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringContainsString('Zmenený popis prvej fotky', (string) $this->webSubor('cergovrun.sk', 'data/galeria.json'));

        $uprava = $this->historia($album['id'])[0];
        self::assertSame('uprava', $uprava['akcia']);
        self::assertSame('album', $uprava['typ']);
        $o = $this->vrat((int) $uprava['id'], (int) $this->riadok($album['id'])['verzia']);
        self::assertSame(303, $o->status, $o->telo);
        $po = $this->riadok($album['id']);
        self::assertSame($povodny['data'], $po['data']);
        self::assertNull($po['koncept']);
        self::assertSame(file_get_contents($this->repo . '/data/galeria.json'), $this->webSubor('cergovrun.sk', 'data/galeria.json'),
            'web má zase pôvodnú galériu (bajtovo ako data/galeria.json)');
    }

    // ---------------------------------------------------------------- pretek (aj EN)

    public function testVrateniePretekuObnoviSkAjEnAWeb(): void
    {
        $this->prihlas();
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'pretek' AND kluc = ?");
        $q->execute([self::SLUG]);
        $povodny = $q->fetch();
        $id = (int) $povodny['id'];
        $pracovny = (new Preteky($this->db, $this->hodiny()))->najdi($id);
        $m = Pretek::doFormulara($pracovny['data'], $pracovny['data_en']);
        $m['sk']['popis'] = 'Nový popis preteku';
        $m['en']['popis'] = 'New race description';
        $post = ['id' => (string) $id, 'verzia' => (string) $povodny['verzia'], 'krok' => 'zverejnit'];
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
        $o = $this->post('pretek_uloz', $post);
        self::assertSame(303, $o->status, $o->telo);
        self::assertStringContainsString('New race description', (string) $this->webSubor(self::HREBEN, 'en/index.html'));
        self::assertNotNull($this->riadok($id)['data_en']);

        $uprava = $this->historia($id)[0];
        self::assertSame(['uprava', 'zverejnenie'], array_column($this->historia($id), 'akcia'));
        $o = $this->vrat((int) $uprava['id'], (int) $this->riadok($id)['verzia']);
        self::assertSame(303, $o->status, $o->telo);
        $po = $this->riadok($id);
        self::assertSame($povodny['data'], $po['data']);
        self::assertSame($povodny['data_en'], $po['data_en'], 'EN verzia sa vráti tiež (pôvodne žiadna)');
        self::assertNull($po['koncept']);
        self::assertNull($po['koncept_en']);
        self::assertSame(file_get_contents($this->repo . '/data/preteky.json'), $this->webSubor(self::HREBEN, 'data/preteky.json'));
        self::assertNull($this->webSubor(self::HREBEN, 'en/index.html'), 'bez EN textov sa /en/ znova negeneruje');
    }

    // ---------------------------------------------------------------- roly, CSRF, metódy

    public function testRolyCsrfAMetodyNovychAkcii(): void
    {
        foreach (['historia', 'historia_detail', 'zalohy', 'zaloha_stiahnut'] as $a) {
            $o = $this->get($a);
            self::assertSame(303, $o->status, "bez prihlásenia {$a}");
            self::assertStringContainsString('prihlasenie', $o->hlavicky['Location']);
        }
        $this->prihlas('redaktor@example.sk');
        foreach (['historia', 'historia_detail', 'zalohy', 'zaloha_stiahnut'] as $a) {
            self::assertSame(403, $this->get($a)->status, "redaktor GET {$a}");
        }
        foreach (['historia_vrat', 'zaloha_vytvor'] as $a) {
            self::assertSame(403, $this->post($a, ['id' => '1', 'verzia' => '1'])->status, "redaktor POST {$a}");
            self::assertSame(405, $this->get($a)->status, "GET na POST akcii {$a}");
        }
        self::assertStringNotContainsString('?a=historia', $this->get('prehlad')->telo, 'redaktor nemá Históriu v menu');

        $this->prihlas();
        self::assertStringContainsString('?a=historia', $this->get('prehlad')->telo);
        self::assertSame(403, $this->post('historia_vrat', ['id' => '1', 'verzia' => '1'], false)->status, 'bez CSRF');
        self::assertSame(403, $this->post('zaloha_vytvor', [], false)->status, 'bez CSRF');
        self::assertSame([], (new Zalohy($this->db, $this->tmp . '/zalohy', null, $this->hodiny()))->zoznam());

        // admin zálohu vytvorí a vidí, stiahnuť ju nesmie
        self::assertSame(303, $this->post('zaloha_vytvor')->status);
        self::assertStringContainsString('Záloha je hotová', $this->sprava());
        $zalohy = (new Zalohy($this->db, $this->tmp . '/zalohy', null, $this->hodiny()))->zoznam();
        self::assertCount(1, $zalohy);
        $zoznam = $this->get('zalohy');
        self::assertSame(200, $zoznam->status);
        self::assertStringNotContainsString('zaloha_stiahnut', $zoznam->telo);
        self::assertSame(403, $this->get('zaloha_stiahnut', ['f' => $zalohy[0]['meno']])->status);

        // hlavný admin stiahne (súbor, nie telo v pamäti); cudzie mená = 404
        $this->prihlas('hlavny@example.sk');
        self::assertStringContainsString('zaloha_stiahnut', $this->get('zalohy')->telo);
        $o = $this->get('zaloha_stiahnut', ['f' => $zalohy[0]['meno']]);
        self::assertSame(200, $o->status);
        self::assertNotNull($o->subor);
        self::assertSame(realpath($this->tmp . '/zalohy/' . $zalohy[0]['meno']), $o->subor);
        self::assertSame('application/x-tar', $o->hlavicky['Content-Type']);
        self::assertStringContainsString('attachment', $o->hlavicky['Content-Disposition']);
        foreach (['../zaloha-20261128-100000.tar', 'zaloha-20261128-100000.tar/../x', '..\\config.php', 'info.json', 'zaloha-20260101-000000.tar'] as $zle) {
            self::assertSame(404, $this->get('zaloha_stiahnut', ['f' => $zle])->status, $zle);
        }
    }
}
