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
     * @return array<string, int|null> počet položiek podľa súboru; null = súbor sa nezapísal (typ nemá riadky)
     */
    public function spusti(string $priecinok, bool $aj_koncepty = false): array
    {
        if (!is_dir($priecinok) && !mkdir($priecinok, 0775, true) && !is_dir($priecinok)) {
            throw new RuntimeException("Nepodarilo sa vytvoriť priečinok {$priecinok}");
        }
        // Najprv všetko zostaviť v pamäti, až potom zapisovať: chyba v dátach nezanechá polovicu súborov.
        $subory = [];
        foreach (Typy::SUBORY as $nazov => $def) {
            $riadky = $this->riadky($def['typ'], $aj_koncepty);
            $text = $this->text($def, $riadky);
            $subory[$nazov] = [$text, count($riadky)];
        }
        $vysledok = [];
        foreach ($subory as $nazov => [$text, $pocet]) {
            if ($text === null) {
                $vysledok[$nazov] = null;
                continue;
            }
            $this->zapis(rtrim($priecinok, '\\/') . DIRECTORY_SEPARATOR . $nazov, $text);
            $vysledok[$nazov] = $pocet;
        }
        return $vysledok;
    }

    /** @return list<array{kluc:string, data:string}> */
    private function riadky(string $typ, bool $aj_koncepty): array
    {
        $podmienka = $aj_koncepty ? '' : " AND stav = 'zverejnene'";
        $dotaz = $this->db->prepare("SELECT kluc, data FROM adm_obsah WHERE typ = ?{$podmienka} ORDER BY poradie, id");
        $dotaz->execute([$typ]);
        return $dotaz->fetchAll();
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
