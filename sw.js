// CREDORA service worker (SRS 16.4): offline shell, offline attendance/marks pages, push notifications.
const CACHE = 'credora-v9';
const PAGES = 'credora-pages-v1';
const SHELL = ['assets/css/app.css', 'assets/js/app.js', 'assets/img/logo-sm.png', 'assets/img/logo-192.png', 'assets/vendor/bootstrap/bootstrap.min.css', 'assets/vendor/bootstrap/bootstrap.bundle.min.js', 'assets/vendor/bootstrap-icons/bootstrap-icons.min.css', 'assets/vendor/fonts/fonts.css', 'offline.html'];
// Teaching and exam-preparation pages kept on the device after an online visit
const OFFLINE_PAGES = [/r=sms(%2F|\/)attendance(&|$)/, /r=sms(%2F|\/)attendance&a=take/, /r=sms(%2F|\/)marks&a=enter/, /r=sms(%2F|\/)marks(&|$)/, /r=sms(%2F|\/)dashboard/, /r=sms(%2F|\/)teacher(&|$)/, /r=sms(%2F|\/)timetable&a=mine/];

OFFLINE_PAGES.push(new RegExp('r=sms(?:%2F|/)exam_prep&a=(?:quiz|paper)(?:&|$)'));

self.addEventListener('install', e => e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting())));
self.addEventListener('activate', e => e.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k !== CACHE && k !== PAGES).map(k => caches.delete(k)))).then(() => self.clients.claim())));

self.addEventListener('message', e => {
  if (e.data === 'clear-pages') e.waitUntil(caches.delete(PAGES)); // on sign-out: nothing personal stays on the device
});

self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  if (url.pathname.includes('/assets/')) {
    e.respondWith(caches.match(req).then(r => r || fetch(req).then(res => { if (res.ok) { const c = res.clone(); caches.open(CACHE).then(k => k.put(req, c)); } return res; })));
    return;
  }
  const prepFile = url.searchParams.get('r') === 'file' && (url.searchParams.get('f') || '').startsWith('exam-prep/');
  const keep = OFFLINE_PAGES.some(rx => rx.test(url.search)) || prepFile;
  if (req.mode === 'navigate' || (keep && req.headers.get('X-Prefetch'))) {
    e.respondWith(fetch(req).then(res => {
      if (keep && res.ok && !res.redirected) { const c = res.clone(); caches.open(PAGES).then(k => k.put(url.pathname + url.search, c)); }
      return res;
    }).catch(() => caches.open(PAGES).then(k => k.match(url.pathname + url.search)).then(r => r || caches.match('offline.html'))));
  }
});

// Push without payload: fetch the newest notification for whoever is signed in on this browser
self.addEventListener('push', e => {
  e.waitUntil(fetch('index.php?r=api/v1&endpoint=push_latest', { credentials: 'include', cache: 'no-store' })
    .then(r => r.json()).catch(() => ({ title: 'CREDORA', body: '', link: 'index.php' }))
    .then(n => self.registration.showNotification(n.title || 'CREDORA', { body: n.body || '', icon: 'assets/img/logo-192.png', badge: 'assets/img/favicon.png', tag: 'credora-' + (n.link || ''), renotify: true, data: { link: n.link || 'index.php' } })));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const target = new URL(e.notification.data && e.notification.data.link || 'index.php', self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const c of list) if (c.url.startsWith(self.registration.scope) && 'focus' in c) { c.navigate(target); return c.focus(); }
    return self.clients.openWindow(target);
  }));
});
