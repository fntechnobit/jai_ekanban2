{
const $=i=>document.getElementById(i),f=n=>n.toLocaleString('id-ID'),esc=s=>String(s).replace(/[&<>"']/g,c=>'&#'+c.charCodeAt(0)+';'),idn=k=>k.replace(/\W/g,'_');
// Data contoh: [cv, area, kapasitas normal, kapasitas lembur, jumlah circuit, jumlah shikake, listing hari 1, listing hari 2]; listing hari 3 dibentuk dari hari 1
const RAW=[
['B3-ENG','NISSAN',78,92,46,9,[['24012-7XA1E',96],['24012-7XA1B',74]],[['24012-7XA1B',60],['24012-7XA1E',28]]],
['B1-J42U','NISSAN',200,240,38,0,[['24010-6RX0A',150],['24010-6RX1A',74]],[['24010-6RX0A',190]]],
['B2-J42U LHD','NISSAN',128,160,52,8,[['24014-6RX5C',170],['24014-6RX6C',60]],[['24014-6RX5C',120]]],
['B2-RH','NISSAN',304,368,21,0,[['24125-5XR0A',304]],[['24125-5XR0A',300]]],
['B2-LH','NISSAN',304,368,21,0,[['24124-5XR0A',304]],[['24124-5XR0A',300]]],
['C1','TOYOTA GEDUNG C',140,180,64,14,[['82141-X1A20',90],['82141-X1A30',110],['82141-X1B10',92]],[['82141-X1A20',160]]],
['C4','TOYOTA GEDUNG C',126,156,58,12,[['82161-X2C40',38],['82161-X2C41',20],['82161-X2C42',12],['82161-X2C43',9],['82161-X2C44',17],['82161-X2C45',30]],[['82161-X2C40',120]]],
['C7','TOYOTA GEDUNG C',104,128,49,10,[['82171-X3D10',70],['82171-X3D50',52]],[['82171-X3D10',100]]],
['AT2','TOYOTA GEDUNG A',154,188,33,0,[['82151-X5K10',90],['82151-X5K20',44],['82151-X5K30',20]],[['82151-X5K10',140]]],
['AT19','TOYOTA GEDUNG A',145,175,36,0,[['82152-X6K70',200],['82152-X6K80',60]],[['82152-X6K70',145]]],
['AB1','MAZDA',300,365,27,6,[['DXA5-67-010',160],['DXA5-67-020',40],['DXA5-67-030',55],['DXA5-67-040',35]],[['DXA5-67-010',300]]],
['AB6-67120','MAZDA',350,426,30,5,[['BXP1-67-120',400],['BXP2-67-120',250]],[['BXP1-67-120',330]]]];
const LOT=[20,25,30,40,50],DAYS=[0,1,2],HD=['Rabu, 16 Dec 2026','Kamis, 17 Dec 2026','Jumat, 18 Dec 2026'],HS=['16 Dec','17 Dec','18 Dec'],T0={1:7,2:19};
// slot rakit: 3 tanggal x 2 shift x CO1-5
const SL=[];for(const d of DAYS)for(const s of[1,2])for(let co=1;co<6;co++)SL.push({i:SL.length,d,s,co});
const hh=h=>String(h%24).padStart(2,'0')+'.00',jam=x=>hh(T0[x.s]+(x.co-1)*2)+' - '+hh(T0[x.s]+x.co*2);
const nama=x=>'S'+x.s+' CO'+x.co,lbl=x=>nama(x)+', '+HD[x.d],key=(v,x)=>v.c+'|'+x.i;
let V,run,sel,pick,dt=null,dtS='',dtL=100;const jq=window.jQuery,S2=!!(jq&&jq.fn&&jq.fn.select2);
const jml=r=>r.reduce((t,z)=>t+z.q,0),tot=g=>g.kc+g.ks,E={r:[],q:0,kc:0,ks:0,g:null},cel=(v,x)=>v.cell[x.i]||E;
// sebagian circuit dipakai semua assy, sebagian khusus satu assy
const butuh=(v,sisa,r)=>{let k=0;const all=jml(r);for(let i=0;i<sisa.length;i++){const l=LOT[i%5],A=v.as[i%v.as.length],q=i%3===0||v.as.length<2?all:jml(r.filter(z=>z.a===A));while(sisa[i]<q){sisa[i]+=l;k++}sisa[i]-=q}return k};
// saldo assy = semua setoran SIREP untuk assy itu dikurangi yang sudah di-generate; bisa dipakai kapan saja
const masuk=(v,d,a)=>(v.dep[d].find(r=>r[0]===a)||[0,0])[1];
const masukT=(v,a)=>DAYS.reduce((t,d)=>t+masuk(v,d,a),0);
const keluar=(v,a)=>Object.values(v.gen).reduce((t,g)=>t+jml(g.rows.filter(r=>r.a===a)),0);
const saldo=(v,a)=>masukT(v,a)-keluar(v,a);
// batas qty satu CO: saldo dikurangi isian manual assy itu di CO lain; generate tidak boleh melebihi saldo
const batas=(v,i,a)=>saldo(v,a)-SL.reduce((t,y)=>t+(y.i!=i&&v.dr[y.i]?jml(v.dr[y.i].filter(z=>z.a===a)):0),0);
// kapasitas per CO dan CO5: aturan yang sekarang
const kapCO=(v,co)=>{const b=Math.floor(v.n/4);return co===1?v.n-3*b:co<5?b:(v.o||v.n)-v.n};
const hari=(v,d)=>{const t=v.dep[d].reduce((s,r)=>s+r[1],0),o=v.o||v.n,ns=t>o?2:1;return{t,o,ns,ot:t>ns*v.n}};
// saran: saldo yang tersisa dibagi ke CO yang belum di-generate dan belum diisi manual
const plan=v=>{
  const out={},use={},pool={},add=(d,r)=>{const k=d+'|'+r.a;use[k]=(use[k]||0)+r.q};
  for(const i in v.gen)v.gen[i].rows.forEach(r=>add(SL[i].d,r));
  for(const i in v.dr){v.dr[i].forEach(r=>add(SL[i].d,r));out[i]=v.dr[i]}
  for(const d of DAYS){
    // saldo hari ini = sisa hari sebelumnya (bisa minus bila assy hari ini sudah ditarik maju) + listing hari ini
    for(const[a,q]of v.dep[d])pool[a]=(pool[a]||0)+q;
    for(const a in pool)pool[a]-=use[d+'|'+a]||0;
    const L=Object.keys(pool).map(a=>({a,q:Math.max(0,pool[a])}));
    const{o,ns,ot}=hari(v,d);
    for(let s=1;s<=ns;s++)for(let co=1;co<6;co++){
      const x=SL.find(z=>z.d===d&&z.s===s&&z.co===co);
      const isiShift=SL.filter(z=>z.d===d&&z.s===s&&z.co<5).reduce((n,z)=>n+(v.gen[z.i]?jml(v.gen[z.i].rows):0)+(v.dr[z.i]||out[z.i]?jml(v.dr[z.i]||out[z.i]):0),0);
      // CO5 bukan shift terakhir: jatah lembur; CO5 shift terakhir menampung sisa hanya bila SIREP lembur
      let cap=co<5?kapCO(v,co):s<ns?(ot?Math.max(0,Math.min(kapCO(v,5),o-isiShift)):0):(ot?1e9:0);
      // CO yang jam rakitnya sudah lewat tidak diisi lagi: sisanya pindah ke CO, shift, atau hari berikutnya
      if(v.gen[x.i]||v.dr[x.i]||x.i<run||(x.i<=run&&co===5&&s<ns))continue;
      const r=[];for(const z of L){if(cap<=0)break;const q=Math.min(cap,z.q);if(q>0){r.push({a:z.a,d,q});z.q-=q;cap-=q}}
      if(r.length)out[x.i]=r}
    for(const z of L)if(pool[z.a]>0)pool[z.a]=z.q}
  return out};
// urutan CO milik satu CV menurut SIREP: CO1-4 di tiap shift yang ada, ditambah CO5 bila SIREP lembur
const urut=v=>SL.filter(x=>{const h=hari(v,x.d);return h.t>0&&x.s<=h.ns&&(x.co<5||h.ot)});
// jadwal print = 2 CO lebih awal di urutan CO milik CV itu sendiri; null = dicetak sebelum hari pertama
const cetak=(v,x)=>{const p=(v.u||urut(v)).filter(y=>y.i<x.i);return p.length>=2?p[p.length-2]:null};
const pidx=(v,x)=>{const c=cetak(v,x);return c?c.i+1:0};
// tab = jam print: tab 0 dicetak sebelum hari pertama, tab 1.. = slot SL
const PT=[{i:0,p:null},...SL.map(p=>({i:p.i+1,p}))];
const nowPT=()=>run+1,tglSel=()=>PT[sel].p?PT[sel].p.d:0;
const rk=(t,x)=>nama(x)+(t.p&&x.d!==t.p.d?' '+HS[x.d]:'');
const isi=()=>{for(const v of V){v.u=urut(v);const p=plan(v),c=[...v.sc],k=[...v.ss];v.cell={};
  for(const x of SL){const g=v.gen[x.i],r=p[x.i]||[];if(g||r.length)v.cell[x.i]={g,r,q:jml(r)+(g?jml(g.rows):0),kc:butuh(v,c,r),ks:butuh(v,k,r)}}}};
const belum=(v,x)=>cel(v,x).r.some(z=>z.q>0);
const semua=()=>SL.flatMap(x=>V.filter(v=>v.cell[x.i]).map(v=>[v,x]));
// CO rakit milik CV ini yang dicetak pada tab tersebut
const tuju=(v,s)=>(v.u||urut(v)).find(x=>pidx(v,x)===s);
// baris tabel: yang sudah punya isi, ditambah CO rakit milik CV yang masih kosong supaya bisa diisi
const baris=t=>{const R=semua().filter(([v,x])=>pidx(v,x)===t.i);if(t.p)for(const v of V){const y=tuju(v,t.i);if(y&&!R.some(([w,x])=>w===v&&x===y))R.push([v,y])}return R.sort((a,b)=>V.indexOf(a[0])-V.indexOf(b[0])||a[1].i-b[1].i)};
const cocok=v=>{const a=$('area').value,c=$('cv').value,s=(dt?dt.search():dtS).trim().toLowerCase();return(!a||v.a===a)&&(!c||v.c===c)&&(!s||[v.c,v.a,...v.as].some(t=>t.toLowerCase().includes(s)))};
// centang hanya berlaku di tab yang sedang dibuka; pindah tab = centang hilang
const pilih=P=>P.filter(([v,x])=>cocok(v)&&belum(v,x)&&pick.has(key(v,x)));
const keTab=i=>{sel=i;pick.clear()};
const isiTab=R=>{const m=new Map();for(const[,x]of R)m.set(x,(m.get(x)||0)+1);return[...m].sort((a,b)=>a[0].i-b[0].i)};
const catat=(v,t,a,q,s)=>v.mut.push({t,a,q,s});
const gabung=r=>{const o=[];for(const z of r){const y=o.find(w=>w.a===z.a&&w.d===z.d);y?y.q+=z.q:o.push({...z})}return o};
const buat=(v,x)=>{const r=v.cell[x.i].r.filter(z=>z.q>0),g=v.gen[x.i];v.log.push({i:x.i,g,r,dr:v.dr[x.i],s:[[...v.sc],[...v.ss]]});
  v.gen[x.i]={rows:gabung([...(g?g.rows:[]),...r]),kc:(g?g.kc:0)+butuh(v,v.sc,r),ks:(g?g.ks:0)+butuh(v,v.ss,r),p:g?g.p:0};delete v.dr[x.i];
  for(const z of r)catat(v,'Generate '+nama(x)+' '+HS[x.d],z.a,-z.q,saldo(v,z.a))};
const mulai=()=>{V=RAW.map(r=>({c:r[0],a:r[1],n:r[2],o:r[3],dep:[r[6].map(z=>[...z]),r[7].map(z=>[...z]),r[6].map(([a,q])=>[a,Math.round(q*.9/5)*5])],sc:Array.from({length:r[4]},(_,i)=>(i*7)%LOT[i%5]),ss:Array.from({length:r[5]},(_,i)=>(i*11)%LOT[i%5]),as:[...new Set([...r[6],...r[7]].map(z=>z[0]))],gen:{},dr:{},log:[],mut:[]}));
  for(const v of V)v.dep.forEach((r,d)=>r.forEach(z=>catat(v,'Masuk dari SIREP, listing '+HS[d],z[0],z[1],z[1])));
  run=0;sel=1;pick=new Set();isi();
  for(const x of SL.slice(0,3))for(const v of V){if(belum(v,x)&&!(x.i===2&&v.c==='C7')){buat(v,x);if(x.i<2||v.a==='NISSAN')v.gen[x.i].p=tot(v.gen[x.i])}isi()}
  run=1;isi();sel=defSel()};
// peringatan saja, tidak pernah menahan generate
const ingat=(v,x)=>{const c=cel(v,x),w=[];if(!c.r.some(z=>z.q>0))return w;const k=kapCO(v,x.co),o=v.o||v.n;
  if(c.q>k)w.push(x.co===5?'CO5 '+c.q+' pcs, jatah lembur '+k:'CO ini '+c.q+' pcs, kapasitas '+k);
  const s=SL.filter(y=>y.d===x.d&&y.s===x.s).reduce((t,y)=>t+cel(v,y).q,0);if(s>o&&x.co<5)w.push('Shift '+x.s+' '+s+' pcs, batas '+o);
  return w};
const opsiCV=()=>{const a=$('area').value,c=$('cv').value,L=RAW.filter(r=>!a||r[1]===a),G=[...new Set(L.map(r=>r[1]))];
  $('cv').innerHTML='<option value="">- All Conveyor -</option>'+G.map(g=>'<optgroup label="'+esc(g)+'">'+L.filter(r=>r[1]===g).map(r=>'<option value="'+esc(r[0])+'">'+esc(r[0])+'</option>').join('')+'</optgroup>').join('');
  $('cv').value=L.some(r=>r[0]===c)?c:'';if(S2)jq('#cv').trigger('change.select2')};
// conveyor dipilih: area ikut menyesuaikan
const pilihCV=()=>{const c=$('cv').value;if(c){const a=RAW.find(r=>r[0]===c)[1];if($('area').value!==a){$('area').value=a;if(S2)jq('#area').trigger('change.select2');opsiCV()}}draw()};
const bersih=()=>{$('area').value='';$('cv').value='';if(S2)jq('#area').trigger('change.select2');opsiCV()};
const kira=l=>{const m=new Map();return[...l].sort((a,b)=>a[1].i-b[1].i).reduce((t,[v,x])=>{if(!m.has(v))m.set(v,[[...v.sc],[...v.ss]]);const s=m.get(v),r=v.cell[x.i].r;return t+butuh(v,s[0],r)+butuh(v,s[1],r)},0)};
let tt;
const say=(t,bad)=>{const e=$('toast');e.className='sim-toast alert shadow mb-0 '+(bad?'alert-warning':'alert-success');e.innerHTML='<i class="fa-solid '+(bad?'fa-triangle-exclamation':'fa-circle-check')+' me-2"></i>'+esc(t);e.hidden=false;clearTimeout(tt);tt=setTimeout(()=>e.hidden=true,7000)};
const gen=list=>{let n=0,k=0,q=0,w=0;list.sort((a,b)=>a[1].i-b[1].i);for(const[v,x]of list)if(ingat(v,x).length)w++;
  for(const[v,x]of list){const a=v.gen[x.i]?tot(v.gen[x.i]):0;q+=jml(v.cell[x.i].r);buat(v,x);k+=tot(v.gen[x.i])-a;n++}
  pick.clear();isi();draw();say(n?f(q)+' pcs keluar dari saldo, menjadi '+f(k)+' kanban untuk '+n+' baris CV.'+(w?' '+w+' baris melewati batas dan dicatat sebagai peringatan.':''):'Tidak ada yang perlu di-generate.')};

// ---------- tampilan: satu layar, satu tabel ----------
const STAT={ok:'bg-success',siap:'bg-info',tam:'bg-warning text-dark',wait:'bg-secondary',late:'bg-danger',baru:'bg-danger'};
const status=(v,x)=>{const c=cel(v,x),g=c.g,b=belum(v,x),k=key(v,x);
  return g&&b?['tam','Ada tambahan']:g?(tot(g)===0?['ok','Tertutup sisa lot']:g.p===tot(g)?['ok','Printed']:g.p?['siap','Tambahan siap print']:['siap','Siap print']):!b?['wait',v.dr[x.i]?'Dipindah':'Kosong']:x.i<=run?['late','Terlewat']:(!cetak(v,x)||cetak(v,x).i<run)?['tam','Telat print']:['baru','Belum generate']};
const strip=()=>{const n=nowPT(),A=semua(),dd=tglSel(),G=[PT.filter(t=>(!t.p&&dd===0)||(t.p&&t.p.d===dd&&t.p.s===1)),PT.filter(t=>t.p&&t.p.d===dd&&t.p.s===2)];
  $('strip').innerHTML=G.map((g,gi)=>'<div class="gk-grp" style="flex:'+g.length+' 1 '+g.length*70+'px"><div class="f-s-12 fw-semibold text-secondary mb-1">Jadwal print '+HD[dd]+' · Shift '+(gi+1)+'</div><div class="d-flex gap-1 co-row">'+g.map(t=>{
    const R=A.filter(([v,x])=>pidx(v,x)===t.i),K=isiTab(R),d=R.filter(([v,x])=>!belum(v,x)).length,late=t.i<n&&R.some(([v,x])=>belum(v,x));
    return'<button type="button" class="co-tile '+(t.i===n?'now ':'')+(late?'late ':'')+(sel===t.i?'sel':'')+'" data-s="'+t.i+'" aria-pressed="'+(sel===t.i)+'" title="'+esc((t.p?'Print '+lbl(t.p)+', '+jam(t.p):'Dicetak sebelum '+HD[0])+'. '+(K.length?'Berisi rakit '+K.map(([x,c])=>lbl(x)+' '+jam(x)+' ('+c+' CV)').join(', '):'Tidak ada yang dicetak')+'.')+'">'
    +(sel===t.i?'<span class="co-pick" aria-hidden="true"><i class="fa-solid fa-eye"></i></span>':'')
    +'<span class="d-flex justify-content-between gap-1"><b>'+(t.p?'CO'+t.p.co:'Sblm')+'</b><span>'+(t.p?hh(T0[t.p.s]+(t.p.co-1)*2):'')+'</span></span><span class="co-tag">'+(t.i===n?'Sekarang':late?'Terlambat':'&nbsp;')+'</span>'
    +'<span class="d-block">'+(R.length?d+'/'+R.length+' CV':'Kosong')+'</span><span class="progress mt-1" style="height:4px"><span class="progress-bar bg-success" style="width:'+(R.length?d/R.length*100:0)+'%"></span></span></button>'}).join('')+'</div></div>').join('')};
const defSel=()=>{const n=nowPT(),l=PT.slice(0,n+1).find(t=>baris(t).some(([v,x])=>belum(v,x)));return l?l.i:n};
const ringkas=()=>{const t=PT[sel],n=nowPT(),R=baris(t).filter(([v,x])=>cocok(v)&&v.cell[x.i]),tg=pilih(R);
  const sum=j=>R.reduce((s,[v,x])=>s+v.cell[x.i][j]+(j!=='q'&&v.gen[x.i]?v.gen[x.i][j]:0),0),W=tg.flatMap(([v,x])=>ingat(v,x).map(s=>v.c+' '+nama(x)+': '+s));
  const k=t.i===n?['bg-warning-subtle text-dark border border-warning','Print sekarang']:t.i<n?(R.some(([v,x])=>belum(v,x))?['bg-danger-subtle text-danger border border-danger-subtle','Terlambat']:['bg-secondary','Sudah lewat']):['bg-light text-dark border','Belum waktunya, boleh lebih awal'];
  $('gen').hidden=!tg.length;$('gen').innerHTML='<i class="fa-solid fa-gear"></i> Generate '+tg.length+' CV terpilih';
  $('act').innerHTML='<div class="d-flex flex-wrap align-items-center gap-2"><b class="f-s-15"><i class="fa-solid fa-print me-1"></i>'+(t.p?'Print '+nama(t.p):'Print sebelumnya')+'</b>'+(t.p?'<span>'+HD[t.p.d]+' · '+jam(t.p)+'</span>':'')+'<span class="badge '+k[0]+'">'+k[1]+'</span>'
    +'<span>'+(R.length?'berisi rakit '+isiTab(R).map(([x,c])=>'<b>'+rk(t,x)+'</b> '+jam(x)+(x.co===5?' (lembur)':'')+' · '+c+' CV').join(', '):'tidak ada yang dicetak')+'</span>'
    +'<span class="badge bg-primary">'+R.length+' CV</span><span class="badge bg-danger">'+f(sum('q'))+' pcs</span><span class="badge bg-success">'+f(sum('kc'))+' cutting · '+f(sum('ks'))+' shikake</span>'
    +'<span class="text-secondary ms-lg-auto">'+(tg.length?tg.length+' baris dicentang · '+f(tg.reduce((s,[v,x])=>s+jml(v.cell[x.i].r),0))+' pcs dari saldo · perkiraan '+f(kira(tg))+' kanban':R.some(([v,x])=>belum(v,x))?'Centang baris untuk generate beberapa CV sekaligus, atau tekan generate di barisnya':'Tidak ada yang perlu di-generate di jadwal print ini')+'</span></div>'
    +(W.length?'<div class="mt-1 text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>'+W.length+' peringatan, tetap bisa di-generate: '+esc(W.slice(0,3).join('; '))+(W.length>3?'; dan lainnya':'')+'</div>':'')};
// tambah assy: cukup nama assy milik CV ini yang belum ada di baris; qty diatur di input dengan acuan saldo
// tambah assy: popup berisi assy CV ini yang belum ada di baris, dengan jadwal SIREP per tanggal dan total yang available
const tambahan=(v,x)=>{const c=cel(v,x),ada=new Set([...c.r.filter(z=>z.q>0),...(c.g?c.g.rows:[])].map(z=>z.a));return[...new Set(v.dep.flatMap(r=>r.map(z=>z[0])))].filter(a=>!ada.has(a)).sort()};
let addK=null,addBtn=null;
const addUpd=()=>{const n=document.querySelectorAll('#a-body input[data-a]:checked').length;$('a-ok').disabled=!n;$('a-ok').innerHTML='<i class="fa-solid fa-plus"></i> Tambah'+(n?' '+n+' assy':'')};
const addBuka=(k,btn)=>{const[v,x]=cari(k),L=tambahan(v,x);addK=k;addBtn=btn;
  $('a-title').textContent='Tambah assy · '+v.c+' · rakit '+nama(x)+', '+HS[x.d];
  $('a-body').innerHTML='<p class="f-s-13 text-secondary mb-2">Available = total dari SIREP dikurangi yang sudah di-generate dan yang sudah diisi manual di CO lain. Jadwal saran CO lain untuk assy itu berkurang sendiri.</p><div class="table-responsive"><table class="table table-bordered table-sm align-middle mb-0"><thead><tr><th width="4%"></th><th>Assy</th><th>Jadwal dari SIREP</th><th class="text-end">Total SIREP</th><th class="text-end">Sudah generate</th><th class="text-end">Available</th></tr></thead><tbody>'
    +L.map((a,n)=>{const m=Math.max(0,batas(v,x.i,a)),id='a'+n,D=DAYS.filter(d=>masuk(v,d,a)>0);return'<tr'+(m?'':' class="text-secondary"')+'><td class="text-center"><input class="form-check-input" type="checkbox" id="'+id+'" data-a="'+esc(a)+'"'+(m?'':' disabled')+'></td><td><label class="fw-semibold" for="'+id+'">'+esc(a)+'</label></td><td class="f-s-13">'
      +D.map(d=>'<div class="d-flex justify-content-between gap-3"><span>'+HD[d]+'</span><b>'+f(masuk(v,d,a))+' pcs</b></div>').join('')+'</td><td class="text-end">'+f(masukT(v,a))+'</td><td class="text-end">'+f(keluar(v,a))+'</td><td class="text-end fw-bold '+(m?'text-success':'')+'">'+f(m)+'</td></tr>'}).join('')+'</tbody></table></div>';
  addUpd();const el=$('addModal');el.style.display='block';el.classList.add('show');document.body.classList.add('modal-open');$('bd').hidden=false;(el.querySelector('#a-body input:not([disabled])')||el.querySelector('[data-tutup]')).focus({preventScroll:true})};
const addTutup=()=>{const el=$('addModal');if(el.style.display!=='block')return;el.classList.remove('show');el.style.display='none';document.body.classList.remove('modal-open');$('bd').hidden=true;const b=addBtn;addK=null;addBtn=null;if(b&&b.isConnected)b.focus()};
const addOk=()=>{const[v,x]=cari(addK),A=[...document.querySelectorAll('#a-body input[data-a]:checked')].map(e=>e.dataset.a),k=addK,o=[];
  for(const a of A){const r=asal(v,x,a);tulis(v,x.i,x.d,a,()=>r.q);o.push(a+' '+r.q+' pcs')}
  addBtn=null;addTutup();isi();draw();const w=ingat(v,x);say(o.join(', ')+' masuk ke '+v.c+' '+lbl(x)+'. Ubah qty di baris bila perlu.'+(w.length?' Peringatan: '+w.join('. ')+'.':''),w.length);$('q'+idn(k+'|'+x.d+'|'+A[0]))?.focus()};
const asal=(v,x,a)=>{const m=batas(v,x.i,a),y=SL.find(y=>y.i>x.i&&!v.dr[y.i]&&cel(v,y).r.some(z=>z.a===a&&z.q>0)),bebas=m-SL.reduce((t,y)=>t+(y.i!==x.i&&!v.dr[y.i]?jml(cel(v,y).r.filter(z=>z.a===a)):0),0);
  let q=y?cel(v,y).r.find(z=>z.a===a&&z.q>0).q:bebas;if(!(q>0))q=m;return{q:Math.min(q,m),y}};
const blok=()=>{const t=PT[sel],R=baris(t).filter(([v])=>cocok(v)),ada=R.some(([v,x])=>belum(v,x)),ck=ada&&R.filter(([v,x])=>belum(v,x)).every(([v,x])=>pick.has(key(v,x)));
  if(dt){dtS=dt.search();dtL=dt.page.len();dt.destroy();dt=null}
  $('slots').innerHTML='<table id="gk" class="table table-bordered table-striped table-sm align-middle gk-table" style="width:100%"><thead><tr><th width="3%" class="text-center"><input class="form-check-input" type="checkbox" data-allc="'+t.i+'" aria-label="Pilih semua baris jadwal print ini" '+(ck?'checked':'')+' '+(ada?'':'disabled')+'></th><th width="3%">Num.</th><th width="10%">Conveyor</th><th width="8%">Rakit</th><th width="5%" class="text-center">Cap</th><th>Assy</th><th width="6%" class="text-center">Total</th><th width="6%" class="text-center">Cutting</th><th width="6%" class="text-center">Shikake</th><th width="9%" class="text-center">Status</th><th width="12%" class="text-end">#</th></tr></thead><tbody>'+R.map(([v,x],n)=>{
      const c=cel(v,x),k=key(v,x),g=c.g,b=belum(v,x),L=v.log.at(-1),akhir=g&&L&&L.i===x.i&&g.p===(L.g?L.g.p:0),W=ingat(v,x),st=status(v,x);
      const nn=j=>g?f(g[j])+(c[j]?' <span class="text-success fw-semibold">+'+f(c[j])+'</span>':''):f(c[j]);
      const lis=z=>(z.d!==x.d?' <span class="badge bg-info badge-sm">listing '+HS[z.d]+'</span>':'');
      return'<tr><td class="text-center">'+(b?'<input class="form-check-input" type="checkbox" id="p'+idn(k)+'" data-k="'+esc(k)+'" aria-label="Pilih '+esc(v.c)+' '+nama(x)+'" '+(pick.has(k)?'checked':'')+'>':'')+'</td><td>'+(n+1)+'</td><td>'+esc(v.c)+'<small class="d-block text-secondary f-s-11">'+esc(v.a)+'</small></td><td>'+rk(t,x)+(x.co===5?' <span class="badge bg-warning text-dark badge-sm">lembur</span>':'')+'<small class="d-block text-secondary f-s-11">'+jam(x)+'</small></td><td class="text-center fw-semibold text-warning">'+kapCO(v,x.co)+'</td><td>'
      +(()=>{const G=g?g.rows:[],E=c.r.filter(z=>z.q>0||v.dr[x.i]),tb=tambahan(v,x).length,btn='<button type="button" class="btn btn-outline-primary btn-sm gk-addbtn" data-add="'+esc(k)+'" title="Tambah assy" aria-label="Tambah assy ke '+esc(v.c)+' '+nama(x)+'"><i class="fa-solid fa-plus"></i></button>',slot=n=>tb&&n===G.length+E.length-1?btn:'<span class="gk-addbtn" aria-hidden="true"></span>';return(G.length+E.length?'':(tb?'<div class="gk-line justify-content-end">'+btn+'</div>':''))
      +G.map((z,n)=>'<div class="gk-line"><span class="gk-assy">'+esc(z.a)+'</span>'+lis(z)+'<span class="badge bg-success-subtle text-success border ms-auto">keluar</span><b class="gk-q">'+z.q+'</b>'+slot(n)+'</div>').join('')+E.map((z,i)=>{const n=G.length+i;const q=k+'|'+z.d+'|'+z.a,s=saldo(v,z.a);return'<div class="gk-line"><span class="gk-assy">'+esc(z.a)+'</span>'+lis(z)+'<small class="text-secondary ms-auto" title="'+esc('Saldo '+z.a+': masuk dari SIREP '+masukT(v,z.a)+', keluar '+keluar(v,z.a)+', sisa '+s+'. Qty CO ini paling banyak '+batas(v,x.i,z.a)+'.')+'">saldo '+s+'</small><input type="number" class="form-control form-control-sm w-60 text-end" min="0" id="q'+idn(q)+'" data-q="'+esc(q)+'" value="'+z.q+'" aria-label="Qty '+esc(z.a)+' '+esc(v.c)+' '+nama(x)+'">'+slot(n)+'</div>'}).join('')})()
      +W.map(s=>'<div class="text-danger f-s-12"><i class="fa-solid fa-triangle-exclamation me-1"></i>'+esc(s)+'</div>').join('')+'</td><td class="text-center'+(W.length?' text-danger fw-bold':'')+'">'+f(c.q)+'</td><td class="text-center">'+nn('kc')+'</td><td class="text-center">'+nn('ks')+'</td><td class="text-center"><span class="badge '+STAT[st[0]]+'">'+st[1]+'</span></td><td class="text-end"><div class="d-flex flex-wrap justify-content-end gap-1">'
      +(v.dr[x.i]?'<button type="button" class="btn btn-secondary btn-sm" data-saran="'+esc(k)+'" title="Reset ke saran pembagian" aria-label="Reset '+esc(v.c)+' '+nama(x)+' ke saran pembagian"><i class="fa-solid fa-arrow-rotate-left"></i> Reset</button>':'')
      +(b?' <button type="button" class="btn btn-primary btn-sm" data-gen="'+esc(k)+'" title="Generate baris ini" aria-label="Generate '+esc(v.c)+' '+nama(x)+'"><i class="fa-solid fa-gear"></i> Generate</button>':'')
      +(akhir?' <button type="button" class="btn btn-warning btn-sm" data-batal="'+esc(k)+'" title="Batalkan generate terakhir, qty kembali ke saldo" aria-label="Batalkan generate '+esc(v.c)+' '+nama(x)+'"><i class="fa-solid fa-xmark"></i> Batal</button>':'')+'</div></td></tr>'}).join('')+'</tbody></table>';
  const kosong='Tidak ada CV untuk jadwal print ini'+($('area').value||$('cv').value?' dengan filter sekarang':'');
  if(jq&&jq.fn&&jq.fn.DataTable){dt=jq('#gk').DataTable({ordering:false,autoWidth:false,pageLength:dtL,lengthMenu:[10,25,50,100],search:{search:dtS},language:{emptyTable:kosong,zeroRecords:'Tidak ada CV yang cocok dengan pencarian'}});dt.on('search.dt',()=>{ringkas();strip()})}
  else if(!R.length)$('slots').insertAdjacentHTML('beforeend','<p class="text-secondary text-center py-3 mb-0">'+kosong+'.</p>')};
const draw=()=>{const R=SL[run];$('now').textContent=nama(R)+', '+HD[R.d]+', '+jam(R);$('last-sync-time').textContent=HS[R.d]+' 2026 '+hh(T0[R.s]+(R.co-1)*2).replace('.',':')+':05';$('prev').disabled=run===0;$('next').disabled=run===SL.length-1;
  $('tgl').value=String(tglSel());if(S2)jq('#tgl').trigger('change.select2');
  strip();ringkas();blok()};
const cari=k=>{const[c,i]=k.split('|');return[V.find(v=>v.c===c),SL[i]]};
// isi manual satu CO; saran CO lain langsung menyesuaikan sisa saldo
const tulis=(v,i,d,a,fn,from)=>{const r=cel(v,SL[i]).r.map(z=>({...z}));let z=r.find(y=>y.a===a&&y.d===d);if(!z){z={a,d,q:0};r.push(z)}if(from!=null&&!z.q)z.from=from;z.q=Math.max(0,fn(z.q));v.dr[i]=r};
const akhiri=(v,x,t,fid)=>{isi();draw();const w=ingat(v,x);say(t+(w.length?' Peringatan: '+w.join('. ')+'.':''),w.length);if(fid)$(fid)?.focus()};
// pilih tanggal: tampilkan tab print tanggal itu
const pilihTgl=()=>{const dd=+$('tgl').value,n=nowPT();if(tglSel()===dd)return;const L=PT.filter(t=>t.p&&t.p.d===dd);keTab((PT[n].p&&PT[n].p.d===dd)?n:(L.find(t=>baris(t).some(([v,x])=>belum(v,x)))||L[0]).i);draw()};
document.addEventListener('click',e=>{const a=e.target.closest('a[data-x]');if(a){e.preventDefault();return say('Menu '+(a.textContent.trim()||'ini')+' tidak ikut disimulasikan. Yang disimulasikan hanya halaman Generate Kanban.',1)}
  const b=e.target.closest('button');if(!b)return;const D=b.dataset;
  if(D.s){if(+D.s!==sel)keTab(+D.s);draw()}
  else if(b.id==='gen')gen(pilih(baris(PT[sel])));
  else if(D.gen)gen([cari(D.gen)]);
  else if(D.add)addBuka(D.add,b);
  else if(D.tutup!==undefined)addTutup();
  else if(b.id==='a-ok')addOk();
  else if(D.saran){const[v,x]=cari(D.saran);delete v.dr[x.i];isi();draw();say(v.c+' '+nama(x)+' kembali memakai saran pembagian.')}
  else if(D.batal){const[v,x]=cari(D.batal),l=v.log.pop();[v.sc,v.ss]=l.s;if(l.g)v.gen[x.i]=l.g;else delete v.gen[x.i];if(l.dr)v.dr[x.i]=l.dr;for(const z of l.r)catat(v,'Batal '+nama(x)+' '+HS[x.d],z.a,z.q,saldo(v,z.a));isi();draw();say(v.c+' '+nama(x)+' dibatalkan. '+jml(l.r)+' pcs kembali ke saldo.')}
  else if(b.id==='next'||b.id==='prev'){run+=b.id==='next'?1:-1;isi();keTab(defSel());draw();const t=PT[nowPT()],K=isiTab(baris(t).filter(([v,x])=>v.cell[x.i]));say('CO berjalan sekarang '+lbl(SL[run])+'. Yang dicetak sekarang: '+(K.length?'rakit '+K.map(([x,c])=>rk(t,x)+' ('+c+' CV)').join(', '):'tidak ada')+'.')}
  else if(b.id==='reset'){bersih();dtS='';mulai();draw();say('Simulasi diulang dari awal.')}
  else if(b.id==='btn-reset'){bersih();draw()}});
document.addEventListener('change',e=>{const D=e.target.dataset,id=e.target.id;
  if(D.a!==undefined)return addUpd();
  if(id==='area'){opsiCV();return draw()}
  if(id==='cv')return pilihCV();
  if(id==='tgl')return pilihTgl();
  if(D.allc){for(const[v,x]of baris(PT[D.allc]).filter(([v,x])=>cocok(v)&&belum(v,x))){const k=key(v,x);e.target.checked?pick.add(k):pick.delete(k)}draw();return}
  if(D.k){pick.has(D.k)?pick.delete(D.k):pick.add(D.k);draw();$(id)?.focus()}
  else if(D.q){const[c,i,d,a]=D.q.split('|'),v=V.find(z=>z.c===c),q=Math.floor(+e.target.value);if(!(q>=0)){draw();return say('Isi qty dengan angka 0 atau lebih.',1)}
    const lama=cel(v,SL[i]).r.find(z=>z.a===a&&z.d===+d).q,m=batas(v,+i,a);if(q>m){tulis(v,+i,+d,a,()=>m);isi();draw();$(id)?.focus();return say(a+' paling banyak '+m+' pcs di CO ini karena saldonya tinggal segitu. Qty diisi '+m+'. Melebihi kapasitas boleh, melebihi saldo tidak.',1)}tulis(v,+i,+d,a,()=>q);akhiri(v,SL[i],v.c+' '+nama(SL[i])+': '+a+' menjadi '+q+' pcs.'+(q<lama?' Sisanya '+(lama-q)+' pcs tetap di saldo dan masuk ke CO berikutnya.':''),id)}});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&addK)addTutup()});
$('bd').addEventListener('click',addTutup);
$('area').innerHTML='<option value="">- All Area -</option>'+[...new Set(RAW.map(r=>r[1]))].map(a=>'<option>'+esc(a)+'</option>').join('');
$('tgl').innerHTML=DAYS.map(d=>'<option value="'+d+'">'+HD[d]+'</option>').join('');
opsiCV();
// select2 seperti aplikasi: area dan conveyor bisa dicari dan saling menyesuaikan; tanggal tanpa kotak cari
if(S2){jq('#area').select2({allowClear:true,placeholder:'- All Area -'}).on('change',()=>{opsiCV();draw()});jq('#cv').select2({allowClear:true,placeholder:'- All Conveyor -'}).on('change',pilihCV);jq('#tgl').select2({minimumResultsForSearch:Infinity}).on('change',pilihTgl)}
// sidebar ringkas di layar sempit, seperti script.js aplikasi
const nav=document.querySelector('nav');const lebar=()=>{nav.classList.remove('semi-nav');if(innerWidth<1199)nav.classList.add('semi-nav')};
addEventListener('resize',lebar);lebar();
document.querySelector('.header-toggle').addEventListener('click',()=>nav.classList.toggle('semi-nav'));
document.querySelector('.toggle-semi-nav')?.addEventListener('click',()=>nav.classList.remove('semi-nav'));
const H=window.claude?.hot;
H?.snapshot?.(()=>({V,run,sel,w:3}));
const start=d=>{if(d&&Array.isArray(d.V)&&d.w===3){V=d.V;run=d.run;sel=d.sel;pick=new Set();isi()}else mulai();draw()};
H?.ready?H.ready(start):start(H?.data??{});
}
