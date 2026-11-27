# Administrácia a API Výziev (PHP)

Kostra z kroku 1 (`zadanie-administracia.md`). Na serveri leží `app/` a `config/` **mimo webrootu**;
do webrootu pôjde len tenký `admin/index.php` a `api/vyzvy/index.php` (kroky 2 a ďalej).

## Štruktúra
| Cesta | Čo |
|---|---|
| `app/bootstrap.php` | kontrola PHP 8.3+, autoloader tried `Cergovrun\*` z `app/src/` (server nepotrebuje Composer) |
| `app/src/Konfig.php` | načíta `config/config.php` (iná cesta: premenná `CERGOVRUN_CONFIG`) |
| `app/src/Db.php` | PDO: utf8mb4, výnimky, prepared statements bez emulácie, prísny `sql_mode`, čas v UTC |
| `app/src/Prostredie.php` | `Prostredie::over()` na začiatku webových vstupov: chýbajúce `pdo_mysql`, `mbstring` alebo `sodium` = jasná chyba (bez záložného riešenia) |
| `app/src/Migracie.php` | spúšťač migrácií, evidencia v `adm_migracie` |
| `app/migracie/NNNN_nazov.sql` | migrácie, spúšťajú sa v poradí názvu |
| `app/migruj.php` | `php app/migruj.php` spustí nespustené migrácie (len z príkazového riadku) |
| `config/config.example.php` | vzor konfigurácie; skutočný `config/config.php` je v `.gitignore` |
| `vyvoj/` | `composer.json`, PHPUnit (`phpunit.xml.dist`, `tests/`); Composer je len na vývoj. Nie je v koreni repa, lebo Netlify by pri `composer.json` v koreni spustil `composer install`. Na server nejde. |

## Pravidlá migrácií
- Nový súbor `NNNN_nazov.sql` (malé písmená, číslice, `_`). Spustenú migráciu nemeň, zmena patrí do novej
  (spúšťač porovnáva SHA-256 a pri zmene skončí chybou).
- Príkaz končí `;` na konci riadku, komentáre len celé riadky `-- …`, žiadne procedúry ani `DELIMITER`.
- SQL musí bežať na **MariaDB 11.4 aj MySQL 8.4**: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
  pri každej tabuľke, bez natívneho `JSON` (dáta sú `TEXT`), bez syntaxe len jednej z databáz, bez pomenovaných časových pásiem.
- DDL sa nedá vrátiť: pri chybe v polovici migrácie treba DB opraviť ručne (alebo z testov zistiť chybu skôr).

## Lokálne prostredie (Windows, prenosné, bez inštalácie)
Nástroje sú v `Claude Projects\Simulácie a kalkulácie\tools\` (nie sú na PATH):
`php\php.exe` (PHP 8.3.37 NTS), `composer\composer.phar` (2.11.3), `mysql\` (MySQL 8.4.13, `my.ini`: 127.0.0.1:3307,
dáta v `mysql\data`, root bez hesla len lokálne).

Prečo MySQL a nie MariaDB: Smart App Control vo Windows blokuje nepodpísané binárky MariaDB (aj `php_sodium.dll`).
MySQL 8.4 je podpísaná Oraclom. Websupport ponúka obe, SQL píšeme pre obe.

V PowerShelli (z priečinka repa):
```powershell
$t = "$env:USERPROFILE\Documents\Claude Projects\Simulácie a kalkulácie\tools"
```
Spustiť MySQL (beží, kým sa okno nezavrie; vypnutie `Ctrl+C` alebo `& "$t\mysql\bin\mysqladmin.exe" -h 127.0.0.1 -P 3307 -u root shutdown`):
```powershell
& "$t\mysql\bin\mysqld.exe" "--defaults-file=$t\mysql\my.ini" --console
```
Prvé spustenie: závislosti a lokálna DB:
```powershell
& "$t\php\php.exe" "$t\composer\composer.phar" install -d vyvoj
& "$t\mysql\bin\mysql.exe" -h 127.0.0.1 -P 3307 -u root -e "CREATE DATABASE IF NOT EXISTS cergovrun_lokal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```
Skopíruj `config/config.example.php` na `config/config.php` (port 3307, DB `cergovrun_lokal`, používateľ `root`, prázdne heslo), potom:
```powershell
& "$t\php\php.exe" app\migruj.php
```
Testy (DB `cergovrun_test` sa pri každom teste **zmaže a vytvorí nanovo**; iné nastavenie v kópii `vyvoj\phpunit.xml`):
```powershell
& "$t\php\php.exe" vyvoj\vendor\bin\phpunit -c vyvoj
```

`my.ini` musí byť v kódovaní Windows-1250 (nie UTF-8), inak MySQL nenájde cestu s diakritikou.
