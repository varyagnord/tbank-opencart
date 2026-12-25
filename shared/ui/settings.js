/** Keep native POST for installations without AJAX. Only explicit Apply uses JSON. */
function bindAcquiringSettings($, form, options) {
    var $form = $(form);
    var busy = false;
    function unlock() {
        busy = false;
        $form.removeAttr('aria-busy');
    }
    function problem(response, fallback) {
        var list = response && Array.isArray(response.errors) ? response.errors : [];
        options.error(list.join(' ') || fallback || 'Сервер не подтвердил сохранение настроек.');
    }
    $form.on('submit', function (event) {
        if (busy) {
            event.preventDefault();
            return;
        }
        if (event.isDefaultPrevented()) return;
        busy = true;
        $form.attr('aria-busy', 'true');
        // Keep the submitter enabled so its command reaches OpenCart.
        setTimeout(function () { if (event.isDefaultPrevented()) unlock(); }, 0);
    });
    $(window).on('pageshow', function (event) {
        if (event.originalEvent && event.originalEvent.persisted) unlock();
    });
    if (!options.apply) return;
    $(options.apply).on('click', function () {
        if (busy || (form.reportValidity && !form.reportValidity())) return;
        var $button = $(this);
        var payload = $form.serializeArray().filter(function (field) { return field.name !== 'apply'; });
        payload.push({name:'apply', value:'inline'});
        var $locked = $(form.elements).filter(':enabled').add($(options.extra).filter(':enabled')).add($button);
        busy = true;
        $form.attr('aria-busy', 'true');
        $locked.prop('disabled', true);
        $.ajax({url:form.action, type:'POST', data:payload, dataType:'json', timeout:25000})
            .always(function () {
                unlock();
                $locked.prop('disabled', false);
                $button.focus();
            })
            .done(function (result) {
                if (!result || !result.success || !result.settings) {
                    problem(result);
                    return;
                }
                options.saved(result);
            })
            .fail(function (xhr, status) {
                problem(xhr.responseJSON, status === 'timeout'
                    ? 'Ответ не получен. Перед повтором обновите страницу и проверьте настройки.'
                    : 'Не удалось подтвердить сохранение. Проверьте сессию и обновите страницу.');
            });
    });
}

function updateAcquiringFields($, $form, saved) {
    $form.find(':input[name]').not('button, :password, :file').each(function () {
        var match = this.name.match(/^([^\[]+)\[([^\]]*)\]$/);
        var key = match ? match[1] : this.name;
        if (!Object.prototype.hasOwnProperty.call(saved,key)) return;
        var value = saved[key];
        if (match && match[2]) value = value && value[match[2]];
        if (this.type === 'checkbox' || this.type === 'radio') {
            this.checked = Array.isArray(value)
                ? $.inArray(this.value, $.map(value,function (item) { return String(item); })) !== -1
                : this.value === String(value);
        } else {
            var next = String(value == null ? '' : value);
            if (this.tagName !== 'SELECT' || $(this).find('option').filter(function () { return this.value === next; }).length) {
                $(this).val(next);
            }
        }
    });
}
