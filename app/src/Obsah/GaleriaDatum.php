<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Cergovrun\Media\Limity;
use DateTimeImmutable;

/**
 * Dátumy fotiek v galérii (krok 3 úprav po teste): určenie dátumu s náhradou, kontrola ručného dátumu,
 * filter podľa roka a zoradenie. Čisté funkcie bez DB, aby sa dali testovať a použiť v administrácii aj pri ukladaní.
 *
 * Dátum fotky sa určuje v tomto poradí:
 *  1. rucne    – dátum, ktorý zadal redaktor (pole datum_rucne vo formulári galérie),
 *  2. fotenie  – dátum odfotenia z knižnice fotiek (adm_media.datum_fotenia, z EXIF pri nahratí alebo upravený ručne),
 *  3. album    – dátum albumu (album.datum v galeria.json), ak ho redaktor zadal,
 *  4. nahratie – dátum nahratia fotky do knižnice (adm_media.nahrate),
 *  5. nič      – fotka z repa (galeria/*.jpg) bez dátumu.
 * Do galeria.json sa zapisuje výsledok (datum) a jeho zdroj (datum_zdroj); chýbajúce polia = správanie ako doteraz.
 */
final class GaleriaDatum
{
    /** Zdroj dátumu => popis pre redaktora. */
    public const ZDROJE = [
        'rucne' => 'zadané ručne',
        'fotenie' => 'z fotoaparátu',
        'album' => 'podľa dátumu albumu',
        'nahratie' => 'dátum nahratia',
    ];

    /**
     * Ručne zadaný deň: prázdny text = [null, null] (bez dátumu), inak „RRRR-MM-DD“ alebo „D. M. RRRR“.
     * Chyba, ak deň neexistuje, je pred rokom Limity::NAJSTARSI_ROK alebo je viac než deň v budúcnosti.
     * @return array{0: ?string, 1: ?string} [deň „RRRR-MM-DD“ alebo null, chyba alebo null]
     */
    public static function overDen(string $text, DateTimeImmutable $teraz): array
    {
        $text = trim($text);
        if ($text === '') {
            return [null, null];
        }
        $chyba = 'Dátum musí byť v tvare 24. 10. 2026 (alebo 2026-10-24), nie v budúcnosti a nie pred rokom ' . Limity::NAJSTARSI_ROK . '.';
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $text, $m) === 1) {
            [, $r, $mes, $d] = array_map('intval', $m);
        } elseif (preg_match('/^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})$/D', $text, $m) === 1) {
            [, $d, $mes, $r] = array_map('intval', $m);
        } else {
            return [null, $chyba];
        }
        if (!checkdate($mes, $d, $r) || $r < Limity::NAJSTARSI_ROK) {
            return [null, $chyba];
        }
        $den = sprintf('%04d-%02d-%02d', $r, $mes, $d);
        return $den > $teraz->modify('+1 day')->format('Y-m-d') ? [null, $chyba] : [$den, null];
    }

    /**
     * Výsledný dátum fotky podľa poradia v popise triedy. Každý vstup je „RRRR-MM-DD“ alebo „RRRR-MM-DD HH:MM:SS“ alebo null.
     * @return array{datum: ?string, zdroj: ?string}
     */
    public static function urci(?string $rucne, ?string $fotenie, ?string $album, ?string $nahrate): array
    {
        foreach (['rucne' => $rucne, 'fotenie' => $fotenie, 'album' => $album, 'nahratie' => $nahrate] as $zdroj => $datum) {
            if (is_string($datum) && self::platny($datum)) {
                return ['datum' => $datum, 'zdroj' => $zdroj];
            }
        }
        return ['datum' => null, 'zdroj' => null];
    }

    /** Má text tvar „RRRR-MM-DD“ (s časom alebo bez)? */
    public static function platny(string $datum): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/D', $datum) === 1
            && checkdate((int) substr($datum, 5, 2), (int) substr($datum, 8, 2), (int) substr($datum, 0, 4));
    }

    /** Rok z dátumu („2026“) alebo null. */
    public static function rok(?string $datum): ?string
    {
        return $datum !== null && self::platny($datum) ? substr($datum, 0, 4) : null;
    }

    /** Dátum na zobrazenie: „24. 10. 2026“, s časom len ak je známy a nie je polnoc („24. 10. 2026 14:03“). */
    public static function sk(string $datum): string
    {
        $cas = strlen($datum) > 10 ? substr($datum, 11, 5) : '';
        return (int) substr($datum, 8, 2) . '. ' . (int) substr($datum, 5, 2) . '. ' . substr($datum, 0, 4)
            . ($cas !== '' && $cas !== '00:00' ? ' ' . $cas : '');
    }

    /** Hodnota filtra roka z adresy: '' (všetky), 'bez' (bez dátumu) alebo štvorciferný rok; všetko ostatné = ''. */
    public static function filterRoka(string $v): string
    {
        return $v === 'bez' || preg_match('/^\d{4}$/D', $v) === 1 ? $v : '';
    }

    /** Hodnota zoradenia z adresy; neznáma hodnota = prvá z $povolene (predvolená). @param list<string> $povolene */
    public static function zoradenie(string $v, array $povolene): string
    {
        return in_array($v, $povolene, true) ? $v : $povolene[0];
    }

    /** Vyhovuje dátum filtru roka? ('' = všetko, 'bez' = len bez dátumu). */
    public static function vyhovuje(?string $datum, string $rok): bool
    {
        return match ($rok) {
            '' => true,
            'bez' => self::rok($datum) === null,
            default => self::rok($datum) === $rok,
        };
    }

    /**
     * Roky s počtom fotiek, od najnovšieho; 'bez' = počet fotiek bez dátumu (len ak nejaké sú).
     * @param list<?string> $datumy
     * @return array<string, int>
     */
    public static function roky(array $datumy): array
    {
        $roky = [];
        $bez = 0;
        foreach ($datumy as $d) {
            $r = self::rok($d);
            if ($r === null) {
                $bez++;
            } else {
                $roky[$r] = ($roky[$r] ?? 0) + 1;
            }
        }
        krsort($roky, SORT_STRING);
        return $bez > 0 ? $roky + ['bez' => $bez] : $roky;
    }

    /**
     * Poradie pozícií pre zoradenie: 'najnovsie' a 'najstarsie' podľa dátumu (rovnaký dátum = pôvodné poradie,
     * fotky bez dátumu vždy na konci v pôvodnom poradí), iné zoradenie ('vlastne', 'nahratie') = pôvodné poradie.
     * @param list<?string> $datumy dátumy v pôvodnom poradí
     * @return list<int> pozície z $datumy
     */
    public static function poradie(array $datumy, string $zoradenie): array
    {
        $pozicie = array_keys($datumy);
        if ($zoradenie !== 'najnovsie' && $zoradenie !== 'najstarsie') {
            return $pozicie;
        }
        $smer = $zoradenie === 'najnovsie' ? -1 : 1;
        usort($pozicie, static function (int $a, int $b) use ($datumy, $smer): int {
            $da = self::rok($datumy[$a]) === null ? null : $datumy[$a];
            $db = self::rok($datumy[$b]) === null ? null : $datumy[$b];
            if ($da === null || $db === null) {
                return [$da === null, $a] <=> [$db === null, $b];
            }
            return [$smer * strcmp($da, $db), $a] <=> [0, $b];
        });
        return $pozicie;
    }
}
