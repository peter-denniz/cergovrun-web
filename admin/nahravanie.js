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
