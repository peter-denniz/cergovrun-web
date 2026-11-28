<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Db;
use Cergovrun\Migracie;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MigracieTest extends TestCase
{
    private PDO $db;
    private string $nazovDb;
    /** @var list<string> */
    private array $docasne = [];

    protected function setUp(): void
    {
        $this->nazovDb = (string) getenv('CERGOVRUN_TEST_DB_NAZOV');
        if (!preg_match('/^[a-z0-9_]+_test$/', $this->nazovDb)) {
            self::fail("Testovacia DB musí končiť na _test (je '{$this->nazovDb}'), test ju maže");
        }
        $konfig = [
            'host' => (string) getenv('CERGOVRUN_TEST_DB_HOST'),
            'port' => (int) getenv('CERGOVRUN_TEST_DB_PORT'),
            'nazov' => $this->nazovDb,
            'pouzivatel' => (string) getenv('CERGOVRUN_TEST_DB_POUZIVATEL'),
            'heslo' => (string) getenv('CERGOVRUN_TEST_DB_HESLO'),
        ];
        $server = Db::pripoj($konfig, bezDatabazy: true);
        $server->exec("DROP DATABASE IF EXISTS `{$this->nazovDb}`");
        $server->exec("CREATE DATABASE `{$this->nazovDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->db = Db::pripoj($konfig);
    }

    protected function tearDown(): void
    {
        foreach ($this->docasne as $priecinok) {
            array_map('unlink', glob($priecinok . '/*') ?: []);
            @rmdir($priecinok);
        }
    }

    public function testMigracieNaCistejDbVytvoriaTabulky(): void
    {
        $nove = (new Migracie($this->db, Migracie::predvolenyPriecinok()))->spusti();

        self::assertSame(['0001_adm_pouzivatelia.sql', '0002_vyz_tabulky.sql', '0003_adm_prihlasenie.sql', '0004_adm_obsah.sql', '0005_adm_obsah_koncept.sql', '0006_adm_media.sql', '0007_adm_obsah_koncept_en.sql', '0008_adm_historia.sql', '0009_adm_media_datum_fotenia.sql', '0010_adm_obsah_stranka.sql', '0011_adm_obsah_vlastna.sql'], $nove);
        self::assertSame(
            ['adm_historia', 'adm_media', 'adm_migracie', 'adm_nastavenia', 'adm_obsah', 'adm_pouzivatelia', 'adm_prihlasenia', 'adm_stranky', 'adm_tokeny',
                'vyz_limity', 'vyz_sportovci', 'vyz_vyzva', 'vyz_zaznamy'],
            $this->tabulky()
        );
        foreach ($this->tabulky() as $t) {
            self::assertSame(['InnoDB', 'utf8mb4_unicode_ci'], $this->engineACollation($t), $t);
        }
        self::assertSame(11, (int) $this->db->query('SELECT COUNT(*) FROM adm_migracie')->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM vyz_vyzva')->fetchColumn());
    }

    public function testDruheSpustenieNicNerobi(): void
    {
        $m = new Migracie($this->db, Migracie::predvolenyPriecinok());
        $m->spusti();
        self::assertSame([], $m->spusti());
    }

    public function testSchemaVyzviPodlaKontraktu(): void
    {
        (new Migracie($this->db, Migracie::predvolenyPriecinok()))->spusti();

        self::assertSame(
            ['id', 'kluc', 'obdobie', 'obdobie_od', 'meno', 'km', 'vyskove_m', 'suhlas', 'vytvorene', 'upravene', 'skryte'],
            $this->stlpce('vyz_zaznamy')
        );
        self::assertSame(
            ['kluc', 'access_sifra', 'refresh_sifra', 'plati_do', 'rozsah', 'vytvorene', 'pouzite'],
            $this->stlpce('vyz_sportovci')
        );
        self::assertSame(['odtlacok', 'akcia', 'okno_od', 'pocet'], $this->stlpce('vyz_limity'));
        self::assertSame(['id', 'nazov', 'text', 'aktivna', 'upravene', 'upravil'], $this->stlpce('vyz_vyzva'));

        // UNIQUE (kluc, obdobie, obdobie_od): druhý záznam za to isté obdobie sa nevloží
        $vloz = $this->db->prepare(
            'INSERT INTO vyz_zaznamy (kluc, obdobie, obdobie_od, meno, km, vyskove_m, suhlas)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        );
        $kluc = str_repeat('a', 64);
        $vloz->execute([$kluc, 'tyzden', '2026-11-23', 'Ďurko Šťastný', '12.5', 340]);
        try {
            $vloz->execute([$kluc, 'tyzden', '2026-11-23', 'Ďurko', '1.0', 1]);
            self::fail('Duplicitný záznam za obdobie prešiel');
        } catch (PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
        self::assertSame('Ďurko Šťastný', $this->db->query('SELECT meno FROM vyz_zaznamy')->fetchColumn());

        // vyz_vyzva má len jeden riadok (id = 1)
        $this->expectException(PDOException::class);
        $this->db->exec("INSERT INTO vyz_vyzva (id, nazov, text, aktivna) VALUES (2, 'x', '', 0)");
    }

    public function testZmenenaMigraciaJeChyba(): void
    {
        $priecinok = $this->docasnyPriecinok(['0001_a.sql' => 'CREATE TABLE t_a (id INT) ENGINE=InnoDB;']);
        (new Migracie($this->db, $priecinok))->spusti();

        file_put_contents($priecinok . '/0001_a.sql', 'CREATE TABLE t_a (id BIGINT) ENGINE=InnoDB;');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('0001_a.sql sa po spustení zmenila');
        (new Migracie($this->db, $priecinok))->spusti();
    }

    public function testKonceRiadkovNemeniaKontrolnySucet(): void
    {
        $lf = "-- a\nCREATE TABLE t_d (id INT) ENGINE=InnoDB;\n";
        $crlf = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $lf);
        self::assertSame(Migracie::kontrolnySucet($lf), Migracie::kontrolnySucet($crlf));

        $priecinok = $this->docasnyPriecinok(['0001_d.sql' => $crlf]);
        (new Migracie($this->db, $priecinok))->spusti();
        file_put_contents($priecinok . '/0001_d.sql', $lf);
        self::assertSame([], (new Migracie($this->db, $priecinok))->spusti());
    }

    public function testChybnaMigraciaSaNezapise(): void
    {
        $priecinok = $this->docasnyPriecinok([
            '0001_dobra.sql' => "-- komentár; s bodkočiarkou\nCREATE TABLE t_b (id INT) ENGINE=InnoDB;\n",
            '0002_zla.sql' => "CREATE TABLE t_c (id INT) ENGINE=InnoDB;\nTOTO NIE JE SQL;\n",
        ]);
        try {
            (new Migracie($this->db, $priecinok))->spusti();
            self::fail('Chybná migrácia neskončila výnimkou');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('0002_zla.sql, príkaz 2', $e->getMessage());
        }
        $zapisane = $this->db->query('SELECT nazov FROM adm_migracie')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['0001_dobra.sql'], $zapisane);
    }

    public function testRozdeleniePrikazov(): void
    {
        $sql = "\xEF\xBB\xBF-- hlavička;\nCREATE TABLE a (x VARCHAR(5) DEFAULT 'a;b');\r\n\r\nINSERT INTO a VALUES ('c');  \n-- koniec";
        self::assertSame(
            ["CREATE TABLE a (x VARCHAR(5) DEFAULT 'a;b')", "INSERT INTO a VALUES ('c')"],
            Migracie::rozdel($sql)
        );
    }

    public function testNeplatnyNazovMigracie(): void
    {
        $priecinok = $this->docasnyPriecinok(['zla-migracia.sql' => 'SELECT 1;']);
        $this->expectException(RuntimeException::class);
        (new Migracie($this->db, $priecinok))->subory();
    }

    /** @return list<string> */
    private function tabulky(): array
    {
        $q = $this->db->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name');
        $q->execute([$this->nazovDb]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> */
    private function stlpce(string $tabulka): array
    {
        $q = $this->db->prepare(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position'
        );
        $q->execute([$this->nazovDb, $tabulka]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array{0:string, 1:string} */
    private function engineACollation(string $tabulka): array
    {
        $q = $this->db->prepare(
            'SELECT engine, table_collation FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $q->execute([$this->nazovDb, $tabulka]);
        $r = $q->fetch(PDO::FETCH_NUM);
        return [(string) $r[0], (string) $r[1]];
    }

    /** @param array<string, string> $subory */
    private function docasnyPriecinok(array $subory): string
    {
        $priecinok = sys_get_temp_dir() . '/cergovrun_migracie_' . bin2hex(random_bytes(6));
        mkdir($priecinok);
        foreach ($subory as $nazov => $obsah) {
            file_put_contents($priecinok . '/' . $nazov, $obsah);
        }
        $this->docasne[] = $priecinok;
        return $priecinok;
    }
}
