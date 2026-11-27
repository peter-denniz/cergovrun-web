/* Úvod klubu: preteky, novinky a galéria z data/*.json (načíta obsah.js) */
(function(){
const kartaPreteku=p=>{const k=p.karta,z=k.zvyraznenie,znak=[p.itra?"ITRA "+p.itra:"",p.liga].filter(Boolean).join(" · ");return `<article class="race${p.hlavny?" main":""}">
 <div class="meta"><span class="lab">${esc(p.mesiac)}</span><span>${esc(p.miesto)}</span>${znak?`<span>${esc(znak)}</span>`:""}</div>
 <h3>${esc(p.nazov)}</h3>
 <div class="stats">${k.cisla.map(c=>`<div><b>${esc(c.hodnota)}</b><span>${esc(c.popis)}</span></div>`).join("")}</div>
 <div class="prof" id="prof-${p.slug}"></div>
 <div class="win"><span>${esc(z.nadpis)} · <b>${esc(z.meno)}</b>, ${esc(z.doplnok)}</span><span><b>${esc(z.cas)}</b> · ${esc(z.tempo)}</span></div>
 <div class="acts"><a class="cta" href="${esc(odkaz(p.slug))}">Detail preteku</a><a class="ghost" href="${esc(k.vysledky.url)}">Výsledky ${k.vysledky.rok}</a><a class="ghost" href="${esc(p.gpx)}">GPX trate</a></div>
</article>`};
Promise.all([obsah("trate"),obsah("preteky"),obsah("novinky"),obsah("galeria")]).then(([T,P,N,G])=>{
 const preteky=P.slice().sort((a,b)=>(b.hlavny?1:0)-(a.hlavny?1:0));
 document.getElementById("uPreteky").innerHTML=preteky.map(kartaPreteku).join("");
 preteky.forEach(p=>profile(document.getElementById("prof-"+p.slug),T[p.trasa]));
 const nove=N.slice().sort((a,b)=>(a.ukazka-b.ukazka)||(b.datum||"").localeCompare(a.datum||"")).slice(0,3);
 document.getElementById("uNovinky").innerHTML=nove.map(c=>`<a href="${esc(odkaz("klub","novinky/#"+c.slug))}"><span class="lab">${datumSk(c.datum,"Ukážka")} · ${esc(c.kategoria)}</span><h3>${esc(c.nazov)}</h3><p>${esc(c.perex)}</p></a>`).join("");
 document.getElementById("uGaleriaNazov").textContent=G.nazov;
 document.getElementById("uGaleria").innerHTML=G.fotky.slice(0,5).map((f,i)=>`<figure><a href="${esc(f.subor)}" data-i="${i}" aria-label="Zväčšiť fotku: ${esc(f.titulok)}"><img src="${esc(f.subor)}" alt="${esc(f.popis)}"${f.vyrez?` style="object-position:${esc(f.vyrez)}"`:""} loading="lazy"></a><figcaption>${esc(f.titulok)}</figcaption></figure>`).join("");
 zvacsenie(G.fotky);
 kotva();
});

/* Zväčšenie fotky po kliknutí (lightbox) cez <dialog>: šípky prepínajú, Esc alebo klik mimo fotky zavrie.
   Bez JS odkaz otvorí samotný obrázok. */
function zvacsenie(fotky){
 const d=document.createElement("dialog");d.className="lb";d.setAttribute("aria-label","Fotka z galérie");
 d.innerHTML=`<figure><img alt=""><figcaption></figcaption></figure><button class="lb-x" type="button" aria-label="Zavrieť">×</button>`+
  (fotky.length>1?`<button class="lb-p" type="button" aria-label="Predchádzajúca fotka">‹</button><button class="lb-n" type="button" aria-label="Ďalšia fotka">›</button>`:"");
 document.body.append(d);
 const img=d.querySelector("img"),pop=d.querySelector("figcaption");let i=0;
 const ukaz=n=>{i=(n+fotky.length)%fotky.length;const f=fotky[i];img.src=f.subor;img.alt=f.popis;pop.textContent=`${f.titulok} · ${i+1} / ${fotky.length}`};
 document.getElementById("uGaleria").addEventListener("click",e=>{const a=e.target.closest("a[data-i]");if(!a)return;e.preventDefault();ukaz(+a.dataset.i);d.showModal()});
 d.addEventListener("click",e=>{
  if(e.target.closest(".lb-x")||e.target===d||e.target.tagName==="FIGURE")d.close();
  else if(e.target.closest(".lb-p"))ukaz(i-1);
  else if(e.target.closest(".lb-n"))ukaz(i+1);
 });
 d.addEventListener("keydown",e=>{if(e.key==="ArrowLeft")ukaz(i-1);else if(e.key==="ArrowRight")ukaz(i+1)});
}

/* Prototyp: pripojenie Stravy zatiaľ nefunguje, tlačidlo len vysvetlí ďalší krok */
document.querySelectorAll(".strava").forEach(b=>b.addEventListener("click",()=>{
 const n=b.nextElementSibling;if(n)n.textContent="V prototype je pripojenie len naznačené. Na ostrom webe ťa tlačidlo presmeruje na Stravu, kde dáš súhlas. Jedno pripojenie platí pre obe výzvy.";
}));
})();
