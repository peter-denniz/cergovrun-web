-- Krok 6: fotky a súbory na stiahnutie. Súbory ležia v úložisku médií (config media_ulozisko, mimo webrootu);
-- pri zverejnení sa skopírujú do webu klubu do priečinka media/ (fotky) a media/subory/ (súbory).
-- druh: fotka (prekódovaná, varianty bez EXIF) alebo subor (PDF/GPX bez úprav).
-- nazov: náhodné meno bez prípony, ktoré vytvoril server (nikdy nie meno od používateľa).
-- varianty: JSON [[šírka, výška, "súbor"], ...] pri fotke, [[0, 0, "súbor"]] pri súbore.
-- povodne_meno: meno súboru od používateľa len na zobrazenie (nepoužíva sa v cestách).
-- popis: alternatívny text fotky alebo názov súboru na stiahnutie.
CREATE TABLE adm_media (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    druh ENUM('fotka','subor') NOT NULL,
    nazov VARCHAR(100) NOT NULL,
    typ VARCHAR(60) NOT NULL,
    sirka INT UNSIGNED NOT NULL DEFAULT 0,
    vyska INT UNSIGNED NOT NULL DEFAULT 0,
    varianty TEXT NOT NULL,
    velkost INT UNSIGNED NOT NULL DEFAULT 0,
    povodne_meno VARCHAR(200) NOT NULL DEFAULT '',
    popis VARCHAR(200) NOT NULL DEFAULT '',
    album VARCHAR(120) NULL,
    nahral INT UNSIGNED NULL,
    nahrate DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adm_media_nazov (nazov),
    KEY ix_adm_media_druh (druh, nahrate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
