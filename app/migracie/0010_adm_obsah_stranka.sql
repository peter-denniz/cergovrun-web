-- Úprava 7: úprava obsahu stránok. Texty stránok (titulok, popis, texty šablón a polia O klube) sú riadky adm_obsah
-- typu `stranka` (kľúč = "web/vystup"), s konceptom, verziou a históriou ako preteky.
ALTER TABLE adm_obsah
    MODIFY typ ENUM('novinka','pretek','trat','vybeh','klub','album','stranka') NOT NULL;
