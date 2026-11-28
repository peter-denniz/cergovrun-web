<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

/**
 * Čisté funkcie formulára Stránky: predvolené a zobrazené hodnoty polí a overenie odoslaných hodnôt.
 * Pole (z Generator\Texty::stranky): id, nazov, typ (text, dlhy, html, url, cislo, datum, obrazok), max, predvolene,
 * kam (meta | sablona | klub), cesta (len klub: cesta v data/klub.json). Do `data` sa ukladajú len hodnoty, ktoré sa
 * líšia od predvolených; prázdne pole = predvolený text.
 */
final class StrankyFormular
{
    /** Značky povolené v poliach typu html vnútri odseku šablóny (bez blokových). */
    private const BLOKOVE = '~<(?:p|h2|h3|ul|ol|li)[\s>]~i';

    /**
     * Predvolené hodnoty polí ako text; polia z klub.json podľa zverejneného obsahu klubu.
     * @param list<array<string, mixed>> $polia
     * @param array<string, mixed> $klubZaklad
     * @return array<string, string>
     */
    public static function predvolene(array $polia, array $klubZaklad): array
    {
        $von = [];
        foreach ($polia as $p) {
            $von[(string) $p['id']] = $p['kam'] === 'klub' ? self::text(self::cesta($klubZaklad, $p['cesta'])) : (string) ($p['predvolene'] ?? '');
        }
        return $von;
    }

    /**
     * Hodnoty na zobrazenie vo formulári: prepis z pracovnej verzie, inak predvolená.
     * @param list<array<string, mixed>> $polia
     * @param array<string, mixed> $data
     * @param array<string, string> $predvolene
     * @return array<string, string>
     */
    public static function zobraz(array $polia, array $data, array $predvolene): array
    {
        $von = [];
        foreach ($polia as $p) {
            $id = (string) $p['id'];
            $v = $p['kam'] === 'klub' ? self::cesta(is_array($data[Stranky::KLUB] ?? null) ? $data[Stranky::KLUB] : [], $p['cesta']) : ($data[$id] ?? null);
            $v = self::text($v);
            $von[$id] = $v !== '' ? $v : $predvolene[$id];
        }
        return $von;
    }

    /**
     * Overí odoslané hodnoty. Vráti [data na uloženie alebo null pri chybe, hodnoty na znovuzobrazenie, chyby podľa id poľa].
     * @param list<array<string, mixed>> $polia
     * @param array<string, mixed> $odoslane id poľa => hodnota z formulára
     * @param array<string, string> $predvolene
     * @param array<string, string> $obrazky [cesta => popis] povolené obrázky
     * @return array{0: array<string, mixed>|null, 1: array<string, string>, 2: array<string, string>}
     */
    public static function zFormulara(array $polia, array $odoslane, array $predvolene, array $obrazky): array
    {
        $data = [];
        $hodnoty = [];
        $chyby = [];
        foreach ($polia as $p) {
            $id = (string) $p['id'];
            $surova = $odoslane[$id] ?? '';
            $surova = is_string($surova) ? str_replace(["\r\n", "\r"], "\n", $surova) : '';
            $hodnoty[$id] = $surova;
            $v = trim($surova);
            if ($v === '' || $v === $predvolene[$id]) {
                continue;
            }
            $chyba = null;
            $v = self::over($p, $v, $obrazky, $chyba);
            if ($chyba !== null) {
                $chyby[$id] = $chyba;
                continue;
            }
            if ($v === $predvolene[$id]) {
                continue;
            }
            if ($p['kam'] === 'klub') {
                self::nastav($data[Stranky::KLUB], $p['cesta'], $p['typ'] === 'cislo' ? (int) $v : $v);
                if ($p['typ'] === 'obrazok') {
                    $data[Stranky::KLUB]['fotka']['ukazka'] = false; // vlastná fotka už nie je ukážka
                }
            } else {
                $data[$id] = $v;
            }
        }
        return [$chyby === [] ? $data : null, $hodnoty, $chyby];
    }

    /**
     * Overí a upraví jednu hodnotu; pri chybe nastaví $chyba.
     * @param array<string, mixed> $p
     * @param array<string, string> $obrazky
     */
    private static function over(array $p, string $v, array $obrazky, ?string &$chyba): string
    {
        $typ = (string) $p['typ'];
        $max = (int) ($p['max'] ?? 0);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v) === 1) {
            $chyba = 'Text obsahuje nepovolené riadiace znaky.';
        } elseif (str_contains($v, '{{') || str_contains($v, '}}')) {
            $chyba = 'Text nesmie obsahovať dvojité zložené zátvorky.';
        } elseif ($typ === 'text' && str_contains($v, "\n")) {
            $chyba = 'Tu je len jeden riadok.';
        } elseif ($typ === 'obrazok') {
            if (!array_key_exists($v, $obrazky)) {
                $chyba = 'Vyberte obrázok zo zoznamu (nové fotky nahráte v časti Fotky).';
            }
            return $v;
        } elseif ($typ === 'url') {
            if (preg_match('~^https?://[^\s<>"\']+$~i', $v) !== 1 || mb_strlen($v) > $max) {
                $chyba = 'Zadajte adresu začínajúcu http:// alebo https:// (najviac ' . $max . ' znakov).';
            }
            return $v;
        } elseif ($typ === 'cislo') {
            if (preg_match('/^\d{1,9}$/', $v) !== 1 || (int) $v > $max) {
                $chyba = 'Zadajte celé číslo od 0 do ' . $max . '.';
            }
            return $v;
        } elseif ($typ === 'datum') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if ($d === false || $d->format('Y-m-d') !== $v || $v < '1990-01-01' || $v > '2100-12-31') {
                $chyba = 'Zadajte dátum (RRRR-MM-DD).';
            }
            return $v;
        } elseif ($typ === 'html') {
            $v = CistenieHtml::cisti($v);
            if (($p['kam'] ?? '') !== 'klub' && preg_match(self::BLOKOVE, $v) === 1) {
                $chyba = 'Tu sú povolené len značky b, strong, i, em, a a br (text ide do odseku).';
            }
        }
        if ($chyba === null && ($v === '' || ($max > 0 && mb_strlen($v) > $max))) {
            $chyba = 'Zadajte text (najviac ' . $max . ' znakov).';
        }
        return $v;
    }

    /** @param array<string, mixed> $z @param list<string> $cesta */
    private static function cesta(array $z, array $cesta): mixed
    {
        foreach ($cesta as $k) {
            if (!is_array($z) || !array_key_exists($k, $z)) {
                return null;
            }
            $z = $z[$k];
        }
        return $z;
    }

    /** @param array<string, mixed>|null $ciel @param list<string> $cesta */
    private static function nastav(?array &$ciel, array $cesta, mixed $hodnota): void
    {
        $ciel ??= [];
        $uzol = &$ciel;
        foreach ($cesta as $k) {
            if (!isset($uzol[$k]) || !is_array($uzol[$k])) {
                $uzol[$k] = [];
            }
            $uzol = &$uzol[$k];
        }
        $uzol = $hodnota;
    }

    private static function text(mixed $v): string
    {
        return is_string($v) ? $v : (is_int($v) ? (string) $v : '');
    }
}
