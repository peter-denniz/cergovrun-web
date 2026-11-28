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

    // Zverejnenie (krok 5): kam generátor zapíše hotové weby (priečinky cergovrun.sk, behhrebenomcergova.cergovrun.sk …).
    // Mimo repa alebo v dist/<priečinok> (dist/ je v .gitignore); generátor v ňom maže a nahrádza priečinky webov.
    // Lokálne: __DIR__ . '/../dist/zverejnene' (lokálny server ho ukáže na http://127.0.0.1:8080/web/).
    'zverejnenie_ciel' => '/cesta/k/rodicovi/webrootov',
    // Lokálne: adresy webov do lokálneho servera, aby odkazy medzi webmi nevodili na ostrý web (na serveri vynechať).
    // 'zverejnenie_adresy' => [
    //     'klub' => 'http://127.0.0.1:8080/web/cergovrun.sk/',
    //     'hreben' => 'http://127.0.0.1:8080/web/behhrebenomcergova.cergovrun.sk/',
    //     'umirak' => 'http://127.0.0.1:8080/web/cergovskyumirak.cergovrun.sk/',
    // ],
    // Náhľady konceptov (neverejné, vydáva ich administrácia po prihlásení); predvolene systémový temp/cergovrun-nahlad.
    // 'nahlad_ciel' => __DIR__ . '/../dist/nahlad',
    // Fotky a súbory (krok 6): úložisko nahratých médií (varianty fotiek bez EXIF, PDF/GPX). Povinné.
    // Mimo webrootu, mimo zverejnenie_ciel aj nahlad_ciel; mimo repa alebo v dist/<priečinok>. Pri zverejnení sa
    // súbory skopírujú do webu klubu (cergovrun.sk/media/…). Lokálne: __DIR__ . '/../dist/media'.
    'media_ulozisko' => '/cesta/mimo/webrootu/media',
    // Zálohy (krok 9): priečinok pre zaloha-RRRRMMDD-HHMMSS.tar (DB + médiá). Mimo webrootu, mimo repa alebo v dist/<priečinok>,
    // mimo zverejnenie_ciel, nahlad_ciel aj media_ulozisko. Bez neho obrazovka Zálohy a app/zaloha.php hlásia chybu.
    // Lokálne: __DIR__ . '/../dist/zalohy'. Na serveri napr. priečinok vedľa config/ (nie vo webroote).
    'zaloha_priecinok' => '/cesta/mimo/webrootu/zalohy',
    // Koľko dní sa zálohy držia (najnovšia ostane vždy) a koľko dní história zmien (app/zaloha.php ju čistí).
    // 'zaloha_dni' => 30,
    // 'historia_dni' => 365,
    // Zdroj šablón a spoločných súborov webu (koreň repa); predvolene priečinok nad app/.
    // 'web_zdroj' => '/cesta/k/repu',
];
