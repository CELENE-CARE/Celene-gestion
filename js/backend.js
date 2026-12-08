/* Celene — connecteur vers le serveur PHP/MySQL.
   Fournit à l'application la même interface que la plateforme claude.ai (claude.use('db'), 'user', 'assets', 'sample'),
   avec mise à jour automatique : chaque écran se rafraîchit quelques secondes après une modification faite par quelqu'un d'autre. */
(function () {
  'use strict';
  var CSRF = (document.querySelector('meta[name="csrf"]') || {}).content || '';
  var POLL = 4000, POLL_HIDDEN = 30000;

  function E(code, msg) { var e = new Error(msg || code); e.code = code; return e; }
  function clone(x) { return x == null ? x : JSON.parse(JSON.stringify(x)); }

  function call(a, body) {
    return fetch('api.php?a=' + encodeURIComponent(a), {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
      body: JSON.stringify(body || {})
    }).catch(function () { throw E('unavailable', 'Réseau indisponible'); }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) {
        if (r.status === 401) { location.href = 'login.php?expire=1'; throw E('revoked'); }
        if (!r.ok || !j || j.error) throw E((j && j.error) || 'unavailable', j && j.message);
        return j;
      });
    });
  }

  /* ---------- Abonnements (onSnapshot) et rafraîchissement ---------- */
  var subs = {}, subSeq = 0, lastRev = null, pending = 0, writeSeq = 0, queue = [], qTimer = null, refreshing = false, pollTimer = null;

  function deliver(s, r) {
    var key = JSON.stringify(r);
    if (s.last === key) return;
    s.last = key;
    if (r.error) { if (s.eb) try { s.eb(E(r.error)); } catch (e) { console.error(e); } return; }
    try { s.cb(s.spec.t === 'doc' ? docSnap(s.spec.path, r) : colSnap(s.spec.path, r)); } catch (e) { console.error(e); }
  }
  function flushQueue() {
    qTimer = null;
    var batch = queue.splice(0, 60);
    if (!batch.length) return;
    call('query', { q: batch.map(function (s) { return s.spec; }) }).then(function (j) {
      if (lastRev === null) lastRev = j.rev;
      batch.forEach(function (s, i) { if (subs[s.id]) deliver(s, j.r[i]); });
    }, function (e) { batch.forEach(function (s) { if (subs[s.id] && s.eb) s.eb(e); }); });
    if (queue.length) qTimer = setTimeout(flushQueue, 0);
  }
  function subscribe(spec, cb, eb) {
    var s = { id: ++subSeq, spec: spec, cb: cb, eb: eb, last: null };
    subs[s.id] = s; queue.push(s);
    if (!qTimer) qTimer = setTimeout(flushQueue, 0);
    return function () { delete subs[s.id]; };
  }
  function refreshAll() {
    var list = Object.keys(subs).map(function (k) { return subs[k]; });
    if (!list.length || refreshing) return Promise.resolve();
    refreshing = true;
    var seq = writeSeq;
    var chunks = [];
    for (var i = 0; i < list.length; i += 60) chunks.push(list.slice(i, i + 60));
    return Promise.all(chunks.map(function (c) {
      return call('query', { q: c.map(function (s) { return s.spec; }) }).then(function (j) { return { c: c, j: j }; });
    })).then(function (res) {
      refreshing = false;
      if (seq !== writeSeq || pending) { setTimeout(tick, 300); return; } /* une écriture est passée entre-temps : on relira */
      res.forEach(function (x) { lastRev = x.j.rev; x.c.forEach(function (s, k) { if (subs[s.id]) deliver(s, x.j.r[k]); }); });
    }, function () { refreshing = false; });
  }
  function tick() {
    clearTimeout(pollTimer);
    var next = function () { pollTimer = setTimeout(tick, document.hidden ? POLL_HIDDEN : POLL); };
    if (pending || refreshing) { next(); return; }
    call('rev').then(function (j) {
      if (j.rev !== lastRev) return refreshAll();
    }).catch(function () {}).then(next);
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });

  function write(op, path, data) {
    pending++; writeSeq++;
    return call('write', { op: op, path: path, data: data }).then(function () {}, function (e) { throw e; })
      .finally(function () { pending--; if (!pending) { clearTimeout(pollTimer); pollTimer = setTimeout(tick, 250); } });
  }

  /* ---------- Instantanés ---------- */
  function docSnap(path, r) {
    var d = r.exists ? r.data : undefined;
    return { id: path.split('/').pop(), exists: !!r.exists, data: function () { return clone(d); }, metadata: { fromCache: false, hasPendingWrites: false }, ref: new Doc(path) };
  }
  function colSnap(path, r) {
    var docs = (r.docs || []).map(function (x) { return docSnap(path + '/' + x.id, { exists: true, data: x.data }); });
    return { docs: docs, size: docs.length, empty: !docs.length, forEach: function (f) { docs.forEach(f); }, metadata: { fromCache: false, hasPendingWrites: false } };
  }
  function genId() { var a = new Uint8Array(10); crypto.getRandomValues(a); return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }

  /* ---------- Références ---------- */
  function Query(path, w, o, l) { this.path = path; this._w = w || []; this._o = o || null; this._l = l || null; }
  Query.prototype.where = function (f, op, v) { return new Query(this.path, this._w.concat([[f, op, v]]), this._o, this._l); };
  Query.prototype.orderBy = function (f, d) { return new Query(this.path, this._w, [f, d || 'asc'], this._l); };
  Query.prototype.limit = function (n) { return new Query(this.path, this._w, this._o, n); };
  Query.prototype._spec = function () { return { t: 'col', path: this.path, where: this._w, orderBy: this._o, limit: this._l }; };
  Query.prototype.get = function () {
    var p = this.path;
    return call('query', { q: [this._spec()] }).then(function (j) { var r = j.r[0]; if (r.error) throw E(r.error); return colSnap(p, r); });
  };
  Query.prototype.onSnapshot = function (cb, eb) { return subscribe(this._spec(), cb, eb); };

  function Col(path) { Query.call(this, path); this.id = path.split('/').pop(); }
  Col.prototype = Object.create(Query.prototype);
  Col.prototype.doc = function (id) { return new Doc(this.path + '/' + (id || genId())); };
  Col.prototype.add = function (data) { var d = this.doc(); return d.set(data).then(function () { return d; }); };

  function Doc(path) { this.path = path; this.id = path.split('/').pop(); }
  Doc.prototype.get = function () {
    var p = this.path;
    return call('query', { q: [{ t: 'doc', path: p }] }).then(function (j) { var r = j.r[0]; if (r.error) throw E(r.error); return docSnap(p, r); });
  };
  Doc.prototype.set = function (data) { return write('set', this.path, clone(data)); };
  Doc.prototype.update = function (data) { return write('update', this.path, clone(data)); };
  Doc.prototype.delete = function () { return write('delete', this.path); };
  Doc.prototype.onSnapshot = function (cb, eb) { return subscribe({ t: 'doc', path: this.path }, cb, eb); };
  Doc.prototype.collection = function (name) { return new Col(this.path + '/' + name); };

  var DB = Object.freeze({ doc: function (p) { return new Doc(String(p).replace(/^\/+|\/+$/g, '')); }, collection: function (p) { return new Col(String(p).replace(/^\/+|\/+$/g, '')); } });

  /* ---------- Session et capacités ---------- */
  var ready = call('me').then(function (j) {
    lastRev = j.rev;
    pollTimer = setTimeout(tick, POLL);
    return j;
  });

  function userNs(j) {
    var me = j.user;
    return Object.freeze({
      me: function () { return Promise.resolve(Object.assign({}, me)); },
      id: function () { return Promise.resolve(me.id); },
      can: function (what) { return Promise.resolve(what === 'data.write' ? me.level !== 'view' : me.level === 'admin'); },
      profiles: function (ids) { return call('profiles', { ids: ids || [] }).then(function (r) { return r.profiles || {}; }); },
      search: function (q) { return call('search', { q: q || '' }).then(function (r) { return r.hits || []; }); }
    });
  }
  function assetsNs(j) {
    return Object.freeze({
      upload: function (file) {
        if (file.size > j.caps.uploadMax) return Promise.reject(E('quota_exceeded'));
        var fd = new FormData(); fd.append('file', file, file.name || 'fichier');
        return fetch('api.php?a=upload', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF': CSRF }, body: fd })
          .catch(function () { throw E('unavailable'); })
          .then(function (r) { return r.json().catch(function () { return null; }).then(function (x) { if (!r.ok || !x || x.error) throw E((x && x.error) || 'unavailable'); return x; }); });
      },
      delete: function (id) { return call('asset_delete', { id: id }); },
      url: function (id) { return 'api.php?a=file&id=' + encodeURIComponent(id); }
    });
  }
  function sampleFn() {
    return function (prompt) { return call('sample', { prompt: String(prompt || '') }).then(function (r) { return { text: r.text || '' }; }); };
  }

  window.claude = Object.freeze({
    use: function (name) {
      return ready.then(function (j) {
        if (name === 'db') return DB;
        if (name === 'user') return userNs(j);
        if (name === 'assets') return assetsNs(j);
        if (name === 'sample') return j.caps.sample ? sampleFn() : null;
        return null; /* Gmail (mcp) : non disponible hors claude.ai, l'application propose « Copier » et « Ouvrir dans ma messagerie » */
      }, function () { return null; });
    }
  });
})();
