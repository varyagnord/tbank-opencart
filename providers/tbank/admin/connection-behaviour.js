  // Copy Webhook / Cron URLs
  $('.js-tbank-copy').on('click', function() {
    var $input = $($(this).data('target'));
    if (!$input.length) return;
    var $btn = $(this);
    var markCopied = function() {
      var orig = $btn.html();
      $btn.text('Скопировано');
      setTimeout(function() { $btn.html(orig); }, 1500);
    };
    var fallbackCopy = function() {
      $input[0].select();
      try { document.execCommand('copy'); markCopied(); } catch (e) {}
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText($input.val()).then(markCopied, fallbackCopy);
    } else {
      fallbackCopy();
    }
  });

  // Completely silent background check & auto-renewal on settings open:
  // Shows NOTHING when healthy; reveals emergency manual upload + error toast ONLY on failure.
  var isControllerCurrent = {{ (tbank_view_version|default(0) == required_view_version) ? 'true' : 'false' }};
  var certNeedsAutoRefresh = {{ cert_info.needs_auto_refresh ? 'true' : 'false' }};
  $(document).ready(function() {
    if (isControllerCurrent && certNeedsAutoRefresh) {
      $.ajax({
        url: URL_ENSURE_CERTS,
        type: 'POST',
        data: {},
        dataType: 'json',
        timeout: 25000
      }).done(function(res) {
        if (res && res.success) {
          hideCertProblem();
        } else {
          var err = (res && res.error) ? res.error : 'Сервер не смог загрузить сертификаты Минцифры автоматически.';
          showCertProblem(err);
        }
      }).fail(function(xhr, textStatus, errorThrown) {
        showCertProblem(describeAjaxFailure(xhr, textStatus, errorThrown));
      });
    }
  });

  // Retry auto-download inside emergency fallback panel
  $('#btn-tbank-update-certs').on('click', function() {
    var $btn = $(this).prop('disabled', true);
    $.ajax({
      url: URL_UPDATE_CERTS,
      type: 'POST',
      data: {},
      dataType: 'json',
      timeout: 25000
    }).done(function(res) {
      $btn.prop('disabled', false);
      if (res && res.success) {
        hideCertProblem();
      } else {
        var err = (res && res.error) ? res.error : 'Неизвестная ошибка обновления сертификатов.';
        showCertProblem(err);
      }
    }).fail(function(xhr, textStatus, errorThrown) {
      $btn.prop('disabled', false);
      showCertProblem(describeAjaxFailure(xhr, textStatus, errorThrown));
    });
  });

  // Emergency manual certificate file upload (.pem / .crt / .cer)
  $('#btn-tbank-upload-cert').on('click', function() {
    var input = document.getElementById('input-tbank-cert-upload');
    if (!input || !input.files || input.files.length === 0) {
      showToast('warning', 'Файлы не выбраны', 'Выберите один или два файла сертификатов (.pem, .crt, .cer).');
      return;
    }
    var formData = new FormData();
    for (var i = 0; i < input.files.length; i++) {
      formData.append('certificate_files[]', input.files[i]);
    }
    var $btn = $(this).prop('disabled', true);
    $.ajax({
      url: URL_UPLOAD_CERT,
      type: 'POST',
      data: formData,
      processData: false,
      contentType: false,
      dataType: 'json',
      timeout: 25000,
      success: function(res) {
        $btn.prop('disabled', false);
        if (res && res.success) {
          input.value = '';
          hideCertProblem();
        } else {
          var err = (res && res.error) ? res.error : 'Не удалось сохранить сертификат.';
          showCertProblem(err);
        }
      },
      error: function(xhr, textStatus, errorThrown) {
        $btn.prop('disabled', false);
        showCertProblem(describeAjaxFailure(xhr, textStatus, errorThrown));
      }
    });
  });

  // Test API & TLS connectivity on explicit click
  $('#btn-tbank-test-api').on('click', function() {
    var $btn = $(this).prop('disabled', true);
    showDiagMessage('info', 'Проверка подключения к API Т-Банк...');
    $.ajax({
      url: URL_TEST_CONNECTION,
      type: 'POST',
      data: $('#form-payment-tbank').serialize(),
      dataType: 'json',
      timeout: 25000
    }).done(function(res) {
      $btn.prop('disabled', false);
      if (!res || typeof res !== 'object') {
        showDiagMessage('danger', 'Ошибка проверки подключения: сервер вернул пустой или некорректный ответ.');
        return;
      }
      if (res.configuration_error) {
        showDiagMessage('warning', res.configuration_error);
        return;
      }

      var apiOk = (res.api_reachable === true) && (res.json_valid !== false);
      var authStatus = res.auth_status || (res.auth_ok ? 'verified' : 'failed');
      var lines = [];

      // 1. API availability, TLS & JSON response validity
      if (apiOk) {
        lines.push('1) Доступность API и TLS: ОК (JSON · HTTP ' + (res.auth_http_code || res.http_code || 200) + ' · ' + (res.latency_ms || 0) + ' мс · ' + (res.http_transport === 'curl' ? 'cURL · ' : (res.http_transport === 'stream' ? 'PHP HTTPS Stream · ' : '')) + (res.endpoint || '') + ')');
      } else if (res.tls_ok && res.json_valid === false) {
        lines.push('1) Доступность API: ОШИБКА — сервер вернул не-JSON (вероятно HTML/WAF, HTTP ' + (res.auth_http_code || res.http_code || 0) + ')');
      } else {
        lines.push('1) Доступность API и TLS: ОШИБКА — ' + (res.curl_error || res.auth_error || 'нет ответа API'));
      }

      // 2. Signature & credentials verification
      if (authStatus === 'verified') {
        lines.push('2) Подпись SHA-256 и терминал: ОК (подтверждено банком)');
      } else if (authStatus === 'skipped') {
        lines.push('2) Подпись SHA-256: не проверялась (' + (res.auth_error || 'укажите TerminalKey и Пароль терминала') + ')');
      } else if (authStatus === 'unverified') {
        lines.push('2) Подпись SHA-256 и терминал: НЕ ПОДТВЕРЖДЕНО — ' + (res.auth_error || 'неизвестный ответ API'));
      } else {
        lines.push('2) Подпись SHA-256 и терминал: ОШИБКА — ' + (res.auth_error || 'проверьте TerminalKey и Пароль терминала'));
      }

      // 3. Test operation GetState(PaymentId=0) result (kept separate from auth status so code 325/6/8 is never misread)
      if (res.operation_error_code && res.operation_error_code !== '0') {
        var opDetail = 'ErrorCode ' + res.operation_error_code + (res.operation_message ? (' (' + res.operation_message + ')') : '');
        lines.push('3) Тестовая операция GetState(0): ' + opDetail + (authStatus === 'verified' ? ' — ожидаемо для несуществующего платежа, авторизация прошла' : ''));
      } else if (res.operation_note) {
        lines.push('3) Тестовая операция GetState(0): ' + res.operation_note);
      }

      if (typeof res.mincifry_ready !== 'undefined') {
        lines.push('Сертификаты Минцифры: ' + (res.mincifry_ready ? 'готовы' : 'требуют обновления'));
      }

      if (res.ok && apiOk && authStatus === 'verified') {
        showDiagMessage('success', lines.join(' | '));
      } else if (apiOk && (authStatus === 'skipped' || authStatus === 'failed' || authStatus === 'unverified')) {
        showDiagMessage('warning', lines.join(' | '));
      } else {
        var errMsg = res.auth_error || res.curl_error || 'Проверьте URL API, доступность сервера и сертификаты Минцифры.';
        showDiagMessage('danger', lines.join(' | '));
        if (/ssl|cert|cafile|issuer|tls/i.test(errMsg)) {
          showCertProblem(errMsg);
        } else {
          showToast('danger', 'Ошибка подключения к Т-Банк API', errMsg);
        }
      }
    }).fail(function(xhr, textStatus, errorThrown) {
      $btn.prop('disabled', false);
      var detail = describeAjaxFailure(xhr, textStatus, errorThrown);
      showDiagMessage('danger', 'Ошибка проверки подключения: ' + detail);
      showToast('danger', 'Ошибка запроса проверки API', detail);
    });
  });
