/* Pridávanie riadkov do zoznamov v editore preteku (krok 7). Bez knižníc a bez inline skriptov (CSP script-src 'self').
   Server vždy pridá dva prázdne riadky navyše, takže bez JS sa dá pracovať tiež; tlačidlo „Pridať riadok“ sa zobrazí
   len s JS. Nový riadok je kópia posledného s vymazanými hodnotami a ďalším indexom v názvoch polí (zoznam[3][pole]). */
(function () {
  "use strict";
  document.querySelectorAll("button[data-pridat]").forEach(function (tlacidlo) {
    var zoznam = document.querySelector('.zoznam-riadkov[data-zoznam="' + tlacidlo.getAttribute("data-pridat") + '"]');
    if (!zoznam) { return; }
    tlacidlo.hidden = false;
    tlacidlo.addEventListener("click", function () {
      var riadky = zoznam.querySelectorAll(".riadok");
      var posledny = riadky[riadky.length - 1];
      if (!posledny) { return; }
      var kopia = posledny.cloneNode(true);
      var index = riadky.length;
      kopia.querySelectorAll("input").forEach(function (pole) {
        pole.value = "";
        pole.name = pole.name.replace(/\[\d+\]/, "[" + index + "]");
      });
      kopia.querySelectorAll(".chyba-pola").forEach(function (e) { e.remove(); });
      kopia.querySelectorAll(".ma-chybu").forEach(function (e) { e.classList.remove("ma-chybu"); });
      zoznam.appendChild(kopia);
      var prve = kopia.querySelector("input");
      if (prve) { prve.focus(); }
    });
  });
})();
