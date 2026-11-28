<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Obsah\Export;
use Cergovrun\Obsah\Formatovac;
use Cergovrun\Obsah\Import;
use Cergovrun\Obsah\Typy;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ObsahTest extends DbTestCase
{
    private string $dataDir;
    private string $vystup;
    /** @var list<string> */
    private array $docasne = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dataDir = dirname(__DIR__, 2) . '/data';
        $this->vystup = $this->novyPriecinok();
    }

    protected function tearDown(): void
    {
        foreach ($this->docasne as $priecinok) {
            foreach (glob($priecinok . '/*') ?: [] as $subor) {
                @unlink($subor);
            }
            @rmdir($priecinok);
        }
    }

    private function novyPriecinok(): string
    {
        $cesta = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cergovrun_obsah_' . bin2hex(random_bytes(6));
        mkdir($cesta);
        $this->docasne[] = $cesta;
        return $cesta;
    }

    /** Kópia data/*.json do dočasného priečinka, na úpravy v testoch (originál sa nikdy nemení). */
    private function kopiaDat(): string
    {
        $kopia = $this->novyPriecinok();
        foreach (array_keys(Typy::SUBORY) as $subor) {
            copy($this->dataDir . '/' . $subor, $kopia . '/' . $subor);
        }
        return $kopia;
    }

    /** @return array<string, array{string}> */
    public static function subory(): array
    {
        $r = [];
        foreach (array_keys(Typy::SUBORY) as $subor) {
            $r[$subor] = [$subor];
        }
        return $r;
    }

    #[DataProvider('subory')]
    public function testImportAExportDajuBajtovoIdentickySubor(string $subor): void
    {
        (new Import($this->db))->spusti($this->dataDir);
        (new Export($this->db))->spusti($this->vystup);

        $povodny = (string) file_get_contents($this->dataDir . '/' . $subor);
        $exportovany = (string) file_get_contents($this->vystup . '/' . $subor);
        $this->assertSame(strlen($povodny), strlen($exportovany), "{$subor}: dĺžka");
        $this->assertSame(sha1($povodny), sha1($exportovany), "{$subor}: obsah");
        $this->assertTrue($povodny === $exportovany);
    }

    public function testDruhyImportExportPoPrepiseJeStaleIdenticky(): void
    {
        $import = new Import($this->db);
        $import->spusti($this->dataDir);
        $export = new Export($this->db);
        $export->spusti($this->vystup);
        $import->spusti($this->vystup, true);
        $druhy = $this->novyPriecinok();
        $export->spusti($druhy);
        foreach (array_keys(Typy::SUBORY) as $subor) {
            $this->assertSame(
                file_get_contents($this->dataDir . '/' . $subor),
                file_get_contents($druhy . '/' . $subor),
                $subor
            );
        }
    }

    public function testImportZapiseOdvodeneStlpce(): void
    {
        $pocty = (new Import($this->db))->spusti($this->dataDir);
        $this->assertSame(['novinky.json' => 3, 'preteky.json' => 2, 'vybehy.json' => 3, 'klub.json' => 1, 'galeria.json' => 1, 'trate.json' => 2], $pocty);

        $pretek = $this->db->query("SELECT * FROM adm_obsah WHERE typ = 'pretek' AND kluc = 'hreben'")->fetch();
        $this->assertSame('hreben', $pretek['web']);
        $this->assertSame('zverejnene', $pretek['stav']);
        $this->assertSame(0, (int) $pretek['poradie']);
        $this->assertSame('2026-10-24', $pretek['datum']);
        $this->assertNull($pretek['data_en']);
        $this->assertSame('Beh hrebeňom Čergova', Formatovac::nacitaj($pretek['data'])['nazov']);

        $vybeh = $this->db->query("SELECT * FROM adm_obsah WHERE typ = 'vybeh' AND kluc = '2026-12-31-silvester'")->fetch();
        $this->assertSame('2026-12-31T10:00', $vybeh['datum']);
        $this->assertSame(1, (int) $vybeh['ukazka']);
        $this->assertSame('klub', $vybeh['web']);

        $clanok = $this->db->query("SELECT ukazka, poradie FROM adm_obsah WHERE typ = 'novinka' AND kluc = 'umirak-2026'")->fetch();
        $this->assertSame([0, 1], [(int) $clanok['ukazka'], (int) $clanok['poradie']]);

        $this->assertSame('umirak', $this->db->query("SELECT web FROM adm_obsah WHERE typ = 'trat' AND kluc = 'umirak'")->fetchColumn());
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM adm_nastavenia WHERE kluc = 'trate._popis'")->fetchColumn());
    }

    public function testImportOdmietnePrepisBezPrepinaca(): void
    {
        $import = new Import($this->db);
        $import->spusti($this->dataDir);
        $this->db->exec("UPDATE adm_obsah SET data = '{\"slug\":\"hreben\",\"nazov\":\"Upravené\"}' WHERE typ = 'pretek' AND kluc = 'hreben'");
        try {
            $import->spusti($this->dataDir);
            $this->fail('Import mal skončiť chybou');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('--prepis', $e->getMessage());
        }
        $this->assertStringContainsString('Upravené', (string) $this->db->query("SELECT data FROM adm_obsah WHERE typ = 'pretek' AND kluc = 'hreben'")->fetchColumn());
    }

    public function testChybaVJednomSuboreNezapiseNic(): void
    {
        $kopia = $this->kopiaDat();
        file_put_contents($kopia . '/trate.json', '{ nie json');
        try {
            (new Import($this->db))->spusti($kopia);
            $this->fail('Import mal skončiť chybou');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('trate.json', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn());
    }

    public function testChybaVDatachPoZapiseSaVrati(): void
    {
        $kopia = $this->kopiaDat();
        // vybehy.json sa spracúva po novinkách a pretekoch; opakovaný kľúč zhodí celý import
        file_put_contents($kopia . '/vybehy.json', '[{"id": "a"}, {"id": "A"}]');
        try {
            (new Import($this->db))->spusti($kopia);
            $this->fail('Import mal skončiť chybou');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('opakovaný kľúč', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM adm_obsah')->fetchColumn());

        file_put_contents($kopia . '/vybehy.json', '[{"nazov": "bez id"}]');
        $this->expectException(RuntimeException::class);
        (new Import($this->db))->spusti($kopia);
    }

    public function testKonceptSaNeexportujeAkoZverejneny(): void
    {
        (new Import($this->db))->spusti($this->dataDir);
        $this->db->exec("UPDATE adm_obsah SET stav = 'koncept' WHERE typ = 'novinka' AND kluc = 'spolocny-vybeh'");
        $export = new Export($this->db);

        $export->spusti($this->vystup);
        $this->assertCount(2, json_decode((string) file_get_contents($this->vystup . '/novinky.json'), true));

        $vsetko = $this->novyPriecinok();
        $export->spusti($vsetko, true);
        $this->assertSame(
            file_get_contents($this->dataDir . '/novinky.json'),
            file_get_contents($vsetko . '/novinky.json')
        );
    }

    public function testExportPoradiePodlaPoradiaNieIdAPrazdnyTypDaPrazdnePole(): void
    {
        (new Import($this->db))->spusti($this->dataDir);
        $this->db->exec("UPDATE adm_obsah SET poradie = 5 WHERE typ = 'vybeh' AND kluc = '2026-11-07-mincol'");
        $this->db->exec("DELETE FROM adm_obsah WHERE typ = 'novinka'");
        $this->db->exec("DELETE FROM adm_obsah WHERE typ = 'klub'");
        $vysledok = (new Export($this->db))->spusti($this->vystup);

        $vybehy = json_decode((string) file_get_contents($this->vystup . '/vybehy.json'), true);
        $this->assertSame('2026-11-07-mincol', $vybehy[2]['id']);
        $this->assertSame("[]\n", file_get_contents($this->vystup . '/novinky.json'));
        $this->assertNull($vysledok['klub.json']);
        $this->assertFileDoesNotExist($this->vystup . '/klub.json');
    }

    public function testExportNezanechaDocasneSubory(): void
    {
        (new Import($this->db))->spusti($this->dataDir);
        (new Export($this->db))->spusti($this->vystup);
        $this->assertSame([], glob($this->vystup . '/*.tmp'));
        $this->assertCount(6, glob($this->vystup . '/*.json'));
    }

    public function testFormatovacRozlozenia(): void
    {
        $this->assertSame("[]\n", Formatovac::subor([], Formatovac::ENTITY));
        $this->assertSame("[\n {\"a\": 1, \"b\": [1, 2.5, null], \"c\": {\"d\": true}}\n]\n", Formatovac::subor([['a' => 1, 'b' => [1, 2.5, null], 'c' => ['d' => true]]], Formatovac::RIADKY));
        $this->assertSame(
            "[\n {\n  \"a\": 1,\n  \"l\": [\n   {\"x\": \"č/ů\"}\n  ]\n }\n]\n",
            Formatovac::subor([['a' => 1, 'l' => [['x' => 'č/ů']]]], Formatovac::ENTITY)
        );
        $this->assertSame("{\n \"_popis\": \"č\",\n \"t\": [[0,1.5,2],[3,4.25,5]]\n}\n", Formatovac::subor(['_popis' => 'č', 't' => [[0, 1.5, 2], [3, 4.25, 5]]], Formatovac::TRATE));
        // desatinné nuly a lomky sa zachovajú, Unicode sa neescapuje
        $this->assertSame("{\n \"a\": [1.0, \"x/y\\n\", \"€\"]\n}\n", Formatovac::subor(['a' => [1.0, "x/y\n", '€']], Formatovac::OBJEKT));
    }
}
