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
use Cergovrun\Generator\Subory;
use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Pretek;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Trať preteku z GPX v knižnici: pri uložení preteku sa z neho prepočíta vlastná trať (riadok typu trat s kľúčom = slug),
 * zverejní sa spolu s pretekom a Export dá rovnaký trate.json, aký dal Python nástroj (nastroje/gpx_na_trate.py).
 */
final class PretekTratZGpxTest extends DbTestCase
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
        $this->tmp = sys_get_temp_dir() . '/cergovrun-trat-gpx-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp . '/vstup');
        (new Pouzivatelia($this->db))->vytvor('admin@example.sk', 'Adm', 'admin', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->relaciaData = [];
    }

    protected function tearDown(): void
    {
        Subory::zmaz($this->tmp);
    }

    // ---------------------------------------------------------------- pomocné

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
        $preteky = new PretekyAkcie(new Preteky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', $nahlad, $media);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, $media, $preteky);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, list<array{meno:string, cesta:string, chyba:int}>> $subory
     */
    private function post(string $akcia, array $post = [], array $subory = []): Odpoved
    {
        $post['csrf'] = (string) ($this->relaciaData['csrf'] ?? '');
        return $this->app()->spracuj(new Poziadavka('POST', ['a' => $akcia], $post, '10.0.0.1', $subory));
    }

    private function prihlas(): void
    {
        $this->relaciaData = [];
        $this->app()->spracuj(new Poziadavka('GET', ['a' => 'prihlasenie'], [], '10.0.0.1'));
        self::assertSame(303, $this->post('prihlasenie', ['email' => 'admin@example.sk', 'heslo' => self::HESLO])->status);
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    /** Nahrá GPX cez knižnicu (čistič GpxCistic) a vráti jeho cestu na webe (`media/subory/…gpx`). */
    private function nahrajGpx(string $obsah, string $nazov): string
    {
        $cesta = $this->tmp . '/vstup/' . bin2hex(random_bytes(4));
        file_put_contents($cesta, $obsah);
        $this->post('subor_nahrat', ['nazov' => $nazov], ['subor' => [['meno' => $nazov . '.gpx', 'cesta' => $cesta, 'chyba' => UPLOAD_ERR_OK]]]);
        self::assertStringStartsWith('Súbor je nahratý.', $this->sprava(), $this->sprava());
        $kniznica = new Kniznica($this->db, $this->tmp . '/media', new Spracovanie(), $this->hodiny());
        foreach ($kniznica->zoznam('subor') as $m) {
            if ($m['popis'] === $nazov) {
                return Kniznica::webCesta($m);
            }
        }
        self::fail('súbor nie je v knižnici');
    }

    /** @return array<string, mixed> */
    private function pretek(string $slug): array
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'pretek' AND kluc = ?");
        $q->execute([$slug]);
        $r = $q->fetch();
        self::assertIsArray($r, $slug);
        return $r;
    }

    /** @return array<string, mixed>|null */
    private function trat(string $kluc): ?array
    {
        $q = $this->db->prepare("SELECT * FROM adm_obsah WHERE typ = 'trat' AND kluc = ?");
        $q->execute([$kluc]);
        $r = $q->fetch();
        return $r === false ? null : $r;
    }

    /**
     * Polia POST editora preteku s úpravami (ako ich pošle prehliadač).
     * @param array<string, string> $zmeny polia slovenskej časti (napr. gpx)
     * @return array<string, mixed>
     */
    private function formular(string $slug, string $krok, array $zmeny): array
    {
        $r = $this->pretek($slug);
        $pracovny = (new Preteky($this->db, $this->hodiny()))->najdi((int) $r['id']);
        $m = Pretek::doFormulara($pracovny['data'], $pracovny['data_en']);
        foreach ($zmeny as $k => $v) {
            $m['sk'][$k] = $v;
        }
        $post = ['id' => (string) $r['id'], 'verzia' => (string) $r['verzia'], 'krok' => $krok, 'gpx_subor' => ''];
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

    /** trate.json z Exportu zo stavu DB (zverejnené riadky). */
    private function exportTrate(): string
    {
        $dir = $this->tmp . '/export-' . bin2hex(random_bytes(3));
        (new Export($this->db))->spusti($dir);
        return (string) file_get_contents($dir . '/trate.json');
    }

    private function original(string $subor): string
    {
        return (string) file_get_contents($this->repo . '/' . $subor);
    }

    // ---------------------------------------------------------------- testy

    public function testUmirakZKniznicePrepocitaTratBajtovoRovnakoAkoPython(): void
    {
        $this->prihlas();
        $cesta = $this->nahrajGpx($this->original('gpx/umirak.gpx'), 'Trať Umirak');
        $pred = $this->trat('umirak');
        self::assertSame('zverejnene', $pred['stav']);

        $o = $this->post('pretek_uloz', $this->formular('umirak', 'zverejnit', ['gpx' => $cesta]));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Pretek je zverejnený na webe.', $this->sprava());
        self::assertSame($cesta, json_decode((string) $this->pretek('umirak')['data'], true)['gpx']);

        // rovnaký GPX ako pri Pythone: trať sa nezmenila (ani riadok, ani verzia), Export dá trate.json bajt po bajte
        $po = $this->trat('umirak');
        self::assertSame($pred['data'], $po['data']);
        self::assertNull($po['koncept']);
        self::assertSame($pred['verzia'], $po['verzia'], 'rovnaká trať sa nezapisuje');
        self::assertSame($this->original('data/trate.json'), $this->exportTrate());
        self::assertSame($this->original('data/trate.json'),
            (string) file_get_contents($this->tmp . '/web/cergovskyumirak.cergovrun.sk/data/trate.json'), 'aj zverejnený web');
    }

    public function testNovyPretekDostaneVlastnuTratZverejniSaSPretekom(): void
    {
        $this->prihlas();
        $python = rtrim($this->original('nastroje/fixtures/gpx/ukazka.trasa.json'), "\n");
        $cesta = $this->nahrajGpx($this->original('nastroje/fixtures/gpx/ukazka.gpx'), 'Ukážka');
        self::assertSame(303, $this->post('pretek_vytvor', ['nazov' => 'Ukážkový beh', 'slug' => 'ukazkovy-beh', 'zdroj' => 'prazdny', 'trasa' => 'umirak'])->status);
        self::assertNull($this->trat('ukazkovy-beh'));

        // uloženie s GPX z knižnice: vlastná trať preteku, ešte koncept, trasa preteku = slug
        $o = $this->post('pretek_uloz', $this->formular('ukazkovy-beh', 'ulozit', ['gpx' => $cesta]));
        self::assertSame(303, $o->status, $o->telo);
        $t = $this->trat('ukazkovy-beh');
        self::assertNotNull($t);
        self::assertSame('koncept', $t['stav']);
        self::assertSame('ukazkovy-beh', $t['web']);
        self::assertSame($python, $t['data'], 'trať z GPX je rovnaká ako výstup Pythonu');
        self::assertSame('ukazkovy-beh', json_decode((string) $this->pretek('ukazkovy-beh')['data'], true)['trasa']);
        $dalsie = new Preteky($this->db, $this->hodiny());
        self::assertNotContains('ukazkovy-beh', $dalsie->trasy(), 'cudzí pretek nedostane nezverejnenú trať');
        self::assertContains('ukazkovy-beh', $dalsie->trasy('ukazkovy-beh'));
        self::assertSame($this->original('data/trate.json'), $this->exportTrate(), 'koncept trate nie je v exporte');

        // opakované uloženie s tým istým GPX nič nemení
        $verzia = $t['verzia'];
        $this->post('pretek_uloz', $this->formular('ukazkovy-beh', 'ulozit', ['gpx' => $cesta]));
        self::assertSame($verzia, $this->trat('ukazkovy-beh')['verzia']);

        // náhľad už trať má (v exportovanom trate.json náhľadu)
        $o = $this->post('pretek_uloz', $this->formular('ukazkovy-beh', 'nahlad', ['gpx' => $cesta]));
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', (string) ($o->hlavicky['Location'] ?? ''), $p), (string) $o->telo);
        $nahlad = (string) file_get_contents($this->tmp . '/nahlad/' . $p[1] . '/cergovrun.sk/ukazkovy-beh/data/trate.json');
        self::assertStringContainsString(' "ukazkovy-beh": ' . $python, $nahlad);
        self::assertSame($this->original('data/trate.json'), $this->exportTrate(), 'náhľad nič nezverejnil');

        // zverejnenie preteku zverejní aj trať: Export = pôvodný trate.json + jeden riadok na konci
        $o = $this->post('pretek_uloz', $this->formular('ukazkovy-beh', 'zverejnit', ['gpx' => $cesta]));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('zverejnene', $this->trat('ukazkovy-beh')['stav']);
        $ocakavane = substr($this->original('data/trate.json'), 0, -3) . ",\n \"ukazkovy-beh\": " . $python . "\n}\n";
        self::assertSame($ocakavane, $this->exportTrate());
        self::assertSame($ocakavane, (string) file_get_contents($this->tmp . '/web/cergovrun.sk/ukazkovy-beh/data/trate.json'));
        self::assertContains('ukazkovy-beh', $dalsie->trasy());
    }

    public function testZverejnenaTratDostaneKonceptAZahodenieHoVrati(): void
    {
        $this->prihlas();
        $cesta = $this->nahrajGpx($this->original('nastroje/fixtures/gpx/ukazka.gpx'), 'Ukážka');
        $pred = $this->trat('umirak');
        $o = $this->post('pretek_uloz', $this->formular('umirak', 'ulozit', ['gpx' => $cesta]));
        self::assertSame(303, $o->status, $o->telo);
        $po = $this->trat('umirak');
        self::assertSame($pred['data'], $po['data'], 'zverejnená trať sa nezmenila');
        self::assertSame(rtrim($this->original('nastroje/fixtures/gpx/ukazka.trasa.json'), "\n"), $po['koncept']);
        self::assertSame($this->original('data/trate.json'), $this->exportTrate(), 'web ostáva, kým sa nezverejní');

        self::assertSame(303, $this->post('pretek_zahodit', ['id' => (string) $this->pretek('umirak')['id']])->status);
        self::assertNull($this->trat('umirak')['koncept']);
        self::assertSame($this->original('data/trate.json'), $this->exportTrate());
    }

    public function testChybnyGpxPretekNeulozi(): void
    {
        $this->prihlas();
        $bezEle = '<?xml version="1.0"?><gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg>'
            . '<trkpt lat="49.1" lon="21.1"/><trkpt lat="49.2" lon="21.2"/></trkseg></trk></gpx>';
        $cesta = $this->nahrajGpx($bezEle, 'Bez výšky');
        $pred = $this->pretek('umirak');
        $o = $this->post('pretek_uloz', $this->formular('umirak', 'ulozit', ['gpx' => $cesta, 'nazov' => 'Zmenený názov']));
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Z tohto GPX sa nedá vytvoriť trať na mape', $o->telo);
        self::assertStringContainsString('nemá výšku', $o->telo);
        self::assertStringContainsString('ma-chybu', $o->telo);
        $po = $this->pretek('umirak');
        self::assertSame($pred['verzia'], $po['verzia']);
        self::assertSame($pred['data'], $po['data']);
        self::assertNull($po['koncept']);
    }

    public function testAdresaHttpTrasuNemeniAnicNestahuje(): void
    {
        $this->prihlas();
        $pred = $this->trat('umirak');
        $o = $this->post('pretek_uloz', $this->formular('umirak', 'ulozit', ['gpx' => 'https://example.sk/trasa.gpx']));
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('https://example.sk/trasa.gpx', json_decode((string) $this->pretek('umirak')['koncept'], true)['gpx']);
        self::assertSame('umirak', json_decode((string) $this->pretek('umirak')['koncept'], true)['trasa']);
        self::assertSame($pred, $this->trat('umirak'));
        self::assertCount(2, array_filter([$this->trat('hreben'), $this->trat('umirak')]));
    }

    public function testGpxMimoKniznicePretekNeuloziATratSaNevytvori(): void
    {
        $this->prihlas();
        $o = $this->post('pretek_uloz', $this->formular('umirak', 'ulozit', ['gpx' => 'media/subory/cudzi.gpx']));
        self::assertSame(422, $o->status);
        self::assertNull($this->trat('cudzi'));
    }
}
