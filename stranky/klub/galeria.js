/* Galéria klubu: všetky fotky z data/galeria.json (načíta obsah.js) v poradí z administrácie.
   Klik na fotku ju zväčší (<dialog>, šípky prepínajú, Esc alebo klik mimo fotky zavrie); bez JS odkaz otvorí obrázok. */
(function(){
const mriezka=document.getElementById("gFotky");
obsah("galeria").then(G=>{
 document.getElementById("gNazov").textContent=G.nazov||"";
 const fotky=G.fotky||[];
 mriezka.innerHTML=fotky.length?fotky.map((f,i)=>`<figure><a href="${esc(f.subor)}" data-i="${i}" aria-label="Zväčšiť fotku: ${esc(f.titulok||f.popis)}"><img src="${esc(f.subor)}" alt="${esc(f.popis)}"${f.vyrez?` style="object-position:${esc(f.vyrez)}"`:""} loading="lazy"></a>${f.titulok?`<figcaption>${esc(f.titulok)}</figcaption>`:""}</figure>`).join(""):"<p>Zatiaľ tu nie sú žiadne fotky.</p>";
 if(fotky.length)zvacsenie(fotky);
});

function zvacsenie(fotky){
 const d=document.createElement("dialog");d.className="lb";d.setAttribute("aria-label","Fotka z galérie");
 d.innerHTML=`<figure><img alt=""><figcaption></figcaption></figure><button class="lb-x" type="button" aria-label="Zavrieť">×</button>`+
  (fotky.length>1?`<button class="lb-p" type="button" aria-label="Predchádzajúca fotka">‹</button><button class="lb-n" type="button" aria-label="Ďalšia fotka">›</button>`:"");
 document.body.append(d);
 const img=d.querySelector("img"),pop=d.querySelector("figcaption");let i=0;
 const ukaz=n=>{i=(n+fotky.length)%fotky.length;const f=fotky[i];img.src=f.subor;img.alt=f.popis;pop.textContent=`${f.titulok?f.titulok+" · ":""}${i+1} / ${fotky.length}`};
 mriezka.addEventListener("click",e=>{const a=e.target.closest("a[data-i]");if(!a)return;e.preventDefault();ukaz(+a.dataset.i);d.showModal()});
 d.addEventListener("click",e=>{
  if(e.target.closest(".lb-x")||e.target===d||e.target.tagName==="FIGURE")d.close();
  else if(e.target.closest(".lb-p"))ukaz(i-1);
  else if(e.target.closest(".lb-n"))ukaz(i+1);
 });
 d.addEventListener("keydown",e=>{if(e.key==="ArrowLeft")ukaz(i-1);else if(e.key==="ArrowRight")ukaz(i+1)});
}
})();
