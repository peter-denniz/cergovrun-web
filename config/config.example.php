<?php
// Vzor konfigurácie. Skopíruj na config/config.php (je v .gitignore) a vyplň.
// Na serveri leží config/ mimo webrootu. Skutočné heslá a kľúče nikdy nepatria do gitu (repo je verejné).
//
// Kľúče Výziev vygeneruj takto (každý zvlášť, 32 B):
//   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
declare(strict_types=1);

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'nazov' => 'cergovrun',
        'pouzivatel' => 'cergovrun',
        'heslo' => 'ZMEN_MA',
    ],

    // Výzvy (zadanie-vyzvy.md): HMAC odtlačky (Strava id, IP) a šifrovanie tokenov Stravy (sodium secretbox).
    // Hex reťazec 64 znakov = 32 B; oba kľúče musia byť rôzne. Po spustení ich nemeň (záznamy by sa nespárovali).
    'vyzvy_hmac_kluc' => 'ZMEN_MA_64_HEX_ZNAKOV',
    'vyzvy_sifra_kluc' => 'ZMEN_MA_64_HEX_ZNAKOV',
];
