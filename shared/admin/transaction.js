  (function initPaymentDialog(dialog) {
    var MID = dialog.id;
    var $modals = $('#' + MID);
    if (!$modals.length) return;
    if ($modals.length > 1) {
      $modals.slice(0, -1).remove();
    }
    var $modal = $modals.last();
    // Move modal directly under <body> so OpenCart tab containers never clip z-index/backdrop
    $modal.appendTo('body');

    var VAT_NAMES = {
      none: 'Без НДС',
      vat0: 'НДС 0%',
      vat5: 'НДС 5%',
      vat7: 'НДС 7%',
      vat10: 'НДС 10%',
      vat20: 'НДС 20%',
      vat22: 'НДС 22%',
      vat105: 'НДС 5/105',
      vat107: 'НДС 7/107',
      vat110: 'НДС 10/110',
      vat120: 'НДС 20/120',
      vat122: 'НДС 22/122'
    };

    var state = {
      action: '',
      paymentId: '',
      mode: 'full',
      data: null,
      selectedQty: {},
      includeShipping: false,
      includeFee: false,
      marking: {},
      returnMarking: {},
      markPartialConfirmed: false,
      basketVerified: false,
      reconcileDecisions: {},
      submitting: false
    };

    function isMarkingActive() {
      return state.action === 'closing_receipt' && !!(state.data && state.data.fiscal && state.data.fiscal.marking_enabled);
    }

    function getSavedMarkingMap() {
      if (!state.data || !state.data.transaction || !state.data.transaction.saved_marking) return {};
      return state.data.transaction.saved_marking || {};
    }

    function getRefundedMarkingMap() {
      if (!state.data || !state.data.transaction || !state.data.transaction.refunded_marking) return {};
      return state.data.transaction.refunded_marking || {};
    }

    function isCodeAlreadyReturned(opKey, codeVal) {
      var refEntry = getRefundedMarkingMap()[String(opKey)];
      if (!refEntry || !refEntry.codes || !refEntry.codes.length) return false;
      return refEntry.codes.indexOf(codeVal) !== -1;
    }

    function getAvailableReturnCodes(opKey) {
      var savedEntry = getSavedMarkingMap()[String(opKey)];
      var soldCodes = (savedEntry && savedEntry.codes) ? savedEntry.codes : [];
      var out = [];
      for (var i = 0; i < soldCodes.length; i++) {
        if (!isCodeAlreadyReturned(opKey, soldCodes[i])) {
          out.push(soldCodes[i]);
        }
      }
      return out;
    }

    function isReturnMarkingActive() {
      if (state.action !== 'cancel' || !state.data || !state.data.transaction) return false;
      if (state.data.transaction.refund_source || !state.data.transaction.closing_receipt_sent) return false;
      var saved = getSavedMarkingMap();
      for (var k in saved) {
        if (Object.prototype.hasOwnProperty.call(saved, k) && getAvailableReturnCodes(k).length > 0) {
          return true;
        }
      }
      return false;
    }

    function parseMarkCodes(rawText) {
      var lines = String(rawText || '').split(/\r?\n/);
      var out = [];
      for (var i = 0; i < lines.length; i++) {
        // One DataMatrix code per line: preserve internal GS (\x1d) and valid ASCII spaces inside GS1 codes
        var cleaned = lines[i].replace(/^[ \t]+|[ \t]+$/g, '');
        if (cleaned.length >= 6) out.push(cleaned);
      }
      return out;
    }

    function countSavedMarkingCodes() {
      var saved = getSavedMarkingMap();
      var total = 0;
      for (var k in saved) {
        if (Object.prototype.hasOwnProperty.call(saved, k) && saved[k] && saved[k].codes && saved[k].codes.length > 0) {
          total += saved[k].codes.length;
        }
      }
      return total;
    }

    function hasCyrillic(str) {
      return /[\u0400-\u04FF]/.test(String(str || ''));
    }

    function analyzeMarkingDuplicates() {
      var internalByOp = {};
      var cyrillicByOp = {};
      var excessByOp = {};
      var crossSet = {};
      var globalOwner = {};
      var hasDuplicates = false;
      var hasCyrillicCodes = false;
      var hasExcessCodes = false;
      var items = (state.data && state.data.items) ? state.data.items : [];
      for (var i = 0; i < items.length; i++) {
        var opKey = String(items[i].order_product_id);
        var curQ = Number(state.selectedQty[opKey] || 0);
        if (curQ <= 0.0001) continue;
        var mObj = state.marking[opKey];
        if (!mObj) continue;
        var codes = parseMarkCodes(mObj.raw);
        var expectedUnits = Math.max(1, Math.round(curQ));
        if (codes.length > expectedUnits) {
          excessByOp[opKey] = true;
          hasExcessCodes = true;
        }
        var seenLocal = {};
        var dupLocal = false;
        var cyrLocal = false;
        for (var j = 0; j < codes.length; j++) {
          var c = codes[j], identity = markIdentity(c);
          if (hasCyrillic(c)) {
            cyrLocal = true;
            hasCyrillicCodes = true;
          }
          if (seenLocal[identity]) {
            dupLocal = true;
            hasDuplicates = true;
          } else {
            seenLocal[identity] = true;
          }
          if (globalOwner[identity] && globalOwner[identity] !== opKey) {
            crossSet[c] = true;
            hasDuplicates = true;
          } else {
            globalOwner[identity] = opKey;
          }
        }
        if (dupLocal) internalByOp[opKey] = true;
        if (cyrLocal) cyrillicByOp[opKey] = true;
      }
      return {
        internalByOp: internalByOp,
        cyrillicByOp: cyrillicByOp,
        excessByOp: excessByOp,
        crossSet: crossSet,
        hasDuplicates: hasDuplicates,
        hasCyrillicCodes: hasCyrillicCodes,
        hasExcessCodes: hasExcessCodes
      };
    }

    function analyzeReturnMarkingIssues() {
      var hasExcess = false;
      var excessItemName = '';
      var hasDeficit = false;
      var deficitItems = [];
      if (!isReturnMarkingActive() || state.mode !== 'items' || !state.data) {
        return { hasExcess: false, excessItemName: '', hasDeficit: false, deficitSummary: '' };
      }
      var items = state.data.items || [];
      for (var i = 0; i < items.length; i++) {
        var opKey = String(items[i].order_product_id);
        var curQ = Number(state.selectedQty[opKey] || 0);
        if (curQ <= 0.0001) continue;
        var availCodes = getAvailableReturnCodes(opKey);
        if (!availCodes.length) continue;
        var expectedUnits = Math.max(1, Math.round(curQ));
        var picked = state.returnMarking[opKey] || [];
        if (picked.length > expectedUnits) {
          hasExcess = true;
          excessItemName = items[i].name + ' (' + picked.length + ' из ' + expectedUnits + ')';
          break;
        }
        var requiredUnits = Math.min(availCodes.length, expectedUnits);
        if (picked.length < requiredUnits) {
          hasDeficit = true;
          deficitItems.push(items[i].name + ' (' + picked.length + ' из ' + requiredUnits + ')');
        }
      }
      return {
        hasExcess: hasExcess,
        excessItemName: excessItemName,
        hasDeficit: hasDeficit,
        deficitSummary: deficitItems.join(', ')
      };
    }

    var MARK_ITEMS_URL = dialog.items;
    {{ mark_check_js|raw }}

    function getPartialMarkingMessage() {
      if (state.mode !== 'items' || !state.data) return '';
      if (isMarkingActive()) {
        var items = state.data.items || [];
        if ((state.data.fiscal && state.data.fiscal.strict_marking)) return '';
        var partialNames = [];
        for (var i = 0; i < items.length; i++) {
          var opKey = String(items[i].order_product_id);
          var curQ = Number(state.selectedQty[opKey] || 0);
          if (curQ <= 0.0001) continue;
          var expectedUnits = Math.max(1, Math.round(curQ));
          var mObj = state.marking[opKey];
          var cnt = mObj ? parseMarkCodes(mObj.raw).length : 0;
          if (cnt > 0 && cnt < expectedUnits) {
            partialNames.push(items[i].name + ' (' + cnt + ' из ' + expectedUnits + ')');
          }
        }
        if (!partialNames.length) return '';
        return 'Отсканировано меньше кодов DataMatrix, чем количество штук: ' + partialNames.join(', ') + '. Подтвердите отправку неполного комплекта кодов (или досканируйте недостающие).';
      }
      if (isReturnMarkingActive()) {
        var retIssues = analyzeReturnMarkingIssues();
        if (!retIssues.hasDeficit) return '';
        return 'Для возвращаемых маркированных позиций выбрано меньше кодов DataMatrix, чем количество штук: ' + retIssues.deficitSummary + '. Подтвердите возврат без части кодов (или отметьте недостающие коды выше).';
      }
      return '';
    }

    function getCurrSymbol() {
      return (state.data && state.data.currency_symbol) ? String(state.data.currency_symbol) : '₽';
    }

    function fmtRub(kop) {
      var val = (Math.round(Number(kop) || 0) / 100).toFixed(2);
      var parts = val.split('.');
      parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
      return parts[0] + ',' + parts[1] + ' ' + getCurrSymbol();
    }

    function parseRubToKop(raw) {
      var match = /^([0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,]([0-9]{1,2}))?$/.exec(String(raw || '').trim());
      if (!match) return 0;
      var amount = Number(match[1].replace(/\D/g, '') + ((match[2] || '') + '00').slice(0, 2));
      return amount <= 9007199254740991 ? amount : 0;
    }

    function getMaxAllowedKop() {
      if (!state.data || !state.data.transaction) return 0;
      var tx = state.data.transaction;
      return Number(tx.remaining_kop) || 0;
    }

    function isDirectVatMode() {
      if (!state.data) return false;
      var tx = state.data.transaction;
      var fiscal = state.data.fiscal || {};
      if (state.action === 'closing_receipt') return true;
      if (state.action === 'cancel' && tx.closing_receipt_sent) return true;
      return !fiscal.is_prepayment;
    }

    function computeItemsSelectionKop() {
      if (!state.data) return 0;
      var total = 0;
      var items = state.data.items || [];
      for (var i = 0; i < items.length; i++) {
        var it = items[i];
        var q = Number(state.selectedQty[it.order_product_id] || 0);
        if (q <= 0.0001) continue;
        var maxQ = Number(it.quantity) || 1;
        q = Math.min(maxQ, q);
        if (q >= maxQ - 0.0001) {
          total += Number(it.line_total_kop) || 0;
        } else {
          total += Math.max(1, Math.round((Number(it.line_total_kop) || 0) * (q / maxQ)));
        }
      }
      if (state.includeShipping && state.data.shipping && state.data.shipping.available) {
        total += Number(state.data.shipping.amount_kop) || 0;
      }
      if (state.includeFee && state.data.fee && state.data.fee.available) {
        total += Number(state.data.fee.amount_kop) || 0;
      }
      return total;
    }

    function getActiveTotalKop() {
      if (state.mode === 'full') return getMaxAllowedKop();
      if (state.mode === 'items') return computeItemsSelectionKop();
      return parseRubToKop($('#' + MID + '-custom-rub').val());
    }

    {{ closing_receipt_result_js|raw }}

    function showModalError(msg) {
      var $err = $('#' + MID + '-error');
      if (msg) {
        $err.text(String(msg)).show().focus();
      } else {
        $err.hide().text('');
      }
    }

    function updateCallout() {
      var $c = $('#' + MID + '-callout').removeClass('is-warn is-ok');
      var tx = state.data.transaction;
      var fiscal = state.data.fiscal || {};

      if (state.action === 'closing_receipt') {
        var vatLabel = VAT_NAMES[fiscal.default_vat_direct] || fiscal.default_vat_direct || 'прямая';
        if (tx.is_partial_prepayment) {
          $c.addClass('is-warn').text(
            'Внимание (54-ФЗ): по этому заказу онлайн внесена частичная предоплата (' + fmtRub(tx.remaining_kop) +
            ', режим «' + (tx.amount_mode === 'percent' ? '% предоплаты' : 'Фиксированный аванс') +
            '»). SendClosingReceipt закрывает только зачёт внесённого аванса (AdvancePayment) — если клиент доплачивал остаток при получении, полный закрывающий чек на всю стоимость заказа должен пробиваться на кассе при вручении.'
          );
        } else if (tx.refunded_kop > 0) {
          $c.addClass('is-warn').text('По этому платежу оформлен возврат. Проверьте документы и оформите необходимый чек в кассе.');
        } else if (tx.is_partial_confirmed && tx.confirmed_items && tx.confirmed_items.mode === 'items') {
          $c.addClass('is-ok').text(
            'Состав позиций автоматически подставлен из частичного списания холда (' + fmtRub(tx.remaining_kop) +
            '). Проверьте отгруженные позиции — в закрывающий чек уйдёт «Полный расчёт», прямая ставка НДС (' + vatLabel + ') и зачёт предоплаты (AdvancePayment).'
          );
        } else if (tx.is_partial_confirmed) {
          $c.addClass('is-warn').text(
            'Холд был списан частично (' + fmtRub(tx.confirmed_kop) + ' из ' + fmtRub(tx.amount_kop) +
            '). Отметьте фактически отгруженные позиции, чтобы в закрывающий чек попали точные товары без искажения цен (прямая ставка: ' + vatLabel + ').'
          );
        } else if (fiscal.marking_enabled) {
          $c.addClass('is-ok').text(
            'Закрывающий чек ФФД 1.2 с поддержкой «Честного Знака» (прямая ставка: ' + vatLabel +
            ', зачёт предоплаты 100%). Отсканируйте коды DataMatrix для маркированных позиций (по одному коду на строку); немаркированные товары оставьте пустыми.'
          );
        } else {
          $c.addClass('is-ok').text(
            'Закрывающий чек (SendClosingReceipt): способ расчёта «Полный расчёт», прямая ставка НДС (' +
            vatLabel +
            ') и зачёт ранее внесённой предоплаты (AdvancePayment). После успешной отправки повторная отправка будет заблокирована.'
          );
        }
        if (tx.closing_cashbox_message) {
          $c.removeClass('is-ok').addClass('is-warn').prepend($('<p/>').text(tx.closing_cashbox_message));
        }
        return;
      }

      if (state.action === 'confirm') {
        if (tx.confirm_order_changed) {
          $c.addClass('is-warn').text('Заказ изменился после холдирования. Сверьте актуальный состав и отметьте позиции для списания.');
        } else if (tx.confirm_requires_items) {
          $c.addClass('is-warn').text('Состав остатка холда требует сверки. Отметьте позиции, за которые покупатель платит.');
        } else if (Number(tx.released_kop) > 0) {
          $c.addClass('is-ok').text('Ранее отменённые позиции исключены. Подтвердите оставшиеся позиции или выберите часть из них.');
        } else {
          $c.addClass('is-ok').text('Подтвердите всю сумму холда или выберите позиции для списания. При частичном подтверждении остаток высвобождается.');
        }
        return;
      }

      // action === 'cancel'
      if (tx.is_hold) {
        $c.addClass('is-warn').text(
          (state.mode === 'items' && fiscal.enabled ? dialog.text.release : 'Банк освободит выбранную сумму на карте. ') +
          'Если касса уже выдала чек предоплаты, сверьте оформление возврата этой предоплаты в кассе.'
        );
        return;
      }

      if (!fiscal.enabled) {
        $c.text('Средства вернутся на карту покупателя (обычно 1–3 рабочих дня). Для этого платежа модуль оформляет возврат без передачи чека.');
        return;
      }

      if (tx.refund_source) {
        if (state.mode === 'full' && !tx.closing_receipt_sent && !Number(tx.refunded_kop)) {
          $c.text(dialog.text.fullRefund);
        } else if (state.mode === 'custom') {
          $c.text('Сумма компенсации распределится между оставшимися строками исходного чека.');
        } else {
          $c.text(state.mode === 'full' ? 'В чек возврата войдут все оставшиеся строки с исходными ценами, ставками НДС и кодами маркировки.' : tx.refund_marked
            ? 'Отметьте строки возвращаемых товаров по их кодам DataMatrix. В чек войдут коды и цены выбранных экземпляров.'
            : 'В чек возврата войдут выбранные строки с наименованиями и ставками НДС из исходного чека.');
        }
        return;
      }

      if (tx.closing_receipt_sent) {
        var savedCodesTotal = countSavedMarkingCodes();
        if (savedCodesTotal > 0) {
          $c.addClass('is-warn').text(
            state.mode === 'full'
              ? ('Заказ закрыт чеком с маркировкой «Честный Знак» (' + savedCodesTotal + ' код.). При полном возврате все сохранённые коды DataMatrix автоматически попадут в чек «Возврат прихода» для возврата товара в оборот. Для частичного возврата переключитесь на вкладку «Частичный возврат по позициям».')
              : ('Заказ закрыт чеком с маркировкой «Честный Знак» (' + savedCodesTotal + ' код.). Выберите возвращаемые позиции и отметьте конкретные коды DataMatrix, которые покупатель вернул — они автоматически вернутся в оборот в ГИС МТ.')
          );
        } else {
          $c.addClass('is-warn').text(
            dialog.text.afterClosing +
            'а касса пробьёт чек «Возврат прихода» со способом «Полный расчёт» и прямой ставкой НДС.'
          );
        }
        return;
      }

      var isFullUnrefunded = (state.mode === 'full' && Number(tx.refunded_kop || 0) === 0);
      if (isFullUnrefunded) {
        $c.text(
          dialog.text.mirror
        );
      } else {
        $c.text(
          'Частичный возврат на карту покупателя (1–3 рабочих дня). В чек «Возврат прихода» попадут выбранные позиции с ' +
          (fiscal.is_prepayment ? 'признаком предоплаты и расчётной ставкой НДС.' : 'прямой ставкой НДС.')
        );
      }
    }

    function renderItemsTable() {
      var $tbody = $('#' + MID + '-items-body').empty();
      var items = (state.data && state.data.items) ? state.data.items : [];
      var useDirect = isDirectVatMode();

      for (var i = 0; i < items.length; i++) {
        (function(it) {
          var maxQ = Number(it.quantity) || 1;
          var curQ = Number(state.selectedQty[it.order_product_id] || 0);
          var isChecked = curQ > 0.0001;
          var vatCode = useDirect ? it.vat_direct : it.vat_prepay;
          var vatText = VAT_NAMES[vatCode] || vatCode || '';
          var rowKop = 0;
          if (isChecked) {
            rowKop = (curQ >= maxQ - 0.0001) ? Number(it.line_total_kop) : Math.max(1, Math.round(Number(it.line_total_kop) * (curQ / maxQ)));
          }

          var $tr = $('<tr/>').toggleClass('is-selected', isChecked);

          var $cbTd = $('<td/>', { 'style': 'text-align:center;' });
          var $cb = $('<input/>', { 'type': 'checkbox', 'checked': isChecked });
          $cb.on('change', function() {
            var checkedNow = $(this).is(':checked');
            var opKeyStr = String(it.order_product_id);
            var availList = isReturnMarkingActive() ? getAvailableReturnCodes(opKeyStr) : [];
            var nextQ = checkedNow
              ? (availList.length > 0 ? Math.min(maxQ, availList.length) : maxQ)
              : 0;
            state.selectedQty[it.order_product_id] = nextQ;
            state.markPartialConfirmed = false;
            state.basketVerified = false;
            if (isReturnMarkingActive()) {
              state.returnMarking[opKeyStr] = nextQ > 0 ? availList.slice(0, Math.max(1, Math.round(nextQ))) : [];
            }
            renderItemsTable();
            updateSummary();
          });
          $cbTd.append($cb);

          var $nameTd = $('<td/>');
          $nameTd.append($('<div/>', { 'class': '@code@-txm-prod-name' }).text(it.name));
          var metaParts = [];
          if (it.is_voucher) metaParts.push('Подарочный сертификат');
          if (it.mark_code) metaParts.push('DataMatrix ' + it.mark_code);
          if (it.measurement_unit) metaParts.push(it.measurement_unit);
          if (it.model) metaParts.push('Арт: ' + it.model);
          metaParts.push(fmtRub(it.unit_price_kop) + ' × ' + maxQ);
          if (state.data.fiscal && state.data.fiscal.enabled && vatText) metaParts.push(vatText);
          $nameTd.append($('<div/>', { 'class': '@code@-txm-prod-meta' }).text(metaParts.join(' · ')));

          var $qtyTd = $('<td/>', { 'style': 'text-align:center;' });
          var weighted = it.measurement_unit && ['шт', '0'].indexOf(it.measurement_unit) < 0;
          var isIntQty = !weighted && Math.abs(maxQ - Math.round(maxQ)) < 0.0001;
          var stepVal = isIntQty ? 1 : 0.1;
          var $stepper = $('<div/>', { 'class': '@code@-txm-stepper' });
          var $minus = $('<button/>', { 'type': 'button', 'class': '@code@-txm-step-btn', 'disabled': curQ <= 0 }).text('−');
          var $input = $('<input/>', {
            'type': 'number',
            'class': '@code@-txm-qty-input',
            'min': 0,
            'max': maxQ,
            'step': isIntQty ? stepVal : 'any',
            'value': isIntQty ? Math.round(curQ) : Number(curQ.toFixed(6))
          });
          var $plus = $('<button/>', { 'type': 'button', 'class': '@code@-txm-step-btn', 'disabled': curQ >= maxQ - 0.0001 }).text('+');

          function setQty(next) {
            var clamped = Math.max(0, Math.min(maxQ, Number(next) || 0));
            if (isIntQty) clamped = Math.round(clamped);
            state.selectedQty[it.order_product_id] = clamped;
            state.markPartialConfirmed = false;
            state.basketVerified = false;
            if (isReturnMarkingActive()) {
              var opKeyStr = String(it.order_product_id);
              var availList = getAvailableReturnCodes(opKeyStr);
              state.returnMarking[opKeyStr] = clamped > 0 ? availList.slice(0, Math.max(1, Math.round(clamped))) : [];
            }
            renderItemsTable();
            updateSummary();
          }

          $minus.on('click', function() { setQty(curQ - stepVal); });
          $plus.on('click', function() { setQty(curQ + stepVal); });
          $input.on('change', function() { setQty($(this).val()); });
          $stepper.append($minus, $input, $plus);
          if (it.mark_code) {
            $qtyTd.text(String(maxQ));
          } else {
            $qtyTd.append($stepper);
          }

          var $sumTd = $('<td/>', { 'class': '@code@-txm-num' }).text(fmtRub(rowKop));
          $tr.append($cbTd, $nameTd, $qtyTd, $sumTd);
          $tbody.append($tr);

          if (isMarkingActive() && isChecked && !it.is_voucher) {
            var opKey = String(it.order_product_id);
            if (!state.marking[opKey]) {
              state.marking[opKey] = { raw: '', numerator: '', denominator: '' };
            }
            var mObj = state.marking[opKey];
            var expectedUnits = Math.max(1, Math.round(curQ));

            var $mTr = $('<tr/>', { 'class': '@code@-txm-mark-row' });
            var $mTd = $('<td/>', { 'colspan': 4 });
            var $mBox = $('<div/>', { 'class': '@code@-txm-mark-box' });
            var $mHead = $('<div/>', { 'class': '@code@-txm-mark-head' });
            $mHead.append($('<span/>', { 'class': '@code@-txm-mark-label' }).text('Коды DataMatrix («Честный Знак»)'));

            var $mStatus = $('<span/>', {
              'class': '@code@-txm-mark-status js-@code@-mark-badge',
              'data-op-id': opKey,
              'aria-live': 'polite',
              'data-expected': expectedUnits
            });
            $mHead.append(dialog.help().button('mark_scan_field'), $mStatus);
            if (it.mark_gtin || it.mark_gtin_issue || it.mark_requirement === 'required') {
              var gtinText = it.mark_gtin ? 'GTIN ' + it.mark_gtin : (it.mark_gtin_issue || 'GTIN товара не задан');
              $mHead.append($('<span class="@code@-txm-prod-meta">').text(gtinText), dialog.help().button('mark_gtin_scan'));
            }

            var $ta = $('<textarea/>', {
              'class': '@code@-txm-mark-input',
              'rows': Math.min(4, Math.max(2, expectedUnits)),
              'aria-label': 'DataMatrix · ' + it.name,
              'placeholder': it.mark_requirement === 'required' ? 'Отсканируйте каждую единицу, один код в строке' : 'Отсканируйте DataMatrix 2D-сканером (1 строка = 1 код) или оставьте пустым для немаркированного товара'
            }).val(mObj.raw);
            $ta.on('input', function() {
              mObj.raw = $(this).val();
              scheduleMarkChecks(600);
              state.markPartialConfirmed = false;
              refreshAllMarkBadges();
              updateSummary();
            });

            $mBox.append($mHead, $ta);
            var $fraction = markFractionFields(mObj, curQ);
            $mBox.append($fraction);
            if ((state.data.fiscal && state.data.fiscal.strict_marking)) {
              var $retryMark = $('<button/>', {type:'button', 'class':'btn btn-default btn-xs js-tb-mark-retry'}).text('Повторить проверку').hide();
              $retryMark.on('click', function() {
                markCodes(opKey).forEach(function(c) { delete markResults[markKey(opKey, c)]; });
                scheduleMarkChecks(0);
              });
              $mBox.append($retryMark, dialog.help().button('mark_retry').addClass('js-tb-mark-retry').hide());
              if (it.mark_requirement === 'unknown') {
                $ta.hide();
                $fraction.hide();
              } else if (it.mark_requirement === 'plain' && !mObj.raw && !mObj.expanded) {
                $ta.hide();
                $fraction.hide();
                var $addMark = $('<button/>', {type:'button', 'class':'btn btn-default btn-xs'}).text('Добавить код с упаковки');
                $addMark.on('click', function() {
                  mObj.expanded = true;
                  $mBox.find('.js-tb-add-help').remove();
                  $addMark.remove();
                  $ta.show().focus();
                  $fraction.show();
                });
                $mBox.append($addMark, dialog.help().button('mark_add').addClass('js-tb-add-help'));
              }
            }
            $mTd.append($mBox);
            $mTr.append($mTd);
            $tbody.append($mTr);
          } else if (isReturnMarkingActive() && isChecked) {
            var rOpKey = String(it.order_product_id);
            var savedEntry = getSavedMarkingMap()[rOpKey];
            var soldCodes = (savedEntry && savedEntry.codes) ? savedEntry.codes : [];
            var availCodes = getAvailableReturnCodes(rOpKey);
            if (soldCodes.length > 0) {
              var expectedReturnUnits = Math.max(1, Math.round(curQ));
              if (!state.returnMarking[rOpKey]) {
                state.returnMarking[rOpKey] = availCodes.slice(0, expectedReturnUnits);
              }
              var pickedCodes = state.returnMarking[rOpKey];
              var $rTr = $('<tr/>', { 'class': '@code@-txm-mark-row' });
              var $rTd = $('<td/>', { 'colspan': 4 });
              var $rBox = $('<div/>', { 'class': '@code@-txm-mark-box' });
              var $rHead = $('<div/>', { 'class': '@code@-txm-mark-head' });
              $rHead.append($('<span/>', { 'class': '@code@-txm-mark-label' }).text('Возвращаемые коды DataMatrix (из закрывающего чека)'));
              var rStatusCls = pickedCodes.length > expectedReturnUnits
                ? 'is-err'
                : (pickedCodes.length === expectedReturnUnits ? 'is-ok' : 'is-warn');
              var rStatusTxt = pickedCodes.length > expectedReturnUnits
                ? ('Лишние коды: ' + pickedCodes.length + ' / ' + expectedReturnUnits)
                : ('Выбрано: ' + pickedCodes.length + ' / ' + expectedReturnUnits);
              $rHead.append($('<span/>', { 'class': '@code@-txm-mark-status ' + rStatusCls }).text(rStatusTxt));

              var $list = $('<div/>', { 'class': '@code@-txm-mark-codes-list' });
              for (var cIdx = 0; cIdx < soldCodes.length; cIdx++) {
                (function(codeVal) {
                  var alreadyRet = isCodeAlreadyReturned(rOpKey, codeVal);
                  var isCodePicked = !alreadyRet && pickedCodes.indexOf(codeVal) !== -1;
                  var $lbl = $('<label/>', {
                    'class': '@code@-txm-mark-code-item',
                    'style': alreadyRet ? 'opacity:0.55;cursor:not-allowed;' : ''
                  });
                  var $cCb = $('<input/>', { 'type': 'checkbox', 'checked': isCodePicked, 'disabled': alreadyRet });
                  if (!alreadyRet) {
                    $cCb.on('change', function() {
                      var arr = state.returnMarking[rOpKey] ? state.returnMarking[rOpKey].slice() : [];
                      var pos = arr.indexOf(codeVal);
                      if ($(this).is(':checked')) {
                        if (pos === -1) arr.push(codeVal);
                      } else if (pos !== -1) {
                        arr.splice(pos, 1);
                      }
                      state.returnMarking[rOpKey] = arr;
                      state.markPartialConfirmed = false;
                      renderItemsTable();
                      updateSummary();
                    });
                  }
                  $lbl.append($cCb, $('<span/>').text(codeVal));
                  if (alreadyRet) {
                    $lbl.append(' ', $('<span/>', { 'class': 'label label-default', 'style': 'font-size:10px;margin-left:6px;' }).text('Уже возвращён'));
                  }
                  $list.append($lbl);
                })(soldCodes[cIdx]);
              }
              $rBox.append($rHead, $list);
              $rTd.append($rBox);
              $rTr.append($rTd);
              $tbody.append($rTr);
            }
          }
        })(items[i]);
      }

      if (isMarkingActive()) {
        refreshAllMarkBadges();
      }

      if (state.data && state.data.shipping && state.data.shipping.available) {
        var ship = state.data.shipping;
        var shipVatCode = useDirect ? ship.vat_direct : ship.vat_prepay;
        var shipVatText = VAT_NAMES[shipVatCode] || shipVatCode || '';
        var $sTr = $('<tr/>', { 'class': '@code@-txm-ship-row' }).toggleClass('is-selected', state.includeShipping);
        var $sCbTd = $('<td/>', { 'style': 'text-align:center;' });
        var $sCb = $('<input/>', { 'type': 'checkbox', 'checked': state.includeShipping });
        $sCb.on('change', function() {
          state.includeShipping = $(this).is(':checked');
          state.basketVerified = false;
          renderItemsTable();
          updateSummary();
        });
        $sCbTd.append($sCb);

        var $sNameTd = $('<td/>');
        $sNameTd.append($('<div/>', { 'class': '@code@-txm-prod-name' }).text(ship.title || 'Доставка'));
        var sMeta = 'Услуга доставки' + (state.data.fiscal && state.data.fiscal.enabled && shipVatText ? (' · ' + shipVatText) : '');
        $sNameTd.append($('<div/>', { 'class': '@code@-txm-prod-meta' }).text(sMeta));

        var $sQtyTd = $('<td/>', { 'style': 'text-align:center; color:#64748b;' }).text(state.includeShipping ? '1' : '0');
        var $sSumTd = $('<td/>', { 'class': '@code@-txm-num' }).text(fmtRub(state.includeShipping ? ship.amount_kop : 0));
        $sTr.append($sCbTd, $sNameTd, $sQtyTd, $sSumTd);
        $tbody.append($sTr);
      }

      if (state.data && state.data.fee && state.data.fee.available) {
        var feeObj = state.data.fee;
        var feeVatCode = useDirect ? feeObj.vat_direct : feeObj.vat_prepay;
        var feeVatText = VAT_NAMES[feeVatCode] || feeVatCode || '';
        var $fTr = $('<tr/>', { 'class': '@code@-txm-ship-row' }).toggleClass('is-selected', state.includeFee);
        var $fCbTd = $('<td/>', { 'style': 'text-align:center;' });
        var $fCb = $('<input/>', { 'type': 'checkbox', 'checked': state.includeFee });
        $fCb.on('change', function() {
          state.includeFee = $(this).is(':checked');
          state.basketVerified = false;
          renderItemsTable();
          updateSummary();
        });
        $fCbTd.append($fCb);

        var $fNameTd = $('<td/>');
        $fNameTd.append($('<div/>', { 'class': '@code@-txm-prod-name' }).text(feeObj.title || 'Комиссия платёжного сервиса'));
        var fMeta = 'Платёжная комиссия' + (state.data.fiscal && state.data.fiscal.enabled && feeVatText ? (' · ' + feeVatText) : '');
        $fNameTd.append($('<div/>', { 'class': '@code@-txm-prod-meta' }).text(fMeta));

        var $fQtyTd = $('<td/>', { 'style': 'text-align:center; color:#64748b;' }).text(state.includeFee ? '1' : '0');
        var $fSumTd = $('<td/>', { 'class': '@code@-txm-num' }).text(fmtRub(state.includeFee ? feeObj.amount_kop : 0));
        $fTr.append($fCbTd, $fNameTd, $fQtyTd, $fSumTd);
        $tbody.append($fTr);
      }

      // Sync check-all checkbox state
      var allSelected = items.length > 0;
      for (var k = 0; k < items.length; k++) {
        if ((Number(state.selectedQty[items[k].order_product_id] || 0)) < (Number(items[k].quantity) || 1) - 0.0001) {
          allSelected = false;
          break;
        }
      }
      if (state.data && state.data.shipping && state.data.shipping.available && !state.includeShipping) {
        allSelected = false;
      }
      if (state.data && state.data.fee && state.data.fee.available && !state.includeFee) {
        allSelected = false;
      }
      $('#' + MID + '-check-all').prop('checked', allSelected);

      var $disc = $('#' + MID + '-discount-note');
      if (state.data && Number(state.data.discount_kop || 0) > 0) {
        $disc.text('Цены позиций уже показаны с учётом скидки/купона по заказу (−' + fmtRub(state.data.discount_kop) + ').').show();
      } else {
        $disc.hide();
      }
    }

    function refreshAllMarkBadges() {
      var dupInfo = analyzeMarkingDuplicates();
      $('#' + MID + '-items-body .js-@code@-mark-badge').each(function() {
        var $badge = $(this);
        var opKey = String($badge.attr('data-op-id') || '');
        var expectedUnits = parseInt($badge.attr('data-expected'), 10) || 1;
        var mObj = state.marking[opKey];
        var codes = mObj ? parseMarkCodes(mObj.raw) : [];
        var cnt = codes.length;
        var hasCrossDup = false;
        for (var i = 0; i < codes.length; i++) {
          if (dupInfo.crossSet[codes[i]]) { hasCrossDup = true; break; }
        }
        $badge.removeClass('is-ok is-warn is-err');
        var item = (state.data.items || []).filter(function(row) { return String(row.order_product_id) === opKey; })[0];
        var strictMessage = item ? markStatus(item, Number(state.selectedQty[opKey] || 0)) : '';
        $badge.closest('.@code@-txm-mark-box').find('.js-tb-mark-retry').toggle(markCodes(opKey).some(function(c) {
          var r = markResults[markKey(opKey, c)]; return r && r.error;
        }));
        if (dupInfo.cyrillicByOp[opKey]) {
          $badge.addClass('is-err').text('Кириллица в коде! Переключите раскладку на EN');
        } else if (dupInfo.internalByOp[opKey] || hasCrossDup) {
          $badge.addClass('is-err').text('Обнаружен дубль DataMatrix (' + cnt + ')');
        } else if (dupInfo.excessByOp[opKey]) {
          $badge.addClass('is-err').text('Лишние коды: ' + cnt + ' / ' + expectedUnits + ' (удалите лишние)');
        } else if (strictMessage) {
          $badge.addClass('is-warn').text(strictMessage);
        } else if (cnt > 0 && atRegistration()) {
          $badge.addClass('is-warn').text('Отсканировано: ' + cnt + ' из ' + expectedUnits + ' · проверит касса при регистрации');
        } else if (cnt > 0 && (state.data.fiscal && state.data.fiscal.strict_marking)) {
          $badge.addClass('is-ok').text('Проверено кассой: ' + cnt + ' из ' + expectedUnits);
        } else if (cnt === 0) {
          $badge.text('Немаркированный товар (пропустить)');
        } else if (cnt === expectedUnits) {
          $badge.addClass('is-ok').text('Отсканировано: ' + cnt + ' / ' + expectedUnits);
        } else {
          $badge.addClass('is-warn').text('Отсканировано: ' + cnt + ' / ' + expectedUnits + ' (нужно ещё ' + (expectedUnits - cnt) + ')');
        }
      });
    }

    function updateSummary() {
      if (!state.data || state.action === 'view_marking') return;
      if (state.action === 'reconcile_order') {
        updateReconcileSummary();
        return;
      }
      var tx = state.data.transaction;
      var maxKop = getMaxAllowedKop();
      var totalKop = getActiveTotalKop();
      var $main = $('#' + MID + '-summary-main');
      var $sub = $('#' + MID + '-summary-sub').removeClass('is-error');
      var $submit = $('#' + MID + '-submit');
      var $note = $('#' + MID + '-footer-note');
      var $partialBox = $('#' + MID + '-mark-partial-box');
      var verifyBasket = state.action === 'confirm' && !!tx.confirm_requires_items;
      $('#' + MID + '-verify-basket-box').toggle(verifyBasket);
      $('#' + MID + '-verify-basket').prop('checked', state.basketVerified);

      var partialMsg = getPartialMarkingMessage();
      if (partialMsg) {
        $('#' + MID + '-mark-partial-text').text(partialMsg);
        $('#' + MID + '-mark-partial-confirm').prop('checked', !!state.markPartialConfirmed);
        $partialBox.show();
      } else {
        state.markPartialConfirmed = false;
        $partialBox.hide();
      }

      var isValid = totalKop > 0 && totalKop <= maxKop;

      if (state.action === 'closing_receipt') {
        var closingKop = (state.mode === 'items') ? totalKop : maxKop;
        var dupCheck = (state.mode === 'items' && isMarkingActive())
          ? analyzeMarkingDuplicates()
          : { hasDuplicates: false, hasCyrillicCodes: false, hasExcessCodes: false };
        $main.text('Сумма закрывающего чека: ' + fmtRub(closingKop));
        var $rows = $modal.find('.js-@code@-closing-rows');
        if (!$rows.children().length && (tx.closing_rows_too_many || tx.closing_rows > 0)) {
          var estimate = tx.closing_rows_too_many ? 'Расчёт превышает предел в ' + tx.closing_row_limit + ' строк по сохранённому составу.'
            : 'По сохранённому составу: ' + tx.closing_rows + ' из ' + tx.closing_row_limit + ' строк';
          $rows.text(estimate + ' ').append(dialog.help().button('mark_receipt_rows'));
        }
        if (state.mode === 'items') {
          var markBlocked = state.deniedMarkSubmission === closingMarkSubmission(state)
            ? 'Касса отклонила этот набор кодов. Исправьте код и повторите отправку.'
            : blockingMarkMessage();
          var partialBlocked = !!(partialMsg && !state.markPartialConfirmed);
          if (closingKop <= 0) {
            $sub.addClass('is-error').text('Отметьте хотя бы одну переданную позицию');
          } else if (closingKop !== maxKop) {
            $sub.addClass('is-error').text('Сумма переданных позиций должна совпадать с оплаченной суммой ' + fmtRub(maxKop) + '. Сверьте количество и состав.');
          } else if (dupCheck.hasCyrillicCodes) {
            $sub.addClass('is-error').text('Обнаружена кириллица в DataMatrix — переключите раскладку на EN и пересканируйте код');
          } else if (dupCheck.hasDuplicates) {
            $sub.addClass('is-error').text('Удалите повторяющиеся коды DataMatrix перед отправкой чека');
          } else if (dupCheck.hasExcessCodes) {
            $sub.addClass('is-error').text('Отсканировано больше кодов DataMatrix, чем количество товара — удалите лишние');
          } else if (markBlocked) {
            $sub.addClass('is-error').text(markBlocked);
          } else if (partialBlocked) {
            $sub.addClass('is-error').text('Подтвердите неполное количество кодов DataMatrix выше');
          } else {
            $sub.text('Точно совпадает с оплаченным остатком · Зачёт предоплаты 100%');
          }
          var closingItemsValid = (
            closingKop === maxKop &&
            closingKop > 0 &&
            !dupCheck.hasCyrillicCodes &&
            !dupCheck.hasDuplicates &&
            !dupCheck.hasExcessCodes &&
            !partialBlocked && !markBlocked
          );
          $submit.removeClass('btn-danger btn-success btn-primary').addClass('btn-info')
            .prop('disabled', state.submitting || !closingItemsValid)
            .text('Отправить закрывающий чек — ' + fmtRub(closingKop));
        } else {
          $sub.text('Зачёт предоплаты 100%');
          $submit.removeClass('btn-danger btn-success btn-primary').addClass('btn-info')
            .prop('disabled', state.submitting || maxKop <= 0)
            .text('Отправить закрывающий чек — ' + fmtRub(maxKop));
        }
        $note.text(dialog.text.closeMethod);
        return;
      }

      if (state.action === 'confirm') {
        $main.text('К списанию: ' + fmtRub(totalKop));
        if (totalKop <= 0) {
          $sub.addClass('is-error').text('Выберите хотя бы одну позицию или укажите сумму');
        } else if (totalKop > maxKop) {
          $sub.addClass('is-error').text('Превышает сумму холда (' + fmtRub(maxKop) + ')');
        } else {
          var releaseKop = Math.max(0, maxKop - totalKop);
          $sub.text(releaseKop > 0 ? ('Разморозится клиенту: ' + fmtRub(releaseKop)) : 'Полное списание холда');
        }
        $submit.removeClass('btn-danger btn-info btn-primary').addClass('btn-success')
          .prop('disabled', state.submitting || !isValid || (verifyBasket && !state.basketVerified))
          .text('Списать — ' + fmtRub(totalKop));
        $note.text(dialog.text.confirmMethod);
        return;
      }

      // action === 'cancel'
      if (tx.refund_blocked || (tx.refund_itemized === false && isReturnMarkingActive() && Number(tx.refunded_kop || 0) > 0)) {
        $submit.prop('disabled', true).text('Возврат недоступен');
        return;
      }
      if (tx.is_hold) {
        $main.text('К разморозке: ' + fmtRub(totalKop));
        if (totalKop <= 0) {
          $sub.addClass('is-error').text('Выберите позиции или укажите сумму');
        } else if (totalKop > maxKop) {
          $sub.addClass('is-error').text('Превышает сумму холда (' + fmtRub(maxKop) + ')');
        } else {
          $sub.text(totalKop < maxKop ? ('Останется в холде: ' + fmtRub(maxKop - totalKop)) : 'Полная отмена холда');
        }
        $submit.removeClass('btn-success btn-info btn-primary').addClass('btn-danger')
          .prop('disabled', state.submitting || !isValid)
          .text('Отменить холд — ' + fmtRub(totalKop));
        $note.text('Снятие резерва с карты');
      } else {
        var retMarkCheck = analyzeReturnMarkingIssues();
        var retDeficitBlocked = !!(retMarkCheck.hasDeficit && !state.markPartialConfirmed);
        $main.text('К возврату: ' + fmtRub(totalKop));
        if (totalKop <= 0) {
          $sub.addClass('is-error').text('Выберите возвращаемые позиции или укажите сумму');
        } else if (totalKop > maxKop) {
          $sub.addClass('is-error').text('Превышает доступный остаток (' + fmtRub(maxKop) + ')');
        } else if (retMarkCheck.hasExcess) {
          $sub.addClass('is-error').text('Отмечено больше кодов DataMatrix, чем количество возвращаемого товара: ' + retMarkCheck.excessItemName);
        } else if (retDeficitBlocked) {
          $sub.addClass('is-error').text('Отметьте все возвращаемые коды DataMatrix или подтвердите возврат без части кодов выше');
        } else {
          $sub.text('Доступно к возврату: ' + fmtRub(maxKop));
        }
        $submit.removeClass('btn-success btn-info btn-primary').addClass('btn-danger')
          .prop('disabled', state.submitting || !isValid || retMarkCheck.hasExcess || retDeficitBlocked)
          .text('Оформить возврат — ' + fmtRub(totalKop));
        if (tx.open_prepayment && tx.status === 'PARTIAL_REFUNDED') {
          $note.text('Если зачёт уже оформлен вне модуля, сверьтесь с кассой перед новым возвратом. В модуле сохранён чек предоплаты.');
        } else if (tx.open_prepayment && totalKop > 0 && totalKop < maxKop) {
          $note.text(dialog.text.afterPartial);
        } else {
          $note.text(dialog.text.cancelMethod);
        }
      }
    }

    function setMode(mode) {
      state.mode = mode;
      showModalError('');
      $('#' + MID + '-modes .@code@-txm-mode-btn').removeClass('is-active');
      if (mode === 'full') {
        $('#' + MID + '-mode-full').addClass('is-active');
      } else {
        $('#' + MID + '-mode-items').addClass('is-active');
      }
      $('#' + MID + '-pane-full').toggle(mode === 'full');
      $('#' + MID + '-pane-items').toggle(mode === 'items');
      $('#' + MID + '-pane-custom').toggle(mode === 'custom');
      $('#' + MID + '-summary').toggle(mode !== 'full');
      updateCallout();
      updateSummary();
    }

    $('#' + MID + '-mode-full').on('click', function() { setMode('full'); });
    $('#' + MID + '-mode-items').on('click', function() { setMode('items'); });
    $('#' + MID + '-btn-to-custom, #' + MID + '-btn-to-custom-from-full').on('click', function() {
      setMode('custom');
      $('#' + MID + '-custom-rub').focus();
    });
    $('#' + MID + '-btn-to-items').on('click', function() {
      setMode(state.action === 'cancel' && state.data.transaction.refund_itemized === false ? 'full' : 'items');
    });
    $('#' + MID + '-custom-rub').on('input', function() {
      showModalError('');
      updateSummary();
    });
    $('#' + MID + '-mark-partial-confirm').on('change', function() {
      state.markPartialConfirmed = $(this).is(':checked');
      updateSummary();
    });
    $('#' + MID + '-verify-basket').on('change', function() {
      state.basketVerified = $(this).is(':checked');
      updateSummary();
    });

    $('#' + MID + '-check-all').on('change', function() {
      if (!state.data) return;
      var checked = $(this).is(':checked');
      state.basketVerified = false;
      var items = state.data.items || [];
      state.markPartialConfirmed = false;
      for (var i = 0; i < items.length; i++) {
        var opKeyStr = String(items[i].order_product_id);
        var maxItemQ = Number(items[i].quantity) || 1;
        var availList = isReturnMarkingActive() ? getAvailableReturnCodes(opKeyStr) : [];
        var qVal = checked
          ? (availList.length > 0 ? Math.min(maxItemQ, availList.length) : maxItemQ)
          : 0;
        state.selectedQty[items[i].order_product_id] = qVal;
        if (isReturnMarkingActive()) {
          state.returnMarking[opKeyStr] = checked ? availList.slice(0, Math.max(1, Math.round(qVal))) : [];
        }
      }
      if (state.data.shipping && state.data.shipping.available) {
        state.includeShipping = checked;
      }
      if (state.data.fee && state.data.fee.available) {
        state.includeFee = checked;
      }
      renderItemsTable();
      updateSummary();
    });

    function renderMarkingAuditView() {
      var $pane = $('#' + MID + '-pane-marking-view').empty();
      var saved = getSavedMarkingMap();
      var items = (state.data && state.data.items) ? state.data.items : [];
      var itemNameById = {};
      for (var i = 0; i < items.length; i++) {
        itemNameById[String(items[i].order_product_id)] = items[i].name;
      }
      var allCodes = [];
      for (var opKey in saved) {
        if (!Object.prototype.hasOwnProperty.call(saved, opKey)) continue;
        var entry = saved[opKey];
        if (!entry || !entry.codes || !entry.codes.length) continue;
        var $card = $('<div/>', { 'class': '@code@-txm-mark-view-card' });
        var title = itemNameById[opKey] || ('Позиция #' + opKey);
        var frac = (entry.numerator > 0 && entry.denominator > 0) ? (' · дробь ' + entry.numerator + '/' + entry.denominator) : '';
        var $head = $('<div/>', { 'class': '@code@-txm-mark-view-title' });
        $head.append($('<span/>').text(title));
        $head.append($('<span/>', { 'class': '@code@-txm-mark-status is-ok' }).text(entry.codes.length + ' код.' + frac));
        $card.append($head);
        for (var j = 0; j < entry.codes.length; j++) {
          var codeStr = entry.codes[j];
          allCodes.push(codeStr);
          var $codeRow = $('<div/>', { 'class': '@code@-txm-mark-view-code' }).text(codeStr);
          if (isCodeAlreadyReturned(opKey, codeStr)) {
            $codeRow.append(' ', $('<span/>', { 'class': 'label label-warning', 'style': 'font-size:10px;margin-left:6px;' }).text('Возвращён'));
          }
          $card.append($codeRow);
        }
        $pane.append($card);
      }
      if (!allCodes.length) {
        $pane.append($('<div/>', { 'class': 'text-muted', 'style': 'padding:12px 0;' }).text('Коды маркировки DataMatrix для этой транзакции не сохранены.'));
      } else {
        var $copyBtn = $('<button/>', { 'type': 'button', 'class': 'btn btn-default btn-sm' })
          .html('<i class="fa fa-copy"></i> Скопировать все коды (' + allCodes.length + ')');
        $copyBtn.on('click', function() {
          var txt = allCodes.join('\n');
          var markCopied = function() {
            $copyBtn.text('Скопировано (' + allCodes.length + ')');
            setTimeout(function() { $copyBtn.html('<i class="fa fa-copy"></i> Скопировать все коды (' + allCodes.length + ')'); }, 1800);
          };
          var fallbackCopy = function() {
            var $tmp = $('<textarea/>').css({ position: 'fixed', left: '-9999px', top: '0' }).val(txt).appendTo('body').select();
            try {
              document.execCommand('copy');
              markCopied();
            } catch (e) {}
            $tmp.remove();
          };
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(txt).then(markCopied, fallbackCopy);
          } else {
            fallbackCopy();
          }
        });
        $pane.append($('<div/>', { 'style': 'margin-top:8px;' }).append($copyBtn));
      }
      $pane.show();
    }

    function getReconcileActionItems() {
      var sr = (state.data && state.data.stock_reconcile) ? state.data.stock_reconcile : null;
      if (!sr || !sr.items || !sr.items.length) return [];
      var sign = Number(sr.stock_sign || 0);
      var out = [];
      for (var i = 0; i < sr.items.length; i++) {
        var it = sr.items[i];
        if (!it.subtract || sign === 0 || it.locked_applied) continue;
        out.push(it);
      }
      return out;
    }

    function updateReconcileSummary() {
      var sr = (state.data && state.data.stock_reconcile) ? state.data.stock_reconcile : null;
      var $main = $('#' + MID + '-summary-main');
      var $sub = $('#' + MID + '-summary-sub').removeClass('is-error');
      var $submit = $('#' + MID + '-submit');
      var $note = $('#' + MID + '-footer-note');
      if (!sr) {
        $main.text('Нет данных для сверки');
        $sub.addClass('is-error').text('Снимок остатков заказа не загружен');
        $submit.prop('disabled', true);
        return;
      }
      var needDecision = getReconcileActionItems();
      var decidedCount = 0;
      var toApplyCount = 0;
      var alreadyAppliedCount = 0;
      for (var i = 0; i < needDecision.length; i++) {
        var key = needDecision[i].type + ':' + needDecision[i].item_key;
        var val = state.reconcileDecisions[key] || '';
        if (val === 'applied' || val === 'pending') {
          decidedCount++;
          if (val === 'pending') toApplyCount++;
          else alreadyAppliedCount++;
        }
      }
      var missingCount = needDecision.length - decidedCount;
      var sign = Number(sr.stock_sign || 0);
      var isRestoreDeducted = (sr.reconcile_effect === 'restore_deducted_only');
      var actionVerb = sign > 0 ? 'вернуть на склад' : 'списать';
      if (needDecision.length === 0) {
        $main.text(isRestoreDeducted ? 'Списанные позиции будут возвращены на склад' : 'Остатки подтверждены — осталось завершить заказ');
        $sub.text(isRestoreDeducted ? 'Заказ перейдёт в статус возврата, купоны и комиссия будут отменены' : 'Статус заказа, история и доп. начисления будут досинхронизированы');
      } else if (missingCount > 0) {
        $main.text('Ожидают решения: ' + missingCount + ' из ' + needDecision.length + ' поз.');
        $sub.addClass('is-error').text('Укажите фактическое состояние по каждой спорной позиции выше');
      } else if (isRestoreDeducted) {
        $main.text('Готово к возвратной сверке: вернуть на склад ' + alreadyAppliedCount + ', пропустить ' + toApplyCount);
        $sub.text('Заказ перейдёт в актуальный статус возврата (#' + sr.target_oc_status_id + '), без повторного списания');
      } else {
        $main.text('Готово к сверке: ' + actionVerb + ' ' + toApplyCount + ', уже применено ' + alreadyAppliedCount);
        $sub.text('После сохранения статус заказа, история и начисления закроются без дублей');
      }
      $submit.removeClass('btn-danger btn-info btn-primary').addClass('btn-success')
        .prop('disabled', state.submitting || missingCount > 0)
        .text('Подтвердить и завершить сверку заказа');
      $note.text('Подтверждённая сверка склада и досинхронизация OpenCart');
    }

    function renderReconcileOrderView() {
      var $pane = $('#' + MID + '-pane-reconcile').empty();
      var sr = (state.data && state.data.stock_reconcile) ? state.data.stock_reconcile : null;
      if (!sr) {
        $pane.append($('<div/>', { 'class': 'text-muted', 'style': 'padding:10px 0;' }).text('Не удалось получить снимок остатков заказа.'));
        $pane.show();
        return;
      }

      var sign = Number(sr.stock_sign || 0);
      var isRestore = sign > 0;
      var isRestoreDeducted = (sr.reconcile_effect === 'restore_deducted_only');
      var $meta = $('<div/>', { 'class': '@code@-txm-rec-meta' });
      $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip' }).text('Статус заказа: #' + sr.current_oc_status_id + ' → #' + sr.target_oc_status_id));
      if (sr.stale_plan_detected && sr.stale_plan_status) {
        $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip is-warn' }).text('Устаревший план ' + sr.stale_plan_status + ' → актуальный ' + (sr.current_tx_status || '')));
      }
      $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip' }).text(
        isRestoreDeducted ? 'Действие по складу: вернуть списанное (+)' :
        (sign < 0 ? 'Направление склада: списание (−)' : (sign > 0 ? 'Направление склада: возврат (+)' : 'Направление склада: без изменения'))
      ));
      if (Number(sr.affiliate_id || 0) > 0 && Number(sr.commission || 0) > 0) {
        if (sr.affiliate_credited && isRestoreDeducted) {
          $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip is-warn' }).text('Партнёрская комиссия будет отменена'));
        } else if (sr.affiliate_credited) {
          $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip is-ok' }).text('Партнёрская комиссия начислена'));
        } else if (sr.will_credit_affiliate) {
          $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip is-warn' }).text('Партнёрская комиссия будет доначислена'));
        } else if (!sr.affiliate_auto) {
          $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip' }).text('Автоначисление комиссии отключено'));
        }
      }
      if (sr.coupon_applied) {
        $meta.append($('<span/>', { 'class': '@code@-txm-rec-chip is-ok' }).text(isRestoreDeducted ? 'Купон будет отменён' : 'Купон учтён'));
      }
      $pane.append($meta);

      var items = sr.items || [];
      if (!items.length) {
        $pane.append($('<div/>', { 'class': 'text-muted', 'style': 'padding:8px 0;' }).text('Позиции для складской сверки отсутствуют — будут обновлены статус заказа и история.'));
        $pane.show();
        updateReconcileSummary();
        return;
      }

      var $wrap = $('<div/>', { 'class': '@code@-txm-table-wrap' });
      var $tbl = $('<table/>', { 'class': '@code@-txm-table' });
      $tbl.append(
        '<thead><tr>' +
        '<th>Товар / опция</th>' +
        '<th style="width:92px; text-align:center;">Остаток</th>' +
        '<th style="width:120px; text-align:center;">Журнал</th>' +
        '<th style="width:215px;">Фактическое состояние</th>' +
        '</tr></thead>'
      );
      var $tb = $('<tbody/>');

      for (var i = 0; i < items.length; i++) {
        (function(it) {
          var key = it.type + ':' + it.item_key;
          var $tr = $('<tr/>');

          var $tdName = $('<td/>');
          $tdName.append($('<div/>', { 'class': '@code@-txm-prod-name' }).text(it.name));
          var subBits = [];
          if (it.meta) subBits.push(it.meta);
          subBits.push('Кол-во в заказе: ' + it.order_qty);
          if (it.subtract && sign !== 0) {
            subBits.push('Дельта: ' + (it.delta > 0 ? '+' : '') + it.delta);
          }
          $tdName.append($('<div/>', { 'class': '@code@-txm-prod-meta' }).text(subBits.join(' · ')));

          var $tdQty = $('<td/>', { 'style': 'text-align:center; font-variant-numeric:tabular-nums;' });
          if (it.q0 !== null && it.q0 !== undefined) {
            $tdQty.append($('<div/>').text('До: ' + it.q0));
          }
          $tdQty.append($('<div/>', { 'style': 'font-weight:700; color:#0f172a;' }).text('Сейчас: ' + it.q_now));

          var $tdLed = $('<td/>', { 'style': 'text-align:center;' });
          var ledStatus = it.ledger_status || '';
          var ledCls = '@code@-txm-mark-status';
          var ledTxt = 'Неизвестно';
          if (!it.subtract || sign === 0) {
            ledTxt = 'Без списания';
          } else if (it.locked_applied || ledStatus === 'applied') {
            ledCls += ' is-ok';
            ledTxt = 'applied';
          } else if (ledStatus === 'executing') {
            ledCls += ' is-err';
            ledTxt = 'executing (прервано)';
          } else if (ledStatus === 'pending') {
            ledCls += ' is-warn';
            ledTxt = 'pending';
          } else {
            ledCls += ' is-warn';
            ledTxt = sr.plan_mode === 'native' ? 'native (обрыв)' : 'нет записи';
          }
          $tdLed.append($('<span/>', { 'class': ledCls }).text(ledTxt));

          var $tdDec = $('<td/>');
          if (!it.subtract || sign === 0) {
            $tdDec.append($('<span/>', { 'class': '@code@-txm-rec-nosub' }).text('Склад не учитывается'));
          } else if (it.locked_applied) {
            $tdDec.append($('<span/>', { 'class': '@code@-txm-rec-locked' }).text(
              isRestoreDeducted ? ('Было списано — вернётся (+' + it.order_qty + ')') :
              (isRestore ? 'Уже возвращено (подтв.)' : 'Уже списано (подтв.)')
            ));
          } else {
            // Only auto-select 'pending' when ledger explicitly says 'pending' in plan mode;
            // all ambiguous states ('executing', 'native', null) require an explicit operator click.
            if (!state.reconcileDecisions[key] && ledStatus === 'pending' && sr.plan_mode === 'plan') {
              state.reconcileDecisions[key] = 'pending';
            }
            var curVal = state.reconcileDecisions[key] || '';
            var radioName = MID + '-rec-' + key.replace(/[^a-zA-Z0-9_-]/g, '_');
            var $group = $('<div/>', { 'class': '@code@-txm-rec-radios' });

            var $lblApplied = $('<label/>', { 'class': '@code@-txm-rec-radio' });
            var $rApplied = $('<input/>', { 'type': 'radio', 'name': radioName, 'value': 'applied', 'checked': curVal === 'applied' });
            $rApplied.on('change', function() {
              if ($(this).is(':checked')) {
                state.reconcileDecisions[key] = 'applied';
                showModalError('');
                updateReconcileSummary();
              }
            });
            $lblApplied.append($rApplied, $('<span/>').text(
              isRestoreDeducted ? ('Было списано — вернуть на склад (+' + it.order_qty + ')') :
              (isRestore ? 'Уже возвращено (пропустить)' : 'Уже списано (пропустить)')
            ));

            var $lblPending = $('<label/>', { 'class': '@code@-txm-rec-radio' });
            var $rPending = $('<input/>', { 'type': 'radio', 'name': radioName, 'value': 'pending', 'checked': curVal === 'pending' });
            $rPending.on('change', function() {
              if ($(this).is(':checked')) {
                state.reconcileDecisions[key] = 'pending';
                showModalError('');
                updateReconcileSummary();
              }
            });
            $lblPending.append($rPending, $('<span/>').text(
              isRestoreDeducted ? 'Не списывалось — оставить без изменений' :
              (isRestore ? 'Вернуть на склад сейчас (+' + it.order_qty + ')' : 'Списать сейчас (−' + it.order_qty + ')')
            ));

            $group.append($lblApplied, $lblPending);
            $tdDec.append($group);
          }

          $tr.append($tdName, $tdQty, $tdLed, $tdDec);
          $tb.append($tr);
        })(items[i]);
      }

      $tbl.append($tb);
      $wrap.append($tbl);
      $pane.append($wrap);
      $pane.show();
      updateReconcileSummary();
    }

    var txDetailsSequence = 0;

    function openTxModal(action, paymentId) {
      var requestSequence = ++txDetailsSequence;
      $modal.find('.@code@-txm-receipt-result').hide().empty();
      $modal.find('.js-@code@-closing-rows').empty().show();
      $modal.find('.@code@-txm-dismiss').text('Отмена');
      state.action = action;
      state.paymentId = paymentId;
      state.mode = 'full';
      state.data = null;
      state.selectedQty = {};
      state.includeShipping = false;
      state.includeFee = false;
      resetMarkChecks();
      state.deniedMarkSubmission = null;
      state.marking = {};
      state.returnMarking = {};
      state.markPartialConfirmed = false;
      state.basketVerified = false;
      state.reconcileDecisions = {};
      state.submitting = false;

      showModalError('');
      $('#' + MID + '-custom-rub').val('');
      $('#' + MID + '-verify-basket-box').hide();
      $('#' + MID + '-pane-marking-view').hide().empty();
      $('#' + MID + '-pane-reconcile').hide().empty();
      $('#' + MID + '-loading').show();
      $('#' + MID + '-content').hide();
      $('#' + MID + '-submit').show().prop('disabled', true).text('Загрузка...');
      $('#' + MID + '-title').text(
        action === 'reconcile_order' ? 'Завершение сверки заказа и остатков' :
        (action === 'view_marking' ? 'Коды маркировки «Честный Знак» (ФФД 1.2)' :
        (action === 'confirm' ? 'Подтверждение списания (Confirm)' :
        (action === 'closing_receipt' ? 'Отправка закрывающего чека (54-ФЗ)' : 'Возврат / Отмена платежа')))
      );
      $('#' + MID + '-subtitle').empty().append($('<span/>', { 'class': '@code@-txm-badge' }).text('PaymentId #' + paymentId));
      $modal.modal('show');

      $.ajax({
        url: dialog.items,
        type: 'POST',
        data: { payment_id: paymentId, operation: action },
        dataType: 'json',
        timeout: 20000
      }).done(function(res) {
        if (requestSequence !== txDetailsSequence) return;
        if (!res || !res.success || !res.transaction) {
          $('#' + MID + '-loading').hide();
          $('#' + MID + '-content').show();
          $('#' + MID + '-modes, #' + MID + '-pane-full, #' + MID + '-pane-items, #' + MID + '-pane-custom, #' + MID + '-pane-marking-view, #' + MID + '-pane-reconcile, #' + MID + '-summary, #' + MID + '-callout').hide();
          showModalError((res && res.error) ? res.error : 'Не удалось загрузить состав заказа.');
          return;
        }

        state.data = res;
        $('#' + MID + '-custom-curr').text(getCurrSymbol());
        var tx = res.transaction;
        var items = res.items || [];

        if (action === 'confirm' && tx.confirm_blocked) {
          $('#' + MID + '-loading').hide();
          $('#' + MID + '-content').show();
          $('#' + MID + '-submit, #' + MID + '-modes, #' + MID + '-pane-full, #' + MID + '-pane-items, #' + MID + '-pane-custom, #' + MID + '-summary, #' + MID + '-callout').hide();
          showModalError(tx.confirm_blocked);
          return;
        }

        if (action === 'cancel' && tx.is_hold) {
          $('#' + MID + '-title').text('Отмена холда (разморозка средств)');
        } else if (action === 'cancel') {
          $('#' + MID + '-title').text('Возврат средств покупателю');
        }

        var $sub = $('#' + MID + '-subtitle').empty();
        $sub.append($('<span/>').text('Заказ #' + tx.order_id));
        $sub.append($('<span/>', { 'class': '@code@-txm-badge' }).text('PaymentId ' + tx.payment_id));
        $sub.append($('<span/>', { 'class': '@code@-txm-badge' }).text(tx.status));

        if (action === 'reconcile_order') {
          var srOpen = res.stock_reconcile || {};
          var isStaleRefundOpen = (srOpen.reconcile_effect === 'restore_deducted_only');
          $('#' + MID + '-loading').hide();
          $('#' + MID + '-modes, #' + MID + '-pane-full, #' + MID + '-pane-items, #' + MID + '-pane-custom, #' + MID + '-pane-marking-view').hide();
          $('#' + MID + '-callout').removeClass('is-ok').addClass('is-warn')
            .text(
              isStaleRefundOpen
                ? ('По заказу уже получен возврат/отмена (' + (srOpen.current_tx_status || tx.status) + '), но прежний план оплаты (' + (srOpen.stale_plan_status || 'CONFIRMED') + ') был прерван на сбое склада. Укажите, какие позиции фактически успели списаться при оплате: модуль вернёт на склад только списанные позиции, не спишет оставшиеся и переведёт заказ в актуальный статус возврата.')
                : 'Синхронизация этого заказа была остановлена после сбоя записи остатков на MyISAM, чтобы не допустить повторного списания. Сверьте фактические остатки товаров и опций, отметьте для каждой спорной позиции «Уже списано» или «Списать сейчас» и подтвердите завершение — модуль досписывает только недостающее, обновит статус заказа и идемпотентно досинхронизирует купоны и комиссию (если включено автоначисление).'
            ).show();
          $('#' + MID + '-summary, #' + MID + '-content').show();
          renderReconcileOrderView();
          return;
        }

        if (action === 'view_marking') {
          $('#' + MID + '-loading').hide();
          $('#' + MID + '-modes, #' + MID + '-pane-full, #' + MID + '-pane-items, #' + MID + '-pane-custom, #' + MID + '-summary').hide();
          $('#' + MID + '-callout').removeClass('is-warn').addClass('is-ok')
            .text('Перечень кодов DataMatrix («Честный Знак»), переданных в ФНС при пробитии закрывающего чека (ФФД 1.2). Эти же коды используются при оформлении возврата.').show();
          $('#' + MID + '-submit').hide();
          $('#' + MID + '-footer-note').text('Только просмотр · 54-ФЗ ФФД 1.2');
          renderMarkingAuditView();
          $('#' + MID + '-content').show();
          return;
        }

        // Pre-fill item checkboxes:
        // - Confirm: all checked (manager unchecks missing stock)
        // - Closing receipt with saved partial-confirm items: restore exact confirmed items
        // - Closing receipt untouched full order: all checked
        // - Refund / Closing receipt after partial refund: unchecked (manager ticks returned or remaining items)
        var savedConf = (action === 'closing_receipt' && tx.confirmed_items && tx.confirmed_items.mode === 'items')
          ? tx.confirmed_items
          : null;
        if (savedConf && !tx.closing_exact_items && Number(tx.refunded_kop || 0) === 0) {
          var savedMap = savedConf.items || {};
          for (var sIdx = 0; sIdx < items.length; sIdx++) {
            var sId = items[sIdx].order_product_id;
            var sQty = Number(savedMap[sId] || savedMap[String(sId)] || 0);
            state.selectedQty[sId] = sQty > 0 ? Math.min(Number(items[sIdx].quantity) || 1, sQty) : 0;
          }
          state.includeShipping = !!(savedConf.include_shipping && res.shipping && res.shipping.available);
          state.includeFee = !!(savedConf.include_fee && res.fee && res.fee.available);
        } else {
          var preselectAll = (action === 'confirm' && !tx.confirm_requires_items) || (action === 'closing_receipt' && (tx.closing_exact_items || !tx.is_partial_confirmed) && Number(tx.refunded_kop || 0) === 0);
          for (var i = 0; i < items.length; i++) {
            state.selectedQty[items[i].order_product_id] = preselectAll ? (Number(items[i].quantity) || 1) : 0;
          }
          state.includeShipping = preselectAll && !!(res.shipping && res.shipping.available);
          state.includeFee = preselectAll && !!(res.fee && res.fee.available);
        }

        var maxKop = getMaxAllowedKop();
        var savedMarkCount = countSavedMarkingCodes();
        var hasMarkedReturn = isReturnMarkingActive();
        var itemsMetaSuffix = (res.shipping && res.shipping.available ? ' + доставка' : '') + (res.fee && res.fee.available ? ' + комиссия' : '');
        $('#' + MID + '-full-sum').text(fmtRub(maxKop));
        if (action === 'closing_receipt') {
          $('#' + MID + '-full-label').text(
            (tx.is_partial_confirmed || Number(tx.refunded_kop || 0) > 0)
              ? 'Закрывающий чек по сохранённому составу подтверждённой оплаты'
              : 'Закрывающий чек на итоговую оплаченную сумму'
          );
          $('#' + MID + '-full-meta').text('Позиций в заказе: ' + items.length + itemsMetaSuffix);
        } else if (action === 'confirm') {
          $('#' + MID + '-full-label').text(Number(tx.released_kop) > 0 ? 'Списать остаток холда' : 'Списать всю сумму холда');
          var description = 'Позиций в заказе: ' + items.length + itemsMetaSuffix;
          if (Number(tx.released_kop) > 0) {
            var lines = items.map(function(item) { return item.name + ' × ' + item.quantity + ' — ' + fmtRub(item.line_total_kop); });
            if (res.shipping && res.shipping.available) lines.push(res.shipping.title + ' — ' + fmtRub(res.shipping.amount_kop));
            if (res.fee && res.fee.available) lines.push(res.fee.title + ' — ' + fmtRub(res.fee.amount_kop));
            description = lines.join(' · ');
          }
          $('#' + MID + '-full-meta').text(description);
        } else if (tx.is_hold) {
          $('#' + MID + '-full-label').text(Number(tx.released_kop) > 0 ? 'Отменить оставшуюся часть холда' : 'Отменить холд целиком');
          $('#' + MID + '-full-meta').text(Number(tx.released_kop) > 0 ? ('Уже снято с холда: ' + fmtRub(tx.released_kop)) : 'Средства станут доступны покупателю');
        } else {
          $('#' + MID + '-full-label').text(Number(tx.refunded_kop || 0) > 0 ? 'Вернуть весь оставшийся баланс' : 'Вернуть полную сумму заказа');
          if (hasMarkedReturn && Number(tx.refunded_kop || 0) === 0) {
            $('#' + MID + '-full-meta').text('В чек возврата автоматически войдут все ' + savedMarkCount + ' код. DataMatrix («Честный Знак»)');
          } else {
            $('#' + MID + '-full-meta').text(Number(tx.refunded_kop || 0) > 0 ? ('Уже возвращено ранее: ' + fmtRub(tx.refunded_kop)) : ('Позиций в заказе: ' + items.length + itemsMetaSuffix));
          }
        }

        var closingNeedsItems = (action === 'closing_receipt') && (
          !!tx.is_partial_confirmed ||
          Number(tx.refunded_kop || 0) > 0 ||
          !!(res.fiscal && res.fiscal.marking_enabled)
        );
        var refundItemsUnavailable = action === 'cancel' && tx.refund_itemized === false;
        var cancelNeedsItemsOnly = action === 'cancel' && hasMarkedReturn && Number(tx.refunded_kop || 0) > 0;
        var refundBlocked = action === 'cancel' && (
          tx.refund_blocked || (refundItemsUnavailable && cancelNeedsItemsOnly && 'Для возврата маркированного товара сверьте состав прежних операций и коды DataMatrix.')
        );
        var showModes = (action !== 'closing_receipt' || closingNeedsItems)
          && !refundItemsUnavailable && !cancelNeedsItemsOnly && !refundBlocked && !(action === 'confirm' && tx.confirm_requires_items);
        $('#' + MID + '-modes').toggle(showModes && !(action === 'closing_receipt' && res.fiscal && res.fiscal.strict_marking));
        $('#' + MID + '-btn-to-custom').toggle(action !== 'closing_receipt' && (action !== 'confirm' || (tx.confirm_custom_allowed && !tx.confirm_requires_items)) && (action !== 'cancel' || tx.refund_custom_allowed !== false) && !hasMarkedReturn && !tx.refund_marked);
        var allowRefundAmount = refundItemsUnavailable && tx.refund_custom_allowed !== false && !refundBlocked && !hasMarkedReturn && (tx.is_hold || !(res.fiscal && res.fiscal.enabled));
        $('#' + MID + '-btn-to-custom-from-full').toggle(allowRefundAmount);
        $('#' + MID + '-btn-to-items').text(refundItemsUnavailable ? '← Вернуться к возврату остатка' : '← Вернуться к выбору позиций заказа');
        if (refundBlocked) {
          $('#' + MID + '-full-meta').text(refundBlocked);
        } else if (refundItemsUnavailable) {
          var fullOnly = 'По данным платежа доступен возврат по сумме. Состав остатка по позициям не подтверждён.';
          if (tx.capture_receipt_review) fullOnly = 'В старом чеке состав покупки расходится с отменёнными позициями. Проверьте его в кассе. Доступен полный возврат по исходному документу.';
          else if (tx.status === 'NEW' || tx.status === 'FORM_SHOWED') fullOnly = 'Платёж ещё не авторизован. Его можно отменить целиком.';
          else if (tx.is_hold && tx.refund_custom_allowed === false) fullOnly = 'Доступна полная отмена остатка. Для частичной отмены требуется исходный состав чека.';
          $('#' + MID + '-full-meta').text(fullOnly);
        }
        $('#' + MID + '-mode-full').text(
          action === 'confirm' ? ('Списать всё (' + fmtRub(maxKop) + ')') :
          (action === 'closing_receipt' ? ((res.fiscal && res.fiscal.marking_enabled ? 'Без кодов маркировки (' : 'Вся сумма остатка (') + fmtRub(maxKop) + ')') :
          (tx.is_hold ? ('Отменить полностью (' + fmtRub(maxKop) + ')') : ('Полный возврат (' + fmtRub(maxKop) + ')')))
        );
        $('#' + MID + '-mode-items').text(
          action === 'confirm' ? 'Частично по позициям' :
          (action === 'closing_receipt' ? (res.fiscal && res.fiscal.marking_enabled ? 'Позиции и коды DataMatrix' : 'Выбрать переданные позиции') :
          (tx.is_hold ? 'Частично' : 'Частичный возврат по позициям'))
        );

        $('#' + MID + '-loading').hide();
        $('#' + MID + '-callout, #' + MID + '-summary, #' + MID + '-content').show();
        renderItemsTable();
        setMode(((action === 'confirm' && tx.confirm_requires_items) || closingNeedsItems || (cancelNeedsItemsOnly && !refundItemsUnavailable && !refundBlocked)) ? 'items' : 'full');
      }).fail(function(xhr, textStatus, errorThrown) {
        if (requestSequence !== txDetailsSequence) return;
        $('#' + MID + '-loading').hide();
        $('#' + MID + '-content').show();
        $('#' + MID + '-modes, #' + MID + '-pane-full, #' + MID + '-pane-items, #' + MID + '-pane-custom, #' + MID + '-pane-marking-view, #' + MID + '-summary, #' + MID + '-callout').hide();
        var code = (xhr && xhr.status) ? ('HTTP ' + xhr.status) : (textStatus || 'network error');
        showModalError('Ошибка загрузки данных заказа (' + code + (errorThrown ? ': ' + errorThrown : '') + ').');
      });
    }

    $('#' + MID + '-submit').on('click', function() {
      if (state.submitting || !state.data) return;
      if (state.action === 'closing_receipt' && blockingMarkMessage()) {
        showModalError(blockingMarkMessage());
        scheduleMarkChecks(0);
        return;
      }
      showModalError('');

      var payload = {
        action: state.action,
        payment_id: state.paymentId,
        mode: state.mode,
        amount_rub: ''
      };
      if (state.action === 'confirm' || state.action === 'cancel') {
        payload.expected_remaining_kop = state.data.transaction.remaining_kop;
      }
      if (state.action === 'confirm') {
        payload.confirm_source = state.data.transaction.confirm_source;
        if (state.data.transaction.confirm_requires_items) {
          if (state.mode !== 'items' || !state.basketVerified) return;
          payload.confirm_composition_verified = '1';
        }
      }
      if (state.action === 'cancel') {
        payload.refund_source = state.data.transaction.refund_source || '';
      }

      if (state.action === 'reconcile_order') {
        var sr = (state.data && state.data.stock_reconcile) ? state.data.stock_reconcile : null;
        var srItems = (sr && sr.items) ? sr.items : [];
        var srSign = sr ? Number(sr.stock_sign || 0) : 0;
        var appliedProducts = [];
        var pendingProducts = [];
        var appliedOptions = [];
        var pendingOptions = [];
        var unclassified = 0;

        for (var rIdx = 0; rIdx < srItems.length; rIdx++) {
          var srIt = srItems[rIdx];
          if (!srIt.subtract || srSign === 0) continue;
          var srKey = srIt.type + ':' + srIt.item_key;
          var dec = srIt.locked_applied ? 'applied' : (state.reconcileDecisions[srKey] || '');
          if (dec !== 'applied' && dec !== 'pending') {
            unclassified++;
            continue;
          }
          if (srIt.type === 'p') {
            if (dec === 'applied') appliedProducts.push(srIt.item_key);
            else pendingProducts.push(srIt.item_key);
          } else {
            if (dec === 'applied') appliedOptions.push(srIt.item_key);
            else pendingOptions.push(srIt.item_key);
          }
        }
        if (unclassified > 0) {
          showModalError('Укажите фактическое состояние по всем спорным позициям остатков (' + unclassified + ').');
          return;
        }
        payload.reconcile_items = JSON.stringify({
          applied_products: appliedProducts,
          pending_products: pendingProducts,
          applied_options: appliedOptions,
          pending_options: pendingOptions
        });
      } else if (state.mode === 'items') {
        var selectedList = [];
        var items = state.data.items || [];
        for (var i = 0; i < items.length; i++) {
          var opId = items[i].order_product_id;
          var q = Number(state.selectedQty[opId] || 0);
          if (q > 0.0001) {
            selectedList.push({ order_product_id: opId, quantity: q });
          }
        }
        payload.selected_items = JSON.stringify({
          items: selectedList,
          include_shipping: !!state.includeShipping,
          include_fee: !!state.includeFee
        });

        if (isMarkingActive()) {
          var dupGuard = analyzeMarkingDuplicates();
          if (dupGuard.hasCyrillicCodes) {
            showModalError('В кодах DataMatrix обнаружена кириллица. Переключите раскладку клавиатуры на английскую (EN) и пересканируйте коды.');
            return;
          }
          if (dupGuard.hasDuplicates) {
            showModalError('Обнаружены повторяющиеся коды DataMatrix. Удалите дубли перед отправкой чека.');
            return;
          }
          if (dupGuard.hasExcessCodes) {
            showModalError('Количество кодов DataMatrix превышает количество товара. Удалите лишние строки.');
            return;
          }
          var markPayload = {};
          for (var mIdx = 0; mIdx < selectedList.length; mIdx++) {
            var mOpId = String(selectedList[mIdx].order_product_id);
            var mState = state.marking[mOpId];
            if (!mState) continue;
            var mCodes = parseMarkCodes(mState.raw);
            if (mCodes.length > 0) {
              markPayload[mOpId] = {
                codes: mCodes,
                numerator: selectedList[mIdx].quantity < 1 ? Number(mState.numerator) : 0,
                denominator: selectedList[mIdx].quantity < 1 ? Number(mState.denominator) : 0
              };
            }
          }
          payload.marking_mode = state.data.fiscal.marking_mode || 'scan';
          payload.marking_json = JSON.stringify(markPayload);
        } else if (isReturnMarkingActive()) {
          var retMarkPayload = {};
          for (var rIdx = 0; rIdx < selectedList.length; rIdx++) {
            var rOpId = String(selectedList[rIdx].order_product_id);
            var rCodes = state.returnMarking[rOpId];
            if (rCodes && rCodes.length > 0) {
              retMarkPayload[rOpId] = { codes: rCodes };
            }
          }
          payload.marking_json = JSON.stringify(retMarkPayload);
          if (state.markPartialConfirmed) {
            payload.allow_partial_marking_return = '1';
          }
        }
      } else if (state.mode === 'custom') {
        payload.amount_rub = String($('#' + MID + '-custom-rub').val() || '').trim();
      }

      if (dialog.busy()) return;
      dialog.lock(true);
      state.submitting = true;
      var closing = state.action === 'closing_receipt';
      $(this).prop('disabled', true).text(closing ? 'Отправляем чек…' : 'Выполняется...');

      function finishReceipt(response) {
        var result = showClosingReceiptResult($modal, response);
        if (!result) return false;
        state.data = null;
        dialog.receipt(result, $modal.is(':visible'));
        return true;
      }

      $.ajax({
        url: dialog.action,
        type: 'POST',
        data: payload,
        dataType: 'json',
        timeout: 25000
      }).done(function(res) {
        dialog.lock(false);
        state.submitting = false;
        if (closing && finishReceipt(res)) return;
        if (res && res.Success) {
          $modal.modal('hide');
          dialog.success();
        } else {
          var err = (res && (res.Message || res.error)) ? (res.Message || res.error) : 'Не удалось выполнить операцию.';
          showModalError(err);
          if (closing && res && res.receipt_outcome === 'mark_denied') preserveDeniedMarks($modal, state);
          updateSummary();
        }
      }).fail(function(xhr, textStatus, errorThrown) {
        dialog.lock(false);
        state.submitting = false;
        if (closing) {
          finishReceipt(null);
          return;
        }
        $modal.modal('hide');
        dialog.unknown();
      });
    });

    $(document).off('click.' + MID, dialog.trigger).on('click.' + MID, dialog.trigger, function() {
      if (dialog.busy()) return;
      var action = $(this).data('action');
      var paymentId = String($(this).attr('data-payment-id') || '');
      if (action === 'sync' || action === 'resolve_closing_receipt') {
        var requestData = { action: action, payment_id: paymentId };
        if (action === 'resolve_closing_receipt') {
          var $review = $(this);
          if (!$review.data('armed')) {
            var label = $review.text();
            var confirmLabel = $review.data('outcome') === 'found'
              ? 'Подтверждаю выдачу чека полного расчёта'
              : 'Подтверждаю отсутствие чека и запроса в очереди';
            $review.data('armed', true).text(confirmLabel).focus();
            setTimeout(function() { $review.removeData('armed').text(label); }, 8000);
            return;
          }
          requestData.receipt_attempt = $review.attr('data-attempt');
          requestData.receipt_outcome = $review.attr('data-outcome');
        }
        var $btn = $(this).prop('disabled', true);
        dialog.lock(true);
        $.ajax({
          url: dialog.action,
          type: 'POST',
          data: requestData,
          dataType: 'json',
          timeout: 20000
        }).done(function(res) {
          dialog.lock(false);
          $btn.prop('disabled', false);
          if (res && res.Success) {
            dialog.success();
          } else {
            var err = (res && (res.Message || res.error)) ? (res.Message || res.error) : 'Не удалось сверить статус.';
            dialog.error(err);
          }
        }).fail(function() {
          dialog.lock(false);
          dialog.unknown();
        });
        return;
      }
      openTxModal(action, paymentId);
    });
  })(paymentDialog);
