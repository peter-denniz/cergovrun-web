/* Galéria klubu: všetky fotky z data/galeria.json (načíta obsah.js) v poradí z administrácie.
   Filter podľa roka a zoradenie (najnovšie / najstaršie) sú len pohľad v prehliadači: poradie klubu zostáva v dátach
   a je predvolené. Dátum fotky je fotka.datum ("RRRR-MM-DD", prípadne s časom), pri chýbajúcom platí dátum albumu;
   fotky bez dátumu sú len vo „Všetky“ a v zoradení na konci. Voľba sa dá zdieľať v adrese (?rok=2025&zoradit=najnovsie).
   Klik na fotku ju zväčší (<dialog>, šípky prepínajú, Esc alebo klik mimo fotky zavrie); bez JS odkaz otvorí obrázok. */
(function(){
const mriezka=document.getElementById("gFotky"),filter=document.getElementById("gFilter"),
 roky=document.getElementById("gRoky"),zorad=document.getElementById("gZoradit"),pocet=document.getElementById("gPocet");
let fotky=[],viditelne=[],rok="",zoradenie="",lb=null;
const jeDatum=d=>/^\d{4}-\d{2}-\d{2}/.test(d||"");

obsah("galeria").then(G=>{
 document.getElementById("gNazov").textContent=G.nazov||"";
 fotky=(G.fotky||[]).map((f,i)=>({...f,i,datum:jeDatum(f.datum)?f.datum:(jeDatum(G.datum)?G.datum:"")}));
 if(!fotky.length){mriezka.innerHTML="<p>Zatiaľ tu nie sú žiadne fotky.</p>";return}
 const q=new URLSearchParams(location.search),mamRoky=fotky.some(f=>f.datum);
 if(fotky.length>1&&mamRoky){
  const r=q.get("rok"),z=q.get("zoradit");
  rok=r&&ponukaRokov().includes(r)?r:"";
  zoradenie=z==="najnovsie"||z==="najstarsie"?z:"";
  zorad.value=zoradenie;
  filter.hidden=false;
  tlacidla();
  zorad.addEventListener("change",()=>{zoradenie=zorad.value;vykresli(true)});
  roky.addEventListener("click",e=>{const b=e.target.closest("button[data-rok]");if(!b)return;rok=b.dataset.rok;vykresli(true)});
 }
 zvacsenie();
 vykresli(false);
});

/* Roky z dátumov od najnovšieho; "bez" = fotky bez dátumu (len keď nejaké sú). */
function ponukaRokov(){
 const r=[...new Set(fotky.filter(f=>f.datum).map(f=>f.datum.slice(0,4)))].sort().reverse();
 return fotky.some(f=>!f.datum)?[...r,"bez"]:r;
}
/* Tlačidlá sa vytvoria raz (stlačené tlačidlo musí ostať v DOM, aby neprišlo o fokus z klávesnice); menia sa len aria-pressed. */
function tlacidla(){
 roky.innerHTML=["",...ponukaRokov()].map(r=>`<button type="button" data-rok="${esc(r)}" aria-pressed="false">${r===""?"Všetky":r==="bez"?"Bez dátumu":esc(r)}</button>`).join("");
}
function oznacRok(){for(const b of roky.children)b.setAttribute("aria-pressed",String(b.dataset.rok===rok))}
const fotiek=n=>`${n} ${n===1?"fotka":n>=2&&n<=4?"fotky":"fotiek"}`;
/* Zoznam viditeľných fotiek: filter roka a zoradenie podľa textu dátumu (nie podľa Date); rovnaký dátum = poradie klubu. */
function vyber(){
 let v=fotky.filter(f=>rok===""||(rok==="bez"?!f.datum:f.datum.slice(0,4)===rok));
 if(zoradenie){
  const s=zoradenie==="najnovsie"?-1:1;
  v=[...v].sort((a,b)=>!a.datum||!b.datum?(!a.datum)-(!b.datum)||a.i-b.i:s*(a.datum<b.datum?-1:a.datum>b.datum?1:0)||a.i-b.i);
 }
 return v;
}
function vykresli(zmena){
 viditelne=vyber();
 if(!filter.hidden)oznacRok();
 mriezka.innerHTML=viditelne.length?viditelne.map((f,n)=>`<figure data-datum="${esc(f.datum)}"><a href="${esc(f.subor)}" data-i="${n}" aria-label="Zväčšiť fotku: ${esc(f.titulok||f.popis)}"><img src="${esc(f.subor)}" alt="${esc(f.popis)}"${f.vyrez?` style="object-position:${esc(f.vyrez)}"`:""} loading="lazy"></a>${f.titulok?`<figcaption>${esc(f.titulok)}</figcaption>`:""}</figure>`).join(""):"<p>V tomto roku tu nie sú žiadne fotky.</p>";
 pocet.textContent=filter.hidden?"":(viditelne.length===fotky.length?fotiek(fotky.length):`Zobrazené: ${viditelne.length} z ${fotiek(fotky.length)}`);
 if(zmena){
  try{const q=new URLSearchParams();if(rok)q.set("rok",rok);if(zoradenie)q.set("zoradit",zoradenie);
   history.replaceState(null,"",location.pathname+(q.toString()?"?"+q:""))}catch(e){}
 }
}

/* Zväčšenie fotky: šípky prechádzajú aktuálne zobrazené fotky v ich poradí (po filtri a zoradení). */
function zvacsenie(){
 const d=document.createElement("dialog");d.className="lb";d.setAttribute("aria-label","Fotka z galérie");
 d.innerHTML=`<figure><img alt=""><figcaption></figcaption></figure><button class="lb-x" type="button" aria-label="Zavrieť">×</button>`+
  `<button class="lb-p" type="button" aria-label="Predchádzajúca fotka">‹</button><button class="lb-n" type="button" aria-label="Ďalšia fotka">›</button>`;
 document.body.append(d);
 const img=d.querySelector("img"),pop=d.querySelector("figcaption"),pr=d.querySelector(".lb-p"),dl=d.querySelector(".lb-n");let i=0;
 const ukaz=n=>{const N=viditelne.length;i=(n+N)%N;const f=viditelne[i];img.src=f.subor;img.alt=f.popis;
  pop.textContent=[f.titulok,f.datum?datumSk(f.datum):"",`${i+1} / ${N}`].filter(Boolean).join(" · ");pr.hidden=dl.hidden=N<2};
 mriezka.addEventListener("click",e=>{const a=e.target.closest("a[data-i]");if(!a)return;e.preventDefault();ukaz(+a.dataset.i);d.showModal()});
 d.addEventListener("click",e=>{
  if(e.target.closest(".lb-x")||e.target===d||e.target.tagName==="FIGURE")d.close();
  else if(e.target.closest(".lb-p"))ukaz(i-1);
  else if(e.target.closest(".lb-n"))ukaz(i+1);
 });
 d.addEventListener("keydown",e=>{if(e.key==="ArrowLeft")ukaz(i-1);else if(e.key==="ArrowRight")ukaz(i+1)});
}
})();
