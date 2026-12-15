// English stays in the server cache. Only plain text on the public page is replaced.
(() => {
  'use strict';
  const bar = document.querySelector('#mirror-languages');
  if (!bar) return;
  const select = bar.querySelector('select');
  const status = bar.querySelector('[role=status]');
  const original = bar.querySelector('button');
  const codes = bar.dataset.codes.split(' ');
  const key = 'mirror-language';
  const token = document.querySelector('meta[name=mirror-csrf]').content;
  const labels = { en:'English', ig:'Igbo', yo:'Yorùbá', ha:'Hausa', ns:'Sesotho sa Leboa', zh:'中文', de:'Deutsch', fr:'Français', es:'Español' };
  // M2M100's internal Northern Sotho code is not a BCP 47 language tag.
  const languageTag = code => code === 'ns' ? 'nso' : code;
  const display = code => {
    if (labels[code]) return labels[code];
    try { return new Intl.DisplayNames([code], {type:'language'}).of(code); }
    catch { return code.toUpperCase(); }
  };
  const langs = codes.map(code => [code, display(code)]);
  for (const [code, name] of [...langs.slice(0,4), ...langs.slice(4).sort((a,b)=>a[1].localeCompare(b[1]))]) {
    const option = new Option(name, code);
    option.lang = languageTag(code);
    select.add(option);
  }
  let saved;
  try { saved = localStorage.getItem(key); } catch {}
  select.value = codes.includes(saved) ? saved : 'auto';
  bar.hidden = false;
  let revision = 0;
  let task;
  const changes = [];
  const skip = '#mirror-languages,script,style,noscript,svg,code,pre,textarea,select:not([name]),[contenteditable],[translate=no],.hp,.brand-logo,.reader-panel strong,.comment-author,.byline,[data-theme-toggle],.user-name';
  const glossary = {
    de:['Startseite','Politik','Nigeria','Afrika','Welt','Wirtschaft','Technologie','Gesundheit','Kultur','Sport','Anmelden','Mein Konto','Suche','Suchen','Anhören','Weitere','Alle Ressorts','Kostenlos anmelden oder registrieren','E-Mail-Adresse','Code per E-Mail senden','Weiterlesen','Kommentare','Kommentar veröffentlichen','Zum Inhalt springen','Newsletter','Themenseite auswählen'],
    fr:['Accueil','Politique','Nigeria','Afrique','Monde','Économie','Technologie','Santé','Culture','Sport','Connexion','Mon compte','Recherche','Rechercher','Écouter','Plus','Toutes les rubriques','Connexion ou inscription gratuite','Adresse e-mail','Recevoir un code','Continuer la lecture','Commentaires','Publier le commentaire','Aller au contenu','Lettre d’information','Choisir une rubrique'],
    es:['Inicio','Política','Nigeria','África','Mundo','Economía','Tecnología','Salud','Cultura','Deportes','Iniciar sesión','Mi cuenta','Búsqueda','Buscar','Escuchar','Más','Todas las secciones','Inicia sesión o regístrate gratis','Correo electrónico','Enviarme un código','Seguir leyendo','Comentarios','Publicar comentario','Saltar al contenido','Boletín','Ir a una sección'],
    ig:['Mbido','Ndọrọ ndọrọ ọchịchị','Naịjirịa','Afrịka','Ụwa','Azụmahịa','Teknụzụ','Ahụike','Omenala','Egwuregwu','Banye','Akaụntụ m','Chọọ','Chọọ','Gee ntị','Ọzọ','Ngalaba niile','Banye ma ọ bụ debanye aha n’efu','Adreesị ozi ịntanetị','Zitere m koodu','Gụọ n’ihu','Echiche ndị na-agụ akwụkwọ','Zipu echiche','Gaa na ọdịnaya','Akwụkwọ akụkọ','Gaa na ngalaba'],
    yo:['Ìbẹ̀rẹ̀','Ìṣèlú','Nàìjíríà','Áfíríkà','Àgbáyé','Òwò','Ìmọ̀ ẹ̀rọ','Ìlera','Àṣà','Eré ìdárayá','Wọlé','Àkọọ́lẹ̀ mi','Ṣàwárí','Ṣàwárí','Tẹ́tí','Sí i','Gbogbo ẹ̀ka'],
    ha:['Farko','Siyasa','Najeriya','Afirka','Duniya','Kasuwanci','Fasaha','Lafiya','Al’adu','Wasanni','Shiga','Asusuna','Bincike','Bincika','Saurara','Ƙari','Dukkan sassa']
  };
  const words = ['Home','Politics','Nigeria','Africa','World','Business','Technology','Health','Culture','Sport','Sign in','My account','Search','Search articles','Listen','More','All sections','Sign in or join free','Email address','Email me a code','Continue reading','Reader comments','Post comment','Skip to content','Newsletter','Jump to a section'];
  function split(text) {
    const parts = [];
    while (text.length > 420) {
      const prefix = text.slice(0,420);
      const stop = Math.max(prefix.lastIndexOf('. '),prefix.lastIndexOf('? '),prefix.lastIndexOf('! '));
      const cut = stop > 110 ? stop+1 : Math.max(1,prefix.lastIndexOf(' ') > 0 ? prefix.lastIndexOf(' ') : 419);
      parts.push(text.slice(0,cut));
      text = text.slice(cut).trimStart();
    }
    if (text) parts.push(text);
    return parts;
  }
  function collect(lang) {
    const pending = new Map();
    function entry(node, attr) {
      const el = attr ? node : node.parentElement;
      const raw = attr ? el.getAttribute(attr) : node.data;
      if (!el || !raw || el.closest(skip) || el.isContentEditable) return;
      const text = raw.trim();
      if (!/[a-z]{2}/i.test(text) || /^(https?:|www\.|[\w.+-]+@|The Naija Mirror$)/i.test(text)) return;
      if (el.tagName === 'OPTION' && !el.hasAttribute('value')) return;
      const parts = split(text);
      const target = parts.slice();
      let previous = raw;
      function write(value) {
        if ((attr ? el.getAttribute(attr) : node.data) !== previous) return;
        if (attr) el.setAttribute(attr,value);
        else node.data=value;
        previous=value;
      }
      changes.push(()=>write(raw));
      parts.forEach((part,i)=>{
        const apply = value=>{
          target[i]=value;
          write(raw.replace(text,()=>target.join(' ')));
        };
        const known = glossary[lang]?.[words.indexOf(part)];
        if (known) apply(known);
        else {
          if (!pending.has(part)) pending.set(part,[]);
          pending.get(part).push({el,apply});
        }
      });
    }
    const walker = document.createTreeWalker(document.body,NodeFilter.SHOW_TEXT);
    while(walker.nextNode()) entry(walker.currentNode);
    const title = document.querySelector('title');
    if (title?.firstChild) entry(title.firstChild);
    document.querySelectorAll('[placeholder],[aria-label],[alt],[title]').forEach(el=>{
      for (const attr of ['placeholder','aria-label','alt','title']) entry(el,attr);
    });
    return pending;
  }

  async function run() {
    const gen = ++revision;
    task?.abort();
    task = new AbortController();
    const signal = task.signal;
    while(changes.length) changes.pop()();
    const root = document.documentElement;
    root.lang='en';
    root.dir='ltr';
    original.hidden=true;
    status.textContent='';
    let lang = select.value;
    try {
      if (lang==='auto') {
        try {
          const response = await fetch('/edition/language',{cache:'no-store',signal});
          if(!response.ok) throw Error();
          lang=(await response.json()).language;
        } catch {
          lang=navigator.language.split('-')[0];
        }
      }
      if(gen!==revision || !codes.includes(lang)) return;
      select.options[0].textContent=select.value==='auto' ? 'Auto · '+display(lang) : 'Auto';
      if(lang==='en') return;
      root.lang=languageTag(lang);
      root.dir=['ar','fa','he','ps','sd','ur','yi'].includes(lang)?'rtl':'ltr';
      original.hidden=false;
      const label=display(lang)+' · '+({de:'Maschinell übersetzt',fr:'Traduction automatique',es:'Traducción automática',ar:'ترجمة آلية',pt:'Tradução automática'}[lang] || 'Machine translation');
      status.textContent=label+' …';
      const pending=collect(lang);
      let idle=0;
      while(pending.size && gen===revision) {
        const batch=[];
        let size=0;
        // Prioritise what the reader is looking at, including after scrolling.
        const near=[], rest=[];
        for (const [text,items] of pending) {
          const rect=items[0].el.getBoundingClientRect();
          (rect.height && rect.bottom>0 && rect.top<innerHeight*1.35 ? near : rest).push(text);
        }
        for(const text of near.concat(rest)) {
          if(batch.length>=48 || size+text.length>11000) break;
          batch.push(text);
          size+=text.length;
        }
        const res=await fetch('/edition/text',{method:'POST',signal,cache:'no-store',
          headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},
          body:JSON.stringify({lang,texts:batch})});
        if(!res.ok) throw Error();
        const {translations}=await res.json();
        if(gen!==revision) return;
        let done=0;
        batch.forEach((text,i)=>{
          const value=translations[i];
          if(typeof value!=='string' || !value) return;
          // Never substitute a different number into a news report.
          const digits=s=>s.replace(/[^0-9]/g,'');
          if(digits(text)===digits(value)) pending.get(text).forEach(item=>item.apply(value));
          pending.delete(text);
          done++;
        });
        idle=done ? 0 : idle+1;
        if(idle>45) throw Error();
        if(done<batch.length) await new Promise(resolve=>setTimeout(resolve,Math.min(2400,600+idle*250)));
      }
      if(gen===revision) status.textContent=label;
    } catch {
      if(gen===revision) status.textContent='Translation incomplete · English available';
    }
  }
  function choose(code) {
    select.value=code;
    try { if(code==='auto') localStorage.removeItem(key); else localStorage.setItem(key,code); } catch {}
    run();
  }
  original.addEventListener('click',()=>choose('en'));
  select.addEventListener('change',()=>choose(select.value));
  run();
})();
