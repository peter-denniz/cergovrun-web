<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Generator;
use Cergovrun\Generator\NovyPretek;
use Cergovrun\Obsah\GpxTrasa;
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
        // krok 5 úprav: nový pretek (web v podpriečinku klubu), skrytie a zmazanie pretekov pridaných v administrácii
        'pretek_novy' => [['GET'], 'preteky'],
        'pretek_vytvor' => [['POST'], 'preteky'],
        'pretek_stiahnut' => [['POST'], 'preteky'],
        'pretek_zmazat' => [['POST'], 'preteky_zmazat'],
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
            'pretek_novy' => $this->novy($ja),
            'pretek_vytvor' => $this->vytvor($p, $ja),
            'pretek_stiahnut' => $this->stiahnut($p, $ja),
            'pretek_zmazat' => $this->zmazat($p, $ja),
        };
    }

    /**
     * @param array<string, mixed> $ja
     * @param array<string, string> $hodnoty
     * @param array<string, string> $chyby
     */
    private function novy(array $ja, array $hodnoty = [], array $chyby = [], int $status = 200): Odpoved
    {
        $zdroje = [];
        foreach ($this->preteky->zoznam() as $r) {
            $zdroje[$r['id']] = $r['nazov'] !== '' ? $r['nazov'] : $r['kluc'];
        }
        $obsah = SablonaPreteku::novy($this->cesta, $this->relacia->csrfToken(), $hodnoty, $chyby, $zdroje, $this->preteky->trasy(),
            $this->zverejnenie->adresaWebu('klub'));
        return $this->stranka('Nový pretek', $obsah, $ja, $status);
    }

    /** @param array<string, mixed> $ja */
    private function vytvor(Poziadavka $p, array $ja): Odpoved
    {
        $hodnoty = ['nazov' => trim($p->post('nazov')), 'slug' => trim($p->post('slug')), 'zdroj' => $p->post('zdroj'), 'trasa' => $p->post('trasa')];
        $chyby = [];
        $nazov = $hodnoty['nazov'];
        if ($nazov === '' || mb_strlen($nazov) > Pretek::TEXTY['nazov'][0] || preg_match('/[<>]|&(#?[a-z0-9]+);/i', $nazov) === 1) {
            $chyby['nazov'] = 'Zadajte názov (najviac ' . Pretek::TEXTY['nazov'][0] . ' znakov, bez znakov < > a HTML entít).';
        }
        $slug = $hodnoty['slug'] !== '' ? $hodnoty['slug'] : NovyPretek::slugZNazvu($nazov);
        $generator = new Generator($this->zdroj);
        $weby = NovyPretek::webyAjNetlify($generator, $this->zdroj);
        $chyba = NovyPretek::chybaSlugu($slug, $generator->stranky(), $weby, $this->preteky->slugy());
        if ($chyba === null && in_array($slug, $this->preteky->slugyVlastnychKlubu(), true)) {
            $chyba = 'Adresu „' . $slug . '“ už má vlastná stránka klubu (Stránky). Zvoľte inú.';
        }
        if ($chyba !== null && !isset($chyby['nazov'])) {
            $chyby['slug'] = $chyba;
        }
        $trasy = $this->preteky->trasy();
        $trasa = $hodnoty['trasa'];
        if ($trasa !== '' && !in_array($trasa, $trasy, true)) {
            $chyby['trasa'] = 'Vyberte trasu zo zoznamu.';
        }
        $zdroj = null;
        if ($hodnoty['zdroj'] !== 'prazdny') {
            $zdroj = $this->najdi($hodnoty['zdroj']);
            if ($zdroj === null) {
                $chyby['zdroj'] = 'Vyberte pretek na kopírovanie alebo prázdnu šablónu.';
            }
        } elseif ($trasa === '') {
            $trasa = $trasy[0] ?? '';
            if ($trasa === '') {
                $chyby['trasa'] = 'V databáze nie je žiadna trasa (trate.json).';
            }
        }
        if ($chyby !== []) {
            return $this->novy($ja, $hodnoty, $chyby, 422);
        }
        $data = $zdroj !== null ? Pretek::kopia($zdroj['data'], $nazov, $trasa)
            : Pretek::prazdny($nazov, $trasa, (new \DateTimeImmutable('now'))->format('Y') . '-10-01');
        if ($trasy !== [] && !in_array((string) ($data['trasa'] ?? ''), $trasy, true)) {
            $data['trasa'] = $trasy[0]; // kopírovaný pretek mal nezverejnenú vlastnú trať: nová trasa je zverejnená
        }
        try {
            $id = $this->preteky->vytvor($slug, $data, (int) $ja['id']);
        } catch (DomainException $e) {
            return $this->novy($ja, $hodnoty, ['slug' => $e->getMessage()], 409);
        }
        $this->relacia->nastavSpravu('Pretek je vytvorený ako koncept (na webe zatiaľ nie je). Doplňte texty a zverejnite ho.');
        return Odpoved::presmeruj($this->cesta . '?a=pretek&id=' . $id);
    }

    /** @param array<string, mixed> $ja */
    private function stiahnut(Poziadavka $p, array $ja): Odpoved
    {
        $pretek = $this->najdi($p->post('id'));
        if ($pretek === null) {
            return $this->neexistuje($ja);
        }
        try {
            $this->zverejnenie->zverejni(fn () => $this->preteky->stiahni($pretek['id'], (int) $ja['id'], $this->chranene()));
            $this->relacia->nastavSpravu('Pretek je skrytý z webu (je znova koncept).');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Skrytie zlyhalo, na webe sa nič nezmenilo. Skúste to znova alebo kontaktujte správcu.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=pretek&id=' . $pretek['id']);
    }

    /** @param array<string, mixed> $ja */
    private function zmazat(Poziadavka $p, array $ja): Odpoved
    {
        $pretek = $this->najdi($p->post('id'));
        if ($pretek === null) {
            return $this->neexistuje($ja);
        }
        if ($p->post('potvrdit') !== '1') {
            $this->relacia->nastavSpravu('!Zmazanie treba potvrdiť zaškrtnutím políčka.');
            return Odpoved::presmeruj($this->cesta . '?a=pretek&id=' . $pretek['id']);
        }
        $zmaz = fn () => $this->preteky->zmaz($pretek['id'], (int) $ja['id'], $this->chranene());
        try {
            if ($pretek['stav'] === 'zverejnene') {
                $this->zverejnenie->zverejni($zmaz); // web sa vygeneruje bez preteku, jeho priečinok zmizne s výmenou klubu
            } else {
                $zmaz();
            }
            $this->relacia->nastavSpravu('Pretek je zmazaný. Vrátiť ho môžete v Histórii.');
            return Odpoved::presmeruj($this->cesta . '?a=preteky');
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
        } catch (Throwable $e) {
            self::log($e);
            $this->relacia->nastavSpravu('!Zmazanie zlyhalo, na webe sa nič nezmenilo.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=pretek&id=' . $pretek['id']);
    }

    /** @return list<string> preteky s vlastným webom (kľúče v stranky.json), tie sa neskrývajú ani nemažú */
    private function chranene(): array
    {
        return array_values(array_filter(array_map('strval', array_keys((new Generator($this->zdroj))->stranky())),
            static fn (string $k): bool => !str_starts_with($k, '_')));
    }

    private function jePridany(string $kluc): bool
    {
        return !in_array($kluc, $this->chranene(), true);
    }

    /** @return array{zverejnene:int, zmeny:int} */
    public function pocty(): array
    {
        return $this->preteky->pocty();
    }

    /** @param array<string, mixed> $ja */
    private function zoznam(array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu())
            . '<p><a class="tlacidlo hlavne" href="' . Sablony::e($this->cesta) . '?a=pretek_novy">+ Nový pretek</a></p>'
            . SablonaPreteku::zoznamPretekov($this->cesta, $this->preteky->zoznam());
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
        $form = $p->post;
        $subor = $form['gpx_subor'] ?? '';
        if (is_string($subor) && $subor !== '' && array_key_exists($subor, $this->gpxSubory())) {
            $form['gpx'] = $subor; // výber z knižnice má prednosť pred textovým poľom
        }
        [$data, $dataEn, $model, $chyby] = Pretek::zFormulara($form, $pretek['data'], $en, $this->gpxSubory(), $this->preteky->trasy($pretek['kluc']));
        $pretek['verzia'] = $verzia; // formulár ostane na verzii, ktorú používateľ otvoril
        // GPX z knižnice: trať na mape a profil sa prepočítajú z neho (vlastná trať s kľúčom = slug preteku);
        // adresa http(s) sa nesťahuje a trať ostáva, aká je
        $trat = null;
        if ($data !== null && is_string($data['gpx'] ?? null) && array_key_exists($data['gpx'], $this->gpxSubory())) {
            try {
                $trat = $this->tratZGpx($data['gpx']);
                $data['trasa'] = $pretek['kluc'];
            } catch (DomainException $e) {
                $chyby['gpx'] = $e->getMessage();
                $data = null;
            }
        }
        if ($data === null) {
            return $this->formular($ja, self::orez($model), $chyby, $pretek, $en, '', [], 422);
        }
        try {
            $this->preteky->uloz($pretek['id'], $data, $dataEn, $verzia, $kto, $trat);
        } catch (DomainException $e) {
            return $this->formular($ja, self::orez($model), [], $pretek, $en, Sablony::sprava($e->getMessage(), true), [], 409);
        }

        $kam = '?a=pretek&id=' . $pretek['id'];
        if ($krok === 'nahlad') {
            try {
                [$sk, $enText] = $this->preteky->pracovneVerzie($pretek['id']) ?? ['', null];
                $pid = $this->zverejnenie->nahlad($pretek['id'], $sk, $this->adresaNahladu, $enText, $this->preteky->pracovnaTrat($pretek['kluc']));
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

    /** Web preteku má anglickú stránku (kľúč `en` v stranky.json alebo v šablóne `_pretek` pri novom preteku). */
    private function maEn(string $web): bool
    {
        return isset((new Generator($this->zdroj))->konfiguraciaWebu($web)['en']);
    }

    /**
     * Body trate zo súboru GPX v knižnici.
     * @return list<array<int, int|float>>
     * @throws DomainException správa pre používateľa (súbor sa nenašiel alebo sa z neho trať nedá vytvoriť)
     */
    private function tratZGpx(string $cesta): array
    {
        $xml = $this->media?->obsahGpx($cesta);
        if ($xml === null) {
            throw new DomainException('Súbor GPX sa v úložisku knižnice nenašiel, trať z neho nemožno vytvoriť.');
        }
        try {
            return GpxTrasa::zXml($xml);
        } catch (DomainException $e) {
            throw new DomainException('Z tohto GPX sa nedá vytvoriť trať na mape: ' . $e->getMessage() . ' Vyberte iný súbor.');
        } catch (Throwable $e) {
            self::log($e);
            throw new DomainException('Z tohto GPX sa nepodarilo vytvoriť trať na mape. Vyberte iný súbor alebo kontaktujte správcu.');
        }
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
        $pridany = $this->jePridany($pretek['kluc']);
        $obsah = $sprava . SablonaPreteku::formular($this->cesta, $this->relacia->csrfToken(), $model, $chyby,
            ['id' => $pretek['id'], 'kluc' => $pretek['kluc'], 'stav' => $pretek['stav'], 'verzia' => $pretek['verzia'], 'ma_koncept' => $pretek['ma_koncept']],
            $en, $this->gpxSubory(), $nahlady, $this->preteky->trasy($pretek['kluc']), $pridany, Roly::smie((string) ($ja['rola'] ?? ''), 'preteky_zmazat'),
            $pridany ? $this->zverejnenie->adresaWebu($pretek['kluc']) : '', Roly::smie((string) ($ja['rola'] ?? ''), 'historia'));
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
