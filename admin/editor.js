/* Panel nástrojov nad textom článku (krok 5): obalí označený text HTML značkou.
   Bez knižníc a bez inline skriptov (CSP script-src 'self'). Bez JS ostane obyčajné textové pole s HTML;
   server text vždy vyčistí (povolené značky p, h2, h3, b, i, a, ul, ol, li, br). */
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
    panel.hidden = false;
  });
})();
