/* =========================================================
   YESNET - AUTH (Verifikasi OTP, Lupa Password, dll.)
   File: assets/js/yesnet-auth.js
   Tanpa library. Halaman tetap berfungsi walau JS mati.
========================================================= */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* Selisih jam server vs perangkat (agar hitung mundur akurat) */
  var serverNow = parseInt(document.body.getAttribute('data-now') || '0', 10);
  var skew = serverNow ? serverNow - Math.floor(Date.now() / 1000) : 0;
  function now() { return Math.floor(Date.now() / 1000) + skew; }

  function fmt(sec) {
    sec = Math.max(0, sec);
    var m = Math.floor(sec / 60), s = sec % 60;
    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
  }

  function showError(msg) {
    var box = $('#formError');
    if (!box) { return; }
    var span = $('[data-msg]', box);
    if (span) { span.textContent = msg; }
    box.hidden = false;
    box.style.animation = 'none';
    void box.offsetWidth;
    box.style.animation = '';
  }

  /* ---------- Parallax latar ---------- */
  var layers = $$('.parallax-layer');
  if (layers.length && window.matchMedia('(pointer:fine)').matches
      && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    window.addEventListener('mousemove', function (e) {
      var x = e.clientX / window.innerWidth - 0.5, y = e.clientY / window.innerHeight - 0.5;
      layers.forEach(function (l, i) {
        var d = (i + 1) * 10;
        l.style.transform = 'translate(' + (x * d) + 'px,' + (y * d) + 'px)';
      });
    }, { passive: true });
  }

  /* ---------- Transisi link ---------- */
  $$('a[data-transition]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (e.ctrlKey || e.metaKey || e.shiftKey || a.target === '_blank') { return; }
      e.preventDefault();
      document.body.classList.add('leaving');
      setTimeout(function () { window.location.href = a.href; }, 220);
    });
  });
  window.addEventListener('pageshow', function () { document.body.classList.remove('leaving'); });

  /* ---------- Kotak OTP 6 digit ---------- */
  $$('.otp-boxes').forEach(function (wrap) {
    var inputs = $$('input', wrap);
    var hidden = document.getElementById(wrap.getAttribute('data-target'));
    var form = wrap.closest('form');

    function sync() {
      var code = inputs.map(function (i) { return i.value; }).join('');
      if (hidden) { hidden.value = code; }
      inputs.forEach(function (i) { i.classList.toggle('filled', i.value !== ''); });
      return code;
    }

    function fill(start, digits) {
      var k = start;
      for (var j = 0; j < digits.length && k < inputs.length; j++, k++) {
        inputs[k].value = digits.charAt(j);
      }
      var code = sync();
      var next = inputs[Math.min(k, inputs.length - 1)];
      next.focus();
      if (code.length === inputs.length) { submitOnce(); }
    }

    var submitted = false;
    function submitOnce() {
      if (submitted || !form) { return; }
      var btn = $('button[type="submit"]', form);
      if (btn && btn.disabled) { return; }
      submitted = true;
      wrap.classList.remove('error');
      setTimeout(function () {
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(btn || undefined); }
        else { form.submit(); }
      }, 150);
    }

    inputs.forEach(function (inp, idx) {
      inp.addEventListener('input', function () {
        var digits = inp.value.replace(/\D/g, '');
        inp.value = '';
        if (digits) { fill(idx, digits); } else { sync(); }
        submitted = submitted && sync().length === inputs.length;
      });
      inp.addEventListener('keydown', function (e) {
        if (e.key === 'Backspace' && inp.value === '' && idx > 0) {
          inputs[idx - 1].value = '';
          inputs[idx - 1].focus();
          submitted = false;
          sync();
          e.preventDefault();
        } else if (e.key === 'ArrowLeft' && idx > 0) {
          inputs[idx - 1].focus(); e.preventDefault();
        } else if (e.key === 'ArrowRight' && idx < inputs.length - 1) {
          inputs[idx + 1].focus(); e.preventDefault();
        }
      });
      inp.addEventListener('paste', function (e) {
        var text = (e.clipboardData || window.clipboardData).getData('text') || '';
        var digits = text.replace(/\D/g, '').slice(0, inputs.length);
        if (digits) {
          e.preventDefault();
          inputs.forEach(function (i) { i.value = ''; });
          fill(0, digits);
        }
      });
      inp.addEventListener('focus', function () { inp.select(); });
    });

    if (form) {
      form.addEventListener('submit', function (e) {
        var code = sync();
        if (code.length !== inputs.length) {
          e.preventDefault();
          e.stopImmediatePropagation();
          submitted = false;
          wrap.classList.remove('error'); void wrap.offsetWidth; wrap.classList.add('error');
          showError('Masukkan ' + inputs.length + ' digit kode OTP.');
          var empty = inputs.filter(function (i) { return i.value === ''; })[0];
          if (empty) { empty.focus(); }
        }
      }, true);
    }
  });

  /* ---------- Hitung mundur masa berlaku OTP ---------- */
  $$('.countdown[data-expires]').forEach(function (cd) {
    var expires = parseInt(cd.getAttribute('data-expires') || '0', 10);
    var total = parseInt(cd.getAttribute('data-total') || '300', 10) || 300;
    var prog = $('.prog', cd), t = $('.t', cd), label = $('.cd-label', cd);
    var btn = document.getElementById(cd.getAttribute('data-disable') || '');
    if (!expires) { return; }

    function tick() {
      var left = expires - now();
      if (t) { t.textContent = fmt(left); }
      if (prog) { prog.style.strokeDashoffset = String(100 - Math.max(0, Math.min(100, left / total * 100))); }
      cd.classList.toggle('low', left > 0 && left <= 60);
      if (left <= 0) {
        cd.classList.add('expired');
        if (label) { label.textContent = 'Kode kedaluwarsa. Klik "Kirim ulang".'; }
        if (btn) { btn.disabled = true; }
        clearInterval(timer);
      }
    }
    var timer = setInterval(tick, 1000);
    tick();
  });

  /* ---------- Jeda tombol kirim ulang ---------- */
  $$('[data-cooldown-until]').forEach(function (btn) {
    var until = parseInt(btn.getAttribute('data-cooldown-until') || '0', 10);
    var label = $('.rs-label', btn);
    var original = label ? label.textContent : '';
    function tick() {
      var left = until - now();
      if (left > 0) {
        btn.disabled = true;
        if (label) { label.textContent = original + ' (' + left + ' dtk)'; }
      } else {
        btn.disabled = false;
        if (label) { label.textContent = original; }
        clearInterval(timer);
      }
    }
    var timer = setInterval(tick, 1000);
    tick();
  });

  /* ---------- Validasi form sederhana ---------- */
  $$('form[data-validate]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      var bad = null;
      $$('input', form).forEach(function (inp) {
        inp.classList.remove('is-invalid');
        if (inp.type === 'hidden' || inp.disabled) { return; }
        var ok = inp.checkValidity();
        var match = inp.getAttribute('data-match');
        if (ok && match) {
          var other = document.getElementById(match);
          ok = !other || other.value === inp.value;
          if (!ok && !bad) { bad = { el: inp, msg: 'Konfirmasi password tidak sama.' }; }
        }
        if (!ok) {
          inp.classList.add('is-invalid');
          if (!bad) {
            var msg = inp.getAttribute('data-msg');
            if (!msg) {
              msg = inp.validity.valueMissing ? 'Kolom ini wajib diisi.'
                : inp.validity.tooShort ? 'Minimal ' + inp.minLength + ' karakter.'
                : 'Isian belum sesuai.';
            }
            bad = { el: inp, msg: msg };
          }
        }
      });
      if (bad) {
        e.preventDefault();
        e.stopImmediatePropagation();
        showError(bad.msg);
        bad.el.focus();
      }
    }, true);
    $$('input', form).forEach(function (inp) {
      inp.addEventListener('input', function () { inp.classList.remove('is-invalid'); });
    });
  });

  /* ---------- Tombol loading saat kirim form ---------- */
  $$('form[data-loading]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (e.defaultPrevented) { return; }
      var btn = (e.submitter && form.contains(e.submitter)) ? e.submitter : $('button[type="submit"]', form);
      if (!btn) { return; }
      if (form.dataset.sending === '1') { e.preventDefault(); return; }
      form.dataset.sending = '1';
      var text = btn.getAttribute('data-loading-text') || 'Memproses...';
      setTimeout(function () {
        btn.disabled = true;
        btn.classList.add('loading');
        btn.innerHTML = '<span class="spin" aria-hidden="true"></span><span>' + text.replace(/</g, '&lt;') + '</span>';
      }, 0);
    });
  });
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) { window.location.reload(); }
  });

  /* ---------- Pilihan kanal (fallback browser tanpa :has) ---------- */
  $$('.channel-list').forEach(function (list) {
    function mark() {
      $$('.channel-option', list).forEach(function (o) {
        var r = $('input', o);
        o.classList.toggle('selected', !!(r && r.checked));
      });
    }
    list.addEventListener('change', mark);
    mark();
  });

  /* ---------- Penanda kanal otomatis (lupa password) ---------- */
  $$('[data-autochannel]').forEach(function (inp) {
    var box = document.getElementById(inp.getAttribute('data-autochannel'));
    if (!box) { return; }
    var items = $$('.ca-item', box);
    function detect() {
      var v = inp.value.trim();
      var ch = '';
      if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) { ch = 'email'; }
      else if (/^(\+?62|0)8[1-9][0-9\s\-().]{6,16}$/.test(v.replace(/\s/g, ''))) { ch = 'whatsapp'; }
      items.forEach(function (it) {
        var on = ch !== '' && it.getAttribute('data-ch') === ch;
        it.classList.toggle('active', on);
        it.classList.toggle('dim', ch !== '' && !on);
      });
    }
    inp.addEventListener('input', detect);
    detect();
  });

  /* ---------- Tampil / sembunyikan password ---------- */
  $$('.password-toggle').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var inp = document.getElementById(btn.getAttribute('data-target'));
      if (!inp) { return; }
      var show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
      var i = $('i', btn);
      if (i) { i.className = show ? 'bi bi-eye-slash' : 'bi bi-eye'; }
      inp.focus();
    });
  });

  /* ---------- Kekuatan password & Caps Lock ---------- */
  $$('[data-strength]').forEach(function (inp) {
    var bars = document.getElementById(inp.getAttribute('data-strength'));
    var label = document.getElementById(inp.getAttribute('data-strength-label') || '');
    var caps = document.getElementById(inp.getAttribute('data-caps') || '');
    var base = label ? label.textContent : '';
    var names = ['', 'Lemah', 'Cukup', 'Kuat', 'Sangat kuat'];
    inp.addEventListener('input', function () {
      var v = inp.value, s = 0;
      if (v.length >= 8) { s++; }
      if (/[A-Za-z]/.test(v) && /\d/.test(v)) { s++; }
      if (v.length >= 12) { s++; }
      if (/[a-z]/.test(v) && /[A-Z]/.test(v) && /[^A-Za-z0-9]/.test(v)) { s++; }
      if (v.length > 0 && s === 0) { s = 1; }
      if (bars) { bars.setAttribute('data-level', v ? String(s) : '0'); }
      if (label) { label.textContent = v ? 'Kekuatan password: ' + names[s] : base; }
    });
    if (caps) {
      var check = function (e) {
        if (e.getModifierState) { caps.hidden = !e.getModifierState('CapsLock'); }
      };
      inp.addEventListener('keydown', check);
      inp.addEventListener('keyup', check);
      inp.addEventListener('blur', function () { caps.hidden = true; });
    }
  });

  /* ---------- Cocokkan konfirmasi password ---------- */
  $$('[data-match]').forEach(function (inp) {
    var other = document.getElementById(inp.getAttribute('data-match'));
    var hint = document.getElementById(inp.getAttribute('data-match-hint') || '');
    if (!other || !hint) { return; }
    var base = hint.textContent;
    function check() {
      if (!inp.value) { hint.textContent = base; hint.className = 'input-hint'; return; }
      var ok = inp.value === other.value;
      hint.textContent = ok ? 'Password cocok.' : 'Password belum sama.';
      hint.className = 'input-hint ' + (ok ? 'ok' : 'bad');
    }
    inp.addEventListener('input', check);
    other.addEventListener('input', check);
  });

  /* ---------- Halaman sukses: pindah otomatis ---------- */
  $$('.success-view[data-redirect]').forEach(function (v) {
    var url = v.getAttribute('data-redirect');
    var delay = parseInt(v.getAttribute('data-delay') || '3400', 10);
    var bar = $('.redirect-bar', v);
    if (bar) { bar.style.setProperty('--delay', delay + 'ms'); }
    if (url) { setTimeout(function () { window.location.href = url; }, delay); }
  });
})();