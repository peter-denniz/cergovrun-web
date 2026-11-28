"""Odvodenie bodov trás (data/trate.json) zo súborov GPX.

Postup (pôvodný aj tento, reprodukuje existujúce body presne; bude sa portovať do PHP):

1. Z GPX sa vezmú body `trkpt` (ak žiadne nie sú, `rtept`) v poradí v súbore: (lat, lon, ele).
2. Vzdialenosť: haversine, polomer Zeme R = 6371 km. Kumulatívna vzdialenosť c[i] v km,
   c[0] = 0, c[i] = c[i-1] + haversine(bod[i-1], bod[i]) (bez zaokrúhľovania medzi krokmi).
3. Redukcia: n = počet bodov, krok = max(1, n // 160) (celočíselné delenie).
   Vyberú sa indexy 0, krok, 2*krok, ... (len < n) a navyše vždy posledný index n-1
   (ak tam už nie je).
4. Výstupný bod: [km, lat, lon, výška]; km = round(c[i], 3), lat a lon = round(x, 5),
   výška = floor(ele + 0.5) ako celé číslo. Prvý bod má km celé číslo 0;
   aj ďalšie celé km (napr. 4.000) sa zapisujú ako celé číslo `4` (nie `4.0`).
5. Zaokrúhlenie. km, lat, lon: Python `round(x, d)`, teda správne zaokrúhlená hodnota
   binárneho čísla (nie desiatkového zápisu). Takto vznikli existujúce body; polovice
   desiatkového zápisu (Strava má 7 desatinných miest, napr. 49.2172250) rozhoduje binárna
   reprezentácia. PHP `round()` (predzaokrúhľuje na 15 platných cifier, polovice od nuly)
   by v 15 z 662 hodnôt dalo o 1e-5 viac; PHP port preto musí výsledok overiť voči fixture
   a nepoužívať `round()` naslepo (fixture z umirak.gpx má 5 desatinných miest, teda bez
   polovíc, a pasuje na oba spôsoby).
   Výška: floor(ele + 0.5) (polovica nahor; Python `round` by dal párne číslo, PHP od nuly);
   ide o jednu operáciu sčítania a floor v dvojitej presnosti, čo sa v PHP zopakuje rovnako.
"""

import argparse
import json
import math
import os
import sys
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

POLOMER_ZEME_KM = 6371.0
CIEL_BODOV = 160
PRESNOST_KM = 3
PRESNOST_SURADNIC = 5

KORENOVY_ADRESAR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CESTA_TRATE = os.path.join(KORENOVY_ADRESAR, "data", "trate.json")


class ChybaGpx(ValueError):
    """Neplatný alebo nebezpečný vstup GPX."""


def _lokalny_nazov(znacka):
    """Názov elementu bez menného priestoru ('{uri}trkpt' -> 'trkpt')."""
    return znacka.rsplit("}", 1)[-1] if isinstance(znacka, str) else ""


def zaokruhli(x, desatinne):
    """Správne zaokrúhlenie binárnej hodnoty (Python round); pozri hlavičku modulu."""
    return round(x, desatinne)

def haversine_km(a, b, polomer=POLOMER_ZEME_KM):
    """Vzdialenosť dvoch bodov (lat, lon, ...) v km."""
    f1, f2 = math.radians(a[0]), math.radians(b[0])
    dl = math.radians(b[1] - a[1])
    h = math.sin((f2 - f1) / 2) ** 2 + math.cos(f1) * math.cos(f2) * math.sin(dl / 2) ** 2
    return 2 * polomer * math.asin(math.sqrt(h))


def body_gpx(text):
    """Body (lat, lon, ele) z GPX; text je str alebo bytes. Neplatný vstup -> ChybaGpx."""
    if isinstance(text, (bytes, bytearray)):
        if b"\x00" in text or text[:2] in (b"\xff\xfe", b"\xfe\xff"):
            raise ChybaGpx("Kódovanie UTF-16 nie je podporované")
        try:
            text = bytes(text).decode("utf-8-sig")
        except UnicodeDecodeError as e:
            raise ChybaGpx("GPX nie je v UTF-8") from e
    vel = text.upper()
    if "<!DOCTYPE" in vel or "<!ENTITY" in vel:
        raise ChybaGpx("GPX obsahuje DOCTYPE alebo ENTITY, odmietnuté")
    try:
        koren = ET.fromstring(text)
    except ET.ParseError as e:
        raise ChybaGpx("GPX nie je platné XML: %s" % e) from e
    if _lokalny_nazov(koren.tag) != "gpx":
        raise ChybaGpx("Koreňový element nie je gpx")
    prvky = [e for e in koren.iter() if _lokalny_nazov(e.tag) == "trkpt"]
    if not prvky:
        prvky = [e for e in koren.iter() if _lokalny_nazov(e.tag) == "rtept"]
    body = []
    for i, e in enumerate(prvky):
        try:
            lat = float(e.get("lat"))
            lon = float(e.get("lon"))
        except (TypeError, ValueError) as ex:
            raise ChybaGpx("Bod %d: chýba alebo je zlé lat/lon" % i) from ex
        ele_el = next((d for d in e if _lokalny_nazov(d.tag) == "ele"), None)
        if ele_el is None or ele_el.text is None:
            raise ChybaGpx("Bod %d nemá ele" % i)
        try:
            ele = float(ele_el.text)
        except ValueError as ex:
            raise ChybaGpx("Bod %d: zlé ele" % i) from ex
        if not (math.isfinite(lat) and math.isfinite(lon) and math.isfinite(ele)):
            raise ChybaGpx("Bod %d: nekonečná hodnota" % i)
        if not (-90 <= lat <= 90 and -180 <= lon <= 180):
            raise ChybaGpx("Bod %d: súradnice mimo rozsahu" % i)
        body.append((lat, lon, ele))
    return body


def trasa(body, ciel=CIEL_BODOV):
    """Zredukovaná trasa [[km, lat, lon, ele], ...] (postup v hlavičke modulu)."""
    n = len(body)
    if n < 2:
        raise ChybaGpx("Trasa potrebuje aspoň 2 body")
    krok = max(1, n // ciel)
    indexy = list(range(0, n, krok))
    if indexy[-1] != n - 1:
        indexy.append(n - 1)
    kum = [0.0] * n
    for i in range(1, n):
        kum[i] = kum[i - 1] + haversine_km(body[i - 1], body[i])
    vysledok = []
    for i in indexy:
        lat, lon, ele = body[i]
        km = 0 if i == 0 else round(kum[i], PRESNOST_KM)
        if km == int(km):
            km = int(km)  # celé km sa v súbore píšu bez ".0" (napr. 4, nie 4.0)
        vysledok.append([km, zaokruhli(lat, PRESNOST_SURADNIC), zaokruhli(lon, PRESNOST_SURADNIC),
                         int(math.floor(ele + 0.5))])
    return vysledok


def vycisti_gpx(text, nazov):
    """Nový GPX 1.1 len s názvom a bodmi (lat, lon, ele); bez času, tepu, extensions, metadát."""
    body = body_gpx(text)
    riadky = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<gpx version="1.1" creator="gpx_na_trate" xmlns="http://www.topografix.com/GPX/1/1">',
        " <trk>",
        "  <name>%s</name>" % escape(nazov),
        "  <trkseg>",
    ]
    for lat, lon, ele in body:
        riadky.append('   <trkpt lat="%r" lon="%r"><ele>%r</ele></trkpt>' % (lat, lon, ele))
    riadky += ["  </trkseg>", " </trk>", "</gpx>", ""]
    return "\n".join(riadky)


def format_trate(data):
    """Presný formát data/trate.json: koreň rozbalený, každý kľúč na jednom riadku, LF, koncový \\n."""
    casti = []
    for kluc, hodnota in data.items():
        casti.append(" %s: %s" % (json.dumps(kluc, ensure_ascii=False),
                                  json.dumps(hodnota, ensure_ascii=False, separators=(",", ":"))))
    return "{\n" + ",\n".join(casti) + "\n}\n"


def nacitaj_trate(cesta=CESTA_TRATE):
    with open(cesta, encoding="utf-8") as f:
        return json.load(f)


def zapis_trate(cesta, kluc, body_trasy):
    """Aktualizuje (alebo pridá na koniec) kľúč; ostatné kľúče a ich poradie zachová."""
    data = nacitaj_trate(cesta) if os.path.exists(cesta) else {}
    data[kluc] = body_trasy
    with open(cesta, "w", encoding="utf-8", newline="\n") as f:
        f.write(format_trate(data))


def _nacitaj_subor(cesta):
    with open(cesta, "rb") as f:
        return f.read()


def main(argv=None):
    p = argparse.ArgumentParser(description="Odvodí body trasy v data/trate.json z GPX.")
    p.add_argument("kluc", help="kľúč trasy v trate.json (napr. hreben)")
    p.add_argument("subor", help="vstupný GPX")
    p.add_argument("--vycisti", metavar="CIEL.gpx", help="zapíše vyčistený GPX (bez času, tepu, extensions)")
    p.add_argument("--nazov", help="názov trasy vo vyčistenom GPX (predvolene kľúč)")
    p.add_argument("--trate", default=CESTA_TRATE, help="cesta k trate.json (predvolene data/trate.json)")
    a = p.parse_args(argv)
    try:
        text = _nacitaj_subor(a.subor)
        body = body_gpx(text)
        vysledok = trasa(body)
        if a.vycisti:
            with open(a.vycisti, "w", encoding="utf-8", newline="\n") as f:
                f.write(vycisti_gpx(text, a.nazov or a.kluc))
    except (ChybaGpx, OSError) as e:
        print("Chyba: %s" % e, file=sys.stderr)
        return 1
    zapis_trate(a.trate, a.kluc, vysledok)
    print("%s: %d bodov GPX -> %d bodov, %.3f km" % (a.kluc, len(body), len(vysledok), vysledok[-1][0]))
    return 0


if __name__ == "__main__":
    sys.exit(main())
