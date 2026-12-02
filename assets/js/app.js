// CREDORA front-end helpers (progressive enhancement only — all rules are enforced on the server)
(function () {
  // PWA
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(function () {});
  }

  // Mobile app update banner: dismiss once per release; show the install hint after tapping Update
  var upd = document.querySelector('.app-update-bar');
  if (upd) {
    var k = 'credora.upd.' + upd.getAttribute('data-build');
    try { if (sessionStorage.getItem(k)) upd.remove(); } catch (e) {}
    var close = upd.querySelector('[data-dismiss-update]');
    if (close) close.addEventListener('click', function () { upd.remove(); try { sessionStorage.setItem(k, '1'); } catch (e) {} });
  }
  document.querySelectorAll('[data-app-update]').forEach(function (a) {
    a.addEventListener('click', function () {
      var hint = document.querySelector('.auw-hint'); if (hint) hint.classList.remove('d-none');
      a.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + a.textContent.trim();
    });
  });

  // Charts: <canvas data-chart='{"type":"bar","labels":[],"datasets":[...]}'>
  if (window.Chart) {
    Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
    Chart.defaults.color = '#6B6F8A';
    Chart.defaults.borderColor = 'rgba(28, 30, 58, .06)';
    Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(15, 17, 48, .92)';
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
  }
  var gradFill = function (ctx, from, to) {
    var area = ctx.chart.chartArea;
    if (!area) return from;
    var g = ctx.chart.ctx.createLinearGradient(0, area.bottom, 0, area.top);
    g.addColorStop(0, to); g.addColorStop(1, from);
    return g;
  };
  document.querySelectorAll('canvas[data-chart]').forEach(function (c) {
    try {
      var cfg = JSON.parse(c.getAttribute('data-chart'));
      var palette = ['#1F47C9', '#D99A00', '#F5B544', '#EF6A6A', '#8B5CF6', '#06B6D4', '#84CC16'];
      var soft = ['rgba(47,107,240,.5)', 'rgba(255,180,0,.5)', 'rgba(245,181,68,.5)', 'rgba(239,106,106,.45)', 'rgba(139,92,246,.45)', 'rgba(6,182,212,.45)', 'rgba(132,204,22,.45)'];
      (cfg.datasets || []).forEach(function (d, i) {
        var col = palette[i % palette.length], sf = soft[i % soft.length];
        if (!d.backgroundColor) {
          if (cfg.type === 'doughnut' || cfg.type === 'pie') d.backgroundColor = palette;
          else if (cfg.type === 'bar') d.backgroundColor = function (ctx) { return gradFill(ctx, col, sf); };
          else if (cfg.type === 'line') { d.backgroundColor = function (ctx) { return gradFill(ctx, sf.replace(/[\d.]+\)$/, '.28)'), 'rgba(255,255,255,0)'); }; d.fill = true; }
        }
        if (!d.borderColor && cfg.type === 'line') d.borderColor = col;
        if (cfg.type === 'line') { d.tension = 0.4; d.borderWidth = 2.5; d.pointRadius = 3; d.pointBackgroundColor = '#fff'; d.pointBorderWidth = 2; }
        if (cfg.type === 'bar') { d.borderRadius = 10; d.borderSkipped = false; d.maxBarThickness = 46; }
        if (cfg.type === 'doughnut') { d.borderWidth = 0; d.hoverOffset = 6; }
      });
      if (cfg.type === 'bar' || cfg.type === 'line') cfg.options = Object.assign({ scales: { x: { grid: { display: false } }, y: { beginAtZero: true, border: { display: false } } } }, cfg.options || {});
      if (cfg.type === 'doughnut') cfg.options = Object.assign({ cutout: '68%' }, cfg.options || {});
      new Chart(c, {
        type: cfg.type, data: { labels: cfg.labels, datasets: cfg.datasets },
        options: Object.assign({ responsive: true, maintainAspectRatio: false, plugins: { legend: { display: (cfg.datasets || []).length > 1 || cfg.type === 'doughnut' } } }, cfg.options || {})
      });
    } catch (e) { console.warn(e); }
  });

  function snapshotForm(form) {
    var fields = [], values = {};
    new FormData(form).forEach(function (value, name) {
      if (name === '_csrf') return;
      var text = String(value);
      fields.push([name, text]);
      values[name] = text;
    });
    return { fields: fields, values: values };
  }
  // Offline drafts for attendance & marks (SRS 16.4): forms with data-draft="key"
  document.querySelectorAll('form[data-draft]').forEach(function (f) {
    var key = 'edv-draft-' + f.getAttribute('data-draft');
    try {
      var saved = JSON.parse(localStorage.getItem(key) || 'null');
      if (saved && (!f.hasAttribute('data-fresh') || saved._offlinePending)) {
        Object.keys(saved).forEach(function (n) {
          if (n === '_offlinePending') return;
          var els = f.querySelectorAll('[name="' + CSS.escape(n) + '"]');
          els.forEach(function (el) {
            if (el.type === 'radio' || el.type === 'checkbox') el.checked = (el.value === saved[n]);
            else if (saved._offlinePending || !el.value) el.value = saved[n];
          });
        });
        var note = f.querySelector('.draft-note');
        if (saved._offlinePending && !note) {
          note = document.createElement('div');
          note.className = 'alert alert-warning small draft-note';
          note.setAttribute('role', 'status');
          f.prepend(note);
        }
        if (saved._offlinePending) note.textContent = document.documentElement.lang === 'fr'
          ? 'Ce formulaire attend une synchronisation. Corrigez les données si nécessaire, puis enregistrez.'
          : 'This form is waiting to sync. Correct any data if needed, then save.';
        if (note) note.classList.remove('d-none');
      }
    } catch (e) {}
    f.addEventListener('input', function () {
      var data = snapshotForm(f).values;
      try {
        var previous = JSON.parse(localStorage.getItem(key) || 'null');
        if (previous && previous._offlinePending) data._offlinePending = true;
      } catch (e) {}
      try { localStorage.setItem(key, JSON.stringify(data)); } catch (e) {}
    });
    f.addEventListener('submit', function (ev) {
      var snapshot = snapshotForm(f);
      var pending = offlineQueue.forDraft(key);
      if (!navigator.onLine && offlineToken()) {
        ev.preventDefault();
        snapshot.values._offlinePending = true;
        try { localStorage.setItem(key, JSON.stringify(snapshot.values)); } catch (e) {}
        offlineQueue.upsert({ url: f.action, fields: snapshot.fields, label: f.getAttribute('data-offline-label') || document.title, at: Date.now(), draftKey: key, page: location.pathname + location.search });
        toast(f.getAttribute('data-offline-msg') || 'Saved on this device. It will be sent automatically when you are back online.');
        return;
      }
      if (navigator.onLine && pending) {
        ev.preventDefault();
        snapshot.values._offlinePending = true;
        try { localStorage.setItem(key, JSON.stringify(snapshot.values)); } catch (e) {}
        offlineQueue.upsert({ url: f.action, fields: snapshot.fields, label: f.getAttribute('data-offline-label') || document.title, at: Date.now(), draftKey: key, page: location.pathname + location.search });
        flushQueue();
        return;
      }
      try { localStorage.removeItem(key); } catch (e) {}
    });
  });

  // ---- Offline queue: forms saved without a connection are replayed with the per-user offline key
  function offlineToken() { var m = document.querySelector('meta[name=offline-token]'); return m ? m.content : ''; }
  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'edv-toast'; t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t); setTimeout(function () { t.classList.add('out'); }, 3800); setTimeout(function () { t.remove(); }, 4400);
  }
  var offlineQueue = {
    key: 'edv-offline-queue',
    all: function () {
      try {
        var items = JSON.parse(localStorage.getItem(this.key) || '[]');
        return items.map(function (item, index) {
          if (!item.id) item.id = String(item.at || 0) + '-' + index;
          if (item.state === 'sending') item.state = 'pending';
          return item;
        });
      } catch (e) { return []; }
    },
    save: function (q) { try { localStorage.setItem(this.key, JSON.stringify(q)); } catch (e) {} renderQueue(); },
    forDraft: function (draftKey) { return this.all().find(function (item) { return item.draftKey === draftKey; }) || null; },
    upsert: function (item) {
      item.state = 'pending';
      item.error = '';
      item.errorMessage = '';
      var q = this.all();
      var index = q.findIndex(function (entry) { return item.draftKey && entry.draftKey === item.draftKey; });
      if (index >= 0) {
        item.id = q[index].id;
        item.revision = (q[index].revision || 1) + 1;
        q[index] = Object.assign({}, q[index], item);
      } else {
        item.id = String(item.at || Date.now()) + '-' + Math.random().toString(36).slice(2, 8);
        item.revision = 1;
        q.push(item);
      }
      this.save(q);
    }
  };
  var sending = false;
  function updateQueueItem(id, changes) {
    var q = offlineQueue.all();
    var index = q.findIndex(function (entry) { return entry.id === id; });
    if (index < 0) return;
    q[index] = Object.assign({}, q[index], changes);
    offlineQueue.save(q);
  }
  function flushQueue() {
    var q = offlineQueue.all(), tok = offlineToken();
    if (!q.length || sending || !navigator.onLine || !tok) return;
    sending = true;
    var item = q[0], fd = new FormData();
    updateQueueItem(item.id, { state: 'sending', error: '', lastAttempt: Date.now() });
    if (!Array.isArray(item.fields)) {
      sending = false;
      updateQueueItem(item.id, { state: 'error', error: 'invalid', errorMessage: document.documentElement.lang === 'fr' ? 'Les données locales sont illisibles.' : 'The saved data could not be read.' });
      return;
    }
    item.fields.forEach(function (p) { fd.append(p[0], p[1]); });
    fetch(item.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Offline-Token': tok, 'X-Offline-Sync': '1' } }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (body) { return { response: r, body: body }; });
    }).then(function (result) {
      sending = false;
      var r = result.response, body = result.body;
      var latest = offlineQueue.all().find(function (entry) { return entry.id === item.id; });
      if (latest && latest.revision !== item.revision) {
        updateQueueItem(item.id, { state: 'pending', error: '', errorMessage: '' });
        flushQueue();
      } else if (r.ok && body && body.ok === true && !/r=sms(%2F|\/)auth/.test(r.url)) {
        offlineQueue.save(offlineQueue.all().filter(function (entry) { return entry.id !== item.id; }));
        if (item.draftKey) { try { localStorage.removeItem(item.draftKey); } catch (e) {} }
        toast(body.message || ((document.documentElement.lang === 'fr' ? 'Envoyé : ' : 'Sent: ') + item.label));
        flushQueue();
      } else {
        var authRedirect = /r=sms(%2F|\/)auth/.test(r.url);
        updateQueueItem(item.id, {
          state: 'error',
          error: authRedirect ? 'auth' : (r.ok ? 'server' : 'http-' + r.status),
          errorMessage: body && body.message ? body.message : (authRedirect
            ? (document.documentElement.lang === 'fr' ? 'Reconnectez-vous pour reprendre la synchronisation.' : 'Sign in again to resume syncing.')
            : (document.documentElement.lang === 'fr' ? 'Le serveur n’a pas confirmé l’enregistrement. Réessayez.' : 'The server did not confirm the save. Try again.'))
        });
      }
    }).catch(function () {
      sending = false;
      var latest = offlineQueue.all().find(function (entry) { return entry.id === item.id; });
      if (latest && latest.revision !== item.revision) {
        updateQueueItem(item.id, { state: 'pending', error: '', errorMessage: '' });
        flushQueue();
      } else {
        updateQueueItem(item.id, {
          state: 'error',
          error: navigator.onLine ? 'network' : 'offline',
          errorMessage: document.documentElement.lang === 'fr' ? 'Connexion interrompue. Le formulaire reste sur cet appareil.' : 'Connection interrupted. The form remains on this device.'
        });
      }
    });
  }
  function renderQueue() {
    var q = offlineQueue.all(), bar = document.getElementById('edv-queue'), fr = document.documentElement.lang === 'fr';
    if (!q.length) { if (bar) bar.remove(); return; }
    if (!bar) { bar = document.createElement('section'); bar.id = 'edv-queue'; document.body.appendChild(bar); }
    bar.className = 'edv-queue';
    bar.setAttribute('role', 'region');
    bar.setAttribute('aria-label', fr ? 'Synchronisation hors ligne' : 'Offline sync');
    bar.setAttribute('aria-live', 'polite');
    bar.replaceChildren();

    var head = document.createElement('div');
    head.className = 'edv-queue-head';
    var title = document.createElement('strong');
    title.textContent = q.length + (fr ? ' formulaire(s) en attente' : ' form(s) waiting');
    var connection = document.createElement('span');
    connection.className = navigator.onLine ? 'edv-queue-connection online' : 'edv-queue-connection offline';
    connection.textContent = navigator.onLine ? (fr ? 'Connecté' : 'Online') : (fr ? 'Hors ligne' : 'Offline');
    head.append(title, connection);
    bar.appendChild(head);

    var list = document.createElement('ul');
    list.className = 'edv-queue-list';
    q.forEach(function (item) {
      var row = document.createElement('li');
      row.className = 'edv-queue-item';
      var info = document.createElement('div');
      info.className = 'edv-queue-info';
      var label = document.createElement('strong');
      label.textContent = item.label || (fr ? 'Formulaire enregistré' : 'Saved form');
      var time = document.createElement('span');
      time.className = 'edv-queue-time';
      time.textContent = item.at ? new Date(item.at).toLocaleString(fr ? 'fr-FR' : 'en-GB') : '';
      info.append(label, time);

      var state = document.createElement('span');
      state.className = 'edv-queue-state';
      if (item.state === 'sending') state.textContent = fr ? 'Envoi…' : 'Sending…';
      else if (item.error === 'auth') state.textContent = fr ? 'Reconnectez-vous' : 'Sign in again';
      else if (item.error === 'network' || item.error === 'offline') state.textContent = fr ? 'Envoi interrompu' : 'Send interrupted';
      else if (item.error) state.textContent = fr ? 'Échec de l’envoi' : 'Send failed';
      else state.textContent = fr ? 'À envoyer' : 'Waiting to send';
      if (item.error) state.classList.add('is-error');
      if (item.errorMessage) {
        var errorMessage = document.createElement('span');
        errorMessage.className = 'edv-queue-error';
        errorMessage.textContent = item.errorMessage;
        info.appendChild(errorMessage);
      }
      row.append(info, state);
      if (item.error && item.page && item.draftKey) {
        try {
          var pageUrl = new URL(item.page, location.href);
          if (pageUrl.origin === location.origin && pageUrl.pathname === location.pathname) {
            var editLink = document.createElement('a');
            editLink.href = pageUrl.href;
            editLink.className = 'edv-queue-edit';
            editLink.textContent = fr ? 'Corriger' : 'Correct';
            row.appendChild(editLink);
          }
        } catch (e) {}
      }
      list.appendChild(row);
    });
    bar.appendChild(list);

    var actions = document.createElement('div');
    actions.className = 'edv-queue-actions';
    var hint = document.createElement('span');
    var canSend = !!offlineToken();
    hint.textContent = navigator.onLine
      ? (!canSend
        ? (fr ? 'Reconnectez-vous pour synchroniser les formulaires.' : 'Sign in again to sync these forms.')
        : (fr ? 'Les formulaires restent en attente jusqu’à confirmation du serveur.' : 'Forms stay queued until the server confirms the save.'))
      : (fr ? 'La synchronisation reprendra au retour du réseau.' : 'Sync will resume when the connection returns.');
    actions.appendChild(hint);
    if (navigator.onLine && canSend) {
      var button = document.createElement('button');
      button.type = 'button';
      button.textContent = fr ? 'Envoyer' : 'Send now';
      button.disabled = sending;
      button.addEventListener('click', flushQueue);
      actions.appendChild(button);
    }
    bar.appendChild(actions);
  }
  window.addEventListener('online', function () { renderQueue(); flushQueue(); });
  window.addEventListener('offline', function () { renderQueue(); });
  renderQueue(); flushQueue();

  // "Prepare for offline": open the teacher's attendance and marks pages once so they stay on the device
  document.querySelectorAll('[data-prefetch-offline]').forEach(function (b) {
    b.addEventListener('click', function () {
      var urls = JSON.parse(b.getAttribute('data-prefetch-offline') || '[]'), done = 0, label = b.innerHTML;
      b.disabled = true;
      urls.forEach(function (u) {
        fetch(u, { credentials: 'same-origin', headers: { 'X-Prefetch': '1' } }).catch(function () {}).then(function () {
          done++; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + done + '/' + urls.length;
          if (done === urls.length) { b.innerHTML = '<i class="bi bi-check2-circle"></i> ' + (b.getAttribute('data-done') || 'Ready offline'); setTimeout(function () { b.innerHTML = label; b.disabled = false; }, 4000); }
        });
      });
    });
  });

  // Signing out: remove pages kept for offline use
  document.querySelectorAll('form[action*="a=logout"]').forEach(function (f) {
    f.addEventListener('submit', function () { if (navigator.serviceWorker && navigator.serviceWorker.controller) navigator.serviceWorker.controller.postMessage('clear-pages'); try { localStorage.removeItem('edv-offline-queue'); } catch (e) {} });
  });

  // ---- Push notifications on this browser (Web Push). The Android apps use Firebase instead.
  function b64ToBytes(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); s += '==='.slice((s.length + 3) % 4); var r = atob(s), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a; }
  document.querySelectorAll('[data-push-enable]').forEach(function (b) {
    var st = document.querySelector('[data-push-status]'), fr = document.documentElement.lang === 'fr';
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) { b.disabled = true; if (st) st.textContent = fr ? 'Non pris en charge par ce navigateur.' : 'Not supported by this browser.'; return; }
    if (Notification.permission === 'granted' && st) st.textContent = fr ? '✓ Activées' : '✓ On';
    b.addEventListener('click', function () {
      Notification.requestPermission().then(function (p) {
        if (p !== 'granted') { if (st) st.textContent = fr ? 'Refusé — autorisez les notifications dans les réglages du navigateur.' : 'Blocked — allow notifications in your browser settings.'; return; }
        return navigator.serviceWorker.ready.then(function (reg) {
          return reg.pushManager.getSubscription().then(function (s) { return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(b.getAttribute('data-key')) }); });
        }).then(function (sub) {
          var csrf = document.querySelector('input[name=_csrf]');
          return fetch(b.getAttribute('data-url'), { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf ? csrf.value : '' }, body: JSON.stringify(sub) });
        }).then(function (r) { if (st) st.textContent = r && r.ok ? (fr ? '✓ Activées sur cet appareil' : '✓ On for this device') : (fr ? 'Échec, réessayez.' : 'Failed, try again.'); });
      }).catch(function () { if (st) st.textContent = fr ? 'Échec, réessayez.' : 'Failed, try again.'; });
    });
  });

  // Mark all helper for attendance
  document.querySelectorAll('[data-mark-all]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.getAttribute('data-mark-all');
      document.querySelectorAll('input[type=radio][value="' + v + '"]').forEach(function (r) { r.checked = true; r.dispatchEvent(new Event('input', { bubbles: true })); });
    });
  });

  // Copy-to-clipboard
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      navigator.clipboard && navigator.clipboard.writeText(b.getAttribute('data-copy'));
      b.innerText = '✓';
    });
  });

  // Poll payment status
  var poll = document.querySelector('[data-poll]');
  if (poll) {
    var n = 0;
    var t = setInterval(function () {
      fetch(poll.getAttribute('data-poll'), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        if (j.status && j.status !== 'pending') { clearInterval(t); location.reload(); }
      }).catch(function () {});
      if (++n > 40) clearInterval(t);
    }, 4000);
  }
})();
