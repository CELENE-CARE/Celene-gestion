"use strict";
/* ========================= POINT (bilan global pour les associées) ========================= */
function ptRows(ref){
  const ms=Array.from({length:13},(_,i)=>addMonth(ref,i-12));
  ms.forEach(ensureWeeks);
  if(!ms.every(weeksReady))return null;
  return ms.map(mm=>{const oc=occMonth(mm);const t=(mm===S.rv.mois)?totals(mm):((S.releves[mm]||{}).totaux||totals(mm));const f=finFlow(mm);const r=recMonth(mm);const dp=depMonth(mm);
    const actif=!!(t.total||dp.total||f);
    return{m:mm,actif,oc:actif?oc:{o:0,t:0,rate:NaN,per:{}},t,f,r,dp,net:Math.round((t.total-dp.total)*100)/100}});
}
const PT_MET=[
  {k:'rec',l:'Recettes Celene',f:r=>r.t.total,fmt:v=>eur(v),sens:1},
  {k:'net',l:'Résultat de gestion',f:r=>r.net,fmt:v=>eur(v),sens:1,sub:'recettes − dépenses'},
  {k:'dep',l:'Dépenses',f:r=>r.dp.total,fmt:v=>eur(v),sens:-1},
  {k:'occ',l:'Occupation des salles',f:r=>r.oc.rate,fmt:v=>pct(v),sens:1,pts:1},
  {k:'ca',l:"Chiffre d'affaires comptable",f:r=>r.f?r.f.ca:null,fmt:v=>eur(v),sens:1,sub:'Pennylane'},
  {k:'treso',l:'Trésorerie fin de mois',f:r=>r.f?r.f.treso:null,fmt:v=>eur(v),sens:1,sub:'Pennylane'},
  {k:'rcont',l:'Nouveaux contacts recrutement',f:r=>r.r.contacts,fmt:v=>String(v),sens:1,always:1},
  {k:'rsig',l:'Contrats signés',f:r=>r.r.signes,fmt:v=>String(v),sens:1,always:1},
];
function ptVal(M,r){if(!r||(!r.actif&&!M.always))return null;const v=M.f(r);return(v==null||(typeof v==='number'&&!isFinite(v)))?null:v}
function ptDelta(M,v,base){
  if(v==null||base==null)return{txt:'pas de donnée',cls:'na',n:null};
  if(M.pts){const d=Math.round((v-base)*100);return{txt:(d>0?'+':d<0?'−':'')+Math.abs(d)+' pts',cls:d*M.sens>0?'up':d*M.sens<0?'down':'',n:d}}
  if(Math.abs(base)<0.5){const d=v-base;return{txt:d?(d>0?'+':'')+M.fmt(d):'=',cls:d*M.sens>0?'up':d*M.sens<0?'down':'',n:null}}
  const d=(v-base)/Math.abs(base)*100;const rd=Math.round(d);
  return{txt:(rd>0?'+':rd<0?'−':'')+Math.abs(rd)+' %',cls:rd*M.sens>0?'up':rd*M.sens<0?'down':'',n:rd};
}
function ptCompute(rows){
  const ref=rows[12],n1=rows[0];const y=ref.m.slice(0,4);
  let avgRows=rows.slice(0,12).filter(r=>r.m.slice(0,4)===y&&r.actif);let avgLbl=avgRows.length?`moy. ${avgRows.length>1?MOIS[+avgRows[0].m.slice(5)-1]+'–'+MOIS[+avgRows[avgRows.length-1].m.slice(5)-1]+' '+y:mLabel(avgRows[0].m)}`:'';
  if(!avgRows.length){avgRows=rows.slice(0,12).filter(r=>r.actif);avgLbl=avgRows.length?'moy. 12 derniers mois':'moy. de l\'année'}
  return PT_MET.map(M=>{const v=ptVal(M,ref);const base=M.always?rows.slice(0,12).filter(r=>r.m.slice(0,4)===y):avgRows;const vals=(base.length?base:rows.slice(0,12)).map(r=>ptVal(M,r)).filter(x=>x!=null);const avg=vals.length?vals.reduce((a,b)=>a+b,0)/vals.length:null;const prev=ptVal(M,n1);
    return{M,v,avg,prev,dA:ptDelta(M,v,avg),dN:ptDelta(M,v,prev),serie:rows.map(r=>ptVal(M,r))}}).concat([]).map(o=>Object.assign(o,{avgLbl}));
}
function ptReading(ref,C){
  const g=k=>C.find(c=>c.M.k===k);const rec=g('rec'),net=g('net'),occ=g('occ'),sig=g('rsig');const parts=[];
  if(rec.v!=null)parts.push(`En ${mLong(ref.m)}, Celene a généré <b>${eur(rec.v)}</b> de recettes${rec.dA.n!=null?`, soit ${rec.dA.txt} par rapport à la moyenne des mois précédents`:''}${rec.dN.n!=null?` et ${rec.dN.txt} par rapport à ${mLong(addMonth(ref.m,-12))}`:''}.`);
  if(net.v!=null)parts.push(`Le résultat de gestion est ${net.v>=0?'positif':'négatif'} : <b>${eur(net.v)}</b>.`);
  if(occ.v!=null)parts.push(`Les salles sont occupées à <b>${pct(occ.v)}</b>${occ.dA.n!=null?` (${occ.dA.txt} par rapport à la moyenne)`:''}.`);
  if(sig.v)parts.push(`${sig.v} contrat${sig.v>1?'s':''} signé${sig.v>1?'s':''} ce mois-ci.`);
  return parts.join(' ')||'Pas encore assez de données pour ce mois : renseignez les tarifs, les formules et les dépenses.';
}
function ptSeg(mode){return`<div class="seg pt-seg"><button class="${mode==='mois'?'on':''}" data-ptmode="mois">Mois</button><button class="${mode==='annee'?'on':''}" data-ptmode="annee">Année</button><button class="${mode==='dep'?'on':''}" data-ptmode="dep">Dépenses</button></div>`}
function ptTeam(){return Object.values(S.equipe||{}).filter(p=>p.actif!==false&&p.categorie!=='accueil')}
function ptPipe(){const all=Object.values(S.recrutement||{});const n=st=>all.filter(c=>stOf(c)===st).length;return{contact:n('1 - En contact'),process:n('2 - En process'),envoi:n('3b - Contrat à envoyer')}}
function vPoint(){
  S.pt=S.pt||{};if(!S.pt.mois)S.pt.mois=addMonth(curMonth(),-1);if(!S.pt.mode)S.pt.mode='mois';
  ensureFactu();ensureDep();if(typeof ensureLoc==='function')ensureLoc();if(S.finance===null)loadFinance();
  const ref=S.pt.mois,mode=S.pt.mode,y=ref.slice(0,4);
  const de=/^[aeiouéâ]/i.test(mLong(ref))?'d\'':'de ';
  const lead=mode==='annee'?`Année ${y} mois par mois : salles, recettes, dépenses, comptabilité et recrutement`:mode==='dep'?'Charges fixes et ponctuelles prises en compte dans le résultat de gestion':`Vue d'ensemble ${de}${mLong(ref)}, comparée à la moyenne de l'année et au même mois l'an dernier`;
  const nextDis=mode==='annee'?y>=curMonth().slice(0,4):ref>=curMonth();
  const acts=`<span class="pt-actions" style="display:flex;gap:8px"><button class="btn sm ghost" data-act="pt-prev" aria-label="Période précédente">‹</button><b class="pt-per">${mode==='annee'?y:mLong(ref)}</b><button class="btn sm ghost" data-act="pt-next" aria-label="Période suivante" ${nextDis?'disabled':''}>›</button>${mode==='mois'?'<button class="btn sm" data-act="pt-copy">Copier le résumé</button>':mode==='annee'?'<button class="btn sm" data-act="bi-copy">Copier le tableau</button>':''}<button class="btn sm" data-act="pt-print">Imprimer</button></span>`;
  const head=pageHead('Point',lead,acts)+`<div class="toolbar pt-bar">${ptSeg(mode)}</div>`;
  if(mode==='dep'){S.bi.mois=ref;return head+dbBanner()+(notReady(['depenses'])?'<div class="skel">Chargement…</div>':depList())}
  if(mode==='annee'){S.bi.mode='annee';S.bi.mois=ref;return head+vBilan(true)}
  if(notReady(['config','equipe','ptype','factu','releves','depenses'])||S.finance===null)return head+'<div class="skel">Préparation du point…</div>';
  const rows=ptRows(ref);if(!rows)return head+'<div class="skel">Calcul des 13 derniers mois…</div>';
  const C=ptCompute(rows);const x=rows[12];S.pt.last={ref:x,C};
  // L'essentiel
  const ytd=rows.filter(r=>r.m.slice(0,4)===y&&r.actif);const ytdRec=ytd.reduce((a,r)=>a+r.t.total,0),ytdNet=ytd.reduce((a,r)=>a+r.net,0);
  const g=k=>C.find(c=>c.M.k===k);const rec=g('rec'),occ=g('occ');
  const team=ptTeam();const nMed=team.filter(p=>p.categorie==='medical').length,nPara=team.filter(p=>p.categorie==='paramedical').length;
  const metiers=[...new Set(team.map(p=>(p.metier||'').trim()).filter(Boolean))];
  const sig12=rows.slice(1).reduce((a,r)=>a+(r.r.signes||0),0);
  const hero=`<div class="kpis pt-hero">
    <div class="kpi"><div class="l">Recettes ${esc(mLong(ref))}</div><div class="v">${x.actif?eur(x.t.total):'—'}</div><div class="s">${rec.dN.n!=null?rec.dN.txt+' vs '+mLong(addMonth(ref,-12)):rec.dA.n!=null?rec.dA.txt+' vs moyenne':'locations, rétrocessions, studio'}</div></div>
    <div class="kpi"><div class="l">Recettes cumulées ${y}</div><div class="v">${eur(ytdRec)}</div><div class="s">résultat de gestion <b style="color:${ytdNet<0?'var(--danger)':'inherit'}">${eur(ytdNet)}</b> sur ${ytd.length} mois</div></div>
    <div class="kpi"><div class="l">Occupation des salles</div><div class="v">${occ.v==null?'—':pct(occ.v)}</div><div class="s">${x.oc.t?x.oc.o+' demi-journées sur '+x.oc.t:'aucune donnée de planning'}</div></div>
    <div class="kpi"><div class="l">Équipe soignante</div><div class="v">${team.length}</div><div class="s">${nMed} médical · ${nPara} paramédical${metiers.length?' · '+metiers.length+' métiers':''}</div></div></div>`;
  // Dynamique
  const parts=[['Locations de salles',x.t.location||0],['Rétrocessions d\'honoraires',x.t.retro||0],['Studio & cours',x.t.studio||0]];const pTot=parts.reduce((a,b)=>a+b[1],0);
  const mix=`<div class="card pt-dyn"><h2 class="h2s">D'où viennent les recettes</h2>${pTot?`<div class="bars">${parts.map(([l,v])=>`<div class="row"><span>${l}</span><div class="track"><i style="width:${Math.round(v/pTot*100)}%"></i></div><span class="num">${eur(v)}</span></div>`).join('')}</div><p class="muted pt-note">Part hors consultations (studio, cours) : <b style="color:var(--ink)">${pct((x.t.studio||0)/pTot)}</b></p>`:'<p class="muted">Pas de recettes enregistrées pour ce mois.</p>'}</div>`;
  const pp=ptPipe();
  const recr=`<div class="card pt-dyn"><h2 class="h2s">Recrutement en cours</h2><table class="data"><tbody>
    <tr><td>En contact</td><td class="num">${pp.contact}</td></tr><tr><td>En process</td><td class="num">${pp.process}</td></tr><tr><td>Contrat à envoyer</td><td class="num">${pp.envoi}</td></tr>
    <tr class="tot"><td>Contrats signés sur 12 mois</td><td class="num">${sig12+(x.r.signes||0)}</td></tr></tbody></table></div>`;
  const L=Object.values(S.locaux||{}).filter(l=>l.statut!=='Écarté');const best=L.map(l=>Object.assign({},l,{_n:typeof locNote==='function'?locNote(l):null})).sort((a,b)=>(b._n||0)-(a._n||0))[0];
  const dev=`<div class="card pt-dyn"><h2 class="h2s">Développement</h2>${L.length?`<table class="data"><tbody><tr><td>Locaux étudiés pour un second centre</td><td class="num">${L.length}</td></tr><tr><td>Visités ou offre faite</td><td class="num">${L.filter(l=>l.statut==='Visité'||l.statut==='Offre faite').length}</td></tr>${best?`<tr><td>Piste la mieux notée</td><td class="num">${esc(best.titre||best.ville||'—')}${best._n?` · ${best._n.toFixed(1)}/5`:''}</td></tr>`:''}</tbody></table><p class="pt-note"><a href="#locaux">Voir les projets de locaux</a></p>`:`<p class="muted" style="line-height:1.55">Projet de second centre en préparation : les locaux étudiés apparaîtront ici. <a href="#locaux">Projets de locaux</a></p>`}</div>`;
  const cards=C.map((c,i)=>`<div class="pt"><div class="l">${esc(c.M.l)}${c.M.sub?` <span style="opacity:.7">· ${esc(c.M.sub)}</span>`:''}</div><div class="v ${c.v!=null&&c.v<0?'neg':''}">${c.v==null?'—':c.M.fmt(c.v)}</div>
    <div class="cmp"><span>vs ${esc(c.avgLbl)}</span><span class="d ${c.dA.cls}" title="${c.avg==null?'':esc(c.M.fmt(c.avg))}">${c.dA.txt}</span><span>vs ${mLong(addMonth(ref,-12))}</span><span class="d ${c.dN.cls}" title="${c.prev==null?'':esc(c.M.fmt(c.prev))}">${c.dN.txt}</span></div><div class="sp"><canvas id="pt-sp-${i}" aria-hidden="true"></canvas></div></div>`).join('');
  S.bi.mode='mois';S.bi.mois=ref;let det='';try{det=vBilan(true)}catch(e){det=''}
  const nAct=rows.filter(r=>r.actif).length;
  afterHooks.push(()=>drawPoint(rows,C));
  return head+dbBanner()+`<p class="pt-read">${ptReading(x,C)}</p>`+hero+
    `<div class="pt-charts"><div class="card"><div style="padding:16px 18px 0"><h2 class="h2s" style="margin:0">Recettes, dépenses et résultat sur 13 mois</h2></div><div class="chartbox"><canvas id="pt-c1"></canvas></div></div>
     <div class="card"><div style="padding:16px 18px 0"><h2 class="h2s" style="margin:0">Occupation des salles</h2></div><div class="chartbox"><canvas id="pt-c2"></canvas></div></div></div>`+
    `<h2 class="h2s pt-h">Dynamique du projet</h2><div class="pt-dyns">${mix}${recr}${dev}</div>`+
    `<h2 class="h2s pt-h">Indicateurs comparés</h2><div class="pt-grid">${cards}</div>`+
    (det?`<details class="pt-det"><summary>Détail ${de}${mLong(ref)} : salles, recettes, dépenses, comptabilité</summary><div class="pt-detin">${det}</div></details>`:'')+
    `<p class="muted" style="font-size:12px;line-height:1.5;margin-top:22px">Les mois sans activité enregistrée (avant l'ouverture) sont exclus des moyennes et des comparaisons${nAct<13?' : la comparaison avec l\'an dernier restera vide tant que Celene a moins d\'un an':''}. Recettes calculées à partir du planning, des tarifs et des honoraires saisis ; chiffres comptables issus du dernier export Pennylane importé.</p>`;
}
async function drawPoint(rows,C){
  const c1=document.getElementById('pt-c1');if(!c1)return;
  try{if(!window.Chart){chartJs=chartJs||loadScript('https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js');await chartJs}}catch(e){c1.parentNode.innerHTML='<div class="muted" style="padding:20px">Graphiques indisponibles.</div>';return}
  if(!document.body.contains(c1))return;
  Chart.defaults.font.family="'DM Sans',sans-serif";Chart.defaults.color='#7c776b';
  (window._ptc||[]).forEach(c=>{try{c.destroy()}catch(e){}});window._ptc=[];
  const labels=rows.map(r=>mLabel(r.m,true));const A=r=>r.actif;
  const money=v=>(Math.abs(v)>=1000?Math.round(v/1000)+' k':v)+' €';
  window._ptc.push(new Chart(c1,{data:{labels,datasets:[
    {type:'bar',label:'Recettes',data:rows.map(r=>A(r)?Math.round(r.t.total):null),backgroundColor:rows.map((r,i)=>i===12?'#1d1d1b':'#a59f8b'),borderRadius:6,maxBarThickness:26},
    {type:'bar',label:'Dépenses',data:rows.map(r=>A(r)?Math.round(r.dp.total):null),backgroundColor:'#ceccc3',borderRadius:6,maxBarThickness:26},
    {type:'line',label:'Résultat de gestion',data:rows.map(r=>A(r)?Math.round(r.net):null),borderColor:'#ffbaa1',backgroundColor:'#ffbaa1',borderWidth:2.5,pointRadius:3,tension:.3,spanGaps:false}]},
    options:{maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{position:'bottom',labels:{boxWidth:10,boxHeight:10,usePointStyle:true}},tooltip:{callbacks:{label:c=>c.dataset.label+' : '+eur(c.parsed.y)}}},scales:{x:{grid:{display:false}},y:{grid:{color:'#f4eee6'},ticks:{callback:money}}}}}));
  const occ=rows.map(r=>A(r)&&isFinite(r.oc.rate)?Math.round(r.oc.rate*100):null);const okv=occ.filter(v=>v!=null);const avg=okv.length?Math.round(okv.reduce((a,b)=>a+b,0)/okv.length):null;
  const c2=document.getElementById('pt-c2');
  if(c2)window._ptc.push(new Chart(c2,{type:'line',data:{labels,datasets:[
    {label:'Occupation',data:occ,borderColor:'#1d1d1b',backgroundColor:'rgba(152,167,179,.18)',fill:true,borderWidth:2.5,pointRadius:rows.map((r,i)=>i===12?5:2.5),pointBackgroundColor:rows.map((r,i)=>i===12?'#ffbaa1':'#1d1d1b'),tension:.3},
    {label:'Moyenne de la période',data:labels.map(()=>avg),borderColor:'#98a7b3',borderDash:[5,4],borderWidth:1.5,pointRadius:0}]},
    options:{maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{position:'bottom',labels:{boxWidth:10,boxHeight:10,usePointStyle:true}},tooltip:{callbacks:{label:c=>c.dataset.label+' : '+(c.parsed.y==null?'—':c.parsed.y+' %')}}},scales:{x:{grid:{display:false}},y:{min:0,max:100,grid:{color:'#f4eee6'},ticks:{callback:v=>v+' %'}}}}}));
  C.forEach((c,i)=>{const el=document.getElementById('pt-sp-'+i);if(!el)return;
    window._ptc.push(new Chart(el,{type:'line',data:{labels,datasets:[{data:c.serie,borderColor:'#1d1d1b',borderWidth:1.6,pointRadius:c.serie.map((v,j)=>j===12&&v!=null?3:0),pointBackgroundColor:'#ffbaa1',tension:0,spanGaps:false}]},
      options:{maintainAspectRatio:false,animation:false,events:[],layout:{padding:4},plugins:{legend:{display:false},tooltip:{enabled:false}},scales:{x:{display:false},y:{display:false}}}}))});
}
function ptText(){const L=S.pt.last;if(!L)return'';const ref=L.ref.m;
  const team=ptTeam(),pp=ptPipe();
  const lines=[`Point Celene — ${mLong(ref)}`,'',ptReading(L.ref,L.C).replace(/<[^>]+>/g,''),'',`Équipe soignante : ${team.length} praticien·ne·s actives`,`Recrutement en cours : ${pp.contact+pp.process+pp.envoi} profils (dont ${pp.envoi} contrat${pp.envoi>1?'s':''} à envoyer)`,''];
  L.C.forEach(c=>lines.push(`${c.M.l} : ${c.v==null?'—':c.M.fmt(c.v)} (vs moyenne ${c.dA.txt} · vs ${mLong(addMonth(ref,-12))} ${c.dN.txt})`));
  return lines.join('\n');}

if(typeof scheduleRender==='function')scheduleRender();
document.addEventListener('click',async e=>{const md=e.target.closest&&e.target.closest('[data-ptmode]');if(md){S.pt=S.pt||{};S.pt.mode=md.dataset.ptmode;render();return}
  const b=e.target.closest&&e.target.closest('[data-act^="pt-"]');if(!b||b.disabled)return;const act=b.dataset.act;S.pt=S.pt||{};
  if(act==='pt-prev'||act==='pt-next'){const st=S.pt.mode==='annee'?12:1;let m=addMonth(S.pt.mois,(act==='pt-prev'?-1:1)*st);if(m>curMonth())m=curMonth();S.pt.mois=m;render()}
  else if(act==='pt-copy'){try{await navigator.clipboard.writeText(ptText());toast('Résumé copié : collez-le dans un mail ou un message.')}catch(err){toast('Copie refusée par le navigateur.',1)}}
  else if(act==='pt-print')window.print();});
