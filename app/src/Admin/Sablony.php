<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * Jednoduché HTML stránky prihlásenia, obnovy hesla, pozvánky a správy používateľov.
 * Rámec (stranka) od kroku 5: menu podľa roly, správy, skripty len zo self. Všetok text ide cez e().
 */
final class Sablony
{
    public static function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Panel nástrojov nad textovým poľom (admin/editor.js). `data-subory` = súbory knižnice pre tlačidlo „Odkaz na súbor“
     * ako [[cesta na webe (media/subory/…), názov], …]; bez JS ostáva panel skrytý a pole obyčajné textové pole.
     * @param array<string, string> $subory [cesta => názov]
     */
    public static function panelEditora(string $idPola, array $subory = [], bool $bezNadpisu = false): string
    {
        $zoznam = [];
        foreach ($subory as $cesta => $nazov) {
            $zoznam[] = [(string) $cesta, (string) $nazov];
        }
        return '<div class="nastroje" data-pre="' . self::e($idPola) . '"' . ($bezNadpisu ? ' data-bez-nadpisu' : '')
            . ' data-subory="' . self::e(json_encode($zoznam, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '" hidden></div>';
    }

    public static function csrf(string $token): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e($token) . '">';
    }

    public static function sprava(?string $sprava, bool $chyba = false): string
    {
        if ($sprava === null || $sprava === '') {
            return '';
        }
        return '<p class="' . ($chyba ? 'chyba' : 'sprava') . '" role="' . ($chyba ? 'alert' : 'status') . '">'
            . self::e($sprava) . '</p>';
    }

    /** Správa z relácie: text začínajúci „!“ je chyba (konvencia Aplikacia::nastavSpravu). */
    public static function flash(?string $sprava): string
    {
        if ($sprava === null || $sprava === '') {
            return '';
        }
        return str_starts_with($sprava, '!') ? self::sprava(substr($sprava, 1), true) : self::sprava($sprava);
    }

    /** Položky menu: akcia => [názov, oprávnenie]. Zobrazia sa len tie, na ktoré má rola oprávnenie. */
    public const MENU = [
        '' => ['Prehľad', 'prehlad'],
        'novinky' => ['Novinky', 'novinky'],
        'stranky' => ['Stránky', 'texty_stranok'],
        'fotky' => ['Fotky', 'fotky'],
        'galeria' => ['Galéria', 'fotky'],
        'subory' => ['Súbory', 'subory'],
        'preteky' => ['Preteky', 'preteky'],
        'vyzvy' => ['Výzvy', 'vyzvy_rebricek'],
        'vzhlad' => ['Vzhľad webu', 'vzhlad'],
        'historia' => ['História', 'historia'],
        'zalohy' => ['Zálohy', 'zalohy'],
        'pouzivatelia' => ['Používatelia', 'pouzivatelia'],
    ];

    /**
     * Rámec administrácie: hlavička s menu podľa roly, správa, obsah. $sekcia = akcia aktívnej položky menu.
     * @param array<string, mixed>|null $ja
     * @param list<string> $skripty súbory vedľa admin/index.php (CSP dovolí len 'self')
     */
    public static function stranka(string $titul, string $obsah, string $cesta, string $csrf, ?array $ja = null,
        string $sekcia = '', array $skripty = []): string
    {
        $hlavicka = '';
        if ($ja !== null) {
            $menu = '';
            foreach (self::MENU as $akcia => [$nazov, $opravnenie]) {
                if (Roly::smie((string) $ja['rola'], $opravnenie)) {
                    $menu .= '<a href="' . self::e($cesta) . ($akcia === '' ? '' : '?a=' . self::e($akcia)) . '"'
                        . ($akcia === $sekcia ? ' aria-current="page"' : '') . '>' . self::e($nazov) . '</a>';
                }
            }
            $hlavicka = '<header><strong class="znacka">Čergovrun · administrácia</strong><nav>' . $menu . '</nav>'
                . '<span class="kto">' . self::e($ja['meno'] !== '' ? $ja['meno'] : $ja['email']) . ' · '
                . self::e(Roly::NAZOV[$ja['rola']] ?? $ja['rola']) . '</span>'
                . '<form method="post" action="' . self::e($cesta) . '?a=odhlasenie">' . self::csrf($csrf)
                . '<button type="submit">Odhlásiť</button></form></header>';
        }
        $js = '';
        if (str_contains($obsah, '<div class="s-listou">')) {
            // pravá lišta editora (Lista::obal): spoločné CSS a JS z admin/
            $js .= '<link rel="stylesheet" href="' . self::e($cesta . 'lista.css') . '">';
            $skripty[] = 'lista.js';
        }
        foreach ($skripty as $s) {
            $js .= '<script src="' . self::e($cesta . $s) . '" defer></script>';
        }
        return '<!doctype html><html lang="sk"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($titul) . ' – Administrácia Čergovrun</title><style>'
            . 'body{font-family:system-ui,sans-serif;margin:0;background:#f4f5f2;color:#1d2a1f;line-height:1.45}'
            . 'main{max-width:62rem;margin:1.5rem auto;padding:0 1rem}'
            . 'header{display:flex;gap:1rem;align-items:center;flex-wrap:wrap;padding:.6rem 1rem;background:#1f4d2b;color:#fff}'
            . 'header nav{flex:1;display:flex;gap:.3rem;flex-wrap:wrap}header a{color:#fff;text-decoration:none;padding:.3rem .6rem;border-radius:5px}'
            . 'header a:hover,header a[aria-current]{background:#ffffff26}.kto{font-size:.9rem;opacity:.9}header button{color:#1f4d2b}'
            . 'form.ram{background:#fff;padding:1.2rem;border-radius:8px;display:grid;gap:.7rem;max-width:24rem}'
            . 'label{display:grid;gap:.25rem}input,select,button,textarea{font:inherit;padding:.45rem}'
            . 'button,.tlacidlo{cursor:pointer;border:1px solid #9aa79c;background:#fff;border-radius:6px;color:inherit;text-decoration:none;padding:.45rem .8rem;display:inline-block}'
            . '.hlavne{background:#1f4d2b;color:#fff;border-color:#1f4d2b}.nebezpecne{color:#9b1c1c;border-color:#9b1c1c}'
            . '.chyba,.chyba-pola{color:#9b1c1c;font-weight:600}.sprava{color:#1f4d2b;font-weight:600}'
            . 'table{border-collapse:collapse;width:100%;background:#fff}td,th{padding:.45rem;border-bottom:1px solid #ddd;text-align:left;vertical-align:top}'
            . 'td form{display:inline}.male{font-size:.85rem;color:#5b665d}'
            . '.pretiahni{border:2px dashed #9aa79c;border-radius:8px;padding:1rem;background:#fff;display:grid;grid-template-columns:minmax(0,1fr);gap:.4rem;justify-items:start}.pretiahni.nad{background:#e6efe6;border-color:#1f4d2b}'
            . 'pre.json{white-space:pre-wrap;word-break:break-word;background:#f4f6f4;padding:.6rem;max-height:28rem;overflow:auto;font-size:.8rem}'
            . 'dl.udaje{display:grid;grid-template-columns:max-content 1fr;gap:.2rem 1rem}dl.udaje dd{margin:0}'
            . '.listy{display:flex;gap:.8rem;flex-wrap:wrap;align-items:end;margin-bottom:1rem}.hladanie{display:flex;gap:.5rem;align-items:end;flex-wrap:wrap}'
            . '.stav{font-size:.8rem;padding:.1rem .45rem;border-radius:4px;background:#e6e9e4;white-space:nowrap}'
            . '.stav.zverejnene{background:#d5ead9;color:#1f4d2b}.stav.zmeny{background:#fbe8c8}.stav.ukazka{background:#e3e3f3}'
            . 'form.editor{background:#fff;padding:1.2rem;border-radius:8px;display:grid;gap:.9rem}'
            . '.pole{display:grid;grid-template-columns:minmax(0,1fr);gap:.25rem}.pretiahni input[type=file]{max-width:100%}.pole label{font-weight:600}.ma-chybu input,.ma-chybu textarea,.ma-chybu select{border:2px solid #9b1c1c}'
            . 'textarea{width:100%;box-sizing:border-box;font-family:ui-monospace,Consolas,monospace;font-size:.9rem}'
            . 'label.zaskrtnutie{display:flex;gap:.5rem;align-items:center}.tlacidla,.dalsie{display:flex;gap:.6rem;flex-wrap:wrap}'
            . '.dalsie{margin-top:1rem}.nastroje{display:flex;gap:.3rem;flex-wrap:wrap}.nastroje button{padding:.2rem .6rem}.nastroje[data-pre] button,.vyber-suboru select,.vyber-suboru button{min-height:44px;min-width:44px}'
            . '.vyber-suboru{display:flex;gap:.4rem;flex-wrap:wrap;align-items:end;margin:.3rem 0;padding:.5rem;border:1px solid #9aa79c;border-radius:6px;background:#f4f6f4}.vyber-suboru label{flex:1 1 14rem;min-width:0}.vyber-suboru select{width:100%;box-sizing:border-box}'
            . '.karty{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:1rem}.karta{background:#fff;border-radius:8px;padding:1rem}'
            . 'fieldset{border:1px solid #c9d1ca;border-radius:6px;padding:.7rem;display:grid;gap:.7rem;min-width:0}legend{font-weight:600;padding:0 .4rem}'
            . '.riadok{display:grid;grid-template-columns:repeat(auto-fit,minmax(9rem,1fr));gap:.4rem;border-bottom:1px solid #e3e6e1;padding:.4rem 0;align-items:end}'
            . '.riadok label{font-size:.85rem;min-width:0}.riadok input{width:100%;box-sizing:border-box}.riadok label.en{background:#eef3fb;padding:.15rem;border-radius:4px}.riadok label.zvyrazni{display:flex;align-items:center;gap:.3rem}.riadok label.zvyrazni input{width:auto}'
            . '.sekcie{list-style:none;padding:0;margin:0 0 .8rem}.sekcie li{display:flex;gap:.6rem;align-items:center;flex-wrap:wrap;border-bottom:1px solid #e3e6e1;padding:.45rem 0}'
            . '.sekcie .nazov{flex:1 1 12rem;min-width:0}.sekcie .pevna{color:#5b665d}.upozornenie{color:#8a4b00;font-weight:600}.nahlad-poradia{margin:.3rem 0 1rem;padding-left:1.4rem}'
            . '.dvojica{display:grid;grid-template-columns:1fr 1fr;gap:.6rem}.dvojica textarea,.dvojica input{width:100%;box-sizing:border-box}'
            . '.pole input[type=text],.pole input[type=url],.pole input[type=date]{width:100%;box-sizing:border-box}'
            . '@media (max-width:600px){.dvojica{grid-template-columns:1fr}}'
            . '@media (max-width:600px){td,th{display:block;border:0}tr{display:block;border-bottom:1px solid #ddd;padding:.4rem 0}thead{display:none}}'
            . '</style>' . $js . '</head><body>' . $hlavicka . '<main><h1>' . self::e($titul) . '</h1>' . $obsah . '</main></body></html>';
    }

    public static function formPrihlasenie(string $cesta, string $csrf, string $email = ''): string
    {
        return '<form class="ram" method="post" action="' . self::e($cesta) . '?a=prihlasenie">' . self::csrf($csrf)
            . '<label>E-mail <input type="email" name="email" value="' . self::e($email) . '" required autocomplete="username"></label>'
            . '<label>Heslo <input type="password" name="heslo" required autocomplete="current-password"></label>'
            . '<button type="submit">Prihlásiť</button></form>'
            . '<p><a href="' . self::e($cesta) . '?a=zabudnute">Zabudnuté heslo</a></p>';
    }

    public static function formZabudnute(string $cesta, string $csrf): string
    {
        return '<p>Zadajte e-mail, na ktorý vám pošleme odkaz na nastavenie nového hesla (platí 1 hodinu).</p>'
            . '<form class="ram" method="post" action="' . self::e($cesta) . '?a=zabudnute">' . self::csrf($csrf)
            . '<label>E-mail <input type="email" name="email" required autocomplete="username"></label>'
            . '<button type="submit">Poslať odkaz</button></form>'
            . '<p><a href="' . self::e($cesta) . '?a=prihlasenie">Späť na prihlásenie</a></p>';
    }

    public static function formNoveHeslo(string $cesta, string $csrf, string $akcia, string $token, string $email): string
    {
        return '<p>Účet: <strong>' . self::e($email) . '</strong>. Heslo musí mať aspoň ' . Hesla::MIN_DLZKA . ' znakov.</p>'
            . '<form class="ram" method="post" action="' . self::e($cesta) . '?a=' . self::e($akcia) . '">' . self::csrf($csrf)
            . '<input type="hidden" name="t" value="' . self::e($token) . '">'
            . '<input type="hidden" name="email" value="' . self::e($email) . '" autocomplete="username">'
            . '<label>Nové heslo <input type="password" name="heslo" required minlength="' . Hesla::MIN_DLZKA
            . '" autocomplete="new-password"></label>'
            . '<label>Heslo znova <input type="password" name="heslo2" required autocomplete="new-password"></label>'
            . '<button type="submit">Nastaviť heslo</button></form>';
    }

    /**
     * @param list<array<string, mixed>> $zoznam
     * @param array<string, mixed> $ja
     */
    public static function pouzivatelia(string $cesta, string $csrf, array $zoznam, array $ja): string
    {
        $roly = static function (string $vybrana): string {
            $h = '';
            foreach (Roly::NAZOV as $kluc => $nazov) {
                $h .= '<option value="' . $kluc . '"' . ($kluc === $vybrana ? ' selected' : '') . '>' . self::e($nazov) . '</option>';
            }
            return $h;
        };
        $riadky = '';
        foreach ($zoznam as $p) {
            $id = (int) $p['id'];
            $stav = (int) $p['zablokovany'] === 1 ? 'zablokovaný' : ((int) $p['aktivny'] === 1 ? 'aktívny' : 'čaká na pozvánku');
            $akcie = '';
            if ($id !== (int) $ja['id']) {
                $akcie = '<form method="post" action="' . self::e($cesta) . '?a=rola">' . self::csrf($csrf)
                    . '<input type="hidden" name="id" value="' . $id . '"><select name="rola" aria-label="Rola">'
                    . $roly((string) $p['rola']) . '</select> <button type="submit">Zmeniť rolu</button></form> '
                    . '<form method="post" action="' . self::e($cesta) . '?a=blokovat">' . self::csrf($csrf)
                    . '<input type="hidden" name="id" value="' . $id . '">'
                    . '<input type="hidden" name="zablokovat" value="' . ((int) $p['zablokovany'] === 1 ? '0' : '1') . '">'
                    . '<button type="submit">' . ((int) $p['zablokovany'] === 1 ? 'Odblokovať' : 'Zablokovať') . '</button></form>';
                if ((int) $p['aktivny'] === 0) {
                    $akcie .= ' <form method="post" action="' . self::e($cesta) . '?a=pozvat">' . self::csrf($csrf)
                        . '<input type="hidden" name="email" value="' . self::e($p['email']) . '">'
                        . '<input type="hidden" name="meno" value="' . self::e($p['meno']) . '">'
                        . '<input type="hidden" name="rola" value="' . self::e($p['rola']) . '">'
                        . '<button type="submit">Poslať pozvánku znova</button></form>';
                }
            }
            $riadky .= '<tr><td>' . self::e($p['email']) . '</td><td>' . self::e($p['meno']) . '</td><td>'
                . self::e(Roly::NAZOV[$p['rola']] ?? $p['rola']) . '</td><td>' . $stav . '</td><td>' . $akcie . '</td></tr>';
        }
        return '<table><thead><tr><th>E-mail</th><th>Meno</th><th>Rola</th><th>Stav</th><th></th></tr></thead><tbody>'
            . $riadky . '</tbody></table><h2>Pozvať používateľa</h2>'
            . '<form class="ram" method="post" action="' . self::e($cesta) . '?a=pozvat">' . self::csrf($csrf)
            . '<label>E-mail <input type="email" name="email" required></label>'
            . '<label>Meno <input type="text" name="meno" maxlength="80"></label>'
            . '<label>Rola <select name="rola">' . $roly('redaktor') . '</select></label>'
            . '<button type="submit">Poslať pozvánku</button></form>';
    }
}
