(() => {
  const $ = i => document.getElementById(i), all = (s, f) => document.querySelectorAll(s).forEach(f);
  const ring = (p, c) => `<svg class="ring" viewBox="0 0 100 100" fill="none" aria-hidden="true"><circle cx="50" cy="50" r="42" stroke="#DCEBE2" stroke-width="13"/><circle class="f" cx="50" cy="50" r="42" stroke="${c}" stroke-width="13" stroke-linecap="round" pathLength="100" stroke-dasharray="100 200" stroke-dashoffset="${100 - p}" transform="rotate(-90 50 50)"/></svg>`;
  all('[data-ring]', e => { const [p, c] = e.dataset.ring.split(','); e.innerHTML = ring(+p, c); });

  if ($('type')) { const t = () => { $('shop').hidden = $('type').value !== 'agent'; }; $('type').onchange = t; t(); }

  // The phone menu closes once a link in it is used.
  all('.top nav a', a => a.addEventListener('click', () => { const menu = document.querySelector('.burger'); if (menu) menu.open = false; }));

  // Buying: the button says what it will cost, and never sends twice.
  if ($('buy')) {
    const form = $('buy'), total = form.querySelector('[data-total]'), show = () => { total.textContent = form.querySelector('[name=offer_id]:checked')?.dataset.pay ?? ''; };
    form.addEventListener('change', show);
    form.addEventListener('submit', e => { if (form.dataset.sent) e.preventDefault(); form.dataset.sent = 1; });
    addEventListener('pageshow', () => { delete form.dataset.sent; show(); });
    show();
  }

  // Following a purchase: reload each time it moves on.
  all('[data-follow]', box => {
    const began = Date.now(), slow = box.querySelector('[data-slow]'), now = box.dataset.stage;
    if (['delivered', 'refunded', 'unpaid'].includes(now)) return;
    const ask = async () => {
      try {
        const reply = await fetch(box.dataset.follow, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (reply.ok && (await reply.json()).stage !== now) return location.reload();
      } catch { /* No signal for a moment; ask again. */ }
      const waited = Date.now() - began;
      if (slow && waited > 60000) slow.hidden = false;
      if (waited < 1800000) setTimeout(ask, waited < 120000 ? 3000 : 15000);
    };
    setTimeout(ask, 2500);
  });

  if ($('dial')) {
    const S = [['Paid', 'KES 20 received, 0700 555 678', 33, '#FFB800'], ['Sending', '1GB, 1 hour through *180#', 66, '#088045'], ['Delivered', 'SMS receipt sent', 100, '#12B76A']];
    const stage = s => {
      if (!$('dial').firstChild) $('dial').innerHTML = ring(0, S[s][3]);
      const f = $('dial').querySelector('.f'); f.style.stroke = S[s][3]; f.style.strokeDashoffset = 100 - S[s][2]; $('ds').textContent = S[s][0];
      $('tl').innerHTML = S.map((x, i) => `<li class="${i <= s ? 'd' : ''}"><span>${x[0]}</span><span>${x[1]}</span></li>`).join('');
    };
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) stage(2);
    else { let s = 0; stage(0); setInterval(() => { s = (s + 1) % 4; stage(Math.min(s, 2)); }, 1800); }
  }
})();
