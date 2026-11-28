<?php
declare(strict_types=1);

// Obnova zálohy do testovacej DB (krok 9):
//   php app/obnov-zalohu.php <zaloha-….tar> --db <nazov_test> [--media <prázdny priečinok>]
// DB musí končiť _test (vytvorí sa, ak neexistuje; jej tabuľky adm_*/vyz_* sa nahradia). Server a používateľ DB sú z config.php.
// Obnova ostrej DB sa robí ručne (app/README.md, „Zálohy“), nie týmto skriptom.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Zalohy\Zalohy;

$argumenty = array_slice($argv, 1);
$archiv = null;
$nazov = null;
$media = null;
for ($i = 0; $i < count($argumenty); $i++) {
    $a = $argumenty[$i];
    if ($a === '--db') {
        $nazov = $argumenty[++$i] ?? '';
    } elseif ($a === '--media') {
        $media = $argumenty[++$i] ?? '';
    } elseif ($archiv === null && !str_starts_with($a, '--')) {
        $archiv = $a;
    } else {
        fwrite(STDERR, "Neznámy argument: {$a}\n");
        exit(2);
    }
}
if ($archiv === null || $nazov === null) {
    fwrite(STDERR, "Použitie: php app/obnov-zalohu.php <zaloha-….tar> --db <nazov_test> [--media <priečinok>]\n");
    exit(2);
}
if (!preg_match('/^[a-z0-9_]+_test$/D', $nazov)) {
    fwrite(STDERR, "Cieľová DB musí končiť _test (je '{$nazov}'). Ostrá obnova je ručná, pozri app/README.md.\n");
    exit(2);
}

try {
    $db = Konfig::nacitaj()['db'];
    $db['nazov'] = $nazov;
    Db::pripoj($db, bezDatabazy: true)->exec("CREATE DATABASE IF NOT EXISTS `{$nazov}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $v = Zalohy::obnov($archiv, Db::pripoj($db), $media);
    echo 'Obnovené do ' . $nazov . ': ' . $v['prikazov'] . ' príkazov SQL, ' . $v['media'] . ' súborov médií (záloha z '
        . ($v['info']['vytvorene'] ?? '?') . " UTC).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba obnovy: ' . $e->getMessage() . "\n");
    exit(1);
}
