// Each dialog owns one serial queue. A scan response belongs to its payment, line and exact bytes.
var markResults = Object.create(null), markTimer, markBusy = false, markGeneration = 0;
function resetMarkChecks() {
  clearTimeout(markTimer);
  markGeneration++;
  markBusy = false;
  markResults = Object.create(null);
}
$modal.on('hidden.bs.modal', resetMarkChecks);

function markKey(line, code) { return JSON.stringify([String(line), code]); }
function markCodes(line) {
  var entry = state.marking[String(line)];
  return entry ? String(entry.raw).split(/\r?\n/).map(function(v){ return v.replace(/^[ \t]+|[ \t]+$/g, ''); }).filter(Boolean) : [];
}
function atRegistration() {
  return !!(state.data && state.data.fiscal && state.data.fiscal.marking_mode === 'registration');
}
function gs1Mark(code) {
  var data = code.replace(/^\]d2/, '').replace(/^\x1d/, '');
  return data.match(/^01([0-9]{14})\x1d?21([^\x1d]{1,20})(?=\x1d|$)/) ||
    data.match(/^\(01\)([0-9]{14})\(21\)([^()\x1d]{1,20})(?=\((?:91|93)\)|$)/);
}
function markIdentity(code) {
  var mark = gs1Mark(code);
  return mark ? 'gs1:' + mark[1] + ':' + mark[2] : 'raw:' + code;
}
function scanIdentityProblem(item, code) {
  if (!/^[\x1d\x20-\x7e]{6,200}$/.test(code)) return 'Проверьте длину и раскладку отсканированного кода.';
  if (!item.mark_gtin) return '';
  var mark = gs1Mark(code);
  if (!mark) return 'В коде не найден GTIN товара (AI 01). Проверьте упаковку и режим сканера.';
  return mark[1] === item.mark_gtin ? '' : 'GTIN DataMatrix относится к другому товару.';
}
function markFractionFields(entry, qty) {
  if (qty >= 1) return $();
  function field(key, label, min) {
    return $('<input/>', {type:'number', min:min, step:1, 'class':'tbank-txm-mark-frac-input',
      'aria-label':label, placeholder:label.slice(0,4)+'.'}).val(entry[key]).on('input', function() {
      entry[key] = this.value;
      refreshAllMarkBadges();
      updateSummary();
    });
  }
  return $('<div/>', {'class':'tbank-txm-mark-frac-row'}).append(
    $('<span/>').text('Доля упаковки'), field('numerator','Числитель',1),
    $('<span/>').text('/'), field('denominator','Знаменатель',2), window.TbankHelp.button('mark_fraction'));
}
function markStatus(it, qty) {
  if (!state.data || !(state.data.fiscal && state.data.fiscal.strict_marking) || it.is_voucher || !qty) return '';
  if (it.mark_requirement === 'unknown') return 'Признак не определён. Уточните его в каталоге или настройках модуля.';
  var codes = markCodes(it.order_product_id), expected = Math.ceil(qty);
  if (it.mark_gtin_issue && (it.mark_requirement === 'required' || codes.length)) return it.mark_gtin_issue;

  for (var i = 0; i < codes.length; i++) {
    var issue = scanIdentityProblem(it, codes[i]);
    if (issue) return issue;
    var proof = markResults[markKey(it.order_product_id, codes[i])];
    if (proof && proof.error) return 'Код ' + (i + 1) + '. ' + proof.error;
  }
  if ((it.mark_requirement === 'required' || codes.length) && codes.length !== expected)
    return 'Нужно кодов: ' + expected + ' · отсканировано: ' + codes.length;
  if (codes.length && qty < 1) {
    var entry = state.marking[it.order_product_id];
    var n = Number(entry.numerator), d = Number(entry.denominator);
    if (!(n > 0 && n < d && n % 1 === 0 && d % 1 === 0 && Math.abs(n/d - qty) <= 0.00001))
      return 'Укажите долю упаковки для количества ' + String(qty).replace('.', ',') + '.';
  }
  if (atRegistration()) return '';
  for (var j = 0; j < codes.length; j++) {
    var p = markResults[markKey(it.order_product_id, codes[j])];
    if (!p || !p.until || p.until <= Date.now()) return 'Проверяем код ' + (j + 1) + ' из ' + codes.length + '…';
  }
  return '';
}
function blockingMarkMessage() {
  if (!state.data || !(state.data.fiscal && state.data.fiscal.strict_marking)) return '';
  var items = state.data.items || [];
  for (var i = 0; i < items.length; i++) {
    var msg = markStatus(items[i], Number(state.selectedQty[items[i].order_product_id] || 0));
    if (msg) return items[i].name + ' · ' + msg;
  }
  return '';
}
function scheduleMarkChecks(delay) {
  clearTimeout(markTimer);
  markTimer = setTimeout(nextMarkCheck, delay);
}
function nextMarkCheck() {
  if (markBusy || atRegistration() || !state.data || !isMarkingActive() || !(state.data.fiscal && state.data.fiscal.strict_marking) || !$modal.is(':visible')) return;
  var items = state.data.items || [], job, due, earliest = Infinity, now = Date.now();
  for (var i = 0; !job && i < items.length; i++) {
    var line = items[i].order_product_id;
    if (!Number(state.selectedQty[line]) || items[i].is_voucher || items[i].mark_requirement === 'unknown') continue;
    var codes = markCodes(line);
    for (var j = 0; j < codes.length && !job; j++) {
      var code = codes[j], key = markKey(line, code), known = markResults[key] || {};
      if (items[i].mark_gtin_issue || scanIdentityProblem(items[i], code) || known.error) continue;
      var candidate = {key:key, code:code, line:line};
      if (!markResults[key]) {
        job = candidate;
      } else {
        var next = known.until || known.nextAt || now;
        if (next <= now && (!due || next < due.at)) {
          candidate.at = next;
          due = candidate;
        } else if (next > now) {
          earliest = Math.min(earliest, next);
        }
      }
    }
  }
  job = job || due;
  if (!job) {
    if (isFinite(earliest)) scheduleMarkChecks(Math.max(1000, earliest - now + 50));
    return;
  }
  var generation = markGeneration, slot = markResults[job.key] || {started: now};
  if (slot.until && slot.until <= now) slot = {started: now};
  markResults[job.key] = slot;
  markBusy = true;
  refreshAllMarkBadges();
  updateSummary();
  $.ajax({url:MARK_ITEMS_URL, type:'POST', dataType:'json', timeout:45000,
    data:{payment_id:state.paymentId, operation:'check_mark', line:job.line, code:job.code}
  }).done(function(res) {
    if (generation !== markGeneration) return;
    if (!res || !res.success) slot.error = (res && res.error) || 'Проверка не выполнена.';
    else if (!res.pending) slot.until = Date.now() + Math.max(1, res.ttl) * 1000;
    else if (Date.now() - slot.started > 60000) slot.error = 'Эвотор обрабатывает запрос. Повторите проверку позже.';
    else slot.nextAt = Date.now() + 1500;
  }).fail(function() {
    if (generation === markGeneration) slot.error = 'Нет ответа. Повторите проверку.';
  }).always(function() {
    if (generation !== markGeneration) return;
    markBusy = false;
    refreshAllMarkBadges();
    updateSummary();
    scheduleMarkChecks(25);
  });
}
