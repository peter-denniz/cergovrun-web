<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use DOMDocument;
use DOMElement;
use DomainException;
use RuntimeException;

/**
 * Trasa (body mapy a profilu v trate.json) zo súboru GPX. Port `nastroje/gpx_na_trate.py` (zdroj pravdy); výstup musí byť
 * rovnaký ako z Pythonu, preto sa dodržiava poradie operácií aj zaokrúhľovanie:
 *
 * - body: `trkpt` (ak žiadne nie sú, `rtept`) v poradí v súbore, každý musí mať `ele`; DOCTYPE/ENTITY sa odmietnu;
 * - kumulatívne km: haversine, R = 6371.0, bez zaokrúhľovania medzi krokmi (radiány ako Python: x * (pi / 180));
 * - redukcia: krok = max(1, intdiv(n, 160)), indexy 0, krok, 2·krok … < n a vždy posledný;
 * - bod [km (celé ako int), lat, lon, výška]: km na 3 a súradnice na 5 miest ako Python `round`, výška floor(ele + 0.5).
 *
 * Zaokrúhľovanie: Python `round(x, n)` zaokrúhľuje presnú binárnu hodnotu (polovica na párnu len pri presnej polovici),
 * PHP `round()` predzaokrúhľuje na 15 cifier a líši sa. PHP `sprintf('%.nF')` dáva presný rozvoj (zend_dtoa, režim 3),
 * teda to isté ako Python; hostiteľ, ktorý to nespĺňa, sa pozná podľa kontroly v pythonRound() a trať sa nevytvorí.
 * Nezhoda zostáva len v zápise čísel |x| < 1e-4 (Python 1e-05, PHP 1.0e-5), čo sa pri súradniciach na Slovensku nestane.
 */
final class GpxTrasa
{
    public const POLOMER_ZEME_KM = 6371.0;
    public const CIEL_BODOV = 160;
    public const PRESNOST_KM = 3;
    public const PRESNOST_SURADNIC = 5;

    private static ?bool $zaokruhlovanieOk = null;

    /**
     * Zredukovaná trasa [[km, lat, lon, výška], …] z textu GPX.
     * @return list<array{0:int|float, 1:float, 2:float, 3:int}>
     * @throws DomainException zlý alebo nebezpečný GPX (správa je po slovensky, pre používateľa)
     */
    public static function zXml(string $xml): array
    {
        return self::trasa(self::body($xml));
    }

    /**
     * Body (lat, lon, ele) z GPX.
     * @return list<array{0:float, 1:float, 2:float}>
     */
    public static function body(string $xml): array
    {
        if (str_contains($xml, "\x00") || str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            throw new DomainException('GPX v kódovaní UTF-16 nie je podporovaný.');
        }
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        if (!mb_check_encoding($xml, 'UTF-8')) {
            throw new DomainException('GPX nie je v kódovaní UTF-8.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new DomainException('GPX obsahuje DOCTYPE alebo ENTITY, takýto súbor sa nespracuje.');
        }
        $predtym = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $doc = new DOMDocument();
            $doc->resolveExternals = false;
            $doc->substituteEntities = false;
            if ($xml === '' || !$doc->loadXML($xml, LIBXML_NONET) || libxml_get_errors() !== []) {
                throw new DomainException('GPX nie je platný XML súbor.');
            }
            $koren = $doc->documentElement;
            if (!$koren instanceof DOMElement || $koren->localName !== 'gpx') {
                throw new DomainException('Koreňový prvok súboru nie je gpx.');
            }
            $prvky = self::prvky($doc, 'trkpt');
            if ($prvky === []) {
                $prvky = self::prvky($doc, 'rtept');
            }
            $body = [];
            foreach ($prvky as $i => $e) {
                $cislo = $i + 1;
                $lat = self::cislo($e->hasAttribute('lat') ? $e->getAttribute('lat') : null);
                $lon = self::cislo($e->hasAttribute('lon') ? $e->getAttribute('lon') : null);
                if ($lat === null || $lon === null) {
                    throw new DomainException("Bod č. {$cislo} nemá platnú zemepisnú šírku alebo dĺžku.");
                }
                $ele = null;
                foreach ($e->childNodes as $dieta) {
                    if ($dieta instanceof DOMElement && $dieta->localName === 'ele') {
                        $ele = $dieta;
                        break;
                    }
                }
                if ($ele === null || trim($ele->textContent) === '') {
                    throw new DomainException("Bod č. {$cislo} nemá výšku (ele), trať s profilom sa z takého súboru nedá vytvoriť.");
                }
                $v = self::cislo($ele->textContent);
                if ($v === null) {
                    throw new DomainException("Bod č. {$cislo} má neplatnú výšku (ele).");
                }
                if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                    throw new DomainException("Bod č. {$cislo} má súradnice mimo rozsahu.");
                }
                $body[] = [$lat, $lon, $v];
            }
            return $body;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($predtym);
        }
    }

    /**
     * Zredukovaná trasa z bodov (lat, lon, ele).
     * @param list<array{0:float, 1:float, 2:float}> $body
     * @return list<array{0:int|float, 1:float, 2:float, 3:int}>
     */
    public static function trasa(array $body, int $ciel = self::CIEL_BODOV): array
    {
        $n = count($body);
        if ($n < 2) {
            throw new DomainException('Trasa potrebuje aspoň 2 body.');
        }
        $krok = max(1, intdiv($n, $ciel));
        $indexy = range(0, $n - 1, $krok);
        if (end($indexy) !== $n - 1) {
            $indexy[] = $n - 1;
        }
        $kum = array_fill(0, $n, 0.0);
        for ($i = 1; $i < $n; $i++) {
            $kum[$i] = $kum[$i - 1] + self::haversineKm($body[$i - 1], $body[$i]);
        }
        $vysledok = [];
        foreach ($indexy as $i) {
            [$lat, $lon, $ele] = $body[$i];
            $km = $i === 0 ? 0 : self::pythonRound($kum[$i], self::PRESNOST_KM);
            if ($km == (int) $km) {
                $km = (int) $km; // celé km sa píšu bez ".0" (4, nie 4.0)
            }
            $vysledok[] = [$km, self::pythonRound($lat, self::PRESNOST_SURADNIC), self::pythonRound($lon, self::PRESNOST_SURADNIC),
                (int) floor($ele + 0.5)];
        }
        return $vysledok;
    }

    /**
     * Ako Python `round(x, n)`: správne zaokrúhlená presná hodnota doublu, polovica na párnu len pri presnej polovici.
     */
    public static function pythonRound(float $x, int $n): float
    {
        if (self::$zaokruhlovanieOk === null) {
            self::$zaokruhlovanieOk = sprintf('%.2F', 2.675) === '2.67' && sprintf('%.2F', 0.125) === '0.12'
                && sprintf('%.2F', 0.375) === '0.38' && sprintf('%.0F', 2.5) === '2';
        }
        if (!self::$zaokruhlovanieOk) {
            throw new RuntimeException('Tento PHP nezaokrúhľuje presne ako Python, trať sa nedá vytvoriť.');
        }
        if (!is_finite($x)) {
            return $x;
        }
        return (float) sprintf('%.' . $n . 'F', $x);
    }

    /**
     * Vzdialenosť dvoch bodov v km; poradie operácií ako v Pythone (math.radians je x * (pi / 180), nie deg2rad()).
     * @param array{0:float, 1:float, 2?:float} $a
     * @param array{0:float, 1:float, 2?:float} $b
     */
    public static function haversineKm(array $a, array $b, float $polomer = self::POLOMER_ZEME_KM): float
    {
        $naRadiany = M_PI / 180.0;
        $f1 = $a[0] * $naRadiany;
        $f2 = $b[0] * $naRadiany;
        $dl = ($b[1] - $a[1]) * $naRadiany;
        $h = sin(($f2 - $f1) / 2) ** 2 + cos($f1) * cos($f2) * sin($dl / 2) ** 2;
        return 2 * $polomer * asin(sqrt($h));
    }

    /** @return list<DOMElement> */
    private static function prvky(DOMDocument $doc, string $meno): array
    {
        $von = [];
        foreach ($doc->getElementsByTagNameNS('*', $meno) as $e) {
            $von[] = $e;
        }
        return $von;
    }

    /** Desatinné číslo ako Python float(): orezané medzery; nekonečno, NaN a iný zápis sú chyba (null). */
    private static function cislo(?string $text): ?float
    {
        if ($text === null) {
            return null;
        }
        $text = trim($text);
        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/D', $text) !== 1) {
            return null;
        }
        $v = (float) $text;
        return is_finite($v) ? $v : null;
    }
}
