  // Clear logs (inline 2-step confirmation — zero window.confirm)
  var clearLogsTimer = null;
  function renderLogs(logs) {
    var $rows = $('#@code@-log-rows').empty();
    if (!logs.length) {
      $rows.append($('<tr/>').append($('<td/>', {
        colspan: 4, 'class': 'text-center text-muted', style: 'padding:20px;'
      }).text('Журнал отладки пуст.')));
      return;
    }
    $.each(logs, function(_, log) {
      $rows.append($('<tr/>').append(
        $('<td/>', {'class': '@code@-mono', style: 'white-space:nowrap;'}).text(log.date_added || ''),
        $('<td/>').append($('<strong/>').text(log.level || '')),
        $('<td/>').append($('<code/>', {'class': '@code@-mono'}).text(log.method || '')),
        $('<td/>').append($('<pre/>', {style: 'max-height:110px;overflow:auto;margin:0;font-size:11px;'}).text(log.payload || ''))
      ));
    });
  }

  $('#btn-@code@-clear-logs').on('click', function() {
    var $btn = $(this);
    if (!$btn.data('@code@-armed')) {
      $btn.data('@code@-orig-html', $btn.html());
      $btn.data('@code@-armed', true).removeClass('btn-default').addClass('btn-danger')
        .html('<i class="fa fa-exclamation-triangle"></i> Подтвердить очистку');
      clearTimeout(clearLogsTimer);
      clearLogsTimer = setTimeout(function() {
        $btn.data('@code@-armed', false).removeClass('btn-danger').addClass('btn-default')
          .html($btn.data('@code@-orig-html') || 'Очистить журнал');
      }, 5000);
      return;
    }
    clearTimeout(clearLogsTimer);
    $btn.data('@code@-armed', false).prop('disabled', true).text('Очистка...');
    $.ajax({
      url: URL_CLEAR_LOGS,
      type: 'POST',
      data: {},
      dataType: 'json',
      timeout: 15000
    }).done(function(res) {
      if (res && Array.isArray(res.logs)) {
        renderLogs(res.logs);
      }
      if (res && res.success) {
        showToast('success', 'Журнал очищен', '');
      } else {
        showToast('danger', 'Не удалось очистить журнал', (res && res.error) || 'Сервер не подтвердил очистку.');
      }
    }).fail(function(xhr, textStatus, errorThrown) {
      showToast('danger', 'Не удалось очистить журнал', describeAjaxFailure(xhr, textStatus, errorThrown));
    }).always(function() {
      $btn.prop('disabled', false).removeClass('btn-danger').addClass('btn-default')
        .html($btn.data('@code@-orig-html') || 'Очистить журнал');
    });
  });
