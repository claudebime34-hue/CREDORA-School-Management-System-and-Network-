// CREDORA front-end helpers (progressive enhancement only — all rules are enforced on the server)
(function () {
  // Show/hide password: an eye button on every password field, so people can check what they typed
  var fr = (document.documentElement.lang || '').indexOf('fr') === 0;
  var lbl = { show: fr ? 'Afficher le mot de passe' : 'Show password', hide: fr ? 'Masquer le mot de passe' : 'Hide password' };
  document.querySelectorAll('input[type=password]').forEach(function (inp) {
    var next = inp.nextElementSibling;
    if (next && next.hasAttribute('data-toggle-pass')) return;   // this field already has its own eye
    var wrap = document.createElement('span');
    wrap.className = 'pw-field';
    // the wrapper takes over the field's outer spacing so the layout does not move
    (inp.className.match(/\b(m[tbsexy]?-\d|w-\w+)\b/g) || []).forEach(function (c) { wrap.classList.add(c); inp.classList.remove(c); });
    inp.parentNode.insertBefore(wrap, inp);
    wrap.appendChild(inp);
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pw-eye';
    btn.setAttribute('aria-label', lbl.show);
    btn.setAttribute('aria-pressed', 'false');
    btn.innerHTML = '<i class="bi bi-eye"></i>';
    btn.addEventListener('click', function () {
      var show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.innerHTML = '<i class="bi bi-eye' + (show ? '-slash' : '') + '"></i>';
      btn.setAttribute('aria-label', show ? lbl.hide : lbl.show);
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
      inp.focus();
    });
    wrap.appendChild(btn);
  });
  // never submit a password while it is shown as plain text (browsers may otherwise save it as text)
  document.addEventListener('submit', function (e) { e.target.querySelectorAll('.pw-field input[type=text]').forEach(function (i) { i.type = 'password'; }); }, true);

  // Forms: check before sending and show each problem under its field (nothing typed is lost);
  // after a failed save the server sends the form back filled in, with its wrong fields marked.
  var required = fr ? 'Ce champ est obligatoire.' : 'This field is required.';
  function hostOf(el) {
    if (el.type === 'radio' || el.type === 'checkbox') return el.closest('.form-check, .btn-group, .att-opt, .tt-rule-form') || el.parentNode;
    return el.closest('.pw-field, .input-group, .cx-pass') || el;
  }
  function markBad(el, msg) {
    el.classList.add('is-invalid');
    el.setAttribute('aria-invalid', 'true');
    var host = hostOf(el), fb = host.nextElementSibling;
    if (!fb || !fb.classList.contains('invalid-feedback')) {
      fb = document.createElement('div');
      fb.className = 'invalid-feedback';
      fb.id = 'fb-' + Math.random().toString(36).slice(2);
      host.parentNode.insertBefore(fb, host.nextSibling);
    }
    fb.textContent = msg || required;
    fb.style.display = 'block';
    el.setAttribute('aria-describedby', fb.id);
  }
  function clearBad(el) {
    el.classList.remove('is-invalid');
    el.removeAttribute('aria-invalid');
    var fb = hostOf(el).nextElementSibling;
    if (fb && fb.classList.contains('invalid-feedback')) fb.style.display = 'none';
  }
  function showFirst(el) {
    var d = el.closest('details'); if (d) d.open = true;
    el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    try { el.focus({ preventScroll: true }); } catch (e) {}
  }
  document.querySelectorAll('form').forEach(function (f) {
    if (f.hasAttribute('data-native-validation')) return;
    f.noValidate = true;
    f.addEventListener('submit', function (e) {
      if (f.checkValidity()) return;
      e.preventDefault(); e.stopImmediatePropagation();
      var first = null, seen = {};
      f.querySelectorAll('input, select, textarea').forEach(function (el) {
        if (!el.willValidate || el.checkValidity()) return;
        if (el.type === 'radio') { if (seen[el.name]) return; seen[el.name] = 1; }
        markBad(el, el.validationMessage);
        first = first || el;
      });
      if (first) showFirst(first);
    }, true);
    var recheck = function (e) { var el = e.target; if (el.classList && el.classList.contains('is-invalid') && el.checkValidity()) clearBad(el); };
    f.addEventListener('input', recheck);
    f.addEventListener('change', recheck);
  });
  var oldEl = document.getElementById('edv-old-form');
  if (oldEl) {
    try {
      var O = JSON.parse(oldEl.textContent), D = O.data || {}, F = O.fields || {};
      var target = O.action ? new URL(O.action, location.href) : null;
      var sameTarget = function (f) {
        if (!target) return true;
        var a = new URL(f.getAttribute('action') || location.href, location.href);
        return a.pathname === target.pathname && (a.searchParams.get('r') || '') === (target.searchParams.get('r') || '') && (a.searchParams.get('a') || '') === (target.searchParams.get('a') || '');
      };
      // the form that was sent: same address, and the most fields in common with what was typed
      var keys = Object.keys(D).concat(Object.keys(F)), best = null, bestScore = 0;
      document.querySelectorAll('form').forEach(function (f) {
        if (!sameTarget(f)) return;
        var s = 0;
        keys.forEach(function (k) { if (f.querySelector('[name="' + CSS.escape(k) + '"], [name^="' + CSS.escape(k) + '["]')) s++; });
        if (s > bestScore) { best = f; bestScore = s; }
      });
      if (best) {
        var counters = {};
        Array.prototype.forEach.call(best.elements, function (el) {
          if (!el.name || /^(password|file|hidden|submit|button|reset)$/.test(el.type) || el.name === '_csrf') return;
          var m = el.name.match(/^([^\[]+)(?:\[([^\]]*)\])?$/); if (!m) return;
          var v = D[m[1]];
          if (m[2] !== undefined && v && typeof v === 'object') {
            if (m[2] === '') { counters[el.name] = (counters[el.name] || 0); v = el.type === 'checkbox' || el.multiple ? v : Object.values(v)[counters[el.name]++]; }
            else v = v[m[2]];
          }
          if (el.type === 'checkbox') { el.checked = v !== undefined && (typeof v === 'object' ? Object.values(v).indexOf(el.value) >= 0 : String(v) === el.value || (v === '1' && el.value === 'on')); return; }
          if (el.type === 'radio') { if (v !== undefined) el.checked = String(v) === el.value; return; }
          if (el.multiple && v && typeof v === 'object') { var arr = Object.values(v); Array.prototype.forEach.call(el.options, function (o) { o.selected = arr.indexOf(o.value) >= 0; }); return; }
          if (v !== undefined && typeof v !== 'object') el.value = v;
        });
        var firstBad = null;
        Object.keys(F).forEach(function (name) {
          var el = best.querySelector('[name="' + CSS.escape(name) + '"], [name="' + CSS.escape(name) + '[]"]');
          if (el) { markBad(el, F[name]); firstBad = firstBad || el; }
        });
        if (firstBad) showFirst(firstBad);
      }
    } catch (e) {}
  }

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

  // Offline drafts for attendance & marks (SRS 16.4): forms with data-draft="key"
  document.querySelectorAll('form[data-draft]').forEach(function (f) {
    var key = 'edv-draft-' + f.getAttribute('data-draft');
    try {
      var saved = JSON.parse(localStorage.getItem(key) || 'null');
      if (saved && !f.hasAttribute('data-fresh')) {
        Object.keys(saved).forEach(function (n) {
          var els = f.querySelectorAll('[name="' + CSS.escape(n) + '"]');
          els.forEach(function (el) {
            if (el.type === 'radio' || el.type === 'checkbox') el.checked = (el.value === saved[n]);
            else if (!el.value) el.value = saved[n];
          });
        });
        var note = f.querySelector('.draft-note');
        if (note) note.classList.remove('d-none');
      }
    } catch (e) {}
    f.addEventListener('input', function () {
      var data = {};
      new FormData(f).forEach(function (v, k) { if (k !== '_csrf') data[k] = v; });
      try { localStorage.setItem(key, JSON.stringify(data)); } catch (e) {}
    });
    f.addEventListener('submit', function (ev) {
      if (!navigator.onLine && offlineToken()) {
        // No connection: keep the whole form on this device and send it when the connection returns
        ev.preventDefault();
        var fields = [];
        new FormData(f).forEach(function (v, k) { if (k !== '_csrf') fields.push([k, String(v)]); });
        offlineQueue.add({ url: f.action, fields: fields, label: f.getAttribute('data-offline-label') || document.title, at: Date.now() });
        try { localStorage.removeItem(key); } catch (e) {}
        toast(f.getAttribute('data-offline-msg') || 'Saved on this device. It will be sent automatically when you are back online.');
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
    all: function () { try { return JSON.parse(localStorage.getItem(this.key) || '[]'); } catch (e) { return []; } },
    save: function (q) { try { localStorage.setItem(this.key, JSON.stringify(q)); } catch (e) {} renderQueue(); },
    add: function (item) { var q = this.all(); q.push(item); this.save(q); }
  };
  var sending = false;
  function flushQueue() {
    var q = offlineQueue.all(), tok = offlineToken();
    if (!q.length || sending || !navigator.onLine || !tok) return;
    sending = true;
    var item = q[0], fd = new FormData();
    item.fields.forEach(function (p) { fd.append(p[0], p[1]); });
    fetch(item.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Offline-Token': tok } }).then(function (r) {
      sending = false;
      if (r.ok && !/r=sms(%2F|\/)auth/.test(r.url)) {
        offlineQueue.save(offlineQueue.all().slice(1));
        toast((document.documentElement.lang === 'fr' ? 'Envoyé : ' : 'Sent: ') + item.label);
        flushQueue();
      } else renderQueue(true);
    }).catch(function () { sending = false; renderQueue(); });
  }
  function renderQueue(needLogin) {
    var q = offlineQueue.all(), bar = document.getElementById('edv-queue'), fr = document.documentElement.lang === 'fr';
    if (!q.length) { if (bar) bar.remove(); return; }
    if (!bar) { bar = document.createElement('div'); bar.id = 'edv-queue'; bar.className = 'edv-queue'; document.body.appendChild(bar); }
    bar.innerHTML = '<i class="bi bi-cloud-arrow-up"></i> <span>' + q.length + (fr ? ' formulaire(s) en attente d’envoi' : ' form(s) waiting to be sent') + (needLogin ? (fr ? ' — reconnectez-vous' : ' — sign in again') : '') + '</span>' + (navigator.onLine ? '<button type="button">' + (fr ? 'Envoyer' : 'Send now') + '</button>' : '<em>' + (fr ? 'hors ligne' : 'offline') + '</em>');
    var b = bar.querySelector('button'); if (b) b.onclick = flushQueue;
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
