// Sekcja „Przebieg zlecenia” na dole karty zamówienia (etap C, 22.12.2026): 10 kroków z terminami, materiały (zamówione / w drodze / na miejscu),
// produkcja (cięcie, oklejanie, lakiernia, skręcanie), dostawy z maili, pytania z umowy, montaż. Dane: backend/api/przebieg.php.
(function(){
const oid = Number(new URLSearchParams(location.search).get('id')||0);
const box = document.getElementById('przebiegCard'); if(!oid || !box) return;
const E = v => String(v==null?'':v).replace(/[&<>"']/g, s=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[s]));
const DNI = ['nd','pn','wt','śr','cz','pt','sb'];
const kr = d => { if(!d) return ''; const x = new Date(String(d).slice(0,10)+'T12:00:00'); return DNI[x.getDay()]+' '+String(x.getDate()).padStart(2,'0')+'.'+String(x.getMonth()+1).padStart(2,'0'); };
const godz = d => d ? String(d).slice(8,10)+'.'+String(d).slice(5,7)+' '+String(d).slice(11,16) : '';
const KOL = {ok:'#2f9e5b', w_toku:'#3b82f6', due:'#e0a21b', late:'#d6402b', todo:'#6b7280', nd:'transparent'};
const OPIS = {ok:'zrobione', w_toku:'w toku', due:'termin w ciągu 7 dni', late:'spóźnione', todo:'jeszcze nie teraz'};
const API = 'przebieg.php';
let D = null, otwarte = {};
function blad(e){ let m=String(e&&e.message||e); try{ const j=JSON.parse(m); m=j.details||j.error||m; }catch(_){} return m; }
async function post(b){ return apiPost(API, b); }
// multipart (pliki z komputera) – ten sam token co apiPost
async function wyslijPliki(fd){
  const r = await fetch(API_BASE+API, {method:'POST', body:fd, headers: authHeaders()});
  const t = await r.text(); if(!r.ok) throw new Error(t||('HTTP '+r.status)); return JSON.parse(t);
}

const css = document.createElement('style');
css.textContent = `
#przebiegCard .pz-h{display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;margin-bottom:10px}
#przebiegCard .pz-h h3{margin:0}
#przebiegCard .pz-tag{font-size:12.5px;font-weight:600;border-radius:8px;padding:3px 9px;color:#fff}
#przebiegCard .pz-kroki{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:6px;margin-bottom:12px}
#przebiegCard .pz-k{border-radius:8px;padding:6px 8px;font-size:12.5px;line-height:1.3;border:1px solid var(--border);border-top:5px solid var(--k);background:var(--card)}
#przebiegCard .pz-k b{display:block;font-size:13px}
#przebiegCard .pz-k span{color:var(--muted)}
#przebiegCard .pz-k.nd{opacity:.45}
#przebiegCard .pz-bloki{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,460px),1fr));gap:12px}
#przebiegCard .pz-b{border:1px solid var(--border);border-radius:10px;padding:10px 12px;min-width:0}
#przebiegCard .pz-b.szer{grid-column:1/-1}
#przebiegCard .pz-b h4{margin:0 0 8px;font-size:14.5px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
#przebiegCard .pz-b h4 .pz-akc{margin-left:auto;display:flex;gap:6px;flex-wrap:wrap}
#przebiegCard table{border-collapse:collapse;width:100%;font-size:13px}
#przebiegCard th,#przebiegCard td{border-bottom:1px solid var(--border);padding:5px 6px;text-align:left;vertical-align:middle}
#przebiegCard th{color:var(--muted);font-weight:600;font-size:12px}
#przebiegCard .pz-sc{overflow-x:auto}
#przebiegCard select,#przebiegCard input[type=date],#przebiegCard input[type=text],#przebiegCard textarea{font:inherit;font-size:13px;padding:3px 6px;border-radius:6px;border:1px solid var(--border);background:var(--field);color:var(--text);max-width:100%}
#przebiegCard .pz-btn{font-size:12.5px;padding:4px 10px;border-radius:8px;cursor:pointer;border:1px solid var(--border);background:transparent;color:var(--text)}
#przebiegCard .pz-btn.g{background:var(--accent);color:var(--accent-contrast,#fff);border-color:var(--accent)}
#przebiegCard .pz-d{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:5px;vertical-align:-1px}
#przebiegCard .pz-m{color:var(--muted);font-size:12.5px}
#przebiegCard .pz-szkic{background:rgba(224,162,27,.10)}
#przebiegCard .pz-pyt{border-bottom:1px dashed var(--border);padding:6px 0}
#przebiegCard .pz-pyt:last-child{border-bottom:0}
#przebiegCard .pz-l{display:flex;justify-content:space-between;gap:10px;padding:4px 0;border-bottom:1px dashed var(--border);font-size:13px}
#przebiegCard .pz-l:last-child{border-bottom:0}
#przebiegCard .pz-form{display:none;margin:8px 0;padding:8px;border:1px dashed var(--border);border-radius:8px}
#przebiegCard .pz-form.on{display:block}
#przebiegCard .pz-err{color:#f87171;font-size:13px}
`;
document.head.appendChild(css);

const stanMat = m => {
  const s = m.stan_ef; const k = s==='dostarczone'||s==='z_magazynu' ? 'ok' : s==='potwierdzone' ? 'w_toku' : s==='zamowione' ? 'due' : 'todo';
  return '<span class="pz-d" style="background:'+KOL[k]+'"></span>';
};

function rysuj(){
  const z = D.zamowienie, K = D.kroki, S = D.slowniki;
  const nast = D.nastepny;
  const najg = ['late','due','w_toku'].find(s => Object.values(K).some(k=>k.stan===s)) || 'ok';
  let h = '<div class="pz-h"><h3>Przebieg zlecenia</h3>'
    + (nast ? '<span class="pz-tag" style="background:'+KOL[najg==='ok'?'w_toku':najg]+'">Następny krok: '+E(nast)+'</span>' : '<span class="pz-tag" style="background:'+KOL.ok+'">Wszystko zrobione</span>')
    + '<span class="pz-m">Montaż: <b>'+(z.montaz?kr(z.montaz):'brak daty')+'</b>'+(z.rozpisuje?' · rozpisuje: '+E(z.rozpisuje):'')+'</span>'
    + '<a class="pz-m" href="przebieg.html" style="margin-left:auto">Tablica wszystkich zleceń ›</a></div>';
  h += '<div class="pz-kroki">'+Object.entries(S.kroki).map(([k,[n,kto]])=>{ const s=K[k]||{stan:'todo'}; return '<div class="pz-k '+s.stan+'" style="--k:'+KOL[s.stan]+'" title="'+E(kto)+' – '+E(OPIS[s.stan]||'nie dotyczy')+'"><b>'+E(n)+'</b><span>'+(s.stan==='nd'?'nie dotyczy':(s.stan==='ok'?'✔ zrobione':(s.termin?(s.stan==='late'?'było do ':'do ')+kr(s.termin):OPIS[s.stan])))+'</span></div>'; }).join('')+'</div>';
  h += '<div class="pz-bloki">' + blokUstalenia() + blokMaterialy() + blokProdukcja() + blokPytania() + blokDostawy() + blokMontaz() + '</div>';
  h += '<div class="pz-err" id="pzErr"></div>';
  box.innerHTML = h;
}

function blokMaterialy(){
  const S = D.slowniki, M = D.materialy, szkic = M.filter(m=>Number(m.szkic));
  const ileOk = M.filter(m=>!Number(m.szkic) && ['dostarczone','z_magazynu'].includes(m.stan_ef)).length, ile = M.filter(m=>!Number(m.szkic)).length;
  let h = '<div class="pz-b szer"><h4>Materiały'+(ile?' <span class="pz-m">'+ileOk+' z '+ile+' na miejscu</span>':'')
    + '<span class="pz-akc">'
    + (D.rozpiska_gotowa ? '<span class="pz-m">✔ rozpiska gotowa ('+E(D.rozpiska_kto||'')+', '+godz(D.rozpiska_gotowa)+')</span><button class="pz-btn" data-a="rozpiska0">Cofnij</button>'
                         : '<button class="pz-btn g" data-a="rozpiska1" title="Lista kompletna – pozycje idą do zamówienia (Dominika)">Rozpiska gotowa</button>')
    + '<button class="pz-btn g" data-a="form" data-f="pzWczytaj">Wgraj plik z Corpusa</button><button class="pz-btn" data-a="form" data-f="pzDodaj">+ Pozycja</button></span></h4>';
  h += '<div class="pz-form'+(otwarte.pzDodaj?' on':'')+'" id="pzDodaj"><input type="text" id="pzNazwa" placeholder="Nazwa (np. Płyta Egger W1000 18 mm)" style="width:min(100%,320px)"> '
    + '<select id="pzRodzaj">'+Object.entries(S.rodzaje).map(([k,v])=>'<option value="'+k+'">'+E(v)+'</option>').join('')+'</select> '
    + '<input type="text" id="pzIlosc" placeholder="Ilość" style="width:90px"> <input type="text" id="pzDostawca" placeholder="Dostawca" style="width:140px"> <button class="pz-btn g" data-a="dodaj">Dodaj</button></div>';
  h += '<div class="pz-form'+(otwarte.pzWczytaj?' on':'')+'" id="pzWczytaj"><div class="pz-m" style="margin-bottom:6px">Wybierz plik(i) z Corpusa z komputera (raport okuć, lista formatek – Excel .xls/.xlsx, CSV, PDF) albo wklej listę. AI zsumuje formatki do listy zamówień (płyty w arkuszach, obrzeża, okucia, fronty). Pozycje, które już są na liście (np. z maila do zamowienia@), nie zostaną zdublowane.</div>'
    + '<div style="margin-bottom:6px"><input type="file" id="pzNowe" multiple accept=".xls,.xlsx,.xml,.csv,.pdf,.txt"></div>'
    + (D.pliki.length ? '<div class="pz-m">…albo wybierz plik już wgrany do zlecenia:</div>' : '')
    + '<div style="max-height:150px;overflow:auto;margin-bottom:6px">'+D.pliki.map(f=>'<label style="display:block;font-size:13px"><input type="checkbox" class="pzPlik" value="'+f.id+'"> '+E(f.nazwa)+' <span class="pz-m">'+E(f.kiedy)+'</span></label>').join('')+'</div>'
    + '<textarea id="pzTekst" rows="3" style="width:100%" placeholder="…albo wklej rozpiskę"></textarea><label class="pz-m" style="display:block;margin-top:4px"><input type="checkbox" id="pzZastap"> Zastąp poprzednio wczytaną rozpiskę (pozycje jeszcze niezamówione) – gdy wgrywasz poprawiony plik</label><div style="margin-top:6px"><button class="pz-btn g" data-a="wczytaj">Wgraj i wczytaj</button> <span class="pz-m" id="pzWczInfo"></span></div></div>';
  if(szkic.length) h += '<div class="pz-szkic" style="padding:6px 8px;border-radius:8px;margin-bottom:6px;font-size:13px">Szkic AI z umowy ('+szkic.length+' poz.) – do sprawdzenia przez technologa. <button class="pz-btn" data-a="szkicok">Zatwierdź szkic jako listę</button></div>';
  if(!M.length) return h + '<div class="pz-m">Brak listy materiałów. Technolog: „Wczytaj rozpiskę (AI)” z pliku Corpusa albo „+ Pozycja”.</div></div>';
  h += '<div class="pz-sc"><table><thead><tr><th>Pozycja</th><th>Ilość</th><th>Dostawca</th><th>Stan</th><th>Termin dostawy</th><th>Mail</th><th></th></tr></thead><tbody>';
  for(const m of M){
    h += '<tr class="'+(Number(m.szkic)?'pz-szkic':'')+'"><td>'+stanMat(m)+'<b>'+E(m.nazwa)+'</b> <span class="pz-m">'+E(S.rodzaje[m.rodzaj]||'')+(m.uwagi?' · '+E(m.uwagi):'')+'</span></td>'
      + '<td>'+E(m.ilosc||'')+'</td><td><input type="text" value="'+E(m.dostawca||'')+'" data-m="'+m.id+'" data-p="dostawca" style="width:120px"></td>'
      + '<td><select data-m="'+m.id+'" data-p="stan">'+Object.entries(S.stany).map(([k,v])=>'<option value="'+k+'"'+(k===m.stan?' selected':'')+'>'+E(v)+'</option>').join('')+'</select>'+(m.stan_ef!==m.stan?' <span class="pz-m">mail: '+E(S.stany[m.stan_ef]||m.stan_ef)+'</span>':'')+'</td>'
      + '<td><input type="date" value="'+E(m.termin||'')+'" data-m="'+m.id+'" data-p="termin">'+(!m.termin&&m.dostawa_termin?' <span class="pz-m">'+kr(m.dostawa_termin)+'</span>':'')+'</td>'
      + '<td class="pz-m">'+(m.dostawa_id?'✉ '+E((m.dostawa_dostawca||'').replace(/\s*<.*$/,'').slice(0,30)):'—')+'</td>'
      + '<td><button class="pz-btn" data-a="usun" data-id="'+m.id+'" title="Usuń pozycję">✕</button></td></tr>';
  }
  return h + '</tbody></table></div></div>';
}

function blokProdukcja(){
  const K = D.kroki, kol = s => D.kolejka.find(k=>k.stanowisko===s);
  const wiersz = (n, k, opis) => '<div class="pz-l"><span><span class="pz-d" style="background:'+KOL[(K[k]||{}).stan||'todo']+'"></span><b>'+n+'</b></span><span>'+opis+'</span></div>';
  const kolOpis = s => { const k = kol(s); if(!k) return '<span class="pz-m">nie ma w kolejce</span> <button class="pz-btn" data-a="kolejka" data-s="'+s+'">Dodaj do kolejki</button>';
    return ({czeka:'w kolejce', w_toku:'w toku od '+godz(k.start_at), skonczone:'skończone '+godz(k.koniec_at), problem:'⚠ problem: '+E(k.problem||'')}[k.stan]||k.stan)
      + (k.etap&&s==='lakiernia'?' · etap: <b>'+E(D.slowniki.etapy_lakier[k.etap]||k.etap)+'</b>'+(k.schnie_do&&new Date(k.schnie_do.replace(' ','T'))>new Date()?' (schnie do '+godz(k.schnie_do)+')':''):'')
      + (k.osoby?' <span class="pz-m">('+E(k.osoby)+')</span>':''); };
  let h = '<div class="pz-b"><h4>Produkcja</h4>';
  h += wiersz('Cięcie CNC', 'ciecie', (K.ciecie.stan==='ok'?'✔ pocięte':kolOpis('cnc'))+' · plan: <input type="date" value="'+E(D.ciecie_plan||'')+'" data-z="ciecie_plan" title="Planowany dzień cięcia (z pliku Bartka)">');
  h += wiersz('Oklejanie', 'oklejanie', K.oklejanie.stan==='ok'?'✔ oklejone'+(kol('oklejarka')&&kol('oklejarka').koniec_at?' '+godz(kol('oklejarka').koniec_at):''):kolOpis('oklejarka'));
  h += wiersz('Lakiernia (fronty)', 'lakiernia', '<label class="pz-m"><input type="checkbox" data-z="lakier"'+(D.lakier?' checked':'')+'> lakierowane</label> <label class="pz-m"><input type="checkbox" data-z="polysk"'+(D.polysk?' checked':'')+'> połysk</label>'+(D.lakier?' · '+kolOpis('lakiernia'):''));
  h += wiersz('Skręcanie', 'skrecanie', K.skrecanie.stan==='ok'?'✔ gotowe':'<span class="pz-m">odhacz „Zamontowane na warsztacie” w Etapach produkcji</span>');
  return h + '<div class="pz-m" style="margin-top:6px">Oklejanie i lakiernię zaznaczają pracownicy na ekranie przy maszynie; kolejność ustala Daniel w „Przebieg zleceń”.</div></div>';
}

function blokUstalenia(){
  const U = D.ustalenia || [], ZR = {claude:'sesja Claude', whatsapp:'WhatsApp', poczta:'mail', panel:'panel', czat_ai:'czat AI', sesja:'Claude'};
  let h = '<div class="pz-b"><h4>Ustalenia zlecenia</h4><div class="pz-m" style="margin-bottom:6px">Co ustalono w tym zleceniu: braki, gdzie co jest, kto i kiedy coś dowiezie lub zamontuje. Wpisuje Daniel, biuro albo AI (z WhatsAppa, maili i sesji Claude).</div>';
  if(!U.length) h += '<div class="pz-m">Jeszcze nic.</div>';
  for(const u of U) h += '<div class="pz-pyt"'+(Number(u.nieaktualne)?' style="opacity:.5"':'')+'><div'+(Number(u.nieaktualne)?' style="text-decoration:line-through"':'')+'>'+E(u.tresc)+'</div><div class="pz-m">'+E(u.autor||'')+' · '+E(u.kiedy)+(ZR[u.zrodlo]?' · '+ZR[u.zrodlo]:'')
    + (Number(u.nieaktualne)?' · nieaktualne'+(u.nieaktualne_kto?' ('+E(u.nieaktualne_kto)+')':''):' · <a href="#" data-a="ustnie" data-id="'+u.id+'">nieaktualne</a>')+'</div></div>';
  h += '<div style="display:flex;gap:6px;margin-top:8px"><input type="text" id="pzNoweUst" placeholder="np. Cokoły znalazły się na lakierni – Wojtek zamontuje 29.12" style="flex:1"><button class="pz-btn" data-a="ustdodaj">Dodaj</button></div>';
  return h + '</div>';
}
function blokPytania(){
  const P = D.pytania, A = D.analiza;
  let h = '<div class="pz-b"><h4>Ustalenia z umowy<span class="pz-akc"><button class="pz-btn" data-a="analiza" title="Claude czyta umowę, specyfikację i rysunki: pytania do podpisującego, co klient ma dosłać, szkic materiałów">'+(A?'Przeanalizuj ponownie':'Analizuj umowę (AI)')+'</button></span></h4>';
  if(A) h += '<div class="pz-m" style="margin-bottom:6px">'+(A.stan==='blad'?'⚠ Analiza nieudana: '+E(A.blad):E(A.podsumowanie||''))+' <i>('+E(A.kiedy)+')</i></div>';
  else h += '<div class="pz-m" style="margin-bottom:6px">'+(D.pliki_umowy.length?'Umowa jest w plikach – AI przeczyta ją sama po wgraniu nowych plików albo po kliknięciu przycisku.':'Brak plików umowy (nazwa z „umowa”, „specyfikacja” lub „rys”).')+'</div>';
  for(const p of P){
    h += '<div class="pz-pyt"><div>'+(p.rodzaj==='klient'?'<b>Klient ma dosłać:</b> ':'')+E(p.tresc)+'</div>';
    if(p.stan==='otwarte') h += '<div style="display:flex;gap:6px;margin-top:4px;flex-wrap:wrap"><input type="text" id="pzOdp'+p.id+'" placeholder="Odpowiedź'+(p.do_kogo?' ('+E(p.do_kogo)+')':'')+'" style="flex:1;min-width:160px"><button class="pz-btn g" data-a="odp" data-id="'+p.id+'">Zapisz</button><button class="pz-btn" data-a="zbedne" data-id="'+p.id+'" title="Pytanie niepotrzebne">Zbędne</button></div>';
    else h += '<div class="pz-m">'+(p.stan==='zbedne'?'oznaczone jako zbędne':'→ <b style="color:var(--text)">'+E(p.odpowiedz)+'</b>')+' · '+E(p.odp_kto||'')+'</div>';
    h += '</div>';
  }
  h += '<div style="display:flex;gap:6px;margin-top:8px"><input type="text" id="pzNowePyt" placeholder="Dodaj pytanie lub rzecz do dosłania…" style="flex:1"><button class="pz-btn" data-a="pytdodaj">Dodaj</button></div>';
  return h + '</div>';
}

function blokDostawy(){
  const D2 = D.dostawy; if(!D2.length) return '<div class="pz-b"><h4>Dostawy z maili</h4><div class="pz-m">Brak maili o dostawach przypisanych do tego zlecenia.</div></div>';
  const powiazane = new Set(D.materialy.map(m=>Number(m.dostawa_id)).filter(Boolean));
  const ST = {zamowione:'due', potwierdzone:'w_toku', dostarczone:'ok'};
  let h = '<div class="pz-b"><h4>Dostawy z maili <span class="pz-m">'+D2.length+'</span></h4><div style="max-height:260px;overflow:auto">';
  for(const d of D2){
    h += '<div class="pz-l"><span><span class="pz-d" style="background:'+KOL[ST[d.status]||'todo']+'"></span>'+E(d.co||'(bez opisu)')+' <span class="pz-m">· '+E(d.dostawca||'')+(d.termin_dostawy?' · termin '+kr(d.termin_dostawy):'')+' · '+E(d.status)+'</span></span>'
      + (powiazane.has(Number(d.id)) ? '<span class="pz-m">✔ przy pozycji</span>' : (D.materialy.length ? '<select data-dost="'+d.id+'" title="Przypnij mail do pozycji materiałów"><option value="">przypnij do…</option>'+D.materialy.filter(m=>!m.dostawa_id).map(m=>'<option value="'+m.id+'">'+E(m.nazwa.slice(0,40))+'</option>').join('')+'</select>' : ''))+'</div>';
  }
  return h + '</div></div>';
}

function blokMontaz(){
  const TR = {install:'Montaż', workshop:'Stolarnia', custom:'Inne'};
  let h = '<div class="pz-b"><h4>Grafik, raporty, poprawki</h4>';
  const g = D.grafik.filter(x=>TR[x.tryb]);
  h += g.length ? g.slice(-10).map(x=>'<div class="pz-l"><span><b>'+kr(x.data)+'</b> '+E(TR[x.tryb])+'</span><span class="pz-m">'+E(x.osoby.map(o=>o.split(' ')[0]).join(', '))+'</span></div>').join('') : '<div class="pz-m">Nikt nie jest jeszcze zaplanowany w grafiku.</div>';
  if(D.raporty.length) h += '<div style="margin-top:8px"><b style="font-size:13px">Raporty z WhatsApp</b>'+D.raporty.map(r=>'<div class="pz-l"><span>'+kr(r.dzien)+' · '+E(r.autor||'')+': '+E(r.podsumowanie||'')+'</span><span>'+(r.postep!=null?E(r.postep)+'%':'')+'</span></div>').join('')+'</div>';
  if(D.do_dorobienia.length) h += '<div style="margin-top:8px"><b style="font-size:13px">Do dorobienia</b>'+D.do_dorobienia.map(r=>'<div class="pz-l"><span>'+(Number(r.pilne)?'⚠ ':'')+E(r.co)+(r.ilosc?' – '+E(r.ilosc):'')+'</span><span class="pz-m">'+E(r.stan)+'</span></div>').join('')+'</div>';
  return h + '</div>';
}

async function laduj(){
  try{ D = await apiGet(API+'?akcja=zlecenie&id='+oid); box.style.display=''; rysuj(); if(location.hash==='#przebieg' && !laduj.raz){ laduj.raz=1; box.scrollIntoView({behavior:'smooth'}); } }
  catch(e){ const m = blad(e); if(/forbidden|unauthorized|403|401/i.test(m)) box.style.display='none'; else box.innerHTML='<h3>Przebieg zlecenia</h3><div class="pz-err">'+E(m)+'</div>'; }
}
async function rob(f, el){
  const err = document.getElementById('pzErr'); if(err) err.textContent='';
  if(el) el.disabled = true;
  try{ await f(); await laduj(); }catch(e){ const er=document.getElementById('pzErr'); if(er) er.textContent = blad(e); if(el) el.disabled=false; }
}
box.addEventListener('click', e=>{
  const b = e.target.closest('[data-a]'); if(!b) return; const a = b.dataset.a;
  if(a==='form'){ otwarte[b.dataset.f] = !otwarte[b.dataset.f]; document.getElementById(b.dataset.f).classList.toggle('on'); return; }
  if(a==='dodaj') return rob(()=>post({akcja:'material_zapisz', order_id:oid, nazwa:document.getElementById('pzNazwa').value, rodzaj:document.getElementById('pzRodzaj').value, ilosc:document.getElementById('pzIlosc').value, dostawca:document.getElementById('pzDostawca').value}), b);
  if(a==='usun'){ if(!confirm('Usunąć tę pozycję?')) return; return rob(()=>post({akcja:'material_usun', id:Number(b.dataset.id)}), b); }
  if(a==='szkicok') return rob(()=>post({akcja:'szkic_zatwierdz', order_id:oid}), b);
  if(a==='rozpiska1'){ if(!confirm('Rozpiska gotowa? Lista materiałów trafi do zamówienia (Dominika), a szkic AI zostanie zatwierdzony.')) return; return rob(()=>post({akcja:'rozpiska_gotowa', order_id:oid, tak:1}), b); }
  if(a==='rozpiska0') return rob(()=>post({akcja:'rozpiska_gotowa', order_id:oid, tak:0}), b);
  if(a==='wczytaj'){ const pliki=[...box.querySelectorAll('.pzPlik:checked')].map(x=>Number(x.value)); document.getElementById('pzWczInfo').textContent='AI czyta rozpiskę – to potrwa do 1–2 minut…'; otwarte.pzWczytaj=false;
    const fd=new FormData(); fd.append('akcja','wgraj_rozpiske'); fd.append('order_id',oid); fd.append('pliki',pliki.join(',')); fd.append('tekst',document.getElementById('pzTekst').value); if(document.getElementById('pzZastap').checked) fd.append('zastap','1');
    const nowe=document.getElementById('pzNowe').files; for(const f of nowe) fd.append('nowe[]',f,f.name);
    if(!nowe.length && !pliki.length && !document.getElementById('pzTekst').value.trim()){ document.getElementById('pzWczInfo').textContent='Wybierz plik albo wklej listę.'; otwarte.pzWczytaj=true; return; }
    return rob(()=>wyslijPliki(fd), b); }
  if(a==='analiza'){ b.textContent='AI czyta umowę (1–2 min)…'; return rob(()=>post({akcja:'analizuj_umowe', order_id:oid}), b); }
  if(a==='odp') return rob(()=>post({akcja:'pytanie_odpowiedz', id:Number(b.dataset.id), odpowiedz:document.getElementById('pzOdp'+b.dataset.id).value}), b);
  if(a==='zbedne') return rob(()=>post({akcja:'pytanie_odpowiedz', id:Number(b.dataset.id), zbedne:1}), b);
  if(a==='ustdodaj') return rob(()=>post({akcja:'ustalenie_dodaj', order_id:oid, tresc:document.getElementById('pzNoweUst').value}), b);
  if(a==='ustnie'){ e.preventDefault(); return rob(()=>post({akcja:'ustalenie_nieaktualne', id:Number(b.dataset.id)}), b); }
  if(a==='pytdodaj') return rob(()=>post({akcja:'pytanie_dodaj', order_id:oid, tresc:document.getElementById('pzNowePyt').value}), b);
  if(a==='kolejka') return rob(()=>post({akcja:'kolejka_dodaj', order_id:oid, stanowisko:b.dataset.s}), b);
});
box.addEventListener('change', e=>{
  const t = e.target;
  if(t.dataset.m) return rob(()=>post({akcja:'material_zapisz', id:Number(t.dataset.m), [t.dataset.p]:t.value}));
  if(t.dataset.dost && t.value) return rob(()=>post({akcja:'material_zapisz', id:Number(t.value), dostawa_id:Number(t.dataset.dost)}));
  if(t.dataset.z==='ciecie_plan') return rob(()=>post({akcja:'zlecenie_ustaw', order_id:oid, ciecie_plan:t.value}));
  if(t.dataset.z==='lakier' || t.dataset.z==='polysk') return rob(()=>post({akcja:'zlecenie_ustaw', order_id:oid, [t.dataset.z]:t.checked?1:0}));
});
laduj();
})();
