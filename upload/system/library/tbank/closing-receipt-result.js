// The order card and transaction list use the same receipt result dialog.
function showClosingReceiptResult($modal, response) {
  var outcome = response && response.receipt_outcome;
  if (outcome === 'mark_denied') return null;
  if (!outcome && response && response.Success !== true && (response.error || (response.Success === false && response.Message))) {
    // Field validation happens before delivery. Keep the form and the manager's input.
    return null;
  }

  var title = 'Результат отправки требует сверки';
  var detail = 'Проверьте чек и очередь документов в кассе. Данные платежа обновляются.';
  var tone = 'warning';
  if (outcome === 'accepted' && response.Success === true) {
    title = 'Т-Банк принял запрос на закрывающий чек';
    detail = 'Фискальный документ можно проверить в кассе. Повторная отправка заблокирована.';
    tone = 'success';
  } else if (outcome === 'cashbox_missing') {
    title = 'Закрывающий чек не принят';
    detail = response.Message;
  } else if (outcome === 'review' || outcome === 'stale') {
    detail = response.Message || detail;
    if (outcome === 'stale') title = 'Состояние чека изменилось';
  }

  var code = response && String(response.ErrorCode || '');
  if (response && response.Success === false && /^[1-9][0-9]{0,9}$/.test(code)) {
    detail += ' Код Т-Банка: ' + code + '.';
  }
  $modal.find('.tbank-txm-title').text(title);
  $modal.find('.modal-body').children().hide();
  var $result = $modal.find('.tbank-txm-receipt-result')
    .toggleClass('is-ok', tone === 'success').toggleClass('is-warn', tone === 'warning').text(detail).show();
  $modal.find('.tbank-txm-footer-note').empty();
  $modal.find('.tbank-txm-submit').hide().prop('disabled', true);
  $modal.find('.tbank-txm-dismiss').text('Закрыть');
  if ($modal.is(':visible')) $result.focus();
  return {title: title, detail: detail, tone: tone};
}

function preserveDeniedMarks($modal, state) {
  state.deniedMarkSubmission = closingMarkSubmission(state);
  var $input = $modal.find('.tbank-txm-mark-input:visible').first();
  if ($input.length) $input.trigger('focus');
}

function closingMarkSubmission(state) {
  var lines = state.marking || {};
  return JSON.stringify(Object.keys(lines).sort().map(function(line) {
    var entry = lines[line];
    return [line, String(entry.raw || '').split(/\r?\n/).map(function(code) {
      return code.replace(/^[ \t]+|[ \t]+$/g, '');
    }).filter(Boolean).sort()];
  }).filter(function(entry) { return entry[1].length; }));
}
