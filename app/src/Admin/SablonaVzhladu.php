<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Cergovrun\Generator\Vzhlad;

/** HTML obrazovky Vzhľad webu (krok 11). Všetok text ide cez Sablony::e, každý formulár nesie CSRF token. */
final class SablonaVzhladu
{
    /**
     * @param array<string, string> $weby kľúč webu => názov
     * @param list<array{stranka:string, sk:string, en:string}> $riadky
     * @param list<string> $chybyMenu
     * @param array<string, mixed> $patika model pätičky (polia ako v Nastavenia::overPatiku)
     * @param list<string> $chybyPatika
     * @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $historiaMenu
     * @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $historiaPatika
     * @param array{riadky:list<array{id:string, zobraz:bool}>, nahlad:list<array{id:string, pevna:bool, zobraz:bool}>, nastavene:bool,
     *   chyby:list<string>, info:string, upozornenia:list<string>, historia:list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}>}|null $sekcie
     *   sekcie hlavnej stránky webu (null = web nemá sekcie, ktoré sa dajú meniť)
     */
    public static function stranka(string $cesta, string $csrf, array $weby, string $web, array $riadky, bool $menuNastavene, array $chybyMenu,
        string $infoMenu, array $patika, bool $patikaNastavena, array $chybyPatika, array $historiaMenu, array $historiaPatika, ?array $sekcie = null, array $vlastne = []): string
    {
        $e = Sablony::e(...);
        $vyber = '<nav class="listy" aria-label="Web">';
        foreach ($weby as $kluc => $nazov) {
            $vyber .= '<a class="tlacidlo' . ($kluc === $web ? ' hlavne' : '') . '" href="' . $e($cesta) . '?a=vzhlad&amp;web=' . $e($kluc) . '"'
                . ($kluc === $web ? ' aria-current="page"' : '') . '>' . $e($nazov) . '</a>';
        }
        $vyber .= '</nav>';

        // Jedna lišta pre celú stránku: tlačidlá všetkých troch formulárov (menu, sekcie, pätička), označené podľa časti.
        $lista = new Lista('Vzhľad webu: ' . ($weby[$web] ?? $web), $sekcie === null ? ['f-menu', 'f-patika'] : ['f-menu', 'f-sekcie', 'f-patika']);
        $lista->neulozene($chybyMenu !== [] || $infoMenu !== '' || $chybyPatika !== [] || ($sekcie !== null && ($sekcie['chyby'] !== [] || $sekcie['info'] !== '')));
        $lista->hlavne(Lista::tlacidlo('Uložiť a zverejniť menu', 'f-menu', 'akcia', 'uloz', 'hlavne'));
        $lista->dalsie('<p class="lista-skupina">Menu</p>' . Lista::tlacidlo('Vrátiť pôvodné menu zo šablóny', 'f-menu', 'akcia', 'reset', 'nebezpecne'));
        if ($sekcie !== null) {
            $lista->hlavne(Lista::tlacidlo('Uložiť a zverejniť poradie sekcií', 'f-sekcie', 'akcia', 'uloz', 'hlavne'));
            $lista->dalsie('<p class="lista-skupina">Sekcie hlavnej stránky</p>' . Lista::tlacidlo('Obnoviť náhľad', 'f-sekcie', 'akcia', 'nahlad')
                . Lista::tlacidlo('Vrátiť pôvodné poradie zo šablóny', 'f-sekcie', 'akcia', 'reset', 'nebezpecne'));
        }
        $lista->hlavne(Lista::tlacidlo('Uložiť a zverejniť pätičku', 'f-patika', 'akcia', 'uloz', 'hlavne'));
        $lista->dalsie('<p class="lista-skupina">Pätička</p>' . Lista::tlacidlo('Vrátiť pôvodné pätičky zo šablón', 'f-patika', 'akcia', 'reset', 'nebezpecne'));
        $lista->info('Každé tlačidlo uloží len svoju časť; neuložené zmeny v ostatných častiach ostanú len vo formulári.');
        $lista->odkaz('Menu', '#f-menu')->odkaz('Sekcie', $sekcie === null ? '' : '#sekcie')->odkaz('Pätička', '#f-patika');
        $lista->odkaz('História (všetky zmeny)', $cesta . '?a=historia');

        return $lista->obal($vyber . '<h2>Menu webu: ' . $e($weby[$web] ?? $web) . '</h2>'
            . '<p class="male">' . ($menuNastavene ? 'Menu je nastavené tu.' : 'Zatiaľ sa používa menu zo šablóny (tabuľka dole ho ukazuje).')
            . ' Každý web (klub, Beh hrebeňom, Umirak, nové preteky) má vlastné menu: po uložení sa zmena hneď zverejní len na tomto webe, ak nezaškrtnete „na všetkých weboch“.'
            . ' Položka môže byť stránka webu, kotva na stránke (stránka + #kotva, napr. klub-dane = časť o 2 % v O klube) alebo vlastný odkaz'
            . ' (https://… alebo cesta na webe, napr. /klub/); vyplňte len polia pre zvolený druh.'
            . ' Šípky ↑ ↓ menia poradie len vo formulári, na web ide až po uložení.'
            . ' Anglický názov sa použije len na anglickej stránke Behu hrebeňom (odkaz EN vpravo v jeho menu); ak je prázdny, vezme sa základný anglický názov.</p>'
            . self::chyby($chybyMenu) . Sablony::sprava($infoMenu)
            . self::menu($cesta, $csrf, $web, $riadky, $vlastne)
            . self::historia($cesta, $csrf, $web, 'Zmeny menu', $historiaMenu)
            . ($sekcie === null ? '' : self::sekcie($cesta, $csrf, $web, $weby[$web] ?? $web, $sekcie))
            . '<h2>Pätička (spoločná pre všetky weby)</h2>'
            . '<p class="male">' . ($patikaNastavena ? 'Pätička je nastavená tu.' : 'Zatiaľ sa používajú pätičky zo šablón.')
            . ' Ak vyplníte aspoň jedno pole, nahradí pätičky na všetkých weboch; všetko prázdne = pôvodné pätičky. Adresy musia začínať http:// alebo https://.</p>'
            . self::chyby($chybyPatika)
            . self::patika($cesta, $csrf, $web, $patika)
            . self::historia($cesta, $csrf, $web, 'Zmeny pätičky', $historiaPatika));
    }

    /** @param list<string> $chyby */
    private static function chyby(array $chyby): string
    {
        if ($chyby === []) {
            return '';
        }
        return '<div class="chyba" role="alert"><ul>' . implode('', array_map(static fn (string $c): string => '<li>' . Sablony::e($c) . '</li>', $chyby)) . '</ul></div>';
    }

    /** @param list<array{stranka:string, sk:string, en:string}> $riadky */
    /** @param array<string, string> $vlastne zverejnené vlastné stránky [vlastna:<id> => názov] */
    private static function menu(string $cesta, string $csrf, string $web, array $riadky, array $vlastne = []): string
    {
        $e = Sablony::e(...);
        $h = '<form class="editor" id="f-menu" method="post" action="' . $e($cesta) . '?a=vzhlad_menu">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="web" value="' . $e($web) . '">'
            . '<button type="submit" name="akcia" value="uloz" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px">Uložiť</button>';
        $posledny = count($riadky) - 1;
        foreach ($riadky as $i => $r) {
            $moznosti = '<option value="">– vyberte stránku –</option>';
            foreach (Vzhlad::STRANKY as $kluc => [, , $sk]) {
                $moznosti .= '<option value="' . $e($kluc) . '"' . ($kluc === $r['stranka'] ? ' selected' : '') . '>' . $e($sk) . '</option>';
            }
            foreach ($vlastne as $kluc => $nazov) {
                $moznosti .= '<option value="' . $e($kluc) . '"' . ($kluc === $r['stranka'] ? ' selected' : '') . '>Vlastná: ' . $e($nazov) . '</option>';
            }
            $typ = $r['typ'] ?? 'stranka';
            $druhy = '';
            foreach (['stranka' => 'Stránka webu', 'kotva' => 'Kotva na stránke', 'odkaz' => 'Vlastný odkaz'] as $k => $nazov) {
                $druhy .= '<option value="' . $k . '"' . ($k === $typ ? ' selected' : '') . '>' . $nazov . '</option>';
            }
            $h .= '<div class="riadok">'
                . '<label>Druh položky <select name="polozka[' . $i . '][typ]">' . $druhy . '</select></label>'
                . '<label>Stránka <select name="polozka[' . $i . '][stranka]">' . $moznosti . '</select></label>'
                . '<label>Kotva <input type="text" title="Len pre druh Kotva na stránke, napr. klub-dane" name="polozka[' . $i . '][kotva]" value="' . $e($r['kotva'] ?? '')
                . '" maxlength="' . Vzhlad::MAX_KOTVA . '" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="klub-dane"></label>'
                . '<label>Odkaz <input type="text" title="Len pre druh Vlastný odkaz" name="polozka[' . $i . '][url]" value="' . $e($r['url'] ?? '')
                . '" maxlength="' . Vzhlad::MAX_URL . '" placeholder="https://… alebo /cesta/"></label>'
                . '<label>Názov (SK) <input type="text" name="polozka[' . $i . '][sk]" value="' . $e($r['sk']) . '" maxlength="' . Vzhlad::MAX_NAZOV . '"></label>'
                . '<label class="en">Názov (EN) <input type="text" name="polozka[' . $i . '][en]" value="' . $e($r['en']) . '" maxlength="' . Vzhlad::MAX_NAZOV . '"></label>'
                . '<label class="zvyrazni"><input type="checkbox" name="polozka[' . $i . '][zvyraznit]" value="1"' . (!empty($r['zvyraznit']) ? ' checked' : '') . '> Zvýrazniť</label>'
                . '<span class="nastroje">'
                . '<button type="submit" name="akcia" value="hore:' . $i . '"' . ($i === 0 ? ' disabled' : '') . ' aria-label="Posunúť položku ' . ($i + 1) . ' vyššie">↑</button>'
                . '<button type="submit" name="akcia" value="dole:' . $i . '"' . ($i === $posledny ? ' disabled' : '') . ' aria-label="Posunúť položku ' . ($i + 1) . ' nižšie">↓</button>'
                . '<button type="submit" name="akcia" value="odobrat:' . $i . '" class="nebezpecne" aria-label="Odobrať položku ' . ($i + 1) . '">Odobrať</button>'
                . '</span></div>';
        }
        return $h . '<p><label><input type="checkbox" name="vsetky" value="1"> Použiť toto menu (poradie aj názvy) na všetkých weboch</label></p>'
            . '<div class="tlacidla"><button type="submit" name="akcia" value="pridat"' . (count($riadky) >= Vzhlad::MAX_POLOZIEK ? ' disabled' : '') . '>+ Pridať položku</button></div></form>';
    }

    /** Názov sekcie po slovensky; úvodný panel a neznáme id majú vlastný text. */
    private static function nazovSekcie(string $id): string
    {
        return $id === Vzhlad::SEKCIA_PEVNA ? 'Úvodný panel (nadpis a úvod stránky)' : (Vzhlad::NAZVY_SEKCII[$id] ?? $id);
    }

    /**
     * Sekcie hlavnej stránky: poradie ↑ ↓ (tlačidlá, bez JavaScriptu), zaškrtnutie Zobraziť a náhľad poradia.
     * @param array<string, mixed> $m model, pozri stranka()
     */
    private static function sekcie(string $cesta, string $csrf, string $web, string $nazovWebu, array $m): string
    {
        $e = Sablony::e(...);
        $h = '<h2 id="sekcie">Sekcie hlavnej stránky: ' . $e($nazovWebu) . '</h2>'
            . '<p class="male">' . ($m['nastavene'] ? 'Poradie a viditeľnosť sú nastavené tu.' : 'Zatiaľ platí poradie zo šablóny, všetky sekcie sú vidieť.')
            . ' Šípky ↑ ↓ menia poradie len vo formulári (na web ide až po uložení), „Obnoviť náhľad“ prepočíta náhľad po zmene zaškrtnutia.'
            . ' Skrytá sekcia sa na webe nezobrazí, ale ostane v zdrojovom kóde stránky. Úvodný panel s nadpisom ostáva vždy prvý a viditeľný.'
            . ' Zmena sa na webe prejaví po uložení a zverejnení.</p>'
            . self::chyby($m['chyby']) . Sablony::sprava($m['info']);
        $h .= '<form class="editor" id="f-sekcie" method="post" action="' . $e($cesta) . '?a=vzhlad_sekcie#sekcie">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="web" value="' . $e($web) . '">'
            . '<button type="submit" name="akcia" value="uloz" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px">Uložiť</button>'
            . '<ol class="sekcie">';
        $posledny = count($m['riadky']) - 1;
        foreach ($m['riadky'] as $i => $r) {
            $n = $e(self::nazovSekcie($r['id']));
            $h .= '<li><span class="nazov">' . $n . '</span>'
                . '<input type="hidden" name="sekcia[' . $i . '][id]" value="' . $e($r['id']) . '">'
                . '<label class="zaskrtnutie"><input type="checkbox" name="sekcia[' . $i . '][zobraz]" value="1"' . ($r['zobraz'] ? ' checked' : '')
                . ' aria-label="Zobraziť sekciu ' . $n . '"> Zobraziť</label>'
                . '<span class="nastroje">'
                . '<button type="submit" name="akcia" value="hore:' . $i . '"' . ($i === 0 ? ' disabled' : '') . ' aria-label="Posunúť sekciu ' . $n . ' vyššie">↑</button>'
                . '<button type="submit" name="akcia" value="dole:' . $i . '"' . ($i === $posledny ? ' disabled' : '') . ' aria-label="Posunúť sekciu ' . $n . ' nižšie">↓</button>'
                . '</span></li>';
        }
        $h .= '</ol>';
        if ($m['upozornenia'] !== []) {
            $h .= '<div class="upozornenie" role="status"><p>Pozor, odkaz v menu bude ukazovať na skrytú sekciu:</p><ul>'
                . implode('', array_map(static fn (string $u): string => '<li>' . Sablony::e($u) . '</li>', $m['upozornenia'])) . '</ul>'
                . '<p class="male">Menu upravíte vyššie (Vzhľad webu, Menu). Skrytie sa dá uložiť aj tak.</p></div>';
        }
        $h .= '<h3>Náhľad poradia na webe</h3><ol class="nahlad-poradia">';
        foreach ($m['nahlad'] as $b) {
            $n = $e(self::nazovSekcie($b['id']));
            $h .= '<li>' . ($b['zobraz'] ? $n : '<s>' . $n . '</s> (skrytá)') . ($b['pevna'] ? ' (pevné miesto)' : '') . '</li>';
        }
        return $h . '</ol></form>'
            . self::historia($cesta, $csrf, $web, 'Zmeny poradia sekcií', $m['historia']);
    }

    /** @param array<string, mixed> $p */
    private static function patika(string $cesta, string $csrf, string $web, array $p): string
    {
        $e = Sablony::e(...);
        $pole = static fn (string $nazov, string $meno, string $hodnota, bool $en = false, string $typ = 'text'): string
            => '<div class="pole' . ($en ? '" lang="en' : '') . '"><label>' . $e($nazov) . ' <input type="' . $typ . '" name="' . $e($meno) . '" value="' . $e($hodnota)
                . '" maxlength="' . Vzhlad::MAX_URL . '"></label></div>';
        $h = '<form class="editor" id="f-patika" method="post" action="' . $e($cesta) . '?a=vzhlad_patika">' . Sablony::csrf($csrf)
            . '<input type="hidden" name="web" value="' . $e($web) . '">'
            . '<button type="submit" name="akcia" value="uloz" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px">Uložiť</button>';
        foreach (['text' => 'Text pätičky (© …)', 'kontakt' => 'Kontakt', 'adresa' => 'Adresa'] as $k => $nazov) {
            $h .= '<fieldset><legend>' . $e($nazov) . '</legend><div class="dvojica">' . $pole('Slovensky', $k . '_sk', $p[$k]['sk'])
                . $pole('Anglicky', $k . '_en', $p[$k]['en'], true) . '</div></fieldset>';
        }
        $h .= '<fieldset><legend>Sociálne siete (adresy)</legend>'
            . $pole('Facebook', 'facebook', $p['siete']['facebook'], false, 'url') . $pole('Instagram', 'instagram', $p['siete']['instagram'], false, 'url')
            . $pole('Strava', 'strava', $p['siete']['strava'], false, 'url') . '</fieldset><fieldset><legend>Ďalšie odkazy</legend>';
        $odkazy = array_values($p['odkazy']);
        for ($i = 0; $i < Vzhlad::MAX_ODKAZOV; $i++) {
            $o = $odkazy[$i] ?? ['sk' => '', 'en' => '', 'url' => ''];
            $h .= '<div class="riadok"><label>Názov (SK) <input type="text" name="odkaz[' . $i . '][sk]" value="' . $e($o['sk']) . '" maxlength="' . Vzhlad::MAX_NAZOV . '"></label>'
                . '<label class="en">Názov (EN) <input type="text" name="odkaz[' . $i . '][en]" value="' . $e($o['en']) . '" maxlength="' . Vzhlad::MAX_NAZOV . '"></label>'
                . '<label>Adresa <input type="text" name="odkaz[' . $i . '][url]" value="' . $e($o['url']) . '" maxlength="' . Vzhlad::MAX_URL . '"></label></div>';
        }
        return $h . '</fieldset></form>';
    }

    /** @param list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}> $zaznamy */
    private static function historia(string $cesta, string $csrf, string $web, string $nadpis, array $zaznamy): string
    {
        if ($zaznamy === []) {
            return '';
        }
        $akcie = ['uprava' => 'úprava', 'zrusenie' => 'návrat k šablóne', 'vratenie' => 'vrátenie'];
        $r = '';
        foreach ($zaznamy as $z) {
            $r .= '<tr><td>' . Sablony::e($z['kedy']) . ' UTC</td><td>' . Sablony::e($z['kto']) . '</td><td>' . Sablony::e($akcie[$z['akcia']] ?? $z['akcia'])
                . '</td><td><form method="post" action="' . Sablony::e($cesta) . '?a=vzhlad_vratit">' . Sablony::csrf($csrf)
                . '<input type="hidden" name="web" value="' . Sablony::e($web) . '"><input type="hidden" name="id" value="' . $z['id']
                . '"><button type="submit">Vrátiť stav pred touto zmenou</button></form></td></tr>';
        }
        return '<h3>' . Sablony::e($nadpis) . '</h3><table><thead><tr><th>Kedy</th><th>Kto</th><th>Čo</th><th></th></tr></thead><tbody>' . $r . '</tbody></table>';
    }

    /**
     * Model pätičky pre formulár, keď nie je nič uložené: siete ako v statickej pätičke úvodu klubu
     * (`stranky/klub/uvod.html`): Facebook, Instagram, Strava klub a odkazy O nás, 2 % dane, Beh hrebeňom, Čergovský umirak
     * s adresami zo `weby.json`; bez „Pridaj sa“ a ZASRUN. Výstup webu sa tým nemení,
     * kým pätičku nikto neuloží. @return array<string, mixed>
     */
    public static function predvolenaPatika(): array
    {
        return ['text' => ['sk' => '', 'en' => ''], 'kontakt' => ['sk' => '', 'en' => ''], 'adresa' => ['sk' => '', 'en' => ''],
            'siete' => [
                'facebook' => 'https://www.facebook.com/people/Beh-hrebe%C5%88om-%C4%8Cergova/100051324536911/',
                'instagram' => 'https://www.instagram.com/beh_hrebenom_cergova/',
                'strava' => 'https://www.strava.com/clubs/CergovRun',
            ], 'odkazy' => [
                ['sk' => 'O nás', 'en' => 'About us', 'url' => 'https://cergovrun.sk/klub/'],
                ['sk' => '2 % dane', 'en' => '2 % tax', 'url' => 'https://cergovrun.sk/klub/#klub-dane'],
                ['sk' => 'Beh hrebeňom Čergova', 'en' => 'Ridge Run of Čergov', 'url' => 'https://behhrebenomcergova.cergovrun.sk/'],
                ['sk' => 'Čergovský umirak', 'en' => '', 'url' => 'https://cergovskyumirak.cergovrun.sk/'],
            ]];
    }
}
