(function () {
  var $dialog = $('#tbank-document-modal').last().appendTo('body');
  var $feedback = $dialog.find('.tbank-document-feedback');
  var $tip = $('<div class="tbank-document-tooltip" role="tooltip" id="tbank-document-tip"></div>').hide().appendTo('body');
  var iconSelector = '.tbank-document-icon';
  var recipient = $dialog.attr('data-email');
  var timer, trigger, current, generation = 0, pending = false;

  function hideTip() {
    clearTimeout(timer);
    $tip.hide();
    $(iconSelector + '[aria-describedby="tbank-document-tip"]').removeAttr('aria-describedby');
  }

  $(document).on('mouseenter focusin', iconSelector, function () {
    var button = this;
    hideTip();
    timer = setTimeout(function () {
      if (!document.contains(button)) return;
      var rect = button.getBoundingClientRect();
      $tip.text(button.getAttribute('aria-label')).show();
      var left = Math.max(8, Math.min(rect.left + (rect.width - $tip.outerWidth()) / 2, window.innerWidth - $tip.outerWidth() - 8));
      var top = rect.top - $tip.outerHeight() - 6;
      $tip.css({left:left, top:top < 2 ? rect.bottom + 5 : top});
      button.setAttribute('aria-describedby', 'tbank-document-tip');
    }, 350);
  }).on('mouseleave focusout', iconSelector, hideTip).on('keydown', iconSelector, function (e) {
    if (e.key === 'Escape') hideTip();
  });
  $(window).on('scroll resize', hideTip);

  function controls() {
    $dialog.find('.js-document-email').prop('disabled', pending || !current.url || !recipient);
    $dialog.find('.js-document-save-kind').prop('disabled', pending || $('#tbank-document-kind').val() === (current.kind || 'unassigned'));
    $dialog.find('.js-document-copy').prop('disabled', current.conflict);
  }

  function display() {
    $dialog.find('.js-document-copy-text').remove();
    $('#tbank-document-title').text(current.title);
    var $fields = $dialog.find('.tbank-document-fields').empty();
    var $total;
    $.each(current.fields, function (name, value) {
      var isTotal = name === 'Сумма';
      var $row = $('<div>').append($('<dt>').text(isTotal ? 'Итого' : name), $('<dd>').text(value));
      if (isTotal) $total = $row.addClass('tbank-document-total');
      else $fields.append($row);
    });
    if ($total) $fields.append($total);
    $dialog.find('.tbank-document-original').toggle(!!current.url);
    $dialog.find('.js-document-link').attr('href', current.url || null);
    var $frame = $dialog.find('.js-document-frame');
    if (!current.url) $frame.empty();
    else if ($frame.find('iframe').attr('src') !== current.url) {
      $frame.empty().append($('<iframe title="Оригинал электронного чека" sandbox="allow-scripts" referrerpolicy="no-referrer"></iframe>').attr('src', current.url));
    }
    $dialog.find('.js-document-kind').toggle(current.editable).prop('open', false);
    $('#tbank-document-kind').val(current.kind || 'unassigned');
    var note = '';
    if (current.conflict) note = 'Реквизиты в уведомлениях расходятся. Сверьте документ с кассой.';
    else if (current.untrusted) note = 'Адрес из уведомления требует подтверждения оператора. Для проверки доступны фискальные реквизиты.';
    else if (!current.url) note = 'Ссылка на оригинал отсутствует. Можно скопировать реквизиты для сверки с кассой.';
    $dialog.find('.js-document-note').text(note).toggle(!!note);
    $dialog.find('.js-document-recipient').text(recipient ? 'Получатель из заказа: ' + recipient : 'В заказе отсутствует корректный e-mail покупателя.');
    controls();
  }

  $(document).on('click', iconSelector, function () {
    hideTip();
    trigger = this;
    generation++;
    pending = false;
    current = JSON.parse(trigger.getAttribute('data-document'));
    $feedback.empty();
    display();
    $dialog.modal('show');
  });

  $dialog.on('shown.bs.modal', function () {
    $dialog.find('.close').focus();
  }).on('hidden.bs.modal', function () {
    generation++;
    $dialog.find('.js-document-frame').empty();
    if (trigger && document.contains(trigger)) trigger.focus();
  }).on('keydown', function (e) {
    if (e.key !== 'Tab') return;
    var $targets = $dialog.find('button:enabled, a[href], summary, select:enabled, iframe').filter(':visible');
    if ($targets.length && e.target === $targets[e.shiftKey ? 0 : $targets.length - 1]) {
      e.preventDefault();
      $targets.eq(e.shiftKey ? -1 : 0).focus();
    }
  });

  $dialog.on('change', '#tbank-document-kind', controls)
    .on('click', '.js-document-copy', function () {
      if (current.conflict) return;
      var lines = [current.title];
      $.each(current.fields, function (name, value) { lines.push(name + ': ' + value); });
      if (current.url) lines.push(current.url);
      var text = lines.join('\n');
      var copyGeneration = generation;
      function fallback() {
        if (copyGeneration !== generation) return;
        $dialog.find('.js-document-copy-text').remove();
        var $area = $('<textarea class="js-document-copy-text" readonly aria-label="Текст для копирования">').val(text).appendTo($dialog.find('.modal-body'));
        $area[0].select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (ignore) {}
        if (ok) { $area.remove(); $dialog.find('.js-document-copy').focus(); }
        $feedback.text(ok ? 'Скопировано.' : 'Текст выделен. Скопируйте его системной командой.');
      }
      if (!navigator.clipboard || !navigator.clipboard.writeText) return fallback();
      navigator.clipboard.writeText(text).then(function () {
        if (copyGeneration === generation) $feedback.text('Скопировано.');
      }, fallback);
    });

  function submit(action) {
    if (pending) return;
    var requestGeneration = generation;
    var data = {action:action, order_id:TBANK_ORDER_ID, payment_id:trigger.getAttribute('data-payment-id'),
      document_id:trigger.getAttribute('data-document-id')};
    if (action === 'label') {
      data.kind = $('#tbank-document-kind').val();
      if (data.kind === 'unassigned') data.kind = '';
      data.previous_kind = current.kind;
    } else {
      data.expected_email = recipient;
    }
    pending = true;
    controls();
    $feedback.text(action === 'email' ? 'Передаём письмо почтовой службе…' : 'Сохраняем вид чека…');
    $.ajax({url:decodeOcUrl($dialog.attr('data-endpoint')), type:'POST', dataType:'json', timeout:30000, data:data})
      .done(function (result) {
        if (requestGeneration !== generation) return;
        if (!result || !result.success) { $feedback.text((result && result.error) || 'Действие не подтверждено.'); return; }
        if (action === 'label') {
          current = result.document;
          $(trigger).attr({'data-document':JSON.stringify(current), 'aria-label':current.title});
          display();
          $dialog.find('.js-document-kind summary').focus();
        }
        $feedback.text(result.message || 'Вид чека сохранён.');
      }).fail(function () {
        if (requestGeneration === generation) $feedback.text(action === 'email'
          ? 'Результат отправки неизвестен. Проверьте почту магазина перед повтором.' : 'Результат сохранения неизвестен. Обновите заказ.');
      }).always(function () {
        if (requestGeneration === generation) { pending = false; controls(); }
      });
  }
  $dialog.on('click', '.js-document-save-kind', function () { submit('label'); })
    .on('click', '.js-document-email', function () { submit('email'); });
})();
