<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Db;
use Cergovrun\Generator\Subory;
use Cergovrun\Obsah\Import;
use Cergovrun\Zalohy\Vypis;
use Cergovrun\Zalohy\Zalohy;
use PDO;
use PharData;
use RuntimeException;

/**
 * Krok 9: záloha DB + médií do .tar a obnova do čistej *_test DB (obsah zhodný riadok po riadku, štruktúra rovnaká),
 * rotácia 30 dní, kontrola priečinka a archívu.
 */
final class ZalohaTest extends DbTestCase
{
    private string $repo;
    private string $tmp;
    private ?PDO $obnova = null;
    private string $obnovaNazov = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = dirname(__DIR__, 2);
        $this->tmp = sys_get_temp_dir() . '/cergovrun-zaloha-test-' . bin2hex(random_bytes(4));
        Subory::priecinok($this->tmp);
    }

    protected function tearDown(): void
    {
        $this->db->exec('DELETE FROM vyz_zaznamy');
        $this->db->exec('DELETE FROM vyz_sportovci');
        if ($this->obnova !== null) {
            $this->obnova->exec("DROP DATABASE IF EXISTS `{$this->obnovaNazov}`");
            $this->obnova = null;
        }
        Subory::zmaz($this->tmp);
    }

    /** Druhá, čistá testovacia DB (meno končí _test). */
    private function cistaDb(): PDO
    {
        $nazov = (string) getenv('CERGOVRUN_TEST_DB_NAZOV');
        $this->obnovaNazov = substr($nazov, 0, -strlen('_test')) . '_obnova_test';
        $konfig = [
            'host' => (string) getenv('CERGOVRUN_TEST_DB_HOST'), 'port' => (int) getenv('CERGOVRUN_TEST_DB_PORT'),
            'nazov' => $this->obnovaNazov, 'pouzivatel' => (string) getenv('CERGOVRUN_TEST_DB_POUZIVATEL'),
            'heslo' => (string) getenv('CERGOVRUN_TEST_DB_HESLO'),
        ];
        $server = Db::pripoj($konfig, bezDatabazy: true);
        $server->exec("DROP DATABASE IF EXISTS `{$this->obnovaNazov}`");
        $server->exec("CREATE DATABASE `{$this->obnovaNazov}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->obnova = Db::pripoj($konfig);
        return $this->obnova;
    }

    /** @return array<string, array{0:string, 1:list<array<string, mixed>>}> [tabuľka => [CREATE, riadky podľa PK]] */
    private static function obsah(PDO $db): array
    {
        $von = [];
        $tabulky = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tabulky as $t) {
            $create = (string) $db->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_NUM)[1];
            $riadky = $db->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
            usort($riadky, static fn (array $a, array $b): int => serialize($a) <=> serialize($b));
            $von[$t] = [$create, $riadky];
        }
        return $von;
    }

    private function naplnDb(): void
    {
        (new Import($this->db))->spusti($this->repo . '/data');
        // ťažké hodnoty: úvodzovky, spätná lomka, nové riadky, ; na konci riadku, emoji, NULL vs '', binárne dáta
        $tazky = "Úvodzovky \" a ' a `, lomka \\ a \\n, tab\t, nový riadok\n;\nDROP TABLE adm_obsah;\n-- komentár\r\n😀 ľščťžýáíé \x00 koniec";
        $this->db->prepare("INSERT INTO adm_obsah (typ, web, kluc, stav, data, data_en, koncept, upravene) VALUES ('novinka', 'klub', 'tazky', 'koncept', ?, NULL, '', '2026-11-28 10:00:00')")
            ->execute([$tazky]);
        $this->db->prepare("INSERT INTO vyz_sportovci (kluc, access_sifra, refresh_sifra, plati_do, rozsah) VALUES (?, ?, ?, '2026-12-01 00:00:00', 'read')")
            ->execute([str_repeat('a', 64), random_bytes(200) . "\x00';\n", '']);
        $this->db->exec("INSERT INTO vyz_zaznamy (kluc, obdobie, obdobie_od, meno, km, vyskove_m, suhlas) VALUES ('" . str_repeat('b', 64)
            . "', 'mesiac', '2026-11-01', 'Jožo', 123.4, 2500, '2026-11-02 08:00:00')");
        $this->db->exec("INSERT INTO adm_historia (kedy, kto, entita, polozka_id, typ, kluc, nazov, akcia, pred) VALUES ('2026-11-28 10:00:00', NULL, 'obsah', 1, 'novinka', 'x', 'x', 'uprava', NULL)");
        Subory::zapis($this->tmp . '/media/fotky/0123456789abcdef-480.jpg', "\xFF\xD8 fotka");
        Subory::zapis($this->tmp . '/media/subory/0123456789abcdef.gpx', '<gpx/>');
        Subory::zapis($this->tmp . '/media/.skryty', 'nie');
    }

    public function testZalohaAObnovaDoCistejTestDbDajuZhodnyObsah(): void
    {
        $this->naplnDb();
        $zalohy = new Zalohy($this->db, $this->tmp . '/zalohy', $this->tmp . '/media', $this->hodiny());
        $z = $zalohy->vytvor();
        self::assertSame('zaloha-20261128-100000.tar', $z['meno']);
        self::assertSame(2, $z['media'], 'skrytý súbor sa nezálohuje');
        self::assertGreaterThan(0, $z['tabulky']['adm_obsah']);
        self::assertSame(1, $z['tabulky']['vyz_sportovci']);
        self::assertArrayHasKey('adm_migracie', $z['tabulky']);
        self::assertSame([['meno' => $z['meno'], 'kedy' => '2026-11-28 10:00:00', 'velkost' => $z['velkost']]], $zalohy->zoznam());
        self::assertSame([], glob($this->tmp . '/zalohy/.*-*') ?: [], 'dočasné súbory sú preč');

        $ciel = $this->cistaDb();
        $v = Zalohy::obnov($this->tmp . '/zalohy/' . $z['meno'], $ciel, $this->tmp . '/obnovene-media');
        self::assertGreaterThan(10, $v['prikazov']);
        self::assertSame(2, $v['media']);

        $povodne = self::obsah($this->db);
        $obnovene = self::obsah($ciel);
        self::assertSame(array_keys($povodne), array_keys($obnovene));
        foreach ($povodne as $t => [$create, $riadky]) {
            self::assertSame($create, $obnovene[$t][0], "štruktúra {$t}");
            self::assertSame($riadky, $obnovene[$t][1], "riadky {$t}");
        }
        $tazky = $ciel->query("SELECT data, data_en, koncept FROM adm_obsah WHERE kluc = 'tazky'")->fetch();
        self::assertStringContainsString("😀", $tazky['data']);
        self::assertNull($tazky['data_en']);
        self::assertSame('', $tazky['koncept']);
        self::assertSame("\xFF\xD8 fotka", file_get_contents($this->tmp . '/obnovene-media/fotky/0123456789abcdef-480.jpg'));
        self::assertSame('<gpx/>', file_get_contents($this->tmp . '/obnovene-media/subory/0123456789abcdef.gpx'));

        // obnovená DB je funkčná: druhá záloha z nej dá rovnaký výpis DB
        $a = '';
        $b = '';
        Vypis::zapis($this->db, function (string $s) use (&$a): void {
            $a .= $s;
        }, 'x');
        Vypis::zapis($ciel, function (string $s) use (&$b): void {
            $b .= $s;
        }, 'x');
        self::assertSame($a, $b);
    }

    public function testObnovaLenDoTestDbAZoZnamehoArchivu(): void
    {
        $this->naplnDb();
        $z = (new Zalohy($this->db, $this->tmp . '/zalohy', null, $this->hodiny()))->vytvor();
        $bezDb = Db::pripoj(['host' => (string) getenv('CERGOVRUN_TEST_DB_HOST'), 'port' => (int) getenv('CERGOVRUN_TEST_DB_PORT'),
            'pouzivatel' => (string) getenv('CERGOVRUN_TEST_DB_POUZIVATEL'), 'heslo' => (string) getenv('CERGOVRUN_TEST_DB_HESLO')], bezDatabazy: true);
        try {
            Zalohy::obnov($this->tmp . '/zalohy/' . $z['meno'], $bezDb);
            self::fail('obnova mimo *_test DB mala zlyhať');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('_test', $e->getMessage());
        }

        // archív s cudzím súborom sa nerozbalí
        $zly = $this->tmp . '/zly.tar';
        $tar = new PharData($zly);
        $tar->addFromString('databaza.sql.gz', (string) gzencode("SELECT 1;\n"));
        $tar->addFromString('info.json', '{}');
                $tar->addFromString('zle.php', '<?php echo 1;');
        unset($tar);
        try {
            Zalohy::rozbal($zly, $this->tmp . '/rozbalene');
            self::fail('archív s cudzou cestou mal byť odmietnutý');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('nečakaný', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->tmp . '/rozbalene/zle.php');

        // poškodený výpis (zmenený obsah) neprejde kontrolným súčtom
        $ciel = $this->cistaDb();
        $rozbal = $this->tmp . '/r';
        Zalohy::rozbal($this->tmp . '/zalohy/' . $z['meno'], $rozbal);
        file_put_contents($rozbal . '/databaza.sql.gz', gzencode("SET NAMES utf8mb4;\n"));
        $upraveny = new PharData($this->tmp . '/upraveny.tar');
        $upraveny->buildFromDirectory($rozbal);
        unset($upraveny);
        try {
            Zalohy::obnov($this->tmp . '/upraveny.tar', $ciel);
            self::fail('poškodená záloha mala byť odmietnutá');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('kontrolný súčet', $e->getMessage());
        }
    }

    public function testRotaciaZmazeStarsieAko30DniANajnovsiaOstane(): void
    {
        $priecinok = $this->tmp . '/zalohy';
        foreach (['zaloha-20261001-020000.tar', 'zaloha-20261028-020000.tar', 'zaloha-20261030-020000.tar', 'zaloha-20261127-020000.tar',
            'iny-subor.tar', 'zaloha-20200101-000000.tar.bak'] as $meno) {
            Subory::zapis($priecinok . '/' . $meno, 'x');
        }
        $zalohy = new Zalohy($this->db, $priecinok, null, $this->hodiny(), 30);
        self::assertSame(['zaloha-20261001-020000.tar', 'zaloha-20261028-020000.tar'], array_reverse($zalohy->rotuj()));
        self::assertFileExists($priecinok . '/zaloha-20261030-020000.tar');
        self::assertFileExists($priecinok . '/iny-subor.tar', 'cudzie súbory sa nemažú');
        self::assertFileExists($priecinok . '/zaloha-20200101-000000.tar.bak');

        // aj veľmi stará najnovšia záloha ostane
        $this->posun(365 * 86400);
        self::assertSame(['zaloha-20261030-020000.tar'], $zalohy->rotuj());
        self::assertSame(['zaloha-20261127-020000.tar'], array_column($zalohy->zoznam(), 'meno'));
    }

    public function testPriecinokZalohMimoRepaAWebov(): void
    {
        foreach ([$this->repo . '/zalohy', $this->repo, $this->repo . '/data/zalohy', $this->tmp . '/web/zalohy', $this->tmp . '/media', $this->tmp] as $zle) {
            try {
                Zalohy::overPriecinok($this->repo, $zle, [$this->tmp . '/web', $this->tmp . '/nahlad', $this->tmp . '/media']);
                self::fail('priečinok ' . $zle . ' mal byť odmietnutý');
            } catch (RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
        Zalohy::overPriecinok($this->repo, $this->repo . '/dist/zalohy', [$this->tmp . '/web']);
        Zalohy::overPriecinok($this->repo, $this->tmp . '/zalohy', [$this->tmp . '/web', $this->tmp . '/media']);
        self::assertStringContainsString("dist/\n", str_replace("\r\n", "\n", (string) file_get_contents($this->repo . '/.gitignore')));
    }
}
