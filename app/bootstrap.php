<?php
declare(strict_types=1);

/**
 * Spoločný štart administrácie, generátora a API Výziev.
 * Na serveri nie je Composer: triedy Cergovrun\* sa načítajú z app/src/ týmto autoloaderom.
 */

if (PHP_VERSION_ID < 80300) {
    throw new RuntimeException('Treba PHP 8.3 alebo novšie, beží ' . PHP_VERSION);
}

spl_autoload_register(static function (string $trieda): void {
    $predpona = 'Cergovrun\\';
    if (!str_starts_with($trieda, $predpona)) {
        return;
    }
    $relativna = substr($trieda, strlen($predpona));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/', $relativna)) {
        return;
    }
    $subor = __DIR__ . '/src/' . str_replace('\\', '/', $relativna) . '.php';
    if (is_file($subor)) {
        require $subor;
    }
});
