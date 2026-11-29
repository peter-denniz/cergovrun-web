/* Panel nástrojov nad textom článku (krok 5): obalí označený text HTML značkou.
   Bez knižníc a bez inline skriptov (CSP script-src 'self'). Bez JS ostane obyčajné textové pole s HTML;
   server text vždy vyčistí (povolené značky p, h2, h3, b, i, a, ul, ol, li, br). Tlačidlo „Odkaz na súbor“ (súbory knižnice
   v data-subory panela) obalí označený text odkazom <a href="media/subory/…">, bez označenia vloží názov súboru. */
(function () {
  "use strict";
  var NASTROJE = [
    ["Odsek", "<p>", "</p>"],
    ["Nadpis", "<h2>", "</h2>"],
    ["B", "<b>", "</b>"],
    ["I", "<i>", "</i>"],
    ["Odkaz", null, "</a>"],
    ["Zoznam", "<ul>\n<li>", "</li>\n</ul>"],
    ["Číslovaný", "<ol>\n<li>", "</li>\n</ol>"],
    ["Položka", "<li>", "</li>"]
  ];
  document.querySelectorAll(".nastroje[data-pre]").forEach(function (panel) {
    var pole = document.getElementById(panel.getAttribute("data-pre"));
    if (!pole) { return; }
    // blok vlastnej stránky má nadpis v samostatnom poli (data-bez-nadpisu), server h2 v jeho texte aj tak nepustí
    var bezNadpisu = panel.hasAttribute("data-bez-nadpisu");
    NASTROJE.forEach(function (n) {
      if (bezNadpisu && n[1] === "<h2>") { return; }
      var b = document.createElement("button");
      b.type = "button";
      b.textContent = n[0];
      b.addEventListener("click", function () {
        var zac = n[1];
        if (zac === null) {
          var url = window.prompt("Adresa odkazu (https://…):", "https://");
          if (!url || !/^(https?:\/\/|mailto:)/i.test(url)) { return; }
          zac = '<a href="' + url.replace(/&/g, "&amp;").replace(/"/g, "&quot;") + '">';
        }
        var a = pole.selectionStart, z = pole.selectionEnd, t = pole.value;
        pole.value = t.slice(0, a) + zac + t.slice(a, z) + n[2] + t.slice(z);
        pole.focus();
        pole.selectionStart = a + zac.length;
        pole.selectionEnd = z + zac.length;
      });
      panel.appendChild(b);
    });
    if (panel.hasAttribute("data-subory")) { pridajVyberSuboru(panel, pole); }
    panel.hidden = false;
  });

  function el(znacka, text, atr) {
    var x = document.createElement(znacka);
    if (text) { x.textContent = text; }
    Object.keys(atr || {}).forEach(function (k) { x.setAttribute(k, atr[k]); });
    return x;
  }
  function esc(s) { return s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;"); }

  function pridajVyberSuboru(panel, pole) {
    var subory = [];
    try { subory = JSON.parse(panel.getAttribute("data-subory") || "[]"); } catch (e) { subory = []; }
    subory = subory.filter(function (s) { return Array.isArray(s) && /^media\/subory\/[A-Za-z0-9][A-Za-z0-9._-]*$/.test(s[0]); });
    var tlacidlo = el("button", "Odkaz na súbor", { type: "button", "aria-expanded": "false" });
    var okno = null;
    function zavri() {
      if (okno) { okno.remove(); okno = null; }
      tlacidlo.setAttribute("aria-expanded", "false");
      tlacidlo.focus();
    }
    tlacidlo.addEventListener("click", function () {
      if (okno) { zavri(); return; }
      var a = pole.selectionStart, z = pole.selectionEnd;
      okno = el("div", "", { "class": "vyber-suboru", role: "group", "aria-label": "Odkaz na súbor z knižnice" });
      var zrusit = el("button", "Zrušiť", { type: "button" });
      zrusit.addEventListener("click", zavri);
      if (subory.length === 0) {
        okno.appendChild(el("p", "V knižnici nie je žiadny súbor. Nahrajte ho v časti Médiá › Súbory.", { "class": "male" }));
      } else {
        var oznacenie = el("label", "Súbor z knižnice");
        var vyber = el("select", "", { "aria-label": "Súbor z knižnice" });
        subory.forEach(function (s) { vyber.appendChild(el("option", s[1], { value: s[0] })); });
        oznacenie.appendChild(vyber);
        var vlozit = el("button", "Vložiť odkaz", { type: "button" });
        vlozit.addEventListener("click", function () {
          var cesta = vyber.value, nazov = vyber.options[vyber.selectedIndex].text;
          var t = pole.value;
          a = Math.min(a, t.length); z = Math.min(z, t.length);
          var zac = '<a href="' + cesta + '">';
          var obsah = a < z ? t.slice(a, z) : esc(nazov);
          pole.value = t.slice(0, a) + zac + obsah + "</a>" + t.slice(z);
          pole.selectionStart = a + zac.length;
          pole.selectionEnd = a + zac.length + obsah.length;
          pole.dispatchEvent(new Event("input", { bubbles: true }));
          okno.remove(); okno = null;
          tlacidlo.setAttribute("aria-expanded", "false");
          pole.focus();
        });
        okno.appendChild(oznacenie);
        okno.appendChild(vlozit);
        window.setTimeout(function () { vyber.focus(); }, 0);
      }
      okno.appendChild(zrusit);
      okno.addEventListener("keydown", function (e) { if (e.key === "Escape") { zavri(); } });
      panel.parentNode.insertBefore(okno, panel.nextSibling);
      tlacidlo.setAttribute("aria-expanded", "true");
    });
    panel.appendChild(tlacidlo);
  }
})();
