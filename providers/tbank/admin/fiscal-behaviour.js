  function rebuildVatSelect($sel, isPrepay) {
    if (!$sel.length) return;
    var cur = String($sel.val() || $sel.attr('data-current') || 'none');
    var mapped = isPrepay ? (DIRECT_TO_PREPAY[cur] || cur) : (PREPAY_TO_DIRECT[cur] || cur);
    var opts = isPrepay ? PREPAYMENT_VAT_OPTS : DIRECT_VAT_OPTS;
    var exists = false;
    for (var i = 0; i < opts.length; i++) {
      if (opts[i].code === mapped) { exists = true; break; }
    }
    var targetVal = exists ? mapped : 'none';
    $sel.empty();
    for (var j = 0; j < opts.length; j++) {
      var $opt = $('<option/>', { value: opts[j].code }).text(opts[j].label);
      if (opts[j].code === targetVal) {
        $opt.prop('selected', true);
      }
      $sel.append($opt);
    }
    $sel.val(targetVal).attr('data-current', targetVal);
  }

  function updateVatHint(isPrepay, fiscalEnabled) {
    var $hint = $('#tbank-vat-closing-hint');
    if (!$hint.length) return;
    if (!fiscalEnabled) {
      $hint.hide();
      return;
    }
    function describe(code) {
      var text = VAT_SHORT_LABELS[code];
      if (isPrepay && PREPAY_TO_DIRECT[code]) text += ' → ' + VAT_SHORT_LABELS[PREPAY_TO_DIRECT[code]];
      return text;
    }
    var byClass = $('#input-tbank-vat-mode').val() === 'by_tax_class';
    var msg = (byClass ? 'Товары без назначенной ставки' : 'Товары') + ' — ' +
      describe($('#input-tbank-default-vat').val()) + '. Доставка — ' + describe($('#input-tbank-shipping-vat').val()) + '.';
    if (msg.indexOf('→') !== -1) msg += ' Стрелка показывает переход от предоплаты к полному расчёту.';
    $hint.text(msg).show();
  }

  var savedClosingMode = String($('#input-tbank-closing-mode').val() || 'manual');
  $('#input-tbank-closing-mode').on('change', function() {
    if (!$(this).prop('disabled')) {
      savedClosingMode = String($(this).val() || 'manual');
    }
    syncFiscalFieldsState();
  });
  function renderMarkConfig() {
    var atScan = $('#tb-mark-mode').val() !== 'registration';
    $('#tb-mark-scan-settings').toggle(atScan).find('input,select').prop('disabled', !atScan);
    var id = $('#tb-mark-provider').val();
    var cloud = id === 'cloud';
    var active = $('#tb-mark-provider option:selected').attr('data-supported') === '1';
    $('#tb-mark-empty').toggle(!id);
    $('#tb-mark-contact').toggle(!!id && !active);
    $('#tb-mark-credentials').toggle(active);
    $('#tb-mark-inn').toggle(cloud);
    var business = id === 'business', komtet = id === 'komtet';
    $('#tb-mark-ferma-hint').toggle(id === 'ferma');
    $('#tb-mark-komtet-hint').toggle(komtet);
    $('#tb-mark-business-hint,#tb-mark-integration').toggle(business);
    $('#tb-mark-group').toggle(business || id === 'atol' || id === 'evotor');
    $('label[for="tb-mark-group-input"]').text(business ? 'ID кассы (при необходимости)' : 'Код группы касс');
    $('label[for="tb-mark-login"]').text(cloud ? 'Public ID' : (komtet ? 'ID магазина' : 'Логин API кассы'));
    $('label[for="tb-mark-pw"]').text(cloud ? 'API Secret' : (komtet ? 'Секретный ключ магазина' : 'Пароль API кассы'));
    $('#tb-mark-lang').parent().toggle(!/[a-z]/i.test($('#tb-mark-attr').val() || ''));
    $('#tb-mark-values').toggle($('#tb-mark-attr').val() !== '0');
  }
  $('#tb-mark-provider').on('change', function() {
    $('#tb-mark-login,#tb-mark-pw,#tb-mark-inn-input,#tb-mark-group-input,#tb-mark-integration-input').val('');
    $('#tb-mark-pw').attr('placeholder', '');
  });
  $('#tb-mark-attr').on('change', function() {
    var isColumn = /[a-z]/i.test(this.value);
    if (isColumn) { $('#tb-mark-yes').val('1'); $('#tb-mark-no').val('0'); }
    renderMarkConfig();
  });
  $('#tb-mark-mode,#tb-mark-provider').on('change', renderMarkConfig);
  renderMarkConfig();
  $('#tb-mark-categories').on('change', 'input', function() {
    $('#tb-mark-category-ids').val($('#tb-mark-categories input:checked').map(function(){ return this.value; }).get().join(','));
  });
  $('#tb-mark-category-filter').on('input', function() {
    var term = this.value.toLowerCase();
    $('#tb-mark-categories label').each(function() { $(this).toggle($(this).text().toLowerCase().indexOf(term) >= 0); });
  });
  var markSearchTimer, markSearchId = 0;
  $('#tb-mark-product-search').on('input', function() {
    var term = this.value.trim(), request = ++markSearchId, $results = $('#tb-mark-product-results').empty();
    clearTimeout(markSearchTimer);
    if (term.length < 2) return;
    markSearchTimer = setTimeout(function() {
      $.post('{{ mark_search_url|e('js') }}', {q:term, store_id:'{{ store_id }}'}, null, 'json').done(function(res) {
        if (request !== markSearchId) return;
        if (!res.rows || !res.rows.length) { $results.text('Товары не найдены'); return; }
        var sourceNames = {manual:'список отдельных товаров', attribute:'атрибут каталога', erp:'поле ERP',
          category:'категория', default:'правило по умолчанию'};
        if (res.profile_error) $results.append($('<p class="text-warning">').text(res.profile_error));
        else if (res.rows[0].mark_requirement) {
          var unknownCount = res.rows.filter(function(row) { return row.mark_requirement === 'unknown'; }).length;
          $results.append($('<p class="help-block">').text('По сохранённым правилам · в найденных товарах без признака: ' + unknownCount));
        }
        $.each(res.rows, function(i, row) {
          var $line = $('<div>').css('padding','4px 0').text(row.name + ' · ' + row.model + ' · #' + row.product_id + ' ');
          var labels = {required:'Нужен код', plain:'Без маркировки', unknown:'Признак не определён'};
          if (labels[row.mark_requirement]) {
            $line.text($line.text() + '· ' + labels[row.mark_requirement]
              + (sourceNames[row.mark_source] ? ' (' + sourceNames[row.mark_source] + ') ' : ' '));
          }
          if (row.gtin || row.gtin_issue) {
            $line.append($('<div class="help-block">').text(row.gtin ? 'GTIN ' + row.gtin : row.gtin_issue));
          }
          $.each(['marked','plain'], function(n, key) {
            $('<button type="button" class="btn btn-default btn-sm">').text(n ? 'Без маркировки' : 'Нужен код').on('click', function() {
              $.each(['marked','plain'], function(j, field) {
                var $input = $('#tb-mark-' + field);
                var ids = $input.val().split(/[\s,;]+/).filter(function(v){ return v && v !== String(row.product_id); });
                if (field === key) ids.push(String(row.product_id));
                $input.val(ids.join(', ')).trigger('change');
              });
              $line.find('.js-tbank-pending-rule').remove();
              $line.append($('<span class="js-tbank-pending-rule text-info">').text(n ? ' Без маркировки · сохраните настройки' : ' Нужен код · сохраните настройки'));
            }).appendTo($line);
            $line.append(window.TbankHelp.button(n ? 'mark_set_plain' : 'mark_set_required'));
          });
          $results.append($line);
        });
      }).fail(function(){ if (request === markSearchId) $results.text('Не удалось загрузить список товаров. Повторите поиск.'); });
    }, 350);
  });
  function updateClosingSameStatusWarn() {
    var $warn = $('#tbank-closing-same-status-warn');
    if (!$warn.length) return;
    var closingStatusId = String($('#input-tbank-closing-status-id').val() || '');
    var confirmedStatusId = String($('select[name="payment_tbank_order_status_confirmed"]').val() || '');
    var showWarn = ($('#tbank-closing-status-wrap').is(':visible') && closingStatusId !== '' && closingStatusId === confirmedStatusId);
    $warn.toggle(showWarn);
  }

  $('#input-tbank-closing-status-id, select[name="payment_tbank_order_status_confirmed"]').on('change', updateClosingSameStatusWarn);

  function syncFiscalFieldsState() {
    var enabled = $('#input-tbank-fiscal-enabled').val() === '1';
    var pm = String($('#input-tbank-payment-method').val() || 'full_prepayment');
    var isPrepay = (pm === 'full_prepayment' || pm === 'prepayment' || pm === 'advance');
    var vatMode = String($('#input-tbank-vat-mode').val() || 'single');

    rebuildVatSelect($('#input-tbank-default-vat'), isPrepay);
    rebuildVatSelect($('#input-tbank-shipping-vat'), isPrepay);

    var $fields = $('#tbank-fiscal-fields');
    $('#tbank-fiscal-disabled-note').toggle(!enabled);
    $fields.toggleClass('tbank-disabled-block', !enabled);
    $fields.attr('title', enabled ? '' : 'Фискализация отключена — включите передачу чеков 54-ФЗ выше, чтобы изменять эти параметры');
    $fields.find('input, select, textarea, button').prop('disabled', !enabled);

    $('#tbank-tax-class-map-wrap').toggle(vatMode === 'by_tax_class');

    var $closingMode = $('#input-tbank-closing-mode');
    var closingAllowed = enabled;
    $closingMode.prop('disabled', !closingAllowed);
    $('#input-tbank-closing-status-id').prop('disabled', !closingAllowed);
    if (enabled) $closingMode.val(savedClosingMode);
    var activeClosingMode = String($closingMode.val() || 'disabled');
    $('#tbank-closing-status-wrap').toggle(closingAllowed && activeClosingMode === 'auto_on_status');
    $('#input-tbank-closing-status-id').prop('required', closingAllowed && activeClosingMode === 'auto_on_status');
    $('#tbank-closing-disabled-reason').toggle(enabled && !isPrepay);

    var ffdVersion = String($('#input-tbank-ffd-version').val() || '1.2');
    var sendBasket = $('#input-tbank-send-basket-items').is(':checked');
    var markingAllowed = enabled && ffdVersion === '1.2' && sendBasket;
    $('#input-tbank-marking-enabled').prop('disabled', !enabled);
    var markingReason = ffdVersion !== '1.2'
      ? 'Маркировка «Честный Знак» поддерживается только в ФФД 1.2. Переключите версию ФФД выше на 1.2.'
      : 'Маркировка «Честный Знак» требует потоварной передачи корзины — включите «Передавать позиции корзины» ниже.';
    $('#tbank-marking-ffd-hint-text').text(markingReason);
    $('#tbank-marking-ffd-hint').toggle(enabled && !markingAllowed);

    var markingChecked = $('#input-tbank-marking-enabled').is(':checked');
    $('#tb-mark-config').toggle(Boolean(enabled && markingChecked));
    renderMarkConfig();
    $('#tbank-marking-method-warn').toggle(Boolean(enabled && markingAllowed && markingChecked && !isPrepay));
    $('#tbank-marking-auto-closing-warn').toggle(Boolean(enabled && isPrepay && markingAllowed && markingChecked && activeClosingMode === 'auto_on_status'));

    updateClosingSameStatusWarn();
    updateVatHint(isPrepay, enabled);
  }

  $('#input-tbank-fiscal-enabled, #input-tbank-ffd-version, #input-tbank-payment-method, #input-tbank-vat-mode, #input-tbank-marking-enabled, #input-tbank-send-basket-items, #input-tbank-closing-mode').on('change', syncFiscalFieldsState);
  $('#input-tbank-default-vat, #input-tbank-shipping-vat').on('change', function() {
    $(this).attr('data-current', String($(this).val() || 'none'));
    var enabled = $('#input-tbank-fiscal-enabled').val() === '1';
    var pm = String($('#input-tbank-payment-method').val() || 'full_prepayment');
    var isPrepay = (pm === 'full_prepayment' || pm === 'prepayment' || pm === 'advance');
    updateVatHint(isPrepay, enabled);
  });
  syncFiscalFieldsState();
