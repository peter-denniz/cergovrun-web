<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use Cergovrun\Generator\Vzhlad;
use Closure;
use DateTimeImmutable;
use DomainException;
use PDO;

/**
 * Vzhľad webu (krok 11): menu každého webu a spoločná pätička v tabuľke adm_nastavenia.
 *
 * Kľúče: `vzhlad.menu.<web>` (JSON zoznam {stranka, sk, en}) a `vzhlad.patika` (JSON, tvar ako Vzhlad::patikaZDat).
 * Chýbajúci kľúč = nenastavené = menu a pätička zo šablón (výstup ako zo zostav.py).
 *
 * Každá zmena zapíše do adm_historia (entita `nastavenia`, `pred` = {"hodnota": predošlý text alebo null}) v tej istej
 * transakcii; volá sa v closure Zverejnenie::zverejni, takže sa potvrdí len spolu s vygenerovaním webu. vrat() obnoví
 * stav pred zvolenou zmenou ako novú zmenu. Obrazovka Histórie (krok 9) filtruje entitu `obsah`, tieto záznamy tam nie sú;
 * Vrátiť je priamo na obrazovke Vzhľad webu.
 */
final class Nastavenia
{
    public const ENTITA = 'nastavenia';
    public const KLUC_MENU = 'vzhlad.menu.';
    public const KLUC_PATIKA = 'vzhlad.patika';
    /** `vzhlad.sekcie.<web>`: JSON zoznam {id, zobraz} sekcií hlavnej stránky webu v zobrazenom poradí. */
    public const KLUC_SEKCIE = 'vzhlad.sekcie.';

    /** @param Closure(): DateTimeImmutable $teraz */
    public function __construct(private readonly PDO $db, private readonly Closure $teraz)
    {
    }

    /** @return list<array{stranka:string, sk:string, en:string}>|null null = nenastavené (menu zo šablóny) */
    public function menu(string $web): ?array
    {
        $t = $this->hodnota(self::KLUC_MENU . $web);
        return $t === null ? null : Vzhlad::menuZDat(json_decode($t, true));
    }

    /** @return list<array{id:string, zobraz:bool}>|null null = nenastavené (poradie a viditeľnosť zo šablóny) */
    public function sekcie(string $web): ?array
    {
        $t = $this->hodnota(self::KLUC_SEKCIE . $web);
        return $t === null ? null : Vzhlad::sekcieZDat(json_decode($t, true));
    }

    /** Uloží sekcie hlavnej stránky webu; null = vrátiť poradie zo šablóny. @param list<array{id:string, zobraz:bool}>|null $sekcie */
    public function ulozSekcie(string $web, ?array $sekcie, ?int $kto): void
    {
        self::overWeb($web);
        $this->nastav(self::KLUC_SEKCIE . $web, $sekcie === null ? null : self::json($sekcie), 'sekcie', $kto, 'Sekcie: ' . $web);
    }

    /** @return array<string, mixed>|null */
    public function patika(): ?array
    {
        $t = $this->hodnota(self::KLUC_PATIKA);
        return $t === null ? null : Vzhlad::patikaZDat(json_decode($t, true));
    }

    /** Uloží menu webu; null = vrátiť menu zo šablóny. @param list<array{stranka:string, sk:string, en:string}>|null $polozky */
    public function ulozMenu(string $web, ?array $polozky, ?int $kto): void
    {
        self::overWeb($web);
        $this->nastav(self::KLUC_MENU . $web, $polozky === null ? null : self::json($polozky), 'menu', $kto, 'Menu: ' . $web);
    }

    /** Uloží pätičku; null = vrátiť pätičky zo šablón. @param array<string, mixed>|null $patika */
    public function ulozPatiku(?array $patika, ?int $kto): void
    {
        $this->nastav(self::KLUC_PATIKA, $patika === null ? null : self::json($patika), 'patika', $kto, 'Pätička');
    }

    /**
     * Posledné zmeny menu daného webu (alebo pätičky, ak $kluc = KLUC_PATIKA), najnovšie prvé.
     * @return list<array{id:int, kedy:string, kto:string, akcia:string, nazov:string}>
     */
    public function historia(string $kluc, int $limit = 8): array
    {
        $q = $this->db->prepare("SELECT h.id, h.kedy, COALESCE(NULLIF(p.meno, ''), p.email, '') AS kto, h.akcia, h.nazov
            FROM adm_historia h LEFT JOIN adm_pouzivatelia p ON p.id = h.kto
            WHERE h.entita = ? AND h.kluc = ? ORDER BY h.id DESC LIMIT " . max(1, min(50, $limit)));
        $q->execute([self::ENTITA, $kluc]);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'kedy' => (string) $r['kedy'],
            'kto' => (string) $r['kto'], 'akcia' => (string) $r['akcia'], 'nazov' => (string) $r['nazov']], $q->fetchAll());
    }

    /**
     * Obnoví stav pred zmenou $hid ako novú zmenu (dá sa znova vrátiť). Volať v closure Zverejnenie::zverejni.
     * @return string kľúč nastavenia, ktorého sa vrátenie týka
     */
    public function vrat(int $hid, int $kto): string
    {
        $q = $this->db->prepare('SELECT kluc, typ, nazov, pred FROM adm_historia WHERE id = ? AND entita = ?');
        $q->execute([$hid, self::ENTITA]);
        $r = $q->fetch();
        if ($r === false) {
            throw new DomainException('Záznam histórie neexistuje.');
        }
        $pred = json_decode((string) $r['pred'], true);
        if (!is_array($pred) || !array_key_exists('hodnota', $pred) || !($pred['hodnota'] === null || is_string($pred['hodnota']))) {
            throw new DomainException('Tento záznam sa nedá vrátiť.');
        }
        $kluc = (string) $r['kluc'];
        if ($kluc !== self::KLUC_PATIKA && !str_starts_with($kluc, self::KLUC_MENU) && !str_starts_with($kluc, self::KLUC_SEKCIE)) {
            throw new DomainException('Neznáme nastavenie.');
        }
        $this->nastav($kluc, $pred['hodnota'], (string) $r['typ'], $kto, (string) $r['nazov'], 'vratenie', $hid);
        return $kluc;
    }

    /**
     * Všetko nastavené pre export do `nastavenia.json`; prázdne pole, ak nie je nič nastavené.
     * @return array<string, mixed>
     */
    public static function pre(PDO $db): array
    {
        $q = $db->prepare('SELECT kluc, hodnota FROM adm_nastavenia WHERE kluc LIKE ? ORDER BY kluc');
        $q->execute(['vzhlad.%']);
        $von = [];
        foreach ($q->fetchAll() as $r) {
            $kluc = (string) $r['kluc'];
            $data = json_decode((string) $r['hodnota'], true);
            if ($kluc === self::KLUC_PATIKA && Vzhlad::patikaZDat($data) !== null) {
                $von['patika'] = Vzhlad::patikaZDat($data);
            } elseif (str_starts_with($kluc, self::KLUC_MENU) && Vzhlad::menuZDat($data) !== null) {
                $von['menu'][substr($kluc, strlen(self::KLUC_MENU))] = Vzhlad::menuZDat($data);
            } elseif (str_starts_with($kluc, self::KLUC_SEKCIE) && Vzhlad::sekcieZDat($data) !== null) {
                $von['sekcie'][substr($kluc, strlen(self::KLUC_SEKCIE))] = Vzhlad::sekcieZDat($data);
            }
        }
        return $von;
    }

    // ---------- validácia formulárov (čisté funkcie) ----------

    /**
     * Riadky menu z formulára → položky. Prázdny riadok (bez stránky) sa preskočí; chyby sú po riadkoch.
     * @param mixed $riadky POST pole `polozka` = list [stranka, sk, en]
     * @return array{0: list<array{stranka:string, sk:string, en:string}>, 1: list<string>}
     */
    /** @param array<string, string> $vlastne zverejnené vlastné stránky, ktoré smú byť položkou typu Stránka [vlastna:<id> => názov] */
    public static function overMenu(mixed $riadky, array $vlastne = []): array
    {
        $polozky = [];
        $chyby = [];
        $videne = [];
        foreach (is_array($riadky) ? array_values($riadky) : [] as $i => $r) {
            $n = $i + 1;
            $r = is_array($r) ? $r : [];
            $pole = static fn (string $k): string => is_string($r[$k] ?? null) ? trim($r[$k]) : '';
            $typ = $pole('typ') === '' ? 'stranka' : $pole('typ');
            $stranka = $pole('stranka');
            $url = $pole('url');
            $kotva = $pole('kotva');
            if (!in_array($typ, Vzhlad::TYPY, true)) {
                $chyby[] = "Položka {$n}: neznámy druh položky.";
                continue;
            }
            // prázdny riadok (nič nevybraté ani nevyplnené pre svoj druh) sa preskočí
            if (match ($typ) {'stranka' => $stranka === '', 'odkaz' => $url === '' && $pole('sk') === '', default => $stranka === '' && $kotva === ''}) {
                continue;
            }
            $sk = self::text($r['sk'] ?? '', Vzhlad::MAX_NAZOV, "Položka {$n}: názov", $chyby);
            $en = self::text($r['en'] ?? '', Vzhlad::MAX_NAZOV, "Položka {$n}: anglický názov", $chyby);
            $jeVlastna = $typ === 'stranka' && isset($vlastne[$stranka]);
            if ($typ !== 'odkaz') {
                if (!isset(Vzhlad::STRANKY[$stranka]) && !$jeVlastna) {
                    $chyby[] = "Položka {$n}: " . ($stranka === '' ? 'vyberte stránku.' : 'neznáma stránka.');
                    continue;
                }
            } else {
                $stranka = '';
            }
            if ($typ === 'stranka') {
                if (isset($videne[$stranka])) {
                    $chyby[] = "Položka {$n}: stránka „" . ($jeVlastna ? $vlastne[$stranka] : Vzhlad::STRANKY[$stranka][2]) . '“ je v menu už raz.';
                }
                $videne[$stranka] = true;
            } elseif ($typ === 'kotva' && !Vzhlad::jeKotva($kotva)) {
                $chyby[] = "Položka {$n}: kotva smie mať len malé písmená bez diakritiky, číslice a pomlčky, napr. klub-dane (najviac " . Vzhlad::MAX_KOTVA . ' znakov).';
            } elseif ($typ === 'odkaz' && !Vzhlad::jeAdresaMenu($url)) {
                $chyby[] = "Položka {$n}: odkaz musí začínať http:// alebo https:// alebo byť cesta na webe (napr. /klub/); nie javascript: ani iná schéma (najviac " . Vzhlad::MAX_URL . ' znakov).';
            }
            if ($sk === '') {
                $chyby[] = "Položka {$n}: slovenský názov je povinný.";
            }
            $polozka = Vzhlad::polozka($typ, $stranka, $url, $kotva, $sk, $en, $pole('zvyraznit') === '1');
            if ($polozka !== null) {
                $polozky[] = $polozka;
            }
        }
        if (count($polozky) > Vzhlad::MAX_POLOZIEK) {
            $chyby[] = 'Menu môže mať najviac ' . Vzhlad::MAX_POLOZIEK . ' položiek.';
        }
        if ($polozky === [] && $chyby === []) {
            $chyby[] = 'Menu musí mať aspoň jednu položku (alebo použite „Vrátiť pôvodné menu“).';
        }
        return [$polozky, $chyby];
    }

    /**
     * Sekcie z formulára: POST pole `sekcia` = list [id, zobraz]. Každá sekcia stránky musí byť presne raz, neznáme
     * alebo opakované id je chyba. Zaškrtnutie „Zobraziť“ = kľúč `zobraz` je prítomný.
     * @param list<string> $platne id sekcií stránky (Vzhlad::idSekcii)
     * @return array{0: list<array{id:string, zobraz:bool}>, 1: list<string>}
     */
    public static function overSekcie(mixed $riadky, array $platne): array
    {
        $sekcie = [];
        $chyby = [];
        $videne = [];
        foreach (is_array($riadky) ? array_values($riadky) : [] as $r) {
            $id = is_array($r) && is_string($r['id'] ?? null) ? $r['id'] : '';
            $nazov = Vzhlad::NAZVY_SEKCII[$id] ?? $id;
            if (!in_array($id, $platne, true)) {
                $chyby[] = 'Sekcia „' . mb_substr($nazov, 0, 40) . '“ na tejto stránke neexistuje.';
            } elseif (isset($videne[$id])) {
                $chyby[] = "Sekcia „{$nazov}“ je vo formulári dvakrát.";
            } else {
                $videne[$id] = true;
                $sekcie[] = ['id' => $id, 'zobraz' => is_array($r) && isset($r['zobraz'])];
            }
        }
        foreach ($platne as $id) {
            if (!isset($videne[$id]) && $chyby === []) {
                $chyby[] = 'Vo formulári chýba sekcia „' . (Vzhlad::NAZVY_SEKCII[$id] ?? $id) . '“, načítajte stránku znova.';
            }
        }
        return [$sekcie, $chyby];
    }

    /**
     * Pätička z formulára. Všetko prázdne = null (pätička zo šablón). Adresy len http/https.
     * @param array<string, mixed> $post
     * @return array{0: array<string, mixed>|null, 1: list<string>, 2: array<string, mixed>} [pätička alebo null, chyby, model formulára]
     */
    public static function overPatiku(array $post): array
    {
        $chyby = [];
        $dvojica = static function (string $pole, string $popis, int $max) use ($post, &$chyby): array {
            return ['sk' => self::text($post[$pole . '_sk'] ?? '', $max, $popis, $chyby), 'en' => self::text($post[$pole . '_en'] ?? '', $max, $popis . ' (EN)', $chyby)];
        };
        $p = ['text' => $dvojica('text', 'Text pätičky', Vzhlad::MAX_TEXT), 'kontakt' => $dvojica('kontakt', 'Kontakt', Vzhlad::MAX_TEXT),
            'adresa' => $dvojica('adresa', 'Adresa', Vzhlad::MAX_TEXT), 'siete' => [], 'odkazy' => []];
        foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'strava' => 'Strava'] as $k => $nazov) {
            $p['siete'][$k] = self::url($post[$k] ?? '', $nazov, $chyby);
        }
        $odkazy = $post['odkaz'] ?? [];
        foreach (is_array($odkazy) ? array_values($odkazy) : [] as $i => $o) {
            $n = $i + 1;
            $pocet = count($chyby);
            $sk = self::text(is_array($o) ? ($o['sk'] ?? '') : '', Vzhlad::MAX_NAZOV, "Odkaz {$n}: názov", $chyby);
            $en = self::text(is_array($o) ? ($o['en'] ?? '') : '', Vzhlad::MAX_NAZOV, "Odkaz {$n}: anglický názov", $chyby);
            $url = self::adresaOdkazu(is_array($o) ? ($o['url'] ?? '') : '', "Odkaz {$n}", $chyby);
            if ($sk === '' && $en === '' && $url === '' && count($chyby) === $pocet) {
                continue;
            }
            if (($url === '' || $sk === '') && count($chyby) === $pocet) {
                $chyby[] = "Odkaz {$n}: treba názov aj adresu.";
            }
            if ($url === '' || $sk === '') {
                continue;
            }
            $p['odkazy'][] = ['sk' => $sk, 'en' => $en, 'url' => $url];
        }
        if (count($p['odkazy']) > Vzhlad::MAX_ODKAZOV) {
            $chyby[] = 'Odkazov môže byť najviac ' . Vzhlad::MAX_ODKAZOV . '.';
        }
        return [$chyby === [] && !Vzhlad::jePrazdna($p) ? $p : null, $chyby, $p];
    }

    /** Jednoriadkový text bez riadiacich znakov, orezaný o medzery okolo. @param list<string> $chyby */
    private static function text(mixed $hodnota, int $max, string $popis, array &$chyby): string
    {
        $t = is_string($hodnota) ? trim($hodnota) : '';
        if (preg_match('/[\x00-\x1f\x7f]/u', $t) === 1 || !mb_check_encoding($t, 'UTF-8')) {
            $chyby[] = "{$popis}: nepovolené znaky (jeden riadok bez riadiacich znakov).";
            return '';
        }
        if (mb_strlen($t) > $max) {
            $chyby[] = "{$popis}: najviac {$max} znakov.";
            return mb_substr($t, 0, $max);
        }
        return $t;
    }

    /** Adresa ďalšieho odkazu v pätičke: ako vlastný odkaz v menu (http/https alebo relatívna cesta). @param list<string> $chyby */
    private static function adresaOdkazu(mixed $hodnota, string $popis, array &$chyby): string
    {
        $u = is_string($hodnota) ? trim($hodnota) : '';
        if ($u !== '' && !Vzhlad::jeAdresaMenu($u)) {
            $chyby[] = "{$popis}: adresa musí začínať http:// alebo https:// alebo byť cesta na webe (napr. /klub/); nie javascript: ani iná schéma (najviac " . Vzhlad::MAX_URL . ' znakov).';
            return '';
        }
        return $u;
    }

    /** @param list<string> $chyby */
    private static function url(mixed $hodnota, string $popis, array &$chyby): string
    {
        $u = is_string($hodnota) ? trim($hodnota) : '';
        if ($u !== '' && !Vzhlad::jeUrl($u)) {
            $chyby[] = "{$popis}: adresa musí začínať http:// alebo https:// (najviac " . Vzhlad::MAX_URL . ' znakov).';
            return '';
        }
        return $u;
    }

    // ---------- DB ----------

    private static function overWeb(string $web): void
    {
        // kľúč webu alebo slug preteku pridaného v administrácii (a-z, 0-9, pomlčky medzi nimi, najviac 40 znakov)
        if (strlen($web) > 40 || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $web) !== 1) {
            throw new DomainException('Neplatný web.');
        }
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function hodnota(string $kluc): ?string
    {
        $q = $this->db->prepare('SELECT hodnota FROM adm_nastavenia WHERE kluc = ?');
        $q->execute([$kluc]);
        $t = $q->fetchColumn();
        return is_string($t) ? $t : null;
    }

    /** Zapíše hodnotu (null = zmazať) a stav pred ňou do histórie; nezmenená hodnota sa nezapisuje. */
    private function nastav(string $kluc, ?string $nova, string $typ, ?int $kto, string $nazov, string $akcia = 'uprava', ?int $vrateneZ = null): void
    {
        Historia::transakcia($this->db, function () use ($kluc, $nova, $typ, $kto, $nazov, $akcia, $vrateneZ): void {
            $q = $this->db->prepare('SELECT hodnota FROM adm_nastavenia WHERE kluc = ? FOR UPDATE');
            $q->execute([$kluc]);
            $stara = $q->fetchColumn();
            $stara = is_string($stara) ? $stara : null;
            if ($stara === $nova) {
                return;
            }
            $cas = ($this->teraz)()->format('Y-m-d H:i:s');
            if ($nova === null) {
                $this->db->prepare('DELETE FROM adm_nastavenia WHERE kluc = ?')->execute([$kluc]);
                $akcia = $akcia === 'vratenie' ? 'vratenie' : 'zrusenie';
            } else {
                $this->db->prepare('INSERT INTO adm_nastavenia (kluc, hodnota, upravil, upravene) VALUES (?, ?, ?, ?) '
                    . 'ON DUPLICATE KEY UPDATE hodnota = VALUES(hodnota), upravil = VALUES(upravil), upravene = VALUES(upravene)')
                    ->execute([$kluc, $nova, $kto, $cas]);
            }
            $this->db->prepare('INSERT INTO adm_historia (kedy, kto, entita, polozka_id, typ, kluc, nazov, akcia, pred, vratene_z)
                VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?)')->execute([$cas, $kto, self::ENTITA, $typ, $kluc, mb_substr($nazov, 0, 190),
                $akcia, self::json(['hodnota' => $stara]), $vrateneZ]);
        });
    }
}
