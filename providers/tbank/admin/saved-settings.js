  function applySavedSettings($form, res) {
    var saved = res.settings;
    if (res.activation_label) $('#tbank-activation-label').text(res.activation_label);
    updateAcquiringFields($, $form, saved);
    $form.find('input[name="payment_tbank_secret_key"]').val('').attr(
      'placeholder', res.has_secret_saved ? '•••••••• (сохранён, оставьте пустым)' : ''
    );
    if (saved.payment_tbank_environment === 'production_tinkoff') {
      $('#input-tbank-environment, label[for="input-tbank-environment"]').remove();
    }
    if (saved.payment_tbank_cron_token) {
      var $cron = $('#input-tbank-cron-url');
      var url = String($cron.val() || '').replace(/([?&]key=)[^&]*/, function(_, prefix) {
        return prefix + encodeURIComponent(saved.payment_tbank_cron_token);
      });
      $cron.val(url);
      $('#tbank-cron-example').text('*/10 * * * * curl -fsS "' + url + '" > /dev/null 2>&1');
    }
    $('#tbank-environment-error').remove();
    $('#input-tbank-terminal-key, #input-tbank-environment, #input-tbank-ssl-mode').trigger('change');
    syncFiscalFieldsState();
    syncPayTypeFieldsState();
    syncChannelsAndLimitsWarnings();
    syncFlowModeState();
    syncAmountState();
  }
