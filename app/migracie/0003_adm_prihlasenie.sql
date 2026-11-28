-- Krok 2: blokovanie prihlásenia, tokeny pozvánok a obnovy hesla, verzia relácie.
-- Časy sú v UTC a zapisuje ich PHP (nie NOW()), aby sa dali testovať.
-- relacia_verzia: zvýši sa pri zmene hesla, roly alebo zablokovaní; relácia so starou verziou sa odhlási.
ALTER TABLE adm_pouzivatelia ADD COLUMN relacia_verzia INT UNSIGNED NOT NULL DEFAULT 0 AFTER zablokovany;

-- Počítadlo zlých pokusov: typ email = SHA-256 e-mailu (malé písmená), typ ip = HMAC-SHA256 IP adresy.
-- 5 zlých pokusov do 15 minút = blokovanie na 15 minút (Blokovanie.php).
CREATE TABLE adm_prihlasenia (
    typ ENUM('email','ip') NOT NULL,
    kluc CHAR(64) NOT NULL,
    zle_pokusy TINYINT UNSIGNED NOT NULL DEFAULT 0,
    prvy_zly DATETIME NULL,
    blokovane_do DATETIME NULL,
    zmenene DATETIME NOT NULL,
    PRIMARY KEY (typ, kluc),
    KEY ix_adm_prihlasenia_zmenene (zmenene)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tokeny pozvánok a obnovy hesla: uložený len SHA-256 tokenu, platnosť 1 h, jednorazové (pouzity).
CREATE TABLE adm_tokeny (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    pouzivatel_id INT UNSIGNED NOT NULL,
    typ ENUM('pozvanka','obnova') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    vytvorene DATETIME NOT NULL,
    plati_do DATETIME NOT NULL,
    pouzity DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adm_tokeny_hash (token_hash),
    KEY ix_adm_tokeny_pouzivatel (pouzivatel_id, typ),
    CONSTRAINT fk_adm_tokeny_pouzivatel FOREIGN KEY (pouzivatel_id) REFERENCES adm_pouzivatelia (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
