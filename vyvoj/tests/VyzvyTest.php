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
use Cergovrun\Admin\VyzvyAkcie;
use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Historia;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Typy;
use Cergovrun\Obsah\VyzvaSprava;
use Cergovrun\Obsah\Zverejnenie;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function Vyzvy\obdobieOd;
use function Vyzvy\rebricek;
use function Vyzvy\skrytZaznam;
use function Vyzvy\vyzvaCitaj;
use function Vyzvy\vyzvaUloz;
use function Vyzvy\zmazatZaznam;

// Modul Výziev nie je trieda, autoloader ho nenačíta (v aplikácii ho načíta Obsah\VyzvaSprava).
require_once dirname(__DIR__, 2) . '/app/vyzvy/admin.php';

/**
 * Krok 8: Výzvy v administrácii. Funkcie modulu Výziev (`app/vyzvy/admin.php`): rebríček a jeho hranice, skryť a zmazať
 * (GDPR: bez mena), názov a text výzvy. Obrazovka (rola, CSRF, 303), história bez mena, Vrátiť a názov a text výzvy
 * v generovanom webe (a bajtovo nezmenený web bez aktívnej výzvy).
 */
final class VyzvyTest extends DbTestCase
{
    private const HESLO = 'tajne-heslo-42';
    private const URL = 'http://127.0.0.1:8080/admin/';
    private const KLUB = 'cergovrun.sk';
    /** Podľa hodín testu (2026-11-28 10:00 UTC) je v Europe/Bratislava sobota 28. 11. 2026. */
    private const DEN = '2026-11-28';

    private string $repo;
    private string $tmp;
    private int $poradie = 0;
    /** @var array<string, mixed> */
    private array $relaciaData = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-vyzvy-test-' . bin2hex(random_bytes(4));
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
        $vyzvy = new VyzvyAkcie(new VyzvaSprava($this->db, $this->hodiny()), $this->zverejnenie(), $relacia, '/admin/', $this->hodiny());
        return new Aplikacia($pouzivatelia, new Prihlasenie($pouzivatelia, new Blokovanie($this->db, $this->hodiny()),
            str_repeat('cd', 32), $this->hodiny()), new Tokeny($this->db, $this->hodiny()), $relacia, $posta, self::URL,
            $this->hodiny(), null, null, null, null, null, $vyzvy);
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

    private function webSubor(string $cesta): string
    {
        $subor = $this->tmp . '/web/' . self::KLUB . '/' . $cesta;
        self::assertFileExists($subor);
        return (string) file_get_contents($subor);
    }

    private function adminId(): int
    {
        return (int) $this->db->query("SELECT id FROM adm_pouzivatelia WHERE email = 'admin@example.sk'")->fetchColumn();
    }

    private function zaznam(string $meno, string $km, int $vyskove, string $obdobie, string $od, bool $skryte = false): int
    {
        $this->poradie++;
        $this->db->prepare('INSERT INTO vyz_zaznamy (kluc, obdobie, obdobie_od, meno, km, vyskove_m, suhlas, skryte) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', 'kluc' . $this->poradie), $obdobie, $od, $meno, $km, $vyskove, '2026-11-28 10:00:00', $skryte ? 1 : 0]);
        return (int) $this->db->lastInsertId();
    }

    private function pocetZaznamov(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM vyz_zaznamy')->fetchColumn();
    }

    /** Všetky stĺpce adm_historia spolu ako jeden text (na kontrolu, že tam nie je meno). */
    private function historiaText(): string
    {
        return (string) $this->db->query("SELECT COALESCE(GROUP_CONCAT(CONCAT_WS('|', kedy, kto, entita, polozka_id, typ, kluc, nazov, akcia, COALESCE(pred, 'NULL')) SEPARATOR '\n'), '')
            FROM adm_historia")->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function historia(string $entita): array
    {
        $q = $this->db->prepare('SELECT * FROM adm_historia WHERE entita = ? ORDER BY id');
        $q->execute([$entita]);
        return $q->fetchAll();
    }

    private static function bezKluca(mixed $v): void
    {
        if (is_array($v)) {
            foreach ($v as $k => $dalsie) {
                self::assertNotSame('kluc', $k, 'kluc sa nikdy nevracia');
                self::bezKluca($dalsie);
            }
        }
    }

    // ---------------------------------------------------------------- obdobieOd

    /** @return array<string, array{0:string, 1:string, 2:string}> */
    public static function hranice(): array
    {
        return [
            'týždeň: pondelok' => ['tyzden', '2026-11-23', '2026-11-23'],
            'týždeň: streda' => ['tyzden', '2026-11-25', '2026-11-23'],
            'týždeň: nedeľa patrí k pondelku pred ňou' => ['tyzden', '2026-11-29', '2026-11-23'],
            'týždeň: ďalší pondelok' => ['tyzden', '2026-11-30', '2026-11-30'],
            'týždeň cez koniec roka: 31. 12.' => ['tyzden', '2026-12-31', '2026-12-28'],
            'týždeň cez koniec roka: 1. 1.' => ['tyzden', '2027-01-01', '2026-12-28'],
            'týždeň: prvý pondelok roka' => ['tyzden', '2027-01-04', '2027-01-04'],
            'týždeň: nedeľa 3. 1. ešte v starom' => ['tyzden', '2027-01-03', '2026-12-28'],
            'mesiac: prvý deň' => ['mesiac', '2026-03-01', '2026-03-01'],
            'mesiac: posledný deň' => ['mesiac', '2026-11-30', '2026-11-01'],
            'mesiac: 31. 12.' => ['mesiac', '2026-12-31', '2026-12-01'],
            'mesiac: február' => ['mesiac', '2026-02-28', '2026-02-01'],
            'mesiac: priestupný 29. 2.' => ['mesiac', '2028-02-29', '2028-02-01'],
            'rok: 1. 1.' => ['rok', '2027-01-01', '2027-01-01'],
            'rok: 31. 12.' => ['rok', '2026-12-31', '2026-01-01'],
            'rok: v lete' => ['rok', '2026-07-15', '2026-01-01'],
        ];
    }

    #[DataProvider('hranice')]
    public function testObdobieOdPodlaDna(string $obdobie, string $den, string $ocakavane): void
    {
        self::assertSame($ocakavane, obdobieOd($obdobie, $den));
    }

    public function testObdobieOdBezDnaJeDnesVBratislave(): void
    {
        $dnes = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
        self::assertSame(obdobieOd('tyzden', $dnes), obdobieOd('tyzden'));
        self::assertSame(substr($dnes, 0, 8) . '01', obdobieOd('mesiac'));
        self::assertSame(substr($dnes, 0, 4) . '-01-01', obdobieOd('rok'));
    }

    /** @return array<string, array{0:string, 1:?string}> */
    public static function neplatne(): array
    {
        return [
            'neznáme obdobie' => ['stvrtrok', self::DEN],
            'prázdne obdobie' => ['', self::DEN],
            'veľké písmená' => ['Tyzden', self::DEN],
            '30. február' => ['mesiac', '2026-02-30'],
            'mesiac 13' => ['mesiac', '2026-13-01'],
            'bez núl' => ['mesiac', '2026-2-3'],
            'text' => ['rok', 'dnes'],
            'dátum s medzerou' => ['rok', '2026-11-28 '],
            'dátum s časom' => ['rok', '2026-11-28 10:00'],
            'prázdny dátum' => ['rok', ''],
            'neprestupný 29. 2.' => ['mesiac', '2027-02-29'],
            'rok 0' => ['tyzden', '0000-01-01'],
            'príliš starý rok' => ['rok', '1999-12-31'],
            'príliš ďaleký rok' => ['rok', '2101-01-01'],
        ];
    }

    #[DataProvider('neplatne')]
    public function testNeplatneObdobieAleboDatumJeVynimka(string $obdobie, ?string $den): void
    {
        $this->expectException(InvalidArgumentException::class);
        rebricek($this->db, $obdobie, $den);
    }

    // ---------------------------------------------------------------- rebricek

    public function testRebricekJeZoradenyPodlaKmPotomVyskovychMetrovPotomId(): void
    {
        $c = $this->zaznam('C', '10.0', 500, 'mesiac', '2026-11-01');
        $a = $this->zaznam('A', '42.5', 900, 'mesiac', '2026-11-01');
        $d = $this->zaznam('D', '10.0', 800, 'mesiac', '2026-11-01');
        $b = $this->zaznam('B', '10.0', 800, 'mesiac', '2026-11-01');
        $e = $this->zaznam('E', '5.5', 9000, 'mesiac', '2026-11-01');
        $r = rebricek($this->db, 'mesiac', self::DEN);
        self::assertSame([$a, $d, $b, $c, $e], array_column($r, 'id'), 'km zostupne, pri zhode výškové m zostupne, potom id');
        self::assertSame(['A', 'D', 'B', 'C', 'E'], array_column($r, 'meno'));
        self::assertSame(42.5, $r[0]['km']);
        self::assertSame(900, $r[0]['vyskove_m']);
        self::assertSame('mesiac', $r[0]['obdobie']);
        self::assertSame('2026-11-01', $r[0]['obdobie_od']);
        self::assertFalse($r[0]['skryte']);
        self::assertIsString($r[0]['upravene']);
        self::assertSame(['id', 'meno', 'km', 'vyskove_m', 'obdobie', 'obdobie_od', 'upravene', 'skryte'], array_keys($r[0]));
    }

    public function testRebricekNeVraciKlucAniTokeny(): void
    {
        $a = $this->zaznam('A', '1.0', 1, 'mesiac', '2026-11-01', true);
        $b = $this->zaznam('B', '2.0', 2, 'mesiac', '2026-11-01');
        $kluc = hash('sha256', 'kluc' . ($this->poradie - 1)); // kľúč záznamu A
        foreach ([false, true] as $ajSkryte) {
            $r = rebricek($this->db, 'mesiac', self::DEN, $ajSkryte);
            self::bezKluca($r);
            self::assertStringNotContainsString($kluc, (string) json_encode($r));
        }
        self::bezKluca(vyzvaCitaj($this->db));
        self::bezKluca(skrytZaznam($this->db, $a, true));
        $pred = zmazatZaznam($this->db, $b);
        self::assertNotNull($pred);
        self::bezKluca($pred);
    }

    public function testRebricekSkrytychVynechaAleNaziadanieIchPrida(): void
    {
        $this->zaznam('Verejný', '5.0', 100, 'mesiac', '2026-11-01');
        $this->zaznam('Skrytý', '9.0', 100, 'mesiac', '2026-11-01', true);
        self::assertSame(['Verejný'], array_column(rebricek($this->db, 'mesiac', self::DEN), 'meno'));
        self::assertSame(['Verejný'], array_column(rebricek($this->db, 'mesiac', self::DEN, false), 'meno'));
        $vsetky = rebricek($this->db, 'mesiac', self::DEN, true);
        self::assertSame(['Skrytý', 'Verejný'], array_column($vsetky, 'meno'));
        self::assertSame([true, false], array_column($vsetky, 'skryte'));
    }

    public function testRebricekFiltrujePodlaObdobiaAObdobiaOd(): void
    {
        $this->zaznam('Týždeň', '1.0', 1, 'tyzden', '2026-11-23');
        $this->zaznam('Predošlý týždeň', '2.0', 1, 'tyzden', '2026-11-16');
        $this->zaznam('Mesiac', '3.0', 1, 'mesiac', '2026-11-01');
        $this->zaznam('Rok', '4.0', 1, 'rok', '2026-01-01');
        $this->zaznam('Iný rok', '5.0', 1, 'rok', '2025-01-01');
        self::assertSame(['Týždeň'], array_column(rebricek($this->db, 'tyzden', self::DEN), 'meno'));
        self::assertSame(['Predošlý týždeň'], array_column(rebricek($this->db, 'tyzden', '2026-11-16'), 'meno'));
        self::assertSame(['Mesiac'], array_column(rebricek($this->db, 'mesiac', self::DEN), 'meno'));
        self::assertSame(['Rok'], array_column(rebricek($this->db, 'rok', self::DEN), 'meno'));
        self::assertSame(['Iný rok'], array_column(rebricek($this->db, 'rok', '2025-06-01'), 'meno'));
        self::assertSame([], rebricek($this->db, 'mesiac', '2026-10-15'));
    }

    public function testRebricekNaHraniciachTyzdnaMesiacaARoka(): void
    {
        $this->zaznam('T 23.11.', '1.0', 1, 'tyzden', '2026-11-23');
        $this->zaznam('T 30.11.', '1.0', 1, 'tyzden', '2026-11-30');
        $this->zaznam('T 28.12.', '1.0', 1, 'tyzden', '2026-12-28');
        $this->zaznam('M 11/2026', '1.0', 1, 'mesiac', '2026-11-01');
        $this->zaznam('M 12/2026', '1.0', 1, 'mesiac', '2026-12-01');
        $this->zaznam('R 2026', '1.0', 1, 'rok', '2026-01-01');
        $this->zaznam('R 2027', '1.0', 1, 'rok', '2027-01-01');
        $m = static fn (array $r): array => array_column($r, 'meno');
        // nedeľa 29. 11. je ešte v týždni od 23. 11., pondelok 30. 11. už v ďalšom
        self::assertSame(['T 23.11.'], $m(rebricek($this->db, 'tyzden', '2026-11-29')));
        self::assertSame(['T 30.11.'], $m(rebricek($this->db, 'tyzden', '2026-11-30')));
        // týždeň cez Nový rok: štvrtok 31. 12. aj piatok 1. 1. patria do týždňa od 28. 12.
        self::assertSame(['T 28.12.'], $m(rebricek($this->db, 'tyzden', '2026-12-31')));
        self::assertSame(['T 28.12.'], $m(rebricek($this->db, 'tyzden', '2027-01-01')));
        // mesiac: 30. 11. vs 1. 12.
        self::assertSame(['M 11/2026'], $m(rebricek($this->db, 'mesiac', '2026-11-30')));
        self::assertSame(['M 12/2026'], $m(rebricek($this->db, 'mesiac', '2026-12-01')));
        // rok: 31. 12. 2026 vs 1. 1. 2027 (reset 1. 1.)
        self::assertSame(['R 2026'], $m(rebricek($this->db, 'rok', '2026-12-31')));
        self::assertSame(['R 2027'], $m(rebricek($this->db, 'rok', '2027-01-01')));
    }

    // ---------------------------------------------------------------- skryť, zmazať

    public function testSkrytZaznamVratiStavPredZmenouBezMena(): void
    {
        $id = $this->zaznam('Peter Tajný', '8.0', 300, 'tyzden', '2026-11-23');
        $pred = skrytZaznam($this->db, $id, true);
        self::assertSame(['id' => $id, 'obdobie' => 'tyzden', 'obdobie_od' => '2026-11-23', 'skryte' => false], $pred);
        self::assertSame(1, (int) $this->db->query("SELECT skryte FROM vyz_zaznamy WHERE id = {$id}")->fetchColumn());
        self::assertSame([], rebricek($this->db, 'tyzden', self::DEN));
        // znova (už skrytý): návrat ukazuje skryté, zobrazenie vráti
        self::assertTrue(skrytZaznam($this->db, $id, false)['skryte']);
        self::assertSame(0, (int) $this->db->query("SELECT skryte FROM vyz_zaznamy WHERE id = {$id}")->fetchColumn());
        self::assertCount(1, rebricek($this->db, 'tyzden', self::DEN));
        self::assertFalse(skrytZaznam($this->db, $id, false)['skryte']);
    }

    public function testNeexistujuceIdVracaNull(): void
    {
        self::assertNull(skrytZaznam($this->db, 999999, true));
        self::assertNull(skrytZaznam($this->db, 0, false));
        self::assertNull(zmazatZaznam($this->db, 999999));
        self::assertNull(zmazatZaznam($this->db, -5));
    }

    public function testZmazatZaznamZmazeNatrvaloAVratiLenIdObdobieAObdobieOd(): void
    {
        $id = $this->zaznam('Peter Tajný', '8.0', 300, 'mesiac', '2026-11-01');
        $iny = $this->zaznam('Iný', '1.0', 1, 'mesiac', '2026-11-01');
        $pred = zmazatZaznam($this->db, $id);
        self::assertSame(['id' => $id, 'obdobie' => 'mesiac', 'obdobie_od' => '2026-11-01'], $pred, 'GDPR: bez mena a čísel');
        self::assertStringNotContainsString('Tajný', (string) json_encode($pred));
        self::assertSame(1, $this->pocetZaznamov());
        self::assertSame([$iny], array_column(rebricek($this->db, 'mesiac', self::DEN, true), 'id'));
        self::assertNull(zmazatZaznam($this->db, $id), 'druhýkrát už neexistuje');
    }

    public function testFunkcieNezacinajuTransakciuKedyJeUzOtvorena(): void
    {
        $id = $this->zaznam('A', '1.0', 1, 'mesiac', '2026-11-01');
        $this->db->beginTransaction();
        skrytZaznam($this->db, $id, true);
        vyzvaUloz($this->db, 'N', 'T', true, 0);
        self::assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        self::assertSame(0, (int) $this->db->query("SELECT skryte FROM vyz_zaznamy WHERE id = {$id}")->fetchColumn(), 'rollback volajúceho vrátil zmenu');
        self::assertSame('', vyzvaCitaj($this->db)['nazov']);
    }

    // ---------------------------------------------------------------- vyzvaCitaj, vyzvaUloz

    public function testVyzvaCitajPriChybajucomRiadkuVratiPredvolene(): void
    {
        $this->db->exec('DELETE FROM vyz_vyzva');
        self::assertSame(['nazov' => '', 'text' => '', 'aktivna' => false, 'upravene' => null], vyzvaCitaj($this->db));
    }

    public function testVyzvaCitajVychodiskovyRiadokZMigracie(): void
    {
        $v = vyzvaCitaj($this->db);
        self::assertSame('', $v['nazov']);
        self::assertSame('', $v['text']);
        self::assertFalse($v['aktivna']);
        self::assertSame(['nazov', 'text', 'aktivna', 'upravene'], array_keys($v));
    }

    public function testVyzvaUlozJeUpsertAVratiStavPredZmenou(): void
    {
        $admin = $this->adminId();
        $pred1 = vyzvaUloz($this->db, 'Behaj Čergov', '<p>Text</p>', true, $admin);
        self::assertSame(['nazov' => '', 'text' => '', 'aktivna' => false], array_intersect_key($pred1, ['nazov' => 1, 'text' => 1, 'aktivna' => 1]));
        $v = vyzvaCitaj($this->db);
        self::assertSame('Behaj Čergov', $v['nazov']);
        self::assertSame('<p>Text</p>', $v['text']);
        self::assertTrue($v['aktivna']);
        self::assertIsString($v['upravene']);
        self::assertSame($admin, (int) $this->db->query('SELECT upravil FROM vyz_vyzva WHERE id = 1')->fetchColumn());

        $pred2 = vyzvaUloz($this->db, 'Nový názov', '', false, $admin);
        self::assertSame('Behaj Čergov', $pred2['nazov']);
        self::assertSame('<p>Text</p>', $pred2['text']);
        self::assertTrue($pred2['aktivna']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM vyz_vyzva')->fetchColumn(), 'stále jediný riadok');
        self::assertFalse(vyzvaCitaj($this->db)['aktivna']);
    }

    public function testVyzvaUlozZChybajucehoRiadkaAAdminId0(): void
    {
        $this->db->exec('DELETE FROM vyz_vyzva');
        $pred = vyzvaUloz($this->db, 'N', 'T', true, 0);
        self::assertSame(['nazov' => '', 'text' => '', 'aktivna' => false, 'upravene' => null], $pred);
        self::assertSame('N', vyzvaCitaj($this->db)['nazov']);
        self::assertNull($this->db->query('SELECT upravil FROM vyz_vyzva WHERE id = 1')->fetchColumn());
    }

    public function testVyzvaUlozOdmietneDlhyNazovDlhyTextANeplatneUtf8(): void
    {
        vyzvaUloz($this->db, str_repeat('č', 80), 'T', false, 0);
        self::assertSame(80, mb_strlen(vyzvaCitaj($this->db)['nazov']));
        foreach ([[str_repeat('č', 81), 'T'], ['N', str_repeat('a', 65536)], ["N\xff", 'T'], ['N', "T\xc3"]] as [$nazov, $text]) {
            try {
                vyzvaUloz($this->db, $nazov, $text, true, 0);
                self::fail('malo byť odmietnuté');
            } catch (InvalidArgumentException) {
                self::assertSame(str_repeat('č', 80), vyzvaCitaj($this->db)['nazov'], 'nič sa nezmenilo');
            }
        }
        vyzvaUloz($this->db, 'N', str_repeat('a', 65535), false, 0);
        self::assertSame(65535, strlen(vyzvaCitaj($this->db)['text']));
    }

    // ---------------------------------------------------------------- VyzvaSprava a história

    public function testSkrytieAZmazanieZapisuDoHistorieBezMena(): void
    {
        $sprava = new VyzvaSprava($this->db, $this->hodiny());
        $id = $this->zaznam('Meno Priezvisko', '12.3', 456, 'tyzden', '2026-11-23');
        $iny = $this->zaznam('Iný Bežec', '1.0', 1, 'tyzden', '2026-11-23');
        $admin = $this->adminId();

        self::assertTrue($sprava->skry($id, true, $admin));
        self::assertFalse($sprava->skry($id, true, $admin), 'už skrytý: bez zmeny a bez záznamu');
        self::assertTrue($sprava->skry($id, false, $admin));
        $sprava->zmaz($iny, $admin);

        $h = $this->historia(VyzvaSprava::ENTITA_ZAZNAM);
        self::assertSame(['skrytie', 'zobrazenie', 'zmazanie'], array_column($h, 'akcia'));
        self::assertSame([$id, $id, $iny], array_map('intval', array_column($h, 'polozka_id')));
        self::assertSame('{"skryte":false}', $h[0]['pred']);
        self::assertSame('{"skryte":true}', $h[1]['pred']);
        self::assertNull($h[2]['pred'], 'zmazanie: žiadny stav');
        self::assertSame('tyzden', $h[2]['typ']);
        self::assertSame('2026-11-23', $h[2]['kluc']);
        self::assertSame("Záznam #{$iny} (tyzden od 2026-11-23)", $h[2]['nazov']);
        self::assertSame($admin, (int) $h[2]['kto']);
        self::assertSame('2026-11-28 10:00:00', $h[2]['kedy']);
        $text = $this->historiaText();
        foreach (['Meno', 'Priezvisko', 'Iný', 'Bežec', '12.3', '456'] as $citlive) {
            self::assertStringNotContainsString($citlive, $text, 'v histórii nie je meno ani čísla');
        }
        self::assertCount(1, $this->db->query('SELECT 1 FROM vyz_zaznamy')->fetchAll());
    }

    public function testNeexistujuciZaznamJeVynimkaABezZapisuDoHistorie(): void
    {
        $sprava = new VyzvaSprava($this->db, $this->hodiny());
        foreach ([fn () => $sprava->skry(12345, true, null), fn () => $sprava->zmaz(12345, null)] as $f) {
            try {
                $f();
                self::fail('malo vyhodiť DomainException');
            } catch (\DomainException $e) {
                self::assertSame('Záznam už neexistuje.', $e->getMessage());
            }
        }
        self::assertSame('', $this->historiaText());
    }

    public function testZaznamZHistorieVyzvyNiejeVObrazovkeHistorieObsahu(): void
    {
        $sprava = new VyzvaSprava($this->db, $this->hodiny());
        $sprava->uloz('N', '<p>T</p>', true, $this->adminId());
        $id = (int) $this->db->query("SELECT id FROM adm_historia WHERE entita = 'vyz_vyzva'")->fetchColumn();
        self::assertGreaterThan(0, $id);
        self::assertNull((new Historia($this->db, $this->hodiny()))->najdi($id), 'História obsahu (a jej Vrátiť) vyzva záznamy nevidí');
        self::assertSame([], (new Historia($this->db, $this->hodiny()))->zoznam());
    }

    public function testUlozVyzvuCistiTextZapisujeHistoriuABezZmenyNicNezapise(): void
    {
        $sprava = new VyzvaSprava($this->db, $this->hodiny());
        $admin = $this->adminId();
        self::assertTrue($sprava->uloz('  N1  ', '<p onclick="x">A</p><script>alert(1)</script><div>B</div>', true, $admin));
        $v = $sprava->citaj();
        self::assertSame('N1', $v['nazov']);
        self::assertSame('<p>A</p><p>B</p>', $v['text']);
        self::assertFalse($sprava->uloz('N1', '<p>A</p><p>B</p>', true, $admin), 'rovnaký stav = bez zmeny');
        self::assertCount(1, $this->historia(VyzvaSprava::ENTITA_VYZVA));
        $h = $this->historia(VyzvaSprava::ENTITA_VYZVA)[0];
        self::assertSame('uprava', $h['akcia']);
        self::assertSame('Výzva: N1', $h['nazov']);
        self::assertSame(['nazov' => '', 'text' => '', 'aktivna' => false], json_decode((string) $h['pred'], true));
        $this->expectException(\DomainException::class);
        $sprava->uloz(str_repeat('x', 81), '', false, $admin);
    }

    /** @return array<string, array{0:string, 1:string, 2:string, 3:string}> */
    public static function vstupy(): array
    {
        return [
            'riadiaci znak v názve' => ["Názov\nna dva riadky", '', 'jeden riadok', ''],
            'nulový bajt v názve' => ["Ná\0zov", '', 'jeden riadok', ''],
            'dlhý názov' => [str_repeat('á', 81), '', 'najviac 80 znakov', ''],
            'dlhý text' => ['N', '<p>' . str_repeat('á', 20001) . '</p>', 'Text je príliš dlhý', ''],
            'neplatné UTF-8' => ["N\xff", '', 'UTF-8', ''],
        ];
    }

    #[DataProvider('vstupy')]
    public function testOverVstupuHlasiChyby(string $nazov, string $text, string $chyba, string $nic): void
    {
        [, , $chyby] = VyzvaSprava::over($nazov, $text);
        self::assertNotSame([], $chyby);
        self::assertStringContainsString($chyba, implode(' ', $chyby));
    }

    // ---------------------------------------------------------------- obrazovka

    public function testObrazovkaVyzadujePrihlasenieARoluAdmin(): void
    {
        $this->get('prihlasenie'); // otvorí reláciu s CSRF tokenom
        self::assertSame(303, $this->get('vyzvy')->status, 'bez prihlásenia');
        self::assertSame(303, $this->post('vyzvy_skryt', ['id' => '1'])->status, 'bez prihlásenia (s platným CSRF z prihlasovacej stránky)');
        self::assertSame(303, $this->post('vyzvy_zmazat', ['id' => '1', 'potvrdit' => '1'])->status);

        $this->prihlas('redaktor@example.sk');
        self::assertSame(403, $this->get('vyzvy')->status);
        foreach (['vyzvy_skryt', 'vyzvy_zmazat', 'vyzvy_vyzva', 'vyzvy_vratit'] as $akcia) {
            self::assertSame(403, $this->post($akcia, ['id' => '1', 'skryt' => '1', 'potvrdit' => '1'])->status, $akcia);
        }
        $id = $this->zaznam('A', '1.0', 1, 'mesiac', '2026-11-01');
        $this->post('vyzvy_skryt', ['id' => (string) $id, 'skryt' => '1']);
        $this->post('vyzvy_zmazat', ['id' => (string) $id, 'potvrdit' => '1']);
        self::assertSame(0, (int) $this->db->query('SELECT skryte FROM vyz_zaznamy')->fetchColumn(), 'redaktor nič nezmenil');
        self::assertSame(1, $this->pocetZaznamov());

        $this->prihlas();
        self::assertSame(200, $this->get('vyzvy')->status);
    }

    public function testObrazovkaVyzadujeCsrfAPovolenuMetodu(): void
    {
        $this->prihlas();
        $id = $this->zaznam('A', '1.0', 1, 'mesiac', '2026-11-01');
        foreach (['vyzvy_skryt', 'vyzvy_zmazat', 'vyzvy_vyzva', 'vyzvy_vratit'] as $akcia) {
            self::assertSame(403, $this->post($akcia, ['id' => (string) $id, 'skryt' => '1', 'potvrdit' => '1', 'nazov' => 'X'], false)->status, $akcia . ' bez CSRF');
            $o = $this->get($akcia);
            self::assertSame(405, $o->status, $akcia . ' cez GET');
        }
        self::assertSame(405, $this->post('vyzvy')->status, 'zobrazenie je len GET');
        self::assertSame(0, (int) $this->db->query('SELECT skryte FROM vyz_zaznamy')->fetchColumn());
        self::assertSame(1, $this->pocetZaznamov());
        self::assertSame('', vyzvaCitaj($this->db)['nazov']);
    }

    public function testObrazovkaUkazeRebricekVrateneSkrytychEscapovaneAFormularySCsrf(): void
    {
        $this->prihlas();
        $this->zaznam('<script>alert(1)</script>', '7.5', 120, 'mesiac', '2026-11-01');
        $this->zaznam('Skrytá & "Mária"', '3.0', 40, 'mesiac', '2026-11-01', true);
        $this->zaznam('Z iného obdobia', '99.0', 1, 'rok', '2026-01-01');
        $o = $this->get('vyzvy');
        self::assertSame(200, $o->status);
        self::assertStringContainsString('Obdobie od <strong>2026-11-01</strong>', $o->telo, 'predvolene mesiac a dnešný deň');
        self::assertStringNotContainsString('<script>alert', $o->telo);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $o->telo);
        self::assertStringContainsString('Skrytá &amp; &quot;Mária&quot;', $o->telo, 'skryté sa ukazujú');
        self::assertStringContainsString('skryté</span>', $o->telo);
        self::assertStringNotContainsString('Z iného obdobia', $o->telo);
        self::assertStringContainsString('2 záznamov, z toho 1 skrytých', $o->telo);
        self::assertStringContainsString('7,5', $o->telo);
        self::assertStringContainsString('>Zobraziť</button>', $o->telo);
        self::assertStringContainsString('>Skryť</button>', $o->telo);
        // odhlásenie + 2 × (skryť/zobraziť + zmazať) + formulár výzvy
        self::assertSame(1 + 4 + 1, substr_count($o->telo, 'name="csrf"'));
        self::assertStringNotContainsString(hash('sha256', 'kluc1'), $o->telo);

        $rok = $this->get('vyzvy', ['obdobie' => 'rok', 'den' => '2026-07-01']);
        self::assertStringContainsString('Z iného obdobia', $rok->telo);
        self::assertStringContainsString('Obdobie od <strong>2026-01-01</strong>', $rok->telo);
        self::assertStringNotContainsString('Skrytá', $rok->telo);
        // neplatné obdobie = mesiac
        self::assertStringContainsString('Obdobie od <strong>2026-11-01</strong>', $this->get('vyzvy', ['obdobie' => '<x>'])->telo);
    }

    public function testNeplatnyDenNaObrazovkeJeChybaABezPadu(): void
    {
        $this->prihlas();
        $o = $this->get('vyzvy', ['obdobie' => 'tyzden', 'den' => '2026-02-30']);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('Neplatný dátum', $o->telo);
        self::assertStringContainsString('Obdobie od <strong>2026-11-23</strong>', $o->telo, 'ukáže dnešné obdobie');
        self::assertSame(422, $this->get('vyzvy', ['obdobie' => 'tyzden', 'den' => '0000-01-01'])->status, 'rok mimo rozsahu nie je 500');
        $o = $this->get('vyzvy', ['den' => ['pole']]);
        self::assertContains($o->status, [200, 422]);
    }

    public function testSkrytAZobrazitCezObrazovkuMenaDbAHistoriuAPresmeruje(): void
    {
        $this->prihlas();
        $id = $this->zaznam('Peter', '8.0', 300, 'mesiac', '2026-11-01');
        $o = $this->post('vyzvy_skryt', ['id' => (string) $id, 'skryt' => '1', 'obdobie' => 'mesiac', 'den' => self::DEN]);
        self::assertSame(303, $o->status);
        self::assertSame('/admin/?a=vyzvy&obdobie=mesiac&den=2026-11-28', $o->hlavicky['Location']);
        self::assertSame('Záznam je skrytý z verejného rebríčka.', $this->sprava());
        self::assertSame([], rebricek($this->db, 'mesiac', self::DEN));
        self::assertSame(['skrytie'], array_column($this->historia('vyz_zaznam'), 'akcia'));

        self::assertSame(303, $this->post('vyzvy_skryt', ['id' => (string) $id, 'skryt' => '0', 'obdobie' => 'mesiac', 'den' => self::DEN])->status);
        self::assertSame('Záznam je znova zobrazený v rebríčku.', $this->sprava());
        self::assertCount(1, rebricek($this->db, 'mesiac', self::DEN));
        self::assertSame(['skrytie', 'zobrazenie'], array_column($this->historia('vyz_zaznam'), 'akcia'));

        // opakovane = bez zmeny a bez záznamu
        $this->post('vyzvy_skryt', ['id' => (string) $id, 'skryt' => '0']);
        self::assertSame('Záznam už bol zobrazený.', $this->sprava());
        self::assertCount(2, $this->historia('vyz_zaznam'));

        // neexistujúce a neplatné id, neplatné obdobie v presmerovaní
        $o = $this->post('vyzvy_skryt', ['id' => '99999', 'skryt' => '1', 'obdobie' => 'zle', 'den' => 'zle']);
        self::assertSame(303, $o->status);
        self::assertSame('!Záznam už neexistuje.', $this->sprava());
        self::assertSame('/admin/?a=vyzvy&obdobie=mesiac&den=2026-11-28', $o->hlavicky['Location']);
        $this->post('vyzvy_skryt', ['id' => 'abc', 'skryt' => '1']);
        self::assertSame('!Záznam neexistuje.', $this->sprava());
        self::assertCount(2, $this->historia('vyz_zaznam'));
    }

    public function testZmazanieVyzadujePotvrdenieAHistoriaMaLenIdAObdobie(): void
    {
        $this->prihlas();
        $id = $this->zaznam('Tajné Meno', '8.0', 300, 'mesiac', '2026-11-01');
        $iny = $this->zaznam('Ostane', '1.0', 1, 'mesiac', '2026-11-01');

        $o = $this->post('vyzvy_zmazat', ['id' => (string) $id, 'obdobie' => 'mesiac', 'den' => self::DEN]);
        self::assertSame(200, $o->status, 'bez potvrdenia len otázka');
        self::assertStringContainsString('Tajné Meno', $o->telo);
        self::assertStringContainsString('natrvalo', $o->telo);
        self::assertStringContainsString('name="potvrdit" value="1"', $o->telo);
        self::assertSame(2, $this->pocetZaznamov());
        self::assertSame([], $this->historia('vyz_zaznam'));

        $o = $this->post('vyzvy_zmazat', ['id' => (string) $id, 'potvrdit' => '0', 'obdobie' => 'mesiac', 'den' => self::DEN]);
        self::assertSame(200, $o->status, 'potvrdit musí byť 1');
        self::assertSame(2, $this->pocetZaznamov());

        $o = $this->post('vyzvy_zmazat', ['id' => (string) $id, 'potvrdit' => '1', 'obdobie' => 'mesiac', 'den' => self::DEN]);
        self::assertSame(303, $o->status);
        self::assertSame('Záznam je natrvalo zmazaný.', $this->sprava());
        self::assertSame([$iny], array_column(rebricek($this->db, 'mesiac', self::DEN, true), 'id'));
        $h = $this->historia('vyz_zaznam');
        self::assertCount(1, $h);
        self::assertSame('zmazanie', $h[0]['akcia']);
        self::assertSame($id, (int) $h[0]['polozka_id']);
        self::assertNull($h[0]['pred']);
        self::assertStringNotContainsString('Tajné', $this->historiaText());
        self::assertStringNotContainsString('Meno', $this->historiaText());
        // na obrazovke v zozname zásahov meno nie je
        self::assertStringNotContainsString('Tajné Meno', $this->get('vyzvy')->telo);

        // už zmazaný: otázka sa nezobrazí, správa o chybe
        $o = $this->post('vyzvy_zmazat', ['id' => (string) $id, 'obdobie' => 'mesiac', 'den' => self::DEN]);
        self::assertSame(303, $o->status);
        self::assertSame('!Záznam už neexistuje.', $this->sprava());
        $o = $this->post('vyzvy_zmazat', ['id' => (string) $id, 'potvrdit' => '1']);
        self::assertSame('!Záznam už neexistuje.', $this->sprava());
        self::assertCount(1, $this->historia('vyz_zaznam'));
    }

    // ---------------------------------------------------------------- výzva na webe

    public function testVyzvaUlozenaCezObrazovkuSaObjaviVoWebeVratiSaABezAktivnejVyzvyJeWebBajtovoNezmeneny(): void
    {
        $this->prihlas();
        $this->zverejnenie()->zverejni();
        $uvod0 = $this->webSubor('index.html');
        $vyzvy0 = $this->webSubor('vyzvy/index.html');
        self::assertStringContainsString('Každý kilometer v&nbsp;Čergove sa ráta.', $uvod0);
        self::assertStringContainsString('<h1 id="vh" class="h2">Behaj Čergov</h1>', $vyzvy0);

        $nazov = 'Výzva "2027" & <b>$1\\0';
        $o = $this->post('vyzvy_vyzva', ['nazov' => $nazov, 'aktivna' => '1',
            'text' => '<p>Zbieraj <b>km</b></p><script>alert(1)</script><p onclick="x">Druhý</p><footer>x</footer>{{odkaz klub}}']);
        self::assertSame(303, $o->status, $o->telo);
        self::assertSame('Výzva je uložená a zverejnená na webe.', $this->sprava());
        $v = vyzvaCitaj($this->db);
        self::assertSame($nazov, $v['nazov']);
        self::assertSame('<p>Zbieraj <b>km</b></p><p>Druhý</p>x{{odkaz klub}}', $v['text'], 'text sa pri uložení vyčistil');
        self::assertTrue($v['aktivna']);

        $uvod = $this->webSubor('index.html');
        $e = 'Výzva &quot;2027&quot; &amp; &lt;b&gt;$1\\0';
        self::assertStringContainsString('<h2>' . $e . '</h2>', $uvod);
        self::assertStringContainsString('<p>Zbieraj <b>km</b></p><p>Druhý</p>x{{odkaz klub}}', $uvod);
        self::assertStringNotContainsString('Každý kilometer', $uvod);
        self::assertStringNotContainsString('alert(1)', $uvod);
        self::assertStringContainsString('<h2>Výzvy</h2>', $uvod, 'ostatné časti upútavky ostali');
        self::assertStringContainsString('id="vTop"', $uvod);
        self::assertSame(1, substr_count($uvod, '<footer'), 'text neprerazil do pätičky');
        $vyzvy = $this->webSubor('vyzvy/index.html');
        self::assertStringContainsString('<h1 id="vh" class="h2">' . $e . '</h1>', $vyzvy);
        self::assertStringContainsString('<div class="vtext" id="vText"><p>Zbieraj <b>km</b></p><p>Druhý</p>x{{odkaz klub}}</div>', $vyzvy, 'text výzvy aj na stránke vyzvy/');
        self::assertSame(1, substr_count($vyzvy, '<footer'), 'pätička vyzvy/ ostala');
        self::assertStringContainsString('Späť na úvod', $vyzvy);
        self::assertFileDoesNotExist($this->tmp . '/web/' . self::KLUB . '/data/' . Typy::VYZVA, 'vyzva.json nie je medzi verejnými dátami');
        self::assertCount(1, $this->historia('vyz_vyzva'));

        // rovnaké uloženie = bez zmeny
        $this->post('vyzvy_vyzva', ['nazov' => $nazov, 'aktivna' => '1', 'text' => $v['text']]);
        self::assertSame('Bez zmeny, výzva je už uložená takto.', $this->sprava());
        self::assertCount(1, $this->historia('vyz_vyzva'));

        // zmena názvu, potom Vrátiť poslednú zmenu
        self::assertSame(303, $this->post('vyzvy_vyzva', ['nazov' => 'Druhý názov', 'aktivna' => '1', 'text' => $v['text']])->status);
        self::assertStringContainsString('<h2>Druhý názov</h2>', $this->webSubor('index.html'));
        $hid = (int) $this->historia('vyz_vyzva')[1]['id'];
        $o = $this->post('vyzvy_vratit', ['id' => (string) $hid]);
        self::assertSame(303, $o->status);
        self::assertSame('Predošlý stav výzvy je vrátený a zverejnený na webe.', $this->sprava());
        self::assertSame($nazov, vyzvaCitaj($this->db)['nazov']);
        self::assertStringContainsString('<h2>' . $e . '</h2>', $this->webSubor('index.html'));
        $h = $this->historia('vyz_vyzva');
        self::assertSame(['uprava', 'uprava', 'vratenie'], array_column($h, 'akcia'));
        self::assertSame($hid, (int) $h[2]['vratene_z']);

        // vrátiť prvú zmenu = výzva späť na východisko (neaktívna), web bajtovo ako na začiatku
        $o = $this->post('vyzvy_vratit', ['id' => (string) $h[0]['id']]);
        self::assertSame(303, $o->status);
        self::assertFalse(vyzvaCitaj($this->db)['aktivna']);
        self::assertSame($uvod0, $this->webSubor('index.html'));
        self::assertSame($vyzvy0, $this->webSubor('vyzvy/index.html'));
    }

    public function testNeaktivnaVyzvaSaNeukazeAUlozenieBezAktivnejVyzvyNezverejnuje(): void
    {
        $this->prihlas();
        $this->zverejnenie()->zverejni();
        $uvod0 = $this->webSubor('index.html');
        $marker = $this->tmp . '/web/' . self::KLUB . '/marker.txt';
        file_put_contents($marker, 'x');

        $o = $this->post('vyzvy_vyzva', ['nazov' => 'Rozpracovaná', 'text' => '<p>Koncept</p>']);
        self::assertSame(303, $o->status);
        self::assertStringContainsString('nie je aktívna', $this->sprava());
        self::assertSame('Rozpracovaná', vyzvaCitaj($this->db)['nazov']);
        self::assertFileExists($marker, 'neaktívna výzva web nepregenerovala');
        self::assertSame($uvod0, $this->webSubor('index.html'));
        self::assertCount(1, $this->historia('vyz_vyzva'));

        // zapnutie zverejní, vypnutie vráti web bajtovo ako pôvodný
        $this->post('vyzvy_vyzva', ['nazov' => 'Rozpracovaná', 'text' => '<p>Koncept</p>', 'aktivna' => '1']);
        self::assertFileDoesNotExist($marker);
        self::assertStringContainsString('<h2>Rozpracovaná</h2>', $this->webSubor('index.html'));
        $this->post('vyzvy_vyzva', ['nazov' => 'Rozpracovaná', 'text' => '<p>Koncept</p>']);
        self::assertSame($uvod0, $this->webSubor('index.html'));
    }

    public function testPrazdnyNazovAleboTextNechaPovodnyTextZoSablony(): void
    {
        $this->prihlas();
        $this->post('vyzvy_vyzva', ['nazov' => 'Len názov', 'text' => '', 'aktivna' => '1']);
        $uvod = $this->webSubor('index.html');
        self::assertStringContainsString('<h2>Len názov</h2>', $uvod);
        self::assertStringContainsString('<p>Zbieraj kilometre a výškové metre', $uvod);
        $this->post('vyzvy_vyzva', ['nazov' => '', 'text' => '<p>Len text</p>', 'aktivna' => '1']);
        $uvod = $this->webSubor('index.html');
        self::assertStringContainsString('<h2>Každý kilometer v&nbsp;Čergove sa ráta.</h2>', $uvod);
        self::assertStringContainsString('<p>Len text</p>', $uvod);
        $vyzvy = $this->webSubor('vyzvy/index.html');
        self::assertStringContainsString('<h1 id="vh" class="h2">Behaj Čergov</h1>', $vyzvy);
        self::assertStringContainsString('<div class="vtext" id="vText"><p>Len text</p></div>', $vyzvy);
    }

    public function testNeplatnyVstupJeChybaSoZachovanymFormularomABezZmeny(): void
    {
        $this->prihlas();
        $dlhy = str_repeat('č', 81);
        $o = $this->post('vyzvy_vyzva', ['nazov' => $dlhy, 'text' => '<p>Môj <i>text</i></p>', 'aktivna' => '1']);
        self::assertSame(422, $o->status);
        self::assertStringContainsString('najviac 80 znakov', $o->telo);
        self::assertStringContainsString('value="' . $dlhy . '"', $o->telo, 'zadaný názov ostal vo formulári');
        self::assertStringContainsString('&lt;p&gt;Môj &lt;i&gt;text&lt;/i&gt;&lt;/p&gt;', $o->telo, 'text je v textarea escapovaný');
        self::assertStringContainsString(' checked', $o->telo);
        self::assertSame('', vyzvaCitaj($this->db)['nazov']);
        self::assertSame([], $this->historia('vyz_vyzva'));

        $o = $this->post('vyzvy_vyzva', ['nazov' => "dva\nriadky", 'text' => '']);
        self::assertSame(422, $o->status);
        self::assertSame([], $this->historia('vyz_vyzva'));
    }

    public function testVratitNeexistujucuAleboCiziuHistoriuJeChyba(): void
    {
        $this->prihlas();
        $id = $this->zaznam('A', '1.0', 1, 'mesiac', '2026-11-01');
        $this->post('vyzvy_skryt', ['id' => (string) $id, 'skryt' => '1']);
        $hid = (int) $this->historia('vyz_zaznam')[0]['id'];
        foreach ([(string) $hid, '999999', 'abc', '0'] as $zle) {
            $o = $this->post('vyzvy_vratit', ['id' => $zle]);
            self::assertSame(303, $o->status);
            self::assertStringStartsWith('!', $this->sprava(), $zle);
        }
        self::assertSame('', vyzvaCitaj($this->db)['nazov']);
        self::assertSame(1, (int) $this->db->query('SELECT skryte FROM vyz_zaznamy')->fetchColumn(), 'záznam rebríčka sa Vrátiť nedotkne');
    }

    // ---------------------------------------------------------------- export

    public function testExportZapiseVyzvuLenKedyJeAktivna(): void
    {
        $ciel = $this->tmp . '/export';
        $export = new Export($this->db);
        $export->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::VYZVA, 'východiskový riadok je neaktívny');

        vyzvaUloz($this->db, 'Behaj', '<p>Text</p>', false, 0);
        $export->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::VYZVA, 'neaktívna sa nezapíše');

        vyzvaUloz($this->db, 'Behaj', '<p>Text</p>', true, 0);
        $export->spusti($ciel);
        self::assertSame(['nazov' => 'Behaj', 'text' => '<p>Text</p>'], json_decode((string) file_get_contents($ciel . '/' . Typy::VYZVA), true));

        vyzvaUloz($this->db, 'Behaj', '<p>Text</p>', false, 0);
        $export->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::VYZVA, 'zostatok sa zmaže');

        $this->db->exec('DELETE FROM vyz_vyzva');
        $export->spusti($ciel);
        self::assertFileDoesNotExist($ciel . '/' . Typy::VYZVA, 'bez riadku sa nezapíše');
    }

    public function testVyzvaMaListuSUlozenim(): void
    {
        $this->prihlas();
        $t = $this->get('vyzvy')->telo;
        self::assertStringContainsString('<aside class="lista" aria-label="Akcie: Výzva Behaj Čergov" data-sleduj="f-vyzva">', $t);
        self::assertStringContainsString('<button type="submit" form="f-vyzva" class="hlavne">Uložiť a zverejniť výzvu</button>', $t);
        self::assertStringContainsString('<form class="editor" id="f-vyzva" method="post"', $t);
    }
}
