<?php
declare(strict_types=1);

namespace Cergovrun\Testy;

use Cergovrun\Media\GpxCistic;
use Cergovrun\Media\Spracovanie;
use DOMDocument;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Odstránenie osobných údajov z GPX pred uložením do knižnice (čistá funkcia, bez DB). */
final class GpxCisticTest extends TestCase
{
    private static function strava(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/strava-export.gpx');
    }

    /** @return list<array{string,string,string}> [lat, lon, ele] všetkých trkpt */
    private static function body(string $xml): array
    {
        $d = new DOMDocument();
        $d->loadXML($xml);
        $out = [];
        foreach ($d->getElementsByTagNameNS(GpxCistic::NS, 'trkpt') as $p) {
            $e = $p->getElementsByTagNameNS(GpxCistic::NS, 'ele')->item(0);
            $out[] = [$p->getAttribute('lat'), $p->getAttribute('lon'), $e?->textContent ?? ''];
        }
        return $out;
    }

    public function testStravaExportBezOsobnychUdajov(): void
    {
        $vstup = self::strava();
        $v = GpxCistic::vycisti($vstup);

        foreach (['time', 'hr', 'cad', 'atemp', 'extensions', 'TrackPointExtension', 'author', 'email', 'metadata', 'desc', 'cmt', 'src',
            'keywords', 'link', 'sym', 'StravaGPX', 'Strava', 'Garmin', 'garmin', 'Jozef', 'xsi', 'gpxtpx', '2026-06-14'] as $zakazane) {
            self::assertStringNotContainsString($zakazane, $v, $zakazane);
        }
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $v);
        self::assertSame(1, substr_count($v, 'xmlns'), 'jediná deklarácia menného priestoru');

        $d = new DOMDocument();
        self::assertTrue($d->loadXML($v));
        self::assertSame(GpxCistic::NS, $d->documentElement->namespaceURI);
        self::assertSame('1.1', $d->documentElement->getAttribute('version'));
        self::assertSame(GpxCistic::CREATOR, $d->documentElement->getAttribute('creator'));

        self::assertSame(self::body($vstup), self::body($v));
        self::assertCount(4, self::body($v));
        self::assertSame(['49.0100', '21.1900', '520.2'], self::body($v)[0]);
        self::assertSame('Čergov rýchlo', $d->getElementsByTagNameNS(GpxCistic::NS, 'trk')->item(0)->getElementsByTagNameNS(GpxCistic::NS, 'name')->item(0)->textContent);
        // bod záujmu: súradnice, výška a názov zostávajú
        $w = $d->getElementsByTagNameNS(GpxCistic::NS, 'wpt')->item(0);
        self::assertSame('49.0412', $w->getAttribute('lat'));
        self::assertStringContainsString('Vrchol Čergova', $w->textContent);
        self::assertStringNotContainsString('rekord', $v);
    }

    public function testPoVycisteniSaNemeni(): void
    {
        $raz = GpxCistic::vycisti(self::strava());
        self::assertSame($raz, GpxCistic::vycisti($raz));
    }

    public function testBezVyskyAGpx10AGpxBezMennehoPriestoru(): void
    {
        $bez = '<gpx version="1.1"><trk><trkseg><trkpt lat="49.1" lon="21.1"/><trkpt lat="49.2" lon="21.2"/></trkseg></trk></gpx>';
        self::assertSame([['49.1', '21.1', ''], ['49.2', '21.2', '']], self::body(GpxCistic::vycisti($bez)));

        $v10 = '<gpx version="1.0" creator="x" xmlns="http://www.topografix.com/GPX/1/0"><time>2020-01-01T00:00:00Z</time>'
            . '<rte><name>Trasa &amp; spät</name><rtept lat="49.1" lon="21.1"><ele>900</ele><time>2020-01-01T00:00:00Z</time></rtept></rte></gpx>';
        $v = GpxCistic::vycisti($v10);
        self::assertStringContainsString('<rte><name>Trasa &amp; spät</name><rtept lat="49.1" lon="21.1"><ele>900</ele></rtept></rte>', $v);
        self::assertStringNotContainsString('time', $v);
        self::assertStringContainsString('xmlns="' . GpxCistic::NS . '"', $v);
    }

    public function testXxeAExterneEntityOdmietnute(): void
    {
        $zle = [
            '<?xml version="1.0"?><!DOCTYPE gpx [<!ENTITY x SYSTEM "file:///etc/passwd">]><gpx><trk><name>&x;</name></trk></gpx>',
            '<?xml version="1.0"?><!DOCTYPE gpx SYSTEM "http://example.invalid/x.dtd"><gpx/>',
            '<?xml version="1.0"?><!doctype gpx [<!entity % p SYSTEM "http://example.invalid/p">%p;]><gpx/>',
        ];
        foreach ($zle as $x) {
            try {
                GpxCistic::vycisti($x);
                self::fail('XXE má byť odmietnuté');
            } catch (DomainException $e) {
                self::assertSame(GpxCistic::SPRAVA, $e->getMessage());
            }
        }
    }

    public function testNeplatneXmlAIneKorenyOdmietnute(): void
    {
        foreach (['<gpx><trk>', 'nie xml', '<kml/>', '<?xml version="1.0"?><gpx xmlns="http://example.invalid/iny"/>', "<gpx>\xff\xfe</gpx>",
            '<gpx><trk><trkseg><trkpt lat="abc" lon="21"/></trkseg></trk></gpx>'] as $x) {
            try {
                GpxCistic::vycisti($x);
                self::fail('má byť odmietnuté: ' . $x);
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(DomainException::class);
        GpxCistic::vycisti(self::strava(), 100);
    }

    public function testSpracovanieUkladaVycistenySubor(): void
    {
        $tmp = sys_get_temp_dir() . '/cergovrun-gpx-test-' . bin2hex(random_bytes(4));
        mkdir($tmp . '/ciel', 0777, true);
        file_put_contents($tmp . '/vstup.gpx', self::strava());
        try {
            $v = (new Spracovanie())->subor($tmp . '/vstup.gpx', $tmp . '/ciel', 'trat-1');
            $ulozene = (string) file_get_contents($tmp . '/ciel/' . $v['subor']);
            self::assertSame('gpx', $v['pripona']);
            self::assertSame(strlen($ulozene), $v['velkost']);
            self::assertSame(GpxCistic::vycisti(self::strava()), $ulozene);
            self::assertStringNotContainsString('<time>', $ulozene);
        } finally {
            foreach (glob($tmp . '/ciel/{,.}*', GLOB_BRACE) ?: [] as $f) {
                is_file($f) && unlink($f);
            }
            @unlink($tmp . '/vstup.gpx');
            @rmdir($tmp . '/ciel');
            @rmdir($tmp);
        }
    }
}
