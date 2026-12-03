/* Camera barcode scanner. The camera only works over https or on localhost, so a phone needs
   "php artisan pharmacy:serve --phone" (see the README). Typing the barcode by hand always works. */
'use strict';
(function () {
  let scanner = null, overlay = null;

  window.closeScanner = async function () {
    if (scanner) {
      try { await scanner.stop(); } catch (e) {}
      try { scanner.clear(); } catch (e) {}
      scanner = null;
    }
    if (overlay) { overlay.remove(); overlay = null; }
  };

  /* onCode(code, ui) is called for every new code; ui.say(text, bad) writes in the scanner. */
  window.openScanner = async function (onCode, title) {
    await window.closeScanner();
    overlay = document.createElement('div');
    overlay.id = 'scanmodal';
    overlay.innerHTML = `<div class="scanbox">
      <h2>${esc(title || 'مسح باركود')}</h2>
      <div id="reader"></div>
      <div id="scmsg" class="muted">وجّه الكاميرا على الباركود</div>
      <div id="scextra"></div>
      <label style="margin-top:10px">أو اكتب رقم الباركود</label>
      <div class="inline"><div><input id="scman" inputmode="numeric" placeholder="رقم الباركود"></div>
      <div style="flex:0 0 auto"><button class="b" id="scgo">بحث</button></div></div>
      <button class="b bad" id="scx" style="margin-top:10px;width:100%">إغلاق</button>
    </div>`;
    document.body.appendChild(overlay);

    const say = (t, bad) => {
      const m = document.getElementById('scmsg');
      if (m) { m.textContent = t; m.style.color = bad ? '#b91c1c' : '#0f766e'; }
    };
    const ui = {
      say,
      extra: document.getElementById('scextra'),
      pause: () => { try { scanner && scanner.pause(true); } catch (e) {} },
      resume: () => { try { scanner && scanner.resume(); } catch (e) {} },
    };
    let last = '', lastAt = 0, busy = false;
    const handle = async (code) => {
      const now = Date.now();
      if (busy || (code === last && now - lastAt < 2500)) return;
      last = code; lastAt = now; busy = true;
      try { await onCode(code, ui); } catch (e) { say(e.message, true); }
      busy = false;
    };
    document.getElementById('scx').onclick = () => window.closeScanner();
    document.getElementById('scgo').onclick = () => {
      const v = document.getElementById('scman').value.trim();
      if (v) { last = ''; handle(v); }
    };

    if (!window.isSecureContext || !navigator.mediaDevices) {
      say('الكاميرا محتاجة رابط https: شغّل "php artisan pharmacy:serve --phone" وافتح الرابط على التليفون. تقدر تكتب الرقم يدويًا.', true);
      return;
    }
    if (!window.Html5Qrcode) { say('مكتبة المسح لم تُحمّل', true); return; }
    const F = Html5QrcodeSupportedFormats;
    scanner = new Html5Qrcode('reader', {
      formatsToSupport: [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE, F.DATA_MATRIX],
      experimentalFeatures: { useBarCodeDetector: true }, verbose: false,
    });
    try {
      await scanner.start({ facingMode: 'environment' },
        { fps: 10, qrbox: (w, h) => ({ width: Math.floor(w * 0.85), height: Math.floor(Math.min(h, w) * 0.5) }) },
        (t) => handle(t), () => {});
    } catch (e) {
      say('تعذر تشغيل الكاميرا: اسمح للمتصفح باستخدام الكاميرا. (' + (e.message || e) + ')', true);
    }
  };

  /* onDrug(drug) returns true to keep scanning (sell screen) or false to close after one code. */
  window.scanFlow = function (onDrug) {
    window.openScanner(async (code, ui) => {
      let d = null;
      try { d = await api('drug_barcode', { code }); } catch (e) { if (e.status !== 404) throw e; }
      if (d) {
        ui.say('✔ ' + d.name_en, false);
        if (!(await onDrug(d))) await window.closeScanner();
        return;
      }
      if (!can('drugs_edit')) { ui.say('باركود غير مسجل: ' + code + ' (الصيدلي يقدر يربطه بصنف)', true); return; }
      ui.pause();
      ui.say('باركود جديد ' + code + ': اختار الصنف اللي يتربط بيه', true);
      ui.extra.innerHTML = `<div id="sclink"></div><button class="b" id="sccancel" style="margin-top:6px">تخطي</button>`;
      const box = document.getElementById('sclink');
      box.innerHTML = `<input id="sclq" placeholder="ابحث عن الصنف لربط الباركود" autocomplete="off"><div class="results" id="sclres" style="margin-top:6px"></div>`;
      const done = () => { ui.extra.innerHTML = ''; ui.resume(); say('وجّه الكاميرا على الباركود', false); };
      document.getElementById('sccancel').onclick = done;
      const inp = document.getElementById('sclq');
      inp.oninput = debounce(async () => {
        const q = inp.value.trim();
        const res = document.getElementById('sclres');
        if (!q || !res) { if (res) res.innerHTML = ''; return; }
        const r = await run(() => api('drugs', { q, limit: 8 }));
        if (!r || !document.getElementById('sclres')) return;
        res.innerHTML = r.rows.map((x) => `<div class="r" data-i="${x.id}"><b>${esc(x.name_en)}</b>
          <span class="muted small">${esc(x.name_ar)}</span><span class="spacer"></span><span class="chip">${money(x.price)}</span></div>`).join('')
          || `<div class="r muted">مفيش نتائج</div>`;
        res.querySelectorAll('[data-i]').forEach((el) => {
          el.onclick = () => run(async () => {
            const linked = await api('drug_save', { id: Number(el.dataset.i), barcode: code });
            done();
            ui.say('اتربط: ' + linked.name_en, false);
            if (!(await onDrug(linked))) await window.closeScanner();
          });
        });
      }, 220);
    }, 'مسح باركود');
  };
})();
