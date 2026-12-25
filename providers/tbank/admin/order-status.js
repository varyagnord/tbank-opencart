  // 1-click creation of dedicated "Оплата заморожена на карте" order status
  $('#btn-tbank-create-hold-status').on('click', function() {
    var $btn = $(this).prop('disabled', true);
    var origHtml = $btn.html();
    $btn.html('<i class="fa fa-spinner fa-spin"></i> Создание статуса...');
    $.ajax({
      url: URL_CREATE_HOLD_STATUS,
      type: 'POST',
      data: {},
      dataType: 'json',
      timeout: 15000
    }).done(function(res) {
      $btn.prop('disabled', false).html(origHtml);
      if (res && res.success && res.order_status_id) {
        var newId = String(res.order_status_id);
        var newName = String(res.name || 'Оплата заморожена на карте');
        $('.js-tbank-order-status-select, #input-tbank-closing-status-id, #input-tbank-auto-confirm-status-id').each(function() {
          var $sel = $(this);
          if (!$sel.find('option[value="' + newId + '"]').length) {
            $sel.append($('<option/>', { value: newId }).text(newName));
          }
        });
        var $payBox = $('#tbank-allowed-pay-statuses-box');
        if ($payBox.length && !$payBox.find('input[type="checkbox"][value="' + newId + '"]').length) {
          var $cb = $('<input/>', { type: 'checkbox', name: 'payment_tbank_allowed_pay_statuses[]', value: newId });
          var $lbl = $('<label/>').append($cb, document.createTextNode(' ' + newName));
          $payBox.append($('<div/>', { 'class': 'checkbox', style: 'margin:3px 0;' }).append($lbl));
        }
        $('select[name="payment_tbank_order_status_authorized"]').val(newId);
        $('#tbank-create-hold-status-wrap').hide();
        syncPayTypeFieldsState();
        showToast(
          'success',
          res.created ? 'Статус создан' : 'Статус найден и выбран',
          '«' + newName + '» (ID ' + newId + ') назначен для холдирования (AUTHORIZED). Нажмите «Сохранить» вверху страницы.'
        );
      } else {
        var err = (res && res.error) ? res.error : 'Не удалось создать статус заказа.';
        showToast('danger', 'Ошибка создания статуса', err);
      }
    }).fail(function(xhr, textStatus, errorThrown) {
      $btn.prop('disabled', false).html(origHtml);
      showToast('danger', 'Ошибка создания статуса', describeAjaxFailure(xhr, textStatus, errorThrown));
    });
  });
