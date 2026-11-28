<?php
declare(strict_types=1);

// Nočná záloha (krok 9): php app/zaloha.php   (len z príkazového riadku; na serveri cez cron, návod v app/README.md)
// 1. DB (tabuľky adm_* a vyz_*) + médiá do zaloha_priecinok/zaloha-RRRRMMDD-HHMMSS.tar,
// 2. zmaže zálohy staršie ako zaloha_dni (30), najnovšia ostane vždy,
// 3. zmaže históriu zmien staršiu ako historia_dni (365).
// Výstup: jeden riadok o výsledku; pri chybe kód 1 a správa na stderr (cron ju pošle e-mailom).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Admin\Cas;
use Cergovrun\Admin\Web;
use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Obsah\Historia;

try {
    $konfig = Konfig::nacitaj();
    $db = Db::pripoj($konfig['db']);
    $teraz = Cas::systemove();
    $zalohy = Web::zalohy($konfig, $db, (string) ($konfig['web_zdroj'] ?? dirname(__DIR__)), $teraz);
    if ($zalohy === null) {
        throw new RuntimeException('V konfigurácii chýba zaloha_priecinok (pozri config.example.php)');
    }
    $z = $zalohy->vytvor();
    $historia = (new Historia($db, $teraz))->vycisti((int) ($konfig['historia_dni'] ?? 365));
    echo 'Záloha ' . $z['meno'] . ' (' . max(1, intdiv($z['velkost'], 1024)) . ' kB, ' . array_sum($z['tabulky']) . ' riadkov DB, '
        . $z['media'] . ' súborov médií). Zmazané staré zálohy: ' . count($z['zmazane']) . ', staré záznamy histórie: ' . $historia . ".\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba zálohy: ' . $e->getMessage() . "\n");
    exit(1);
}
