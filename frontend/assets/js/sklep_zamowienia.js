// Wspólny skrypt zakładek sklepów (FRONTYPAX, ZBUDUJMEBEL) – sklep z <body data-sklep="…">
const SKLEP = document.body.dataset.sklep || 'frontypax';
const $ = id => document.getElementById(id);
const esc = v => String(v==null?'':v).replace(/[&<>"']/g, s=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[s]));
const zl = v => Number(v||0).toLocaleString('pl-PL',{minimumFractionDigits:2,maximumFractionDigits:2}) + ' zł';
const KOLORY = {pending:'#6b7280','on-hold':'#d97706',processing:'#2563eb',completed:'#16a34a',cancelled:'#7f1d1d',refunded:'#7c3aed',failed:'#b91c1c','checkout-draft':'#4b5563'};
const KOLEJNOSC = ['processing','on-hold','pending','completed','cancelled','refunded','failed'];
let cur = 'processing', STATUSY = {}, ETAPY = {}, strona = 1, detail = null;
const zazn = new Set();
// kolory etapów (jak etapy w „Zamówieniach aktualnych” – zaznaczony świeci kolorem)
const KOLOR_ETAPU = {zamowiono:'#6366f1',w_stolarni:'#0ea5e9',rozkroj:'#14b8a6',rozkroj_cnc:'#14b8a6',pociete:'#22c55e',pociete_frez:'#22c55e',oklejone:'#84cc16',lakiernia:'#a855f7',pomalowane:'#d946ef',otwory:'#eab308',do_pakowania:'#f59e0b',spakowane:'#f97316',kurier:'#ef4444',wyslane:'#16a34a',cnc:'#eab308',okucia:'#f59e0b'};
const SKROT = {plyta:'płyta', lakier:'lakier', mebel:'mebel'};
function ikony(grupa, zrobione, duze){
  const def = (ETAPY[grupa]||{}).etapy || {};
  return Object.keys(def).map((k,i)=>{ const on = (zrobione||[]).includes(k); return '<span class="fx-e'+(on?' on':'')+'" style="'+(on?'background:'+KOLOR_ETAPU[k]:'')+'" title="'+(i+1)+'. '+esc(def[k])+(on?' – zrobione':'')+'">'+(i+1)+'</span>'; }).join('');
}
function produkcja(r){
  const grupy = (r.grupy && r.grupy.length) ? r.grupy : [Object.keys(ETAPY)[0] || 'plyta'];
  return grupy.map(g=>'<div class="fx-etapy"><span class="g">'+esc(SKROT[g]||g)+'</span>'+ikony(g, (r.etapy||{})[g])+'</div>').join('');
}
// ── terminy wysyłki (2026-12-09, decyzja Kamila): wysyłka najpóźniej X dni roboczych od dnia zamówienia,
// pakowanie i zamówienie kuriera 3 dni robocze wcześniej. Dni robocze = bez sobót, niedziel i świąt w Polsce.
const TERMINY = {frontypax:{wysylka:14, wczesniej:3}, zbudujmebel:{wysylka:21, wczesniej:3}};
const ZAKONCZONE_ST = ['completed','cancelled','refunded','failed','trash','checkout-draft'];
const _swieta = {};
function swieta(rok){
  if (_swieta[rok]) return _swieta[rok];
  // Wielkanoc (algorytm Meeusa/Jonesa/Butchera)
  const a=rok%19, b=Math.floor(rok/100), c=rok%100, d=Math.floor(b/4), e=b%4, f=Math.floor((b+8)/25), g=Math.floor((b-f+1)/3),
        h=(19*a+b-d-g+15)%30, i=Math.floor(c/4), k=c%4, l=(32+2*e+2*i-h-k)%7, m=Math.floor((a+11*h+22*l)/451),
        mies=Math.floor((h+l-7*m+114)/31), dz=((h+l-7*m+114)%31)+1;
  const wlk = new Date(rok, mies-1, dz), plus = n => { const x = new Date(wlk); x.setDate(x.getDate()+n); return x; };
  const kl = x => x.getFullYear()+'-'+String(x.getMonth()+1).padStart(2,'0')+'-'+String(x.getDate()).padStart(2,'0');
  const zb = new Set(['01-01','01-06','05-01','05-03','08-15','11-01','11-11','12-24','12-25','12-26'].map(x=>rok+'-'+x));
  [plus(1), plus(60)].forEach(x=>zb.add(kl(x)));   // Poniedziałek Wielkanocny, Boże Ciało
  return _swieta[rok] = zb;
}
function roboczy(x){ const dzien = x.getDay(); if (dzien===0 || dzien===6) return false; const kl = x.getFullYear()+'-'+String(x.getMonth()+1).padStart(2,'0')+'-'+String(x.getDate()).padStart(2,'0'); return !swieta(x.getFullYear()).has(kl); }
function przesunRobocze(x, n){ const d = new Date(x); const krok = n < 0 ? -1 : 1; let ile = Math.abs(n); while (ile > 0){ d.setDate(d.getDate()+krok); if (roboczy(d)) ile--; } return d; }
function terminy(dataZam){
  const t = TERMINY[SKLEP]; if (!t || !dataZam) return null;
  const m = String(dataZam).match(/^(\d{4})-(\d{2})-(\d{2})/); if (!m) return null;
  const wysylka = przesunRobocze(new Date(+m[1], +m[2]-1, +m[3]), t.wysylka);
  return {wysylka, pakowanie: przesunRobocze(wysylka, -t.wczesniej)};
}
const DNI_KR = ['nd','pn','wt','śr','cz','pt','sb'];
function dataKr(x){ return String(x.getDate()).padStart(2,'0')+'.'+String(x.getMonth()+1).padStart(2,'0')+' '+DNI_KR[x.getDay()]; }
function terminHtml(r, ktory){
  if (ZAKONCZONE_ST.includes(r.status)) return '<span class="fx-muted">—</span>';
  const t = terminy(r.data); if (!t) return '';
  const x = t[ktory], dzis = new Date(); dzis.setHours(0,0,0,0);
  const po = x < dzis, kolor = ktory === 'wysylka' ? '#dc2626' : '#16a34a';
  return '<span class="fx-termin" style="color:'+kolor+';font-weight:700;white-space:nowrap" title="'+(ktory==='wysylka'?'Ostatni dzień wysyłki: '+TERMINY[SKLEP].wysylka+' dni roboczych od zamówienia':'Pakowanie i zamówienie kuriera: '+TERMINY[SKLEP].wczesniej+' dni robocze przed terminem wysyłki')+'">'
    + dataKr(x) + (po ? '<br><small style="font-weight:600">po terminie</small>' : '') + '</span>';
}
function odswiezZazn(){
  $('bulk').classList.toggle('on', zazn.size>0);
  $('bulkN').textContent = 'Zaznaczono: '+zazn.size;
  $('bulkSt').innerHTML = Object.keys(STATUSY).filter(s=>s!=='trash').map(s=>'<option value="'+esc(s)+'">'+esc(STATUSY[s])+'</option>').join('');
}
const pill = s => '<span class="fx-pill" style="background:'+(KOLORY[s]||'#4b5563')+'">'+esc(STATUSY[s]||s)+'</span>';
const api = (akcja, par) => 'sklep_zamowienia.php?sklep='+SKLEP+'&action='+akcja+(par?'&'+par:'');
function blad(e){ let m = String(e&&e.message||e); try{ const j = JSON.parse(m); m = j.details || j.error || m; }catch(_){} return m==='forbidden' ? 'Brak dostępu do tej zakładki – nadaj go w Uprawnieniach grup.' : m; }
function showErr(e){ $('err').textContent = 'Błąd: ' + blad(e); }

async function loadList(){
  $('err').textContent='';
  const par = 'status='+encodeURIComponent(cur)+'&q='+encodeURIComponent($('q').value.trim())+'&od='+$('od').value+'&do='+$('do').value+'&strona='+strona;
  try{
    const r = await apiGet(api('list', par));
    STATUSY = r.statusy || {}; ETAPY = r.etapy_def || ETAPY;
    const c = r.liczniki || {}, wszystkie = Object.keys(c).filter(s=>s!=='trash').reduce((a,s)=>a+c[s],0);
    const zak = KOLEJNOSC.filter(s=>STATUSY[s] && (c[s]||['processing','on-hold','completed'].includes(s)))   // główne zakładki zawsze widoczne, także z 0 (2026-12-09)
      .map(s=>[s,STATUSY[s],c[s]||0])
      .concat(Object.keys(c).filter(s=>!KOLEJNOSC.includes(s) && s!=='trash').map(s=>[s,STATUSY[s]||s,c[s]]))
      .concat([['all','Wszystkie',wszystkie],['trash','Kosz',c.trash||0]]);
    $('tabs').innerHTML = zak.map(t=>'<button class="fx-tab'+(cur===t[0]?' on':'')+'" data-t="'+esc(t[0])+'">'+esc(t[1])+'<b>'+t[2]+'</b></button>').join('');
    $('tabs').querySelectorAll('[data-t]').forEach(b=>b.onclick=()=>{ cur=b.dataset.t; strona=1; loadList(); });
    $('syncInfo').textContent = r.ostatnia_synchronizacja ? 'Ostatnia synchronizacja ze sklepem: '+String(r.ostatnia_synchronizacja).replace('T',' ')+' (automatycznie co 10 minut, nowe zamówienia od razu)' : 'Jeszcze nie zsynchronizowano – kliknij „Odśwież ze sklepu”.';
    const items = r.items || [];
    const kosz = cur === 'trash';
    [...zazn].forEach(id=>{ if(!items.some(i=>String(i.wc_id)===String(id))) zazn.delete(id); }); odswiezZazn();
    if(!items.length){ $('listWrap').innerHTML='<div class="fx-empty">'+(kosz?'Kosz jest pusty. Zamówienia usunięte w panelu lub w sklepie trafiają tu na 30 dni.':'Brak zamówień w tym widoku.')+'</div>'; return; }
    const stron = Math.max(1, Math.ceil(r.razem / r.na_strone));
    $('listWrap').innerHTML = '<div style="overflow:auto"><table class="fx-table"><thead><tr>'+(kosz?'':'<th class="ck"><input type="checkbox" id="ckAll" title="Zaznacz wszystkie na tej stronie"></th>')+'<th>Numer</th><th>Data</th><th>Klient</th><th>Telefon</th><th>Dostawa</th><th>Płatność</th><th style="text-align:right">Wartość</th><th>Status</th><th title="Pakowanie i zamówienie kuriera">Pakowanie / kurier</th><th title="Ostatni dzień wysyłki">Wysyłka do</th><th>Produkcja</th></tr></thead><tbody>'
      + items.map(r=>'<tr data-id="'+r.wc_id+'">'+(kosz?'':'<td class="ck"><input type="checkbox" data-ck="'+r.wc_id+'"'+(zazn.has(String(r.wc_id))?' checked':'')+'></td>')+'<td class="fx-num">#'+esc(r.numer)+'</td><td>'+esc(r.data)+'</td><td><b>'+esc(r.klient)+'</b>'+(r.miasto?'<br><span class="fx-muted">'+esc(r.miasto)+'</span>':'')+'</td><td>'+esc(r.telefon)+'</td><td>'+esc(r.dostawa)+'</td><td>'+esc(r.platnosc)+'</td><td class="fx-kw">'+zl(r.wartosc)+'</td><td>'+(kosz?pill('trash')+(r.status_przed_koszem?'<br><span class="fx-muted">było: '+esc(STATUSY[r.status_przed_koszem]||r.status_przed_koszem)+'</span>':''):pill(r.status))+((r.przesylki||[]).length?'<div class="fx-muted" style="font-size:11.5px;margin-top:4px;white-space:nowrap" title="Numer nadania">📦 '+r.przesylki.map(x=>esc(x.numer)).join(', ')+'</div>':'')+'</td><td>'+terminHtml(r,'pakowanie')+'</td><td>'+terminHtml(r,'wysylka')+'</td><td>'+produkcja(r)+'</td></tr>').join('')
      + '</tbody></table></div>'
      + (stron > 1 ? '<div class="fx-pager"><button class="btn btn-ghost" id="prev"'+(strona<=1?' disabled':'')+'>‹ Poprzednie</button><span>Strona '+strona+' z '+stron+' ('+r.razem+' zamówień)</span><button class="btn btn-ghost" id="next"'+(strona>=stron?' disabled':'')+'>Następne ›</button></div>' : '');
    $('listWrap').querySelectorAll('tr[data-id]').forEach(tr=>tr.onclick=e=>{ if(e.target.closest('.ck')) return; openDetail(tr.dataset.id); });
    $('listWrap').querySelectorAll('[data-ck]').forEach(ck=>ck.onchange=()=>{ ck.checked ? zazn.add(ck.dataset.ck) : zazn.delete(ck.dataset.ck); odswiezZazn(); });
    if($('ckAll')) $('ckAll').onchange=()=>{ $('listWrap').querySelectorAll('[data-ck]').forEach(ck=>{ ck.checked=$('ckAll').checked; ck.checked ? zazn.add(ck.dataset.ck) : zazn.delete(ck.dataset.ck); }); odswiezZazn(); };
    if($('prev')) $('prev').onclick=()=>{ strona--; loadList(); };
    if($('next')) $('next').onclick=()=>{ strona++; loadList(); };
  }catch(e){ showErr(e); $('listWrap').innerHTML=''; }
}

async function openDetail(id){
  try{
    detail = await apiGet(api('get', 'id='+encodeURIComponent(id)));
    STATUSY = detail.statusy || STATUSY; ETAPY = detail.etapy_def || ETAPY;
    renderDetail();
    paczkiZaladuj(detail.item);
    zakupyZaladuj(detail.item);
    $('drawer').classList.add('open'); $('drawer').setAttribute('aria-hidden','false');
    history.replaceState(null,'','?id='+id);
  }catch(e){ showErr(e); }
}
function closeDetail(){ $('drawer').classList.remove('open'); $('drawer').setAttribute('aria-hidden','true'); history.replaceState(null,'',location.pathname); loadList(); }

// pliki produkcyjne pozycji (zbudujmebel, 2026-11-25): osobno CNC, rozkrój, wiercenie, instrukcja i pełna paczka –
// lista z API sklepu przez panel (sklep_paczka.php), dorysowywana po otwarciu zamówienia
const PACZKA_RODZAJE = [['cnc','Pliki CNC'],['rozkroj','Rozkrój (PDF)'],['wiercenie','Wiercenie – wielowrzecionowa (PDF)'],['instrukcja','Instrukcja montażu (PDF)'],['paczka','Pełna paczka (ZIP)']];
function paczkaUrl(z, item, rodzaj){ return API_BASE + 'sklep_paczka.php?sklep=' + SKLEP + '&id=' + z.wc_id + '&item=' + item + '&rodzaj=' + rodzaj + '&token=' + encodeURIComponent(localStorage.getItem('token')||''); }
function paczka(z, p){
  if (SKLEP !== 'zbudujmebel') return '';
  return '<div class="fx-paczki" data-item="'+esc(p.item_id)+'" style="margin-top:8px;font-size:13px"><span class="fx-muted">Sprawdzam pliki produkcyjne…</span></div>';
}
async function paczkiZaladuj(z){
  const boxy = document.querySelectorAll('.fx-paczki');
  if (!boxy.length) return;
  let poz = null;
  try { poz = (await apiGet('sklep_paczka.php?sklep=' + SKLEP + '&id=' + z.wc_id + '&lista=1')).pozycje || {}; }
  catch(e){
    const brak = String(e && e.message || '').includes('Pliku jeszcze nie ma');
    boxy.forEach(b=>{ b.innerHTML = '<span class="fx-muted">' + (brak ? 'Pliki produkcyjne powstaną automatycznie po opłaceniu zamówienia.' : 'Nie udało się pobrać listy plików ze sklepu – spróbuj później.') + '</span>'; });
    return;
  }
  boxy.forEach(b=>{
    const item = b.getAttribute('data-item');
    const pliki = poz[item] || [];
    if (!pliki.length){ b.innerHTML = '<span class="fx-muted">Pliki produkcyjne powstaną automatycznie po opłaceniu zamówienia.</span>'; return; }
    const jest = Object.fromEntries(pliki.map(f=>[f.rodzaj, f]));
    b.innerHTML = '<div style="display:flex;flex-wrap:wrap;gap:6px">' + PACZKA_RODZAJE.filter(([r])=>jest[r]).map(([r, nazwa])=>
      '<a class="btn" target="_blank" rel="noopener" href="' + esc(paczkaUrl(z, item, r)) + '" title="' + esc(jest[r].etykieta||nazwa) + '">' + esc(nazwa) + '</a>').join('') + '</div>';
  });
}
function adres(a){ return [a.firma, a.osoba, a.adres, [a.kod, a.miasto].filter(Boolean).join(' '), a.kraj && a.kraj!=='PL' ? a.kraj : ''].filter(Boolean).map(esc).join('<br>'); }

function renderDetail(){
  const z = detail.item, d = z.dane || {}, f = d.faktura || {}, w = d.wysylka || {};
  const poz = (d.pozycje||[]).map(p=>'<div class="fx-poz">'+(p.obraz?'<img src="'+esc(p.obraz)+'" alt="" loading="lazy">':'')+'<div class="t"><b>'+esc(p.ilosc)+' × '+esc(p.nazwa)+'</b>'
      + (p.meta&&p.meta.length ? '<dl>'+p.meta.map(m=>'<dt>'+esc(m.k)+'</dt><dd>'+esc(m.v)+'</dd>').join('')+'</dl>' : '') + paczka(z, p) + '</div><div class="kw">'+zl(p.wartosc)+'</div></div>').join('');
  const dost = (d.dostawa||[]).map(l=>'<div class="fx-sum"><span>Dostawa: '+esc(l.nazwa)+'</span><span>'+zl(l.wartosc)+'</span></div>').join('');
  const notatki = (detail.notatki||[]).map(n=>'<div class="fx-note'+(n.dla_klienta?' klient':'')+'"><small>'+esc(n.data||'')+(n.dla_klienta?' · wysłana do klienta':'')+(n.autor&&n.autor!=='system'?' · '+esc(n.autor):'')+'</small>'+esc(n.tresc)+'</div>').join('') || '<div class="fx-muted">Brak notatek.</div>';
  const hist = (detail.historia||[]).map(h=>'<div class="fx-note"><small>'+esc(h.data)+' · '+esc(h.user_name||'')+'</small>'+esc(h.akcja==='status'?'Status: '+h.opis:(h.akcja==='notatka'?'Notatka: '+h.opis:(h.akcja==='etap'?'Etap: '+h.opis:h.opis)))+'</div>').join('');
  const kosz = z.status === 'trash';
  const grupy = (z.grupy && z.grupy.length) ? z.grupy : [Object.keys(ETAPY)[0] || 'plyta'];
  const zrobione = detail.etapy || {};
  const etapyHtml = grupy.map(g=>{ const def = (ETAPY[g]||{}).etapy||{}; return '<div class="fx-sec"><h3>Etapy produkcji – '+esc((ETAPY[g]||{}).nazwa||g)+'</h3><div class="fx-stages">'
      + Object.keys(def).map((k,i)=>{ const e = (zrobione[g]||{})[k]; return '<button type="button" class="fx-stage'+(e?' on':'')+'" data-g="'+esc(g)+'" data-e="'+esc(k)+'" style="'+(e?'background:'+KOLOR_ETAPU[k]+'22;border-color:'+KOLOR_ETAPU[k]:'')+'"'+(kosz?' disabled':'')+'><span class="fx-e'+(e?' on':'')+'" style="'+(e?'background:'+KOLOR_ETAPU[k]:'')+'">'+(i+1)+'</span><span>'+esc(def[k])+(e?'<small>'+esc(e.kto||'')+' · '+esc(e.kiedy||'')+'</small>':'')+'</span></button>'; }).join('')
      + '</div></div>'; }).join('');
  const opcje = Object.keys(STATUSY).filter(s=>s!=='trash').map(s=>'<option value="'+esc(s)+'"'+(s===z.status?' selected':'')+'>'+esc(STATUSY[s])+'</option>').join('');
  $('panel').innerHTML =
    '<div class="fx-head"><h2>Zamówienie #'+esc(z.numer)+' '+pill(z.status)+'</h2><a class="btn btn-ghost" href="'+esc(detail.link_sklep)+'" target="_blank" rel="noopener">Otwórz w sklepie</a>'+(kosz?'<button class="btn" id="restBtn" type="button">Przywróć z kosza</button>':'<button class="btn btn-danger" id="delBtn" type="button">Usuń zamówienie</button>')+'<button class="btn btn-ghost" id="closeBtn" type="button">Zamknij</button></div>'
    + (kosz ? '<div class="fx-warn" style="margin-bottom:14px">Zamówienie jest w koszu (w sklepie i w panelu). Sklep usunie je na stałe po 30 dniach. Przywrócenie ustawi status sprzed usunięcia'+(z.status_przed_koszem?' („'+esc(STATUSY[z.status_przed_koszem]||z.status_przed_koszem)+'”)':'')+'.</div>' : '')
    + '<div class="fx-grid"><div>'
    +   '<div class="fx-sec"><h3>Pozycje</h3>'+(poz||'<div class="fx-muted">Brak pozycji.</div>')
    +     '<div style="margin-top:8px">'+dost+(d.rabat?'<div class="fx-sum"><span>Rabat</span><span>−'+zl(d.rabat)+'</span></div>':'')+'<div class="fx-sum big"><span>Razem</span><span>'+zl(z.wartosc)+'</span></div></div></div>'
    +   etapyHtml
    +   (d.uwagi_klienta ? '<div class="fx-sec"><h3>Uwagi klienta</h3><div style="white-space:pre-wrap">'+esc(d.uwagi_klienta)+'</div></div>' : '')
    +   '<div class="fx-sec"><h3>Wiadomości i komentarze</h3><div class="fx-msg">'
    +     '<div class="fx-actions"><textarea class="input" id="msgTxt" rows="3" placeholder="Wiadomość do klienta – dostanie ją mailem ze sklepu i zobaczy w swoim koncie"></textarea><button class="btn" id="msgBtn" type="button">Wyślij do klienta</button></div>'
    +     '<div class="fx-actions"><textarea class="input" id="noteTxt" rows="3" placeholder="Komentarz wewnętrzny – widoczny w panelu i w sklepie, klient go nie widzi"></textarea><button class="btn btn-ghost" id="noteBtn" type="button">Dodaj komentarz</button></div>'
    +   '</div></div>'
    +   '<div class="fx-sec"><h3>Historia w sklepie</h3>'+(detail.notatki_blad?'<div class="fx-warn">'+esc(detail.notatki_blad)+'</div>':'')+notatki+'</div>'
    + '</div><div>'
    +   (kosz ? '' : '<div class="fx-sec"><h3>Status zamówienia</h3><div class="fx-actions"><select class="input" id="stSel">'+opcje+'</select><button class="btn" id="stBtn" type="button">Zmień status</button>'
    +     '<div class="fx-warn">Zmiana działa tak samo jak w sklepie – klient dostaje maila ze sklepu (np. przy „Zrealizowane”).</div></div></div>')
    +   (kosz ? '' : przesylkiHtml(detail.przesylki || []))
    +   '<div class="fx-sec"><h3>Klient</h3><div class="fx-kv"><span>Imię i nazwisko</span><div>'+esc(z.klient)+'</div><span>E-mail</span><div>'+(z.email?'<a href="mailto:'+esc(z.email)+'">'+esc(z.email)+'</a>':'')+'</div><span>Telefon</span><div>'+(z.telefon?'<a href="tel:'+esc(z.telefon.replace(/\s+/g,''))+'">'+esc(z.telefon)+'</a>':'')+'</div>'
    +     '<span>Data</span><div>'+esc(String(z.data_utworzenia||'').slice(0,16))+'</div>'+(terminy(z.data_utworzenia) && !ZAKONCZONE_ST.includes(z.status) ? '<span>Pakowanie / kurier</span><div>'+terminHtml({status:z.status,data:z.data_utworzenia},'pakowanie')+'</div><span>Wysyłka do</span><div>'+terminHtml({status:z.status,data:z.data_utworzenia},'wysylka')+'</div>' : '')+'<span>Płatność</span><div>'+esc(z.platnosc)+(d.oplacone?'<br><span class="fx-muted">opłacone '+esc(String(d.oplacone).slice(0,16))+'</span>':'')+'</div></div></div>'
    +   '<div class="fx-sec"><h3>Dane do faktury</h3><div>'+(adres({firma:f.firma, osoba:z.klient, adres:f.adres, kod:f.kod, miasto:f.miasto, kraj:f.kraj})||'<span class="fx-muted">brak</span>')+(f.nip?'<br>NIP: '+esc(f.nip):'')+'</div></div>'
    +   '<div class="fx-sec"><h3>Adres dostawy</h3><div>'+(adres(w)||'<span class="fx-muted">jak do faktury</span>')+(w.telefon?'<br>tel. '+esc(w.telefon):'')+'</div></div>'
    +   (hist ? '<div class="fx-sec"><h3>Zmiany w panelu</h3>'+hist+'</div>' : '')
    + '</div></div>';
  $('closeBtn').onclick = closeDetail;
  const zmienStatus = async (s) => { await apiPost(api('status'), {id: z.wc_id, status: s}); await openDetail(z.wc_id); };
  $('panel').querySelectorAll('[data-e]').forEach(b => b.onclick = async () => {
    const done = !b.classList.contains('on'); b.disabled = true;
    try{
      const r = await apiPost(api('etap'), {id: z.wc_id, grupa: b.dataset.g, etap: b.dataset.e, done});
      if (r.zaproponuj_zrealizowane && confirm('Wszystko z zamówienia #'+z.numer+' jest wysłane. Zmienić status w sklepie na „'+(STATUSY.completed||'Zrealizowane')+'”? Klient dostanie maila ze sklepu.')) await zmienStatus('completed');
      else await openDetail(z.wc_id);
    }catch(e){ alert('Nie udało się zapisać etapu: '+blad(e)); b.disabled = false; }
  });
  if ($('delBtn')) $('delBtn').onclick = async () => {
    if (!confirm('Usunąć zamówienie #'+z.numer+'? Trafi do kosza w sklepie i w panelu – można je przywrócić przez 30 dni.')) return;
    $('delBtn').disabled = true;
    try{ await apiPost(api('usun'), {id: z.wc_id}); closeDetail(); }
    catch(e){ alert('Nie udało się usunąć: '+blad(e)); $('delBtn').disabled = false; }
  };
  if ($('restBtn')) $('restBtn').onclick = async () => {
    $('restBtn').disabled = true;
    try{ await apiPost(api('przywroc'), {id: z.wc_id}); await openDetail(z.wc_id); }
    catch(e){ alert('Nie udało się przywrócić: '+blad(e)); $('restBtn').disabled = false; }
  };
  $('msgBtn').onclick = async () => {
    const t = $('msgTxt').value.trim(); if (!t) return;
    if (!confirm('Wysłać tę wiadomość klientowi ('+z.email+')?')) return;
    $('msgBtn').disabled = true;
    try{ await apiPost(api('notatka'), {id: z.wc_id, tresc: t, dla_klienta: true}); await openDetail(z.wc_id); }
    catch(e){ alert('Nie udało się wysłać: '+blad(e)); $('msgBtn').disabled = false; }
  };
  przesylkiPodlacz(z);
  if (!$('stBtn')) { $('noteBtn').onclick = notatka; return; }
  $('stBtn').onclick = async () => {
    const s = $('stSel').value; if (s === z.status) return;
    if (!confirm('Zmienić status zamówienia #'+z.numer+' na „'+(STATUSY[s]||s)+'”? Klient może dostać maila ze sklepu.')) return;
    $('stBtn').disabled = true;
    try{ await zmienStatus(s); }
    catch(e){ alert('Nie udało się zmienić statusu: '+blad(e)); $('stBtn').disabled = false; }
  };
  $('noteBtn').onclick = notatka;
  async function notatka(){
    const t = $('noteTxt').value.trim(); if (!t) return;
    $('noteBtn').disabled = true;
    try{ await apiPost(api('notatka'), {id: z.wc_id, tresc: t, dla_klienta: false}); await openDetail(z.wc_id); }
    catch(e){ alert('Nie udało się dodać komentarza: '+blad(e)); $('noteBtn').disabled = false; }
  }
}

$('bulkClr').onclick = () => { zazn.clear(); odswiezZazn(); loadList(); };
$('bulkBtn').onclick = async () => {
  const s = $('bulkSt').value, n = zazn.size; if (!n) return;
  if (!confirm('Zmienić status '+n+' zamówień na „'+(STATUSY[s]||s)+'”? Klienci mogą dostać maile ze sklepu.')) return;
  $('bulkBtn').disabled = true;
  try{ const r = await apiPost(api('status_zbiorczo'), {ids: [...zazn].map(Number), status: s}); alert('Zmieniono status '+r.zmieniono+' z '+r.z+' zamówień.'+(r.bledy&&r.bledy.length?'\nBłędy: '+r.bledy.join('; '):'')); zazn.clear(); }
  catch(e){ alert('Nie udało się zmienić statusów: '+blad(e)); }
  $('bulkBtn').disabled = false; loadList();
};
$('qBtn').onclick = () => { strona = 1; loadList(); };
$('q').addEventListener('keydown', e => { if (e.key === 'Enter') { strona = 1; loadList(); } });
$('syncBtn').onclick = async () => {
  $('syncBtn').disabled = true; $('syncBtn').textContent = 'Pobieram…';
  try{ const r = await apiPost(api('sync'), {}); $('syncBtn').textContent = 'Pobrano: '+r.zmian+' zmian'; await loadList(); }
  catch(e){ showErr(e); $('syncBtn').textContent = 'Odśwież ze sklepu'; }
  setTimeout(()=>{ $('syncBtn').disabled = false; $('syncBtn').textContent = 'Odśwież ze sklepu'; }, 2500);
};
$('drawer').addEventListener('click', e => { if (e.target === $('drawer')) closeDetail(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && $('drawer').classList.contains('open')) closeDetail(); });
loadList();
const startId = new URLSearchParams(location.search).get('id'); if (startId) openDetail(startId);

// ── Lista materiałów do zamówienia (zbudujmebel, 2026-11-27): płyty, obrzeża, okucia + odhaczanie „mamy” ──
// Liczy sklep (API /zakupy przez backend/api/sklep_zakupy.php). Odhaczanie tylko w zamówieniu; lista zbiorcza
// dla zaznaczonych zamówień pokazuje „mamy”, gdy pozycja jest odhaczona we wszystkich zamówieniach, w których występuje.
const ZK_GRUPY = [['plyty','Płyty'],['obrzeza','Obrzeża (z zapasem)'],['okucia','Okucia']];
function zkIlosc(g, p){
  if (g==='plyty') return '<b>'+esc(p.arkuszy)+' ark.</b> <span class="fx-muted">'+esc(p.arkusz||'')+(p.formatek?' · '+esc(p.formatek)+' formatek':'')+(p.wykorzystanie?' · wykorzystanie '+esc(p.wykorzystanie)+'%':'')+'</span>';
  if (g==='obrzeza') return '<b>'+esc(p.mbZZapasem)+' mb</b> <span class="fx-muted">(potrzeba '+esc(p.mb)+' mb)</span>';
  return '<b>'+esc(p.ilosc)+' '+esc(p.jm||'szt.')+'</b>';
}
function zkHtml(r, edycja, wcId){
  if (r.puste) return '<div class="fx-muted">'+esc(r.komunikat||'Brak mebli do policzenia.')+'</div>';
  let h = '';
  ZK_GRUPY.forEach(([g, nazwa])=>{
    const lista = (r[g]||[]).slice().sort((a,b)=>(a.mamy?1:0)-(b.mamy?1:0));
    if (!lista.length) return;
    h += '<h4 style="margin:12px 0 6px">'+nazwa+'</h4><table class="fx-table zk-tab" style="width:100%"><tbody>'
      + lista.map(p=>'<tr style="'+(p.mamy?'opacity:.5':'')+'"><td style="width:34px">'
        + (edycja ? '<input type="checkbox" data-zk="'+esc(p.klucz)+'" data-wc="'+esc(wcId)+'"'+(p.mamy?' checked':'')+' title="Mamy na stanie">'
                  : (p.mamy ? '✓' : (p.mamy_czesc ? '½' : '')))
        + '</td><td>'+esc(p.nazwa)+(!edycja && p.zamowienia && r.zamowienia.length>1 ? '<br><span class="fx-muted" style="font-size:12px">zam. '+p.zamowienia.map(esc).join(', ')+'</span>' : '')
        + (edycja && p.mamy && p.kto ? '<br><span class="fx-muted" style="font-size:12px">mamy – '+esc(p.kto)+', '+esc(p.kiedy)+'</span>' : '')
        + '</td><td style="text-align:right;white-space:nowrap">'+zkIlosc(g,p)+'</td></tr>').join('')
      + '</tbody></table>';
  });
  if ((r.bledy||[]).length) h += '<div class="fx-warn" style="margin-top:8px">Nie policzono: '+r.bledy.map(b=>esc(typeof b==='string'?b:JSON.stringify(b))).join('; ')+'</div>';
  if (!edycja) h += '<div class="fx-muted" style="font-size:12px;margin-top:8px">✓ – odhaczone „mamy” we wszystkich zamówieniach z tą pozycją, ½ – tylko w części. Odhaczasz w karcie zamówienia. Płyty policzone ze wspólnego rozkroju.</div>';
  return h || '<div class="fx-muted">Brak pozycji.</div>';
}
function zkDrukuj(r, tytul){
  const w = window.open('', '_blank'); if (!w) { alert('Przeglądarka zablokowała nowe okno – zezwól na wyskakujące okna dla panelu.'); return; }
  let h = '<!doctype html><html lang="pl"><head><meta charset="utf-8"><title>'+esc(tytul)+'</title><style>body{font:13px Arial,sans-serif;margin:20px;color:#000}h1{font-size:18px}h2{font-size:15px;margin:16px 0 4px}table{width:100%;border-collapse:collapse}td{border-bottom:1px solid #ccc;padding:5px 4px;vertical-align:top}td.k{width:22px;font-size:16px}td.i{text-align:right;white-space:nowrap}.m{color:#666;font-size:11px}</style></head><body><h1>'+esc(tytul)+'</h1><div class="m">Wydruk '+new Date().toLocaleString('pl-PL')+'</div>';
  ZK_GRUPY.forEach(([g, nazwa])=>{ const l = r[g]||[]; if (!l.length) return;
    h += '<h2>'+nazwa+'</h2><table>' + l.map(p=>'<tr><td class="k">'+(p.mamy?'☑':'☐')+'</td><td>'+esc(p.nazwa)+(p.zamowienia&&r.zamowienia.length>1?'<div class="m">zam. '+p.zamowienia.map(esc).join(', ')+'</div>':'')+'</td><td class="i">'
      + (g==='plyty' ? esc(p.arkuszy)+' ark. ('+esc(p.arkusz||'')+')' : g==='obrzeza' ? esc(p.mbZZapasem)+' mb' : esc(p.ilosc)+' '+esc(p.jm||'szt.')) + '</td></tr>').join('') + '</table>'; });
  w.document.write(h + '<script>window.onload=()=>window.print()<\/script></body></html>'); w.document.close();
}
async function zakupyZaladuj(z){
  if (SKLEP !== 'zbudujmebel') return;
  const sek = [...$('panel').querySelectorAll('.fx-sec')].find(s=>(s.querySelector('h3')||{}).textContent==='Pozycje');
  if (!sek) return;
  sek.insertAdjacentHTML('afterend', '<div class="fx-sec" id="zkSec"><h3 style="display:flex;justify-content:space-between;align-items:center">Do zamówienia <button class="btn btn-ghost" id="zkDruk" type="button" disabled>Drukuj</button></h3><div id="zkBox"><span class="fx-muted">Liczę materiały…</span></div></div>');
  let r;
  try { r = await apiGet('sklep_zakupy.php?sklep='+SKLEP+'&zamowienia='+z.wc_id); }
  catch(e){ $('zkBox').innerHTML = '<span class="fx-muted">Nie udało się policzyć materiałów: '+esc(blad(e))+'</span>'; return; }
  const rysuj = () => {
    $('zkBox').innerHTML = zkHtml(r, true, z.wc_id);
    $('zkBox').querySelectorAll('[data-zk]').forEach(ck=>ck.onchange=async()=>{
      ck.disabled = true;
      try {
        const o = await apiPost('sklep_zakupy.php?sklep='+SKLEP+'&action=mamy', {wc_id: Number(ck.dataset.wc), klucz: ck.dataset.zk, mamy: ck.checked ? 1 : 0});
        ZK_GRUPY.forEach(([g])=>(r[g]||[]).forEach(p=>{ if (p.klucz===ck.dataset.zk){ p.mamy = ck.checked; p.kto = o.kto; p.kiedy = o.kiedy; } }));
        rysuj();
      } catch(e){ ck.checked = !ck.checked; ck.disabled = false; alert('Nie zapisano: '+blad(e)); }
    });
  };
  rysuj();
  $('zkDruk').disabled = false;
  $('zkDruk').onclick = () => zkDrukuj(r, 'Do zamówienia – zamówienie #'+(z.numer||z.wc_id));
}
// lista zbiorcza dla zaznaczonych zamówień (okienko)
async function zakupyZbiorcze(){
  const ids = [...zazn]; if (!ids.length) return;
  let ok = $('zkModal');
  if (!ok) { document.body.insertAdjacentHTML('beforeend', '<div class="fx-drawer" id="zkModal"><div class="fx-panel" style="width:min(820px,100%)"><div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px"><h2 style="margin:0;font-size:18px">Lista zakupów</h2><div><button class="btn" id="zkMDruk" type="button" disabled>Drukuj</button> <button class="btn btn-ghost" id="zkMZamk" type="button">Zamknij</button></div></div><div id="zkMBox"></div></div></div>'); ok = $('zkModal');
    $('zkMZamk').onclick = () => ok.classList.remove('open'); ok.onclick = e => { if (e.target === ok) ok.classList.remove('open'); }; }
  ok.classList.add('open');
  $('zkMBox').innerHTML = '<span class="fx-muted">Liczę materiały dla '+ids.length+' zamówień…</span>'; $('zkMDruk').disabled = true;
  try {
    const r = await apiGet('sklep_zakupy.php?sklep='+SKLEP+'&zamowienia='+ids.join(','));
    const tytul = 'Lista zakupów – zamówienia '+(r.zamowienia||[]).map(x=>'#'+x.numer).join(', ');
    $('zkMBox').innerHTML = '<div class="fx-muted" style="margin-bottom:6px">'+esc(tytul)+'</div>' + zkHtml(r, false);
    $('zkMDruk').disabled = false; $('zkMDruk').onclick = () => zkDrukuj(r, tytul);
  } catch(e){ $('zkMBox').innerHTML = '<div class="fx-warn">Nie udało się policzyć: '+esc(blad(e))+'</div>'; }
}
if (SKLEP === 'zbudujmebel' && $('bulkClr')) {
  $('bulkClr').insertAdjacentHTML('beforebegin', '<button class="btn" id="zkBulk" type="button" title="Płyty, obrzeża i okucia dla zaznaczonych zamówień (wspólny rozkrój)">Lista zakupów dla zaznaczonych</button>');
  $('zkBulk').onclick = zakupyZbiorcze;
}


// ── numer nadania przesyłki (2026-12-18): wpisywany ręcznie po wysyłce, docelowo z API kuriera ──
const PRZEWOZNICY = ['Ambro Express','DPD','InPost','DHL','GLS','Poczta Polska','Inny'];
function linkSledzenia(p){
  const n = encodeURIComponent(p.numer);
  return {'DPD':'https://tracktrace.dpd.com.pl/parcelDetails?p1='+n, 'InPost':'https://inpost.pl/sledzenie-przesylek?number='+n,
    'Ambro Express':'https://ambroexpress.pl/sledzenie-przesylek', 'DHL':'https://www.dhl.com/pl-pl/home/sledzenie.html?tracking-id='+n,
    'GLS':'https://gls-group.com/PL/pl/sledzenie-paczek?match='+n, 'Poczta Polska':'https://emonitoring.poczta-polska.pl/?numer='+n}[p.przewoznik] || '';
}
function przesylkiHtml(lista){
  const wiersze = lista.map(p => { const l = linkSledzenia(p);
    return '<div class="fx-note" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><b style="font-family:monospace;font-size:14px">'+esc(p.numer)+'</b>'
      + '<span class="fx-muted">'+esc(p.przewoznik)+' · '+esc(p.data||'')+(p.user_name?' · '+esc(p.user_name):'')+'</span>'
      + (l ? '<a href="'+esc(l)+'" target="_blank" rel="noopener" style="font-size:12.5px">śledzenie ↗</a>' : '')
      + '<button type="button" class="btn btn-ghost" data-przes-usun="'+Number(p.id)+'" style="margin-left:auto;padding:3px 9px;font-size:12px">Usuń</button></div>'; }).join('');
  return '<div class="fx-sec"><h3>Wysyłka – numer nadania</h3>'
    + (wiersze || '<div class="fx-muted" style="margin-bottom:8px">Brak numeru nadania. Wpisz go po wysłaniu paczki.</div>')
    + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><select class="input" id="przesPrzew" style="max-width:170px">'+PRZEWOZNICY.map(x=>'<option>'+x+'</option>').join('')+'</select>'
    + '<input class="input" id="przesNr" placeholder="Numer nadania (np. z etykiety)" style="flex:1;min-width:180px" autocomplete="off">'
    + '<button class="btn" id="przesDodaj" type="button">Zapisz numer</button></div>'
    + '<div class="fx-muted" style="font-size:12px;margin-top:6px">Po zapisaniu klient od razu dostaje maila ze sklepu z numerem i linkiem do śledzenia. Kilka paczek = kilka numerów (osobny mail do każdego). Docelowo numery Ambro Express będą pobierane automatycznie.</div></div>';
}
function przesylkiPodlacz(z){
  const dodaj = $('przesDodaj'); if (!dodaj) return;
  const zapisz = async () => {
    const numer = $('przesNr').value.trim(); if (!numer) { $('przesNr').focus(); return; }
    dodaj.disabled = true;
    if (!confirm('Zapisać numer '+numer+'? Klient od razu dostanie maila ze sklepu z numerem przesyłki.')) { dodaj.disabled = false; return; }
    try { const r = await apiPost(api('przesylka_dodaj'), {id: z.wc_id, przewoznik: $('przesPrzew').value, numer}); if (r && r.mail === false) alert(r.mail_blad); await openDetail(z.wc_id); }
    catch(e){ alert('Nie zapisano numeru: '+blad(e)); dodaj.disabled = false; }
  };
  dodaj.onclick = zapisz;
  $('przesNr').addEventListener('keydown', e => { if (e.key === 'Enter' && !e.defaultPrevented) { e.preventDefault(); zapisz(); } });
  $('panel').querySelectorAll('[data-przes-usun]').forEach(b => b.onclick = async () => {
    if (!confirm('Usunąć ten numer nadania?')) return;
    try { await apiPost(api('przesylka_usun'), {id: z.wc_id, przesylka_id: Number(b.dataset.przesUsun)}); await openDetail(z.wc_id); }
    catch(e){ alert('Nie usunięto: '+blad(e)); }
  });
}
