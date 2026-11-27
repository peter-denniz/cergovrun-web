<?php
declare(strict_types=1);

// Spustí nespustené migrácie: php app/migruj.php   (len z príkazového riadku, nikdy cez web)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Cergovrun\Db;
use Cergovrun\Konfig;
use Cergovrun\Migracie;

try {
    $db = Db::pripoj(Konfig::nacitaj()['db']);
    $nove = (new Migracie($db, Migracie::predvolenyPriecinok()))->spusti();
    echo $nove === [] ? "Všetky migrácie sú už spustené.\n" : 'Spustené: ' . implode(', ', $nove) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Chyba: ' . $e->getMessage() . "\n");
    exit(1);
}
