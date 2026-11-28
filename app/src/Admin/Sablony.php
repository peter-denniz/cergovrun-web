<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

/**
 * Jednoduché HTML stránky prihlásenia, obnovy hesla, pozvánky a správy používateľov.
 * Rámec administrácie (menu, vzhľad) príde v kroku 5. Všetok text ide cez e().
 */
final class Sablony
{
    public static function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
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

    /** @param array<string, mixed>|null $ja */
    public static function stranka(string $titul, string $obsah, string $cesta, string $csrf, ?array $ja = null): string
    {
        $hlavicka = '';
        if ($ja !== null) {
            $hlavicka = '<header><span>' . self::e($ja['meno'] !== '' ? $ja['meno'] : $ja['email']) . ' · '
                . self::e(Roly::NAZOV[$ja['rola']] ?? $ja['rola']) . '</span>'
                . '<nav><a href="' . self::e($cesta) . '">Prehľad</a>'
                . (Roly::smie($ja['rola'], 'pouzivatelia') ? ' <a href="' . self::e($cesta) . '?a=pouzivatelia">Používatelia</a>' : '')
                . '</nav><form method="post" action="' . self::e($cesta) . '?a=odhlasenie">' . self::csrf($csrf)
                . '<button type="submit">Odhlásiť</button></form></header>';
        }
        return '<!doctype html><html lang="sk"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($titul) . ' – Administrácia Čergovrun</title><style>'
            . 'body{font-family:system-ui,sans-serif;margin:0;background:#f4f5f2;color:#1d2a1f}'
            . 'main{max-width:46rem;margin:2rem auto;padding:0 1rem}'
            . 'header{display:flex;gap:1rem;align-items:center;flex-wrap:wrap;padding:.6rem 1rem;background:#1f4d2b;color:#fff}'
            . 'header nav{flex:1}header a{color:#fff;margin-right:.8rem}'
            . 'form.ram{background:#fff;padding:1.2rem;border-radius:8px;display:grid;gap:.7rem;max-width:24rem}'
            . 'label{display:grid;gap:.25rem}input,select,button{font:inherit;padding:.45rem}'
            . 'button{cursor:pointer}.chyba{color:#9b1c1c;font-weight:600}.sprava{color:#1f4d2b;font-weight:600}'
            . 'table{border-collapse:collapse;width:100%;background:#fff}td,th{padding:.4rem;border-bottom:1px solid #ddd;text-align:left}'
            . 'td form{display:inline}'
            . '</style></head><body>' . $hlavicka . '<main><h1>' . self::e($titul) . '</h1>' . $obsah . '</main></body></html>';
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
