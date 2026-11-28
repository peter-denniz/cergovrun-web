<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Obsah\VyzvaSprava;
use Cergovrun\Obsah\Zverejnenie;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Akcie Výziev v administrácii (krok 8): rebríček (skryť, zobraziť, zmazať s potvrdením) a názov + text výzvy.
 * Metódu, CSRF a oprávnenie (`vyzvy_rebricek`, admin) overí Aplikacia::spracuj pred zavolaním. Zmeny rebríčka sa dejú
 * v DB a zapíšu sa do histórie (bez mena); rebríček je dynamický (API Výziev), preto sa web nezverejňuje. Uloženie
 * názvu a textu = zmena v DB + zverejnenie webov v jednej transakcii (Zverejnenie::zverejni, ako Vzhľad webu).
 * Potvrdenie zmazania je stránka na serveri (CSP dovolí len skripty zo self, inline confirm() by nebežal).
 */
final class VyzvyAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'vyzvy' => [['GET'], 'vyzvy_rebricek'],
        'vyzvy_skryt' => [['POST'], 'vyzvy_rebricek'],
        'vyzvy_zmazat' => [['POST'], 'vyzvy_rebricek'],
        'vyzvy_vyzva' => [['POST'], 'vyzvy_rebricek'],
        'vyzvy_vratit' => [['POST'], 'vyzvy_rebricek'],
    ];

    public function __construct(
        private readonly VyzvaSprava $sprava,
        private readonly Zverejnenie $zverejnenie,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        /** @var (Closure(): DateTimeImmutable)|null hodiny (testy); null = systémový čas */
        private readonly ?Closure $hodiny = null,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        return match ($akcia) {
            'vyzvy' => $this->zobraz($ja, $p->get('obdobie'), $p->get('den')),
            'vyzvy_skryt' => $this->skry($p, $ja),
            'vyzvy_zmazat' => $this->zmaz($p, $ja),
            'vyzvy_vyzva' => $this->ulozVyzvu($p, $ja),
            'vyzvy_vratit' => $this->vrat($p, $ja),
        };
    }

    /**
     * @param array<string, mixed> $ja
     * @param array{nazov:string, text:string, aktivna:bool}|null $formular hodnoty formulára výzvy po chybe (null = uložené)
     * @param list<string> $chyby
     */
    private function zobraz(array $ja, string $obdobie, string $den, ?array $formular = null, array $chyby = [], int $status = 200): Odpoved
    {
        $obdobie = in_array($obdobie, \Vyzvy\OBDOBIA, true) ? $obdobie : 'mesiac';
        $dnes = $this->dnes();
        if ($den !== '') {
            try {
                \Vyzvy\obdobieOd($obdobie, $den);
            } catch (InvalidArgumentException) {
                $chyby[] = 'Neplatný dátum (treba RRRR-MM-DD), zobrazuje sa dnešné obdobie.';
                $den = '';
                $status = 422;
            }
        }
        $den = $den === '' ? $dnes : $den;
        $od = \Vyzvy\obdobieOd($obdobie, $den);
        $ulozena = $this->sprava->citaj();
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . SablonaVyzvy::stranka(
            $this->cesta, $this->relacia->csrfToken(), $obdobie, $den, $od, self::okolie($obdobie, $od),
            $this->sprava->rebricek($obdobie, $den), $ulozena, $formular ?? $ulozena, $chyby,
            $this->sprava->historiaVyzvy(), $this->sprava->historiaZaznamov()
        );
        return new Odpoved($status, Sablony::stranka('Výzvy', $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'vyzvy'));
    }

    /** @param array<string, mixed> $ja */
    private function skry(Poziadavka $p, array $ja): Odpoved
    {
        $id = $this->id($p);
        if ($id === null) {
            $this->relacia->nastavSpravu('!Záznam neexistuje.');
            return $this->kam($p);
        }
        $skryt = $p->post('skryt') === '1';
        try {
            $zmenene = $this->sprava->skry($id, $skryt, (int) $ja['id']);
            $this->relacia->nastavSpravu($zmenene
                ? ($skryt ? 'Záznam je skrytý z verejného rebríčka.' : 'Záznam je znova zobrazený v rebríčku.')
                : ($skryt ? 'Záznam už bol skrytý.' : 'Záznam už bol zobrazený.'));
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            $this->chyba($e);
        }
        return $this->kam($p);
    }

    /** @param array<string, mixed> $ja */
    private function zmaz(Poziadavka $p, array $ja): Odpoved
    {
        $id = $this->id($p);
        if ($id === null) {
            $this->relacia->nastavSpravu('!Záznam neexistuje.');
            return $this->kam($p);
        }
        if ($p->post('potvrdit') !== '1') {
            return $this->potvrdenie($p, $ja, $id);
        }
        try {
            $this->sprava->zmaz($id, (int) $ja['id']);
            $this->relacia->nastavSpravu('Záznam je natrvalo zmazaný.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            $this->chyba($e);
        }
        return $this->kam($p);
    }

    /** Stránka s otázkou „Naozaj zmazať?“ (meno vidí len admin na tejto stránke). @param array<string, mixed> $ja */
    private function potvrdenie(Poziadavka $p, array $ja, int $id): Odpoved
    {
        [$obdobie, $den] = $this->obdobieZPostu($p);
        $zaznam = null;
        foreach ($this->sprava->rebricek($obdobie, $den) as $z) {
            if ($z['id'] === $id) {
                $zaznam = $z;
                break;
            }
        }
        if ($zaznam === null) {
            $this->relacia->nastavSpravu('!Záznam už neexistuje.');
            return $this->kam($p);
        }
        return new Odpoved(200, Sablony::stranka('Zmazať záznam', SablonaVyzvy::potvrdenie($this->cesta, $this->relacia->csrfToken(),
            $zaznam, $obdobie, $den), $this->cesta, $this->relacia->csrfToken(), $ja, 'vyzvy'));
    }

    /** @param array<string, mixed> $ja */
    private function ulozVyzvu(Poziadavka $p, array $ja): Odpoved
    {
        $aktivna = $p->post('aktivna') === '1';
        [$nazov, $text, $chyby] = VyzvaSprava::over($p->post('nazov'), $p->post('text'));
        if ($chyby !== []) {
            return $this->zobraz($ja, 'mesiac', '', ['nazov' => trim($p->post('nazov')), 'text' => $p->post('text'), 'aktivna' => $aktivna], $chyby, 422);
        }
        $pred = $this->sprava->citaj();
        if ($pred['nazov'] === $nazov && $pred['text'] === $text && $pred['aktivna'] === $aktivna) {
            $this->relacia->nastavSpravu('Bez zmeny, výzva je už uložená takto.');
            return $this->kamVyzva();
        }
        return $this->zmenaVyzvy(
            fn (): bool => $this->sprava->uloz($nazov, $text, $aktivna, (int) $ja['id']),
            $pred['aktivna'] || $aktivna,
            $aktivna ? 'Výzva je uložená a zverejnená na webe.' : 'Výzva je uložená, ale nie je aktívna, takže na webe sa nezobrazuje.'
        );
    }

    /** @param array<string, mixed> $ja */
    private function vrat(Poziadavka $p, array $ja): Odpoved
    {
        $hid = filter_var($p->post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($hid === false) {
            $this->relacia->nastavSpravu('!Záznam histórie neexistuje.');
            return $this->kamVyzva();
        }
        return $this->zmenaVyzvy(fn (): bool => $this->sprava->vrat($hid, (int) $ja['id']), true, 'Predošlý stav výzvy je vrátený a zverejnený na webe.');
    }

    /**
     * Zmena názvu a textu výzvy. Keď sa môže zmeniť web (výzva je alebo bude aktívna), beží v transakcii zverejnenia
     * (pri chybe generovania sa nič nezmení); inak len v DB.
     * @param Closure(): bool $zmena
     */
    private function zmenaVyzvy(Closure $zmena, bool $zverejnit, string $ok): Odpoved
    {
        try {
            $zmenene = false;
            if ($zverejnit) {
                $this->zverejnenie->zverejni(static function () use ($zmena, &$zmenene): void {
                    $zmenene = $zmena();
                });
            } else {
                $zmenene = $zmena(); // uloz() a vrat() majú vlastnú transakciu
            }
            $this->relacia->nastavSpravu($zmenene ? $ok : 'Bez zmeny, výzva je už v tomto stave.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            $this->chyba($e);
        }
        return $this->kamVyzva();
    }

    private function chyba(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (výzvy): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
        $this->relacia->nastavSpravu('!Zmena sa neuložila (zverejnenie alebo databáza zlyhali). Skúste to znova alebo kontaktujte správcu.');
    }

    private function id(Poziadavka $p): ?int
    {
        $id = filter_var($p->post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /** @return array{0: string, 1: string} platné obdobie a deň z POST (neplatné = mesiac a dnes) */
    private function obdobieZPostu(Poziadavka $p): array
    {
        $obdobie = in_array($p->post('obdobie'), \Vyzvy\OBDOBIA, true) ? $p->post('obdobie') : 'mesiac';
        $den = $p->post('den');
        try {
            \Vyzvy\obdobieOd($obdobie, $den);
        } catch (InvalidArgumentException) {
            $den = $this->dnes();
        }
        return [$obdobie, $den];
    }

    private function kam(Poziadavka $p): Odpoved
    {
        [$obdobie, $den] = $this->obdobieZPostu($p);
        return Odpoved::presmeruj($this->cesta . '?a=vyzvy&obdobie=' . rawurlencode($obdobie) . '&den=' . rawurlencode($den));
    }

    private function kamVyzva(): Odpoved
    {
        return Odpoved::presmeruj($this->cesta . '?a=vyzvy');
    }

    /** Dnešný deň v Europe/Bratislava (RRRR-MM-DD). */
    private function dnes(): string
    {
        $t = $this->hodiny !== null ? ($this->hodiny)() : new DateTimeImmutable('now');
        return $t->setTimezone(new DateTimeZone('Europe/Bratislava'))->format('Y-m-d');
    }

    /**
     * Dni predošlého a ďalšieho obdobia pre odkazy (prvý deň susedného obdobia).
     * @return array{predosle:string, dalsie:string}
     */
    private static function okolie(string $obdobie, string $od): array
    {
        $d = new DateTimeImmutable($od, new DateTimeZone('UTC'));
        $krok = match ($obdobie) { 'tyzden' => '7 days', 'mesiac' => '1 month', default => '1 year' };
        return ['predosle' => $d->modify('-' . $krok)->format('Y-m-d'), 'dalsie' => $d->modify('+' . $krok)->format('Y-m-d')];
    }
}
