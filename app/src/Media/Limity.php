<?php
declare(strict_types=1);

namespace Cergovrun\Media;

use DateTimeImmutable;

/**
 * Limity nahrávania a dátum fotenia. Limity PHP (upload_max_filesize, post_max_size) sa čítajú z ini, takže správy
 * hovoria o skutočnom limite servera (na Websupporte sa môže líšiť od lokálneho). Bez DB a bez $_FILES.
 */
final class Limity
{
    /** Najstarší dátum fotenia, ktorý server prijme (fotoaparáty bez nastavených hodín dávajú 1970 alebo 2000). */
    public const NAJSTARSI_ROK = 1990;

    /** Dĺžka najdlhšej strany, na ktorú prehliadač fotku zmenší pred odoslaním. */
    public const CIEL_STRANA = 2500;

    /** "8M", "2G", "512K", "1048576", "-1" → bajty (-1 a 0 = bez limitu = PHP_INT_MAX). */
    public static function bajty(string $ini): int
    {
        $ini = trim($ini);
        if ($ini === '' || $ini === '-1' || $ini === '0') {
            return PHP_INT_MAX;
        }
        $n = (int) $ini;
        return $n * match (strtolower(substr($ini, -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
    }

    /** Najväčšia fotka, ktorú server prijme: najmenšie z limitu súboru PHP, limitu celého POST a vlastného limitu. */
    public static function najvacsiaFotka(int $vlastny, ?string $uploadMax = null, ?string $postMax = null): int
    {
        return min($vlastny, self::bajty($uploadMax ?? (string) ini_get('upload_max_filesize')),
            self::bajty($postMax ?? (string) ini_get('post_max_size')));
    }

    public static function naraz(?string $postMax = null): int
    {
        return self::bajty($postMax ?? (string) ini_get('post_max_size'));
    }

    /** 2097152 → "2 MB", 1572864 → "1,5 MB"; menej ako 1 MB v KB. */
    public static function mb(int $bajty): string
    {
        if ($bajty >= PHP_INT_MAX) {
            return 'bez limitu';
        }
        if ($bajty < 1024 * 1024) {
            return max(1, (int) round($bajty / 1024)) . ' KB';
        }
        $mb = round($bajty / (1024 * 1024), 1);
        return str_replace('.', ',', rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.')) . ' MB';
    }

    /** Správa pri chybe nahratia súboru zo $_FILES (kódy UPLOAD_ERR_*); null = bez chyby. */
    public static function chybaNahratia(int $kod, ?string $uploadMax = null): ?string
    {
        $limit = self::mb(self::bajty($uploadMax ?? (string) ini_get('upload_max_filesize')));
        return match ($kod) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Súbor je väčší, než server prijme (najviac ' . $limit
                . ' na súbor). Zmenšite fotku (napr. na šírku 2500 px) alebo ju nahrajte znova z administrácie v novšom prehliadači.',
            UPLOAD_ERR_PARTIAL => 'Súbor sa nenahral celý, skúste to znova.',
            UPLOAD_ERR_NO_FILE => 'Nebol vybraný žiadny súbor.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Server nemá kam súbor uložiť (dočasný priečinok). Kontaktujte správcu.',
            default => 'Nahratie zlyhalo na serveri.',
        };
    }

    /**
     * Správa, keď POST presiahol post_max_size a PHP zahodilo celé telo ($_POST aj $_FILES prázdne).
     * @param int $dlzka hlavička Content-Length
     */
    public static function spravaPrekrocenia(int $dlzka, ?string $postMax = null): string
    {
        $limit = self::naraz($postMax ?? (string) ini_get('post_max_size'));
        return 'Odoslané fotky majú spolu ' . self::mb($dlzka) . ', ale server prijme naraz najviac ' . self::mb($limit)
            . '. Nahrajte menej fotiek naraz alebo menšie fotky (administrácia ich v novšom prehliadači zmenší sama).';
    }

    /**
     * Dátum fotenia od prehliadača alebo z EXIF → "Y-m-d H:i:s" alebo null (prázdny, zlý formát, mimo rozsahu).
     * Prijíma "2026-08-15 14:03:22" aj "2026-08-15T14:03:22" a EXIF "2026:08:15 14:03:22". Nesmie byť v budúcnosti
     * (najviac 1 deň po aktuálnom čase kvôli časovým pásmam) ani pred rokom NAJSTARSI_ROK.
     */
    public static function overDatum(string $text, DateTimeImmutable $teraz): ?string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4})[-:](\d{2})[-:](\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/D', $text, $m) !== 1) {
            return null;
        }
        [, $r, $mes, $d, $h, $min, $s] = array_map('intval', $m);
        if (!checkdate($mes, $d, $r) || $h > 23 || $min > 59 || $s > 59 || $r < self::NAJSTARSI_ROK) {
            return null;
        }
        $datum = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $r, $mes, $d, $h, $min, $s);
        $hranica = $teraz->modify('+1 day')->format('Y-m-d H:i:s');
        return $datum > $hranica ? null : $datum;
    }
}
