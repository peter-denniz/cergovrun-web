<?php
declare(strict_types=1);

namespace Cergovrun\Media;

use DomainException;
use finfo;
use GdImage;
use RuntimeException;
use XMLReader;

/**
 * Kontrola a spracovanie nahratých súborov (krok 6). Bez DB a bez $_FILES: dostane cestu k dočasnému súboru.
 *
 * Fotka: typ podľa obsahu (getimagesize + finfo, nie podľa prípony), len JPEG/PNG/WebP, limit bajtov aj pixelov
 * (kontroluje sa z hlavičky PRED dekódovaním = ochrana pred dekompresnou bombou), otočenie podľa EXIF Orientation,
 * potom nové zakódovanie cez GD do variantov podľa Rozmery::varianty. GD nezapisuje EXIF ani iné metadáta,
 * preto varianty nemajú GPS ani údaje o fotoaparáte. Originál sa neukladá.
 * Súbor na stiahnutie: PDF (finfo + %PDF-) alebo GPX (XML bez DOCTYPE, koreň <gpx>). PDF sa uloží bez úprav, GPX vyčistený
 * od osobných údajov (GpxCistic: čas, tep, autor, zariadenie).
 * Chyby pre používateľa = DomainException.
 */
final class Spracovanie
{
    /** IMAGETYPE => [MIME, prípona] */
    public const TYPY_FOTIEK = [
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    public const SIRKY = [480, 960, 1920];

    /** Menné priestory, v ktorých prehliadač spúšťa skripty aj v XML dokumente (GPX ich nesmie mať). */
    public const NEBEZPECNE_NS = ['http://www.w3.org/1999/xhtml', 'http://www.w3.org/2000/svg', 'http://www.mozilla.org/keymaster/gatekeeper/there.is.only.xul'];

    public function __construct(
        public readonly int $maxBajtovFotky = 20 * 1024 * 1024,
        public readonly int $maxPixelov = 40_000_000,
        public readonly int $maxStrana = 12_000,
        public readonly int $maxBajtovSuboru = 20 * 1024 * 1024,
    ) {
    }

    /**
     * Overí fotku a zapíše varianty <priečinok>/<nazov>-<šírka>.<prípona>.
     * @return array{typ:string, pripona:string, sirka:int, vyska:int, velkost:int, varianty:list<array{0:int,1:int,2:string}>}
     */
    public function fotka(string $vstup, string $priecinok, string $nazov): array
    {
        self::overNazov($nazov);
        $bajty = is_file($vstup) ? (int) filesize($vstup) : 0;
        if ($bajty <= 0) {
            throw new DomainException('Súbor je prázdny alebo sa nenahral.');
        }
        if ($bajty > $this->maxBajtovFotky) {
            throw new DomainException('Fotka je príliš veľká (najviac ' . Limity::mb($this->maxBajtovFotky) . ').');
        }
        $info = @getimagesize($vstup);
        if ($info === false || !isset(self::TYPY_FOTIEK[$info[2]])) {
            throw new DomainException('Súbor nie je fotka vo formáte JPEG, PNG alebo WebP.');
        }
        [$mime, $pripona] = self::TYPY_FOTIEK[$info[2]];
        if ((new finfo(FILEINFO_MIME_TYPE))->file($vstup) !== $mime) {
            throw new DomainException('Obsah súboru nezodpovedá formátu fotky.');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1 || $w > $this->maxStrana || $h > $this->maxStrana || $w * $h > $this->maxPixelov) {
            throw new DomainException('Fotka má príliš veľké rozmery (najviac ' . intdiv($this->maxPixelov, 1_000_000)
                . ' Mpx a ' . $this->maxStrana . ' px na stranu).');
        }

        $orientacia = $info[2] === IMAGETYPE_JPEG ? self::orientacia($vstup) : 1;
        self::pamat($w, $h);
        $obr = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($vstup),
            IMAGETYPE_PNG => @imagecreatefrompng($vstup),
            IMAGETYPE_WEBP => @imagecreatefromwebp($vstup),
        };
        if (!$obr instanceof GdImage) {
            throw new DomainException('Fotku sa nepodarilo prečítať (poškodený alebo nepodporovaný súbor).');
        }
        if (!imageistruecolor($obr)) {
            imagepalettetotruecolor($obr);
        }
        $obr = self::otoc($obr, $orientacia);
        [$w, $h] = [imagesx($obr), imagesy($obr)];

        $varianty = [];
        $zapisane = [];
        try {
            foreach (Rozmery::varianty($w, $h, self::SIRKY) as [$vw, $vh]) {
                $subor = $nazov . '-' . $vw . '.' . $pripona;
                $ciel = imagecreatetruecolor($vw, $vh);
                if ($pripona !== 'jpg') {
                    imagealphablending($ciel, false);
                    imagesavealpha($ciel, true);
                    imagefill($ciel, 0, 0, imagecolorallocatealpha($ciel, 0, 0, 0, 127));
                }
                imagecopyresampled($ciel, $obr, 0, 0, 0, 0, $vw, $vh, $w, $h);
                $zapisane[] = $cesta = $priecinok . '/' . $subor;
                self::zapisObrazok($ciel, $pripona, $cesta);
                $varianty[] = [$vw, $vh, $subor];
            }
        } catch (\Throwable $e) {
            foreach ($zapisane as $z) {
                @unlink($z);
            }
            throw $e;
        }
        return ['typ' => $mime, 'pripona' => $pripona, 'sirka' => $w, 'vyska' => $h, 'velkost' => $bajty, 'varianty' => $varianty];
    }

    /**
     * Overí PDF alebo GPX a uloží ho (GPX vyčistený od osobných údajov) do <priečinok>/<nazov>.<prípona>.
     * @return array{typ:string, pripona:string, velkost:int, subor:string}
     */
    public function subor(string $vstup, string $priecinok, string $nazov): array
    {
        self::overNazov($nazov);
        $bajty = is_file($vstup) ? (int) filesize($vstup) : 0;
        if ($bajty <= 0) {
            throw new DomainException('Súbor je prázdny alebo sa nenahral.');
        }
        if ($bajty > $this->maxBajtovSuboru) {
            throw new DomainException('Súbor je príliš veľký (najviac ' . intdiv($this->maxBajtovSuboru, 1024 * 1024) . ' MB).');
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($vstup);
        $zaciatok = (string) file_get_contents($vstup, false, null, 0, 1024);
        if ($mime === 'application/pdf' && str_starts_with($zaciatok, '%PDF-')) {
            [$typ, $pripona] = ['application/pdf', 'pdf'];
        } elseif (in_array($mime, ['text/xml', 'application/xml', 'text/plain', 'application/gpx+xml'], true) && self::jeGpx($vstup)) {
            [$typ, $pripona] = ['application/gpx+xml', 'gpx'];
        } else {
            throw new DomainException('Povolené sú len súbory PDF a GPX.');
        }
        $subor = $nazov . '.' . $pripona;
        $docasny = $priecinok . '/.' . $subor . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($pripona === 'gpx') {
            // osobné údaje (čas, tep, autor, zariadenie) sa odstránia pred uložením; ukladá sa vyčistená kópia
            $cisty = GpxCistic::vycisti((string) file_get_contents($vstup), $this->maxBajtovSuboru);
            $bajty = strlen($cisty);
            $ok = file_put_contents($docasny, $cisty) === $bajty && rename($docasny, $priecinok . '/' . $subor);
        } else {
            $ok = copy($vstup, $docasny) && rename($docasny, $priecinok . '/' . $subor);
        }
        if (!$ok) {
            @unlink($docasny);
            throw new RuntimeException('Uloženie súboru zlyhalo');
        }
        return ['typ' => $typ, 'pripona' => $pripona, 'velkost' => $bajty, 'subor' => $subor];
    }

    /** EXIF Orientation (1–8) z JPEG; bez rozšírenia exif alebo bez značky = 1. */
    public static function orientacia(string $subor): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($subor, 'IFD0');
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    /** EXIF DateTimeOriginal (potom Digitized, DateTime) z JPEG ako text "RRRR:MM:DD HH:MM:SS"; inak prázdny reťazec. */
    public static function datumZExif(string $subor): string
    {
        if (!function_exists('exif_read_data') || !is_file($subor)) {
            return '';
        }
        $exif = @exif_read_data($subor, 'EXIF');
        if (!is_array($exif)) {
            return '';
        }
        foreach (['DateTimeOriginal', 'DateTimeDigitized', 'DateTime'] as $k) {
            if (isset($exif[$k]) && is_string($exif[$k]) && trim($exif[$k]) !== '') {
                return $exif[$k];
            }
        }
        return '';
    }

    /** Otočí a zrkadlí obrázok tak, aby sedel s EXIF orientáciou (imagerotate otáča proti smeru hodín). */
    public static function otoc(GdImage $obr, int $orientacia): GdImage
    {
        $rotuj = static function (GdImage $o, int $uhol): GdImage {
            $novy = imagerotate($o, $uhol, 0);
            if (!$novy instanceof GdImage) {
                throw new RuntimeException('Otočenie fotky zlyhalo');
            }
            return $novy;
        };
        switch ($orientacia) {
            case 2: imageflip($obr, IMG_FLIP_HORIZONTAL); return $obr;
            case 3: return $rotuj($obr, 180);
            case 4: imageflip($obr, IMG_FLIP_VERTICAL); return $obr;
            case 5: $obr = $rotuj($obr, 270); imageflip($obr, IMG_FLIP_HORIZONTAL); return $obr;
            case 6: return $rotuj($obr, 270);
            case 7: $obr = $rotuj($obr, 90); imageflip($obr, IMG_FLIP_HORIZONTAL); return $obr;
            case 8: return $rotuj($obr, 90);
            default: return $obr;
        }
    }

    private static function zapisObrazok(GdImage $obr, string $pripona, string $cesta): void
    {
        $docasny = dirname($cesta) . '/.' . basename($cesta) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($pripona === 'jpg') {
            imageinterlace($obr, true);
        }
        $ok = match ($pripona) {
            'jpg' => imagejpeg($obr, $docasny, 82),
            'png' => imagepng($obr, $docasny, 6),
            'webp' => imagewebp($obr, $docasny, 80),
        };
        if (!$ok || !rename($docasny, $cesta)) {
            @unlink($docasny);
            throw new RuntimeException('Zápis variantu fotky zlyhal');
        }
    }

    /** GD potrebuje ~5 B na pixel pre zdroj aj otočenú kópiu; pamäť sa len zvýši, nikdy nezníži. */
    private static function pamat(int $w, int $h): void
    {
        $treba = $w * $h * 10 + 1920 * 1920 * 5 + 64 * 1024 * 1024;
        $limit = (string) ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }
        $jednotka = strtolower(substr($limit, -1));
        $bajty = (int) $limit * match ($jednotka) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
        if ($bajty < $treba && ini_set('memory_limit', (string) (int) ceil($treba / (1 << 20)) . 'M') === false) {
            // bez dostatku pamäte by GD skončil fatálnou chybou, ktorá sa nedá zachytiť
            throw new DomainException('Fotka je na tento server príliš veľká (rozmery). Zmenšite ju pred nahratím.');
        }
    }

    /** GPX: XML bez DOCTYPE (žiadne entity ani externé odkazy), koreňový prvok gpx. */
    private static function jeGpx(string $subor): bool
    {
        $text = (string) file_get_contents($subor);
        if (!mb_check_encoding($text, 'UTF-8') || stripos($text, '<!DOCTYPE') !== false || stripos($text, '<!ENTITY') !== false) {
            return false;
        }
        $predtym = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $r = XMLReader::XML($text, 'UTF-8', LIBXML_NONET);
            if (!$r instanceof XMLReader) {
                return false;
            }
            $koren = null;
            while ($r->read()) {
                if ($r->nodeType === XMLReader::PI) {
                    return false; // xml-stylesheet (XSLT) by z GPX v prehliadači urobil stránku
                }
                if ($r->nodeType === XMLReader::ELEMENT) {
                    $koren ??= $r->localName;
                    // XML sa v prehliadači zobrazí ako dokument: skript v mennom priestore XHTML/SVG by sa spustil
                    if (in_array($r->namespaceURI, self::NEBEZPECNE_NS, true) || strtolower($r->localName) === 'script') {
                        return false;
                    }
                }
            }
            $r->close();
            return $koren === 'gpx' && libxml_get_errors() === [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($predtym);
        }
    }

    private static function overNazov(string $nazov): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,90}$/D', $nazov)) {
            throw new RuntimeException('Neplatné meno súboru');
        }
    }
}
