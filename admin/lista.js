/* Pravá lišta editorov (úprava 9). Bez knižníc a bez inline skriptov (CSP script-src 'self').
   - „Neuložené zmeny“: zmena poľa formulára z data-sleduj (aj poľa mimo <form> s atribútom form=) zobrazí upozornenie
     a pri odchode zo stránky sa prehliadač opýta. Odoslanie formulára (Uložiť, Náhľad …) varovanie vypne.
   - Pod 900 px je lišta pruh dole: „Ďalšie akcie“ zbalené, obsah dostane spodný okraj podľa výšky pruhu. */
(function () {
  "use strict";
  var lista = document.querySelector("aside.lista");
  if (!lista) { return; }
  var obal = lista.closest(".s-listou");
  var ids = (lista.getAttribute("data-sleduj") || "").split(/\s+/).filter(Boolean);
  var hlaska = lista.querySelector(".lista-neulozene");
  // zmenené formuláre podľa id; "*" = stránka sa zobrazila už s neuloženými údajmi (chyba, náhľad, pridaný blok)
  var zmenene = {};
  if (lista.getAttribute("data-neulozene") === "1") { zmenene["*"] = true; }
  var odoslany = null;

  // id formulára cez getAttribute: form.id by vrátilo pole name="id" (editory ho majú)
  function idFormulara(f) { return f && f.getAttribute ? (f.getAttribute("id") || "") : ""; }
  function sledovany(pole) {
    var id = idFormulara(pole && pole.form);
    return id !== "" && ids.indexOf(id) !== -1;
  }
  function oznac(id) {
    zmenene[id] = true;
    if (hlaska) { hlaska.hidden = false; }
  }
  function zmena(e) {
    var t = e.target;
    if (t && t.type !== "submit" && t.type !== "button" && sledovany(t)) { oznac(idFormulara(t.form)); }
  }
  document.addEventListener("input", zmena, true);
  document.addEventListener("change", zmena, true);
  // editor.js mení textarea skriptom (tlačidlá B, I, odkaz …) – udalosť input nevznikne, preto aj klik na nástroje
  document.addEventListener("click", function (e) {
    var n = e.target && e.target.closest ? e.target.closest(".nastroje button") : null;
    if (n && sledovany(n)) { oznac(idFormulara(n.form)); }
  }, true);
  // Odoslanie formulára jeho zmeny uloží; varovanie ostane, ak sú neuložené zmeny v inom formulári (Vzhľad: menu/sekcie/pätička).
  document.addEventListener("submit", function (e) { odoslany = idFormulara(e.target); }, true);
  window.addEventListener("beforeunload", function (e) {
    var ine = Object.keys(zmenene).some(function (id) { return odoslany === null || (id !== odoslany && id !== "*"); });
    if (ine) {
      e.preventDefault();
      e.returnValue = "";
    }
  });
  window.addEventListener("pageshow", function () { odoslany = null; });

  var mq = window.matchMedia("(max-width: 899.98px)");
  var viac = lista.querySelector(".lista-viac");
  function rozlozenie() {
    if (viac) { viac.open = !mq.matches; }
    vyska();
  }
  function vyska() {
    if (obal) { obal.style.setProperty("--lista-vyska", mq.matches ? (lista.offsetHeight + 16) + "px" : "0px"); }
  }
  if (mq.addEventListener) { mq.addEventListener("change", rozlozenie); } else if (mq.addListener) { mq.addListener(rozlozenie); }
  if (viac) { viac.addEventListener("toggle", vyska); }
  if (window.ResizeObserver) { new ResizeObserver(vyska).observe(lista); }
  rozlozenie();
})();
