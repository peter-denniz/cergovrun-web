/* Blok Výzvy (Behaj Čergov) podľa odsúhlaseného návrhu (artefakt, verzia 12).
   Na Netlify náhľade nie je Strava ani backend: „Connect with Strava“ len vysvetlí, čo bude na ostrom webe,
   rebríček má ukážkové dáta a záznam z formulára žije len v pamäti stránky.
   Na ostrom webe: rebríček GET /api/vyzvy/rebricek, formulár POST /api/vyzvy/zaznam, moje čísla a heatmapa GET /api/vyzvy/moje
   (kontrakt v zadanie-vyzvy.md). Mapové dáta (~4,8 MB) sa načítajú až keď sa mapa priblíži k obrazovke. */
(function(){
const $=id=>document.getElementById(id);
const fmt=n=>n.toLocaleString("sk").replace(/\s/g," ");
const nf=(v,d)=>v.toLocaleString("sk",{minimumFractionDigits:d,maximumFractionDigits:d}).replace(/\s/g," ");

/* ---------- obdobia: aktuálny týždeň (po–ne), mesiac a rok v čase Europe/Bratislava; 1. januára začína nový rok ---------- */
const MES=["január","február","marec","apríl","máj","jún","júl","august","september","október","november","december"];
function dnes(){const [y,m,d]=new Intl.DateTimeFormat("sv-SE",{timeZone:"Europe/Bratislava"}).format(new Date()).split("-").map(Number);return{y,m,d}}
function zaciatok(p){const t=dnes();if(p==="y")return[t.y,1,1];if(p==="m")return[t.y,t.m,1];
 const dt=new Date(Date.UTC(t.y,t.m-1,t.d));dt.setUTCDate(dt.getUTCDate()-(dt.getUTCDay()+6)%7);return[dt.getUTCFullYear(),dt.getUTCMonth()+1,dt.getUTCDate()]}
function nazovObdobia(p){const t=dnes();if(p==="y")return"rok "+t.y;if(p==="m")return MES[t.m-1]+" "+t.y;
 const[y0,m0,d0]=zaciatok("w"),e=new Date(Date.UTC(y0,m0-1,d0+6));return`tento týždeň (${d0}. ${m0}. – ${e.getUTCDate()}. ${e.getUTCMonth()+1}.)`}

/* ---------- rebríček: ukážkové dáta (vymyslené mená), stropy podľa rozhodnutí Petra ---------- */
const STROP={w:{km:200,el:7500},m:{km:600,el:22500},y:{km:3600,el:150000}};
const UKAZKA={w:[["Martin K.",38.4,1720],["Zuzka H.",27.1,1310],["Rado B.",22.6,1480],["Lucia S.",15.0,640],["Jano V.",9.8,520]],
 m:[["Zuzka H.",142.3,6120],["Martin K.",131.8,5840],["Rado B.",118.0,6930],["Lucia S.",74.5,2980],["Jano V.",51.2,2410],["Ivka M.",33.0,1650]],
 y:[["Rado B.",1612.4,71250],["Martin K.",1544.0,63110],["Zuzka H.",1398.7,58220],["Lucia S.",902.3,37640],["Jano V.",611.0,28900],["Ivka M.",402.5,19870],["Tomáš R.",288.1,13460]]};
const MOJE={};
function riadky(p,met){const r=UKAZKA[p].map(([n,km,el])=>({n,km,el,me:false}));if(MOJE[p])r.push({...MOJE[p],me:true});return r.sort((a,b)=>b[met]-a[met])}
const bunka=(tr,text,cls)=>{const td=document.createElement("td");td.textContent=text;if(cls)td.className=cls;tr.append(td)};

/* upútavka na úvode klubu: prvá trojka za tento mesiac */
if($("vTop")){const tb=$("vTop");riadky("m","km").slice(0,3).forEach((r,i)=>{const tr=document.createElement("tr");
 bunka(tr,String(i+1));bunka(tr,r.n);bunka(tr,nf(r.km,1)+" km");bunka(tr,nf(r.el,0)+" m");tb.append(tr)});
 if($("vTopKedy"))$("vTopKedy").textContent=nazovObdobia("m")}

if(!$("vMap"))return;   // ďalej len plná stránka /vyzvy/

let lbP="m",lbM="km";
function vykresliRebricek(){const r=riadky(lbP,lbM),tb=$("lbBody");tb.replaceChildren();
 if(!r.length){const tr=document.createElement("tr");tr.className="empty";const td=document.createElement("td");td.colSpan=4;td.textContent="Za toto obdobie zatiaľ nikto nezapísal čísla. Buď prvý.";tr.append(td);tb.append(tr)}
 r.forEach((x,i)=>{const tr=document.createElement("tr");if(x.me)tr.className="me";
  bunka(tr,String(i+1));bunka(tr,x.n);bunka(tr,nf(x.km,1),lbM==="km"?"on":"off");bunka(tr,nf(x.el,0),lbM==="el"?"on":"off");tb.append(tr)});
 $("sKm").textContent=nf(r.reduce((s,x)=>s+x.km,0),1);$("sEl").textContent=nf(r.reduce((s,x)=>s+x.el,0),0);
 $("lbWhen").textContent="Spoločne · "+nazovObdobia(lbP)+" · "+r.length+" "+(r.length===1?"bežec":r.length>1&&r.length<5?"bežci":"bežcov")}
function prepinac(id,attr,fn){$(id).querySelectorAll("button").forEach(b=>b.addEventListener("click",()=>{
 $(id).querySelectorAll("button").forEach(x=>x.setAttribute("aria-pressed",x===b));fn(b.dataset[attr])}))}
prepinac("lbPer","p",v=>{lbP=v;vykresliRebricek()});prepinac("lbMet","m",v=>{lbM=v;vykresliRebricek()});

/* ---------- formulár: čísla sa píšu ručne, nič sa nepredvypĺňa ---------- */
const fPer=$("fPer");[...fPer.options].forEach(o=>o.textContent=nazovObdobia(o.value).replace(/^./,c=>c.toUpperCase()));
function stropy(){const c=STROP[fPer.value];$("capKm").textContent="najviac "+fmt(c.km)+" km";$("capEl").textContent="najviac "+fmt(c.el)+" m";
 $("fEl").max=c.el;$("fDel").hidden=!MOJE[fPer.value]}
fPer.addEventListener("change",stropy);stropy();
$("zap").addEventListener("submit",e=>{e.preventDefault();const err=$("fErr"),msg=$("fMsg");err.textContent="";msg.textContent="";
 if($("fWeb").value)return;                                     // pasca na roboty
 const p=fPer.value,c=STROP[p],n=$("fName").value.trim().replace(/\s+/g," ");
 const kmText=$("fKm").value.trim().replace(/\s/g,"").replace(",","."),km=kmText===""?0:Number(kmText),el=Number($("fEl").value||0);
 const chyba=n.length<2?"Napíš meno, aspoň 2 znaky.":!/^\d*(\.\d*)?$/.test(kmText)||!isFinite(km)||km<0||km>c.km?`Kilometre musia byť od 0 do ${fmt(c.km)}.`
  :$("fEl").validity.badInput||!Number.isInteger(el)||el<0||el>c.el?`Výškové metre musia byť celé číslo od 0 do ${fmt(c.el)}.`
  :km===0&&el===0?"Zapíš aspoň kilometre alebo výškové metre.":!$("fOk").checked?"Bez súhlasu so zverejnením sa záznam do rebríčka nepridá.":"";
 if(chyba){err.textContent=chyba;return}
 const bol=!!MOJE[p];MOJE[p]={n,km:Math.round(km*10)/10,el};
 lbP=p;$("lbPer").querySelectorAll("button").forEach(x=>x.setAttribute("aria-pressed",x.dataset.p===p));vykresliRebricek();stropy();
 msg.textContent=(bol?"Tvoj záznam za ":"Pridané do rebríčka za ")+nazovObdobia(p)+(bol?" je prepísaný.":".")+" Na náhľade sa nič neodoslalo.";$("fOk").checked=false});
$("fDel").addEventListener("click",()=>{const p=fPer.value;delete MOJE[p];vykresliRebricek();stropy();$("fErr").textContent="";$("fMsg").textContent="Tvoj záznam za "+nazovObdobia(p)+" je zmazaný."});
vykresliRebricek();

/* ---------- moje čísla: na náhľade bez Stravy, len prázdne miesta ---------- */
let obdobie="m";
function mojeCisla(){$("stats").innerHTML=[["kilometre"],["výškové metre"],["aktivít"],["Minčol (1 157 m) v nohách"]]
 .map(([t])=>`<div class="row ph"><b>—</b><span>${t}</span></div>`).join("");$("mPer").textContent=nazovObdobia(obdobie)}
mojeCisla();
const NAHLAD="Na náhľade webu je pripojenie Stravy len naznačené. Na ostrom webe ťa tlačidlo presmeruje na Stravu, kde dáš súhlas, a tu uvidíš svoje km a výškové metre v Čergove aj heatmapu na mape.";
$("mBtn").addEventListener("click",()=>{$("mNote").textContent=NAHLAD});
$("tHeat").addEventListener("change",e=>{e.target.checked=false;$("heatMsg").textContent="Heatmapu uvidíš po pripojení Stravy na ostrom webe.";$("heatMsg").hidden=false});
prepinac("vPer","p",v=>{obdobie=v;mojeCisla()});

/* ---------- mapa (canvas): reliéf, les, domy, vrstevnice, chodníky KST, obce, vrcholy, hranica a trate ---------- */
const DATA="spolocne/bloky/vyzvy-mapa/";
const cv=$("vMap"),g=cv.getContext("2d"),box=cv.parentElement;
let D=null,REL=null,O=null,TR=null,P={},DPR=1,W=0,H=0,dirty=true;
const V={x:0,y:0,s:.03};
const opt={relief:true,contours:false,forest:true,bld:true,trails:false,towns:true,border:true,routes:true,peaks:true};
const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
const sx=x=>(x-V.x)*V.s+W/2,sy=y=>(y-V.y)*V.s+H/2;
const KST=[["r","#d95a4c"],["b","#5b95e0"],["g","#5fb46d"],["y","#e3c552"]];

function velkost(){DPR=Math.min(2,devicePixelRatio||1);W=box.clientWidth;H=box.clientHeight;cv.width=W*DPR;cv.height=H*DPR;dirty=true}
function minS(){return Math.min(W/D.ext[2],H/D.ext[3])*.8}
function hranice(){const[X,Y,w,h]=D.ext;V.s=clamp(V.s,minS(),1.2);V.x=clamp(V.x,X,X+w);V.y=clamp(V.y,Y,Y+h)}
function celeUzemie(){const sab=(D.towns||[]).find(t=>t[0]==="Sabinov");
 const xs=D.border.map(p=>p[0]),ys=D.border.map(p=>p[1]).concat(sab?[sab[4]+1800]:[]),x0=Math.min(...xs),x1=Math.max(...xs),y0=Math.min(...ys),y1=Math.max(...ys);
 V.s=Math.min((W-40)/(x1-x0),(H-110)/(y1-y0));V.x=(x0+x1)/2;V.y=(y0+y1)/2-30/V.s;hranice();dirty=true}

function priprav(){
 P.minor=new Path2D();P.major=new Path2D();P.labs=[];
 for(const[lev,maj,xy]of D.lines){const p=maj?P.major:P.minor;p.moveTo(xy[0],xy[1]);for(let i=2;i<xy.length;i+=2)p.lineTo(xy[i],xy[i+1]);
  if(maj&&xy.length>60){const m=(xy.length>>2)<<1;let a=Math.atan2(xy[m+3]-xy[m-1],xy[m+2]-xy[m-2]);if(a>Math.PI/2)a-=Math.PI;if(a<-Math.PI/2)a+=Math.PI;P.labs.push([xy[m],xy[m+1],a,lev])}}
 P.border=new Path2D();D.border.forEach(([x,y],i)=>i?P.border.lineTo(x,y):P.border.moveTo(x,y));P.border.closePath();
 P.r={};for(const k in D.routes){const p=new Path2D();D.routes[k].forEach(([x,y],i)=>i?p.lineTo(x,y):p.moveTo(x,y));P.r[k]=p}
 const T=[["relief","Reliéf"],["contours","Vrstevnice"],["forest","Les"],["bld","Domy"],["trails","Chodníky"],["towns","Obce"],["border","Hranica"],["routes","Trate"],["peaks","Vrcholy"]];
 const ch=$("vChips");
 for(const[k,l]of T){const b=document.createElement("button");b.type="button";b.setAttribute("aria-pressed",opt[k]);b.textContent=l;
  b.addEventListener("click",()=>{opt[k]=!opt[k];b.setAttribute("aria-pressed",opt[k]);dirty=true});ch.append(b)}
}

function kresli(){
 const s=V.s,[X,Y,w,h]=D.ext;
 g.setTransform(DPR,0,0,DPR,0,0);g.fillStyle="#182019";g.fillRect(0,0,W,H);
 g.setTransform(DPR*s,0,0,DPR*s,DPR*(W/2-V.x*s),DPR*(H/2-V.y*s));
 if(opt.relief&&REL){g.imageSmoothingQuality="high";g.drawImage(REL,X,Y,w,h)}else{g.fillStyle="#1f2820";g.fillRect(X,Y,w,h)}
 g.lineJoin="round";g.lineCap="round";
 if(O&&opt.forest){g.fillStyle="rgba(120,160,105,.09)";g.fill(O.forest,"evenodd")}
 if(O&&opt.bld&&s>.035){g.fillStyle=`rgba(235,234,224,${clamp((s-.035)*4,0,.38)})`;g.fill(O.bld)}
 if(opt.contours){g.strokeStyle="rgba(235,234,224,.13)";g.lineWidth=.8/s;g.stroke(P.minor);g.strokeStyle="rgba(235,234,224,.36)";g.lineWidth=1.3/s;g.stroke(P.major)}
 if(TR&&opt.trails&&s>.018){const k=.85*clamp((s-.018)*60,0,1),d=6/s;
  g.globalAlpha=k;g.lineWidth=(s>.08?2.2:1.6)/s;g.lineCap="butt";
  KST.forEach(([c,col],i)=>{g.strokeStyle=col;g.setLineDash([d*1.3,d*.8]);g.lineDashOffset=-i*d*.55;g.stroke(TR[c])});
  g.setLineDash([]);g.lineDashOffset=0;g.lineCap="round";g.globalAlpha=1}
 if(opt.border){g.strokeStyle="rgba(95,213,66,.18)";g.lineWidth=9/s;g.stroke(P.border);
  g.setLineDash([9/s,6/s]);g.strokeStyle="#5fd542";g.lineWidth=2/s;g.stroke(P.border);g.setLineDash([])}
 if(opt.routes){g.strokeStyle="rgba(217,166,91,.85)";g.lineWidth=1.8/s;g.stroke(P.r.umirak);
  g.strokeStyle="rgba(95,213,66,.72)";g.lineWidth=2/s;g.stroke(P.r.hreben)}
 g.setTransform(DPR,0,0,DPR,0,0);
 if(opt.contours&&s>.06){g.font="500 10px 'Hanken Grotesk',sans-serif";g.textAlign="center";g.textBaseline="middle";
  for(const[x,y,a,lev]of P.labs){const X1=sx(x),Y1=sy(y);if(X1<-30||X1>W+30||Y1<-30||Y1>H+30)continue;g.save();g.translate(X1,Y1);g.rotate(a);
   g.fillStyle="rgba(31,40,32,.85)";g.fillRect(-13,-6,26,12);g.fillStyle="rgba(235,234,224,.55)";g.fillText(lev,0,0);g.restore()}}
 const placed=[];
 if(opt.towns&&D.towns){g.textAlign="center";g.textBaseline="middle";
  for(const[name,kind,pop,x,y]of D.towns){if(kind===3&&s<.09||kind===2&&s<(pop>800?.022:.04))continue;
   const X1=sx(x),Y1=sy(y);if(X1<-80||X1>W+80||Y1<-20||Y1>H+20)continue;
   const big=kind<2,fs=big?(s>.05?16:14):(s>.08?13:12);g.font=`${big?400:300} ${fs}px 'Noto Serif Display',serif`;
   const tw=g.measureText(name).width;if(placed.some(([a,b,c])=>Math.abs(b-Y1)<20&&Math.abs(a-X1)<(c+tw)/2+8))continue;placed.push([X1,Y1,tw]);
   g.lineWidth=4;g.strokeStyle="rgba(24,32,25,.75)";g.strokeText(name,X1,Y1);g.fillStyle=`rgba(235,234,224,${big?.85:.62})`;g.fillText(name,X1,Y1)}}
 if(opt.peaks){g.textAlign="left";g.textBaseline="middle";
  for(const[name,ele,x,y]of D.peaks){const big=ele>=1000;if(!big&&s<.07||ele<700&&s<.14)continue;
   const X1=sx(x),Y1=sy(y);if(X1<-60||X1>W+60||Y1<-20||Y1>H+20)continue;
   g.font=`500 ${big?11:10}px 'Hanken Grotesk',sans-serif`;const t=name.toUpperCase(),tw=g.measureText(t).width+8;
   if(placed.some(([a,b,c])=>Math.abs(b-Y1)<26&&Math.abs(a-(X1+tw/2))<(c+tw)/2+10))continue;placed.push([X1+tw/2,Y1,tw+20]);
   g.fillStyle=big?"rgba(235,234,224,.6)":"rgba(235,234,224,.4)";g.beginPath();g.moveTo(X1,Y1-5);g.lineTo(X1+5,Y1+4);g.lineTo(X1-5,Y1+4);g.closePath();g.fill();
   g.letterSpacing="1.5px";g.fillStyle=`rgba(235,234,224,${big?.68:.48})`;g.fillText(t,X1+9,Y1-5);g.letterSpacing="0px";
   g.font="300 12px 'Noto Serif Display',serif";g.fillStyle="rgba(176,185,171,.62)";g.fillText(fmt(ele)+" m",X1+9,Y1+9)}}
 const nice=[200,500,1000,2000,5000],m=nice.find(v=>v*s>=80)||5000,el=$("vScale");
 el.firstChild.style.width=(m*s)+"px";el.lastChild.textContent=m>=1000?m/1000+" km":m+" m";
}
function slucka(){if(dirty&&D){dirty=false;kresli()}requestAnimationFrame(slucka)}

/* ťahanie, koliesko, dva prsty, tlačidlá */
const ptr=new Map();let pinch=null;
function zoom(f,px,py){const x=V.x+(px-W/2)/V.s,y=V.y+(py-H/2)/V.s;V.s*=f;hranice();V.x=x-(px-W/2)/V.s;V.y=y-(py-H/2)/V.s;hranice();dirty=true}
const rel=e=>{const r=cv.getBoundingClientRect();return[e.clientX-r.left,e.clientY-r.top]};
cv.addEventListener("pointerdown",e=>{if(!D)return;cv.setPointerCapture(e.pointerId);ptr.set(e.pointerId,rel(e));cv.classList.add("drag");
 if(ptr.size===2){const[a,b]=[...ptr.values()];pinch={d:Math.hypot(a[0]-b[0],a[1]-b[1]),m:[(a[0]+b[0])/2,(a[1]+b[1])/2]}}});
cv.addEventListener("pointermove",e=>{if(!ptr.has(e.pointerId))return;const o=ptr.get(e.pointerId),p=rel(e);ptr.set(e.pointerId,p);
 if(ptr.size===2&&pinch){const[a,b]=[...ptr.values()],d=Math.hypot(a[0]-b[0],a[1]-b[1]),m=[(a[0]+b[0])/2,(a[1]+b[1])/2];
  V.x-=(m[0]-pinch.m[0])/V.s;V.y-=(m[1]-pinch.m[1])/V.s;zoom(d/pinch.d,m[0],m[1]);pinch={d,m}}
 else if(ptr.size===1){V.x-=(p[0]-o[0])/V.s;V.y-=(p[1]-o[1])/V.s;hranice();dirty=true}});
const up=e=>{ptr.delete(e.pointerId);if(ptr.size<2)pinch=null;if(!ptr.size)cv.classList.remove("drag")};
cv.addEventListener("pointerup",up);cv.addEventListener("pointercancel",up);
cv.addEventListener("wheel",e=>{if(!D)return;e.preventDefault();const p=rel(e);zoom(Math.exp(-e.deltaY*(e.deltaMode?.05:.0015)),p[0],p[1])},{passive:false});
cv.addEventListener("dblclick",e=>{if(!D)return;const p=rel(e);zoom(2,p[0],p[1])});
$("vZin").addEventListener("click",()=>D&&zoom(1.6,W/2,H/2));
$("vZout").addEventListener("click",()=>D&&zoom(1/1.6,W/2,H/2));
$("vZall").addEventListener("click",()=>D&&celeUzemie());
new ResizeObserver(()=>{velkost();if(D)hranice()}).observe(box);

/* menu mapy */
const burg=$("vBurg"),panel=$("vPanel");
function menu(open){panel.hidden=!open;burg.setAttribute("aria-expanded",open);burg.setAttribute("aria-label",open?"Zavrieť menu mapy":"Otvoriť menu mapy")}
burg.addEventListener("click",()=>menu(panel.hidden));
addEventListener("keydown",e=>{if(e.key==="Escape"&&!panel.hidden)menu(false)});

/* načítanie dát až keď je mapa blízko obrazovky */
function nacitaj(){
 Promise.all([fetch(DATA+"cergov.json").then(r=>r.json()),new Promise(r=>{const i=new Image();i.onload=()=>r(i);i.onerror=()=>r(null);i.src=DATA+"relief.jpg"}),document.fonts.ready])
  .then(([d,img])=>{D=d;REL=img;priprav();celeUzemie();const l=$("vLoad");l.style.opacity=0;setTimeout(()=>l.remove(),450);
   fetch(DATA+"chodniky.json").then(r=>r.json()).then(o=>{TR={};for(const[k]of KST){const p=new Path2D();
    for(const xy of o[k]||[]){p.moveTo(xy[0],xy[1]);for(let i=2;i<xy.length;i+=2)p.lineTo(xy[i],xy[i+1])}TR[k]=p}dirty=true}).catch(()=>{});
   fetch(DATA+"osm.json").then(r=>r.json()).then(o=>{O={forest:new Path2D(),bld:new Path2D()};
    const add=(p,rings)=>{for(const r of rings){p.moveTo(r[0],r[1]);for(let i=2;i<r.length;i+=2)p.lineTo(r[i],r[i+1]);p.closePath()}};
    for(const f of o.forest)add(O.forest,f);for(const b of o.bld)add(O.bld,b);dirty=true}).catch(()=>{})})
  .catch(()=>{$("vLoad").textContent="Mapu sa nepodarilo načítať."});
}
velkost();requestAnimationFrame(slucka);
if("IntersectionObserver"in window){const io=new IntersectionObserver(z=>{if(z.some(x=>x.isIntersecting)){io.disconnect();nacitaj()}},{rootMargin:"400px"});io.observe(box)}
else nacitaj();
})();
