<?php
declare(strict_types=1);

namespace Cergovrun\Obsah;

use PDO;
use RuntimeException;

/**
 * Export obsahu z adm_obsah do súborov v tvare data/*.json. Zapisuje do zvoleného priečinka
 * (cez dočasný súbor a premenovanie); posledné slovo o tom, kam sa smie zapisovať, má volajúci
 * (CLI odmietne priamo `data/` repa). Predvolene sa exportujú len položky v stave `zverejnene`.
 */
final class Export
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * $navyse: [id => data] položky, ktoré sa pridajú bez ohľadu na stav, s týmto obsahom (náhľad konceptu, krok 5).
     * $navyseEn: [id => EN data] anglická pracovná verzia preteku z $navyse (náhľad).
     * @param array<int, string> $navyse
     * @param array<int, string> $navyseEn
     * @return array<string, int|null> počet položiek podľa súboru; null = súbor sa nezapísal (typ nemá riadky)
     */
    public function spusti(string $priecinok, bool $aj_koncepty = false, array $navyse = [], array $navyseEn = []): array
    {
        if (!is_dir($priecinok) && !mkdir($priecinok, 0775, true) && !is_dir($priecinok)) {
            throw new RuntimeException("Nepodarilo sa vytvoriť priečinok {$priecinok}");
        }
        // Najprv všetko zostaviť v pamäti, až potom zapisovať: chyba v dátach nezanechá polovicu súborov.
        $subory = [];
        foreach (Typy::SUBORY as $nazov => $def) {
            $riadky = $this->riadky($def['typ'], $aj_koncepty, $navyse);
            $text = $this->text($def, $riadky);
            $subory[$nazov] = [$text, count($riadky)];
        }
        $en = $this->enPreteky($aj_koncepty, $navyse, $navyseEn);
        [$texty, $klubPrepis] = Stranky::export($this->db, $navyse);
        if ($klubPrepis !== [] && ($subory['klub.json'][0] ?? null) !== null) {
            $klub = Formatovac::nacitaj($subory['klub.json'][0]);
            if (is_array($klub)) {
                $subory['klub.json'][0] = Formatovac::subor(array_replace_recursive($klub, $klubPrepis), Formatovac::OBJEKT);
            }
        }
        $enCesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . Typy::EN_PRETEKY;
        $vysledok = [];
        foreach ($subory as $nazov => [$text, $pocet]) {
            if ($text === null) {
                $vysledok[$nazov] = null;
                continue;
            }
            $this->zapis(rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . $nazov, $text);
            $vysledok[$nazov] = $pocet;
        }
        if ($en === []) {
            if (is_file($enCesta)) {
                unlink($enCesta); // zostatok z predošlého exportu do rovnakého priečinka
            }
        } else {
            $this->zapis($enCesta, Formatovac::subor($en, Formatovac::ENTITY));
        }
        // Texty stránok (Stránky): prepisy polí z data/klub.json sa vložia do klub.json, ostatné idú do texty.json
        $textyCesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . Typy::TEXTY;
        if ($texty === []) {
            if (is_file($textyCesta)) {
                unlink($textyCesta);
            }
        } else {
            $this->zapis($textyCesta, json_encode($texty, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        }
        // Vlastné stránky z blokov (úprava 8): súbor len keď je aspoň jedna zverejnená (alebo v náhľade); nie je v $vysledok,
        // lebo null tam znamená „chýba obsah“
        $vlastne = VlastneStranky::export($this->db, $navyse);
        $vlastneCesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . Typy::VLASTNE;
        if ($vlastne === []) {
            if (is_file($vlastneCesta)) {
                unlink($vlastneCesta);
            }
        } else {
            $this->zapis($vlastneCesta, json_encode($vlastne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        }
        // Menu a pätička z Vzhľadu webu (krok 11): súbor len keď je niečo nastavené
        $nastavenia = Nastavenia::pre($this->db);
        $nastCesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . Typy::NASTAVENIA;
        if ($nastavenia === []) {
            if (is_file($nastCesta)) {
                unlink($nastCesta);
            }
        } else {
            $this->zapis($nastCesta, json_encode($nastavenia, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        }
        // Názov a text výzvy z DB (krok 8): súbor len keď je výzva aktívna
        $vyzva = VyzvaSprava::pre($this->db);
        $vyzvaCesta = rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . Typy::VYZVA;
        if ($vyzva === []) {
            if (is_file($vyzvaCesta)) {
                unlink($vyzvaCesta);
            }
        } else {
            $this->zapis($vyzvaCesta, json_encode($vyzva, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        }
        return $vysledok;
    }

    /**
     * Anglické texty pretekov: [{slug, …}] len pre preteky, ktoré ich majú (prázdny objekt = bez EN).
     * @param array<int, string> $navyse
     * @param array<int, string> $navyseEn
     * @return list<array<string, mixed>>
     */
    private function enPreteky(bool $aj_koncepty, array $navyse, array $navyseEn): array
    {
        $ids = array_map('intval', array_keys($navyse));
        $podmienka = $aj_koncepty ? '' : " AND (stav = 'zverejnene'"
            . ($ids === [] ? '' : ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')') . ')';
        $dotaz = $this->db->prepare("SELECT id, kluc, data_en FROM adm_obsah WHERE typ = 'pretek'{$podmienka} ORDER BY poradie, id");
        $dotaz->execute($aj_koncepty ? [] : $ids);
        $von = [];
        foreach ($dotaz->fetchAll() as $r) {
            $id = (int) $r['id'];
            $text = array_key_exists($id, $navyseEn) ? $navyseEn[$id] : $r['data_en'];
            $en = is_string($text) && $text !== '' ? Formatovac::nacitaj($text) : null;
            if (is_array($en) && $en !== []) {
                $von[] = ['slug' => (string) $r['kluc']] + $en;
            }
        }
        return $von;
    }

    /**
     * @param array<int, string> $navyse
     * @return list<array{kluc:string, data:string}>
     */
    private function riadky(string $typ, bool $aj_koncepty, array $navyse): array
    {
        $ids = array_map('intval', array_keys($navyse));
        $podmienka = $aj_koncepty ? '' : " AND (stav = 'zverejnene'"
            . ($ids === [] ? '' : ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')') . ')';
        $dotaz = $this->db->prepare("SELECT id, kluc, data FROM adm_obsah WHERE typ = ?{$podmienka} ORDER BY poradie, id");
        $dotaz->execute($aj_koncepty ? [$typ] : [$typ, ...$ids]);
        $riadky = [];
        foreach ($dotaz->fetchAll() as $r) {
            $id = (int) $r['id'];
            $riadky[] = ['kluc' => $r['kluc'], 'data' => array_key_exists($id, $navyse) ? $navyse[$id] : $r['data']];
        }
        return $riadky;
    }

    /** @param list<array{kluc:string, data:string}> $riadky */
    private function text(array $def, array $riadky): ?string
    {
        if ($riadky === []) {
            return $def['tvar'] === 'zoznam' ? Formatovac::subor([], Formatovac::RIADKY) : null;
        }
        if ($def['tvar'] === 'zoznam') {
            $hodnota = array_map(static fn (array $r): mixed => Formatovac::nacitaj($r['data']), $riadky);
        } elseif ($def['tvar'] === 'jeden') {
            $hodnota = Formatovac::nacitaj($riadky[0]['data']);
        } else {
            $hodnota = [];
            $popis = $this->db->prepare('SELECT hodnota FROM adm_nastavenia WHERE kluc = ?');
            $popis->execute([Typy::NASTAVENIE_TRATE_POPIS]);
            $text = $popis->fetchColumn();
            if (is_string($text)) {
                $hodnota['_popis'] = Formatovac::nacitaj($text);
            }
            foreach ($riadky as $r) {
                $hodnota[$r['kluc']] = Formatovac::nacitaj($r['data']);
            }
        }
        return Formatovac::subor($hodnota, $def['rozlozenie']);
    }

    private function zapis(string $cesta, string $text): void
    {
        $docasny = $cesta . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($docasny, $text) !== strlen($text)) {
            @unlink($docasny);
            throw new RuntimeException("Zápis do {$docasny} zlyhal");
        }
        if (!rename($docasny, $cesta)) {
            @unlink($docasny);
            throw new RuntimeException("Premenovanie na {$cesta} zlyhalo");
        }
    }
}
