"""Poskladá samostatné weby do dist/<priecinok>/ podľa weby.json a stranky/stranky.json.
Každý priečinok obsahuje všetko, čo potrebuje (spoločné súbory, dáta, stránky), aby naň mohla ukazovať subdoména.

  python nastroje/zostav.py            # adresy z weby.json
  python nastroje/zostav.py --nahlad   # adresy http://localhost:<port>/ pre nastroje/nahlad.py
  python nastroje/zostav.py --adresy weby.netlify.json --spoj --ciel dist/netlify
                                       # iné adresy; weby na jednej doméne spojí do jedného priečinka
"""
import argparse
import html
import json
import re
import shutil
from pathlib import Path
from urllib.parse import urlsplit

KOREN = Path(__file__).resolve().parent.parent
ZNACKA = re.compile(r"\{\{([^{}]*)\}\}")
KOMENTAR = re.compile(r"/\*.*?\*/", re.S)
# selektory, ktoré v podstránke nesmú platiť (premenné a základ berie stránka zo spoločných štýlov)
KORENOVE = re.compile(r"^(:root|html|body)\b")
SLUG = re.compile(r"[a-z0-9]+(?:-[a-z0-9]+)*")
SABLONA_PRETEKU = "_pretek"
SABLONA_VLASTNEJ = "_vlastna"
SUBOR_VLASTNYCH = "vlastne-stranky.json"


def nacitaj(cesta: Path):
    return json.loads(Path(cesta).read_text(encoding="utf-8"))


def adresy_nahladu(weby: dict, stranky: dict) -> dict:
    """Kópia weby.json s lokálnymi adresami http://localhost:<port>/."""
    return {k: {**v, "adresa": f"http://localhost:{stranky[k]['nahlad']}/"} for k, v in weby.items()}


# ---------- CSS: uzavretie pod obal stránky (to isté, čo v prototype robilo scopeCss) ----------

def _blok(css: str, i: int) -> int:
    """Index za zátvorkou }, ktorá uzatvára blok otvorený na css[i] == '{'."""
    hlbka = 0
    for j in range(i, len(css)):
        if css[j] == "{":
            hlbka += 1
        elif css[j] == "}":
            hlbka -= 1
            if hlbka == 0:
                return j + 1
    raise ValueError("neuzavretý blok v CSS")


def predpona_css(css: str, rozsah: str) -> str:
    """Každému selektoru pridá predponu `#rozsah `. Selektory :root/html/body vynechá (pravidlo bez selektora zmizne).
    Do @media a @supports vojde, @keyframes a ostatné @pravidlá nechá tak."""
    css = KOMENTAR.sub("", css)
    von, i = [], 0
    while True:
        z = css.find("{", i)
        if z < 0:
            zvysok = css[i:].strip()
            if zvysok:
                von.append(zvysok)  # napr. @import; bez bloku
            break
        hlava, koniec = css[i:z].strip(), _blok(css, z)
        telo = css[z + 1:koniec - 1]
        if hlava.startswith("@media") or hlava.startswith("@supports"):
            vnutro = predpona_css(telo, rozsah)
            if vnutro:
                von.append(f"{hlava}{{\n{vnutro}\n}}")
        elif hlava.startswith("@"):
            von.append(f"{hlava}{{{telo}}}")
        else:
            selektory = [s.strip() for s in hlava.split(",")]
            nove = [f"#{rozsah} {s}" for s in selektory if s and not KORENOVE.match(s)]
            if nove:
                von.append(f"{','.join(nove)}{{{telo.strip()}}}")
        i = koniec
    return "\n".join(von)


# ---------- HTML ----------

def dopln(text: str, hodnoty: dict, weby: dict) -> str:
    """Nahradí {{meno}} hodnotou a {{odkaz web cesta}} adresou z weby.json. Neznáma značka = chyba."""
    def nahrad(m):
        casti = m.group(1).strip().split(" ", 2)
        if casti[0] == "odkaz":
            web = casti[1] if len(casti) > 1 else ""
            if web not in weby:
                raise KeyError(f"neznámy web v odkaze: {m.group(0)}")
            return html.escape(weby[web]["adresa"] + (casti[2] if len(casti) > 2 else ""))
        if len(casti) == 1 and casti[0] in hodnoty:
            return hodnoty[casti[0]]
        if casti[0] == "t" and m.group(1).strip() in hodnoty:
            return hodnoty[m.group(1).strip()]  # {{t pole}}: text stránky z polia.json (prepis z administrácie alebo predvolený)
        raise KeyError(f"neznáma značka: {m.group(0)}")
    return ZNACKA.sub(nahrad, text)


# ---------- texty stránok z administrácie (stranky/polia.json + data/texty.json) ----------

def prepisy_stranky(zdroj: Path, web: str, vystup: str) -> dict:
    """Prepisy stránky web/vystup z data/texty.json ({web: {vystup: {pole: hodnota}}}); súbor nemusí byť."""
    cesta = Path(zdroj) / "data" / "texty.json"
    if not cesta.is_file():
        return {}
    web_prepisy = nacitaj(cesta).get(web)
    prepis = web_prepisy.get(vystup) if isinstance(web_prepisy, dict) else None
    return prepis if isinstance(prepis, dict) else {}


def hodnota_pola(prepis: dict, pole: str, predvolene: str) -> str:
    """Prepis z administrácie, ak je neprázdny text; inak predvolená hodnota."""
    v = prepis.get(pole)
    return v if isinstance(v, str) and v != "" else predvolene


def odkazy_v_texte(text: str, klub: str, strana: str) -> str:
    """Text z editora (HTML vyčistené administráciou): súbor z knižnice médií `media/subory/…` ide na adresu webu klubu
    (médiá sú len tam) a kotva `#id` na adresu stránky (stránka v podpriečinku má <base>, ktorá by kotvu poslala na koreň webu)."""
    return text.replace('<a href="media/subory/', '<a href="' + html.escape(klub) + 'media/subory/').replace('<a href="#', '<a href="' + html.escape(strana) + '#')


def texty_sablony(zdroj: Path, sablona: str, prepis: dict, klub: str = "", strana: str = "") -> dict:
    """Hodnoty značiek {{t pole}} šablóny: typ html sa vkladá ako je (čistí ho administrácia pri ukladaní, odkazy na súbory
    a kotvy prepíše odkazy_v_texte), ostatné sa escapujú a pevná medzera ide ako &nbsp;."""
    polia = nacitaj(Path(zdroj) / "stranky" / "polia.json").get("sablony", {}).get(sablona, {}).get("polia", [])
    von = {}
    for p in polia:
        v = hodnota_pola(prepis, p["id"], p["predvolene"])
        von["t " + p["id"]] = (odkazy_v_texte(v, klub, strana) if klub else v) if p["typ"] == "html" else html.escape(v).replace(" ", "&nbsp;")
    return von


def absolutna(weby: dict, cesta: str) -> str:
    """'klub galeria/x.jpg' -> úplná adresa súboru na webe klub (pre og:image, ktorý musí byť absolútny)."""
    web, _, subor = cesta.partition(" ")
    if web not in weby:
        raise KeyError(f"neznámy web v adrese obrázka: {cesta}")
    return weby[web]["adresa"] + subor


def stranka(ram: str, web: str, s: dict, weby: dict, zdroj: Path, obrazok: str = "") -> str:
    hlbka = s["vystup"].count("/")
    weby_json = json.dumps(weby, ensure_ascii=False).replace("</", "<\\/")
    obsah = (zdroj / "stranky" / s["sablona"]).read_text(encoding="utf-8")
    adresa = weby[web]["adresa"]
    if s.get("chyba"):
        # stránku chyby server vráti na ľubovoľnej adrese, preto relatívne cesty berie od koreňa webu
        base = f'<base href="{html.escape(urlsplit(adresa).path or "/")}">\n'
    else:
        # stránka v podpriečinku (novinky/) berie spoločné súbory a dáta z koreňa webu
        base = f'<base href="{"../" * hlbka}">\n' if hlbka else ""
    obrazok = s.get("obrazok", obrazok)
    strana = adresa + re.sub(r"(^|/)index\.html$", r"\1", s["vystup"])
    prepis = prepisy_stranky(zdroj, web, s["vystup"])
    if prepis.get("obrazok"):
        obrazok = "klub " + prepis["obrazok"]  # knižnica médií a galéria sú na webe klubu
    hodnoty = {
        "web": web,
        "titul": html.escape(hodnota_pola(prepis, "titul", s["titul"])),
        "popis": html.escape(hodnota_pola(prepis, "popis", s["popis"])),
        "hlava": '<meta name="robots" content="noindex">\n' if s.get("chyba") else "",
        "adresa": html.escape(strana),
        "obrazok": html.escape(absolutna(weby, obrazok)) if obrazok else "",
        "base": base,
        "css": "".join(f'<link rel="stylesheet" href="stranky/{c}">\n' for c in s.get("css", [])),
        "obsah": dopln(obsah, {**texty_sablony(zdroj, s["sablona"], prepis, weby["klub"]["adresa"], strana), **(hodnoty_vlastnej(s["vlastna"], weby) if "vlastna" in s else {})}, weby),
        "weby": weby_json,
        "skripty": "".join(f'<script src="stranky/{j}"></script>\n' for j in s.get("js", [])),
    }
    return dopln(ram, hodnoty, weby)


def je_slug(slug) -> bool:
    """Slug preteku pridaného v administrácii: 2–40 znakov a-z, 0-9 a pomlčky medzi nimi (bez ../, /, \\)."""
    return isinstance(slug, str) and 2 <= len(slug) <= 40 and SLUG.fullmatch(slug) is not None


def nove_preteky(stranky: dict, preteky: list) -> list:
    """Preteky z data/preteky.json, ktorých slug nie je kľúčom webu v stranky.json (pridané v administrácii).
    Vráti [(slug, pretek)] v poradí dát; neplatný alebo opakovaný slug je chyba."""
    if "klub" not in stranky or SABLONA_PRETEKU not in stranky:
        return []
    von, videne = [], set()
    for p in preteky:
        slug = p.get("slug") if isinstance(p, dict) else None
        if isinstance(slug, str) and slug in stranky and not slug.startswith("_"):
            continue
        if not je_slug(slug) or slug in videne:
            raise ValueError(f"neplatný slug nového preteku: {slug!r}")
        videne.add(slug)
        von.append((slug, p))
    return von


def web_noveho_preteku(stranky: dict, slug: str, pretek: dict) -> dict:
    """Konfigurácia webu nového preteku zo šablóny _pretek: priečinok v priečinku klubu, titul a popis z dát."""
    sablona = stranky[SABLONA_PRETEKU]
    nazov = str(pretek.get("nazov") or slug)
    popis = str(pretek.get("popis") or nazov)
    return {
        "priecinok": stranky["klub"]["priecinok"] + "/" + slug,
        "subory": [],
        "obrazok": sablona.get("obrazok", ""),
        "stranky": [{**s, "titul": f"{nazov} · Čergovrun", "popis": popis} for s in sablona["stranky"]],
        "vnoreny": True,
    }


# ---------- vlastné stránky z blokov (administrácia: Stránky › Nová stránka, data/vlastne-stranky.json) ----------

POLIA_BLOKU = ("nadpis", "text", "obrazok", "alt", "odkaz_text", "odkaz", "subor", "subor_text")


def _text(d: dict, kluc: str) -> str:
    v = d.get(kluc)
    return v if isinstance(v, str) else ""


def vlastne_stranky(zdroj: Path, stranky: dict) -> dict:
    """Vlastné stránky z data/vlastne-stranky.json podľa webu: {web: [stránka]}; súbor nemusí byť.
    Web musí byť v stranky.json, slug platný, jedinečný na webe a nesmie byť prvou časťou výstupu webu (napr. novinky)."""
    cesta = Path(zdroj) / "data" / SUBOR_VLASTNYCH
    if SABLONA_VLASTNEJ not in stranky or not cesta.is_file():
        return {}
    data = nacitaj(cesta)
    von = {}
    for v in data if isinstance(data, list) else []:
        web = v.get("web") if isinstance(v, dict) else None
        slug = v.get("slug") if isinstance(v, dict) else None
        if not isinstance(web, str) or web.startswith("_") or web not in stranky:
            raise ValueError(f"vlastná stránka na neznámom webe: {web!r}")
        obsadene = {s["vystup"].split("/")[0].removesuffix(".html") for s in stranky[web]["stranky"]}
        obsadene |= {p.split("/")[0] for p in stranky[web].get("subory", [])}
        if "en" in stranky[web]:
            obsadene.add(stranky[web]["en"]["vystup"].split("/")[0])
        if not je_slug(slug) or slug in obsadene or any(x["slug"] == slug for x in von.get(web, [])):
            raise ValueError(f"neplatná alebo obsadená adresa vlastnej stránky: {web}/{slug!r}")
        von.setdefault(web, []).append(v)
    return von


def vlastna_stranka(stranky: dict, v: dict) -> dict:
    """Stránka (záznam ako v stranky.json) vlastnej stránky zo šablóny _vlastna."""
    nazov = _text(v, "nazov") or v["slug"]
    s = {**stranky[SABLONA_VLASTNEJ], "vystup": f"{v['slug']}/index.html", "titul": f"{nazov} · Čergovrun",
         "popis": _text(v, "uvod") or nazov, "vlastna": v}
    s.pop("_popis", None)
    for b in bloky_vlastnej(v):
        if b["obrazok"]:
            s["obrazok"] = "klub " + b["obrazok"]  # knižnica médií a galéria sú na webe klubu
            break
    return s


def bloky_vlastnej(v: dict) -> list:
    """Bloky s textovými poľami (iné hodnoty = prázdny text); prázdny blok vypadne."""
    von = []
    for b in v.get("bloky") if isinstance(v.get("bloky"), list) else []:
        b = {k: _text(b, k) for k in POLIA_BLOKU} if isinstance(b, dict) else {}
        if b and (b["nadpis"] or b["text"] or b["obrazok"] or b["odkaz"] or b["subor"]):
            von.append(b)
    return von


def hodnoty_vlastnej(v: dict, weby: dict) -> dict:
    """Hodnoty značiek šablóny vlastnej stránky. Text bloku je HTML vyčistené administráciou (vkladá sa ako je),
    ostatné sa escapujú; obrázky a súbory sú z knižnice na webe klubu, preto úplná adresa klubu."""
    e = html.escape
    klub = weby["klub"]["adresa"]
    strana = weby.get(v.get("web"), weby["klub"])["adresa"] + v["slug"] + "/"
    uvod = _text(v, "uvod")
    bloky = ""
    for b in bloky_vlastnej(v):
        casti = []
        if b["nadpis"]:
            casti.append(f"<h2>{e(b['nadpis'])}</h2>")
        if b["obrazok"]:
            casti.append(f'<figure class="vl-obr"><img src="{e(klub + b["obrazok"])}" alt="{e(b["alt"])}" loading="lazy" decoding="async"></figure>')
        if b["text"]:
            casti.append(f'<div class="vl-text">{odkazy_v_texte(b["text"], klub, strana)}</div>')
        akcie = []
        if b["odkaz"]:
            akcie.append(f'<a class="ghost" href="{e(b["odkaz"])}">{e(b["odkaz_text"] or b["odkaz"])}</a>')
        if b["subor"]:
            akcie.append(f'<a class="ghost" href="{e(klub + b["subor"])}" download>{e(b["subor_text"] or b["subor"].rsplit("/", 1)[-1])}</a>')
        if akcie:
            casti.append('<p class="vl-akcie">' + " ".join(akcie) + "</p>")
        bloky += '   <article class="vl-blok">\n    ' + "\n    ".join(casti) + "\n   </article>\n"
    return {
        "nazov": e(_text(v, "nazov") or v["slug"]),
        "uvod": f'  <p class="vl-uvod">{e(uvod)}</p>\n' if uvod else "",
        "bloky": f'  <div class="vl-bloky">\n{bloky}  </div>\n' if bloky else "",
    }


def zostav(ciel: Path = KOREN / "dist", nahlad: bool = False, zdroj: Path = KOREN, weby: dict | None = None) -> dict:
    """Zostaví všetky weby. Vráti {kľúč webu: priečinok} (bez nových pretekov, tie sú v priečinku klubu)."""
    zdroj, ciel = Path(zdroj), Path(ciel)
    stranky = nacitaj(zdroj / "stranky" / "stranky.json")
    weby = weby if weby is not None else nacitaj(zdroj / "weby.json")
    if nahlad:
        weby = adresy_nahladu(weby, stranky)
    # preteky pridané v administrácii: web v podpriečinku klubu, adresa = adresa klubu + <slug>/
    nove = nove_preteky(stranky, nacitaj(zdroj / "data" / "preteky.json"))
    if nove:
        weby = dict(weby)
        for slug, _ in nove:
            weby[slug] = {"adresa": weby["klub"]["adresa"] + slug + "/"}
    vsetky = [(w, c) for w, c in stranky.items() if not w.startswith("_")]
    vsetky += [(slug, web_noveho_preteku(stranky, slug, p)) for slug, p in nove]
    vlastne = vlastne_stranky(zdroj, stranky)
    ram = (zdroj / "spolocne" / "ram.html").read_text(encoding="utf-8")
    hotove = {}
    for web, conf in vsetky:
        if web not in weby:
            raise KeyError(f"web {web} nie je vo weby.json")
        von = ciel / conf["priecinok"]
        if conf.get("vnoreny") and von.exists():
            raise FileExistsError(f"pretek {web}: priečinok {conf['priecinok']} už obsadil web klubu")
        if von.exists():
            shutil.rmtree(von)
        shutil.copytree(zdroj / "spolocne", von / "spolocne", ignore=shutil.ignore_patterns("ram.html"))
        shutil.copytree(zdroj / "data", von / "data", ignore=shutil.ignore_patterns("README.md", "texty.json", SUBOR_VLASTNYCH))
        for p in conf.get("subory", []):
            shutil.copytree(zdroj / p, von / p)
        vlastne_webu = [] if conf.get("vnoreny") else [vlastna_stranka(stranky, v) for v in vlastne.get(web, [])]
        for s in conf["stranky"] + vlastne_webu:
            for c in s.get("css", []):
                css = (zdroj / "stranky" / c).read_text(encoding="utf-8")
                if s.get("rozsah"):
                    css = predpona_css(css, s["rozsah"]) + "\n"
                zapis(von / "stranky" / c, css)
            for j in s.get("js", []):
                zapis(von / "stranky" / j, (zdroj / "stranky" / j).read_text(encoding="utf-8"))
            zapis(von / s["vystup"], stranka(ram, web, s, weby, zdroj, conf.get("obrazok", "")))
            if s.get("chyba"):
                # Apache (Websupport) vráti pri neexistujúcej adrese túto stránku; Netlify berie 404.html sám
                zapis(von / ".htaccess", f"ErrorDocument 404 /{s['vystup']}\n")
        if not conf.get("vnoreny"):
            hotove[web] = von
    return hotove


def zapis(cesta: Path, text: str):
    cesta.parent.mkdir(parents=True, exist_ok=True)
    cesta.write_text(text, encoding="utf-8", newline="\n")


def spoj(hotove: dict, weby: dict, ciel: Path) -> dict:
    """Weby na rovnakej doméne poskladá do jedného priečinka ciel/<doména>/ podľa ciest v adresách
    (napr. klub na /, pretek na /beh-hrebenom-cergova/). Vráti {doména: priečinok}."""
    domeny = {}
    for web, priecinok in hotove.items():
        adresa = urlsplit(weby[web]["adresa"])
        domeny.setdefault(adresa.netloc, []).append((adresa.path.strip("/"), priecinok))
    von = {}
    for domena, casti in domeny.items():
        spolu = Path(ciel) / domena.replace(":", "_")
        if spolu.exists():
            shutil.rmtree(spolu)
        # najprv koreň, potom hlbšie cesty; zhodný súbor z dvoch webov je chyba
        for cesta, priecinok in sorted(casti, key=lambda c: c[0].count("/") + bool(c[0])):
            if (spolu / cesta).exists() and cesta and any((spolu / cesta).iterdir()):
                raise FileExistsError(f"{domena}/{cesta} už obsadil iný web")
            shutil.copytree(priecinok, spolu / cesta, dirs_exist_ok=True)
        von[domena] = spolu
    return von


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--ciel", default=str(KOREN / "dist"))
    ap.add_argument("--nahlad", action="store_true", help="adresy webov na localhost (pre nahlad.py)")
    ap.add_argument("--adresy", help="iný súbor s adresami namiesto weby.json (napr. weby.netlify.json)")
    ap.add_argument("--spoj", action="store_true", help="weby na jednej doméne spojí do ciel/<doména>/")
    ap.add_argument("--zdroj", default=str(KOREN), help="iný koreň so stranky/, spolocne/, data/, weby.json (testy)")
    a = ap.parse_args()
    zdroj = Path(a.zdroj)
    weby = nacitaj(KOREN / a.adresy) if a.adresy else None
    ciel = Path(a.ciel)
    hotove = zostav(ciel / "_weby" if a.spoj else ciel, a.nahlad, zdroj=zdroj, weby=weby)
    if a.spoj:
        weby = weby or nacitaj(zdroj / "weby.json")
        for domena, von in spoj(hotove, weby, ciel).items():
            print(f"{domena:30} {von}")
        shutil.rmtree(ciel / "_weby")
        return
    for web, von in hotove.items():
        print(f"{web:8} {von}")


if __name__ == "__main__":
    main()
