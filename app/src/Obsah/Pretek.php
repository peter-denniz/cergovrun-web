<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use DateTimeImmutable;

/**
 * Pretek (jeden objekt z data/preteky.json) ↔ formulár administrácie, plus anglická časť (`data_en`, krok 7).
 *
 * Pravidlá:
 * - Úprava vychádza z uloženého objektu: poradie kľúčov, `slug`, `hlavny`, `logo`, `trasa`, `karta` a `body_na_mape`
 *   (tie sa vo formulári neupravujú) ostanú nezmenené, prepíšu sa len známe polia. Nezmenený formulár dá bajtovo
 *   rovnaký objekt.
 * - pretek.js vkladá väčšinu textov do stránky ako HTML bez escapovania, preto sa vo všetkých textových poliach
 *   (SK aj EN) odmietnu znaky < > a HTML entity (samotné & je v poriadku). Adresy smú byť len http(s)://, GPX aj súbor
 *   z knižnice (`media/subory/…`), ktorý pretek.js prevedie na adresu webu klubu.
 * - Zoznamy (čísla, občerstvovačky, …) sa čítajú z poľa riadkov `zoznam[i][pole]`; celkom prázdny riadok sa zahodí.
 *   Anglické texty riadku ležia vo formulári vedľa slovenských (`pole_en`), takže zmena poradia ani zmazanie riadku
 *   ich nerozhodí. EN objekt má rovnaký tvar ako SK, ale len s anglickými poľami; prázdne pole = použije sa SK text
 *   (zlúčenie robí Preklad).
 */
final class Pretek
{
    public const MAX_RIADKOV = 60;

    /** Textové polia: kľúč => [najviac znakov, povinné]. */
    public const TEXTY = [
        'nazov' => [160, true], 'podnadpis' => [160, false], 'popis' => [600, false], 'stav' => [400, false],
        'mesiac' => [40, false], 'miesto' => [160, false], 'liga' => [120, false], 'start' => [160, false], 'ciel' => [160, false],
    ];

    /** Adresy: kľúč => môže byť aj súbor z knižnice (media/subory/…). */
    public const ADRESY = ['registracia' => false, 'gpx' => true];

    /** Anglické skalárne polia (poradie v objekte). */
    public const EN_TEXTY = ['nazov', 'podnadpis', 'popis', 'stav', 'start', 'ciel'];

    /**
     * Zoznamy: názov => [pole => [druh, najviac], …]. Druh: t = text, km = kilometre (číslo), i = celé číslo,
     * d = dátum, u = adresa (http/https alebo prázdna).
     */
    public const ZOZNAMY = [
        'cisla' => ['hodnota' => ['t', 40], 'popis' => ['t', 80]],
        'obcerstvovacky' => ['km_trasy' => ['km', 0], 'nazov' => ['t', 80], 'popis' => ['t', 200]],
        'propozicie' => ['nazov' => ['t', 80], 'hodnota' => ['t', 400]],
        'harmonogram' => ['cas' => ['t', 40], 'popis' => ['t', 200]],
        'doprava' => ['nazov' => ['t', 80], 'hodnota' => ['t', 400]],
        'organizatori' => ['nazov' => ['t', 120], 'rola' => ['t', 120]],
    ];

    /** Anglické polia riadkov zoznamov. */
    public const EN_ZOZNAMY = [
        'cisla' => ['popis'], 'obcerstvovacky' => ['popis'], 'propozicie' => ['nazov', 'hodnota'],
        'harmonogram' => ['popis'], 'doprava' => ['nazov', 'hodnota'], 'organizatori' => ['rola'],
    ];

    /** Rekordy: pole => [druh, najviac]. */
    public const REKORD = ['cas' => ['t', 20], 'meno' => ['t', 80], 'klub' => ['t', 80], 'rok' => ['i', 0]];

    /** Archív: riadok formulára => cesta v objekte. */
    public const ARCHIV = ['rocnik', 'datum', 'v_cieli', 'vitaz_meno', 'vitaz_cas', 'vitazka_meno', 'vitazka_cas', 'vysledky'];

    /**
     * Overí formulár a vráti [data, data_en, model, chyby]. Pri chybách je data null.
     * data_en je null, keď pretek nemá anglickú verziu ($en = false) alebo sa nemá meniť.
     *
     * @param array<string, mixed> $form polia z POST
     * @param array<string, mixed> $povodne uložený objekt
     * @param list<string> $gpxSubory povolené cesty GPX z knižnice (media/subory/…)
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null, 2: array<string, mixed>, 3: array<string, string>}
     */
    public static function zFormulara(array $form, array $povodne, bool $en, array $gpxSubory): array
    {
        $model = self::model($form);
        $chyby = [];
        $data = $povodne;

        foreach (self::TEXTY as $k => [$max, $povinne]) {
            $v = self::overText($model['sk'][$k], $max, $povinne, $k, $chyby);
            if ($povinne || array_key_exists($k, $povodne) || $v !== '') {
                $data[$k] = $v;
            }
            if ($en && in_array($k, self::EN_TEXTY, true)) {
                self::overText($model['en'][$k] ?? '', $max, false, $k . '_en', $chyby);
            }
        }
        foreach (self::ADRESY as $k => $subor) {
            $v = trim($model['sk'][$k]);
            if (!self::jeAdresa($v, $subor ? $gpxSubory : [])) {
                $chyby[$k] = $subor ? 'Zadajte adresu http:// alebo https:// alebo vyberte súbor z knižnice.' : 'Zadajte adresu http:// alebo https://.';
            }
            $data[$k] = $v;
        }
        $datum = trim($model['sk']['datum']);
        if (!self::jeDatum($datum)) {
            $chyby['datum'] = 'Dátum musí byť v tvare RRRR-MM-DD.';
        }
        $data['datum'] = $datum;
        $itra = trim($model['sk']['itra']);
        if ($itra === '') {
            $data['itra'] = null;
        } elseif (preg_match('/^\d{1,3}$/D', $itra) === 1) {
            $data['itra'] = (int) $itra;
        } else {
            $chyby['itra'] = 'ITRA body sú celé číslo (0–999) alebo prázdne.';
        }

        $dataEn = [];
        foreach (self::EN_TEXTY as $k) {
            $v = trim((string) ($model['en'][$k] ?? ''));
            if ($en && $v !== '') {
                $dataEn[$k] = $v;
            }
        }
        $enZoznamy = [];
        foreach (self::ZOZNAMY as $zoznam => $polia) {
            [$riadky, $enRiadky] = self::zoznam($zoznam, $polia, $model['zoznamy'][$zoznam] ?? [], $en, $chyby);
            if ($riadky !== [] || array_key_exists($zoznam, $povodne)) {
                $data[$zoznam] = $riadky;
            }
            if ($en) {
                $enZoznamy[$zoznam] = $enRiadky;
            }
        }
        foreach (['muzi', 'zeny'] as $kto) {
            $rekord = [];
            foreach (self::REKORD as $pole => [$druh, $max]) {
                $nazov = "rekordy.{$kto}.{$pole}";
                $v = trim($model['rekordy'][$kto][$pole] ?? '');
                $rekord[$pole] = self::hodnota($v, $druh, $max, $pole !== 'klub', $nazov, $chyby);
            }
            $data['rekordy'][$kto] = $rekord;
        }
        $archiv = [];
        foreach ($model['archiv'] as $i => $r) {
            if (implode('', array_map('trim', $r)) === '') {
                continue;
            }
            $riadok = self::riadokArchivu($r, "archiv.{$i}", $chyby);
            $archiv[] = $riadok;
        }
        $data['archiv'] = $archiv;

        if ($chyby !== []) {
            return [null, null, $model, $chyby];
        }
        if ($en) {
            foreach (self::EN_ZOZNAMY as $zoznam => $polia) {
                if (array_filter($enZoznamy[$zoznam] ?? [], static fn (array $r): bool => $r !== []) !== []) {
                    $dataEn[$zoznam] = $enZoznamy[$zoznam];
                }
            }
        }
        return [$data, $en ? $dataEn : null, $model, []];
    }

    /**
     * Model formulára z uloženého objektu: rovnaký tvar ako z POST (samé reťazce).
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $dataEn
     * @return array<string, mixed>
     */
    public static function doFormulara(array $data, ?array $dataEn): array
    {
        $dataEn ??= [];
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $model = ['sk' => [], 'en' => [], 'zoznamy' => [], 'rekordy' => [], 'archiv' => []];
        foreach (array_merge(array_keys(self::TEXTY), array_keys(self::ADRESY), ['datum', 'itra']) as $k) {
            $model['sk'][$k] = $s($data[$k] ?? '');
        }
        foreach (self::EN_TEXTY as $k) {
            $model['en'][$k] = $s($dataEn[$k] ?? '');
        }
        foreach (self::ZOZNAMY as $zoznam => $polia) {
            $riadky = [];
            foreach (is_array($data[$zoznam] ?? null) ? $data[$zoznam] : [] as $i => $r) {
                $riadok = [];
                foreach ($polia as $pole => $_) {
                    $riadok[$pole] = $s($r[$pole] ?? '');
                }
                foreach (self::EN_ZOZNAMY[$zoznam] as $pole) {
                    $riadok[$pole . '_en'] = $s($dataEn[$zoznam][$i][$pole] ?? '');
                }
                $riadky[] = $riadok;
            }
            $model['zoznamy'][$zoznam] = $riadky;
        }
        foreach (['muzi', 'zeny'] as $kto) {
            foreach (array_keys(self::REKORD) as $pole) {
                $model['rekordy'][$kto][$pole] = $s($data['rekordy'][$kto][$pole] ?? '');
            }
        }
        foreach (is_array($data['archiv'] ?? null) ? $data['archiv'] : [] as $a) {
            $model['archiv'][] = [
                'rocnik' => $s($a['rocnik'] ?? ''), 'datum' => $s($a['datum'] ?? ''), 'v_cieli' => $s($a['v_cieli'] ?? ''),
                'vitaz_meno' => $s($a['vitaz']['meno'] ?? ''), 'vitaz_cas' => $s($a['vitaz']['cas'] ?? ''),
                'vitazka_meno' => $s($a['vitazka']['meno'] ?? ''), 'vitazka_cas' => $s($a['vitazka']['cas'] ?? ''),
                'vysledky' => $s($a['vysledky'] ?? ''),
            ];
        }
        return $model;
    }

    /**
     * Model z POST: všetko samé reťazce, riadky zoznamov očíslované od 0 v poradí odoslania.
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    public static function model(array $form): array
    {
        $s = static function (mixed $v): string {
            if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
                return '';
            }
            return (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v);
        };
        $model = ['sk' => [], 'en' => [], 'zoznamy' => [], 'rekordy' => [], 'archiv' => []];
        foreach (array_merge(array_keys(self::TEXTY), array_keys(self::ADRESY), ['datum', 'itra']) as $k) {
            $model['sk'][$k] = $s($form[$k] ?? '');
        }
        foreach (self::EN_TEXTY as $k) {
            $model['en'][$k] = $s($form[$k . '_en'] ?? '');
        }
        foreach (self::ZOZNAMY as $zoznam => $polia) {
            $riadky = [];
            $vstup = is_array($form[$zoznam] ?? null) ? array_slice(array_values($form[$zoznam]), 0, self::MAX_RIADKOV) : [];
            foreach ($vstup as $r) {
                $r = is_array($r) ? $r : [];
                $riadok = [];
                foreach ($polia as $pole => $_) {
                    $riadok[$pole] = $s($r[$pole] ?? '');
                }
                foreach (self::EN_ZOZNAMY[$zoznam] as $pole) {
                    $riadok[$pole . '_en'] = $s($r[$pole . '_en'] ?? '');
                }
                $riadky[] = $riadok;
            }
            $model['zoznamy'][$zoznam] = $riadky;
        }
        foreach (['muzi', 'zeny'] as $kto) {
            foreach (array_keys(self::REKORD) as $pole) {
                $model['rekordy'][$kto][$pole] = $s($form['rekordy'][$kto][$pole] ?? '');
            }
        }
        $vstup = is_array($form['archiv'] ?? null) ? array_slice(array_values($form['archiv']), 0, self::MAX_RIADKOV) : [];
        foreach ($vstup as $r) {
            $r = is_array($r) ? $r : [];
            $riadok = [];
            foreach (self::ARCHIV as $pole) {
                $riadok[$pole] = $s($r[$pole] ?? '');
            }
            $model['archiv'][] = $riadok;
        }
        return $model;
    }

    /**
     * @param array<string, array{0:string, 1:int}> $polia
     * @param list<array<string, string>> $vstup
     * @param array<string, string> $chyby
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, string>>} [SK riadky, EN riadky (rovnaký počet)]
     */
    private static function zoznam(string $zoznam, array $polia, array $vstup, bool $en, array &$chyby): array
    {
        $sk = [];
        $enRiadky = [];
        foreach ($vstup as $i => $r) {
            if (trim(implode('', $r)) === '') {
                continue;
            }
            $riadok = [];
            foreach ($polia as $pole => [$druh, $max]) {
                $riadok[$pole] = self::hodnota(trim($r[$pole] ?? ''), $druh, $max, true, "{$zoznam}.{$i}.{$pole}", $chyby);
            }
            $enRiadok = [];
            if ($en) {
                foreach (self::EN_ZOZNAMY[$zoznam] as $pole) {
                    $v = self::overText($r[$pole . '_en'] ?? '', $polia[$pole][1], false, "{$zoznam}.{$i}.{$pole}_en", $chyby);
                    if ($v !== '') {
                        $enRiadok[$pole] = $v;
                    }
                }
            }
            $sk[] = $riadok;
            $enRiadky[] = $enRiadok;
        }
        return [$sk, $enRiadky];
    }

    /**
     * @param array<string, string> $r
     * @param array<string, string> $chyby
     * @return array<string, mixed>
     */
    private static function riadokArchivu(array $r, string $kluc, array &$chyby): array
    {
        $t = static fn (string $pole): string => trim($r[$pole] ?? '');
        return [
            'rocnik' => self::hodnota($t('rocnik'), 'i', 0, true, "{$kluc}.rocnik", $chyby),
            'datum' => self::hodnota($t('datum'), 'd', 0, true, "{$kluc}.datum", $chyby),
            'v_cieli' => self::hodnota($t('v_cieli'), 'i', 0, true, "{$kluc}.v_cieli", $chyby),
            'vitaz' => [
                'meno' => self::hodnota($t('vitaz_meno'), 't', 80, true, "{$kluc}.vitaz_meno", $chyby),
                'cas' => self::hodnota($t('vitaz_cas'), 't', 20, true, "{$kluc}.vitaz_cas", $chyby),
            ],
            'vitazka' => [
                'meno' => self::hodnota($t('vitazka_meno'), 't', 80, true, "{$kluc}.vitazka_meno", $chyby),
                'cas' => self::hodnota($t('vitazka_cas'), 't', 20, true, "{$kluc}.vitazka_cas", $chyby),
            ],
            'vysledky' => self::hodnota($t('vysledky'), 'u', 500, false, "{$kluc}.vysledky", $chyby),
        ];
    }

    /**
     * Hodnota podľa druhu: t text, km kilometre (desatinné číslo), i celé číslo, d dátum, u adresa.
     * @param array<string, string> $chyby
     */
    private static function hodnota(string $v, string $druh, int $max, bool $povinne, string $kluc, array &$chyby): string|int|float
    {
        if ($v === '') {
            if ($povinne) {
                $chyby[$kluc] = 'Vyplňte toto pole.';
            }
            return $druh === 'i' || $druh === 'km' ? 0 : '';
        }
        switch ($druh) {
            case 't':
                return self::overText($v, $max, false, $kluc, $chyby);
            case 'km':
                if (preg_match('/^\d{1,3}([.,]\d{1,3})?$/D', $v) !== 1) {
                    $chyby[$kluc] = 'Kilometre zadajte ako číslo (napr. 6,65).';
                    return 0;
                }
                return (float) str_replace(',', '.', $v); // v data/preteky.json sú kilometre vždy desatinné (10.0)
            case 'i':
                if (preg_match('/^\d{1,5}$/D', $v) !== 1) {
                    $chyby[$kluc] = 'Zadajte celé číslo.';
                    return 0;
                }
                return (int) $v;
            case 'd':
                if (!self::jeDatum($v)) {
                    $chyby[$kluc] = 'Dátum musí byť v tvare RRRR-MM-DD.';
                }
                return $v;
            default:
                if (!self::jeAdresa($v, [])) {
                    $chyby[$kluc] = 'Zadajte adresu http:// alebo https://.';
                }
                return $v;
        }
    }

    /**
     * Text bez < > a HTML entít (pretek.js ho vkladá ako HTML); vráti orezaný text.
     * @param array<string, string> $chyby
     */
    private static function overText(string $v, int $max, bool $povinne, string $kluc, array &$chyby): string
    {
        $v = trim($v);
        if ($v === '') {
            if ($povinne) {
                $chyby[$kluc] = 'Vyplňte toto pole.';
            }
            return '';
        }
        if (mb_strlen($v) > $max) {
            $chyby[$kluc] = 'Text je príliš dlhý (najviac ' . $max . ' znakov).';
        } elseif (preg_match('/[<>]|&(#?[a-z0-9]+);/i', $v) === 1) {
            $chyby[$kluc] = 'Text nesmie obsahovať znaky < > ani HTML entity.';
        }
        return $v;
    }

    /** @param list<string> $subory povolené cesty z knižnice (pre GPX) */
    public static function jeAdresa(string $v, array $subory): bool
    {
        if ($v === '') {
            return true;
        }
        if (in_array($v, $subory, true)) {
            return true;
        }
        return strlen($v) <= 500 && preg_match('~^https?://[A-Za-z0-9][^\s<>"\'\\\\]*$~D', $v) === 1;
    }

    public static function jeDatum(string $v): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v;
    }
}
