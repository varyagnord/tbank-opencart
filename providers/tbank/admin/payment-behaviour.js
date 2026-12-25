  // Conditional visibility for Two-Stage (T) Auto-Confirm & Hold Status duplicate warnings
  function syncPayTypeFieldsState() {
    var payType = String($('#input-tbank-pay-type').val() || 'O');
    var isHold = (payType === 'T');
    var autoConfirmMode = String($('#input-tbank-auto-confirm-mode').val() || 'manual');

    $('#tbank-hold-receipt-note').toggle($('#input-tbank-pay-type').val() === 'T');
    $('#group-tbank-auto-confirm').toggle(isHold);
    var showConfirmStatus = isHold && autoConfirmMode === 'auto_on_status';
    $('#input-tbank-auto-confirm-status-id').prop('required', showConfirmStatus);
    $('#tbank-auto-confirm-status-wrap').toggle(showConfirmStatus);

    var statusNew = String($('select[name="payment_tbank_order_status_new"]').val() || '');
    var statusAuth = String($('select[name="payment_tbank_order_status_authorized"]').val() || '');
    var statusConf = String($('select[name="payment_tbank_order_status_confirmed"]').val() || '');
    var statusRef = String($('select[name="payment_tbank_order_status_refunded"]').val() || '');
    var statusRej = String($('select[name="payment_tbank_order_status_rejected"]').val() || '');
    var confirmTrigger = String($('#input-tbank-auto-confirm-status-id').val() || '');

    var badConfirmTrigger = showConfirmStatus && confirmTrigger !== '' && (
      confirmTrigger === statusNew ||
      confirmTrigger === statusAuth ||
      confirmTrigger === statusRef ||
      confirmTrigger === statusRej
    );
    $('#tbank-auto-confirm-same-status-warn').toggle(badConfirmTrigger);

    var fiscalOn = $('#input-tbank-fiscal-enabled').val() === '1';
    var closingAuto = fiscalOn && String($('#input-tbank-closing-mode').val() || '') === 'auto_on_status';
    var closingTrigger = String($('#input-tbank-closing-status-id').val() || '');
    $('#tbank-auto-confirm-same-closing-warn').toggle(Boolean(showConfirmStatus && closingAuto && confirmTrigger !== '' && confirmTrigger === closingTrigger));

    var badHoldStatus = isHold && statusAuth !== '' && statusAuth !== '0' && (
      statusAuth === statusConf || statusAuth === statusNew
    );
    $('#tbank-auth-same-status-warn').toggle(badHoldStatus);
  }

  $('#input-tbank-pay-type, #input-tbank-auto-confirm-mode, #input-tbank-auto-confirm-status-id, #input-tbank-fiscal-enabled, #input-tbank-payment-method, #input-tbank-closing-mode, #input-tbank-closing-status-id').on('change', syncPayTypeFieldsState);
  $('select[name="payment_tbank_order_status_new"], select[name="payment_tbank_order_status_authorized"], select[name="payment_tbank_order_status_confirmed"], select[name="payment_tbank_order_status_refunded"], select[name="payment_tbank_order_status_rejected"]').on('change', syncPayTypeFieldsState);
  syncPayTypeFieldsState();

  function syncChannelsAndLimitsWarnings() {
    var hasAnyChannel = $('input[name="payment_tbank_enable_card"]').is(':checked') ||
      $('input[name="payment_tbank_enable_sbp_qr"]').is(':checked') ||
      $('input[name="payment_tbank_enable_tpay"]').is(':checked');
    $('#tbank-no-channels-warn').toggle(!hasAnyChannel);

    var minT = parseFloat($('#input-tbank-min-total').val() || '0') || 0;
    var maxT = parseFloat($('#input-tbank-max-total').val() || '0') || 0;
    $('#tbank-min-max-warn').toggle(minT > 0 && maxT > 0 && minT > maxT);
  }
  $(document).on('change input', 'input[name="payment_tbank_enable_card"], input[name="payment_tbank_enable_sbp_qr"], input[name="payment_tbank_enable_tpay"], #input-tbank-min-total, #input-tbank-max-total', syncChannelsAndLimitsWarnings);
  syncChannelsAndLimitsWarnings();

  // Flow mode 3-card switcher, amount/fee toggles & 54-FZ receipt preview
  function syncFlowModeState() {
    var $checked = $('input[name="payment_tbank_flow_mode"]:checked');
    var mode = $checked.length ? String($checked.val()) : 'immediate';
    var payLaterChecked = $('input[name="payment_tbank_allow_pay_later"]').is(':checked');
    $('.tbank-flow-card').removeClass('is-active');
    if ($checked.length) {
      $checked.closest('.tbank-flow-card').addClass('is-active');
    }
    var showDeferredStatus = (mode === 'deferred' || mode === 'stock_check' || payLaterChecked);
    $('#group-tbank-deferred-status').toggle(showDeferredStatus);
    $('#group-tbank-pay-later').toggle(mode !== 'deferred');

    var deferredStatusId = String($('#input-tbank-deferred-status-id').val() || '');
    var confirmedStatusId = String($('select[name="payment_tbank_order_status_confirmed"]').val() || '');
    var isDeferredAllowed = false;
    $('input[name="payment_tbank_allowed_pay_statuses[]"]:checked').each(function() {
      if (String($(this).val()) === deferredStatusId) {
        isDeferredAllowed = true;
      }
    });
    $('#tbank-paylater-status-warn').toggle(Boolean(mode !== 'deferred' && payLaterChecked && deferredStatusId !== '' && !isDeferredAllowed));
    $('#tbank-deferred-confirmed-warn').toggle(Boolean(showDeferredStatus && deferredStatusId !== '' && confirmedStatusId !== '' && confirmedStatusId !== '0' && deferredStatusId === confirmedStatusId));
  }
  $(document).on('change', 'input[name="payment_tbank_flow_mode"], input[name="payment_tbank_allow_pay_later"], #input-tbank-deferred-status-id, input[name="payment_tbank_allowed_pay_statuses[]"], select[name="payment_tbank_order_status_confirmed"]', syncFlowModeState);
  syncFlowModeState();

  function syncAmountState() {
    var amtMode = String($('#input-tbank-amount-mode').val() || 'full');
    $('#wrap-tbank-prepay-percent').toggle(amtMode === 'percent');
    $('#wrap-tbank-prepay-fixed').toggle(amtMode === 'fixed');

    var parts = [];
    if (amtMode === 'full') parts.push('100% заказа');
    else if (amtMode === 'without_shipping') parts.push('без доставки');
    else if (amtMode === 'percent') parts.push('предоплата ' + ($('#input-tbank-prepay-percent').val() || '30') + '%');
    else if (amtMode === 'fixed') parts.push('фикс ' + ($('#input-tbank-prepay-fixed').val() || '1000') + ' ₽');
    $('#tbank-pricing-summary-text').text(parts.join(' · '));
  }
  $('#input-tbank-amount-mode, #input-tbank-prepay-percent, #input-tbank-prepay-fixed').on('change input', syncAmountState);
  syncAmountState();

  $('#input-tbank-send-basket-items').on('change', function() {
    $('#wrap-tbank-summary-name').toggle(!$(this).is(':checked'));
  });

  $('#input-tbank-ssl-mode').on('change', function() {
    $('#group-tbank-custom-pem').toggle($(this).val() === 'custom_pem');
  });

  $('#btn-tbank-preview-receipt').on('click', function() {
    var $btn = $(this).prop('disabled', true);
    var $box = $('#tbank-receipt-preview-box').show().html('<i class="fa fa-spinner fa-spin"></i> Расчёт чека 54-ФЗ...');
    var formData = $('#form-payment-tbank').serializeArray();
    var hasSendBasket = false;
    var hasNormPhone = false;
    for (var fi = 0; fi < formData.length; fi++) {
      if (formData[fi].name === 'payment_tbank_send_basket_items') hasSendBasket = true;
      if (formData[fi].name === 'payment_tbank_normalize_phone_e164') hasNormPhone = true;
    }
    if (!hasSendBasket) formData.push({ name: 'payment_tbank_send_basket_items', value: '0' });
    if (!hasNormPhone) formData.push({ name: 'payment_tbank_normalize_phone_e164', value: '0' });
    formData.push({ name: 'preview_order_id', value: String($('#input-tbank-preview-order-id').val() || '').trim() });
    $.ajax({
      url: URL_PREVIEW_RECEIPT,
      type: 'POST',
      dataType: 'json',
      data: formData,
      timeout: 15000
    }).done(function(res) {
      $btn.prop('disabled', false);
      if (!res || !res.success || !res.receipt) {
        $box.empty().append($('<div/>', { 'class': 'alert alert-danger', style: 'margin:0;' }).text((res && res.error) ? res.error : 'Не удалось сформировать предпросмотр.'));
        return;
      }
      var r = res.receipt;
      var $hdr = $('<div/>', { style: 'font-size:12.5px;margin-bottom:8px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;' });
      $hdr.append($('<strong/>').text((res.source === 'order' ? ('Заказ #' + res.order_id) : 'Тестовая корзина') + ' · ФФД ' + (r.FfdVersion || '1.2') + ' · СНО: ' + (r.Taxation || '')));
      $hdr.append($('<span/>', { style: res.is_balanced ? 'color:#047857;font-weight:600;' : 'color:#b91c1c;font-weight:600;' }).text((res.items_sum_kop / 100).toFixed(2) + ' ₽ (' + (res.is_balanced ? 'баланс точен' : 'расхождение') + ')'));
      var $tbl = $('<table/>', { 'class': 'table table-bordered table-condensed', style: 'background:#fff;margin-bottom:8px;font-size:12px;' });
      $tbl.append('<thead><tr><th>Позиция</th><th>Кол-во</th><th>НДС</th><th class="text-right">Сумма</th></tr></thead>');
      var $tb = $('<tbody/>');
      (r.Items || []).forEach(function(it) {
        var $tr = $('<tr/>');
        $tr.append($('<td/>').text(it.Name || ''));
        $tr.append($('<td/>').text(String(it.Quantity || 1) + ' ' + (it.MeasurementUnit || '')));
        $tr.append($('<td/>').text(it.Tax || 'none'));
        $tr.append($('<td/>', { 'class': 'text-right tbank-mono' }).text(((parseInt(it.Amount, 10) || 0) / 100).toFixed(2) + ' ₽'));
        $tb.append($tr);
      });
      $tbl.append($tb);
      var $pre = $('<pre/>', { style: 'margin:0;max-height:180px;overflow:auto;font-size:11px;background:#fff;' }).text(JSON.stringify(r, null, 2));
      $box.empty().append($hdr, $tbl, $pre);
    }).fail(function(xhr, textStatus, errorThrown) {
      $btn.prop('disabled', false);
      $box.empty().append($('<div/>', { 'class': 'alert alert-danger', style: 'margin:0;' }).text(describeAjaxFailure(xhr, textStatus, errorThrown)));
    });
  });

  $('#btn-tbank-toggle-email-tpl').on('click', function() {
    $('#tbank-email-tpl-wrap').slideToggle(150);
  });

  $(document).on('click', '.js-tbank-tpl-tag', function() {
    var tag = $(this).attr('data-tag') || '';
    var el = document.getElementById('input-tbank-pay-link-body');
    if (!el || !tag) return;
    var start = typeof el.selectionStart === 'number' ? el.selectionStart : el.value.length;
    var end = typeof el.selectionEnd === 'number' ? el.selectionEnd : el.value.length;
    el.value = el.value.slice(0, start) + tag + el.value.slice(end);
    el.focus();
    if (typeof el.setSelectionRange === 'function') {
      el.setSelectionRange(start + tag.length, start + tag.length);
    }
  });
