-- Krok 3: obsah webov v DB (import z data/*.json a export späť v rovnakom formáte).
-- `data` je TEXT (nie natívny JSON): MySQL by preusporiadal kľúče a export by nebol bajtovo rovnaký.
-- Časy sú v UTC.

-- Jeden riadok = jedna položka obsahu. `data` je celý objekt položky tak, ako je v data/*.json
-- (vrátane slug/datum/ukazka); stĺpce kluc, web, datum a ukazka sú z neho odvodené a slúžia na hľadanie a triedenie.
-- typ: novinka, pretek, trat, vybeh, klub, album. web: klub, hreben, umirak (pri preteku a trati = slug/kľúč trasy).
-- kluc: slug alebo id, jedinečný v rámci typu (klub a album: pevný kľúč 'klub' / 'galeria').
CREATE TABLE adm_obsah (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    typ ENUM('novinka','pretek','trat','vybeh','klub','album') NOT NULL,
    web VARCHAR(40) NOT NULL DEFAULT 'klub',
    kluc VARCHAR(120) NOT NULL,
    stav ENUM('koncept','zverejnene') NOT NULL DEFAULT 'koncept',
    poradie INT NOT NULL DEFAULT 0,
    datum VARCHAR(16) NOT NULL DEFAULT '',
    ukazka TINYINT(1) NOT NULL DEFAULT 0,
    data MEDIUMTEXT NOT NULL,
    data_en MEDIUMTEXT NULL,
    upravil INT UNSIGNED NULL,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    zverejnene DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adm_obsah_typ_kluc (typ, kluc),
    KEY ix_adm_obsah_typ_stav_poradie (typ, stav, poradie),
    KEY ix_adm_obsah_web (web, typ)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stránky webov zložené z blokov (obsah `bloky` doplní krok 10; zatiaľ prázdna).
CREATE TABLE adm_stranky (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    web VARCHAR(40) NOT NULL,
    adresa VARCHAR(190) NOT NULL,
    titul VARCHAR(190) NOT NULL DEFAULT '',
    sablona VARCHAR(60) NOT NULL DEFAULT '',
    bloky MEDIUMTEXT NOT NULL,
    stav ENUM('koncept','zverejnene') NOT NULL DEFAULT 'koncept',
    poradie INT NOT NULL DEFAULT 0,
    upravil INT UNSIGNED NULL,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adm_stranky_web_adresa (web, adresa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nastavenia ako kľúč a hodnota (TEXT, JSON alebo text). Import ukladá `trate._popis` (poznámka na začiatku trate.json);
-- menu, pätičku a vzhľad doplnia ďalšie kroky.
CREATE TABLE adm_nastavenia (
    kluc VARCHAR(120) NOT NULL,
    hodnota MEDIUMTEXT NOT NULL,
    upravil INT UNSIGNED NULL,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (kluc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
