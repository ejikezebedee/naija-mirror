// English stays in the server cache. Only plain text on the public page is replaced.
(() => {
  'use strict';
  const bar = document.querySelector('#mirror-languages');
  if (!bar) return;
  const select = bar.querySelector('select');
  const status = bar.querySelector('[role=status]');
  const original = bar.querySelector('[data-original]');
  const note = bar.querySelector('.language-note');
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
  // The note lies over the page: its height goes to the end of the page, and it stands above the question about cookies.
  for (const [name,el,more] of [['--language-note',note,0],['--consent-room',document.querySelector('.consent'),24]]) {
    if (el && window.ResizeObserver) new ResizeObserver(()=>document.documentElement.style.setProperty(name,(el.offsetHeight ? el.offsetHeight+more : 0)+'px')).observe(el);
  }
  // A pressed button goes with the note. The keyboard goes on from the language box, or from the page when that is in a closed menu.
  const hideNote = () => {
    if (note.contains(document.activeElement)) {
      const main = document.querySelector('#main');
      const next = select.checkVisibility?.() === false && main ? main : select;
      if (next === main) main.tabIndex = -1;
      next.focus({preventScroll:true});
    }
    note.hidden = true;
  };
  let revision = 0;
  let task;
  let shown = null; // the language on the page now, when it is not English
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
  const words = ['Home','Politics','Nigeria','Africa','World','Business','Technology','Health','Culture','Sport','Sign in','My account','Search','Search articles','Listen','More','All sections','Sign in or join free','Email address','Email me a code','Continue reading','Reader comments','Post comment','Skip to content','Newsletter','Headline news','Pause','Play'];
  // Exact translation memory. A changed source never reuses a previous translation.
  const reporting = new Map([
    ["Nigerian equities fall as NGX All-Share Index slips 0.25% to 225,958.05", {
      de: "Nigerianische Aktien geben nach – NGX All-Share Index fällt um 0,25 % auf 225.958,05 Punkte",
      fr: "Les actions nigérianes reculent, l’indice NGX All-Share baisse de 0,25 % à 225 958,05 points"
    }],
    ["The NGX All-Share Index closed at 225,958.05 on 14 December, Tribune Online reported, after N13.84 trillion was wiped off market value in the week before.", {
      de: "Laut Tribune Online schloss der NGX All-Share Index am 14. Dezember bei 225.958,05 Punkten. In der Vorwoche war der Marktwert um 13,84 Billionen Naira gesunken.",
      fr: "Selon Tribune Online, l’indice NGX All-Share a clôturé à 225 958,05 points le 14 décembre après une perte de capitalisation de 13 840 milliards de nairas la semaine précédente."
    }],
    ["The Nigerian Exchange's All-Share Index declined by 0.25% on 14 December 2026 and closed at 225,958.05 points, Tribune Online reported.", {
      de: "Der All-Share Index der nigerianischen Börse fiel am 14. Dezember 2026 um 0,25 % und schloss bei 225.958,05 Punkten, wie Tribune Online berichtete.",
      fr: "L’indice All-Share de la Bourse du Nigeria a reculé de 0,25 % le 14 décembre 2026 pour clôturer à 225 958,05 points, selon Tribune Online."
    }],
    ["The slide came after a heavy fall in the preceding week. Nairametrics reported that N13.84 trillion was wiped off the market value of NGX-listed equities, and Daily Trust likewise reported that investors lost about N13.84 trillion within the week. Daily Trust said sustained selling pressure drove the equities lower over that period.", {
      de: "Dem Rückgang waren bereits in der Vorwoche starke Verluste vorausgegangen. Nairametrics zufolge sank der Marktwert der an der NGX notierten Aktien um 13,84 Billionen Naira. Auch Daily Trust berichtete von Verlusten der Anleger in Höhe von rund 13,84 Billionen Naira binnen einer Woche. Laut Daily Trust drückte anhaltender Verkaufsdruck die Kurse in diesem Zeitraum.",
      fr: "Ce repli fait suite à une forte baisse la semaine précédente. Selon Nairametrics, les actions cotées à la NGX ont perdu 13 840 milliards de nairas de capitalisation. Daily Trust a également estimé les pertes des investisseurs à environ 13 840 milliards de nairas en une semaine. Le journal attribue ce recul à une pression vendeuse persistante."
    }],
    ["Nairametrics said market watchers pointed to profit booking following the year's strong gains, together with pre-election caution, as what lay behind the decline. The outlet added that near-term share prices would likely be affected by yields on fixed income and by macro data.", {
      de: "Laut Nairametrics führten Marktbeobachter den Rückgang auf Gewinnmitnahmen nach den starken Kursgewinnen des Jahres sowie auf die Vorsicht vor den Wahlen zurück. Kurzfristig dürften die Renditen festverzinslicher Anlagen und die Konjunkturdaten die Aktienkurse beeinflussen, so das Medium.",
      fr: "Selon Nairametrics, les observateurs du marché attribuent ce recul aux prises de bénéfices après les fortes hausses de l’année et à la prudence avant les élections. Les rendements des placements à revenu fixe et les données macroéconomiques devraient peser sur l’évolution des cours à court terme, ajoute le média."
    }]
  ]);
  // Place values and currencies can change meaning even when all digits match.
  const financial = /[₦$€£¥₹%]|\b(?:N|NGN|USD|GBP|EUR)\s*\d|\b(?:trillion|billion|million|naira|dollars?|euros?|pounds?|per\s*cent|basis points?|stock market|equities|share prices?|market value|exchange rate|all-share|stock index)\b/i;
  const caution = {
    fr:'Traduction automatique imparfaite. Vérifiez la version originale.',
    de:'Automatische Übersetzung kann Fehler enthalten. Bitte Original prüfen.',
    es:'La traducción automática puede contener errores. Consulte el original.',
    pt:'A tradução automática pode conter erros. Consulte o original.',
    ar:'قد تحتوي الترجمة الآلية على أخطاء. راجع النص الأصلي.'
  };
  // Our own words for the fixed sentences of the shop (public/assets/phrases). A sentence may have gaps: "Order {1}.",
  // "{1#} of {2#}" for numbers only.
  let phrases = null;
  async function learn(lang, signal) {
    phrases = null;
    if (!(bar.dataset.phrases || '').split(' ').includes(lang)) return;
    try {
      const read = async name=>{
        const response = await fetch('/assets/phrases/'+name+'.json?v='+bar.dataset.version,{signal});
        return response.ok ? response.json() : null;
      };
      const list = await read(lang);
      if (!list) return;
      // Short words like "Back" mean something else in the design studio, so that part has a list of its own.
      const part = document.querySelector('[data-phrases-live]')?.dataset.phrasesLive;
      if (part) Object.assign(list,await read(part+'-'+lang));
      const gaps = Object.keys(list).filter(k=>k.includes('{')).sort((a,b)=>b.length-a.length).map(k=>({
        names:k.match(/\{\d#?\}/g), value:list[k],
        rule:new RegExp('^'+k.split(/(\{\d#?\})/).map(s=>/^\{\d#\}$/.test(s)?'(\\d+)':/^\{\d\}$/.test(s)?'(.+?)':s.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('')+'$','u')
      }));
      phrases = {list,gaps};
    } catch (error) { if (signal.aborted) throw error; }
  }
  function phrase(text) {
    if (!phrases) return;
    if (Object.hasOwn(phrases.list,text)) return phrases.list[text];
    for (const {names,value,rule} of phrases.gaps) {
      const said = text.match(rule);
      if (said) return value.replace(/\{\d#?\}/g,gap=>{ const part = said[names.indexOf(gap)+1]; return phrase(part) ?? part; });
    }
  }
  function country(el, lang) {
    const code = el.dataset.country || (el.tagName === 'OPTION' && /country$/.test(el.closest('select')?.autocomplete || '') ? el.value : '');
    if (!code) return;
    try { return new Intl.DisplayNames([languageTag(lang)],{type:'region',fallback:'none'}).of(code); } catch {}
  }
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
  function collect(lang, within = document.body) {
    const pending = new Map();
    let retained = false;
    // Names of products and collections are marked on the page. A machine never gets a hidden label with such a name in it.
    const names = [...document.querySelectorAll('main [translate=no],.room-feature [translate=no]')].map(el=>el.textContent.trim()).filter(name=>name.length>3);
    function entry(node, attr) {
      const el = attr ? node : node.parentElement;
      const raw = attr ? el.getAttribute(attr) : node.data;
      if (!el || !raw || el.closest(skip) || el.isContentEditable) return;
      const text = raw.trim();
      if (!/[a-z]{2}/i.test(text) || /^(https?:|www\.|[\w.+-]+@|The Naija Mirror$)/i.test(text)) return;
      if (el.tagName === 'OPTION' && !el.hasAttribute('value')) return;
      const fixed = reporting.get(text)?.[lang] || (attr ? undefined : country(el,lang)) || phrase(text.replace(/\s+/g,' '));
      if (!fixed && attr && names.some(name=>text.includes(name))) return;
      if (!fixed && (reporting.has(text) || financial.test(text))) {
        retained = true;
        return;
      }
      const parts = fixed ? [text] : split(text);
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
        const known = fixed || glossary[lang]?.[words.indexOf(part)];
        if (known) apply(known);
        else {
          if (!pending.has(part)) pending.set(part,[]);
          pending.get(part).push({el,apply});
        }
      });
    }
    const walker = document.createTreeWalker(within,NodeFilter.SHOW_TEXT);
    while(walker.nextNode()) entry(walker.currentNode);
    const title = within === document.body && document.querySelector('title');
    if (title?.firstChild) entry(title.firstChild);
    within.querySelectorAll('[placeholder],[aria-label],[alt],[title]').forEach(el=>{
      for (const attr of ['placeholder','aria-label','alt','title']) entry(el,attr);
    });
    return {pending,retained};
  }

  // Parts of a page that a script fills later. Only our own words are used there, never a machine.
  let watcher = null;
  function watch() {
    watcher?.disconnect();
    watcher = null;
    const parts = document.querySelectorAll('[data-phrases-live]');
    if (!phrases || !parts.length) return;
    const written = new WeakMap();
    function text(node) {
      const raw = node.data, el = node.parentElement;
      if (!el || !raw.trim() || written.get(node) === raw || el.closest(skip)) return;
      const value = phrase(raw.trim().replace(/\s+/g,' '));
      if (!value || value === raw.trim()) return;
      const next = raw.replace(raw.trim(),()=>value);
      written.set(node,next);
      node.data = next;
      changes.push(()=>{ if (node.data === next) node.data = raw; });
    }
    function label(el) {
      const raw = el.getAttribute('aria-label');
      if (!raw || written.get(el) === raw || el.closest(skip)) return;
      const value = phrase(raw);
      if (!value || value === raw) return;
      written.set(el,value);
      el.setAttribute('aria-label',value);
      changes.push(()=>{ if (el.getAttribute('aria-label') === value) el.setAttribute('aria-label',raw); });
    }
    function all(node) {
      if (node.nodeType === Node.TEXT_NODE) return text(node);
      if (node.nodeType !== Node.ELEMENT_NODE) return;
      label(node);
      node.querySelectorAll('[aria-label]').forEach(label);
      const walker = document.createTreeWalker(node,NodeFilter.SHOW_TEXT);
      while(walker.nextNode()) text(walker.currentNode);
    }
    watcher = new MutationObserver(list=>{
      for (const {type,target,addedNodes} of list) {
        if (type === 'childList') addedNodes.forEach(all);
        else if (type === 'characterData') text(target);
        else label(target);
      }
    });
    parts.forEach(part=>watcher.observe(part,{childList:true,subtree:true,characterData:true,attributes:true,attributeFilter:['aria-label']}));
  }

  // Words somebody agrees to are never translated here: the shop wrote them in some languages. The box sends the mark of the words
  // that stand beside it, and a tick for other words does not count.
  function agree(lang) {
    document.querySelectorAll('input[data-agree]').forEach(box=>{
      const all = [...box.closest('label').querySelectorAll('[data-agree-in]')];
      const own = all.find(words=>words.dataset.agreeIn===lang) || all.find(words=>words.dataset.agreeIn==='en');
      all.forEach(words=>{ words.hidden = words!==own; });
      if (box.value===own.dataset.mark) return;
      box.value=own.dataset.mark;
      box.checked=false;
    });
  }

  async function run() {
    const gen = ++revision;
    task?.abort();
    task = new AbortController();
    const signal = task.signal;
    watcher?.disconnect();
    while(changes.length) changes.pop()();
    shown=null;
    const root = document.documentElement;
    root.lang='en';
    root.dir='ltr';
    hideNote();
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
      // The checkout tells the shop, so its emails come in the same language.
      document.querySelectorAll('input[data-language]').forEach(input=>{ input.value=lang; });
      agree(lang);
      if(lang==='en') return;
      root.lang=languageTag(lang);
      root.dir=['ar','fa','he','ps','sd','ur','yi'].includes(lang)?'rtl':'ltr';
      original.hidden=false;
      note.hidden=false;
      await learn(lang,signal);
      if(gen!==revision) return;
      shown=lang;
      const {pending,retained}=collect(lang);
      watch();
      let partial=retained;
      const label=display(lang)+' · '+(caution[lang] || 'Machine translation can be wrong. Check the original.');
      status.textContent=label+' …';
      partial = await fill(pending,lang,gen,signal) || partial;
      if(gen===revision) status.textContent=label+(partial ? ' '+({de:'Einige Passagen bleiben auf Englisch.',fr:'Certains passages restent en anglais.'}[lang] || 'Some passages remain in English.') : '');
    } catch {
      if(gen===revision) status.textContent='Translation incomplete · English available';
    }
  }
  // Asks for what is missing, a piece at a time, and says whether something had to stay in English.
  async function fill(pending, lang, gen, signal) {
      let partial=false;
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
          if(batch.length>=(near.length ? Math.min(32,near.length) : 48) || size+text.length>11000) break;
          batch.push(text);
          size+=text.length;
        }
        const res=await fetch('/edition/text',{method:'POST',signal,cache:'no-store',
          headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},
          body:JSON.stringify({lang,texts:batch})});
        if(!res.ok) throw Error();
        const {translations}=await res.json();
        if(gen!==revision) return partial;
        let done=0;
        batch.forEach((text,i)=>{
          const value=translations[i];
          if(typeof value!=='string' || !value) return;
          // Never substitute a different number into a news report.
          const digits=s=>s.replace(/[^0-9]/g,'');
          if(digits(text)===digits(value) && !financial.test(value)) pending.get(text).forEach(item=>item.apply(value));
          else partial=true;
          pending.delete(text);
          done++;
        });
        idle=done ? 0 : idle+1;
        if(idle>45) throw Error();
        if(done<batch.length) await new Promise(resolve=>setTimeout(resolve,Math.min(2400,600+idle*250)));
      }
      return partial;
  }
  // Parts of the shop that came after the page opened (site.js, shop.js): the cart, a quick look, suggestions.
  document.addEventListener('nm-translate', async event => {
    if (!shown) return;
    const [lang, gen] = [shown, revision];
    for (const part of event.detail) {
      try { await fill(collect(lang,part).pending,lang,gen,task.signal); } catch { /* it stays in English */ }
    }
  });
  function choose(code) {
    select.value=code;
    try { if(code==='auto') localStorage.removeItem(key); else localStorage.setItem(key,code); } catch {}
    run();
  }
  original.addEventListener('click',()=>choose('en'));
  // Only the note goes, for this page: the translation stays, and the way back is in the language box.
  note.querySelector('[data-note-close]').addEventListener('click',hideNote);
  select.addEventListener('change',()=>choose(select.value));
  run();
})();
