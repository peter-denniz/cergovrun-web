<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Obsah\Formatovac;
use Cergovrun\Obsah\GpxTrasa;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Trasa z GPX (port nastroje/gpx_na_trate.py): výstup musí byť znak po znaku taký, aký dal Python nástroj
 * (data/trate.json z gpx/hreben.gpx a gpx/umirak.gpx, fixture ukazka), vrátane zaokrúhľovania ako Python round().
 */
final class GpxTrasaTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        $this->repo = dirname(__DIR__, 2);
    }

    private function gpx(string $cesta): string
    {
        return (string) file_get_contents($this->repo . '/' . $cesta);
    }

    /** Riadok trasy v data/trate.json: ` "kluc": [[…]]` (bez čiarky na konci). */
    private static function riadokTrasy(string $kluc, array $body): string
    {
        return ' ' . json_encode($kluc) . ': ' . Formatovac::kompaktne($body);
    }

    // ---------------------------------------------------------------- pythonRound

    /** @return array<string, array{0:float, 1:int, 2:float}> */
    public static function hranicneHodnoty(): array
    {
        return [
            '2.675 je pod polovicou' => [2.675, 2, 2.67],
            '0.125 presná polovica, párna' => [0.125, 2, 0.12],
            '0.375 presná polovica, nepárna' => [0.375, 2, 0.38],
            '2.5 na celé' => [2.5, 0, 2.0],
            '3.5 na celé' => [3.5, 0, 4.0],
            '0.5 na celé' => [0.5, 0, 0.0],
            'záporná polovica' => [-0.125, 2, -0.12],
            'záporné 2.675' => [-2.675, 2, -2.67],
            '1.005 je pod polovicou' => [1.005, 2, 1.0],
            'hreben: PHP round() by dalo 20.95317' => [20.953165, 5, 20.95316],
            'hreben: PHP round() by dalo 49.20429' => [49.204285, 5, 49.20428],
            'celé km' => [4.0, 3, 4.0],
            'tesne pod polovicou km' => [1.2345, 3, 1.234],
            'nad polovicou km' => [1.2346, 3, 1.235],
            'záporná nula' => [-0.000001, 5, -0.0],
        ];
    }

    #[DataProvider('hranicneHodnoty')]
    public function testPythonRoundNaHranicnychHodnotach(float $x, int $n, float $ocakavane): void
    {
        $v = GpxTrasa::pythonRound($x, $n);
        self::assertSame(bin2hex(pack('E', $ocakavane)), bin2hex(pack('E', $v)), "round({$x}, {$n})");
    }

    // ---------------------------------------------------------------- referenčné trasy

    public function testHrebenAUmirakSuBajtovoRovnakeAkoVTrateJson(): void
    {
        $trate = (string) file_get_contents($this->repo . '/data/trate.json');
        foreach (['hreben', 'umirak'] as $kluc) {
            $body = GpxTrasa::zXml($this->gpx("gpx/{$kluc}.gpx"));
            self::assertStringContainsString(self::riadokTrasy($kluc, $body), $trate, "trasa {$kluc} sa líši od Pythonu");
        }
    }

    public function testCelyTrateJsonZGpxJeBajtovoRovnakyAkoDataTrateJson(): void
    {
        $povodny = (string) file_get_contents($this->repo . '/data/trate.json');
        $data = Formatovac::nacitaj($povodny);
        foreach (['hreben', 'umirak'] as $kluc) {
            $data[$kluc] = GpxTrasa::zXml($this->gpx("gpx/{$kluc}.gpx"));
        }
        self::assertSame($povodny, Formatovac::subor($data, Formatovac::TRATE));
    }

    public function testFixtureUkazka(): void
    {
        $ocakavane = rtrim((string) file_get_contents($this->repo . '/nastroje/fixtures/gpx/ukazka.trasa.json'), "\n");
        $body = GpxTrasa::zXml($this->gpx('nastroje/fixtures/gpx/ukazka.gpx'));
        self::assertCount(168, $body);
        self::assertSame($ocakavane, Formatovac::kompaktne($body));
    }

    public function testCeleKmSuIntAPrvyBodMaNulu(): void
    {
        $gpx = '<gpx><trk><trkseg><trkpt lat="49" lon="21"><ele>100.5</ele></trkpt><trkpt lat="49.5" lon="21"><ele>101.49</ele></trkpt></trkseg></trk></gpx>';
        $body = GpxTrasa::zXml($gpx);
        self::assertSame([0, 49.0, 21.0, 101], $body[0]);
        self::assertSame('[[0,49.0,21.0,101],[55.597,49.5,21.0,101]]', Formatovac::kompaktne($body));
        self::assertIsInt($body[0][0]);
        self::assertIsFloat($body[1][0]);
    }

    public function testRedukciaBodovKrokAPosledny(): void
    {
        $bodov = 500;
        $xml = '<gpx><trk><trkseg>';
        for ($i = 0; $i < $bodov; $i++) {
            $xml .= sprintf('<trkpt lat="%.5f" lon="21"><ele>%d</ele></trkpt>', 49 + $i / 1000, 500 + $i);
        }
        $body = GpxTrasa::zXml($xml . '</trkseg></trk></gpx>');
        // krok = 500 // 160 = 3: indexy 0, 3, … 498 a posledný 499
        self::assertCount(168, $body);
        self::assertSame(500, $body[0][3]);
        self::assertSame(503, $body[1][3]);
        self::assertSame(999, $body[167][3]);
    }

    public function testBezTrkptSaPouzijuRtept(): void
    {
        $gpx = '<gpx xmlns="http://www.topografix.com/GPX/1/1"><rte><rtept lat="49" lon="21"><ele>1</ele></rtept><rtept lat="49" lon="21.1"><ele>2</ele></rtept></rte></gpx>';
        self::assertCount(2, GpxTrasa::zXml($gpx));
    }

    // ---------------------------------------------------------------- chyby (slovenské hlásenia, nič sa nepadá)

    /** @return array<string, array{0:string, 1:string}> */
    public static function chybneGpx(): array
    {
        $dvaBody = static fn (string $druhy): string => '<gpx><trk><trkseg><trkpt lat="49" lon="21"><ele>1</ele></trkpt>' . $druhy . '</trkseg></trk></gpx>';
        return [
            'bez ele' => [$dvaBody('<trkpt lat="49.1" lon="21"/>'), 'výšku'],
            'prázdne ele' => [$dvaBody('<trkpt lat="49.1" lon="21"><ele> </ele></trkpt>'), 'výšku'],
            'zlé ele' => [$dvaBody('<trkpt lat="49.1" lon="21"><ele>abc</ele></trkpt>'), 'neplatnú výšku'],
            'nekonečné ele' => [$dvaBody('<trkpt lat="49.1" lon="21"><ele>1e999</ele></trkpt>'), 'neplatnú výšku'],
            'zlé lat' => [$dvaBody('<trkpt lat="x" lon="21"><ele>2</ele></trkpt>'), 'zemepisnú'],
            'chýba lon' => [$dvaBody('<trkpt lat="49.1"><ele>2</ele></trkpt>'), 'zemepisnú'],
            'čiarka v čísle' => [$dvaBody('<trkpt lat="49,1" lon="21"><ele>2</ele></trkpt>'), 'zemepisnú'],
            'mimo rozsahu' => [$dvaBody('<trkpt lat="91" lon="21"><ele>2</ele></trkpt>'), 'mimo rozsahu'],
            'jeden bod' => ['<gpx><trk><trkseg><trkpt lat="49" lon="21"><ele>1</ele></trkpt></trkseg></trk></gpx>', 'aspoň 2'],
            'žiadne body' => ['<gpx></gpx>', 'aspoň 2'],
            'iný koreň' => ['<kml><trkpt lat="49" lon="21"><ele>1</ele></trkpt></kml>', 'gpx'],
            'nie je XML' => ['<gpx><trk>', 'XML'],
            'prázdny súbor' => ['', 'XML'],
            'DOCTYPE' => ['<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY x SYSTEM "file:///etc/passwd">]><gpx>&x;</gpx>', 'DOCTYPE'],
            'UTF-16' => ["\xFF\xFE<\x00g\x00p\x00x\x00>\x00", 'UTF-16'],
            'zlé kódovanie' => ["<gpx><name>\xE9</name></gpx>", 'UTF-8'],
        ];
    }

    #[DataProvider('chybneGpx')]
    public function testChybnyGpxDaSlovenskuChybu(string $xml, string $obsahujeText): void
    {
        try {
            GpxTrasa::zXml($xml);
            self::fail('mala byť chyba');
        } catch (DomainException $e) {
            self::assertStringContainsString($obsahujeText, $e->getMessage());
        }
    }

    public function testBomNaZaciatkuSaPrijme(): void
    {
        $gpx = "\xEF\xBB\xBF" . '<gpx><trk><trkseg><trkpt lat="49" lon="21"><ele>1</ele></trkpt><trkpt lat="49.1" lon="21"><ele>2</ele></trkpt></trkseg></trk></gpx>';
        self::assertCount(2, GpxTrasa::zXml($gpx));
    }
}
