-- Krok 2 úprav po teste: dátum a čas odfotenia fotky (EXIF DateTimeOriginal). Číta ho prehliadač pred zmenšením fotky
-- (zmenšená fotka EXIF nemá), prípadne server z pôvodného súboru. NULL = neznámy. Podľa neho sa fotky v galérii
-- filtrujú a radia. Čas je lokálny čas fotoaparátu bez časového pásma.
ALTER TABLE adm_media
    ADD COLUMN datum_fotenia DATETIME NULL AFTER popis,
    ADD KEY ix_adm_media_fotenie (druh, datum_fotenia);
