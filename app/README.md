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
| `app/migruj.php` | `php app/migruj.php` spustí nespustené migrácie (len z príkazového riadku). Bez CLI (Websupport): administrácia pri nespustených migráciách ukáže „Databáza potrebuje aktualizáciu (chýba: …)“ a hlavnému adminovi tlačidlo **Aktualizovať databázu** (tá istá logika; ostatní vidia „kontaktujte správcu“; prihlásenie funguje ďalej). Zmenenú už spustenú migráciu tlačidlo neopraví. |
| `app/vyzvy/admin.php` | funkcie Výziev pre administráciu (menný priestor `Vyzvy`, kontrakt v `zadanie-vyzvy.md`): `rebricek`, `skrytZaznam`, `zmazatZaznam`, `vyzvaCitaj`, `vyzvaUloz`; len DB nad `vyz_zaznamy` a `vyz_vyzva`, nikdy nevracia `kluc`; načítava ho `Obsah\VyzvaSprava` cez `require_once` (autoloader tried nepokrýva) |
| `config/config.example.php` | vzor konfigurácie; skutočný `config/config.php` je v `.gitignore` |
| `vyvoj/` | `composer.json`, PHPUnit (`phpunit.xml.dist`, `tests/`); Composer je len na vývoj. Nie je v koreni repa, lebo Netlify by pri `composer.json` v koreni spustil `composer install`. Na server nejde. |

## Pravidlá migrácií
- Nový súbor `NNNN_nazov.sql` (malé písmená, číslice, `_`). Spustenú migráciu nemeň, zmena patrí do novej
  (spúšťač porovnáva SHA-256 a pri zmene skončí chybou).
- Príkaz končí `;` na konci riadku, komentáre len celé riadky `-- …`, žiadne procedúry ani `DELIMITER`.
- SQL musí bežať na **MariaDB 11.4 aj MySQL 8.4**: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
  pri každej tabuľke, bez natívneho `JSON` (dáta sú `TEXT`), bez syntaxe len jednej z databáz, bez pomenovaných časových pásiem.
- DDL sa nedá vrátiť: pri chybe v polovici migrácie treba DB opraviť ručne (alebo z testov zistiť chybu skôr).

## Lokálny test (krátko)
Prvé nastavenie raz podľa „Lokálne prostredie“ nižšie (Composer, `config/config.php`, DB `cergovrun_lokal_test`). Potom stačí
jeden príkaz z priečinka repa (spustí MySQL, ak nebeží, migrácie, pri prázdnej DB import `data/*.json` a server):
```powershell
powershell -ExecutionPolicy Bypass -File vyvoj\spusti-lokalne.ps1
```
Testovací účet (heslo sa vypíše len do konzoly, nikam ho nekopírovať do repa ani chatu):
```powershell
& ..\tools\php\php.exe app\vytvor-admina.php test@cergovrun.test "Test" --vygeneruj
```
Otvor `http://127.0.0.1:8080/admin/` (zverejnený web: `http://127.0.0.1:8080/web/`) a vyskúšaj:
1. **Novinky:** nový článok → Náhľad → Zverejniť; článok je na `web/cergovrun.sk/novinky/`. „Zverejniť web znova“ vygeneruje všetko.
2. **Fotky, Galéria, Súbory:** nahrať JPEG výberom alebo **pretiahnutím do rámika** (zmenší sa, EXIF/GPS preč), PDF/GPX tiež; poradie v galérii (číslo 1 = prvá fotka, pri zhode vyhrá presunutá) → Zverejniť; všetky fotky sú na samostatnej stránke `web/cergovrun.sk/galeria/` (menu Galéria, na úvode odkaz „Celá galéria“).
3. **Anglická verzia (len web Behu hrebeňom):** stačí jeden EN text preteku (Preteky › Beh hrebeňom → Zverejniť) alebo EN názov v menu Behu hrebeňom (Vzhľad webu) → vznikne `…/en/` a v hlavičke webu Behu hrebeňom odkaz **EN** (na mobile vedľa ☰). Web klubu EN nemá (bez EN textov
   anglická verzia ani prepínač nie sú, to je zámer).
4. **Výzvy:** názov a text výzvy, „aktívna“ → Uložiť a zverejniť; nadpis aj text sa zmenia v upútavke na úvode a na `vyzvy/` (text pod nadpisom). Rebríček je lokálne
   prázdny (záznamy pribudnú až cez API so Stravou); Skryť/Zmazať pokrývajú testy.
5. **Vzhľad webu:** menu má každý web vlastné (klub, Beh hrebeňom, Umirak); ↑ ↓ menia poradie len vo formulári, na web ide po „Uložiť a zverejniť menu“; zaškrtnutím „na všetkých troch weboch“ sa uloží všade (EN názvy iných webov ostanú). Spoločná pätička → uložiť → web; „Vrátiť pôvodné“ vráti šablónu.
   **Sekcie hlavnej stránky** (na tej istej obrazovke, každý web zvlášť): ↑ ↓ menia poradie sekcií, „Zobraziť“ ich skryje, „Obnoviť náhľad“ ukáže výsledné poradie; na web ide po „Uložiť a zverejniť poradie sekcií“. Úvodný panel s nadpisom ostáva vždy prvý. Skrytá sekcia ostane v kóde stránky (atribút `hidden`). Ak menu odkazuje na skrytú sekciu (napr. „Preteky“ = `#preteky`), obrazovka na to upozorní. Poradie je len v PHP generátore (`zostav.py` ho nepozná, bez nastavenia je výstup rovnaký).
6. **Nový pretek** (Preteky › + Nový pretek, admin): názov, adresa (z názvu bez diakritiky), kópia existujúceho preteku alebo prázdna šablóna, trasa → vznikne **koncept** (na webe nie je). V editore doplniť texty (aj kartu na úvode klubu a EN) → Zverejniť → web preteku je v podpriečinku klubu `web/cergovrun.sk/<adresa>/` (nie subdoména), na úvode klubu pribudne karta a v prepínači pretekov odkaz. „Skryť z webu“ vráti pretek na koncept; „Zmazať pretek“ len hlavný admin so zaškrtnutím (ostane v Histórii). Beh hrebeňom a Umirak sa skryť ani zmazať nedajú. Trať na mape (trate.json): ak má pretek vybraný GPX z knižnice, pri uložení sa z neho prepočíta vlastná trať preteku (kľúč = slug, rovnaký výstup ako `nastroje/gpx_na_trate.py`; zverejní sa spolu s pretekom, chybný GPX = pretek sa neuloží); pri adrese http(s) sa nič nesťahuje a trasa sa vyberá z existujúcich.
7. **História, Zálohy:** Vrátiť zmenu článku, Zálohovať teraz, Stiahnuť.
8. **Používatelia:** pozvať redaktora (odkaz v `vyvoj\posta\posta.txt`), prihlásiť ho – menu bez Používateľov, Pretekov a Vzhľadu.

Lokálne obmedzenia: MySQL namiesto MariaDB, bez rozšírenia sodium, e-maily len do súboru, záloha bez cronu, Strava/API Výziev nie je
pripojené. Overené v prehliadači 28. 11. 2026 (orchestrátor): všetky obrazovky admina na 800 px a 375 px (bez vodorovného posúvania),
web `vyzvy/` bez chýb v konzole.

## Lokálne prostredie (Windows, prenosné, bez inštalácie)
Nástroje sú v priečinku `tools\` vedľa repa, teda `WEB Čergovrun\tools\` (nie sú v gite ani na PATH; od 29. 11. 2026,
predtým `Simulácie a kalkulácie\tools\`). Na iný počítač stačí skopírovať celý `WEB Čergovrun` pri zastavenej MySQL;
`vyvoj\spusti-lokalne.ps1` si cesty v `my.ini` prepíše sám:
`php\php.exe` (PHP 8.3.37 NTS), `composer\composer.phar` (2.11.3), `mysql\` (MySQL 8.4.13, `my.ini`: 127.0.0.1:3307,
dáta v `mysql\data`, root bez hesla len lokálne).

Prečo MySQL a nie MariaDB: Smart App Control vo Windows blokuje nepodpísané binárky MariaDB (aj `php_sodium.dll`).
MySQL 8.4 je podpísaná Oraclom. Websupport ponúka obe, SQL píšeme pre obe.

V PowerShelli (z priečinka repa):
```powershell
$t = (Resolve-Path ..\tools).Path
```
Spustiť MySQL (beží, kým sa okno nezavrie; vypnutie `Ctrl+C` alebo `& "$t\mysql\bin\mysqladmin.exe" -h 127.0.0.1 -P 3307 -u root shutdown`):
```powershell
& "$t\mysql\bin\mysqld.exe" "--defaults-file=$t\mysql\my.ini" --console
```
Prvé spustenie: závislosti a lokálna DB:
```powershell
& "$t\php\php.exe" "$t\composer\composer.phar" install -d vyvoj
& "$t\mysql\bin\mysql.exe" -h 127.0.0.1 -P 3307 -u root -e "CREATE DATABASE IF NOT EXISTS cergovrun_lokal_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```
Skopíruj `config/config.example.php` na `config/config.php` (port 3307, DB `cergovrun_lokal_test`, používateľ `root`, prázdne heslo), potom:
```powershell
& "$t\php\php.exe" app\migruj.php
```
V `config/config.php` doplň aj `admin_url` = `'http://127.0.0.1:8080/admin/'` a `admin_hmac_kluc`
(64 hex znakov: `& "$t\php\php.exe" -r "echo bin2hex(random_bytes(32));"`).

### Lokálne prihlásenie do administrácie (krok 2)
Prvý hlavný admin (heslo sa opýta; prázdne alebo `--vygeneruj` = vygeneruje sa a vypíše len do konzoly):
```powershell
& "$t\php\php.exe" app\vytvor-admina.php admin@cergovrun.test "Meno"
```
Server (smerovač pustí len `/admin/`, nie `config/` ani `app/`), potom otvor `http://127.0.0.1:8080/admin/`:
```powershell
& "$t\php\php.exe" -S 127.0.0.1:8080 vyvoj\lokalny-server.php
```
E-maily (pozvánky, obnova hesla) sa lokálne len zapisujú do `vyvoj\posta\posta.txt` (v `.gitignore`, obsahuje platné
odkazy). Vyskúšať: prihlásenie, 5× zlé heslo (blokovanie 15 min), Používatelia → pozvať redaktora, odkaz z `posta.txt`,
prihlásenie redaktora (Používatelia = 403), Zabudnuté heslo.

| Súbor | Čo |
|---|---|
| `admin/index.php` | tenký vstup vo webroote; `app/` inde: premenná prostredia `CERGOVRUN_APP` |
| `app/src/Admin/Web.php` | konfigurácia, relácia PHP (HttpOnly, SameSite=Lax, Secure pri https, strict mode), odoslanie odpovede |
| `app/src/Admin/Aplikacia.php` | akcie (tabuľka `AKCIE`: metódy + oprávnenie), CSRF na každý POST, používateľ z DB pri každej požiadavke |
| `app/src/Admin/Roly.php` | roly a oprávnenia (`OPRAVNENIA`; ďalšie kroky sem pridajú svoje) |
| `Prihlasenie.php`, `Blokovanie.php` | heslo + blokovanie 15 min po 5 zlých pokusoch (e-mail aj HMAC odtlačok IP) |
| `Tokeny.php` | pozvánky a obnova hesla: v DB len SHA-256, 1 h, jednorazové |
| `Relacia.php`, `Hesla.php`, `Posta.php`, `SuborovaPosta.php`, `Sablony.php` | relácia + CSRF, Argon2id, e-maily, HTML |

### Import a export obsahu (krok 3)
```powershell
& "$t\php\php.exe" app\importuj.php [zdroj] [--prepis]   # data/*.json -> adm_obsah (zdroj predvolene data/, len číta)
& "$t\php\php.exe" app\exportuj.php cielovy-priecinok [--vsetko]  # DB -> *.json v rovnakom tvare (nie priamo do data/)
```
Import odmietne typ, ktorý už v DB je (`--prepis` ho zmaže a nahrá znova); export dáva len zverejnené položky
(`--vsetko` aj koncepty). Kód: `app/src/Obsah/` (`Typy` súbory a typy, `Formatovac` tvar JSON, `Import`, `Export`).

### Generátor webov (krok 4)
```powershell
& "$t\php\php.exe" app\generuj.php cielovy-priecinok [--nahlad] [--adresy weby.netlify.json] [--spoj] [--z-db]
```
Prepis `nastroje/zostav.py` s bajtovo rovnakým výstupom (prepínače ako v Pythone; `--z-db` vezme `data/` z DB cez
`Obsah\Export`, inak z `data/` repa). Cieľ musí byť mimo repa alebo v `dist/`. Každý web sa zostaví do dočasného
`cieľ/.generuje-*` a vymení premenovaním (starý → `.stary-*` → zmaže sa); iné priečinky v cieli ostanú.
Kód `app/src/Generator/`: `Generator` (zostav, spoj, zverejni), `Css` (uzavretie CSS pod `#rozsah`), `Sablona`
(značky `{{...}}`), `Py` (správanie Pythonu: strip, html.escape, json.dumps, konce riadkov), `Subory`.
Test `GeneratorTest` spustí `python nastroje/zostav.py` (Python musí byť na PATH) a porovná všetko bajt po bajte.

### Novinky a zverejnenie (krok 5)
V `config/config.php` doplň (vzor v `config.example.php`):
`'zverejnenie_ciel' => __DIR__ . '/../dist/zverejnene'`, `'nahlad_ciel' => __DIR__ . '/../dist/nahlad'` a lokálne
`'zverejnenie_adresy'` (adresy `http://127.0.0.1:8080/web/<priečinok>/`, aby odkazy medzi webmi nevodili na ostrý web).
Potom `app\migruj.php` (migrácia `0005`), ak je DB prázdna `app\importuj.php`, a server:
```powershell
& "$t\php\php.exe" -S 127.0.0.1:8080 vyvoj\lokalny-server.php
```
- `http://127.0.0.1:8080/admin/` → Novinky: zoznam (hľadanie, filter stavu), **+ Nový článok**, editor s tlačidlami
  **Uložiť koncept**, **Náhľad** (vygeneruje web s týmto konceptom, nič nezverejní, otvorí sa len v tejto relácii),
  **Zverejniť** (uloží a vygeneruje weby do `zverejnenie_ciel`). Pri zverejnenom článku navyše Stiahnuť z webu
  a Zahodiť neuverejnené zmeny; koncept sa dá zmazať.
- `http://127.0.0.1:8080/web/` = zverejnený web (lokálny server ho vydáva zo `zverejnenie_ciel`).
- Úprava zverejneného článku sa ukladá do stĺpca `koncept`; na webe sa prejaví až po Zverejniť (nie pri zverejnení
  iného článku). Zverejnenie beží v DB transakcii: ak generovanie zlyhá, stav sa vráti a web ostane bez zmeny.

Kód: `app/src/Obsah/` `Novinky` (DB), `Clanok` (polia a overenie), `CistenieHtml` (povolené značky), `Zverejnenie`
(export → generátor, náhľad, zámok); `app/src/Admin/` `NovinkyAkcie` (akcie a náhľad súborov), `SablonyNovinky`
(zoznam), `SablonaClanku` (editor); `admin/editor.js` (panel B/I/odkaz/nadpis/zoznam a „Odkaz na súbor“ z knižnice nad textovým poľom: články, HTML polia v Stránkach, bloky vlastných stránok; súbory ide v `data-subory` panela z `Sablony::panelEditora`). `CistenieHtml` v odkazoch pustí http(s), mailto, `media/subory/<súbor>` a kotvu `#id` (v článkoch a výzve bez kotiev); generátor (`Texty::odkazy` / `odkazy_v_texte`, JS `htmlTextu` v `spolocne/obsah.js`) prepíše `media/subory/…` na adresu webu klubu a `#id` na adresu stránky.

### Fotky, galéria a súbory (krok 6)
V `config/config.php` doplň `'media_ulozisko' => __DIR__ . '/../dist/media'` (povinné; mimo repa alebo v `dist/`,
mimo `zverejnenie_ciel` aj `nahlad_ciel`), potom `app\migruj.php` (migrácia `0006`). PHP má predvolene limit nahratia
2 MB, preto server spúšťaj s vyšším limitom:
```powershell
& "$t\php\php.exe" -d upload_max_filesize=20M -d post_max_size=25M -S 127.0.0.1:8080 vyvoj\lokalny-server.php
```
- **Fotky:** nahratie viacerých fotiek naraz (JPEG/PNG/WebP, do 20 MB a 40 Mpx). Server overí typ podľa obsahu
  (`getimagesize` + finfo), rozmery z hlavičky pred dekódovaním, otočí fotku podľa EXIF a znova ju zakóduje cez GD do
  šírok 480/960/1920 px (bez zväčšovania; menšia fotka = jej vlastná šírka). EXIF (aj GPS) zmizne, originál sa neukladá.
  Mená súborov vytvára server (`<16 hex>-<šírka>.jpg`). Popis, zmazanie (použitú fotku nedovolí zmazať).
- **Galéria:** fotky na úvode webu klubu (`galeria.json`): poradie, popis, titulok, výrez (`50% 35%`), odobrať,
  pridať z knižnice; Uložiť / Náhľad / Zverejniť ako pri článku (koncept zverejnenej galérie v `adm_obsah.koncept`).
- **Súbory:** PDF (finfo + `%PDF-`) a GPX (XML bez DOCTYPE, koreň `gpx`) bez úprav, s názvom pre návštevníkov.
- **Článok:** Hlavná fotka = výber aj z knižnice (variant 960 px, popis sa doplní z knižnice).
- Pri každom zverejnení sa súbory knižnice skopírujú do webu klubu: `cergovrun.sk/media/<fotka>`,
  `cergovrun.sk/media/subory/<súbor>`; v obsahu je relatívna cesta `media/…` (ako `galeria/…`).
  Administrácia ukazuje náhľady fotiek cez `?a=media_subor&f=<meno>` (len mená z `adm_media`).

Kód: `app/src/Media/` `Rozmery` (rozmery variantov), `Spracovanie` (kontrola typu, limity, EXIF, GD), `Kniznica`
(`adm_media` + úložisko); `app/src/Obsah/Galeria.php`; `app/src/Admin/` `MediaAkcie`, `SablonyMedia`;
`Web::nahrateSubory` (z `$_FILES`, len `is_uploaded_file`).

### Preteky a anglická verzia (krok 7)
Potrebné: `app\migruj.php` (migrácia `0007`), importované `data/*.json` a admin (rola `admin` a vyššia; redaktor Pretekov nevidí).
- `http://127.0.0.1:8080/admin/` → **Preteky**: zoznam dvoch pretekov a editor (základné polia, zoznamy čísel, občerstvovačiek,
  propozícií, harmonogramu, dopravy, organizátorov, traťové rekordy, archív ročníkov). **Uložiť koncept** / **Náhľad** / **Zverejniť**;
  úprava zverejneného preteku je koncept, kým ju niekto nezverejní (ako pri článku), **Zahodiť neuverejnené zmeny** ju vráti.
  Texty smú byť len čisté (bez `< >` a HTML entít), adresy len `http(s)://`, GPX aj zo súborov knižnice (Súbory).
- **Beh hrebeňom Čergova** má vedľa každého poľa a riadka aj anglický vstup (EN). Prázdny EN vstup = na anglickej stránke sa ukáže slovenský
  text. Anglická stránka `…/en/` sa vygeneruje pri zverejnení, keď je vyplnený aspoň jeden EN text (inak `/en/` nevznikne a web je
  bajtovo ako bez EN). Čergovský umirak EN verziu nemá. Anglické pevné texty stránky sú v slovníku `TEXT_EN` v `stranky/pretek/pretek.js`.
- Prvky formulára: `admin/riadky.js` (tlačidlo „Pridať riadok“). Lokálny server ho vydáva na `/admin/riadky.js`.
- Pravá lišta editorov (`Admin\Lista`, `admin/lista.css`, `admin/lista.js`; CSP `style-src 'self'`): Novinky, Stránky, vlastná stránka,
  Preteky, Galéria, Vzhľad webu, Výzvy. Tlačidlá Uložiť / Náhľad / Zverejniť sú v lište s atribútom `form="…"` (POST je rovnaký ako predtým),
  malé formuláre (Zahodiť, Skryť, Zmazať s potvrdením) sú v lište celé. Stav, „Neuložené zmeny“ (+ varovanie pri odchode), odkazy na náhľad,
  web a Históriu. Pod 900 px pruh dole, „Ďalšie akcie“ zbalené. Vzhľad webu má jednu lištu s tlačidlami menu, sekcií a pätičky (každé uloží svoju časť).

Kód: `app/src/Obsah/` `Pretek` (formulár ↔ objekt, kontroly), `Preteky` (DB, koncept, verzia), `Preklad` (výber EN textu so zálohou SK,
`zluc`/`zlucPreteky`); `Export` zapisuje `preteky.en.json` (len ak EN existuje), `Generator` z neho zloží `en/index.html`
(`stranky.json` → web → `en`, `data`); `app/src/Admin/` `PretekyAkcie`, `SablonaPreteku`. `zostav.py` EN nepozná a kľúč `en` ignoruje.

### Stránky: úprava obsahu stránok (úprava 7)
Potrebné: `app\migruj.php` (migrácia `0010`, typ `stranka` v `adm_obsah`). Menu **Stránky** (oprávnenie `texty_stranok`, už redaktor):
zoznam stránok troch webov a editor polí jednej stránky (koncept → Náhľad → Zverejniť, História s Vrátiť, CSRF, verzia).
- **Definícia polí** je jedna: `stranky/polia.json` (`meta` = titulok, popis, obrázok pri zdieľaní každej stránky zo `stranky.json`;
  `sablony` = texty z šablóny stránky, v šablóne je na ich mieste `{{t <id>}}` a `predvolene` = pôvodný text; `stranky` = zoznam stránok
  v administrácii, pri O klube aj polia z `data/klub.json` s `cesta`). Novú stránku alebo pole pridá záznam v `polia.json` (a značka v šablóne);
  zoznam v administrácii vznikne z `Texty::stranky`, takže sa doň neskôr dajú pridať aj vlastné stránky z blokov.
- **Uloženie**: riadok `adm_obsah` typ `stranka`, kľúč `web/vystup`, `data` = len prepisy, ktoré sa líšia od predvolených (polia z `klub.json`
  pod `_klub`). Stránka bez riadka má predvolené texty. Export zapíše `texty.json` ({web: {vystup: {pole: hodnota}}}, len keď je niečo
  zverejnené; na web sa nekopíruje) a prepisy `_klub` vloží do `klub.json`.
- **Generátory**: `zostav.py` aj `Generator` čítajú `polia.json` a `data/texty.json` rovnako (`prepisy_stranky`, `hodnota_pola`, `texty_sablony`
  v Pythone, `Generator\Texty` v PHP); bez prepisov je výstup bajtovo rovnaký (zlatý test, `GeneratorTest::testZhodaSPrepismiTextov`).
  Texty ide do HTML escapované (pevná medzera ako `&nbsp;`), typ `html` len po čistení `CistenieHtml`.
- Mimo Stránok ostáva: nadpis a text výzvy (Výzvy), menu a pätička (Vzhľad webu), texty preteku vrátane EN (Preteky), články, fotky, výbehy (`vybehy.json`),
  texty natvrdo v skriptoch stránok (`pretek.js` slovník SK/EN, `uvod.js`, `klub.js`, `galeria.js`). Dokument `<title>` stránky preteku a Noviniek po načítaní prepíše skript.

### Vlastné stránky z blokov (úprava 8)
Potrebné: `app\migruj.php` (migrácia `0011`, typ `vlastna` v `adm_obsah`). V **Stránky › + Nová stránka** (admin) sa zvolí web
(klub, Beh hrebeňom, Umirak), nadpis a adresa (slug z nadpisu; validácia a vyhradené adresy ako pri novom preteku + výstupy webu,
preteky klubu a ostatné vlastné stránky webu). Stránka vznikne ako koncept, po zverejnení je na `<web>/<adresa>/`.
- **Editor**: nadpis, úvodný text a bloky (nadpis, text s panelom Odsek/B/I/Odkaz/Zoznam, obrázok z knižnice + alt, odkaz s textom,
  súbor z knižnice); poradie ↑ ↓, + Pridať blok, Odstrániť blok (bez JS, formulár sa len prekreslí). Text čistí `CistenieHtml`
  (p, ul, ol, li, b, strong, i, em, a http/https/mailto, br), odkaz bloku ako vlastný odkaz v menu (nie `javascript:`).
- **Roly**: vytvoriť, prvé zverejnenie, Skryť z webu, Zmeniť adresu = admin; obsah, náhľad, zverejnenie zmien = aj redaktor; Zmazať = hlavný admin.
- **Dáta**: Export zapíše `data/vlastne-stranky.json` (zoznam `{id, web, slug, nazov, uvod, bloky}`, len zverejnené; na web sa nekopíruje).
  `zostav.py` (`vlastne_stranky`, `hodnoty_vlastnej`) aj `Generator\VlastnaStranka` z neho poskladajú `<slug>/index.html` zo šablóny
  `_vlastna` v `stranky.json` (`stranky/vlastna/`), bajtovo rovnako (`GeneratorTest::testZhodaSVlastnymiStrankami`).
- **Menu**: vo Vzhľade webu položka druhu Stránka „Vlastná: …“ (kľúč `vlastna:<id>`, len zverejnené stránky); po zmene adresy vedie
  na novú, skrytá alebo zmazaná stránka z menu pri ďalšom zverejnení vypadne.

### História zmien, Vrátiť a zálohy (krok 9)
Potrebné: `app\migruj.php` (migrácia `0008`, tabuľka `adm_historia`) a v `config/config.php` `'zaloha_priecinok' => __DIR__ . '/../dist/zalohy'`
(mimo repa alebo v `dist/`, mimo `zverejnenie_ciel`, `nahlad_ciel`, `media_ulozisko`; inak administrácia aj skript odmietnu).
- **História** (menu História, rola admin a vyššia): každé uloženie, zverejnenie, stiahnutie, zahodenie zmien a zmazanie článku, galérie
  a preteku zapíše `Obsah\Historia::zmen` v **tej istej transakcii** ako zmenu (kto, kedy, čo, celý riadok `adm_obsah` pred zmenou,
  texty bajtovo). Neúspešná zmena (stará verzia, zlyhané zverejnenie) záznam nezanechá. Filter podľa položky (klik na názov) a typu,
  Detail ukáže stav pred zmenou (SK/EN, koncept) a či sa líši od dnešného.
- **Vrátiť** = položka dostane stav, aký mala pred zvolenou zmenou, ako **nová zmena** (záznam `vratenie`, dá sa vrátiť späť).
  Formulár nesie len id záznamu a verziu položky (CSRF, POST); iná verzia = 409. Ak je položka teraz alebo po vrátení zverejnená,
  beží v transakcii zverejnenia (web sa vygeneruje znova; pri chybe sa nezmení DB ani web). Zmazaný koncept sa vráti s pôvodným id.
  Vytvorenie sa nevracia. Odmietne sa, ak starý stav používa fotku/súbor, ktorý sa medzitým z knižnice zmazal.
- **Zálohy** (menu Zálohy, admin): zoznam a **Zálohovať teraz**; **Stiahnuť** len hlavný admin (záloha obsahuje účty, hashe hesiel a
  šifrované tokeny Výziev). Záloha = `zaloha-RRRRMMDD-HHMMSS.tar` (UTC) s `databaza.sql.gz` (tabuľky `adm_*` a `vyz_*`, výpis v PHP,
  jeden príkaz na riadok, hodnoty hexadecimálne), `media/` (kópia úložiska) a `info.json` (počty, SHA-256 výpisu).
```powershell
& "$t\php\php.exe" app\zaloha.php      # záloha + rotácia (zaloha_dni, 30) + vyčistenie histórie (historia_dni, 365)
& "$t\php\php.exe" app\obnov-zalohu.php dist\zalohy\zaloha-….tar --db cergovrun_obnova_test [--media prázdny-priečinok]
```
Obnova skriptom ide **len do DB s menom `*_test`** (vytvorí ju; tabuľky `adm_*`/`vyz_*` nahradí), overí kontrolný súčet a archív s inými
súbormi odmietne. **Ostrá obnova (ručne, keď treba):** v WebAdmine/phpMyAdmine najprv export aktuálnej DB, potom rozbaliť `.tar`
(napr. 7-Zip), `databaza.sql.gz` importovať cez phpMyAdmin (Import, kódovanie utf-8) a obsah `media/` nahrať do `media_ulozisko`;
nakoniec v administrácii Novinky → **Zverejniť web znova**.

**Cron na serveri (krok 12):** v WebAdmine → Plánované úlohy každú noc, napr. o 3:15:
```
15 3 * * * /usr/local/bin/php /cesta/k/app/zaloha.php
```
(cestu k PHP 8.3 a k `app/` overiť v kroku 0; výstup chyby ide na stderr, kód 1). Ak cron nebude, náhrada „pri prvom prihlásení admina
v daný deň“ zatiaľ nie je (otvorené v zadaní). Websupport robí vlastné denné zálohy navyše.

Kód: `app/src/Obsah/Historia.php` (zápis, zoznam, Vrátiť, čistenie), `app/src/Zalohy/` `Vypis` (SQL výpis/nahratie cez PDO, bez
`mysqldump`), `Zalohy` (archív, zoznam, rotácia, obnova, kontrola priečinka); `app/src/Admin/` `HistoriaAkcie`, `SablonyHistoria`;
`Odpoved::$subor` (stiahnutie súboru bez načítania do pamäte).

Testy (DB `cergovrun_test` sa pri každom teste **zmaže a vytvorí nanovo**, `ZalohaTest` si vytvorí a na konci zmaže aj `cergovrun_obnova_test`; iné nastavenie v kópii `vyvoj\phpunit.xml`):
```powershell
& "$t\php\php.exe" vyvoj\vendor\bin\phpunit -c vyvoj
```

`my.ini` musí byť v kódovaní Windows-1250 (nie UTF-8), inak MySQL nenájde cestu s diakritikou.
