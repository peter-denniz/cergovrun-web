-- Krok 9: história zmien obsahu (kto, kedy, čo, stav pred zmenou) pre tlačidlo Vrátiť.
-- Záznam sa zapisuje v tej istej transakcii ako zmena (Obsah\Historia), takže zmena bez záznamu ani záznam bez zmeny nevznikne.
-- entita: 'obsah' = riadok adm_obsah (polozka_id = adm_obsah.id); neskôr 'vyz_zaznam' (Výzvy: len id a obdobie v `nazov`,
--   `pred` NULL, žiadne meno – GDPR).
-- pred: JSON s pôvodnými textami stĺpcov riadku pred zmenou (data, koncept … ako reťazce, bajtovo); NULL = položka predtým
--   neexistovala (vytvorenie) alebo sa stav neukladá.
-- vratene_z: pri akcii 'vratenie' id záznamu, ktorého stav sa obnovil.
-- Bez cudzieho kľúča na adm_obsah: história zmazaného konceptu musí ostať (dá sa vrátiť). Uchováva sa 1 rok (app/zaloha.php).
CREATE TABLE adm_historia (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kedy DATETIME NOT NULL,
    kto INT UNSIGNED NULL,
    entita VARCHAR(20) NOT NULL,
    polozka_id INT UNSIGNED NOT NULL,
    typ VARCHAR(20) NOT NULL DEFAULT '',
    kluc VARCHAR(120) NOT NULL DEFAULT '',
    nazov VARCHAR(190) NOT NULL DEFAULT '',
    akcia VARCHAR(20) NOT NULL,
    pred MEDIUMTEXT NULL,
    vratene_z INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY ix_adm_historia_polozka (entita, polozka_id, id),
    KEY ix_adm_historia_typ (entita, typ, id),
    KEY ix_adm_historia_kedy (kedy)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
