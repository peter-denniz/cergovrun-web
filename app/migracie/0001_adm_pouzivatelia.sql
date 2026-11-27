-- Krok 1: používatelia administrácie (prihlásenie, tokeny a blokovanie pridá krok 2).
-- Časy sú v UTC (Db::pripoj nastaví time_zone '+00:00').
CREATE TABLE adm_pouzivatelia (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(190) NOT NULL,
    meno VARCHAR(80) NOT NULL DEFAULT '',
    heslo_hash VARCHAR(255) NULL,
    rola ENUM('hlavny_admin','admin','redaktor') NOT NULL DEFAULT 'redaktor',
    zablokovany TINYINT(1) NOT NULL DEFAULT 0,
    vytvorene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    upravene DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    posledne_prihlasenie DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_adm_pouzivatelia_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
