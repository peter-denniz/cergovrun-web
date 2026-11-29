<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Generator;
use Cergovrun\Generator\Texty;
use Cergovrun\Obsah\Stranky;
use Cergovrun\Obsah\StrankyFormular;
use Cergovrun\Obsah\Zverejnenie;
use DomainException;
use Throwable;

/**
 * Akcie Stránok (úprava 7): zoznam stránok troch webov a editor polí jednej stránky (texty, nadpisy, obrázky, odkazy podľa
 * stranky/polia.json), uloženie ako koncept / náhľad / zverejnenie a zahodenie zmien; História s Vrátiť je v časti História.
 * Metódu, CSRF a oprávnenie (`texty_stranok`, redaktor) overí Aplikacia::spracuj pred zavolaním. Zoznam je zložený z definícií
 * (Texty::stranky), takže neskôr pridané stránky (vlastné stránky z blokov) sa doňho dajú pridať ďalšími záznamami.
 */
final class StrankyAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'stranky' => [['GET'], 'texty_stranok'],
        'stranka' => [['GET'], 'texty_stranok'],
        'stranka_uloz' => [['POST'], 'texty_stranok'],
        'stranka_zahodit' => [['POST'], 'texty_stranok'],
    ] + VlastneAkcie::AKCIE;

    public function __construct(
        private readonly Stranky $stranky,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly string $adresaNahladu,
        private readonly ?NovinkyAkcie $novinky = null,
        private readonly ?VlastneAkcie $vlastne = null,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        return match ($akcia) {
            'stranky' => $this->zoznam($ja),
            'stranka' => $this->editor($p, $ja),
            'stranka_uloz' => $this->uloz($p, $ja),
            'stranka_zahodit' => $this->zahodit($p, $ja),
            default => $this->vlastne?->spracuj($akcia, $p, $ja) ?? $this->neexistuje($ja),
        };
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        return $this->stranky->pocty();
    }

    /** @return array<string, array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>}> */
    private function definicie(): array
    {
        $g = new Generator($this->zdroj);
        return Texty::stranky($g->stranky(), $g->polia());
    }

    /** @param array<string, mixed> $ja */
    private function zoznam(array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . SablonaStranok::zoznam($this->cesta, $this->definicie(), $this->stranky->riadky())
            . ($this->vlastne?->zoznam($ja) ?? '');
        return $this->stranka('Stránky', $obsah, $ja);
    }

    /** @param array<string, mixed> $ja */
    private function editor(Poziadavka $p, array $ja): Odpoved
    {
        $kluc = $this->kluc($p->get('k'), $p->get('id'));
        $s = $kluc === null ? null : ($this->definicie()[$kluc] ?? null);
        if ($kluc === null || $s === null) {
            return $this->neexistuje($ja);
        }
        $riadok = $this->stranky->najdi($kluc);
        $nahlady = [];
        $pid = $p->get('nahlad');
        if (preg_match('/^[0-9a-f]{32}$/D', $pid) === 1 && $this->relacia->smieNahlad($pid)) {
            $nahlady[] = ['otvoriť náhľad', $this->adresaNahladu . $pid . '/' . $this->zverejnenie->priecinokWebu($s['web']) . '/'
                . (preg_replace('~(^|/)index\.html$~', '$1', $s['vystup']) ?? $s['vystup'])];
        }
        $predvolene = StrankyFormular::predvolene($s['polia'], $this->stranky->klubZaklad());
        return $this->formular($ja, $kluc, $s, StrankyFormular::zobraz($s['polia'], $riadok['data'] ?? [], $predvolene), $predvolene, [], $riadok,
            Sablony::flash($this->relacia->vezmiSpravu()), $nahlady);
    }

    /** @param array<string, mixed> $ja */
    private function uloz(Poziadavka $p, array $ja): Odpoved
    {
        $krok = in_array($p->post('krok'), ['ulozit', 'nahlad', 'zverejnit'], true) ? $p->post('krok') : 'ulozit';
        $kto = (int) $ja['id'];
        $kluc = $this->kluc($p->post('k'), '');
        $s = $kluc === null ? null : ($this->definicie()[$kluc] ?? null);
        if ($kluc === null || $s === null) {
            return $this->neexistuje($ja);
        }
        $verzia = max(0, (int) $p->post('verzia'));
        $predvolene = StrankyFormular::predvolene($s['polia'], $this->stranky->klubZaklad());
        $odoslane = is_array($p->post['p'] ?? null) ? $p->post['p'] : [];
        [$data, $hodnoty, $chyby] = StrankyFormular::zFormulara($s['polia'], $odoslane, $predvolene, $this->obrazky());
        $riadok = $this->stranky->najdi($kluc);
        if ($riadok !== null) {
            $riadok['verzia'] = $verzia; // formulár ostane na verzii, ktorú používateľ otvoril
        }
        if ($data === null) {
            return $this->formular($ja, $kluc, $s, $hodnoty, $predvolene, $chyby, $riadok, '', [], 422);
        }
        $kam = '?a=stranka&k=' . rawurlencode($kluc);
        if ($data === [] && $riadok === null) {
            $this->relacia->nastavSpravu('Stránka má predvolené texty, nie je čo uložiť ani zverejniť.');
            return Odpoved::presmeruj($this->cesta . $kam);
        }
        try {
            $id = $this->stranky->uloz($s['web'], $kluc, $data, $verzia, $kto);
        } catch (DomainException $e) {
            return $this->formular($ja, $kluc, $s, $hodnoty, $predvolene, [], $riadok, Sablony::sprava($e->getMessage(), true), [], 409);
        }
        if ($krok === 'nahlad') {
            try {
                $pid = $this->zverejnenie->nahlad($id, (string) $this->stranky->pracovna($id), $this->adresaNahladu);
                $this->relacia->pridajNahlad($pid);
                $this->relacia->nastavSpravu('Koncept je uložený.');
                $kam .= '&nahlad=' . $pid;
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Koncept je uložený, ale náhľad sa nepodarilo pripraviť.');
            }
        } elseif ($krok === 'zverejnit') {
            try {
                $this->zverejnenie->zverejni(fn () => $this->stranky->oznacZverejnene($id, $kto));
                $this->relacia->nastavSpravu('Stránka je zverejnená na webe.');
            } catch (DomainException $e) {
                $this->relacia->nastavSpravu('!' . $e->getMessage());
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Stránka je uložená, ale zverejnenie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
            }
        } else {
            $this->relacia->nastavSpravu($riadok !== null && $riadok['stav'] === 'zverejnene'
                ? 'Zmeny sú uložené ako koncept. Na webe sa prejavia po zverejnení.'
                : 'Koncept je uložený.');
        }
        return Odpoved::presmeruj($this->cesta . $kam);
    }

    /** @param array<string, mixed> $ja */
    private function zahodit(Poziadavka $p, array $ja): Odpoved
    {
        $kluc = $this->kluc($p->post('k'), '');
        $riadok = $kluc === null ? null : $this->stranky->najdi($kluc);
        if ($kluc === null || $riadok === null) {
            return $this->neexistuje($ja);
        }
        try {
            $this->stranky->zahodZmeny($riadok['id'], (int) $ja['id']);
            $this->relacia->nastavSpravu($riadok['stav'] === 'koncept' ? 'Úpravy sú zahodené, stránka má predvolené texty.' : 'Neuverejnené zmeny sú zahodené.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return Odpoved::presmeruj($this->cesta . '?a=stranka&k=' . rawurlencode($kluc));
    }

    /** Kľúč „web/vystup“ z parametra k alebo podľa id riadka (odkaz z Histórie). */
    private function kluc(string $k, string $id): ?string
    {
        if ($k === '' && $id !== '') {
            $cislo = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $cislo === false ? null : $this->stranky->kluc($cislo);
        }
        return $k !== '' && mb_strlen($k) <= 120 ? $k : null;
    }

    /** @return array<string, string> [cesta => popis] obrázky z galéria/ a knižnice médií */
    private function obrazky(): array
    {
        return $this->novinky?->obrazkySPopisom() ?? [];
    }

    /** @param array<string, mixed> $ja */
    private function neexistuje(array $ja): Odpoved
    {
        return $this->stranka('Stránka neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=stranky">Späť na stránky</a></p>', $ja, 404);
    }

    /**
     * @param array<string, mixed> $ja
     * @param array{web:string, vystup:string, nazov:string, poznamka:string, polia:list<array<string, mixed>>} $s
     * @param array<string, string> $hodnoty
     * @param array<string, string> $predvolene
     * @param array<string, string> $chyby
     * @param array<string, mixed>|null $riadok
     * @param list<array{0:string, 1:string}> $nahlady
     */
    private function formular(array $ja, string $kluc, array $s, array $hodnoty, array $predvolene, array $chyby, ?array $riadok,
        string $sprava, array $nahlady, int $status = 200): Odpoved
    {
        $obsah = $sprava . SablonaStranok::formular($this->cesta, $this->relacia->csrfToken(), $kluc, $s, $hodnoty, $predvolene, $chyby, $riadok,
            $this->obrazky(), $nahlady, Roly::smie((string) ($ja['rola'] ?? ''), 'historia'), $this->novinky?->suborySPopisom() ?? []);
        return $this->stranka('Stránka: ' . $s['nazov'], $obsah, $ja, $status);
    }

    /** @param array<string, mixed> $ja */
    private function stranka(string $titul, string $obsah, array $ja, int $status = 200): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'stranky', ['editor.js']));
    }

    private static function log(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (stránky): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
    }
}
