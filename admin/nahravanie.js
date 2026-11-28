/* Nahratie fotiek a súborov presunutím (drag & drop) popri výbere súboru. Bez knižníc a bez inline skriptov
   (CSP script-src 'self'). Pole <input type="file" data-pretiahnut> dostane okolo seba rámik: súbory pustené do rámika
   sa vložia do poľa (input.files), takže formulár sa odošle rovnako ako po výbere tlačidlom. Bez JS ostáva výber súboru. */
(function () {
  "use strict";
  document.querySelectorAll("input[type=file][data-pretiahnut]").forEach(function (pole) {
    if (typeof DataTransfer === "undefined") { return; }
    var viac = pole.multiple;
    var ramik = document.createElement("div");
    ramik.className = "pretiahni";
    var vyzva = document.createElement("strong");
    vyzva.textContent = viac ? "Pretiahnite sem fotky alebo ich vyberte tlačidlom" : "Pretiahnite sem súbor alebo ho vyberte tlačidlom";
    var zoznam = document.createElement("span");
    zoznam.className = "male";
    zoznam.setAttribute("aria-live", "polite");
    pole.parentNode.insertBefore(ramik, pole);
    ramik.appendChild(vyzva);
    ramik.appendChild(pole);
    ramik.appendChild(zoznam);

    var prijima = function (subor) {
      var akcept = (pole.getAttribute("accept") || "").split(",").map(function (s) { return s.trim().toLowerCase(); }).filter(Boolean);
      if (!akcept.length) { return true; }
      var meno = subor.name.toLowerCase();
      var typ = (subor.type || "").toLowerCase();
      return akcept.some(function (a) { return a.charAt(0) === "." ? meno.slice(-a.length) === a : a === typ; });
    };
    var ukaz = function (text) {
      if (!text && pole.hasAttribute("data-zmensit")) { zoznam.textContent = ""; return; } // stav ukazuje zmensenie
      var mena = Array.prototype.map.call(pole.files, function (s) { return s.name; });
      zoznam.textContent = text || (mena.length ? "Vybrané: " + mena.join(", ") : "");
    };
    pole.addEventListener("change", function () { ukaz(); });

    var hlbka = 0;
    ramik.addEventListener("dragenter", function (e) { e.preventDefault(); hlbka++; ramik.classList.add("nad"); });
    ramik.addEventListener("dragover", function (e) { e.preventDefault(); e.dataTransfer.dropEffect = "copy"; });
    ramik.addEventListener("dragleave", function () { if (--hlbka <= 0) { hlbka = 0; ramik.classList.remove("nad"); } });
    ramik.addEventListener("drop", function (e) {
      e.preventDefault();
      hlbka = 0;
      ramik.classList.remove("nad");
      var dt = new DataTransfer();
      var zahodene = 0;
      Array.prototype.forEach.call(e.dataTransfer.files, function (s) {
        if (!prijima(s) || (!viac && dt.items.length)) { zahodene++; return; }
        dt.items.add(s);
      });
      if (!dt.items.length) {
        ukaz(viac ? "Tieto súbory sa nedajú nahrať ako fotky (len JPEG, PNG, WebP)." : "Tento súbor sa nedá nahrať (len PDF alebo GPX).");
        return;
      }
      pole.files = dt.files;
      ukaz();
      pole.dispatchEvent(new Event("cergovrun-vybrane")); // pustenie myšou nevyvolá "change"
      if (zahodene) { zoznam.textContent += " (vynechané: " + zahodene + ")"; }
    });
  });
  // Súbor pustený mimo rámika neotvorí prehliadač namiesto administrácie (stratil by sa rozpísaný formulár).
  if (document.querySelector("input[type=file][data-pretiahnut]")) {
    ["dragover", "drop"].forEach(function (t) {
      window.addEventListener(t, function (e) { if (!e.target.closest || !e.target.closest(".pretiahni")) { e.preventDefault(); } });
    });
  }
})();

/* Zmenšenie fotiek v prehliadači pred odoslaním (krok 2 úprav po teste). Funguje aj na hostingu, kde sa nedá zmeniť
   php.ini (limit nahrania býva len 2 MB): fotka z fotoaparátu (5–10 MB) sa zmenší na dlhšiu stranu ~2500 px a JPEG kvalitu 0,85.
   Pole <input type="file" data-zmensit data-max-subor=bajty data-max-naraz=bajty data-strana=px>. Bez knižníc a bez inline
   skriptov (CSP script-src 'self'). Pôvodný dátum odfotenia (EXIF DateTimeOriginal) sa prečíta z originálu a pošle v skrytých
   poliach datumy[] (zmenšená fotka EXIF nemá). Bez JS alebo v starom prehliadači sa odošle originál a server ho skontroluje.
   Funkcie sú aj na window.CergovrunZmensenie (pre testy). */
(function () {
  "use strict";

  /* ---------- EXIF: dátum odfotenia z JPEG (malý parser APP1, bez knižníc) ---------- */
  function precitajDatum(buf) {
    var v = new DataView(buf);
    if (v.byteLength < 4 || v.getUint16(0) !== 0xFFD8) { return ""; }
    var p = 2;
    while (p + 4 <= v.byteLength) {
      if (v.getUint8(p) !== 0xFF) { return ""; }
      var znacka = v.getUint8(p + 1);
      if (znacka === 0xFF) { p++; continue; }            // výplň
      if (znacka === 0xDA || znacka === 0xD9) { return ""; } // dáta obrazu / koniec: EXIF už nebude
      var dlzka = v.getUint16(p + 2);
      if (dlzka < 2) { return ""; }
      if (znacka === 0xE1 && p + 10 <= v.byteLength && v.getUint32(p + 4) === 0x45786966 && v.getUint16(p + 8) === 0) { // "Exif\0\0"
        return datumZTiff(v, p + 10, Math.min(v.byteLength, p + 2 + dlzka));
      }
      p += 2 + dlzka;
    }
    return "";
  }

  function datumZTiff(v, t, koniec) {
    if (t + 8 > koniec) { return ""; }
    var le;
    var poradie = v.getUint16(t);
    if (poradie === 0x4949) { le = true; } else if (poradie === 0x4D4D) { le = false; } else { return ""; }
    if (v.getUint16(t + 2, le) !== 42) { return ""; }
    var u16 = function (o) { return o + 2 <= koniec ? v.getUint16(o, le) : 0; };
    var u32 = function (o) { return o + 4 <= koniec ? v.getUint32(o, le) : 0; };
    // hľadá značku v IFD na offsete (od začiatku TIFF); vráti {typ, pocet, hodnota-offset položky} alebo null
    var najdi = function (ifd, tag) {
      var o = t + ifd;
      var n = u16(o);
      for (var i = 0; i < n && i < 500; i++) {
        var e = o + 2 + i * 12;
        if (e + 12 > koniec) { return null; }
        if (u16(e) === tag) { return { typ: u16(e + 2), pocet: u32(e + 4), polozka: e + 8 }; }
      }
      return null;
    };
    var text = function (z) {
      if (!z || z.typ !== 2 || z.pocet < 19 || z.pocet > 64) { return ""; }
      var o = z.pocet > 4 ? t + u32(z.polozka) : z.polozka;
      if (o < t || o + z.pocet > koniec) { return ""; }
      var s = "";
      for (var i = 0; i < z.pocet; i++) {
        var c = v.getUint8(o + i);
        if (c === 0) { break; }
        s += String.fromCharCode(c);
      }
      return s;
    };
    var ifd0 = u32(t + 4);
    var exifIfd = najdi(ifd0, 0x8769);
    var zdroje = [];
    if (exifIfd) {
      var ifdE = u32(exifIfd.polozka);
      zdroje.push(najdi(ifdE, 0x9003), najdi(ifdE, 0x9004)); // DateTimeOriginal, DateTimeDigitized
    }
    zdroje.push(najdi(ifd0, 0x0132)); // DateTime (zmena súboru): len ak nič lepšie
    for (var k = 0; k < zdroje.length; k++) {
      var d = normalizujDatum(text(zdroje[k]));
      if (d) { return d; }
    }
    return "";
  }

  /** "2026:08:15 14:03:22" → "2026-08-15 14:03:22"; zlý formát alebo samé nuly → "". Podrobnú kontrolu robí server. */
  function normalizujDatum(s) {
    var m = /^(\d{4})[:\-](\d{2})[:\-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/.exec((s || "").trim());
    if (!m || +m[1] < 1990 || +m[2] < 1 || +m[2] > 12 || +m[3] < 1 || +m[3] > 31 || +m[4] > 23 || +m[5] > 59 || +m[6] > 59) { return ""; }
    return m[1] + "-" + m[2] + "-" + m[3] + " " + m[4] + ":" + m[5] + ":" + m[6];
  }

  /* ---------- zmenšenie ---------- */
  function mb(b) {
    if (b < 1048576) { return Math.max(1, Math.round(b / 1024)) + " KB"; }
    return (Math.round(b / 104857.6) / 10).toString().replace(".", ",") + " MB";
  }

  function platno(w, h) {
    var c = document.createElement("canvas");
    c.width = w;
    c.height = h;
    return c;
  }

  function naBlob(c, typ, kvalita) {
    return new Promise(function (ok) { c.toBlob(ok, typ, kvalita); });
  }

  function maPriehladnost(c) {
    var d = c.getContext("2d").getImageData(0, 0, c.width, c.height).data;
    for (var i = 3; i < d.length; i += 4) { if (d[i] < 250) { return true; } }
    return false;
  }

  function priponaPodla(meno, pripona) {
    return meno.replace(/\.[A-Za-z0-9]{1,5}$/, "") + "." + pripona;
  }

  /**
   * Zmenší fotku, ak je dlhšia strana nad `strana` alebo súbor nad `maxSubor` bajtov (0 = bez limitu).
   * Vráti Promise<{subor: File, zmenene: bool, datum: string, chyba: string}>. Malé fotky vráti nezmenené.
   * `chyba` je neprázdna, ak ani po zmenšení súbor nevojde do limitu.
   */
  function spracuj(subor, strana, maxSubor) {
    var vysledok = { subor: subor, zmenene: false, datum: "", chyba: "" };
    var jeJpeg = subor.type === "image/jpeg" || /\.jpe?g$/i.test(subor.name);
    var nacitaj = jeJpeg
      ? subor.slice(0, 262144).arrayBuffer().then(function (b) { try { vysledok.datum = precitajDatum(b); } catch (e) { vysledok.datum = ""; } })
      : Promise.resolve();
    return nacitaj.then(function () {
      if (typeof createImageBitmap !== "function") { return vysledok; }
      return createImageBitmap(subor, { imageOrientation: "from-image" }).then(function (bmp) {
        var dlhsia = Math.max(bmp.width, bmp.height);
        if (!(dlhsia > strana || (maxSubor > 0 && subor.size > maxSubor))) { bmp.close(); return vysledok; }
        return zmensi(bmp, subor, Math.min(1, strana / dlhsia), null, 0, maxSubor, vysledok);
      }, function () { return vysledok; }); // nečitateľná fotka: pošle sa originál, server rozhodne
    });
  }

  /* Jeden krok: nakreslí fotku v mierke `mierka` a zakóduje; ak je výsledok stále nad limitom, skúsi menšiu mierku. */
  function zmensi(bmp, subor, mierka, typ, pokus, maxSubor, vysledok) {
    var w = Math.max(1, Math.round(bmp.width * mierka));
    var h = Math.max(1, Math.round(bmp.height * mierka));
    var c = platno(w, h);
    var g = c.getContext("2d");
    g.imageSmoothingQuality = "high";
    if (typ === null) {
      // prvý krok: JPEG ostáva JPEG; PNG/WebP s priehľadnosťou ostane PNG, bez nej ide ako JPEG (menší súbor)
      g.drawImage(bmp, 0, 0, w, h);
      typ = subor.type === "image/jpeg" || !maPriehladnost(c) ? "image/jpeg" : "image/png";
    }
    if (typ === "image/jpeg") {
      // JPEG nemá priehľadnosť: podklad biely (inak by sa priehľadné miesta zmenili na čierne)
      g.globalCompositeOperation = "source-over";
      g.fillStyle = "#fff";
      g.fillRect(0, 0, w, h);
    } else {
      g.clearRect(0, 0, w, h);
    }
    g.drawImage(bmp, 0, 0, w, h);
    return naBlob(c, typ, 0.85).then(function (blob) {
      if (!blob || (blob.type !== "image/jpeg" && blob.type !== "image/png")) { bmp.close(); return vysledok; }
      if (maxSubor > 0 && blob.size > maxSubor && pokus < 5 && Math.max(w, h) * 0.8 >= 400) {
        return zmensi(bmp, subor, mierka * 0.8, typ, pokus + 1, maxSubor, vysledok);
      }
      bmp.close();
      if (blob.size >= subor.size && (maxSubor <= 0 || subor.size <= maxSubor)) { return vysledok; } // zmenšenie nepomohlo
      vysledok.subor = new File([blob], priponaPodla(subor.name, blob.type === "image/png" ? "png" : "jpg"), { type: blob.type, lastModified: subor.lastModified });
      vysledok.zmenene = true;
      if (maxSubor > 0 && blob.size > maxSubor) {
        vysledok.chyba = "Fotka „" + subor.name + "“ má aj po zmenšení " + mb(blob.size) + ", ale server prijme najviac " + mb(maxSubor) + " na fotku.";
      }
      return vysledok;
    });
  }

  /* ---------- napojenie na formulár ---------- */
  function pripoj(pole) {
    var strana = parseInt(pole.getAttribute("data-strana"), 10) || 2500;
    var maxSubor = parseInt(pole.getAttribute("data-max-subor"), 10) || 0;
    var maxNaraz = parseInt(pole.getAttribute("data-max-naraz"), 10) || 0;
    var form = pole.form;
    if (!form || typeof DataTransfer === "undefined" || typeof File === "undefined") { return; }
    var stav = document.createElement("p");
    stav.className = "male";
    stav.setAttribute("aria-live", "polite");
    pole.parentNode.appendChild(stav);
    var obsadene = false;
    var chybaTextu = "";
    var cakaOdoslanie = false;
    var vyber = 0;

    var vycistiDatumy = function () {
      Array.prototype.forEach.call(form.querySelectorAll("input[data-datum-fotenia]"), function (i) { i.parentNode.removeChild(i); });
    };

    var spracujVyber = function () {
      var subory = Array.prototype.slice.call(pole.files || []);
      var moj = ++vyber;
      vycistiDatumy();
      chybaTextu = "";
      if (!subory.length) { stav.textContent = ""; return; }
      obsadene = true;
      stav.textContent = "Upravujem fotky (" + subory.length + ")…";
      var dokoncene = [];
      var rad = subory.reduce(function (sl, s) {
        return sl.then(function () {
          return spracuj(s, strana, maxSubor).then(function (r) { dokoncene.push(r); }, function () { dokoncene.push({ subor: s, zmenene: false, datum: "", chyba: "" }); });
        });
      }, Promise.resolve());
      rad.then(function () {
        if (moj !== vyber) { return; } // medzitým sa vybralo niečo iné
        var dt = new DataTransfer();
        var zmenene = 0;
        var chyby = [];
        var spolu = 0;
        dokoncene.forEach(function (r) {
          dt.items.add(r.subor);
          spolu += r.subor.size;
          if (r.zmenene) { zmenene++; }
          if (r.chyba) { chyby.push(r.chyba); }
          var i = document.createElement("input");
          i.type = "hidden";
          i.name = "datumy[]";
          i.value = r.datum;
          i.setAttribute("data-datum-fotenia", "1");
          form.appendChild(i);
        });
        pole.files = dt.files;
        if (maxNaraz > 0 && spolu + 4096 * dokoncene.length > maxNaraz) {
          chyby.push("Fotky majú spolu " + mb(spolu) + ", ale server prijme naraz najviac " + mb(maxNaraz) + ". Nahrajte menej fotiek naraz.");
        }
        chybaTextu = chyby.join(" ");
        stav.textContent = chybaTextu || ("Vybrané: " + dokoncene.map(function (r) { return r.subor.name + " (" + mb(r.subor.size) + ")"; }).join(", ")
          + (zmenene ? ". Zmenšených: " + zmenene + "." : ""));
        obsadene = false;
        if (cakaOdoslanie && !chybaTextu) { cakaOdoslanie = false; form.requestSubmit ? form.requestSubmit() : form.submit(); }
        cakaOdoslanie = false;
      });
    };

    // po výbere tlačidlom; pri pustení myšou nahravanie.js vloží súbory a zavolá udalosť "cergovrun-vybrane"
    pole.addEventListener("change", spracujVyber);
    pole.addEventListener("cergovrun-vybrane", spracujVyber);
    form.addEventListener("submit", function (e) {
      if (obsadene) { e.preventDefault(); cakaOdoslanie = true; stav.textContent = "Dokončujem úpravu fotiek, potom sa odošlú…"; return; }
      if (chybaTextu) { e.preventDefault(); stav.textContent = chybaTextu; }
    });
    if (pole.files && pole.files.length) { spracujVyber(); }
  }

  window.CergovrunZmensenie = { precitajDatum: precitajDatum, spracuj: spracuj, normalizujDatum: normalizujDatum };
  Array.prototype.forEach.call(document.querySelectorAll("input[type=file][data-zmensit]"), pripoj);
})();
