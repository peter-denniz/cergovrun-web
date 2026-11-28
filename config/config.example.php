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

    // Administrácia: absolútna adresa (odkazy v e-mailoch, cesta cookie). Mimo localhostu musí byť https.
    // Lokálne: 'http://127.0.0.1:8080/admin/' (php -S 127.0.0.1:8080 vyvoj/lokalny-server.php).
    'admin_url' => 'https://cergovrun.sk/admin/',
    // HMAC kľúč odtlačku IP pri blokovaní prihlásenia (64 hex znakov, iný ako kľúče Výziev).
    'admin_hmac_kluc' => 'ZMEN_MA_64_HEX_ZNAKOV',
    // Lokálne sa e-maily len zapisujú do súboru (predvolene vyvoj/posta/posta.txt, v .gitignore).
    // 'posta_subor' => __DIR__ . '/../vyvoj/posta/posta.txt',
];
