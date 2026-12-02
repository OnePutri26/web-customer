/*!
 * YESNET - interaksi Register, Verifikasi OTP, dan Lupa Password.
 * Tanpa library. Semua form tetap berfungsi tanpa JavaScript (validasi utama di server).
 */
(function () {
  'use strict';
  var d = document, w = window;
  var reduce = !!(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var fine = !!(w.matchMedia && w.matchMedia('(hover: hover) and (pointer: fine)').matches);
  function $(s, r) { return (r || d).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || d).querySelectorAll(s)); }
  var card = $('.auth-card');

  /* selisih jam server vs browser, agar countdown akurat */
  var serverNow = parseInt(d.body.getAttribute('data-now') || '0', 10);
  var clockSkew = serverNow ? serverNow * 1000 - Date.now() : 0;
  function nowSec() { return Math.floor((Date.now() + clockSkew) / 1000); }

  function shake() {
    if (!card || reduce) return;
    card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake');
  }
  function showAlert(id, msg) {
    var box = d.getElementById(id);
    if (!box) return;
    var t = $('[data-msg]', box);
    if (t) t.textContent = msg;
    box.hidden = false;
    box.style.animation = 'none'; void box.offsetWidth; box.style.animation = '';
  }
  if ($('.alert-danger:not([hidden])')) shake();

  /* ---------- parallax background ---------- */
  var bg = $('.page-background');
  if (bg && fine && !reduce) {
    var raf = 0, px = 0, py = 0;
    d.addEventListener('mousemove', function (e) {
      px = (e.clientX / w.innerWidth - 0.5) * 2; py = (e.clientY / w.innerHeight - 0.5) * 2;
      if (raf) return;
      raf = requestAnimationFrame(function () { raf = 0; bg.style.setProperty('--px', px.toFixed(3)); bg.style.setProperty('--py', py.toFixed(3)); });
    }, { passive: true });
  }

  /* ---------- transisi halus antarhalaman ---------- */
  d.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-transition]');
    if (!a || reduce || e.ctrlKey || e.metaKey || e.shiftKey || a.target === '_blank') return;
    e.preventDefault();
    d.body.classList.add('page-leave');
    setTimeout(function () { w.location.href = a.href; }, 280);
  });
  w.addEventListener('pageshow', function () {
    d.body.classList.remove('page-leave');
    $$('.auth-btn.is-loading').forEach(function (b) { b.classList.remove('is-loading'); if (b._html) b.innerHTML = b._html; b.disabled = false; });
  });

  /* ---------- ripple ---------- */
  d.addEventListener('pointerdown', function (e) {
    var b = e.target.closest && e.target.closest('.auth-btn');
    if (!b || reduce) return;
    var r = b.getBoundingClientRect(), s = Math.max(r.width, r.height) * 2, sp = d.createElement('span');
    sp.className = 'ripple';
    sp.style.cssText = 'width:' + s + 'px;height:' + s + 'px;left:' + (e.clientX - r.left - s / 2) + 'px;top:' + (e.clientY - r.top - s / 2) + 'px';
    b.appendChild(sp);
    sp.addEventListener('animationend', function () { sp.remove(); });
  });

  /* ---------- tampil / sembunyikan password ---------- */
  $$('.password-toggle[data-target]').forEach(function (btn) {
    var input = d.getElementById(btn.getAttribute('data-target')), icon = $('i', btn);
    if (!input) return;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      if (icon) icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
      btn.classList.toggle('is-on', show);
      btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
    });
  });

  /* ---------- peringatan Caps Lock ---------- */
  $$('input[data-caps]').forEach(function (input) {
    var warn = d.getElementById(input.getAttribute('data-caps'));
    if (!warn) return;
    function check(e) { if (e.getModifierState) warn.hidden = !e.getModifierState('CapsLock'); }
    input.addEventListener('keydown', check); input.addEventListener('keyup', check);
    input.addEventListener('blur', function () { warn.hidden = true; });
  });

  /* ---------- kekuatan password ---------- */
  $$('input[data-strength]').forEach(function (input) {
    var bars = $$('span', d.getElementById(input.getAttribute('data-strength')));
    var label = d.getElementById(input.getAttribute('data-strength-label'));
    var labels = ['Minimal 8 karakter, kombinasi huruf dan angka.', 'Password lemah', 'Password cukup', 'Password kuat', 'Password sangat kuat'];
    var colors = ['#e5eaf1', '#ef4444', '#f59e0b', '#3b82f6', '#16a34a'];
    input.addEventListener('input', function () {
      var v = input.value, s = 0;
      if (v.length >= 8) s++;
      if (/[A-Za-z]/.test(v) && /\d/.test(v)) s++;
      if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++;
      if (/[^A-Za-z0-9]/.test(v) || v.length >= 12) s++;
      if (v.length < 8) s = Math.min(s, 1);
      bars.forEach(function (b, i) { b.style.background = i < s ? colors[s] : '#e5eaf1'; });
      if (label) { label.textContent = v ? labels[s] : labels[0]; label.style.color = v ? colors[s] : ''; }
    });
  });

  /* ---------- konfirmasi password ---------- */
  $$('input[data-match]').forEach(function (confirm) {
    var pw = d.getElementById(confirm.getAttribute('data-match'));
    var hint = d.getElementById(confirm.getAttribute('data-match-hint'));
    var wrap = confirm.closest('.input-wrapper');
    function check() {
      if (!confirm.value) {
        confirm.setCustomValidity('');
        wrap.classList.remove('is-valid', 'is-invalid');
        if (hint) { hint.textContent = 'Masukkan ulang password yang sama.'; hint.className = 'input-hint'; }
        return true;
      }
      var ok = pw.value === confirm.value;
      confirm.setCustomValidity(ok ? '' : 'Konfirmasi password tidak sama.');
      wrap.classList.toggle('is-valid', ok); wrap.classList.toggle('is-invalid', !ok);
      if (hint) { hint.textContent = ok ? 'Password cocok.' : 'Password belum cocok.'; hint.className = 'input-hint ' + (ok ? 'ok' : 'bad'); }
      return ok;
    }
    confirm.addEventListener('input', check);
    pw.addEventListener('input', function () { if (confirm.value) check(); });
  });

  /* ---------- kolom angka saja (NIK) dengan penghitung ---------- */
  $$('input[data-digits]').forEach(function (input) {
    var len = parseInt(input.getAttribute('data-digits'), 10);
    var counter = d.getElementById(input.getAttribute('data-counter'));
    var wrap = input.closest('.input-wrapper');
    function upd() {
      input.value = input.value.replace(/\D/g, '').slice(0, len);
      if (counter) counter.textContent = input.value.length + '/' + len;
      if (input.value) { wrap.classList.toggle('is-valid', input.value.length === len); wrap.classList.toggle('is-invalid', input.value.length !== len && d.activeElement !== input); }
    }
    input.addEventListener('input', upd);
    input.addEventListener('blur', upd);
    upd();
  });

  /* ---------- validasi nomor telepon ---------- */
  $$('input[data-phone]').forEach(function (input) {
    var hint = d.getElementById(input.getAttribute('data-phone'));
    var wrap = input.closest('.input-wrapper');
    input.addEventListener('input', function () { input.value = input.value.replace(/[^\d+\-\s]/g, ''); });
    input.addEventListener('blur', function () {
      if (!input.value) return;
      var p = input.value.replace(/[\s\-]/g, '').replace(/^\+62/, '0').replace(/^62/, '0');
      var ok = /^08[1-9]\d{6,11}$/.test(p);
      wrap.classList.toggle('is-invalid', !ok); wrap.classList.toggle('is-valid', ok);
      if (hint) { hint.textContent = ok ? 'Nomor valid. Kode OTP WhatsApp/SMS dikirim ke nomor ini.' : 'Gunakan nomor Indonesia, contoh 081234567890.'; hint.className = 'input-hint ' + (ok ? 'ok' : 'bad'); }
    });
  });

  $$('.input-wrapper input, .input-wrapper textarea').forEach(function (i) {
    i.addEventListener('input', function () { if (!i.hasAttribute('data-digits') && !i.hasAttribute('data-match')) i.closest('.input-wrapper').classList.remove('is-invalid'); });
  });

  /* pesan validasi berbahasa Indonesia */
  function fieldMessage(f) {
    var label = '';
    var lab = f.id ? $('label[for="' + f.id + '"]') : null;
    if (lab) label = lab.textContent.replace('*', '').trim();
    if (f.validity.valueMissing) return (label || 'Kolom ini') + ' wajib diisi.';
    if (f.getAttribute('data-msg')) return f.getAttribute('data-msg');
    if (f.validity.typeMismatch && f.type === 'email') return 'Format email tidak valid.';
    if (f.validity.tooShort) return (label || 'Isian') + ' minimal ' + f.minLength + ' karakter.';
    if (f.validity.customError) return f.validationMessage;
    return (label || 'Isian') + ' belum sesuai format.';
  }

  /* ---------- form: validasi ringan + loading ---------- */
  $$('form[data-loading]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (e.defaultPrevented) return;
      var btn = e.submitter && e.submitter.classList.contains('auth-btn') ? e.submitter : $('.auth-btn', form);
      if (form.hasAttribute('data-validate')) {
        var firstBad = null;
        $$('[required]', form).forEach(function (f) {
          if (!f.checkValidity()) { var wr = f.closest('.input-wrapper'); if (wr) wr.classList.add('is-invalid'); if (!firstBad) firstBad = f; }
        });
        if (firstBad) {
          e.preventDefault();
          showAlert('formError', fieldMessage(firstBad));
          shake();
          firstBad.focus();
          return;
        }
      }
      if (btn && !btn.classList.contains('is-loading')) {
        btn._html = btn.innerHTML;
        btn.classList.add('is-loading');
        btn.innerHTML = '<span class="spinner" aria-hidden="true"></span><span>' + (btn.getAttribute('data-loading-text') || 'Memproses...') + '</span>';
      }
    });
  });

  /* ---------- deteksi otomatis: email -> Email, nomor -> WhatsApp ---------- */
  $$('input[data-autochannel]').forEach(function (input) {
    var box = d.getElementById(input.getAttribute('data-autochannel'));
    if (!box) return;
    var items = $$('.ca-item', box);
    function detect() {
      var v = input.value.trim(), ch = '';
      if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) ch = 'email';
      else if (/^(\+62|62|0)8[1-9][\d\s\-]{6,14}$/.test(v)) ch = 'whatsapp';
      box.classList.toggle('detected', !!ch);
      items.forEach(function (it) { it.classList.toggle('on', it.getAttribute('data-ch') === ch); });
    }
    input.addEventListener('input', detect);
    detect();
  });

  /* ---------- kotak OTP 6 digit ---------- */
  $$('.otp-boxes').forEach(function (group) {
    var inputs = $$('input', group);
    var hidden = d.getElementById(group.getAttribute('data-target'));
    var form = group.closest('form');
    function sync() {
      var v = inputs.map(function (i) { return i.value; }).join('');
      if (hidden) hidden.value = v;
      inputs.forEach(function (i) { i.classList.toggle('filled', !!i.value); });
      return v;
    }
    function fill(from, digits) {
      for (var k = 0; k < digits.length && from + k < inputs.length; k++) inputs[from + k].value = digits[k];
      var next = Math.min(from + digits.length, inputs.length - 1);
      inputs[next].focus();
      var v = sync();
      if (v.length === inputs.length && form && !form._sent) {
        form._sent = true;
        setTimeout(function () { if (form.requestSubmit) form.requestSubmit(); else form.submit(); }, 180);
      }
    }
    inputs.forEach(function (input, idx) {
      input.addEventListener('input', function () {
        group.classList.remove('error');
        var digits = input.value.replace(/\D/g, '');
        input.value = '';
        if (digits) fill(idx, digits); else sync();
      });
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Backspace' && !input.value && idx > 0) { inputs[idx - 1].value = ''; inputs[idx - 1].focus(); sync(); e.preventDefault(); }
        if (e.key === 'ArrowLeft' && idx > 0) inputs[idx - 1].focus();
        if (e.key === 'ArrowRight' && idx < inputs.length - 1) inputs[idx + 1].focus();
      });
      input.addEventListener('paste', function (e) {
        var t = (e.clipboardData || w.clipboardData).getData('text').replace(/\D/g, '');
        if (!t) return;
        e.preventDefault();
        fill(0, t.slice(0, inputs.length));
      });
      input.addEventListener('focus', function () { input.select(); });
    });
    if (form) {
      form.addEventListener('submit', function (e) {
        if (sync().length !== inputs.length) {
          e.preventDefault();
          form._sent = false;
          group.classList.remove('error'); void group.offsetWidth; group.classList.add('error');
          showAlert('formError', 'Masukkan 6 digit kode OTP.');
          var btn = $('.auth-btn', form);
          if (btn && btn._html) { btn.classList.remove('is-loading'); btn.innerHTML = btn._html; }
          var empty = inputs.filter(function (i) { return !i.value; })[0];
          if (empty) empty.focus();
        }
      }, true);
    }
    if (group.classList.contains('error')) { var first = inputs[0]; if (first) first.focus(); }
  });

  /* ---------- countdown masa berlaku OTP ---------- */
  $$('.countdown[data-expires]').forEach(function (box) {
    var exp = parseInt(box.getAttribute('data-expires'), 10);
    var total = parseInt(box.getAttribute('data-total') || '300', 10);
    var prog = $('.prog', box), t = $('.t', box), label = $('.cd-label', box);
    var verifyBtn = d.getElementById(box.getAttribute('data-disable'));
    function tick() {
      var left = Math.max(0, exp - nowSec());
      var m = Math.floor(left / 60), s = left % 60;
      t.textContent = m + ':' + (s < 10 ? '0' : '') + s;
      prog.style.strokeDashoffset = String(100 - (left / total) * 100);
      box.classList.toggle('low', left > 0 && left <= 60);
      if (left <= 0) {
        box.classList.add('expired');
        if (label) label.textContent = 'Kode kedaluwarsa. Kirim ulang kode baru.';
        if (verifyBtn) verifyBtn.disabled = true;
        return;
      }
      setTimeout(tick, 1000);
    }
    tick();
  });

  /* ---------- tombol kirim ulang dengan jeda ---------- */
  $$('[data-cooldown-until]').forEach(function (btn) {
    var until = parseInt(btn.getAttribute('data-cooldown-until'), 10);
    var label = $('.rs-label', btn), base = label ? label.textContent : '';
    function tick() {
      var left = until - nowSec();
      if (left > 0) {
        btn.disabled = true;
        if (label) label.textContent = base + ' (' + left + 's)';
        setTimeout(tick, 1000);
      } else {
        btn.disabled = false;
        if (label) label.textContent = base;
      }
    }
    tick();
  });

  /* ---------- pengalihan otomatis setelah sukses ---------- */
  var redir = $('[data-redirect]');
  if (redir) {
    setTimeout(function () {
      d.body.classList.add('page-leave');
      setTimeout(function () { w.location.href = redir.getAttribute('data-redirect'); }, 280);
    }, parseInt(redir.getAttribute('data-delay') || '3200', 10));
  }
})();