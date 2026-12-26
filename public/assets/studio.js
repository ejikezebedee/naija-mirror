/*
 * The design studio of a T-shirt. Sizes are millimetres from the top left of the print area; x and y are the middle of an
 * object. This drawing only helps while designing: the server checks every save, and draws both the picture the customer
 * approves and the printer's file (App\Services\Studio).
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-studio]');
  if (!root) return;
  var set = JSON.parse(root.getAttribute('data-studio'));
  var find = function (q) { return root.querySelector(q); };
  var stage = find('[data-stage]'), status = find('[data-status]'), props = find('[data-props]');
  var sides = Object.keys(set.areas), side = sides[0], content = {sides: {}}, chosen = [], problems = [];
  var past = [], future = [], id = null, revision = 0, dirty = false, saving = null, timer = null, stuck = false;
  var era = 0; // goes up when another design is on the page: answers about the one before are no longer used
  var zoom = 1, grid = false, GRID = 5, sizes = {}, drag = null;
  var NS = 'http://www.w3.org/2000/svg';
  var pen = document.createElement('canvas').getContext('2d');
  root.hidden = false;

  function copy(v) { return JSON.parse(JSON.stringify(v)); }
  function here() { return content.sides[side] || (content.sides[side] = []); }
  function area() { return set.areas[side]; }
  function picked() { return here().filter(function (o) { return chosen.indexOf(o.id) >= 0; }); }
  function limit(v, a, b) { return Math.min(b, Math.max(a, v)); }
  function round(v) { return Math.round(v * 100) / 100; }
  function code() { return 'o' + Math.random().toString(36).slice(2, 10); }
  function tag(name, attributes, text) {
    var el = document.createElement(name);
    Object.keys(attributes || {}).forEach(function (k) { el.setAttribute(k, attributes[k]); });
    if (text !== undefined) el.textContent = text;
    return el;
  }
  function svg(name, attributes) {
    var el = document.createElementNS(NS, name);
    Object.keys(attributes || {}).forEach(function (k) { el.setAttribute(k, attributes[k]); });
    return el;
  }
  /* What was said is remembered here: on the page it may stand in another language. The same goes for the buttons below. */
  var told = null;
  function tell(text, wrong) { if (told !== text) { told = text; status.textContent = text; } status.classList.toggle('is-wrong', !!wrong); }
  /* For screen readers only: what was chosen or moved. */
  function say(text) { find('[data-say]').textContent = text; }
  function where(o) { return name(o) + ': ' + Math.round(o.x) + ' mm from the left, ' + Math.round(o.y) + ' mm from the top'; }
  /* Nothing can be changed while another design is on its way. */
  function wait(work) {
    root.inert = true; root.setAttribute('aria-busy', 'true');
    return work.finally(function () { root.inert = false; root.removeAttribute('aria-busy'); });
  }

  /* ---- Sizes, by the same sums as DesignPrint::letters() and DesignContent::extent() ---- */
  function measure(o, text) {
    pen.font = '200px studio-' + o.font;
    var m = pen.measureText(text);
    return {width: m.width * o.size / 200, above: m.actualBoundingBoxAscent * o.size / 200, below: m.actualBoundingBoxDescent * o.size / 200};
  }
  function pieces(text) {
    if (window.Intl && Intl.Segmenter) return Array.from(new Intl.Segmenter('en', {granularity: 'grapheme'}).segment(text), function (s) { return s.segment; });
    return text.match(/[^\u0300-\u036f][\u0300-\u036f]*/gu) || [];
  }
  function letters(o) {
    var length = measure(o, o.text).width, base = o.size * set.baseline, angle = Math.abs(o.curve) * Math.PI / 180;
    if (angle < 0.01) return [[o.text, -length / 2, base, 0]];
    var up = o.curve > 0 ? 1 : -1, radius = length / angle, before = '', from = 0;
    base -= up * radius * (1 - Math.cos(angle / 2)) / 2;
    return pieces(o.text).map(function (letter) {
      before += letter;
      var to = Math.max(from, measure(o, before).width), at = ((from + to) / 2 - length / 2) / radius, half = (to - from) / 2;
      from = to;
      return [letter, radius * Math.sin(at) - half * Math.cos(at), base + up * (radius * (1 - Math.cos(at)) - half * Math.sin(at)), up * at * 180 / Math.PI];
    });
  }
  function extent(o) {
    if (o.type !== 'text') return [o.w + (o.line || 0), o.h + (o.line || 0)];
    var m = measure(o, o.text), line = o.size * set.baseline, height = 2 * Math.max(m.above - line, m.below + line), angle = Math.abs(o.curve) * Math.PI / 180;
    if (angle < 0.01) return [m.width, height];
    var radius = m.width / angle, lean = Math.sin(angle / 2), letter = m.width / Array.from(o.text).length;
    return [2 * (radius + Math.max(m.above, m.below)) * lean + letter, height + radius * (1 - Math.cos(angle / 2)) + 2 * letter * lean];
  }

  /* ---- Drawing ---- */
  function drawing(o) {
    var g = svg('g', {transform: 'translate(' + o.x + ' ' + o.y + ') rotate(' + o.r + ')', opacity: o.o});
    if (o.type === 'text') {
      letters(o).forEach(function (l) {
        var t = svg('text', {transform: 'translate(' + l[1] + ' ' + l[2] + ') rotate(' + l[3] + ')', 'font-family': 'studio-' + o.font, 'font-size': o.size, fill: o.colour, 'xml:space': 'preserve'});
        t.textContent = l[0];
        g.appendChild(t);
      });
    } else if (o.type === 'image') {
      var c = o.crop, hole = svg('svg', {x: -o.w / 2, y: -o.h / 2, width: o.w, height: o.h, viewBox: [c[0], c[1], c[2], c[3]].join(' '), preserveAspectRatio: 'none', overflow: 'hidden'});
      hole.appendChild(svg('image', {width: 1, height: 1, preserveAspectRatio: 'none', href: set.base + '/files/' + o.file}));
      g.appendChild(hole);
    } else {
      var look = {fill: o.fill || 'none', stroke: o.stroke || 'none', 'stroke-width': o.line || 0};
      g.appendChild(svg(o.shape === 'rect' ? 'rect' : o.shape, Object.assign(look, o.shape === 'ellipse' ? {rx: o.w / 2, ry: o.h / 2} : o.shape === 'line' ? {x1: -o.w / 2, x2: o.w / 2, y1: 0, y2: 0} : {x: -o.w / 2, y: -o.h / 2, width: o.w, height: o.h})));
    }
    return g;
  }
  function draw() {
    var a = area(), edge = Math.max(a.w, a.h) * 0.06, W = a.w + 2 * edge, H = a.h + 2 * edge;
    var fit = Math.min(stage.clientWidth / W, stage.clientHeight / H) * zoom, dot = 1 / fit;
    var s = svg('svg', {viewBox: [-edge, -edge, W, H].join(' '), width: Math.floor(W * fit), height: Math.floor(H * fit)});
    s.appendChild(svg('rect', {x: -edge, y: -edge, width: W, height: H, fill: set.shirt, 'data-empty': ''}));
    here().forEach(function (o) {
      var g = drawing(o), e = extent(o), reach = 22 * dot;
      g.setAttribute('data-id', o.id);
      if (o.locked) g.setAttribute('data-locked', '');
      // Thin things are hard to hit with a finger.
      g.insertBefore(svg('rect', {x: -Math.max(e[0], reach) / 2, y: -Math.max(e[1], reach) / 2, width: Math.max(e[0], reach), height: Math.max(e[1], reach), fill: 'transparent'}), g.firstChild);
      s.appendChild(g);
    });
    // What lies outside is not printed: shown pale.
    s.appendChild(svg('path', {d: 'M' + -edge + ' ' + -edge + 'h' + W + 'v' + H + 'h' + -W + 'zM0 0v' + a.h + 'h' + a.w + 'V0z', fill: set.shirt, 'fill-opacity': 0.75, 'pointer-events': 'none'}));
    if (grid) {
      var lines = '';
      for (var x = GRID; x < a.w; x += GRID) lines += 'M' + x + ' 0v' + a.h;
      for (var y = GRID; y < a.h; y += GRID) lines += 'M0 ' + y + 'h' + a.w;
      s.appendChild(svg('path', {d: lines, stroke: '#7a8a7d', 'stroke-opacity': 0.35, 'stroke-width': dot, 'pointer-events': 'none'}));
    }
    [[0, '#b3121d', 'none'], [a.safe, '#0b7a3b', 6 * dot + ' ' + 4 * dot]].forEach(function (l) {
      [['#ffffff', 3], [l[1], 1.2]].forEach(function (c) {
        s.appendChild(svg('rect', {x: l[0], y: l[0], width: a.w - 2 * l[0], height: a.h - 2 * l[0], fill: 'none', stroke: c[0], 'stroke-width': c[1] * dot, 'stroke-dasharray': l[2], 'pointer-events': 'none'}));
      });
    });
    picked().forEach(function (o) {
      var e = extent(o), g = svg('g', {transform: 'translate(' + o.x + ' ' + o.y + ') rotate(' + o.r + ')'}), w = Math.max(e[0], 4 * dot), h = Math.max(e[1], 4 * dot);
      g.appendChild(svg('rect', {x: -w / 2, y: -h / 2, width: w, height: h, fill: 'none', stroke: '#1467c8', 'stroke-width': 2 * dot, 'pointer-events': 'none'}));
      if (chosen.length === 1 && !o.locked) {
        [['size', w / 2, h / 2], ['turn', 0, -h / 2 - 26 * dot]].forEach(function (k) {
          var c = svg('g', {'data-handle': k[0], transform: 'translate(' + k[1] + ' ' + k[2] + ')'});
          c.appendChild(svg('circle', {r: 22 * dot, fill: 'transparent'}));
          c.appendChild(svg('circle', {r: 8 * dot, fill: k[0] === 'turn' ? '#1467c8' : '#fff', stroke: '#1467c8', 'stroke-width': 2 * dot}));
          g.appendChild(c);
        });
      }
      s.appendChild(g);
    });
    // Replaced as a whole, but a finger that holds something keeps the stage itself.
    var left = stage.scrollLeft, top = stage.scrollTop;
    stage.replaceChildren(s);
    stage.scrollLeft = left; stage.scrollTop = top;
  }

  /* ---- The panel beside it ---- */
  function name(o) { return o.type === 'text' ? '“' + o.text + '”' : o.type === 'image' ? 'Picture' : {rect: 'Box', ellipse: 'Circle', line: 'Line'}[o.shape]; }
  function button(text, act, label) {
    var b = tag('button', {type: 'button', 'data-label': text}, text);
    if (label) b.setAttribute('aria-label', label);
    b.addEventListener('click', act);
    return b;
  }
  function field(text, input, change) {
    var l = tag('label', {}, text);
    l.appendChild(input);
    // Saved while typing too; one step of undo when the box is left.
    input.addEventListener('input', function () { change(input); if (JSON.stringify(content) !== last) later(); });
    input.addEventListener('change', function () { change(input); keep(); });
    return l;
  }
  function number(text, value, least, most, step, change) {
    return field(text, Object.assign(tag('input', {type: 'number', min: least, max: most, step: step, inputmode: 'decimal'}), {value: round(value)}), function (i) {
      var v = parseFloat(i.value);
      if (isFinite(v) && v >= least && v <= most) { change(v); draw(); }
    });
  }
  function slide(text, value, least, most, step, change) {
    return field(text, Object.assign(tag('input', {type: 'range', min: least, max: most, step: step}), {value: value}), function (i) { change(parseFloat(i.value)); draw(); });
  }
  function colour(text, value, change) {
    return field(text, Object.assign(tag('input', {type: 'color'}), {value: value}), function (i) { change(i.value); draw(); });
  }
  function row(items) { var d = tag('div', {'class': 'studio-row'}); items.forEach(function (i) { d.appendChild(i); }); return d; }
  function pair(a, b) { var d = tag('div', {'class': 'studio-pair'}); d.appendChild(a); d.appendChild(b); return d; }

  function panel() {
    var all = picked(), o = all[0];
    props.hidden = !o;
    props.replaceChildren();
    if (!o) return;
    var most = 2 * Math.max(area().w, area().h);
    if (all.length === 1 && !o.locked) {
      if (o.type === 'text') {
        props.appendChild(field('Text', Object.assign(tag('input', {maxlength: set.letters, 'data-text': ''}), {value: o.text}), function (i) { if (i.value.trim()) { o.text = i.value; draw(); } }));
        var font = tag('select');
        Object.keys(set.fonts).forEach(function (f) { font.appendChild(Object.assign(tag('option', {value: f}, set.fonts[f]), {selected: f === o.font})); });
        props.appendChild(field('Font', font, function (i) { o.font = i.value; draw(); }));
        props.appendChild(pair(number('Size (mm)', o.size, 1, most, 0.5, function (v) { o.size = v; }), colour('Colour', o.colour, function (v) { o.colour = v; })));
        props.appendChild(slide('Curve', o.curve, -180, 180, 5, function (v) { o.curve = v; }));
      } else {
        if (o.shape === 'line') props.appendChild(number('Length (mm)', o.w, 0.1, most, 0.5, function (v) { o.w = v; }));
        else props.appendChild(pair(number('Width (mm)', o.w, 1, most, 0.5, function (v) { if (o.type === 'image') o.h = o.h * v / o.w; o.w = v; }), number('Height (mm)', o.h, 1, most, 0.5, function (v) { if (o.type === 'image') o.w = o.w * v / o.h; o.h = v; })));
        if (o.type === 'image') {
          var c = o.crop, cut = tag('details'), was = copy(o);
          cut.appendChild(tag('summary', {}, 'Cut the picture'));
          [['Left', 0], ['Right', 2], ['Top', 1], ['Bottom', 3]].forEach(function (e) {
            var now = e[1] < 2 ? c[e[1]] : 1 - c[e[1] - 2] - c[e[1]];
            cut.appendChild(slide(e[0] + ' (%)', Math.round(now * 100), 0, 90, 1, function (v) {
              var k = e[1] % 2, end = o.crop[k] + o.crop[k + 2];
              if (e[1] < 2) { o.crop[k] = limit(v / 100, 0, end - 0.05); o.crop[k + 2] = end - o.crop[k]; } else o.crop[k + 2] = limit(1 - v / 100 - o.crop[k], 0.05, 1 - o.crop[k]);
              // What stays keeps its size on the shirt.
              o[k ? 'h' : 'w'] = Math.max(1, was[k ? 'h' : 'w'] / was.crop[k + 2] * o.crop[k + 2]);
            }));
          });
          props.appendChild(cut);
        } else {
          if (o.fill) props.appendChild(colour('Colour', o.fill, function (v) { o.fill = v; }));
          if (o.shape !== 'line') props.appendChild(row([button(o.fill ? 'No filling' : 'Fill it', function () { if (o.fill) { o.fill = null; o.stroke = o.stroke || '#16130f'; o.line = o.line || 2; } else o.fill = '#0a5a28'; done(); }),
            button(o.stroke ? 'No border' : 'Add a border', function () { if (o.stroke) { o.stroke = null; o.line = 0; o.fill = o.fill || '#0a5a28'; } else { o.stroke = '#16130f'; o.line = 2; } done(); })]));
          if (o.stroke) props.appendChild(pair(number(o.shape === 'line' ? 'Thickness (mm)' : 'Border (mm)', o.line, 0.1, 100, 0.1, function (v) { o.line = v; }), colour(o.shape === 'line' ? 'Colour' : 'Border colour', o.stroke, function (v) { o.stroke = v; })));
        }
      }
      props.appendChild(pair(number('Turn (°)', o.r, -360, 360, 1, function (v) { o.r = v; }), slide('See-through', Math.round((1 - o.o) * 100), 0, 95, 5, function (v) { o.o = 1 - v / 100; })));
    }
    var free = all.filter(function (p) { return !p.locked; });
    if (free.length) {
      props.appendChild(row([['Left', 0, -1], ['Middle', 0, 0], ['Right', 0, 1], ['Top', 1, -1], ['Centre', 1, 0], ['Bottom', 1, 1]].map(function (w) {
        return button(w[0], function () { align(free, w[1], w[2]); }, 'Move to the ' + w[0].toLowerCase() + (w[2] ? '' : w[1] ? ' from top to bottom' : ' from left to right'));
      })));
      props.appendChild(row([button('Copy it', twice), button('Forward', function () { layer(1); }), button('Backward', function () { layer(-1); }), button('Delete', remove)]));
    }
    props.appendChild(row([button(all.every(function (p) { return p.locked; }) ? 'Unlock' : 'Lock', function () {
      var lock = !all.every(function (p) { return p.locked; });
      all.forEach(function (p) { p.locked = lock; });
      done();
    })].concat(all.length > 1 ? [button('Group', function () { var g = code(); all.forEach(function (p) { p.group = g; }); done(); })] : []).concat(all.some(function (p) { return p.group; }) ? [button('Ungroup', function () { all.forEach(function (p) { p.group = null; }); chosen = [o.id]; done(); })] : [])));
  }
  function lists() {
    var layers = find('[data-layers]');
    layers.replaceChildren();
    here().slice().reverse().forEach(function (o) {
      var li = tag('li', {'data-of': o.id}), on = chosen.indexOf(o.id) >= 0;
      var b = button(name(o) + (o.locked ? ' (locked)' : ''), function () { choose(o.id, false); });
      b.setAttribute('aria-pressed', on);
      li.appendChild(b);
      li.appendChild(button(on ? '−' : '+', function () { choose(o.id, true); }, (on ? 'Leave out ' : 'Choose also ') + name(o)));
      layers.appendChild(li);
    });
    if (!here().length) layers.appendChild(tag('li', {'class': 'muted'}, 'Nothing yet. Add a text or a picture.'));
    find('[data-sides]').querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.value === side); });
    find('[data-do=undo]').disabled = !past.length;
    find('[data-do=redo]').disabled = !future.length;
    find('[data-do=check]').disabled = !printed().length;
    root.querySelectorAll('[data-add]').forEach(function (b) { b.disabled = here().length >= set.most; });
    find('[data-price]').textContent = price();
  }
  function warn(list, into) {
    var words = {resolution: 'is not sharp enough at this size. Make it smaller, or use a larger picture', text_size: 'is too small to print well', line: 'is too thin to print well', outside: 'goes over the edge. That part is not printed', safe: 'is very close to the edge'};
    into.replaceChildren();
    list.forEach(function (p) {
      var o = (content.sides[p.side] || []).filter(function (x) { return x.id === p.id; })[0];
      if (o) into.appendChild(tag('li', set.stops.indexOf(p.problem) >= 0 ? {'class': 'stops'} : {}, set.sides[p.side] + ': ' + name(o) + ' ' + words[p.problem] + '.'));
    });
  }
  function printed() { return sides.filter(function (s) { return (content.sides[s] || []).length; }); }
  function price() {
    var n = printed().length;
    return Object.keys(set.prices).map(function (c) { var v = (set.prices[c] + n * set.extra[c]) / 100; return (set.signs[c] || c) + v.toLocaleString('en', {minimumFractionDigits: v % 1 ? 2 : 0, maximumFractionDigits: 2}); }).join(' / ');
  }
  /* The lists are made anew, so the button that was just pressed gets the keyboard back. */
  function show() {
    var was = document.activeElement, li = was && was.closest('[data-of]'), inside = was && props.contains(was);
    var at = li ? Array.from(li.children).indexOf(was) : inside ? Array.from(props.querySelectorAll('button')).indexOf(was) : -1, label = was && was.getAttribute('data-label');
    draw(); panel(); lists(); warn(problems, find('[data-problems]'));
    if (!li && !inside || document.contains(was)) return;
    var all = Array.from(props.querySelectorAll('button')), of = li && find('[data-of="' + li.getAttribute('data-of') + '"]');
    (of ? of.children[at] : inside && at >= 0 && (all.filter(function (b) { var its = b.getAttribute('data-label'); return its === label || {Lock: 'Unlock', Unlock: 'Lock'}[label] === its; })[0] || all[Math.min(at, all.length - 1)]) || stage).focus({preventScroll: true});
  }

  /* ---- Changes, with undo ---- */
  var last = JSON.stringify(content);
  function keep() {
    var now = JSON.stringify(content);
    if (now === last) return;
    past.push(last); if (past.length > 100) past.shift();
    future = []; last = now;
    lists(); later();
  }
  function done() { keep(); show(); }
  function step(from, to) {
    if (!from.length) return;
    to.push(last); last = from.pop(); content = JSON.parse(last);
    chosen = chosen.filter(function (c) { return here().some(function (o) { return o.id === c; }); });
    show(); later();
  }
  function choose(which, more) {
    var o = here().filter(function (x) { return x.id === which; })[0];
    var family = !o ? [] : o.group ? here().filter(function (x) { return x.group === o.group; }).map(function (x) { return x.id; }) : [which];
    if (more) chosen = chosen.indexOf(which) >= 0 ? chosen.filter(function (c) { return family.indexOf(c) < 0; }) : chosen.concat(family);
    else chosen = family;
    show();
    say(picked().map(where).join('. ') || 'Nothing chosen');
  }
  function add(o) {
    var a = area();
    o = Object.assign({id: code(), x: a.w / 2, y: a.h / 2, r: 0, o: 1, locked: false, group: null}, o);
    here().push(o); chosen = [o.id]; done();
    return o;
  }
  function turned(o) {
    var e = extent(o), t = o.r * Math.PI / 180;
    return [(Math.abs(e[0] * Math.cos(t)) + Math.abs(e[1] * Math.sin(t))) / 2, (Math.abs(e[0] * Math.sin(t)) + Math.abs(e[1] * Math.cos(t))) / 2];
  }
  function align(all, axis, to) {
    var a = area(), k = axis ? 'y' : 'x', whole = axis ? a.h : a.w;
    var low = Math.min.apply(0, all.map(function (o) { return o[k] - turned(o)[axis]; })), high = Math.max.apply(0, all.map(function (o) { return o[k] + turned(o)[axis]; }));
    var move = to < 0 ? a.safe - low : to > 0 ? whole - a.safe - high : whole / 2 - (low + high) / 2;
    all.forEach(function (o) { o[k] = round(o[k] + move); });
    done(); say(all.map(where).join('. '));
  }
  function twice() {
    if (here().length + picked().length > set.most) return tell('One side holds ' + set.most + ' things at most.', true);
    var groups = {}, fresh = picked().map(function (o) {
      var c = copy(o); c.id = code(); c.x += 8; c.y += 8; c.locked = false;
      if (c.group) c.group = groups[c.group] = groups[c.group] || code();
      return c;
    });
    content.sides[side] = here().concat(fresh);
    chosen = fresh.map(function (o) { return o.id; });
    done();
  }
  function layer(by) {
    var all = here(), order = by > 0 ? all.map(function (o, i) { return i; }).reverse() : all.map(function (o, i) { return i; });
    order.forEach(function (i) {
      var j = i + by;
      if (chosen.indexOf(all[i].id) >= 0 && all[j] && chosen.indexOf(all[j].id) < 0) { var t = all[i]; all[i] = all[j]; all[j] = t; }
    });
    done();
    say(picked().map(function (o) { return name(o) + ': ' + (all.length - all.indexOf(o)) + ' from the top of ' + all.length; }).join('. '));
  }
  function remove() {
    content.sides[side] = here().filter(function (o) { return chosen.indexOf(o.id) < 0 || o.locked; });
    chosen = []; done(); stage.focus(); say('Deleted. Undo brings it back.');
  }

  /* ---- Mouse, finger and pen ---- */
  function point(e) {
    var s = stage.firstChild, m = s.getScreenCTM().inverse(), p = s.createSVGPoint();
    p.x = e.clientX; p.y = e.clientY;
    return p.matrixTransform(m);
  }
  /* A finger on an object or handle moves it; beside it, it scrolls the page. touch-action alone is not kept inside a drawing. */
  stage.addEventListener('touchstart', function (e) {
    if (drag || e.target.closest('[data-handle],[data-id]:not([data-locked])')) e.preventDefault();
  }, {passive: false});
  stage.addEventListener('pointerdown', function (e) {
    if (e.button || drag) return;
    var handle = e.target.closest('[data-handle]'), hit = e.target.closest('[data-id]'), p = point(e);
    // Before the drawing is replaced, so the finger is not lost with what it touched.
    if (handle || hit) stage.setPointerCapture(e.pointerId);
    if (handle) {
      drag = {kind: handle.getAttribute('data-handle'), from: p, was: copy(picked())};
    } else if (hit) {
      var which = hit.getAttribute('data-id');
      if (e.shiftKey || chosen.indexOf(which) < 0) choose(which, e.shiftKey);
      drag = {kind: 'move', from: p, was: copy(picked())};
    } else { if (chosen.length) { chosen = []; show(); } return; }
    drag.pointer = e.pointerId;
    stage.focus({preventScroll: true});
    e.preventDefault();
  });
  stage.addEventListener('pointermove', function (e) {
    if (!drag || e.pointerId !== drag.pointer) return;
    var p = point(e), most = 2 * Math.max(area().w, area().h);
    picked().forEach(function (o, i) {
      var w = drag.was[i];
      if (!w || o.locked) return;
      if (drag.kind === 'move') {
        o.x = limit(w.x + p.x - drag.from.x, -most / 2, most); o.y = limit(w.y + p.y - drag.from.y, -most / 2, most);
        if (grid && drag.was.length === 1) { o.x = Math.round(o.x / GRID) * GRID; o.y = Math.round(o.y / GRID) * GRID; }
        o.x = round(o.x); o.y = round(o.y);
      } else if (drag.kind === 'turn') {
        var turn = Math.atan2(p.y - w.y, p.x - w.x) * 180 / Math.PI + 90, near = Math.round(turn / 45) * 45;
        o.r = Math.round(Math.abs(turn - near) < 4 ? near : turn);
        if (o.r > 180) o.r -= 360;
      } else {
        var by = Math.hypot(p.x - w.x, p.y - w.y) / Math.max(1, Math.hypot(drag.from.x - w.x, drag.from.y - w.y));
        if (o.type === 'text') o.size = round(limit(w.size * by, 1, most));
        else { by = limit(by, 1 / Math.min(w.w, w.h || w.w), most / Math.max(w.w, w.h)); o.w = round(w.w * by); if (o.shape !== 'line') o.h = round(w.h * by); }
      }
    });
    draw();
  });
  ['pointerup', 'pointercancel'].forEach(function (n) {
    stage.addEventListener(n, function (e) { if (drag && e.pointerId === drag.pointer) { drag = null; done(); } });
  });
  stage.addEventListener('keydown', function (e) {
    var by = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]}[e.key];
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); return e.shiftKey ? step(future, past) : step(past, future); }
    if (!chosen.length) return;
    if (by) { picked().forEach(function (o) { if (!o.locked) { o.x = round(o.x + by[0] * (e.shiftKey ? 10 : 1)); o.y = round(o.y + by[1] * (e.shiftKey ? 10 : 1)); } }); e.preventDefault(); done(); say(picked().map(where).join('. ')); }
    if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); remove(); }
    if (e.key === 'Escape') { chosen = []; show(); }
  });

  /* ---- Saving ---- */
  function ask(method, path, body) {
    var form = body instanceof FormData;
    return fetch(set.base + path, {method: method, credentials: 'same-origin', body: body ? (form ? body : JSON.stringify(body)) : undefined,
      headers: Object.assign({Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=mirror-csrf]').content}, form || !body ? {} : {'Content-Type': 'application/json'})})
      .then(function (r) {
        return (r.status === 204 ? Promise.resolve({}) : r.json().catch(function () { return {}; })).then(function (data) {
          if (r.ok) return data;
          var first = data.errors && Object.values(data.errors)[0];
          var text = r.status === 419 ? 'You were away for a long time. Load this page again.' : r.status === 429 ? 'Too many tries. Wait a minute.' : r.status >= 500 || !(first || data.message) ? 'The site did not answer as it should. Try again.' : first ? first[0] : data.message;
          throw Object.assign(new Error(text), {status: r.status});
        });
      }, function () { throw Object.assign(new Error('No connection. Your design is saved when you are back online.'), {offline: true}); });
  }
  function later() {
    dirty = true;
    if (stuck) return;
    tell('Not saved yet…');
    clearTimeout(timer);
    timer = setTimeout(save, 1500);
  }
  /* One save at a time; a change made meanwhile is sent after it. */
  function save() {
    clearTimeout(timer);
    if (saving) return saving.then(function () { return dirty && !stuck ? save() : null; });
    if (!dirty) return Promise.resolve();
    dirty = false;
    tell('Saving…');
    var mine = era;
    var body = {content: content, name: find('[data-name]').value.trim() || 'My design'};
    var sent = id ? ask('PUT', '/designs/' + id, Object.assign(body, {revision: revision})) : ask('POST', '/designs', Object.assign(body, {product: set.product}));
    saving = sent.then(function (d) { saving = null; if (mine !== era) return; took(d); if (!dirty) tell('Saved.'); }, function (e) {
      saving = null;
      if (mine !== era) return;
      dirty = true;
      if (e.status === 409 || e.status === 419 || e.status === 404) stuck = true;
      if (e.offline || e.status >= 500 || e.status === 429) timer = setTimeout(save, 15000);
      tell(e.message, true);
      throw e;
    });
    saving.catch(function () {});
    return saving;
  }
  function took(d) {
    if (!id) history.replaceState(null, '', '?design=' + d.id);
    id = d.id; revision = d.revision; problems = d.problems;
    warn(problems, find('[data-problems]'));
    var list = find('[data-versions]');
    list.replaceChildren();
    d.versions.forEach(function (v) {
      var li = tag('li');
      li.appendChild(button(new Date(v.saved).toLocaleString(), function () {
        wait(ask('GET', '/designs/' + id + '/versions/' + v.revision)).then(function (old) { content = full(old.content); chosen = []; done(); }, function (e) { tell(e.message, true); });
      }));
      list.appendChild(li);
    });
    if (!d.versions.length) list.appendChild(tag('li', {'class': 'muted'}, 'None yet.'));
  }
  /* An empty list of sides arrives as []. */
  function full(c) { return {sides: Array.isArray(c.sides) ? {} : c.sides}; }
  function open(which) {
    clearTimeout(timer);
    return wait(ask('GET', '/designs/' + which)).then(function (d) {
      era++; id = null; took(d);
      content = full(d.content); last = JSON.stringify(content); past = []; future = []; chosen = []; dirty = false; stuck = false;
      find('[data-name]').value = d.name;
      if (!printed().includes(side) && printed().length) side = printed()[0];
      show();
      if (d.closed.length) tell(d.closed.join(', ') + ' can no longer be printed, so this design no longer has it.', true); else tell('Saved.');
    });
  }
  function designs() {
    ask('GET', '/designs').then(function (all) {
      var list = find('[data-designs]');
      list.replaceChildren();
      all.designs.filter(function (d) { return d.product === set.product; }).forEach(function (d) {
        var li = tag('li'), b = button(d.name, function () { wait(save()).then(function () { return open(d.id); }).catch(function (e) { tell(e.message, true); }); });
        if (d.id === id) b.setAttribute('aria-pressed', 'true');
        li.appendChild(b);
        li.appendChild(button('Delete', function (e) {
          if (!e.target.hasAttribute('data-sure')) { e.target.setAttribute('data-sure', ''); e.target.textContent = 'Sure?'; e.target.setAttribute('aria-label', 'Sure? Press again to delete ' + d.name); say('Press again to delete ' + d.name); return; }
          ask('DELETE', '/designs/' + d.id).then(function () { if (d.id === id) fresh(); find('[data-do=new]').focus(); designs(); say(d.name + ' is deleted'); }, function (x) { tell(x.message, true); });
        }, 'Delete ' + d.name));
        list.appendChild(li);
      });
    }, function (e) { tell(e.message, true); });
  }
  function fresh() {
    clearTimeout(timer); era++;
    find('[data-do=new]').textContent = 'Start a new one'; find('[data-do=new]').removeAttribute('data-sure');
    id = null; revision = 0; content = {sides: {}}; last = JSON.stringify(content); past = []; future = []; chosen = []; problems = []; dirty = false; stuck = false;
    find('[data-name]').value = 'My design'; find('[data-versions]').replaceChildren();
    history.replaceState(null, '', location.pathname); show(); tell('Nothing to save yet.');
  }
  find('[data-name]').addEventListener('input', function () { if (id) later(); });
  window.addEventListener('beforeunload', function (e) { if (dirty || saving) e.preventDefault(); });
  window.addEventListener('online', function () { if (dirty && !stuck) save().catch(function () {}); });
  root.querySelectorAll('details')[0].addEventListener('toggle', function (e) { if (e.target.open && e.target.contains(find('[data-designs]'))) designs(); }, true);

  /* ---- Buttons ---- */
  var upload = find('[data-upload]'), approve = find('[data-approve]'), adds = {
    text: function () { var a = area(); add({type: 'text', text: 'Your text', font: 'serif', size: round(Math.min(a.w / 8, a.h / 4)), colour: dark(set.shirt) ? '#ffffff' : '#16130f', curve: 0}); var i = props.querySelector('[data-text]'); i.focus(); i.select(); },
    image: function () { find('[data-upload-error]').textContent = ''; upload.showModal(); },
    rect: function () { shape('rect'); }, ellipse: function () { shape('ellipse'); }, line: function () { shape('line'); }
  };
  function dark(c) { var n = parseInt(c.slice(1), 16); return (n >> 16) * 0.3 + (n >> 8 & 255) * 0.59 + (n & 255) * 0.11 < 128; }
  function shape(kind) {
    var size = round(Math.min(area().w, area().h) / 3), ink = dark(set.shirt) ? '#ffffff' : '#0a5a28';
    add({type: 'shape', shape: kind, w: size, h: kind === 'line' ? 0 : size, fill: kind === 'line' ? null : ink, stroke: kind === 'line' ? ink : null, line: kind === 'line' ? 2 : 0});
  }
  /* A phone's photo can have more dots than the site takes; it is made smaller here, before it is sent. */
  function smaller(file) {
    if (!window.createImageBitmap) return Promise.resolve(file);
    return createImageBitmap(file).then(function (p) {
      var by = Math.min(1, Math.sqrt(set.maxDots / (p.width * p.height)));
      if (by === 1 && file.size <= set.maxBytes) return file;
      var c = document.createElement('canvas'), pen = c.getContext('2d'), photo = file.type === 'image/jpeg';
      c.width = Math.floor(p.width * by); c.height = Math.floor(p.height * by);
      pen.imageSmoothingQuality = 'high'; pen.drawImage(p, 0, 0, c.width, c.height);
      return new Promise(function (ok) { c.toBlob(function (blob) { ok(blob || file); }, photo ? 'image/jpeg' : 'image/png', 0.93); });
    }).catch(function () { return file; });
  }
  function busy(b, work) { b.disabled = true; return work.finally(function () { b.disabled = false; }); }
  var acts = {
    undo: function () { step(past, future); }, redo: function () { step(future, past); },
    'in': function () { zoom = Math.min(4, zoom * 1.25); draw(); }, out: function () { zoom = Math.max(0.5, zoom / 1.25); draw(); },
    grid: function (b) { grid = !grid; b.setAttribute('aria-pressed', grid); draw(); },
    full: function () { if (document.fullscreenElement) document.exitFullscreen(); else if (root.requestFullscreen) root.requestFullscreen().catch(function () {}); },
    'new': function (b) {
      wait(save()).then(fresh, function (e) {
        if (b.hasAttribute('data-sure')) return fresh();
        b.setAttribute('data-sure', '');
        b.textContent = 'Throw this design away';
        tell(e.message + ' This design is not saved. Press “Throw this design away” if you do not need it.', true);
        b.focus();
      });
    },
    upload: function (b) {
      var file = find('[data-file]').files[0], wrong = find('[data-upload-error]'), form = new FormData();
      wrong.textContent = !file ? 'Choose a picture first.' : !find('[data-rights]').checked ? 'Tick that you may use this picture.' : '';
      if (wrong.textContent) return;
      wrong.textContent = 'Checking the picture…';
      busy(b, smaller(file).then(function (ready) {
        if (ready.size > set.maxBytes) throw new Error('This picture is too large: ' + Math.floor(set.maxBytes / 1048576) + ' MB at most.');
        form.append('file', ready, file.name); form.append('rights', '1');
        return ask('POST', '/files', form);
      })).then(function (f) {
        var a = area(), by = Math.min(a.w * 0.6 / f.width, a.h * 0.6 / f.height);
        wrong.textContent = ''; find('[data-file]').value = ''; upload.close();
        add({type: 'image', file: f.id, w: round(Math.max(1, f.width * by)), h: round(Math.max(1, f.height * by)), crop: [0, 0, 1, 1]});
      }, function (e) { wrong.textContent = e.message; });
    },
    check: function (b) {
      dirty = dirty || !id;
      busy(b, save()).then(function () {
        var box = find('[data-pictures]');
        box.replaceChildren();
        printed().forEach(function (s) {
          var f = tag('figure'), i = tag('img', {alt: set.sides[s] + ' as it will be printed', src: set.base + '/designs/' + id + '/picture/' + s + '?r=' + revision});
          i.style.background = set.shirt;
          f.appendChild(i); f.appendChild(tag('figcaption', {}, set.sides[s])); box.appendChild(f);
        });
        var stops = problems.some(function (p) { return set.stops.indexOf(p.problem) >= 0; });
        warn(problems, find('[data-approve-problems]'));
        find('[data-approve-price]').textContent = price();
        find('[data-approve-error]').textContent = stops ? 'Correct what is marked in red first.' : '';
        if (find('[data-approve-rights]')) { find('[data-approve-rights]').checked = false; find('[data-do=approve]').disabled = stops; }
        approve.showModal();
      }, function () {});
    },
    close: function () { approve.close(); },
    approve: function (b) {
      var wrong = find('[data-approve-error]'), cart = find('[data-cart]');
      if (!cart.reportValidity()) return;
      wrong.textContent = find('[data-approve-rights]').checked ? '' : 'Tick the box first.';
      if (wrong.textContent) return;
      busy(b, ask('POST', '/designs/' + id + '/approve', {revision: revision, rights: true})).then(function (a) {
        cart.elements.artwork.value = a.artwork;
        cart.submit();
      }, function (e) { wrong.textContent = e.message; });
    },
    share: function (b) {
      busy(b, fetch(set.base + '/designs/' + id + '/picture/' + printed()[0] + '?r=' + revision, {credentials: 'same-origin'}).then(function (r) { if (!r.ok) throw new Error(); return r.blob(); })).then(function (blob) {
        var file = new File([blob], 'my-design.png', {type: 'image/png'});
        if (navigator.canShare && navigator.canShare({files: [file]})) return navigator.share({files: [file], title: 'My design'}).catch(function () {});
        var a = tag('a', {download: 'my-design.png'});
        a.href = URL.createObjectURL(blob); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
      }).catch(function () { find('[data-approve-error]').textContent = 'The picture could not be made. Try again.'; });
    }
  };
  root.addEventListener('click', function (e) {
    var b = e.target.closest('[data-do],[data-add]');
    if (!b) return;
    if (b.hasAttribute('data-add')) adds[b.getAttribute('data-add')](); else acts[b.getAttribute('data-do')](b);
  });
  props.addEventListener('submit', function (e) { e.preventDefault(); });
  root.querySelectorAll('dialog form').forEach(function (f) { f.addEventListener('submit', function (e) { if (!e.submitter || e.submitter.value !== 'cancel') e.preventDefault(); }); });
  document.addEventListener('fullscreenchange', function () { find('[data-do=full]').setAttribute('aria-pressed', !!document.fullscreenElement); draw(); });
  if (!root.requestFullscreen) find('[data-do=full]').hidden = true;
  sides.forEach(function (s) { var b = button(set.sides[s], function () { side = s; chosen = []; show(); }); b.value = s; find('[data-sides]').appendChild(b); });
  if (sides.length < 2) find('[data-sides]').hidden = true;
  window.addEventListener('resize', draw);

  /* Letters are measured, so the fonts come first. */
  Promise.all(Object.keys(set.fonts).map(function (f) { return document.fonts.load('200px studio-' + f, 'Naija'); })).catch(function () {}).then(function () {
    var asked = new URLSearchParams(location.search).get('design');
    show();
    if (asked) open(asked).catch(function (e) { history.replaceState(null, '', location.pathname); tell(e.status === 404 ? 'This design is not on this device. Sign in if you saved it in your account.' : e.message, true); });
  });
})();
