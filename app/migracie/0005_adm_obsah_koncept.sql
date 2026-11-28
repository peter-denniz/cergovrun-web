-- Krok 5: rozpracovaná verzia zverejnenej položky a verzia pre súbežné úpravy.
-- koncept: neuložená na web verzia zverejnenej položky (rovnaký tvar ako `data`); NULL = žiadne rozpracované zmeny.
--   Web sa generuje vždy z `data` zverejnených položiek, preto rozpracovaný článok neunikne pri cudzom zverejnení.
-- verzia: zvýši sa pri každej zmene; editor ju posiela späť a pri nezhode uloženie odmietne (niekto medzitým zmenil).
ALTER TABLE adm_obsah
    ADD COLUMN koncept MEDIUMTEXT NULL AFTER data_en,
    ADD COLUMN verzia INT UNSIGNED NOT NULL DEFAULT 1 AFTER koncept;
