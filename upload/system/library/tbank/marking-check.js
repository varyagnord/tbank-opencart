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
function markStatus(it, qty) {
  if (!state.data || !(state.data.fiscal && state.data.fiscal.strict_marking) || it.is_voucher || !qty) return '';
  if (it.mark_requirement === 'unknown') return 'Признак не определён. Уточните его в каталоге или настройках модуля.';
  var codes = markCodes(it.order_product_id), expected = Math.ceil(qty);
  for (var i = 0; i < codes.length; i++) {
    if (!/^[\x1d\x20-\x7e]{6,200}$/.test(codes[i])) return 'Проверьте длину и раскладку отсканированного кода.';
    var proof = markResults[markKey(it.order_product_id, codes[i])];
    if (proof && proof.error) return 'Код ' + (i + 1) + '. ' + proof.error;
  }
  if ((it.mark_requirement === 'required' || codes.length) && codes.length !== expected)
    return 'Нужно кодов: ' + expected + ' · отсканировано: ' + codes.length;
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
  var items = state.data.items || [], job, earliest = Infinity, now = Date.now();
  for (var i = 0; !job && i < items.length; i++) {
    var line = items[i].order_product_id;
    if (!Number(state.selectedQty[line]) || items[i].is_voucher || items[i].mark_requirement === 'unknown') continue;
    var codes = markCodes(line);
    for (var j = 0; j < codes.length && !job; j++) {
      var code = codes[j], key = markKey(line, code), known = markResults[key] || {};
      if (!/^[\x1d\x20-\x7e]{6,200}$/.test(code) || known.error) continue;
      if (known.until > now) earliest = Math.min(earliest, known.until);
      else job = {key:key, code:code, line:line};
    }
  }
  if (!job) {
    if (isFinite(earliest)) scheduleMarkChecks(Math.max(1000, earliest - now + 50));
    return;
  }
  var generation = markGeneration, slot = markResults[job.key] || {started: now};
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
  }).fail(function() {
    if (generation === markGeneration) slot.error = 'Нет ответа. Повторите проверку.';
  }).always(function() {
    if (generation !== markGeneration) return;
    markBusy = false;
    refreshAllMarkBadges();
    updateSummary();
    scheduleMarkChecks(slot.until || slot.error ? 25 : 1500);
  });
}
