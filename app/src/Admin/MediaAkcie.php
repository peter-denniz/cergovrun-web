<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Media\Kniznica;
use Cergovrun\Media\Limity;
use Cergovrun\Obsah\Galeria;
use Cergovrun\Obsah\GaleriaDatum;
use Cergovrun\Obsah\Zverejnenie;
use DomainException;
use Throwable;

/**
 * Akcie Fotky, Galéria a Súbory (krok 6). Metódu, CSRF a oprávnenie (fotky / subory) overí Aplikacia::spracuj
 * pred zavolaním. Nahraté súbory prídu v Poziadavka::subory (Web overil is_uploaded_file), meno od používateľa
 * sa používa len na zobrazenie. Spracovanie a kontrolu typu robí Media\Spracovanie.
 */
final class MediaAkcie
{
    public const AKCIE = [
        'fotky' => [['GET'], 'fotky'],
        'fotky_nahrat' => [['POST'], 'fotky'],
        'fotka_upravit' => [['POST'], 'fotky'],
        'fotka_zmazat' => [['POST'], 'fotky'],
        'galeria' => [['GET'], 'fotky'],
        'galeria_uloz' => [['POST'], 'fotky'],
        'galeria_zahodit' => [['POST'], 'fotky'],
        'media_subor' => [['GET'], 'fotky'],
        'subory' => [['GET'], 'subory'],
        'subor_nahrat' => [['POST'], 'subory'],
        'subor_upravit' => [['POST'], 'subory'],
        'subor_zmazat' => [['POST'], 'subory'],
    ];

    /** Najviac súborov v jednom nahratí (PHP max_file_uploads je predvolene 20). */
    public const MAX_NARAZ = 20;

    public function __construct(
        private readonly Kniznica $kniznica,
        private readonly Galeria $galeria,
        private readonly Zverejnenie $zverejnenie,
        private readonly string $zdroj,
        private readonly Relacia $relacia,
        private readonly string $cesta,
        private readonly string $adresaNahladu,
    ) {
    }

    /** @param array<string, mixed> $ja */
    public function spracuj(string $akcia, Poziadavka $p, array $ja): Odpoved
    {
        try {
            return match ($akcia) {
                'fotky' => $this->fotky($p, $ja),
                'fotky_nahrat' => $this->nahratFotky($p, $ja),
                'fotka_upravit' => $this->upravit($p, 'fotky'),
                'fotka_zmazat' => $this->zmazat($p, 'fotky'),
                'galeria' => $this->galeria($ja, nahlad: $p->get('nahlad'), rok: GaleriaDatum::filterRoka($p->get('rok')),
                    zoradit: GaleriaDatum::zoradenie($p->get('zoradit'), SablonyMedia::ZORADENIE_GALERIE)),
                'galeria_uloz' => $this->ulozGaleriu($p, $ja),
                'galeria_zahodit' => $this->zahoditGaleriu($ja),
                'media_subor' => $this->suborAdmin($p),
                'subory' => $this->subory($ja),
                'subor_nahrat' => $this->nahratSubor($p, $ja),
                'subor_upravit' => $this->upravit($p, 'subory'),
                'subor_zmazat' => $this->zmazat($p, 'subory'),
            };
        } catch (DomainException $e) {
            $this->relacia->nastavSpravu('!' . $e->getMessage());
            $kam = str_starts_with($akcia, 'subor') ? 'subory' : (str_starts_with($akcia, 'galeria') ? 'galeria' : 'fotky');
            return Odpoved::presmeruj($this->cesta . '?a=' . $kam);
        }
    }

    /** Fotky knižnice v tvare pre výber v článku: [cesta variantu článku => popis]. @return array<string, string> */
    public function fotkyPreClanok(): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            $von[Kniznica::webCesta($m, Kniznica::SIRKA_CLANKU)] = ($m['popis'] !== '' ? $m['popis'] : $m['povodne_meno']) . ' (' . $m['sirka'] . '×' . $m['vyska'] . ')';
        }
        return $von;
    }

    /**
     * GPX súbory knižnice pre pole GPX preteku: [cesta na webe klubu (media/subory/…) => názov].
     * @return array<string, string>
     */
    public function suborySPopisom(): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam('subor') as $m) {
            $von[Kniznica::webCesta($m)] = $m['popis'] !== '' ? $m['popis'] : $m['povodne_meno'];
        }
        return $von;
    }

    /** @return array<string, string> [cesta v knižnici => popis] GPX súbory knižnice */
    public function gpxSubory(): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam('subor') as $m) {
            $cesta = Kniznica::webCesta($m);
            if (str_ends_with(strtolower($cesta), '.gpx')) {
                $von[$cesta] = $m['popis'] !== '' ? $m['popis'] : $m['povodne_meno'];
            }
        }
        return $von;
    }

    /** Text GPX z knižnice podľa cesty (`media/subory/…gpx`); null = súbor sa nenašiel. */
    public function obsahGpx(string $cesta): ?string
    {
        return $this->kniznica->obsahGpx($cesta);
    }

    /** Popis fotky knižnice podľa cesty v článku (predvyplnenie obrazok_popis). */
    public function popisFotky(string $cesta): string
    {
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            if (Kniznica::webCesta($m, Kniznica::SIRKA_CLANKU) === $cesta) {
                return $m['popis'];
            }
        }
        return '';
    }

    /** @param array<string, mixed> $ja */
    private function fotky(Poziadavka $p, array $ja): Odpoved
    {
        // Filter roka a zoradenie sú len pohľad na zoznam (nič sa nemení). Dátum fotky = dátum fotenia, inak dátum nahratia.
        $vsetky = $this->kniznica->zoznam('fotka');
        foreach ($vsetky as &$m) {
            $d = GaleriaDatum::urci(null, $m['datum_fotenia'], null, $m['nahrate']);
            $m['datum'] = $d['datum'];
            $m['datum_zdroj'] = $d['zdroj'];
        }
        unset($m);
        $datumy = array_column($vsetky, 'datum');
        $rok = GaleriaDatum::filterRoka($p->get('rok'));
        $zoradit = GaleriaDatum::zoradenie($p->get('zoradit'), SablonyMedia::ZORADENIE_FOTIEK);
        $zobrazit = [];
        foreach (GaleriaDatum::poradie($datumy, $zoradit) as $i) {
            if (GaleriaDatum::vyhovuje($vsetky[$i]['datum'], $rok)) {
                $zobrazit[] = $vsetky[$i];
            }
        }
        $obsah = Sablony::flash($this->relacia->vezmiSpravu())
            . SablonyMedia::fotky($this->cesta, $this->relacia->csrfToken(), $zobrazit, $this->pouzitia('fotka'),
                ['rok' => $rok, 'zoradit' => $zoradit, 'roky' => GaleriaDatum::roky($datumy), 'celkom' => count($vsetky)]);
        return $this->stranka('Fotky', $obsah, $ja, 'fotky');
    }
    /** @param array<string, mixed> $ja */
    private function nahratFotky(Poziadavka $p, array $ja): Odpoved
    {
        $subory = $p->subory('fotky');
        if ($subory === [] || (count($subory) === 1 && $subory[0]['chyba'] === UPLOAD_ERR_NO_FILE)) {
            throw new DomainException('Vyberte aspoň jednu fotku.');
        }
        if (count($subory) > self::MAX_NARAZ) {
            throw new DomainException('Naraz sa dá nahrať najviac ' . self::MAX_NARAZ . ' fotiek.');
        }
        $popis = Kniznica::overPopis($p->post('popis'), 200);
        $ok = 0;
        $chyby = [];
        $nove = [];
        // datumy[i] = dátum fotenia i-teho súboru, ktorý prečítal prehliadač pred zmenšením (prázdny = neznámy)
        $datumy = is_array($p->post['datumy'] ?? null) ? array_values($p->post['datumy']) : [];
        foreach (array_values($subory) as $i => $s) {
            $meno = Kniznica::cisteMeno($s['meno']);
            try {
                self::overNahratie($s);
                $datum = is_string($datumy[$i] ?? null) ? $datumy[$i] : '';
                $nove[] = $this->kniznica->pridajFotku($s['cesta'], $meno, $popis, (int) $ja['id'], $datum);
                $ok++;
            } catch (DomainException $e) {
                $chyby[] = ($meno !== '' ? $meno : 'súbor') . ': ' . $e->getMessage();
            }
        }
        $sprava = $ok > 0 ? 'Nahraté fotky: ' . $ok . '.' : '';
        if ($chyby !== []) {
            $this->relacia->nastavSpravu('!' . trim($sprava . ' Nenahrané: ' . implode(' ', $chyby)));
        } else {
            $this->relacia->nastavSpravu($sprava . ' Fotky sú pripravené v 2–3 veľkostiach, bez údajov o polohe (EXIF).');
        }
        return Odpoved::presmeruj($this->cesta . '?a=fotky');
    }

    private function upravit(Poziadavka $p, string $kam): Odpoved
    {
        $m = $this->polozka($p, $kam);
        if ($kam === 'fotky' && array_key_exists('datum', $p->post)) { // dátum sa overí skôr, než sa čokoľvek uloží
            $this->kniznica->upravDatum($m['id'], $p->post('datum'));
        }
        $this->kniznica->upravPopis($m['id'], $p->post('popis'));
        $this->relacia->nastavSpravu($kam === 'fotky' ? 'Popis fotky je uložený.' : 'Názov súboru je uložený.');
        return Odpoved::presmeruj($this->cesta . '?a=' . $kam);
    }

    private function zmazat(Poziadavka $p, string $kam): Odpoved
    {
        $m = $this->polozka($p, $kam);
        $this->kniznica->zmaz($m['id']);
        $this->relacia->nastavSpravu(($kam === 'fotky' ? 'Fotka je zmazaná' : 'Súbor je zmazaný')
            . '. Z webu zmizne pri ďalšom zverejnení.');
        return Odpoved::presmeruj($this->cesta . '?a=' . $kam);
    }

    /** @param array<string, mixed> $ja */
    private function galeria(array $ja, ?array $fotky = null, array $chyby = [], string $sprava = '', int $status = 200,
        string $nahlad = '', string $rok = '', string $zoradit = 'vlastne', ?string $datumAlbumu = null): Odpoved
    {
        $album = $this->galeria->najdi();
        if ($album === null) {
            return $this->stranka('Galéria', Sablony::sprava('Galéria v databáze chýba (najprv treba importovať data/*.json).', true), $ja, 'galeria', 404);
        }
        $fotky = $fotky ?? array_values($album['data']['fotky'] ?? []);
        $datumAlbumu ??= is_string($album['data']['datum'] ?? null) ? $album['data']['datum'] : '';
        // Dátum každej fotky sa počíta naživo (ručný, z fotoaparátu, albumu, nahratia), aby bol vidieť aj pred uložením.
        $media = $this->mediaDatumy();
        $datumy = [];
        foreach ($fotky as $i => $f) {
            // ručný dátum: z uloženej fotky (datum_zdroj = rucne) alebo z odoslaného formulára (datum_rucne)
            $rucne = is_string($f['datum_rucne'] ?? null) ? $f['datum_rucne']
                : (($f['datum_zdroj'] ?? '') === 'rucne' && is_string($f['datum'] ?? null) ? $f['datum'] : '');
            $fotky[$i]['datum_rucne'] = $rucne;
            $m = $media[(string) ($f['subor'] ?? '')] ?? ['fotenie' => null, 'nahrate' => null];
            $datumy[$i] = GaleriaDatum::urci(GaleriaDatum::platny(trim($rucne)) ? trim($rucne) : null, $m['fotenie'],
                GaleriaDatum::platny($datumAlbumu) ? $datumAlbumu : null, $m['nahrate']);
        }
        $obsah = ($sprava !== '' ? $sprava : Sablony::flash($this->relacia->vezmiSpravu()))
            . SablonyMedia::galeria($this->cesta, $this->relacia->csrfToken(), $album, $fotky,
                $chyby, $this->fotkyPreGaleriu(), $this->nahladyAdmin(), $this->adresaNahladu($nahlad), $datumy, $datumAlbumu,
                ['rok' => $rok, 'zoradit' => $zoradit, 'roky' => GaleriaDatum::roky(array_column($datumy, 'datum'))]);
        return $this->stranka('Galéria', $obsah, $ja, 'galeria', $status);
    }

    /** @param array<string, mixed> $ja */
    private function ulozGaleriu(Poziadavka $p, array $ja): Odpoved
    {
        $krok = in_array($p->post('krok'), ['ulozit', 'nahlad', 'zverejnit'], true) ? $p->post('krok') : 'ulozit';
        $riadky = is_array($p->post['fotky'] ?? null) ? $p->post['fotky'] : [];
        $fotky = [];
        $pozicia = 0;
        foreach (array_slice($riadky, 0, 500, true) as $i => $r) {
            if (!is_array($r)) {
                continue;
            }
            // Číslo, ktoré mal riadok pri otvorení formulára (1, 2, …). Berie sa z kľúča riadka, nie z miesta v odoslaní:
            // pri zobrazení zoradenom podľa dátumu idú riadky v inom poradí, ale kľúč ostáva pôvodné poradie v albume.
            $pozicia = is_int($i) ? $i + 1 : $pozicia + 1;
            if (($r['odobrat'] ?? '') === '1') {
                continue;
            }
            $poradie = is_numeric($r['poradie'] ?? null) ? (float) $r['poradie'] : (float) $pozicia;
            // Pri rovnakom čísle vyhrá presunutá fotka: posunutá vyššie ide pred pôvodnú, posunutá nižšie za ňu
            // (fotka 3 prepísaná na 1 je prvá, fotka 1 prepísaná na 3 je tretia).
            $smer = $poradie < $pozicia ? 0 : ($poradie > $pozicia ? 2 : 1);
            $fotky[] = ['r' => $r, 'poradie' => $poradie, 'smer' => $smer, 'i' => count($fotky)];
        }
        usort($fotky, static fn (array $a, array $b): int
            => [$a['poradie'], $a['smer'], $a['i']] <=> [$b['poradie'], $b['smer'], $b['i']]);
        $fotky = array_map(static fn (array $f): array => $f['r'], $fotky);
        $povolene = $this->fotkyPreGaleriu();
        $pridat = $p->post('pridat');
        if ($pridat !== '') {
            $fotky[] = ['subor' => $pridat, 'popis' => $this->popisPodlaCesty($pridat), 'titulok' => '', 'vyrez' => ''];
        }
        // Dátum albumu: pole chýba = ostáva doterajší, prázdne = zmaže sa, inak musí byť platný deň.
        $datumAlbumu = null;
        if (array_key_exists('datum_albumu', $p->post)) {
            [$den, $chybaAlbumu] = GaleriaDatum::overDen($p->post('datum_albumu'), $this->galeria->dnes());
            if ($chybaAlbumu !== null) {
                return $this->galeria($ja, array_values($fotky), [], Sablony::sprava('Dátum albumu: ' . $chybaAlbumu, true), 422,
                    datumAlbumu: trim($p->post('datum_albumu')));
            }
            $datumAlbumu = $den ?? '';
        }
        $stary = $this->galeria->najdi();
        $platnyAlbum = $datumAlbumu ?? (is_string($stary['data']['datum'] ?? null) ? $stary['data']['datum'] : null);
        [$overene, $chyby] = Galeria::overFotky($fotky, array_keys($povolene), $this->mediaDatumy(),
            $platnyAlbum === '' ? null : $platnyAlbum, $this->galeria->dnes());
        if ($chyby !== []) {
            return $this->galeria($ja, $overene, $chyby, Sablony::sprava('Galéria sa neuložila, doplňte alebo opravte označené fotky.', true), 422,
                datumAlbumu: $datumAlbumu);
        }
        $id = $this->galeria->uloz($overene, (int) $p->post('verzia'), (int) $ja['id'], $datumAlbumu);
        if ($krok === 'zverejnit') {
            try {
                $this->zverejnenie->zverejni(fn () => $this->galeria->oznacZverejnene((int) $ja['id']));
                $this->relacia->nastavSpravu('Galéria je zverejnená na webe.');
            } catch (DomainException $e) {
                $this->relacia->nastavSpravu('!' . $e->getMessage());
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Galéria je uložená, ale zverejnenie zlyhalo, na webe sa nič nezmenilo.');
            }
        } elseif ($krok === 'nahlad') {
            try {
                $pid = $this->zverejnenie->nahlad($id, (string) $this->galeria->pracovnaVerzia(), $this->adresaNahladu);
                $this->relacia->pridajNahlad($pid);
                $this->relacia->nastavSpravu('Galéria je uložená.');
                return Odpoved::presmeruj($this->cesta . '?a=galeria&nahlad=' . $pid);
            } catch (Throwable $e) {
                self::log($e);
                $this->relacia->nastavSpravu('!Galéria je uložená, ale náhľad sa nepodarilo pripraviť.');
            }
        } else {
            $this->relacia->nastavSpravu('Galéria je uložená. Na webe sa prejaví po zverejnení.');
        }
        return Odpoved::presmeruj($this->cesta . '?a=galeria');
    }

    /** @param array<string, mixed> $ja */
    private function zahoditGaleriu(array $ja): Odpoved
    {
        $this->galeria->zahodZmeny((int) $ja['id']);
        $this->relacia->nastavSpravu('Neuverejnené zmeny galérie sú zahodené.');
        return Odpoved::presmeruj($this->cesta . '?a=galeria');
    }

    /** @param array<string, mixed> $ja */
    private function subory(array $ja): Odpoved
    {
        $obsah = Sablony::flash($this->relacia->vezmiSpravu())
            . SablonyMedia::subory($this->cesta, $this->relacia->csrfToken(), $this->kniznica->zoznam('subor'), $this->pouzitia('subor'));
        return $this->stranka('Súbory na stiahnutie', $obsah, $ja, 'subory');
    }

    /** @param array<string, mixed> $ja */
    private function nahratSubor(Poziadavka $p, array $ja): Odpoved
    {
        $s = $p->subory('subor')[0] ?? null;
        if ($s === null || $s['chyba'] === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Vyberte súbor.');
        }
        self::overNahratie($s);
        $this->kniznica->pridajSubor($s['cesta'], $s['meno'], $p->post('nazov'), (int) $ja['id']);
        $this->relacia->nastavSpravu('Súbor je nahratý. Na webe bude po ďalšom zverejnení.');
        return Odpoved::presmeruj($this->cesta . '?a=subory');
    }

    /** Súbor z úložiska pre administráciu (?a=media_subor&f=<meno>): len registrované mená. */
    private function suborAdmin(Poziadavka $p): Odpoved
    {
        $s = $this->kniznica->suborPreAdmin($p->get('f'));
        if ($s === null) {
            return new Odpoved(404, 'Nenájdené', ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $hlavicky = ['Content-Type' => $s['typ'], 'Cache-Control' => 'private, max-age=3600'];
        if (!str_starts_with($s['typ'], 'image/')) {
            $hlavicky['Content-Disposition'] = 'attachment; filename="' . basename($s['cesta']) . '"';
        }
        return new Odpoved(200, (string) file_get_contents($s['cesta']), $hlavicky);
    }

    /** @param array{meno:string, cesta:string, chyba:int} $s */
    private static function overNahratie(array $s): void
    {
        $chyba = Limity::chybaNahratia($s['chyba']);
        if ($chyba !== null) {
            throw new DomainException($chyba);
        }
    }

    /** @return array<string, mixed> */
    private function polozka(Poziadavka $p, string $kam): array
    {
        $id = filter_var($p->post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $m = $id === false ? null : $this->kniznica->najdi($id);
        if ($m === null || $m['druh'] !== ($kam === 'fotky' ? 'fotka' : 'subor')) {
            throw new DomainException('Položka neexistuje.');
        }
        return $m;
    }

    /**
     * Povolené fotky galérie: galeria/* z repa + najväčší variant každej fotky knižnice. [cesta => popis].
     * @return array<string, string>
     */
    private function fotkyPreGaleriu(): array
    {
        $von = [];
        foreach (scandir($this->zdroj . '/galeria') ?: [] as $f) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(jpe?g|png|webp)$/Di', $f) && is_file($this->zdroj . '/galeria/' . $f)) {
                $von['galeria/' . $f] = 'galeria/' . $f;
            }
        }
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            $von[Kniznica::webCesta($m)] = ($m['popis'] !== '' ? $m['popis'] : $m['povodne_meno']) . ' (' . $m['sirka'] . '×' . $m['vyska'] . ')';
        }
        return $von;
    }

    /**
     * Dátumy fotiek knižnice podľa cesty v galérii: fotenie (z fotoaparátu alebo upravené ručne) a nahratie.
     * @return array<string, array{fotenie: ?string, nahrate: ?string}>
     */
    private function mediaDatumy(): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            $von[Kniznica::webCesta($m)] = ['fotenie' => $m['datum_fotenia'], 'nahrate' => $m['nahrate']];
        }
        return $von;
    }

    /** [cesta v galérii => meno náhľadového variantu pre administráciu] @return array<string, string> */
    private function nahladyAdmin(): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            $von[Kniznica::webCesta($m)] = Kniznica::nahladovy($m);
        }
        return $von;
    }

    private function popisPodlaCesty(string $cesta): string
    {
        foreach ($this->kniznica->zoznam('fotka') as $m) {
            if (Kniznica::webCesta($m) === $cesta) {
                return $m['popis'];
            }
        }
        return '';
    }

    /** @return array<int, list<string>> [id => kde sa používa] */
    private function pouzitia(string $druh): array
    {
        $von = [];
        foreach ($this->kniznica->zoznam($druh) as $m) {
            $von[$m['id']] = $this->kniznica->pouzitie($m);
        }
        return $von;
    }

    /** Adresa náhľadu galérie (úvod webu klubu), len pre náhľad tejto relácie. */
    private function adresaNahladu(string $pid): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $pid) || !$this->relacia->smieNahlad($pid)) {
            return null;
        }
        return $this->adresaNahladu . $pid . '/' . $this->zverejnenie->priecinokWebu('klub') . '/galeria/';
    }

    /** @param array<string, mixed> $ja */
    private function stranka(string $titul, string $obsah, array $ja, string $sekcia, int $status = 200): Odpoved
    {
        return new Odpoved($status, Sablony::stranka($titul, $obsah, $this->cesta, $this->relacia->csrfToken(), $ja, $sekcia, ['nahravanie.js']));
    }

    private static function log(Throwable $e): void
    {
        error_log('Administrácia Čergovrun (médiá): ' . $e->getMessage() . ' v ' . $e->getFile() . ':' . $e->getLine());
    }
}
