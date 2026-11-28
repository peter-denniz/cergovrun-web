<?php
declare(strict_types=1);

namespace Cergovrun\Media;

use DOMDocument;
use DOMElement;
use DomainException;

/**
 * Odstráni osobné údaje z GPX pred uložením do knižnice médií (krok 6). Čistá funkcia bez súborov a DB.
 *
 * Princíp je zoznam povolených prvkov, nie zoznam zakázaných: z pôvodného súboru sa prenesie len trasa a výstup
 * sa postaví odznova. Zvyšok sa zahodí, teda aj všetky <time>, <extensions> (tep, kadencia, teplota, Garmin, Strava),
 * <metadata> (autor, e-mail, odkazy, popis, kľúčové slová), <desc>, <cmt>, <src>, <link>, <sym>, <type>
 * a pôvodný atribút creator (nahradí sa hodnotou CREATOR).
 *
 * Zostáva: trk/name, trk/trkseg/trkpt (lat, lon, ele), wpt (lat, lon, ele, name), rte/name, rte/rtept (lat, lon, ele).
 * Výstup je GPX 1.1 v UTF-8 s jedinou deklaráciou menného priestoru. Vstup môže byť aj GPX 1.0 alebo bez
 * menného priestoru; prvky z iných mien. priestorov sa ignorujú.
 * DOCTYPE/entity sa odmietnu (XXE), siete sa nikdy nepristupuje (LIBXML_NONET). Chyby = DomainException.
 */
final class GpxCistic
{
    public const NS = 'http://www.topografix.com/GPX/1/1';
    public const CREATOR = 'Cergovrun';
    public const SPRAVA = 'Povolené sú len súbory PDF a GPX.';

    private const VSTUPNE_NS = [self::NS, 'http://www.topografix.com/GPX/1/0', ''];
    private const MAX_NAZOV = 200;

    public static function vycisti(string $xml, int $maxBajtov = 20 * 1024 * 1024): string
    {
        if ($xml === '' || strlen($xml) > $maxBajtov) {
            throw new DomainException('GPX súbor je prázdny alebo príliš veľký.');
        }
        if (!mb_check_encoding($xml, 'UTF-8') || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new DomainException(self::SPRAVA);
        }
        $predtym = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $vstup = new DOMDocument();
            $vstup->resolveExternals = false;
            $vstup->substituteEntities = false;
            if (!$vstup->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS) || libxml_get_errors() !== []) {
                throw new DomainException(self::SPRAVA);
            }
            $koren = $vstup->documentElement;
            if ($vstup->doctype !== null || !$koren instanceof DOMElement || $koren->localName !== 'gpx'
                || !in_array((string) $koren->namespaceURI, self::VSTUPNE_NS, true)) {
                throw new DomainException(self::SPRAVA);
            }

            $vystup = new DOMDocument('1.0', 'UTF-8');
            $gpx = $vystup->createElementNS(self::NS, 'gpx');
            $gpx->setAttribute('version', '1.1');
            $gpx->setAttribute('creator', self::CREATOR);
            $vystup->appendChild($gpx);

            // poradie podľa schémy GPX 1.1: wpt*, rte*, trk*
            foreach (['wpt', 'rte', 'trk'] as $druh) {
                foreach (self::deti($koren, $druh) as $prvok) {
                    match ($druh) {
                        'wpt' => $gpx->appendChild(self::bod($vystup, $prvok, 'wpt', true)),
                        'rte' => $gpx->appendChild(self::trasa($vystup, $prvok, 'rte', 'rtept')),
                        'trk' => $gpx->appendChild(self::stopa($vystup, $prvok)),
                    };
                }
            }
            $text = $vystup->saveXML();
            if ($text === false) {
                throw new DomainException(self::SPRAVA);
            }
            return $text;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($predtym);
        }
    }

    /** @return list<DOMElement> priami potomkovia daného mena v povolených menných priestoroch */
    private static function deti(DOMElement $rodic, string $meno): array
    {
        $out = [];
        foreach ($rodic->childNodes as $d) {
            if ($d instanceof DOMElement && $d->localName === $meno && in_array((string) $d->namespaceURI, self::VSTUPNE_NS, true)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    private static function text(DOMElement $rodic, string $meno): ?string
    {
        $d = self::deti($rodic, $meno)[0] ?? null;
        return $d === null ? null : trim($d->textContent);
    }

    private static function suradnica(DOMElement $p, string $atribut, float $min, float $max): string
    {
        $h = trim($p->getAttribute($atribut));
        if (!is_numeric($h) || (float) $h < $min || (float) $h > $max) {
            throw new DomainException('GPX obsahuje bod s neplatnou súradnicou.');
        }
        return $h;
    }

    private static function bod(DOMDocument $d, DOMElement $z, string $meno, bool $sNazvom): DOMElement
    {
        $b = $d->createElementNS(self::NS, $meno);
        $b->setAttribute('lat', self::suradnica($z, 'lat', -90, 90));
        $b->setAttribute('lon', self::suradnica($z, 'lon', -180, 180));
        $ele = self::text($z, 'ele');
        if ($ele !== null && is_numeric($ele)) {
            $b->appendChild($d->createElementNS(self::NS, 'ele', $ele));
        }
        $nazov = $sNazvom ? self::text($z, 'name') : null;
        if ($nazov !== null && $nazov !== '') {
            $b->appendChild($d->createElementNS(self::NS, 'name', htmlspecialchars(mb_substr($nazov, 0, self::MAX_NAZOV), ENT_XML1 | ENT_QUOTES, 'UTF-8')));
        }
        return $b;
    }

    private static function nazov(DOMDocument $d, DOMElement $z, DOMElement $ciel): void
    {
        $nazov = self::text($z, 'name');
        if ($nazov !== null && $nazov !== '') {
            $ciel->appendChild($d->createElementNS(self::NS, 'name', htmlspecialchars(mb_substr($nazov, 0, self::MAX_NAZOV), ENT_XML1 | ENT_QUOTES, 'UTF-8')));
        }
    }

    private static function trasa(DOMDocument $d, DOMElement $z, string $meno, string $bod): DOMElement
    {
        $r = $d->createElementNS(self::NS, $meno);
        self::nazov($d, $z, $r);
        foreach (self::deti($z, $bod) as $p) {
            $r->appendChild(self::bod($d, $p, $bod, false));
        }
        return $r;
    }

    private static function stopa(DOMDocument $d, DOMElement $z): DOMElement
    {
        $t = $d->createElementNS(self::NS, 'trk');
        self::nazov($d, $z, $t);
        foreach (self::deti($z, 'trkseg') as $seg) {
            $s = $d->createElementNS(self::NS, 'trkseg');
            foreach (self::deti($seg, 'trkpt') as $p) {
                $s->appendChild(self::bod($d, $p, 'trkpt', false));
            }
            $t->appendChild($s);
        }
        return $t;
    }
}
