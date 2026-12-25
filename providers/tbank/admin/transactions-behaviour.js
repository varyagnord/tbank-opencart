  // Tab 5 Transactions: Server-side filter, debounced live search & pagination
  var activeTxFilter = 'all';
  var activeTxPage = {{ tx_page|default(1) }};
  var activeTxTotalPages = {{ tx_total_pages|default(1) }};
  var txSearchTimer = null;
  var txReqSeq = 0;
  var txListReady = true;
  var txActionBusy = false;

  function formatRubKop(kop) {
    var val = ((parseInt(kop, 10) || 0) / 100).toFixed(2);
    var parts = val.split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return parts[0] + '.' + parts[1];
  }

  function renderTransactionsRows(list, canSendClosing) {
    var $tbody = $('#tbank-tx-tbody').empty();
    if (!list || !list.length) {
      $tbody.append($('<tr/>').append(
        $('<td/>', { colspan: 8, 'class': 'text-center text-muted', style: 'padding:22px;' })
          .text('По выбранному фильтру или поиску транзакции не найдены.')
      ));
      return;
    }
    for (var i = 0; i < list.length; i++) {
      var tx = list[i];
      var st = String(tx.status || '');
      var $tr = $('<tr/>', { 'class': 'js-tbank-tx-row tbank-payment-row--' + tx.payment_tone });

      var $tdOrder = $('<td/>');
      if (tx.order_url) {
        $tdOrder.append($('<a/>', { href: decodeOcUrl(tx.order_url), target: '_blank', rel: 'noopener noreferrer', title: 'Открыть заказ #' + tx.order_id }).append($('<strong/>').text('#' + tx.order_id)));
      } else {
        $tdOrder.append($('<strong/>').text('#' + tx.order_id));
      }

      var $tdPid = $('<td/>').append($('<span/>', { 'class': 'tbank-payment-id' }).text(String(tx.payment_id || '')));
      var $tdScheme = $('<td/>').text((tx.pay_type === 'T' ? 'Hold (T)' : '1-stage (O)') + ' · ' + String(tx.payment_channel || 'card'));
      var $tdAmt = $('<td/>', { 'class': 'text-right tbank-mono' }).text(formatRubKop(tx.amount));
      var $tdConfRef = $('<td/>', { 'class': 'text-right tbank-mono' }).text(formatRubKop(tx.confirmed_amount) + ' / ' + formatRubKop(tx.refunded_amount));
      if (Number(tx.released_amount) > 0) {
        $tdConfRef.append($('<div/>', { 'class': 'text-muted' }).text('Снято с холда ' + formatRubKop(tx.released_amount)));
      }

      var $tdStatus = $('<td/>').append($('<strong/>', { title: 'Статус Т-Банка: ' + st }).text(tx.payment_label));
      if (tx.hold_info && tx.hold_info.is_hold_active && tx.hold_info.label) {
        var hCls = (tx.hold_info.is_expired || tx.hold_info.is_expiring_soon) ? 'text-danger' : 'text-warning';
        $tdStatus.append($('<div/>', { 'class': 'tbank-tx-sub ' + hCls, style: 'font-weight:600;' }).html('<i class="fa fa-clock-o"></i> ').append(document.createTextNode(String(tx.hold_info.label))));
      }
      if (tx.fiscal_summary) {
        $tdStatus.append($('<div/>', { 'class': 'tbank-tx-sub text-muted' }).text(String(tx.fiscal_summary)));
      }
      if (tx.fiscal_evidence_label) {
        $tdStatus.append($('<div/>', {'class':'tbank-tx-sub text-muted'}).text(tx.fiscal_evidence_label));
      }

      if (tx.closing_help) {
        $tdStatus.append($('<details/>', { 'class': 'tbank-closing-help' })
          .append($('<summary/>').text('Как оформить зачёт предоплаты'))
          .append($('<div/>').text(tx.closing_help))
          .append($('<a/>', { href: 'https://developer.tbank.ru/eacq/scenarios/fiscalization/', target: '_blank', rel: 'noopener noreferrer' }).text('Условия Т-Банка')));
      }
      var $tdDate = $('<td/>', { 'class': 'tbank-mono', style: 'white-space:nowrap;' }).text(String(tx.date_modified || ''));

      var $tdAct = $('<td/>', { style: 'white-space:nowrap;' });
      var pid = String(tx.payment_id || '');
      $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-default js-tbank-action', 'data-action': 'sync', 'data-payment-id': pid }).text('Сверить'), ' ');
      if (tx.can_reconcile_order) {
        $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-warning js-tbank-action', 'data-action': 'reconcile_order', 'data-payment-id': pid, title: 'Подтвердить фактические остатки и завершить синхронизацию заказа' }).html('<i class="fa fa-wrench"></i> Завершить сверку'), ' ');
      }
      if (tx.can_capture) {
        $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-success js-tbank-action', 'data-action': 'confirm', 'data-payment-id': pid }).text('Списать'), ' ');
      }
      if (tx.can_release) {
        $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-danger js-tbank-action', 'data-action': 'cancel', 'data-payment-id': pid, title: 'Снять резерв с карты покупателя' }).text('Отменить холд'), ' ');
      } else if (tx.can_refund) {
        $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-danger js-tbank-action', 'data-action': 'cancel', 'data-payment-id': pid }).text('Возврат'), ' ');
      }
      if (tx.closing_review) {
        var $review = $('<details class="tbank-fiscal-actions">').append($('<summary>').text('Сверить чек в кассе'));
        $.each({found: 'Чек найден в кассе', absent: 'Касса подтвердила отсутствие'}, function(outcome, label) {
          $review.append($('<button/>', {type: 'button', 'class': 'btn btn-xs btn-default js-tbank-action', 'data-action': 'resolve_closing_receipt', 'data-payment-id': pid, 'data-attempt': tx.closing_review_key, 'data-outcome': outcome}).text(label), ' ');
        });
        $review.append(window.TbankHelp.button('mark_fiscal_review'));
        $tdStatus.append($review);
      } else if (tx.closing_receipt_sent && String(tx.closing_receipt_sent) !== '0') {
        $tdAct.append($('<span/>', { 'class': 'label label-success', title: 'Закрывающий чек (полный расчёт) уже отправлен' }).text(tx.closing_receipt_state === 'verified' ? 'Подтверждён в кассе' : 'Чек закрытия отправлен'), ' ');
        if (Number(tx.marking_codes_count || 0) > 0) {
          $tdAct.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-default js-tbank-action', 'data-action': 'view_marking', 'data-payment-id': pid }).html('<i class="fa fa-qrcode"></i> ЧЗ: ' + Number(tx.marking_codes_count)));
        }
      } else if (tx.needs_closing) {
        $tdStatus.append($('<button/>', { type: 'button', 'class': 'btn btn-xs btn-info js-tbank-action', 'data-action': 'closing_receipt', 'data-payment-id': pid }).text('Отправить закрывающий чек'), window.TbankHelp.button('mark_fiscal_send'));
      }

      $tdOrder.attr('data-label', 'Заказ');
      $tdPid.attr('data-label', 'Платёж');
      $tdScheme.attr('data-label', 'Способ');
      $tdAmt.attr('data-label', 'Сумма');
      $tdConfRef.attr('data-label', 'Списано / возвращено');
      $tdDate.attr('data-label', 'Обновлён');
      $tdStatus.addClass('tbank-transaction-status');
      $tdAct.addClass('tbank-transaction-actions');
      $tr.append($tdOrder, $tdPid, $tdScheme, $tdAmt, $tdConfRef, $tdStatus, $tdDate, $tdAct);
      $tbody.append($tr);
    }
  }

  function loadTransactionsServer(pageNum) {
    var seq = ++txReqSeq;
    var targetPage = Math.max(1, parseInt(pageNum, 10) || 1);
    var query = String($('#input-tbank-tx-search').val() || '').trim();
    txListReady = false;
    $('#tbank-tx-tbody').attr('aria-busy', 'true').find('.js-tbank-action').prop('disabled', true);
    $('#tbank-tx-visible-count').text('Загрузка...');
    function showTxListError(message) {
      $('#tbank-tx-tbody').removeAttr('aria-busy');
      $('#tbank-tx-visible-count').empty().append($('<button/>', {
        type: 'button', 'class': 'btn btn-default btn-xs'
      }).text('Обновить транзакции').on('click', function() { loadTransactionsServer(targetPage); }));
      showToast('danger', 'Ошибка загрузки транзакций', message);
    }
    $.ajax({
      url: URL_TX_LIST,
      type: 'POST',
      dataType: 'json',
      timeout: 15000,
      data: {
        filter_bucket: activeTxFilter,
        filter_q: query,
        tx_store_scope: $('#input-tbank-tx-store-scope').length ? String($('#input-tbank-tx-store-scope').val() || 'current') : 'current',
        page: targetPage,
        limit: 25
      }
    }).done(function(res) {
      if (seq !== txReqSeq) return;
      if (!res || !res.success || !Array.isArray(res.transactions)) {
        showTxListError((res && res.error) || 'Не удалось получить список.');
        return;
      }
      activeTxPage = Number(res.page || 1);
      activeTxTotalPages = Number(res.total_pages || 1);
      var rows = res.transactions || [];
      renderTransactionsRows(rows, !!res.can_send_closing_receipt);
      $('#tbank-tx-tbody').removeAttr('aria-busy');
      txListReady = true;
      $('#tbank-tx-visible-count').text('Показано: ' + rows.length + ' из ' + Number(res.total || 0));
      $('#tbank-tx-page-info').text('Страница ' + activeTxPage + ' из ' + activeTxTotalPages);
      var $prev = $('#tbank-tx-pager-btns .js-tbank-tx-page').eq(0);
      var $next = $('#tbank-tx-pager-btns .js-tbank-tx-page').eq(1);
      $prev.attr('data-page', Math.max(1, activeTxPage - 1)).prop('disabled', activeTxPage <= 1);
      $next.attr('data-page', Math.min(activeTxTotalPages, activeTxPage + 1)).prop('disabled', activeTxPage >= activeTxTotalPages);
    }).fail(function(xhr, textStatus, errorThrown) {
      if (seq !== txReqSeq) return;
      showTxListError(describeAjaxFailure(xhr, textStatus, errorThrown));
    });
  }

  $(document).on('click', '.js-tbank-tx-filter', function() {
    $('.js-tbank-tx-filter').removeClass('active');
    $(this).addClass('active');
    activeTxFilter = String($(this).attr('data-filter') || 'all');
    loadTransactionsServer(1);
  });
  $('#input-tbank-tx-store-scope').on('change', function() {
    loadTransactionsServer(1);
  });
  $('#input-tbank-tx-search').on('input', function() {
    clearTimeout(txSearchTimer);
    txSearchTimer = setTimeout(function() { loadTransactionsServer(1); }, 280);
  });
  $(document).on('click', '.js-tbank-tx-page', function() {
    if ($(this).prop('disabled')) return;
    loadTransactionsServer($(this).attr('data-page'));
  });
