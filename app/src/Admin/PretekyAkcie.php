<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Generator;
use Cergovrun\Obsah\Pretek;
use Cergovrun\Obsah\Preteky;
use Cergovrun\Obsah\Zverejnenie;
use DomainException;
use Throwable;

/**
 * Akcie Pretekov (krok 7): zoznam, editor, uloženie (koncept / náhľad / zverejnenie), zahodenie neuverejnených zmien.
 * Metódu, CSRF a oprávnenie (`preteky`, admin) overí Aplikacia::spracuj pred zavolaním. Pretek s anglickou verziou je
 * ten, ktorého web má v stranky.json kľúč `en` (dnes Beh hrebeňom Čergova).
 */
final class PretekyAkcie
{
    /** akcia => [metódy, oprávnenie]; Aplikacia ich pridá do svojej tabuľky. */
    public const AKCIE = [
        'preteky' => [['GET'], 'preteky'],
        'pretek' => [['GET'], 'preteky'],
        'pretek_uloz' => [['POST'], 'preteky'],
        'pretek_zahodit' => [['POST'], 'preteky'],
    ];

    public function __construct(
        private readonly Preteky $preteky,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly string $adresaNahladu,
        private readonly ?MediaAkcie $media = null,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        return match ($akcia) {
            'preteky' => $this->zoznam($ja),
            'pretek' => $this->editor($p, $ja),
            'pretek_uloz' => $this->uloz($p, $ja),
            'pretek_zahodit' => $this->zahodit($p, $ja),
        };
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        return $this->preteky->pocty();
    }

    /** @param array<string, mixed> $ja */
    private function zoznam(array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu()) . SablonaPreteku::zoznamPretekov($this->cesta, $this->preteky->zoznam());
        return $this->stranka('Preteky', $obsah, $ja);
    }

    /** @param array<string, mixed> $ja */
    private function editor(Poziadavka $p, array $ja): Odpoved
    {
        $pretek = $this->najdi($p->get('id'));
        if ($pretek === null) {
            return $this->neexistuje($ja);
        }
        $nahlady = [];
        $pid = $p->get('nahlad');
        if (preg_match('/^[0-9a-f]{32}$/D', $pid) === 1 && $this->relacia->smieNahlad($pid)) {
            $zaklad = $this->adresaNahladu . $pid . '/' . $this->zverejnenie->priecinokWebu($pretek['kluc']) . '/';
            $nahlady[] = ['otvoriť náhľad', $zaklad];
            if ($this->maEn($pretek['kluc'])) {
                $nahlady[] = ['otvoriť anglický náhľad', $zaklad . 'en/'];
            }
        }
        $en = $this->maEn($pretek['kluc']);
        return $this->formular($ja, Pretek::doFormulara($pretek['data'], $pretek['data_en']), [], $pretek, $en,
            Sablony::flash($this->relacia->vezmiSpravu()), $nahlady);
    }

    /** @param array<string, mixed> $ja */
    private function uloz(Poziadavka $p, array $ja): Odpoved
    {
        $krok = in_array($p->post('krok'), ['ulozit', 'nahlad', 'zverejnit'], true) ? $p->post('krok') : 'ulozit';
        $kto = (int) $ja['id'];
        $pretek = $this->najdi($p->post('id'));
        if ($pretek === null) {
            return $this->neexistuje($ja);
        }
        $en = $this->maEn($pretek['kluc']);
        $verzia = (int) $p->post('verzia');
        [$data, $dataEn, $model, $chyby] = Pretek::zFormulara($p->post, $pretek['data'], $en, $this->gpxSubory());
        $pretek['verzia'] = $verzia; // formulár ostane na verzii, ktorú používateľ otvoril
        if ($data === null) {
            return $this->formular($ja, self::orez($model), $chyby, $pretek, $en, '', [], 422);
        }
        try {
            $this->preteky->uloz($pretek['id'], $data, $dataEn, $verzia, $kto);
        } catch (DomainException $e) {
            return $this->formular($ja, self::orez($model), [], $pretek, $en, Sablony::sprava($e->getMessage(), true), [], 409);
        }

        $kam = '?a=pretek&id=' . $pretek['id'];
        if ($krok === 'nahlad') {
            try {
                [$sk, $enText] = $this->preteky->pracovneVerzie($pretek['id']) ?? ['', null];
                $pid = $this->zverejnenie->nahlad($pretek['id'], $sk, $this->adresaNahladu, $enText);
                $this->relacia->pridajNahlad($pid);
                $this->relacia->nastavSpravu('Koncept je uložený.');
                $kam .= '&nahlad=' . $pid;
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Koncept je uložený, ale náhľad sa nepodarilo pripraviť.');
            }
        } elseif ($krok === 'zverejnit') {
            $this->zverejnit($pretek['id'], $kto);
        } else {
            $this->relacia->nastavSpravu($pretek['stav'] === 'zverejnene'
                ? 'Zmeny sú uložené ako koncept. Na webe sa prejavia po zverejnení.'
                : 'Koncept je uložený.');
        }
        return Odpoved::presmeruj($this->cesta . $kam);
    }

    /** @param array<string, mixed> $ja */
    private function zahodit(Poziadavka $p, array $ja): Odpoved
    {
        $pretek = $this->najdi($p->post('id'));
        if ($pretek === null) {
            return $this->neexistuje($ja);
        }
        try {
            $this->preteky->zahodZmeny($pretek['id'], (int) $ja['id']);
            $this->relacia->nastavSpravu('Neuverejnené zmeny sú zahodené.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        }
        return Odpoved::presmeruj($this->cesta . '?a=pretek&id=' . $pretek['id']);
    }

    private function zverejnit(int $id, int $kto): void
    {
        try {
            $this->zverejnenie->zverejni(fn () => $this->preteky->oznacZverejnene($id, $kto));
            $this->relacia->nastavSpravu('Pretek je zverejnený na webe.');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Pretek je uložený, ale zverejnenie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
        }
    }

    /** Web preteku má anglickú stránku (kľúč `en` v stranky.json). */
    private function maEn(string $web): bool
    {
        return isset((new Generator($this->zdroj))->stranky()[$web]['en']);
    }

    /** @return array<string, string> [cesta v knižnici => popis] */
    private function gpxSubory(): array
    {
        return $this->media?->gpxSubory() ?? [];
    }

    /** @return array{id:int, kluc:string, stav:string, verzia:int, ma_koncept:bool, data:array<string, mixed>, data_en:array<string, mixed>|null}|null */
    private function najdi(string $id): ?array
    {
        $cislo = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $cislo === false ? null : $this->preteky->najdi($cislo);
    }

    /** @param array<string, mixed> $ja */
    private function neexistuje(array $ja): Odpoved
    {
        return $this->stranka('Pretek neexistuje', '<p><a href="' . Sablony::e($this->cesta) . '?a=preteky">Späť na preteky</a></p>', $ja, 404);
    }

    /**
     * Po chybe sa formulár vráti s tým, čo používateľ poslal; prázdne riadky na konci zoznamov sa zahodia
     * (formulár si pridá vlastné), aby ich pri opakovaných chybách nepribúdalo. Indexy ostanú, takže chyby sedia.
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    private static function orez(array $model): array
    {
        $prazdny = static fn (array $r): bool => trim(implode('', $r)) === '';
        foreach (array_keys(Pretek::ZOZNAMY) as $z) {
            while ($model['zoznamy'][$z] !== [] && $prazdny(end($model['zoznamy'][$z]))) {
                array_pop($model['zoznamy'][$z]);
            }
        }
        while ($model['archiv'] !== [] && $prazdny(end($model['archiv']))) {
            array_pop($model['archiv']);
        }
        return $model;
    }

    /**
     * @param array<string, mixed> $ja
     * @param array<string, mixed> $model
     * @param array<string, string> $chyby
     * @param array<string, mixed> $pretek
     * @param list<array{0:string, 1:string}> $nahlady
     */
    private function formular(array $ja, array $model, array $chyby, array $pretek, bool $en, string $sprava, array $nahlady, int $status = 200): Odpoved
    {
        $obsah = $sprava . SablonaPreteku::formular($this->cesta, $this->relacia->csrfToken(), $model, $chyby,
            ['id' => $pretek['id'], 'kluc' => $pretek['kluc'], 'stav' => $pretek['stav'], 'verzia' => $pretek['verzia'], 'ma_koncept' => $pretek['ma_koncept']],
            $en, $this->gpxSubory(), $nahlady);
        $titul = 'Pretek: ' . (string) ($model['sk']['nazov'] !== '' ? $model['sk']['nazov'] : $pretek['kluc']);
        return $this->stranka($titul, $obsah, $ja, $status, ['riadky.js']);
    }

    /**
     * @param array<string, mixed> $ja
     * @param list<string> $skripty
     */
    private function stranka(string $titul, string $obsah, array $ja, int $status = 200, array $skripty = []): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, 'preteky', $skripty));
    }

    private static function log(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (preteky): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
    }
}
