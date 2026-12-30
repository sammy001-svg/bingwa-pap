(() => {
  const root = document.documentElement, all = (s, f) => document.querySelectorAll(s).forEach(f);

  // Phone menu
  const open = document.getElementById('open'), shade = document.getElementById('shade');
  const drawer = on => { root.classList.toggle('open', on); shade.hidden = !on; open.setAttribute('aria-expanded', on); on ? document.querySelector('.side a').focus() : open.focus(); };
  open.onclick = () => drawer(true);
  shade.onclick = () => drawer(false);
  document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    if (root.classList.contains('open')) drawer(false);
    all('.menu[open]', m => { m.open = false; });
  });
  document.addEventListener('click', e => all('.menu[open]', m => { if (!m.contains(e.target)) m.open = false; }));

  // Dark or light. Remembered on this device; the server reads it so the page never flashes.
  document.getElementById('theme').onclick = () => {
    const light = root.dataset.theme !== 'light';
    light ? root.dataset.theme = 'light' : delete root.dataset.theme;
    document.cookie = `theme=${light ? 'light' : 'dark'};path=/;max-age=31536000;samesite=lax${location.protocol === 'https:' ? ';secure' : ''}`;
  };

  // Cards lean towards the mouse. Not on touch screens, and not for people who asked for less movement.
  if (matchMedia('(hover: hover) and (prefers-reduced-motion: no-preference)').matches) all('[data-tilt]', card => {
    card.onpointermove = e => {
      const r = card.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height, set = (k, v) => card.style.setProperty(k, v);
      set('--ry', `${(x - .5) * 12}deg`); set('--rx', `${(.5 - y) * 12}deg`); set('--mx', `${x * 100}%`); set('--my', `${y * 100}%`);
    };
    card.onpointerleave = () => ['--rx', '--ry'].forEach(k => card.style.removeProperty(k));
  });

  // Ask before anything that is hard to undo, and never send a form twice.
  document.addEventListener('submit', e => {
    const f = e.target, ask = e.submitter?.dataset.confirm;
    if (f.dataset.sent || (ask && !confirm(ask))) return e.preventDefault();
    if (f.method === 'post') f.dataset.sent = 1;
  });
  addEventListener('pageshow', () => all('form[data-sent]', f => delete f.dataset.sent));

  all('[data-copy]', b => { b.onclick = async () => { try { await navigator.clipboard.writeText(b.dataset.copy); b.lastChild.textContent = 'Copied'; } catch { prompt('Copy this link', b.dataset.copy); } }; });

  // Starts a text from a ready one, such as the menu steps of another bundle.
  all('[data-fill]', pick => {
    const box = document.getElementById(pick.dataset.fill);
    pick.onchange = () => {
      if (pick.value && (!box.value.trim() || confirm('Replace the steps that are there now?'))) box.value = pick.value;
      pick.value = '';
      box.focus();
    };
  });

  all('[data-print]', b => { b.onclick = () => print(); });

  // Tokens by number: show what it costs while typing.
  all('[data-each]', box => {
    const n = box.querySelector('input[type=number]'), pick = box.querySelector('input[type=radio]'), out = box.querySelector('output'), each = +box.dataset.each;
    const show = () => { out.textContent = n.value >= 10 ? 'KES ' + Math.ceil(Math.floor(n.value) * each / 100).toLocaleString('en-KE') : ''; };
    n.oninput = () => { pick.checked = true; show(); };
    n.onfocus = () => { pick.checked = true; };
    show();
  });

  // The poster is a drawing; people need a normal picture to post and print.
  all('[data-poster]', box => {
    const art = document.getElementById('poster'), name = box.dataset.poster, bad = box.querySelector('[data-error]'), at = what => box.querySelector(`[data-do=${what}]`);
    const picture = async () => {
      const img = new Image(1080, 1440);
      img.src = art.src;
      await img.decode();
      const c = document.createElement('canvas');
      c.width = 1620; c.height = 2160;
      const pen = c.getContext('2d');
      pen.drawImage(img, 0, 0, c.width, c.height);
      // Safari draws the text only once the font inside the picture is awake.
      await new Promise(r => setTimeout(r, 250));
      pen.drawImage(img, 0, 0, c.width, c.height);
      return new Promise((ok, no) => c.toBlob(b => b ? ok(new File([b], name, { type: 'image/png' })) : no(), 'image/png'));
    };
    const run = job => async e => {
      const b = e.currentTarget;
      b.disabled = true; bad.hidden = true;
      try { await job(); } catch (x) { bad.hidden = x?.name === 'AbortError'; }
      b.disabled = false;
    };
    at('save').onclick = run(async () => {
      const a = document.createElement('a');
      a.href = URL.createObjectURL(await picture()); a.download = name; a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    });
    at('print').onclick = () => print();
    // Made ahead of time: phones only open the share menu straight after a tap.
    if (navigator.canShare) picture().then(file => {
      if (!navigator.canShare({ files: [file] })) return;
      at('share').hidden = false;
      at('share').onclick = run(() => navigator.share({ files: [file] }));
    }).catch(() => {});
  });

  // Waiting for an M-Pesa payment: reload as soon as it is settled.
  all('[data-watch]', box => {
    const began = Date.now(), slow = box.querySelector('[data-slow]');
    const ask = async () => {
      try {
        const reply = await fetch(box.dataset.watch, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (reply.status === 401 || (reply.ok && (await reply.json()).status !== 'pending')) return location.reload();
      } catch { /* No signal for a moment; ask again. */ }
      const waited = Date.now() - began;
      if (waited > 60000) slow.hidden = false;
      if (waited < 900000) setTimeout(ask, waited < 120000 ? 3000 : 15000);
    };
    setTimeout(ask, 3000);
  });

  // Line charts
  const el = (tag, at, text) => { const n = document.createElementNS('http://www.w3.org/2000/svg', tag); for (const k in at) n.setAttribute(k, at[k]); if (text !== undefined) n.textContent = text; return n; };
  const nice = max => { const p = 10 ** Math.floor(Math.log10(max)); return [.1, .2, .25, .5, 1, 2].map(m => m * p).find(s => max / s <= 5 && s % 1 === 0) || 1; };
  const short = (v, top) => top >= 10000 ? (v ? +(v / 1000).toFixed(1) + 'K' : '0') : v.toLocaleString('en-KE');
  all('.chart', box => {
    const data = JSON.parse(box.dataset.points), svg = box.querySelector('svg'), tip = box.querySelector('.tip');
    let metric = 'cents', at = -1, draw = () => {};
    const render = () => {
      const w = box.clientWidth, h = 270, value = d => d[metric] === null ? null : metric === 'cents' ? d.cents / 100 : d.orders;
      if (!w) return;
      const max = Math.max(...data.map(d => value(d) ?? 0)), step = max ? nice(max) : 1, top = step * Math.max(1, Math.ceil(max / step));
      const L = 46, R = 12, T = 12, B = 28, x = i => data.length > 1 ? L + i * (w - L - R) / (data.length - 1) : (L + w - R) / 2, y = v => T + (h - T - B) * (1 - v / top);
      svg.setAttribute('viewBox', `0 0 ${w} ${h}`); svg.replaceChildren();
      const fade = el('linearGradient', { id: 'light', x1: 0, x2: 0, y1: 0, y2: 1 });
      fade.append(el('stop', { offset: 0, 'stop-opacity': .34 }), el('stop', { offset: 1, 'stop-opacity': 0 }));
      svg.append(fade);
      for (let v = 0; v <= top + step / 2; v += step) svg.append(el('line', { class: 'grid', x1: L, x2: w - R, y1: y(v), y2: y(v) }), el('text', { x: L - 8, y: y(v) + 4, 'text-anchor': 'end' }, short(v, top)));
      const every = Math.ceil(data.length / Math.max(2, Math.floor((w - L) / 72)));
      data.forEach((d, i) => { if ((data.length - 1 - i) % every === 0) svg.append(el('text', { x: x(i), y: h - 6, 'text-anchor': i === data.length - 1 && i ? 'end' : i ? 'middle' : 'start' }, d.label)); });
      const pts = data.map((d, i) => [x(i), value(d), i]).filter(p => p[1] !== null), path = pts.map((p, n) => `${n ? 'L' : 'M'}${p[0]} ${y(p[1])}`).join('');
      if (!pts.length) return;
      const last = pts[pts.length - 1];
      if (pts.length > 1) svg.append(el('path', { class: 'area', d: `${path}L${last[0]} ${y(0)}L${pts[0][0]} ${y(0)}Z` }), el('path', { class: 'line', d: path }));
      const cross = el('line', { class: 'cross', y1: T, y2: y(0) }), dot = el('circle', { class: 'dot', r: 5 });
      svg.append(cross, dot);
      draw = i => {
        at = i; const p = pts[i < 0 ? pts.length - 1 : Math.min(i, pts.length - 1)];
        dot.setAttribute('cx', p[0]); dot.setAttribute('cy', y(p[1])); cross.setAttribute('x1', p[0]); cross.setAttribute('x2', p[0]); cross.style.display = i < 0 ? 'none' : ''; tip.hidden = i < 0;
        if (i < 0) return;
        const d = data[p[2]], big = document.createElement('b'); big.textContent = metric === 'cents' ? d.money : `${d.orders.toLocaleString('en-KE')} ${box.dataset.unit}`;
        tip.replaceChildren(big, `${d.label}, ${metric === 'cents' ? `${d.orders.toLocaleString('en-KE')} ${box.dataset.unit}` : d.money}`);
        tip.style.left = Math.max(0, Math.min(w - tip.offsetWidth, p[0] + (p[0] > w / 2 ? -tip.offsetWidth - 12 : 12))) + 'px';
      };
      draw(-1);
      svg.onpointermove = svg.onpointerdown = e => { const px = e.clientX - svg.getBoundingClientRect().left; draw(pts.reduce((b, p, i) => Math.abs(p[0] - px) < Math.abs(pts[b][0] - px) ? i : b, 0)); };
      svg.onpointerleave = svg.onblur = () => draw(-1);
      svg.onkeydown = e => { const go = { ArrowLeft: -1, ArrowRight: 1 }[e.key]; if (go) { e.preventDefault(); draw(Math.max(0, Math.min(pts.length - 1, (at < 0 ? pts.length - (go < 0 ? 0 : 1) : at) + go))); } };
    };
    all(`[data-for="${box.id}"]`, b => { b.onclick = () => { metric = b.dataset.metric; all(`[data-for="${box.id}"]`, o => o.setAttribute('aria-pressed', o === b)); render(); }; });
    new ResizeObserver(render).observe(box);
  });
})();
