-- Úprava 8: vlastné stránky z blokov (Stránky › Nová stránka). Riadok adm_obsah typu `vlastna`: web = klub/hreben/umirak,
-- kľúč = "web/slug", data = {slug, nazov, uvod, bloky}; koncept, verzia a história ako ostatné typy.
ALTER TABLE adm_obsah
    MODIFY typ ENUM('novinka','pretek','trat','vybeh','klub','album','stranka','vlastna') NOT NULL;
