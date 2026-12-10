// Artist Radar: interaksi dashboard (masonry, menu, status/warna tanpa muat ulang, Batalkan, catatan, cek temuan baru).
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return [].slice.call((r || document).querySelectorAll(s)); };

  // ---------- Masonry: kartu dibagi bergiliran ke kolom (kiri → tengah → kanan, lalu baris berikutnya),
  // jadi post terbaru selalu di kiri atas, yang sebelumnya di sebelah kanannya, dan seterusnya sesuai urutan ----------
  var MIN = 300, GAP = 14;
  function layout(force) {
    $$('.grid').forEach(function (g) {
      if (!g._cards) g._cards = [].slice.call(g.children).filter(function (c) { return c.classList.contains('card'); });
      var n = Math.max(1, Math.floor((g.clientWidth + GAP) / (MIN + GAP)));
      if (g._n === n && !force) return;
      g._n = n;
      var cols = [], i;
      for (i = 0; i < n; i++) { var c = document.createElement('div'); c.className = 'mcol'; cols.push(c); }
      g.textContent = '';
      cols.forEach(function (c) { g.appendChild(c); });
      g.classList.add('masonry');
      g._cards.forEach(function (card, k) { cols[k % n].appendChild(card); });
    });
  }

  // ---------- Menu "Semua Fitur" ----------
  function menu() { return $('details.menu'); }
  function setMenu(open) {
    var m = menu(); if (!m) return;
    m.open = open;
  }
  document.addEventListener('toggle', function (e) {
    if (e.target.matches && e.target.matches('details.menu')) document.documentElement.classList.toggle('menu-open', e.target.open);
  }, true);

  // ---------- Toast + Batalkan ----------
  var toastTimer;
  function toast(msg, opts) {
    opts = opts || {};
    var t = $('#toast');
    if (!t) { t = document.createElement('div'); t.id = 'toast'; t.className = 'toast'; t.setAttribute('role', 'status'); t.setAttribute('aria-live', 'polite'); document.body.appendChild(t); }
    t.innerHTML = '';
    var s = document.createElement('span'); s.className = 'toast-msg'; s.textContent = msg; t.appendChild(s);
    if (opts.view) { var a = document.createElement('a'); a.href = opts.view; a.textContent = 'Lihat'; a.className = 'toast-btn'; t.appendChild(a); }
    if (opts.undo) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'toast-btn undo'; b.textContent = 'Batalkan';
      b.onclick = function () { hideToast(); opts.undo(); };
      t.appendChild(b);
    }
    t.classList.remove('err'); if (opts.err) t.classList.add('err');
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(hideToast, opts.undo ? 7000 : 3500);
  }
  function hideToast() { var t = $('#toast'); if (t) t.classList.remove('show'); }

  // ---------- Muat ulang bagian halaman (tanpa reload penuh) ----------
  var SWAP = ['.kpis', '.tabs', 'main.feed', '.room-n', '.bottom-nav', '.top-act > a.round-btn', '.menu-inner'];
  function refresh() {
    return fetch(location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        SWAP.forEach(function (sel) {
          var old = $(sel), neu = $(sel, doc);
          if (old && neu) old.replaceWith(document.importNode(neu, true));
        });
        layout(true);
      });
  }
  function highlight(id) {
    var c = document.getElementById('f' + id);
    if (!c) { var r = document.getElementById('r' + id); if (r) { r.classList.add('arrived'); r.scrollIntoView({ block: 'center', behavior: 'smooth' }); } return; }
    c.classList.add('arrived');
    var box = c.getBoundingClientRect();
    if (box.top < 70 || box.bottom > innerHeight) c.scrollIntoView({ block: 'center', behavior: 'smooth' });
    setTimeout(function () { c.classList.remove('arrived'); }, 2200);
  }
  function leave(card) {
    return new Promise(function (res) {
      if (!card) return res();
      card.style.height = card.offsetHeight + 'px';
      card.classList.add('leaving');
      requestAnimationFrame(function () { card.style.height = '0px'; });
      setTimeout(res, 380);
    });
  }

  var STATUS_MSG = { ditinjau: 'Dipindah ke Ditinjau', ditangani: 'Ditangani · pindah ke Selesai', diabaikan: 'Diabaikan · pindah ke Selesai' };
  var STATUS_VIEW = { ditinjau: './?tab=ditinjau', ditangani: './?tab=selesai', diabaikan: './?tab=selesai' };
  var COLOR_MSG = { merah: 'Warna jadi Merah', kuning: 'Warna jadi Kuning', biasa: 'Warna jadi Biasa' };

  function post(fd) {
    fd.set('ajax', '1');
    return fetch('action.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
  }

  // Kartu yang keluar dari daftar dianimasikan dulu sebelum isi halaman diganti
  function onCardActionAnimated(form, btn) {
    var card = form.closest('.card');
    var fd = new FormData(form); fd.set(btn.name, btn.value);
    var id = card.getAttribute('data-id'), csrf = fd.get('csrf');
    card.classList.add('busy');
    var result;
    post(fd).then(function (j) {
      if (!j.ok) throw new Error(j.msg || 'Gagal');
      result = j;
      return fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); });
    }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var stays = !!(doc.getElementById('f' + id) || doc.getElementById('r' + id));
      var host = card.closest('details.row') || card;
      return (stays ? Promise.resolve() : leave(host)).then(function () {
        SWAP.forEach(function (sel) {
          var old = $(sel), neu = $(sel, doc);
          if (old && neu) old.replaceWith(document.importNode(neu, true));
        });
        layout(true);
        if (stays) highlight(id);
        var isStatus = btn.name === 'status';
        toast(isStatus ? STATUS_MSG[btn.value] : COLOR_MSG[btn.value], {
          view: isStatus && !stays ? STATUS_VIEW[btn.value] : null,
          undo: result.undo ? function () { undo(id, csrf); } : null
        });
      });
    }).catch(function () {
      card.classList.remove('busy');
      toast('Gagal menyimpan. Coba lagi atau muat ulang halaman.', { err: true });
    });
  }

  function undo(id, csrf) {
    var fd = new FormData(); fd.set('csrf', csrf); fd.set('id', id); fd.set('undo', '1');
    post(fd).then(function (j) {
      if (!j.ok) { toast(j.msg || 'Tidak bisa dibatalkan.', { err: true }); return; }
      return refresh().then(function () { highlight(id); toast('Dibatalkan. Kartu kembali seperti semula.'); });
    }).catch(function () { toast('Gagal membatalkan.', { err: true }); });
  }

  // ---------- Event ----------
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches('form.tbar') || !form.closest('main.feed')) return;   // halaman detail: kirim biasa
    var btn = e.submitter;
    if (!btn || !btn.name) return;
    e.preventDefault();
    if (btn.classList.contains('cur')) {
      toast(btn.name === 'status' ? 'Statusnya sudah ' + btn.title + '.' : 'Warnanya sudah ' + btn.title.replace('Jadikan ', '') + '.');
      return;
    }
    onCardActionAnimated(form, btn);
  });

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-open-menu],[data-close-menu],[data-note-toggle],#newbar');
    if (!t) return;
    if (t.hasAttribute('data-open-menu')) { setMenu(true); }
    else if (t.hasAttribute('data-close-menu')) { setMenu(false); }
    else if (t.hasAttribute('data-note-toggle')) {
      var box = t.closest('.card').querySelector('.note-box');
      box.hidden = !box.hidden;
      t.setAttribute('aria-expanded', String(!box.hidden));
      t.classList.toggle('cur', !box.hidden);
      if (!box.hidden) { var ta = box.querySelector('textarea'); if (ta) ta.focus(); }
      var g = t.closest('.grid'); if (g) layout(true);
    } else if (t.id === 'newbar') { location.reload(); }
  });
  // Klik di luar panel menu (latar gelap) menutup menu
  document.addEventListener('click', function (e) {
    var m = menu();
    if (m && m.open && e.target.classList && e.target.classList.contains('menu-panel')) setMenu(false);
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setMenu(false); });

  // ---------- Saat halaman siap ----------
  function ready() {
    layout();
    var on = $('.kpis.compact a.on'); if (on && on.parentNode.scrollWidth > on.parentNode.clientWidth) on.parentNode.scrollLeft = on.offsetLeft - 16;
    var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { layout(); }, 150); });
    if (location.hash) { var el = document.getElementById(location.hash.slice(1)); if (el) { el.scrollIntoView({ block: 'center' }); el.classList.add('arrived'); } }
    // Cek temuan baru tiap 60 detik. Daftar tidak bergeser sendiri; muncul tombol di atas.
    var feed = $('main.feed'), bar = $('#newbar');
    var since = feed && feed.getAttribute('data-since');
    if (since && bar) setInterval(function () {
      fetch('api.php?since=' + encodeURIComponent(since), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { if (j.new > 0) { bar.textContent = '↑ ' + j.new + ' temuan baru · ketuk untuk lihat'; bar.hidden = false; } })
        .catch(function () {});
    }, 60000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
})();
