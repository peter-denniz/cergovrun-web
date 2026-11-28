<?php
declare(strict_types=1);

/**
 * Funkcie Výziev pre administráciu (kontrakt v zadanie-vyzvy.md, „Kontrakt s administráciou“; krok 8 administrácie).
 *
 * Len DB nad `vyz_zaznamy` a `vyz_vyzva`. Nikdy nevracajú `kluc` (HMAC Strava ID) ani tokeny. Kontrolu roly a CSRF robí
 * administrácia pred volaním. Funkcie samy NEZAČÍNAJÚ transakciu (volajúci ju môže mať otvorenú, napr. pri zverejnení);
 * zápisy, ktoré čítajú stav a potom ho menia, bežia v transakcii len vtedy, keď ešte žiadna nie je.
 *
 * Súbor sa načíta cez require_once (autoloader pokrýva len triedy Cergovrun\).
 */

namespace Vyzvy;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

const OBDOBIA = ['tyzden', 'mesiac', 'rok'];
const MAX_NAZOV = 80;
/** TEXT v MySQL = 65 535 bajtov. */
const MAX_TEXT_BAJTOV = 65535;

/**
 * Prvý deň obdobia, do ktorého patrí $den (pondelok týždňa / 1. deň mesiaca / 1. 1.), podľa kalendára v Europe/Bratislava.
 * @param string|null $den 'YYYY-MM-DD'; null = dnes v Europe/Bratislava
 * @return string 'YYYY-MM-DD'
 * @throws InvalidArgumentException neplatné obdobie alebo dátum
 */
function obdobieOd(string $obdobie, ?string $den = null): string
{
    if (!in_array($obdobie, OBDOBIA, true)) {
        throw new InvalidArgumentException('Neplatné obdobie (tyzden, mesiac alebo rok).');
    }
    $tz = new DateTimeZone('Europe/Bratislava');
    if ($den === null) {
        $d = new DateTimeImmutable('now', $tz);
    } else {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $den, $tz);
        if ($d === false || $d->format('Y-m-d') !== $den) {
            throw new InvalidArgumentException('Neplatný dátum (treba RRRR-MM-DD).');
        }
        if ((int) $d->format('Y') < 2000 || (int) $d->format('Y') > 2100) {
            throw new InvalidArgumentException('Dátum mimo rozsahu rokov 2000 až 2100.');
        }
    }
    return match ($obdobie) {
        'tyzden' => $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d'),
        'mesiac' => $d->format('Y-m-01'),
        'rok' => $d->format('Y-01-01'),
    };
}

/**
 * Rebríček za obdobie, v ktorom leží $den. Poradie: km zostupne, pri zhode výškové m zostupne, potom id.
 * @return list<array{id:int, meno:string, km:float, vyskove_m:int, obdobie:string, obdobie_od:string, upravene:string, skryte:bool}>
 * @throws InvalidArgumentException neplatné obdobie alebo $den
 */
function rebricek(PDO $db, string $obdobie, ?string $den = null, bool $ajSkryte = false): array
{
    $od = obdobieOd($obdobie, $den);
    $q = $db->prepare('SELECT id, meno, km, vyskove_m, obdobie, obdobie_od, upravene, skryte FROM vyz_zaznamy '
        . 'WHERE obdobie = ? AND obdobie_od = ?' . ($ajSkryte ? '' : ' AND skryte = 0')
        . ' ORDER BY km DESC, vyskove_m DESC, id ASC');
    $q->execute([$obdobie, $od]);
    $von = [];
    foreach ($q->fetchAll() as $r) {
        $von[] = [
            'id' => (int) $r['id'],
            'meno' => (string) $r['meno'],
            'km' => (float) $r['km'],
            'vyskove_m' => (int) $r['vyskove_m'],
            'obdobie' => (string) $r['obdobie'],
            'obdobie_od' => (string) $r['obdobie_od'],
            'upravene' => (string) $r['upravene'],
            'skryte' => (int) $r['skryte'] === 1,
        ];
    }
    return $von;
}

/**
 * Skryje alebo znova zobrazí záznam v rebríčku.
 * @return array{id:int, obdobie:string, obdobie_od:string, skryte:bool}|null stav PRED zmenou (bez mena); null = záznam neexistuje
 */
function skrytZaznam(PDO $db, int $id, bool $skryt): ?array
{
    return v_transakcii($db, static function () use ($db, $id, $skryt): ?array {
        $pred = zaznamPredZmenou($db, $id);
        if ($pred === null) {
            return null;
        }
        $db->prepare('UPDATE vyz_zaznamy SET skryte = ? WHERE id = ?')->execute([$skryt ? 1 : 0, $id]);
        return $pred;
    });
}

/**
 * Natrvalo zmaže záznam z rebríčka (GDPR: v návrate nie je meno ani čísla).
 * @return array{id:int, obdobie:string, obdobie_od:string}|null stav pred zmenou (len id, obdobie, obdobie_od); null = neexistuje
 */
function zmazatZaznam(PDO $db, int $id): ?array
{
    return v_transakcii($db, static function () use ($db, $id): ?array {
        $pred = zaznamPredZmenou($db, $id);
        if ($pred === null) {
            return null;
        }
        $db->prepare('DELETE FROM vyz_zaznamy WHERE id = ?')->execute([$id]);
        return ['id' => $pred['id'], 'obdobie' => $pred['obdobie'], 'obdobie_od' => $pred['obdobie_od']];
    });
}

/**
 * Názov a text výzvy pre administráciu a generátor. Chýbajúci riadok = predvolené (prázdne, neaktívna).
 * @return array{nazov:string, text:string, aktivna:bool, upravene:?string}
 */
function vyzvaCitaj(PDO $db): array
{
    $q = $db->query('SELECT nazov, text, aktivna, upravene FROM vyz_vyzva WHERE id = 1');
    $r = $q->fetch();
    return $r === false ? predvolenaVyzva() : vyzvaZRiadku($r);
}

/**
 * Uloží názov, text a príznak „aktívna“ (upsert riadku id = 1). Text musí byť už vyčistený (Obsah\CistenieHtml).
 * @return array{nazov:string, text:string, aktivna:bool, upravene:?string} stav PRED zmenou
 * @throws InvalidArgumentException názov dlhší ako 80 znakov, text nad 65 535 bajtov alebo neplatné UTF-8
 */
function vyzvaUloz(PDO $db, string $nazov, string $textHtml, bool $aktivna, int $adminId): array
{
    if (!mb_check_encoding($nazov, 'UTF-8') || !mb_check_encoding($textHtml, 'UTF-8')) {
        throw new InvalidArgumentException('Text musí byť v UTF-8.');
    }
    if (mb_strlen($nazov) > MAX_NAZOV) {
        throw new InvalidArgumentException('Názov môže mať najviac ' . MAX_NAZOV . ' znakov.');
    }
    if (strlen($textHtml) > MAX_TEXT_BAJTOV) {
        throw new InvalidArgumentException('Text je príliš dlhý.');
    }
    return v_transakcii($db, static function () use ($db, $nazov, $textHtml, $aktivna, $adminId): array {
        $q = $db->query('SELECT nazov, text, aktivna, upravene FROM vyz_vyzva WHERE id = 1 FOR UPDATE');
        $r = $q->fetch();
        $pred = $r === false ? predvolenaVyzva() : vyzvaZRiadku($r);
        $db->prepare('INSERT INTO vyz_vyzva (id, nazov, text, aktivna, upravil) VALUES (1, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE nazov = VALUES(nazov), text = VALUES(text), aktivna = VALUES(aktivna), upravil = VALUES(upravil)')
            ->execute([$nazov, $textHtml, $aktivna ? 1 : 0, $adminId > 0 ? $adminId : null]);
        return $pred;
    });
}

// ---------- pomocné (len v tomto súbore) ----------

/** @return array{id:int, obdobie:string, obdobie_od:string, skryte:bool}|null */
function zaznamPredZmenou(PDO $db, int $id): ?array
{
    $q = $db->prepare('SELECT id, obdobie, obdobie_od, skryte FROM vyz_zaznamy WHERE id = ? FOR UPDATE');
    $q->execute([$id]);
    $r = $q->fetch();
    if ($r === false) {
        return null;
    }
    return ['id' => (int) $r['id'], 'obdobie' => (string) $r['obdobie'], 'obdobie_od' => (string) $r['obdobie_od'],
        'skryte' => (int) $r['skryte'] === 1];
}

/** @return array{nazov:string, text:string, aktivna:bool, upravene:?string} */
function predvolenaVyzva(): array
{
    return ['nazov' => '', 'text' => '', 'aktivna' => false, 'upravene' => null];
}

/**
 * @param array<string, mixed> $r
 * @return array{nazov:string, text:string, aktivna:bool, upravene:?string}
 */
function vyzvaZRiadku(array $r): array
{
    return ['nazov' => (string) $r['nazov'], 'text' => (string) $r['text'], 'aktivna' => (int) $r['aktivna'] === 1,
        'upravene' => $r['upravene'] === null ? null : (string) $r['upravene']];
}

/** Spustí $f v transakcii, len ak už nejaká nebeží (volajúci ju môže mať otvorenú). */
function v_transakcii(PDO $db, callable $f): mixed
{
    if ($db->inTransaction()) {
        return $f();
    }
    $db->beginTransaction();
    try {
        $v = $f();
        $db->commit();
        return $v;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
