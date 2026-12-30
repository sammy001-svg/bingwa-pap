(() => {
  const all = (s, f) => document.querySelectorAll(s).forEach(f);

  // Asks for a file that no visitor may ever open. If this browser gets it, everybody can read the private files.
  // It has a harmless name on purpose: some hosts block people who ask for names such as .env.
  const row = document.getElementById('private');
  if (row) (async () => {
    const mark = (kind, sign, text) => { row.className = kind; row.querySelector('.tick').textContent = sign; row.querySelector('small').textContent = text; };
    try {
      const answer = await fetch('/bootstrap/web/private.txt', { cache: 'no-store' });
      if (answer.ok && (await answer.text()).includes('bingwa-private')) return mark('bad', '!', 'Anyone could read the passwords of this site. In cPanel, open Domains and set the document root of this address to the folder named public, or ask your host to allow .htaccess files. Then reload this page.');
      row.className = 'ok';
      row.querySelector('.tick').replaceWith(document.querySelector('.checks .tick.on').cloneNode(true));
      row.querySelector('small').remove();
      document.getElementById('private-ok').value = '1';
      const begin = document.getElementById('begin');
      begin.disabled = begin.dataset.ready !== '1';
    } catch {
      mark('bad', '!', 'The check did not finish. Reload this page to try again.');
    }
  })();

  // Lets people see the password they typed
  all('[data-peek]', input => {
    const box = document.createElement('span'), button = document.createElement('button');
    box.className = 'peek';
    button.type = 'button';
    button.textContent = 'Show';
    button.setAttribute('aria-label', 'Show or hide what you typed');
    input.replaceWith(box);
    box.append(input, button);
    button.onclick = () => { const hidden = input.type === 'password'; input.type = hidden ? 'text' : 'password'; button.textContent = hidden ? 'Hide' : 'Show'; };
  });

  // One press is enough
  all('form', form => form.addEventListener('submit', () => {
    const button = form.querySelector('.btn');
    setTimeout(() => { button.disabled = true; if (form.dataset.busy) button.textContent = form.dataset.busy; });
  }));
  addEventListener('pageshow', e => { if (e.persisted) location.reload(); });

  all('[data-copy]', b => { b.onclick = async () => { try { await navigator.clipboard.writeText(b.dataset.copy); b.lastChild.textContent = 'Copied'; } catch { prompt('Copy this line', b.dataset.copy); } }; });
})();
