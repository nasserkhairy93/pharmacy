'use strict';
/* Camera barcode scanner (works on a phone). Needs HTTPS or localhost for camera access. */
(function () {
  let scanner = null, modal = null;
  window.closeScanner = async function () {
    if (scanner) { try { await scanner.stop(); } catch (e) {} try { scanner.clear(); } catch (e) {} scanner = null; }
    if (modal) { modal.remove(); modal = null; }
  };
  /* onCode(code, ui) is called for each new code. ui.say(text, bad) shows a message in the scanner. */
  window.openScanner = async function (onCode, title) {
    await window.closeScanner();
    modal = document.createElement('div'); modal.id = 'scanmodal';
    modal.innerHTML = `<div class="sc"><h2>${title || 'مسح باركود'}</h2><div id="reader"></div><div id="scmsg" class="muted">وجّه الكاميرا على الباركود</div>
      <div id="scextra"></div><div class="row" style="margin-top:8px"><div><input id="scman" inputmode="numeric" placeholder="أو اكتب رقم الباركود"></div><div><button class="b s" id="scgo">بحث</button></div></div>
      <button class="b d" id="scx">إغلاق</button></div>`;
    document.body.appendChild(modal);
    const say = (t, bad) => { const m = document.getElementById('scmsg'); if (m) { m.textContent = t; m.style.color = bad ? '#b91c1c' : '#0f766e'; } };
    const ui = {say, extra: document.getElementById('scextra'), pause: () => scanner && scanner.pause(true), resume: () => { try { scanner && scanner.resume(); } catch (e) {} }};
    let last = '', lastAt = 0, busy = false;
    const handle = async code => {
      const now = Date.now();
      if (busy || (code === last && now - lastAt < 2500)) return;
      last = code; lastAt = now; busy = true;
      try { await onCode(code, ui); } catch (e) { say(e.message, true); }
      busy = false;
    };
    document.getElementById('scx').onclick = window.closeScanner;
    document.getElementById('scgo').onclick = () => { const v = document.getElementById('scman').value.trim(); if (v) { last = ''; handle(v); } };
    if (!window.isSecureContext || !navigator.mediaDevices) { say('الكاميرا محتاجة رابط https (شغّل start.py --phone وافتح الرابط على التليفون). تقدر تكتب الرقم يدويًا.', true); return; }
    if (!window.Html5Qrcode) { say('مكتبة المسح لم تُحمّل', true); return; }
    const F = Html5QrcodeSupportedFormats;
    scanner = new Html5Qrcode('reader', {formatsToSupport: [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.ITF, F.QR_CODE, F.DATA_MATRIX], experimentalFeatures: {useBarCodeDetector: true}, verbose: false});
    try {
      await scanner.start({facingMode: 'environment'}, {fps: 10, qrbox: (w, h) => ({width: Math.floor(w * 0.85), height: Math.floor(Math.min(h, w) * 0.5)})}, t => handle(t), () => {});
    } catch (e) { say('تعذر تشغيل الكاميرا: اسمح للمتصفح باستخدام الكاميرا. (' + (e.message || e) + ')', true); }
  };
})();
