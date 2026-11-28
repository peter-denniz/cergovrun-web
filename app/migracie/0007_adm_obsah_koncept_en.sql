-- Krok 7: rozpracovaná EN verzia preteku (rovnako ako `koncept` pri SK časti). `data_en` je zverejnená EN verzia
-- (objekt len s anglickými poľami, prázdne pole = použije sa SK text); `koncept_en` je jej neuložená na web verzia.
ALTER TABLE adm_obsah
    ADD COLUMN koncept_en MEDIUMTEXT NULL AFTER koncept;
