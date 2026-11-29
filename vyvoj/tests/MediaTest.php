<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Admin\Aplikacia;
use Cergovrun\Admin\Blokovanie;
use Cergovrun\Admin\Hesla;
use Cergovrun\Admin\MediaAkcie;
use Cergovrun\Admin\NovinkyAkcie;
use Cergovrun\Admin\Odpoved;
use Cergovrun\Admin\Posta;
use Cergovrun\Admin\Pouzivatelia;
use Cergovrun\Admin\Poziadavka;
use Cergovrun\Admin\Prihlasenie;
use Cergovrun\Admin\Relacia;
use Cergovrun\Admin\Tokeny;
use Cergovrun\Admin\Web;
use Cergovrun\Generator\Subory;
use Cergovrun\Media\GpxCistic;
use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Limity;
use Cergovrun\Media\Spracovanie;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Novinky;
use Cergovrun\Obsah\Zverejnenie;

/**
 * Krok 6: nahratie fotiek (varianty, EXIF preč, otočenie), odmietnutie zlého typu/veľkosti/rozmerov, súbory PDF/GPX,
 * galéria, výber fotky v článku a zverejnenie do vygenerovaného webu, roly a CSRF. Testovacie obrázky vytvára GD.
 */
final class MediaTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';

    private string $repo;
    private string $tmp;
    /** @var array<string, mixed> */
    private array $relaciaData = [];
    private Spracovanie $spracovanie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-media-test-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp . '/vstup');
        (new Pouzivatelia($this->db))->vytvor('redaktor@example.sk', 'Red', 'redaktor', Hesla::hash(self::HESLO));
        (new Import($this->db))->spusti($this->repo . '/data');
        $this->relaciaData = [];
        $this->spracovanie = new Spracovanie();
    }

    protected function tearDown(): void
    {
        Subory::zmaz($this->tmp);
    }

    private function kniznica(): Kniznica
    {
        return new Kniznica($this->db, $this->tmp . '/media', $this->spracovanie, $this->hodiny());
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
        $kniznica = $this->kniznica();
        $zverejnenie = new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad', [], $kniznica);
        $media = new MediaAkcie($kniznica, new Galeria($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/',
            self::URL . 'index.php/nahlad/');
        $novinky = new NovinkyAkcie(new Novinky($this->db, $this->hodiny()), $zverejnenie, $this->repo, $relacia, '/admin/', self::URL, $media);
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), $novinky, $media);
    }

    /** @param array<string, string> $get */
    private function get(string $akcia, array $get = []): Odpoved
    {
        return $this->app()->spracuj(new Poziadavka('GET', ['a' => $akcia] + $get, [], '10.0.0.1'));
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, list<array{meno:string, cesta:string, chyba:int}>> $subory
     */
    private function post(string $akcia, array $post = [], array $subory = [], bool $sCsrf = true): Odpoved
    {
        if ($sCsrf) {
            $post['csrf'] = (string) ($this->relaciaData['csrf'] ?? '');
        }
        return $this->app()->spracuj(new Poziadavka('POST', ['a' => $akcia], $post, '10.0.0.1', $subory));
    }

    private function prihlas(): void
    {
        $this->relaciaData = [];
        $this->get('prihlasenie');
        self::assertSame(303, $this->post('prihlasenie', ['email' => 'redaktor@example.sk', 'heslo' => self::HESLO])->status);
    }

    private function sprava(): string
    {
        return (string) ($this->relaciaData['sprava'] ?? '');
    }

    /** @return array{meno:string, cesta:string, chyba:int} */
    private function nahraty(string $obsah, string $meno): array
    {
        $cesta = $this->tmp . '/vstup/' . bin2hex(random_bytes(4));
        file_put_contents($cesta, $obsah);
        return ['meno' => $meno, 'cesta' => $cesta, 'chyba' => UPLOAD_ERR_OK];
    }

    /** JPEG w×h: ľavý horný štvrtok červený, zvyšok modrý; voliteľne s EXIF (Orientation + GPS). */
    private static function jpeg(int $w, int $h, ?int $orientacia = null): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 255));
        imagefilledrectangle($im, 0, 0, intdiv($w, 2) - 1, intdiv($h, 2) - 1, imagecolorallocate($im, 255, 0, 0));
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();
        return $orientacia === null ? $jpeg : substr($jpeg, 0, 2) . self::exifApp1($orientacia) . substr($jpeg, 2);
    }

    /** Ručne zostavený segment APP1 Exif (TIFF little-endian): IFD0 Orientation + ukazovateľ na GPS IFD s GPSLatitudeRef = N. */
    private static function exifApp1(int $orientacia): string
    {
        $tiff = "II\x2A\x00" . pack('V', 8);
        $tiff .= pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, $orientacia, 0)   // Orientation, SHORT
            . pack('vvVV', 0x8825, 4, 1, 38)                // GPSInfo IFD na offsete 38
            . pack('V', 0);
        $tiff .= pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "N\x00\x00\x00" . pack('V', 0); // GPSLatitudeRef ASCII "N"
        $data = "Exif\x00\x00" . $tiff;
        return "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;
    }

    private static function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 10, 200, 10, 60));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    /** PNG len s hlavičkou IHDR (rozmery bez dát) – dekompresná bomba sa musí odmietnuť bez dekódovania. */
    private static function pngHlavicka(int $w, int $h): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
    }

    /** @return array<string, mixed> */
    private function poslednaFotka(): array
    {
        $z = $this->kniznica()->zoznam('fotka');
        self::assertNotSame([], $z);
        return $z[0];
    }

    public function testNahrataFotkaMaVariantyVRozmerochPodlaZadaniaAZiadnyNemaExif(): void
    {
        $this->prihlas();
        $jpeg = self::jpeg(2400, 1200, 6);
        $vstup = $this->nahraty($jpeg, 'IMG_2026.jpg');
        $exif = exif_read_data($vstup['cesta']);
        self::assertSame(6, $exif['Orientation']);
        self::assertSame('N', $exif['GPSLatitudeRef']);

        $o = $this->post('fotky_nahrat', ['popis' => 'Bežci na hrebeni'], ['fotky' => [$vstup]]);
        self::assertSame(303, $o->status);
        self::assertStringStartsWith('Nahraté fotky: 1.', $this->sprava());

        $m = $this->poslednaFotka();
        self::assertSame('IMG_2026.jpg', $m['povodne_meno']);
        self::assertSame('Bežci na hrebeni', $m['popis']);
        self::assertSame([1200, 2400], [$m['sirka'], $m['vyska']], 'otočené podľa EXIF Orientation 6');
        self::assertSame([[480, 960], [960, 1920], [1200, 2400]], array_map(static fn (array $v): array => [$v[0], $v[1]], $m['varianty']));
        foreach ($m['varianty'] as [$w, $h, $subor]) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}-\d+\.jpg$/D', $subor, 'meno vytvoril server');
            $cesta = $this->tmp . '/media/fotky/' . $subor;
            $info = getimagesize($cesta);
            self::assertSame([$w, $h, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
            $bajty = (string) file_get_contents($cesta);
            self::assertStringNotContainsString("Exif\x00\x00", $bajty, $subor);
            self::assertStringNotContainsString("\xFF\xE1", substr($bajty, 0, 64), 'žiadny segment APP1 na začiatku');
            $e = @exif_read_data($cesta);
            self::assertFalse(is_array($e) && (isset($e['Orientation']) || isset($e['GPSLatitudeRef'])), $subor);
            // ľavý horný červený štvrtok je po otočení o 90° v smere hodín vpravo hore
            $im = imagecreatefromjpeg($cesta);
            $vpravoHore = imagecolorsforindex($im, imagecolorat($im, $w - 5, 5));
            $vlavoHore = imagecolorsforindex($im, imagecolorat($im, 5, 5));
            self::assertGreaterThan(200, $vpravoHore['red']);
            self::assertGreaterThan(200, $vlavoHore['blue']);
        }
        self::assertSame([], array_values(array_diff(scandir($this->tmp . '/media/fotky'), ['.', '..'],
            array_column($m['varianty'], 2))), 'originál ani dočasné súbory sa neukladajú');
    }

    public function testMalaPngBezZvacseniaAViacFotiekNaraz(): void
    {
        $this->prihlas();
        $o = $this->post('fotky_nahrat', ['popis' => ''], ['fotky' => [
            $this->nahraty(self::png(300, 200), 'a.png'),
            $this->nahraty(self::jpeg(1000, 500), 'b.jpg'),
        ]]);
        self::assertSame(303, $o->status);
        self::assertStringStartsWith('Nahraté fotky: 2.', $this->sprava());
        $z = $this->kniznica()->zoznam('fotka');
        $podlaMena = array_column($z, null, 'povodne_meno');
        self::assertSame([[300, 200]], array_map(static fn (array $v): array => [$v[0], $v[1]], $podlaMena['a.png']['varianty']));
        self::assertSame('image/png', $podlaMena['a.png']['typ']);
        $png = imagecreatefrompng($this->tmp . '/media/fotky/' . $podlaMena['a.png']['varianty'][0][2]);
        self::assertGreaterThan(0, imagecolorsforindex($png, imagecolorat($png, 1, 1))['alpha'], 'priehľadnosť ostane');
        self::assertSame([[480, 240], [960, 480], [1000, 500]], array_map(static fn (array $v): array => [$v[0], $v[1]], $podlaMena['b.jpg']['varianty']));
    }

    public function testOdmietnutieZlehoTypuVelkostiARozmerov(): void
    {
        $this->prihlas();
        $gif = imagecreatetruecolor(10, 10);
        ob_start();
        imagegif($gif);
        $gifBajty = (string) ob_get_clean();
        $o = $this->post('fotky_nahrat', [], ['fotky' => [
            $this->nahraty("<?php echo 'x';", 'skript.jpg'),            // prípona klame, obsah nie je fotka
            $this->nahraty($gifBajty, 'animacia.gif'),                  // GIF nie je povolený
            $this->nahraty(self::pngHlavicka(60000, 60000), 'bomba.png'), // obrovské rozmery z hlavičky
            $this->nahraty(substr(self::jpeg(800, 600), 0, 300), 'kus.jpg'), // poškodený JPEG
            ['meno' => 'velka.jpg', 'cesta' => '', 'chyba' => UPLOAD_ERR_INI_SIZE],
        ]]);
        self::assertSame(303, $o->status);
        $s = $this->sprava();
        self::assertStringStartsWith('!', $s);
        self::assertStringContainsString('skript.jpg: Súbor nie je fotka', $s);
        self::assertStringContainsString('animacia.gif: Súbor nie je fotka', $s);
        self::assertStringContainsString('bomba.png: Fotka má príliš veľké rozmery', $s);
        self::assertStringContainsString('kus.jpg:', $s);
        self::assertMatchesRegularExpression('/velka\.jpg: Súbor je väčší, než server prijme \(najviac \d+(,\d)? [KM]B na súbor\)/u', $s);
        self::assertSame([], $this->kniznica()->zoznam('fotka'));
        self::assertFalse(is_dir($this->tmp . '/media/fotky') && count(scandir($this->tmp . '/media/fotky')) > 2);

        // limit bajtov a pixelov podľa nastavenia
        $this->spracovanie = new Spracovanie(maxBajtovFotky: 1000, maxPixelov: 1_000_000);
        $this->post('fotky_nahrat', [], ['fotky' => [$this->nahraty(self::jpeg(800, 600), 'velka.jpg'), $this->nahraty(self::png(1200, 1000), 'm.png')]]);
        self::assertStringContainsString('velka.jpg: Fotka je príliš veľká (najviac 1 KB)', $this->sprava());
        $this->spracovanie = new Spracovanie(maxPixelov: 1_000_000);
        $this->post('fotky_nahrat', [], ['fotky' => [$this->nahraty(self::png(1200, 1000), 'm.png')]]);
        self::assertStringContainsString('m.png: Fotka má príliš veľké rozmery', $this->sprava());
        self::assertSame([], $this->kniznica()->zoznam('fotka'));

        // popis s HTML sa odmietne
        $this->spracovanie = new Spracovanie();
        $this->post('fotky_nahrat', ['popis' => '<img src=x onerror=alert(1)>'], ['fotky' => [$this->nahraty(self::jpeg(100, 100), 'a.jpg')]]);
        self::assertStringContainsString('nesmie obsahovať', $this->sprava());
        self::assertSame([], $this->kniznica()->zoznam('fotka'));
    }

    /** JPEG s EXIF: IFD0 → ukazovateľ na Exif IFD → DateTimeOriginal (0x9003) = $datum ("RRRR:MM:DD HH:MM:SS"). */
    private static function jpegSDatumom(int $w, int $h, string $datum): string
    {
        $jpeg = self::jpeg($w, $h);
        $tiff = "II\x2A\x00" . pack('V', 8)
            . pack('v', 1) . pack('vvVV', 0x8769, 4, 1, 26) . pack('V', 0)   // IFD0: ExifIFD na offsete 26
            . pack('v', 1) . pack('vvVV', 0x9003, 2, 20, 44) . pack('V', 0)  // ExifIFD: DateTimeOriginal na offsete 44
            . $datum . "\x00";
        $data = "Exif\x00\x00" . $tiff;
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($data) + 2) . $data . substr($jpeg, 2);
    }

    public function testDatumFotenia(): void
    {
        $this->prihlas();
        // 1. dátum od prehliadača (zmenšená fotka EXIF nemá) sa uloží; datumy[i] patrí i-temu súboru
        $this->post('fotky_nahrat', ['datumy' => ['2025-08-15 14:03:22', '2024-01-02T03:04:05', '']], ['fotky' => [
            $this->nahraty(self::jpeg(300, 200), 'a.jpg'), $this->nahraty(self::jpeg(300, 200), 'b.jpg'), $this->nahraty(self::jpeg(300, 200), 'c.jpg'),
        ]]);
        $d = [];
        foreach ($this->kniznica()->zoznam('fotka') as $m) {
            $d[$m['povodne_meno']] = $m['datum_fotenia'];
        }
        ksort($d);
        self::assertSame(['a.jpg' => '2025-08-15 14:03:22', 'b.jpg' => '2024-01-02 03:04:05', 'c.jpg' => null], $d);

        // 2. neplatný dátum od klienta sa zahodí (fotka sa aj tak nahrá), nikdy nespadne
        $this->post('fotky_nahrat', ['datumy' => ['2026-13-45 99:99:99']], ['fotky' => [$this->nahraty(self::jpeg(300, 200), 'zly.jpg')]]);
        self::assertStringStartsWith('Nahraté fotky: 1.', $this->sprava());
        self::assertNull($this->poslednaFotka()['datum_fotenia']);
        $this->post('fotky_nahrat', ['datumy' => ['x']], ['fotky' => [$this->nahraty(self::jpeg(300, 200), 'zly2.jpg')]]);
        self::assertNull($this->poslednaFotka()['datum_fotenia']);
        $this->post('fotky_nahrat', ['datumy' => 'nie-pole'], ['fotky' => [$this->nahraty(self::jpeg(300, 200), 'zly3.jpg')]]);
        self::assertStringStartsWith('Nahraté fotky: 1.', $this->sprava());

        // 3. bez dátumu od klienta server prečíta EXIF DateTimeOriginal z originálu (nezmenšená fotka); klient má prednosť
        $exif = self::jpegSDatumom(400, 300, '2023:07:09 06:30:00');
        $this->post('fotky_nahrat', [], ['fotky' => [$this->nahraty($exif, 'exif.jpg')]]);
        self::assertSame('2023-07-09 06:30:00', $this->poslednaFotka()['datum_fotenia']);
        $this->post('fotky_nahrat', ['datumy' => ['2020-02-02 02:02:02']], ['fotky' => [$this->nahraty($exif, 'exif2.jpg')]]);
        self::assertSame('2020-02-02 02:02:02', $this->poslednaFotka()['datum_fotenia']);
        // výsledné varianty nemajú ani tento EXIF
        foreach ($this->poslednaFotka()['varianty'] as [, , $subor]) {
            self::assertStringNotContainsString('2023:07:09', (string) file_get_contents($this->tmp . '/media/fotky/' . $subor));
        }
    }

    /** Uloží galériu: $fotky = riadky albumu (kľúč = pôvodná pozícia), ku ktorým sa doplní poradie = pozícia + 1. */
    private function ulozGaleriu(array $fotky, array $extra = [], string $krok = 'ulozit'): Odpoved
    {
        $album = (new Galeria($this->db, $this->hodiny()))->najdi();
        $riadky = [];
        foreach ($fotky as $i => $f) {
            $riadky[$i] = $f + ['poradie' => (string) ($i + 1)];
        }
        return $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => $krok, 'fotky' => $riadky] + $extra);
    }

    /** @return array<string, mixed> */
    private function album(): array
    {
        $a = (new Galeria($this->db, $this->hodiny()))->najdi();
        self::assertNotNull($a);
        return $a;
    }

    /** Nahrá fotky s danými dátumami fotenia ('' = neznámy) a vráti ich cesty v galérii podľa mena súboru. @return array<string, string> */
    private function nahrajSDatumami(array $datumy): array
    {
        $subory = [];
        foreach (array_keys($datumy) as $meno) {
            $subory[] = $this->nahraty(self::jpeg(300, 200), $meno);
        }
        $this->post('fotky_nahrat', ['datumy' => array_values($datumy), 'popis' => 'Skúšobná fotka'], ['fotky' => $subory]);
        $cesty = [];
        foreach ($this->kniznica()->zoznam('fotka') as $m) {
            $cesty[$m['povodne_meno']] = Kniznica::webCesta($m);
        }
        return $cesty;
    }

    public function testDatumFotkyVGaleriiNahradaRucnyDatumAValidacia(): void
    {
        $this->prihlas();
        $c = $this->nahrajSDatumami(['a.jpg' => '2025-08-15 14:03:22', 'b.jpg' => '']);
        $album = $this->album();
        // fotky z repa nemajú dátum, v JSON nemajú ani polia datum (správanie ako doteraz)
        foreach ($album['data']['fotky'] as $f) {
            self::assertArrayNotHasKey('datum', $f);
        }
        $nahrate = null;
        foreach ($this->kniznica()->zoznam('fotka') as $m) {
            $nahrate = $m['nahrate'];
        }
        self::assertSame(303, $this->ulozGaleriu($album['data']['fotky'], ['pridat' => $c['a.jpg']])->status);
        self::assertSame(303, $this->ulozGaleriu($this->album()['data']['fotky'], ['pridat' => $c['b.jpg']])->status);
        $fotky = $this->album()['data']['fotky'];
        self::assertCount(7, $fotky);
        self::assertArrayNotHasKey('datum', $fotky[0]);
        self::assertSame(['2025-08-15 14:03:22', 'fotenie'], [$fotky[5]['datum'], $fotky[5]['datum_zdroj']]);
        self::assertSame([$nahrate, 'nahratie'], [$fotky[6]['datum'], $fotky[6]['datum_zdroj']]);

        // dátum albumu nahradí chýbajúci dátum fotenia (aj fotkám z repa), ale nie dátum z fotoaparátu
        self::assertSame(303, $this->ulozGaleriu($fotky, ['datum_albumu' => '1. 5. 2024'])->status);
        $album = $this->album();
        self::assertSame('2024-05-01', $album['data']['datum']);
        $fotky = $album['data']['fotky'];
        self::assertSame(['2024-05-01', 'album'], [$fotky[0]['datum'], $fotky[0]['datum_zdroj']]);
        self::assertSame(['2024-05-01', 'album'], [$fotky[6]['datum'], $fotky[6]['datum_zdroj']]);
        self::assertSame('fotenie', $fotky[5]['datum_zdroj']);
        // pole datum_albumu chýba = dátum albumu ostane; prázdne = zmaže sa
        self::assertSame(303, $this->ulozGaleriu($fotky)->status);
        self::assertSame('2024-05-01', $this->album()['data']['datum']);

        // ručný dátum má prednosť, formulár ho ukáže znova a prázdne pole ho vráti na automatický
        $fotky[5]['datum_rucne'] = '24. 10. 2023';
        self::assertSame(303, $this->ulozGaleriu($fotky)->status);
        $fotky = $this->album()['data']['fotky'];
        self::assertSame(['2023-10-24', 'rucne'], [$fotky[5]['datum'], $fotky[5]['datum_zdroj']]);
        $telo = $this->get('galeria')->telo;
        self::assertStringContainsString('name="fotky[5][datum_rucne]" value="2023-10-24"', $telo);
        self::assertStringContainsString('Dátum: 24. 10. 2023', $telo);
        self::assertStringContainsString('zadané ručne', $telo);
        self::assertStringContainsString('dátum fotenia neznámy', $telo, 'fotky bez dátumu fotenia sú jasne označené');
        $fotky[5]['datum_rucne'] = '';
        self::assertSame(303, $this->ulozGaleriu($fotky)->status);
        self::assertSame(['2025-08-15 14:03:22', 'fotenie'], [$this->album()['data']['fotky'][5]['datum'], $this->album()['data']['fotky'][5]['datum_zdroj']]);
        self::assertSame(303, $this->ulozGaleriu($this->album()['data']['fotky'], ['datum_albumu' => ''])->status);
        self::assertArrayNotHasKey('datum', $this->album()['data']);
        self::assertArrayNotHasKey('datum', $this->album()['data']['fotky'][0]);

        // zlý ručný dátum = 422 s hláškou, nič sa neuloží (verzia ostane)
        $verzia = $this->album()['verzia'];
        foreach (['2026-02-30', '2099-01-01', 'abc', '1980-01-01', '31. 4. 2025'] as $zly) {
            $f = $this->album()['data']['fotky'];
            $f[5]['datum_rucne'] = $zly;
            $o = $this->ulozGaleriu($f);
            self::assertSame(422, $o->status, $zly);
            self::assertStringContainsString('Dátum musí byť v tvare', $o->telo);
            self::assertSame($verzia, $this->album()['verzia'], $zly);
        }
        $o = $this->ulozGaleriu($this->album()['data']['fotky'], ['datum_albumu' => 'zajtra']);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Dátum albumu: Dátum musí byť', $o->telo);
        self::assertSame($verzia, $this->album()['verzia']);

        // po zverejnení je dátum v galeria.json na webe
        $f = $this->album()['data']['fotky'];
        $f[5]['datum_rucne'] = '2023-10-24';
        self::assertSame(303, $this->ulozGaleriu($f, [], 'zverejnit')->status);
        $web = json_decode((string) file_get_contents($this->tmp . '/web/cergovrun.sk/data/galeria.json'), true);
        self::assertSame(['2023-10-24', 'rucne'], [$web['fotky'][5]['datum'], $web['fotky'][5]['datum_zdroj']]);
        self::assertArrayNotHasKey('datum', $web['fotky'][0]);
    }

    public function testGaleriaFilterAZoradenieSuLenPohladAUlozenieNicNestrati(): void
    {
        $this->prihlas();
        $f = $this->album()['data']['fotky'];
        // dátumy: 0 = 2024, 1 = 2026, 2 = 2025, 3 a 4 bez dátumu
        $f[0]['datum_rucne'] = '2024-01-10';
        $f[1]['datum_rucne'] = '2026-05-05';
        $f[2]['datum_rucne'] = '2025-03-03';
        self::assertSame(303, $this->ulozGaleriu($f)->status);
        $povodne = array_column($this->album()['data']['fotky'], 'subor');

        $poradieRiadkov = static function (string $telo): array {
            preg_match_all('/name="fotky\[(\d+)\]\[poradie\]" value="(\d+)"/', $telo, $m);
            self::assertSame(array_map(static fn ($i) => (string) ($i + 1), $m[1]), $m[2], 'číslo poradia = pôvodná pozícia');
            return array_map('intval', $m[1]);
        };
        $vsetky = $this->get('galeria')->telo;
        self::assertSame([0, 1, 2, 3, 4], $poradieRiadkov($vsetky));
        self::assertSame([1, 2, 0, 3, 4], $poradieRiadkov($this->get('galeria', ['zoradit' => 'najnovsie'])->telo), 'bez dátumu na konci');
        self::assertSame([0, 2, 1, 3, 4], $poradieRiadkov($this->get('galeria', ['zoradit' => 'najstarsie'])->telo));
        self::assertSame([0, 1, 2, 3, 4], $poradieRiadkov($this->get('galeria', ['zoradit' => 'hocico'])->telo), 'neznáme zoradenie = vlastné');

        // filter roka: ostatné riadky sú len skryté, stále sú vo formulári a odošlú sa
        foreach (['2025' => 4, 'bez' => 3, '1999' => 5, 'x' => 0] as $rok => $skrytych) {
            $telo = $this->get('galeria', ['rok' => (string) $rok])->telo;
            self::assertSame(5, preg_match_all('/name="fotky\[\d+\]\[subor\]"/', $telo), "rok $rok: všetky riadky vo formulári");
            self::assertSame($skrytych, preg_match_all('/<tr hidden>/', $telo), "rok $rok");
        }
        self::assertStringContainsString('<option value="2025" selected>2025 (1)</option>', $this->get('galeria', ['rok' => '2025'])->telo);
        self::assertStringContainsString('bez dátumu (2)', $vsetky);

        // uloženie zo zoradeného zobrazenia (riadky idú v poradí 1, 2, 0, 3, 4, kľúče ostávajú pôvodné) nič nepreusporiada
        $riadky = $this->album()['data']['fotky'];
        $zoradene = [];
        foreach ([1, 2, 0, 3, 4] as $i) {
            $zoradene[$i] = $riadky[$i];
        }
        self::assertSame(303, $this->ulozGaleriu($zoradene)->status);
        self::assertSame($povodne, array_column($this->album()['data']['fotky'], 'subor'));
        // v zoradenom zobrazení sa dá prepísať číslo poradia: fotka 4 (pôvodne piata) na začiatok
        $zoradene[4]['poradie'] = '1';
        $album = $this->album();
        $riadky = [];
        foreach ($zoradene as $i => $r) {
            $riadky[$i] = $r + ['poradie' => (string) ($i + 1)];
        }
        $riadky[4]['poradie'] = '1';
        $o = $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => 'ulozit', 'fotky' => $riadky]);
        self::assertSame(303, $o->status);
        self::assertSame([$povodne[4], $povodne[0], $povodne[1], $povodne[2], $povodne[3]], array_column($this->album()['data']['fotky'], 'subor'));
        // zobrazenie filtrom ani zoradením nezmenilo verziu albumu
        $verzia = $this->album()['verzia'];
        $this->get('galeria', ['rok' => '2024', 'zoradit' => 'najnovsie']);
        self::assertSame($verzia, $this->album()['verzia']);
    }

    public function testFotkyFilterRokaZoradenieAUpravaDatumuFotenia(): void
    {
        $this->prihlas();
        $this->nahrajSDatumami(['a.jpg' => '2025-08-15 14:03:22', 'b.jpg' => '2024-01-02 03:04:05', 'c.jpg' => '']);
        $mena = static function (string $telo): array {
            preg_match_all('/<span class="male">([abc])\.jpg<\/span>/', $telo, $m);
            return $m[1];
        };
        self::assertSame(['c', 'b', 'a'], $mena($this->get('fotky')->telo), 'predvolene podľa nahratia (c je posledná nahraná)');
        self::assertSame(['c', 'a', 'b'], $mena($this->get('fotky', ['zoradit' => 'najnovsie'])->telo), 'c nemá dátum fotenia, platí dátum nahratia 2026');
        self::assertSame(['b', 'a', 'c'], $mena($this->get('fotky', ['zoradit' => 'najstarsie'])->telo));
        $telo = $this->get('fotky', ['rok' => '2024'])->telo;
        self::assertSame(['b'], $mena($telo));
        self::assertStringContainsString('(1 z 3)', $telo);
        self::assertStringContainsString('<option value="2026">2026 (1)</option>', $telo);
        self::assertSame([], $mena($this->get('fotky', ['rok' => '1999'])->telo));
        self::assertStringContainsString('Tomuto filtru nevyhovuje žiadna fotka', $this->get('fotky', ['rok' => '1999'])->telo);
        self::assertSame(['c', 'b', 'a'], $mena($this->get('fotky', ['rok' => '<x>', 'zoradit' => '<x>'])->telo), 'zlé hodnoty = bez filtra');
        $telo = $this->get('fotky')->telo;
        self::assertStringContainsString('Dátum: 15. 8. 2025 14:03', $telo);
        self::assertStringContainsString('dátum fotenia neznámy', $telo);

        // ručná úprava dátumu fotenia
        $id = [];
        foreach ($this->kniznica()->zoznam('fotka') as $m) {
            $id[$m['povodne_meno']] = $m['id'];
        }
        $datum = fn (string $meno): ?string => $this->kniznica()->najdi($id[$meno])['datum_fotenia'];
        $this->post('fotka_upravit', ['id' => (string) $id['a.jpg'], 'popis' => 'A', 'datum' => '15. 8. 2025']);
        self::assertSame('2025-08-15 14:03:22', $datum('a.jpg'), 'rovnaký deň = čas z fotoaparátu ostane');
        $this->post('fotka_upravit', ['id' => (string) $id['a.jpg'], 'popis' => 'A', 'datum' => '2023-10-24']);
        self::assertSame('2023-10-24 00:00:00', $datum('a.jpg'));
        self::assertSame('Popis fotky je uložený.', $this->sprava());
        $this->post('fotka_upravit', ['id' => (string) $id['c.jpg'], 'popis' => 'C', 'datum' => '2022-02-02']);
        self::assertSame('2022-02-02 00:00:00', $datum('c.jpg'));
        $this->post('fotka_upravit', ['id' => (string) $id['c.jpg'], 'popis' => 'C', 'datum' => '']);
        self::assertNull($datum('c.jpg'), 'prázdny dátum = neznámy');
        // bez poľa datum sa dátum nemení (staré formuláre)
        $this->post('fotka_upravit', ['id' => (string) $id['b.jpg'], 'popis' => 'B']);
        self::assertSame('2024-01-02 03:04:05', $datum('b.jpg'));
        // zlý dátum: hláška a nič sa neuloží (ani popis)
        foreach (['2026-02-30', '2099-01-01', 'abc', '1980-01-01'] as $zly) {
            $this->post('fotka_upravit', ['id' => (string) $id['b.jpg'], 'popis' => 'Nový popis', 'datum' => $zly]);
            self::assertStringStartsWith('!Dátum musí byť v tvare', $this->sprava(), $zly);
            self::assertSame('2024-01-02 03:04:05', $datum('b.jpg'));
            self::assertSame('B', $this->kniznica()->najdi($id['b.jpg'])['popis']);
        }
        self::assertStringContainsString('name="datum" value="2024-01-02"', $this->get('fotky')->telo);
    }

    public function testNadlimitovaFotkaDostaneSrozumitelnuSlovenskuHlasku(): void
    {
        $this->prihlas();
        $this->post('fotky_nahrat', [], ['fotky' => [['meno' => 'velka.jpg', 'cesta' => '', 'chyba' => UPLOAD_ERR_INI_SIZE]]]);
        self::assertStringStartsWith('!', $this->sprava());
        self::assertStringContainsString('velka.jpg: Súbor je väčší, než server prijme (najviac ' . Limity::mb(Limity::bajty((string) ini_get('upload_max_filesize'))) . ' na súbor)', $this->sprava());
        // formulár oznamuje limity prehliadaču
        $html = $this->get('fotky')->telo;
        self::assertMatchesRegularExpression('/data-zmensit data-max-subor="\d+" data-max-naraz="\d+" data-strana="2500"/', $html);
        self::assertStringContainsString('najviac ' . Limity::mb(Limity::najvacsiaFotka((new Spracovanie())->maxBajtovFotky)) . ' na fotku', $html);
    }

    public function testPrihlasenieCsrfAMetodyPriVsetkychAkciach(): void
    {
        $subor = ['fotky' => [$this->nahraty(self::jpeg(100, 100), 'a.jpg')]];
        $this->get('prihlasenie'); // neprihlásený s platným CSRF tokenom → presmerovanie na prihlásenie
        foreach (MediaAkcie::AKCIE as $akcia => [$metody]) {
            $o = $metody === ['GET'] ? $this->get($akcia) : $this->post($akcia, [], $subor);
            self::assertSame(303, $o->status, $akcia);
            self::assertStringContainsString('a=prihlasenie', $o->hlavicky['Location'], $akcia);
        }
        $this->prihlas();
        foreach (MediaAkcie::AKCIE as $akcia => [$metody]) {
            if ($metody === ['POST']) {
                self::assertSame(403, $this->post($akcia, [], $subor, false)->status, $akcia . ' bez CSRF');
                self::assertSame(405, $this->get($akcia)->status, $akcia . ' cez GET');
            }
        }
        self::assertSame([], $this->kniznica()->zoznam('fotka'), 'bez CSRF sa nič nenahralo');
        foreach (['fotky', 'galeria', 'subory'] as $akcia) {
            $o = $this->get($akcia);
            self::assertSame(200, $o->status, $akcia);
            self::assertStringContainsString('name="csrf"', $o->telo);
        }
        self::assertStringContainsString('enctype="multipart/form-data"', $this->get('fotky')->telo);
        self::assertTrue(\Cergovrun\Admin\Roly::smie('redaktor', 'fotky') && \Cergovrun\Admin\Roly::smie('redaktor', 'subory'));
        self::assertFalse(\Cergovrun\Admin\Roly::smie(null, 'fotky'));
    }

    public function testFotkaVybrataVClankuJePoZverejneniVoVygenerovanomWebe(): void
    {
        $this->prihlas();
        $this->post('fotky_nahrat', ['popis' => 'Štart pod Lysou'], ['fotky' => [$this->nahraty(self::jpeg(2000, 1500, 1), 'start.jpg')]]);
        $m = $this->poslednaFotka();
        $cesta = Kniznica::webCesta($m, Kniznica::SIRKA_CLANKU);
        self::assertSame('media/' . $m['nazov'] . '-960.jpg', $cesta);

        $editor = $this->get('novinka');
        self::assertStringContainsString('<option value="' . $cesta . '">Štart pod Lysou (2000×1500)</option>', $editor->telo);

        $o = $this->post('novinka_uloz', ['id' => '', 'verzia' => '0', 'krok' => 'zverejnit', 'nazov' => 'Fotka zo štartu',
            'datum' => '2026-12-06', 'kategoria' => 'Klub', 'perex' => 'Perex', 'obrazok' => $cesta, 'obrazok_popis' => '', 'obsah' => '<p>Text</p>']);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Článok je zverejnený na webe.', $this->sprava());
        $web = json_decode((string) file_get_contents($this->tmp . '/web/cergovrun.sk/data/novinky.json'), true);
        $clanok = array_values(array_filter($web, static fn (array $c): bool => $c['slug'] === 'fotka-zo-startu'))[0];
        self::assertSame($cesta, $clanok['obrazok']);
        self::assertSame('Štart pod Lysou', $clanok['obrazok_popis'], 'popis z knižnice');
        foreach ($m['varianty'] as [, , $subor]) {
            $naWebe = $this->tmp . '/web/cergovrun.sk/media/' . $subor;
            self::assertFileExists($naWebe);
            self::assertStringNotContainsString("Exif\x00\x00", (string) file_get_contents($naWebe));
        }
        self::assertFileDoesNotExist($this->tmp . '/web/behhrebenomcergova.cergovrun.sk/media', 'médiá len v webe klubu');

        // použitá fotka sa nedá zmazať
        $this->post('fotka_zmazat', ['id' => (string) $m['id']]);
        self::assertStringContainsString('!Nedá sa zmazať, používa sa v: novinka fotka-zo-startu', $this->sprava());
        self::assertNotNull($this->kniznica()->najdi($m['id']));

        // fotka, ktorá nie je v knižnici, sa do článku nedá dať
        $o = $this->post('novinka_uloz', ['id' => '', 'verzia' => '0', 'krok' => 'ulozit', 'nazov' => 'Iný', 'kategoria' => 'Klub',
            'obrazok' => 'media/../../config/config.php', 'obrazok_popis' => 'x', 'obsah' => '']);
        self::assertSame(422, $o->status);
    }

    public function testZmazanieNepouzitejFotkyAVydanieSuboruAdministraciou(): void
    {
        $this->prihlas();
        $this->post('fotky_nahrat', [], ['fotky' => [$this->nahraty(self::jpeg(600, 400), 'x.jpg')]]);
        $m = $this->poslednaFotka();
        $o = $this->get('media_subor', ['f' => $m['varianty'][0][2]]);
        self::assertSame(200, $o->status);
        self::assertSame('image/jpeg', $o->hlavicky['Content-Type']);
        self::assertSame('nosniff', $o->hlavicky['X-Content-Type-Options']);
        foreach (['../config/config.php', '..\\x.jpg', $m['nazov'] . '-999.jpg', '.htaccess', 'a/b.jpg', ''] as $zle) {
            self::assertSame(404, $this->get('media_subor', ['f' => $zle])->status, $zle);
        }
        $this->post('fotka_upravit', ['id' => (string) $m['id'], 'popis' => 'Nový popis']);
        self::assertSame('Nový popis', $this->kniznica()->najdi($m['id'])['popis']);
        $this->post('fotka_zmazat', ['id' => (string) $m['id']]);
        self::assertStringStartsWith('Fotka je zmazaná', $this->sprava());
        self::assertNull($this->kniznica()->najdi($m['id']));
        foreach ($m['varianty'] as [, , $subor]) {
            self::assertFileDoesNotExist($this->tmp . '/media/fotky/' . $subor);
        }
    }

    public function testGaleriaPrepisanieCislaPoradiaPresunieFotkuHoreAjDole(): void
    {
        $this->prihlas();
        $g = new Galeria($this->db, $this->hodiny());
        $album = $g->najdi();
        self::assertNotNull($album);
        $povodne = array_column($album['data']['fotky'], 'subor');
        $uloz = function (array $album, int $index, string $cislo) use ($g): array {
            $fotky = [];
            foreach ($album['data']['fotky'] as $i => $f) {
                $fotky[$i] = $f + ['poradie' => (string) ($i + 1)];
            }
            $fotky[$index]['poradie'] = $cislo;
            $o = $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => 'ulozit', 'fotky' => $fotky]);
            self::assertSame(303, $o->status, $o->telo);
            return $g->najdi();
        };
        // tretia fotka prepísaná na 1 = prvá (predtým ostala tretia, lebo pri zhode vyhralo pôvodné poradie)
        $album = $uloz($album, 2, '1');
        self::assertSame([$povodne[2], $povodne[0], $povodne[1], ...array_slice($povodne, 3)], array_column($album['data']['fotky'], 'subor'));
        // prvá fotka prepísaná na 3 = tretia
        $album = $uloz($album, 0, '3');
        self::assertSame([$povodne[0], $povodne[1], $povodne[2], ...array_slice($povodne, 3)], array_column($album['data']['fotky'], 'subor'));
    }

    public function testGaleriaPridanieFotkyAZverejnenie(): void
    {
        $this->prihlas();
        $this->post('fotky_nahrat', ['popis' => 'Cieľ v hmle'], ['fotky' => [$this->nahraty(self::jpeg(2500, 1600), 'ciel.jpg')]]);
        $m = $this->poslednaFotka();
        $velka = Kniznica::webCesta($m);
        self::assertSame('media/' . $m['nazov'] . '-1920.jpg', $velka);

        $album = (new Galeria($this->db, $this->hodiny()))->najdi();
        self::assertNotNull($album);
        $fotky = [];
        foreach ($album['data']['fotky'] as $i => $f) {
            $fotky[$i] = $f + ['poradie' => (string) ($i + 2)];
        }
        $fotky[4]['odobrat'] = '1';
        $o = $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => 'ulozit', 'fotky' => $fotky, 'pridat' => $velka]);
        self::assertSame(303, $o->status, $o->telo);
        $nove = (new Galeria($this->db, $this->hodiny()))->najdi();
        self::assertTrue($nove['ma_koncept']);
        self::assertCount(5, $nove['data']['fotky']);
        // fotka bez EXIF dátumu dostane dátum nahratia (a zdroj, aby bolo jasné, že dátum fotenia nie je známy)
        self::assertSame(['subor' => $velka, 'popis' => 'Cieľ v hmle', 'titulok' => '', 'vyrez' => '',
            'datum' => $m['nahrate'], 'datum_zdroj' => 'nahratie'], $nove['data']['fotky'][4]);

        // presun na začiatok, zlý výrez = 422 a nič sa neuloží
        $fotky = [];
        foreach ($nove['data']['fotky'] as $i => $f) {
            $fotky[$i] = $f + ['poradie' => (string) ($i + 1)];
        }
        $fotky[4]['poradie'] = '0';
        $fotky[4]['vyrez'] = '150% 0%';
        $o = $this->post('galeria_uloz', ['verzia' => (string) $nove['verzia'], 'krok' => 'zverejnit', 'fotky' => $fotky]);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Výrez musí byť', $o->telo);
        $fotky[4]['vyrez'] = '50% 30%';
        $o = $this->post('galeria_uloz', ['verzia' => (string) $nove['verzia'], 'krok' => 'zverejnit', 'fotky' => $fotky]);
        self::assertSame(303, $o->status);
        self::assertSame('Galéria je zverejnená na webe.', $this->sprava());
        $web = json_decode((string) file_get_contents($this->tmp . '/web/cergovrun.sk/data/galeria.json'), true);
        self::assertSame($velka, $web['fotky'][0]['subor']);
        self::assertSame('50% 30%', $web['fotky'][0]['vyrez']);
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/' . $velka);
        self::assertFalse((new Galeria($this->db, $this->hodiny()))->najdi()['ma_koncept']);

        // cudzia cesta do galérie neprejde, stará verzia = súbežná úprava
        $o = $this->post('galeria_uloz', ['verzia' => '1', 'krok' => 'ulozit', 'fotky' => [['subor' => '../config/config.php', 'popis' => 'x']]]);
        self::assertSame(422, $o->status);
        $o = $this->post('galeria_uloz', ['verzia' => '1', 'krok' => 'ulozit', 'fotky' => $web['fotky']]);
        self::assertStringContainsString('!Galériu medzitým zmenil niekto iný', $this->sprava());
        self::assertSame('/admin/?a=galeria', $o->hlavicky['Location']);
        self::assertSame('/admin/?a=galeria', $this->post('galeria_zahodit')->hlavicky['Location']);
        self::assertStringContainsString('!Galéria nemá neuverejnené zmeny', $this->sprava());
    }

    public function testNahladGalerieObsahujeFotkuZKniznice(): void
    {
        $this->prihlas();
        $this->post('fotky_nahrat', ['popis' => 'Náhľadová'], ['fotky' => [$this->nahraty(self::jpeg(700, 500), 'n.jpg')]]);
        $m = $this->poslednaFotka();
        $album = (new Galeria($this->db, $this->hodiny()))->najdi();
        $o = $this->post('galeria_uloz', ['verzia' => (string) $album['verzia'], 'krok' => 'nahlad', 'fotky' => $album['data']['fotky'],
            'pridat' => Kniznica::webCesta($m)]);
        self::assertSame(1, preg_match('/nahlad=([0-9a-f]{32})/', $o->hlavicky['Location'], $x), $o->hlavicky['Location']);
        self::assertStringContainsString('index.php/nahlad/' . $x[1] . '/cergovrun.sk/galeria/', $this->get('galeria', ['nahlad' => $x[1]])->telo);
        $s = $this->get('nahlad_subor', ['p' => $x[1] . '/cergovrun.sk/' . Kniznica::webCesta($m)]);
        self::assertSame(200, $s->status);
        self::assertSame('image/jpeg', $s->hlavicky['Content-Type']);
        $g = $this->get('nahlad_subor', ['p' => $x[1] . '/cergovrun.sk/data/galeria.json']);
        self::assertStringContainsString(Kniznica::webCesta($m), $g->telo);
        self::assertFileDoesNotExist($this->tmp . '/web/cergovrun.sk/' . Kniznica::webCesta($m), 'náhľad nič nezverejnil');
    }

    public function testSuboryPdfAGpx(): void
    {
        $this->prihlas();
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $this->post('subor_nahrat', ['nazov' => 'Propozície 2026'], ['subor' => [$this->nahraty($pdf, 'propozicie FINAL.pdf')]]);
        self::assertStringStartsWith('Súbor je nahratý.', $this->sprava());
        $gpx = '<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="test" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg>'
            . '<trkpt lat="49.1" lon="21.1"><ele>1000</ele></trkpt></trkseg></trk></gpx>';
        $this->post('subor_nahrat', ['nazov' => 'Trať hrebeň'], ['subor' => [$this->nahraty($gpx, 'hreben.gpx')]]);
        self::assertStringStartsWith('Súbor je nahratý.', $this->sprava());

        $z = array_column($this->kniznica()->zoznam('subor'), null, 'popis');
        self::assertMatchesRegularExpression('/^propozicie-2026-[0-9a-f]{8}\.pdf$/D', $z['Propozície 2026']['varianty'][0][2]);
        self::assertSame('application/pdf', $z['Propozície 2026']['typ']);
        self::assertSame('application/gpx+xml', $z['Trať hrebeň']['typ']);
        self::assertSame($pdf, file_get_contents($this->tmp . '/media/subory/' . $z['Propozície 2026']['varianty'][0][2]), 'PDF bez úprav');
        $o = $this->get('media_subor', ['f' => $z['Propozície 2026']['varianty'][0][2]]);
        self::assertSame('application/pdf', $o->hlavicky['Content-Type']);
        self::assertStringStartsWith('attachment;', $o->hlavicky['Content-Disposition']);

        // zlé súbory
        $zle = [
            'skript.pdf' => "MZ\x90\x00 nie je PDF",
            'xxe.gpx' => '<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY x SYSTEM "file:///etc/passwd">]><gpx>&x;</gpx>',
            'iny.gpx' => '<?xml version="1.0"?><kml></kml>',
            'zly.gpx' => '<gpx><trk>',
            'xss.gpx' => '<gpx><script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script></gpx>',
            'svg.gpx' => '<gpx><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/></gpx>',
            'xsl.gpx' => '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="x.xsl"?><gpx></gpx>',
            'fotka.pdf' => self::jpeg(50, 50),
        ];
        foreach ($zle as $meno => $obsah) {
            $this->post('subor_nahrat', ['nazov' => 'Zlý'], ['subor' => [$this->nahraty($obsah, $meno)]]);
            self::assertSame('!Povolené sú len súbory PDF a GPX.', $this->sprava(), $meno);
        }
        $this->post('subor_nahrat', ['nazov' => ''], ['subor' => [$this->nahraty($pdf, 'a.pdf')]]);
        self::assertStringContainsString('Zadajte názov', $this->sprava());
        $this->spracovanie = new Spracovanie(maxBajtovSuboru: 10);
        $this->post('subor_nahrat', ['nazov' => 'Veľký'], ['subor' => [$this->nahraty($pdf, 'a.pdf')]]);
        self::assertStringContainsString('Súbor je príliš veľký', $this->sprava());
        $this->spracovanie = new Spracovanie();
        self::assertCount(2, $this->kniznica()->zoznam('subor'));

        // po zverejnení sú súbory na webe klubu v media/subory/
        self::assertSame(303, $this->post('zverejnit_web')->status);
        $uložené = (string) file_get_contents($this->tmp . '/web/cergovrun.sk/media/subory/' . $z['Trať hrebeň']['varianty'][0][2]);
        self::assertSame(GpxCistic::vycisti($gpx), $uložené, 'GPX sa ukladá vyčistený (GpxCistic), nie pôvodný');
        self::assertStringNotContainsString('creator="test"', $uložené);
        self::assertSame(strlen($uložené), $z['Trať hrebeň']['velkost'], 'veľkosť v knižnici = vyčistený súbor');
        self::assertFileExists($this->tmp . '/web/cergovrun.sk/media/subory/' . $z['Propozície 2026']['varianty'][0][2]);

        $this->post('subor_zmazat', ['id' => (string) $z['Trať hrebeň']['id']]);
        self::assertStringStartsWith('Súbor je zmazaný', $this->sprava());
        self::assertCount(1, $this->kniznica()->zoznam('subor'));
    }

    public function testOdkazNaSuborVClankuEditorPonukneSuboryAZverejniSaNaWebKlubu(): void
    {
        $this->prihlas();
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $this->post('subor_nahrat', ['nazov' => 'Vyhlásenie o dani'], ['subor' => [$this->nahraty($pdf, 'vyhlasenie.pdf')]]);
        $m = $this->kniznica()->zoznam('subor')[0];
        $cesta = Kniznica::webCesta($m);
        self::assertMatchesRegularExpression('~^media/subory/vyhlasenie-o-dani-[0-9a-f]{8}\.pdf$~D', $cesta);

        $editor = $this->get('novinka');
        self::assertStringContainsString('data-pre="f-obsah" data-subory="[[&quot;' . $cesta . '&quot;,&quot;Vyhlásenie o dani&quot;]]" hidden', $editor->telo);

        $obsah = '<p><a href="' . $cesta . '">Vyhlásenie</a> <a href="#x">kotva</a> <a href="media/fotky/x.jpg">foto</a></p>';
        $o = $this->post('novinka_uloz', ['id' => '', 'verzia' => '0', 'krok' => 'zverejnit', 'nazov' => 'Daň', 'datum' => '2026-12-06',
            'kategoria' => 'Klub', 'perex' => 'Perex', 'obrazok' => '', 'obrazok_popis' => '', 'obsah' => $obsah]);
        self::assertSame(303, $o->status, $o->telo);
        $web = json_decode((string) file_get_contents($this->tmp . '/web/cergovrun.sk/data/novinky.json'), true);
        $clanok = array_values(array_filter($web, static fn (array $c): bool => $c['slug'] === 'dan'))[0];
        self::assertSame('<p><a href="' . $cesta . '">Vyhlásenie</a> kotva foto</p>', $clanok['obsah'], 'súbor ostane, kotva (smerovanie novín) a fotka nie');
        self::assertSame($pdf, file_get_contents($this->tmp . '/web/cergovrun.sk/' . $cesta), 'súbor z knižnice je na webe klubu');
    }

    public function testNahrateSuboryZFilesBerieLenSkutocneNahrate(): void
    {
        $cesta = $this->nahraty('x', 'a.jpg')['cesta'];
        $v = Web::nahrateSubory([
            'fotky' => ['name' => ['a.jpg', 'b.jpg'], 'tmp_name' => [$cesta, ''], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], 'size' => [1, 0]],
            'subor' => ['name' => 'c.pdf', 'tmp_name' => $cesta, 'error' => UPLOAD_ERR_OK, 'size' => 1],
        ]);
        // súbor, ktorý neprišiel cez HTTP upload (is_uploaded_file), sa nepoužije
        self::assertSame(['meno' => 'a.jpg', 'cesta' => '', 'chyba' => UPLOAD_ERR_NO_FILE], $v['fotky'][0]);
        self::assertSame(UPLOAD_ERR_NO_FILE, $v['fotky'][1]['chyba']);
        self::assertSame('', $v['subor'][0]['cesta']);
    }

    public function testUloziskoMediiNesmieBytVRepeAniVCieli(): void
    {
        foreach ([$this->repo . '/data/media', $this->tmp . '/web/media', $this->tmp . '/web'] as $zle) {
            try {
                new Zverejnenie($this->db, $this->repo, $this->tmp . '/web', $this->tmp . '/nahlad', [],
                    new Kniznica($this->db, $zle, $this->spracovanie, $this->hodiny()));
                self::fail('úložisko ' . $zle . ' malo byť odmietnuté');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('mimo', $e->getMessage());
            }
        }
    }
}
