(function () {
  'use strict';
  function mobileDevice() {
    var ua = navigator.userAgent || '';
    if ((navigator.userAgentData && navigator.userAgentData.mobile) || /Android|iPhone|iPad|iPod|Silk\/|Tablet|Mobile/i.test(ua)) return true;
    if (/Mac/.test(navigator.platform) && navigator.maxTouchPoints > 1) return true;
    return navigator.maxTouchPoints > 0 && window.matchMedia && window.matchMedia('(pointer: coarse) and (hover: none)').matches;
  }

  window.TbankSbp = function (panel, payment, config) {
    var ui = {};
    Array.prototype.forEach.call(panel.querySelectorAll('[data-sbp]'), function (el) { ui[el.dataset.sbp] = el; });
    var hasLink = typeof payment.qr_payload === 'string' && /^https:\/\/[a-z0-9.-]+/i.test(payment.qr_payload);
    var hasImage = typeof payment.qr_img_src === 'string' && payment.qr_img_src.indexOf('data:image/svg+xml;base64,') === 0;
    var preferLink = hasLink && (mobileDevice() || !hasImage);
    var started = Date.now();
    var ttl = payment.ttl_seconds == null ? 3600 : Number(payment.ttl_seconds);
    var deadline = started + (isFinite(ttl) ? Math.max(0, ttl) : 3600) * 1000;
    var request, timer, expiryTimer, stopped = false, verifiedFailure = false, offline = false;
    var front = ui.retry.parentNode;
    var statusUrl = config.statusUrl + (config.statusUrl.indexOf('?') < 0 ? '?' : '&') + 'payment_id=' + encodeURIComponent(payment.payment_id);

    function tell(message) {
      if (ui.status.textContent !== message) ui.status.textContent = message;
    }
    function updateClock() {
      var minutes = Math.ceil((deadline - Date.now()) / 60000);
      ui.time.classList.toggle('tb-expiring', minutes <= 5 && minutes > 0);
      if (minutes <= 0) {
        ui.time.textContent = 'Срок действия кода истёк.';
        [ui.image, ui.instruction, ui.open, ui.toggle, ui.copy, ui.fallback].forEach(function (el) { el.hidden = true; });
      } else if (minutes <= 5) {
        ui.time.textContent = 'До окончания оплаты менее ' + (minutes === 1 ? 'минуты.' : minutes + ' мин.');
      } else {
        var date = new Date(deadline);
        var options = {hour:'2-digit', minute:'2-digit'};
        if (date.toDateString() !== new Date().toDateString()) { options.day = 'numeric'; options.month = 'short'; }
        ui.time.textContent = 'Действует до ' + date.toLocaleString('ru-RU', options);
      }
    }
    function placeCheck() {
      var prominent = offline || Date.now() >= Math.min(deadline, started + 45000);
      if (prominent && ui.check.parentNode !== front) front.insertBefore(ui.check, ui.retry);
      if (!prominent && ui.check.parentNode !== ui['help-check']) ui['help-check'].appendChild(ui.check);
      ui.check.hidden = false;
      ui.help.hidden = prominent && ui.fallback.hidden && ui.copy.hidden;
    }
    function schedule() {
      var now = Date.now();
      var delay = now < started + 300000 ? 3000 : now < started + 900000 ? 5000 : 10000;
      if (now >= deadline) delay = 15000;
      else delay = Math.min(delay, deadline - now);
      clearTimeout(timer);
      timer = setTimeout(check, Math.max(50, delay));
    }
    function check(event) {
      if (stopped || verifiedFailure || request || document.hidden) return;
      if (!document.documentElement.contains(panel)) { dispose(); return; }
      clearTimeout(timer);
      updateClock();
      placeCheck();
      if (Date.now() >= deadline) tell('Проверяем, прошла ли оплата.');
      request = new XMLHttpRequest();
      request.open('GET', statusUrl);
      request.timeout = 10000;
      request.setRequestHeader('Cache-Control', 'no-cache');
      ui.check.disabled = true;
      request.onloadend = function () {
        var status;
        if (request.status === 200) {
          try { status = JSON.parse(request.responseText); } catch (ignore) {}
        }
        request = null;
        if (stopped || !document.documentElement.contains(panel)) { dispose(); return; }
        ui.check.disabled = false;
        if (status && status.paid) { dispose(); config.paid(); return; }
        if (status && status.failed && !status.reconcile_required) {
          verifiedFailure = true;
          clearTimeout(expiryTimer);
          [ui.image,ui.instruction,ui.open,ui.toggle,ui.help,ui.check,ui.time].forEach(function (el) { el.hidden = true; });
          tell('Этот платёж завершён без оплаты.');
          ui.retry.hidden = false;
          ui.back.hidden = !config.multiple;
          return;
        }
        offline = !status || !status.status || status.check_unavailable || status.status === 'UNKNOWN' || status.status === 'NOT_FOUND';
        updateClock();
        placeCheck();
        if (offline) tell('Не удалось получить подтверждение. Проверим ещё раз автоматически.');
        else if (Date.now() >= deadline) tell('Ждём окончательный статус от банка. Повторно оплачивать пока не нужно.');
        else if (event && event.type === 'click') tell('Банк пока не подтвердил оплату. Проверка продолжится автоматически.');
        else tell('После оплаты страница обновится автоматически.');
        schedule();
      };
      request.send();
    }
    function lostConnection() {
      if (verifiedFailure) return;
      offline = true;
      placeCheck();
      tell('Нет связи. Проверим оплату, когда соединение восстановится.');
    }
    function resume() { if (!document.hidden) check(); }
    function copyLink() {
      function fallback() {
        var field = document.createElement('textarea');
        field.value = payment.qr_payload;
        field.style.cssText = 'position:fixed;left:-9999px';
        panel.appendChild(field); field.select();
        var copied = false;
        try { copied = document.execCommand('copy'); } catch (ignore) {}
        panel.removeChild(field);
        if (!stopped) ui.copy.textContent = copied ? 'Ссылка скопирована' : 'Не удалось скопировать ссылку';
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(payment.qr_payload).then(function () {
          if (!stopped) ui.copy.textContent = 'Ссылка скопирована';
        }, function () { if (!stopped) fallback(); });
      } else fallback();
    }
    function toggleImage() {
      ui.image.hidden = !ui.image.hidden;
      ui.toggle.textContent = ui.image.hidden ? 'Показать QR-код' : 'Скрыть QR-код';
      ui.toggle.setAttribute('aria-expanded', String(!ui.image.hidden));
    }
    function restore(retry) {
      if (!verifiedFailure || stopped) return;
      dispose();
      config.restore(retry);
    }
    function dispose() {
      stopped = true;
      clearTimeout(timer);
      clearTimeout(expiryTimer);
      if (request) { request.onloadend = null; request.abort(); request = null; }
      document.removeEventListener('visibilitychange', resume);
      window.removeEventListener('pageshow', resume);
      window.removeEventListener('focus', resume);
      window.removeEventListener('online', resume);
      window.removeEventListener('offline', lostConnection);
      ui.check.onclick = ui.copy.onclick = ui.toggle.onclick = ui.retry.onclick = ui.back.onclick = null;
      panel.hidden = true;
    }

    panel.hidden = false;
    ui.amount.textContent = config.amount || '';
    if (hasImage) ui.image.src = payment.qr_img_src;
    else ui.image.removeAttribute('src');
    if (hasLink) { ui.open.href = payment.qr_payload; ui.fallback.href = payment.qr_payload; }
    else { ui.open.removeAttribute('href'); ui.fallback.removeAttribute('href'); }
    ui.image.hidden = !hasImage || preferLink;
    ui.open.hidden = !preferLink;
    ui.instruction.hidden = ui.image.hidden;
    ui.toggle.hidden = !preferLink || !hasImage;
    ui.toggle.setAttribute('aria-expanded', 'false');
    ui.toggle.textContent = 'Показать QR-код';
    ui.copy.hidden = !hasLink;
    ui.copy.textContent = 'Скопировать ссылку';
    ui.fallback.hidden = !hasLink || preferLink;
    ui.retry.hidden = ui.back.hidden = true;
    ui.time.hidden = false;
    ui.help.open = false;
    ui.check.disabled = false;
    ui.check.onclick = check; ui.copy.onclick = copyLink; ui.toggle.onclick = toggleImage;
    ui.retry.onclick = function () { restore(true); };
    ui.back.onclick = function () { restore(false); };
    tell('После оплаты страница обновится автоматически.');
    updateClock(); placeCheck();
    document.addEventListener('visibilitychange', resume);
    window.addEventListener('pageshow', resume);
    window.addEventListener('focus', resume);
    window.addEventListener('online', resume);
    window.addEventListener('offline', lostConnection);
    panel.querySelector('h3').focus();
    if (Date.now() >= deadline) check();
    else {
      expiryTimer = setTimeout(function () {
        updateClock();
        placeCheck();
        check();
      }, deadline - Date.now());
      schedule();
    }
    return dispose;
  };
})();
