-- Výzvy Behaj Čergov podľa kontraktu v zadanie-vyzvy.md („Kontrakt s administráciou“, 27. 11. 2026).
-- Strava ID sa neukladá surové: kluc = HMAC s rôznym účelom v každej tabuľke, aby sa rebríček nedal spojiť s tokenmi.

-- kluc = HMAC(vyzvy_hmac_kluc, 'strava|' + athlete_id); tokeny šifrované sodium_crypto_secretbox (vyzvy_sifra_kluc).
CREATE TABLE vyz_sportovci (
    kluc CHAR(64) NOT NULL,
    access_sifra VARBINARY(512) NOT NULL,
    refresh_sifra VARBINARY(512) NOT NULL,
    plati_do DATETIME NOT NULL,
    rozsah VARCHAR(64) NOT NULL,
    vytvorene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pouzite DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (kluc),
    KEY ix_vyz_sportovci_pouzite (pouzite)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- kluc = HMAC(vyzvy_hmac_kluc, 'rebricek|' + athlete_id); nové odoslanie za to isté obdobie prepíše záznam (upsert).
CREATE TABLE vyz_zaznamy (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kluc CHAR(64) NOT NULL,
    obdobie ENUM('tyzden','mesiac','rok') NOT NULL,
    obdobie_od DATE NOT NULL,
    meno VARCHAR(40) NOT NULL,
    km DECIMAL(6,1) NOT NULL,
    vyskove_m INT UNSIGNED NOT NULL,
    suhlas DATETIME NOT NULL,
    vytvorene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    skryte TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_vyz_zaznamy_kluc_obdobie (kluc, obdobie, obdobie_od),
    KEY ix_vyz_zaznamy_rebricek (obdobie, obdobie_od, skryte)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- odtlacok = HMAC(vyzvy_hmac_kluc, 'ip|' + IP) alebo kľúč rebríčka; okno_od = začiatok hodiny; mazanie starších ako 2 dni.
CREATE TABLE vyz_limity (
    odtlacok CHAR(64) NOT NULL,
    akcia ENUM('odoslanie','pripojenie') NOT NULL,
    okno_od DATETIME NOT NULL,
    pocet SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (odtlacok, akcia, okno_od)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jediný riadok s id = 1; upravil → adm_pouzivatelia.id (INT UNSIGNED kvôli cudziemu kľúču).
CREATE TABLE vyz_vyzva (
    id TINYINT UNSIGNED NOT NULL,
    nazov VARCHAR(80) NOT NULL DEFAULT '',
    text TEXT NOT NULL,
    aktivna TINYINT(1) NOT NULL DEFAULT 0,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    upravil INT UNSIGNED NULL,
    PRIMARY KEY (id),
    CONSTRAINT ck_vyz_vyzva_jeden CHECK (id = 1),
    CONSTRAINT fk_vyz_vyzva_upravil FOREIGN KEY (upravil) REFERENCES adm_pouzivatelia (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO vyz_vyzva (id, nazov, text, aktivna) VALUES (1, '', '', 0);
