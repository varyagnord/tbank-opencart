
;(function () {
    var page = document.querySelector('.acq-page');
    if (!page) return;
    var box = page.querySelector('.acq-selection');
    if (box) {
        box.addEventListener('input', function () {
            var total = 0;
            Array.prototype.forEach.call(box.querySelectorAll('[data-price]'), function (field) {
                if (field.checkValidity()) total += Number(field.getAttribute('data-price')) * Number(field.value);
            });
            box.querySelector('[data-selected]').textContent = (total / 100).toLocaleString('ru-RU', {minimumFractionDigits:2}) + ' ₽';
        });
    }
    function matches(rules) {
        return Object.keys(rules).every(function (key) {
            var control = document.getElementById('acq-' + key);
            return control && rules[key].indexOf(control.value) !== -1;
        });
    }
    Array.prototype.forEach.call(page.querySelectorAll('[data-choices]'), function (field) {
        var rules = JSON.parse(field.getAttribute('data-choices'));
        var select = field.querySelector('select');
        function refreshChoices() {
            Array.prototype.forEach.call(select.options, function (option) {
                option.disabled = !!rules[option.value] && !matches(rules[option.value]);
            });
            var invalid = select.selectedIndex >= 0 && select.options[select.selectedIndex].disabled;
            select.setCustomValidity(invalid ? 'Выберите доступный вариант' : '');
        }
        page.addEventListener('change', refreshChoices);
        refreshChoices();
    });
    Array.prototype.forEach.call(page.querySelectorAll('[data-when]'), function (field) {
        var rules = JSON.parse(field.getAttribute('data-when'));
        function refresh() {
            field.hidden = !matches(rules);
        }
        page.addEventListener('change', refresh);
        refresh();
    });
})();

;(function () {
    var day = document.querySelector('.acq-day input');
    if (day && day.type === 'date') {
        var dateText = function () {
            day.nextElementSibling.textContent = day.value ? day.value.split('-').reverse().join('.') : '';
        };
        day.addEventListener('input',dateText);
        dateText();
    }
    var box = document.querySelector('.acq-selection');
    if (!box) return;
    function updateScans() {
        var seen = Object.create(null);
        Array.prototype.forEach.call(box.querySelectorAll('.acq-scan'),function (block) {
            var raw = block.querySelector('textarea').value.replace(/[\r\n]+$/,'');
            var codes = raw ? raw.split(/\r?\n/) : [];
            var status = block.querySelector('small');
            var quantity = Number(block.previousElementSibling.querySelector('input').value);
            var issue = '';
            codes.forEach(function (value) {
                var code = value.replace(/^(?:\]d2)?\x1d?/,'').replace(/^(01\d{14})\x1d21/,'$121');
                var identity = code.split('\x1d')[0];
                if (seen[identity]) issue = 'Повтор кода';
                else if (code.slice(2,16) !== block.dataset.gtin) issue = 'Сверьте GTIN товара';
                else if (code.indexOf('\x1d') < 0) issue = 'Проверьте разделитель GS';
                seen[identity] = true;
            });
            if (issue || codes.length > quantity) status.setAttribute('data-issue','1');
            else status.removeAttribute('data-issue');
            status.textContent = issue || ('Отсканировано ' + codes.length + ' из ' + quantity);
        });
    }
    box.addEventListener('input',updateScans);
    updateScans();
})();

;(function () {
    var form = document.getElementById('acq-box');
    if (!form) return;
    var operation = document.getElementById('box_operation');
    var provider = document.getElementById('box_provider');
    function update() {
        var mode = operation.value === 'create' ? 'create-' + provider.value : operation.value;
        document.querySelectorAll('.acq-vault [data-box]').forEach(function (row) {
            var modes = row.getAttribute('data-box');
            var show = !modes || modes.split(' ').indexOf(mode) >= 0;
            if (row.contains(operation) && operation.options.length === 1) { row.style.display = 'none'; return; }
            row.style.display = show ? '' : 'none';
            row.querySelector('input,select').disabled = !show;
        });
        document.getElementById('box_password').value = '';
        document.querySelector('.acq-vault button[form=acq-box]').textContent = operation.options[operation.selectedIndex].text;
    }
    operation.addEventListener('change', update);
    provider.addEventListener('change', update);
    update();
})();

;(function () {
    var bar = document.querySelector('.acq-toolbar');
    if (!bar) return;
    var form = bar.querySelector('button').form;
    var key = form.elements.api_key;
    var lookup = form.querySelector('button[value="discover"]');
    var wait = false;
    function reset() {
        wait = false;
        bar.querySelectorAll('button[value]').forEach(function (b) {
            b.classList.remove('acq-pending');
            b.removeAttribute('aria-busy');
        });
    }
    window.addEventListener('pageshow', reset);
    form.addEventListener('submit', function (e) {
        if (wait) { e.preventDefault(); return; }
        if (e.defaultPrevented || !e.submitter || !bar.contains(e.submitter)) return;
        e.submitter.classList.add('acq-pending');
        e.submitter.setAttribute('aria-busy','true');
    }, true);
    if (!lookup || !key || !window.jQuery) return;
    var info = document.createElement('p');
    info.setAttribute('role','status');
    lookup.parentNode.appendChild(info);
    lookup.addEventListener('click',function (e) {
        e.preventDefault();
        if (wait || form.getAttribute('aria-busy') === 'true') return;
        var client = form.querySelector('[name$="_client_code"]');
        var outlet = form.querySelector('[name$="_retailer"]');
        if (!client || !outlet) return;
        if (!key.disabled && !key.value.trim() && key.dataset.saved !== '1') {
            info.textContent = 'Сначала вставьте ключ API.'; key.focus(); return;
        }
        if (client.value.trim() && !/^[a-z0-9]{9}$/i.test(client.value.trim())) {
            info.textContent = 'Введите код клиента из девяти букв и цифр.'; client.focus(); return;
        }
        var data = {command:'discover',lookup:'inline',api_key:key.value};
        data[client.name] = client.value;
        wait = true;
        lookup.disabled = true;
        info.textContent = 'Ищем торговые точки…';
        window.jQuery.ajax({url:form.action,type:'POST',data:data,dataType:'json',timeout:25000})
          .done(function (result) {
            if (key.value !== data.api_key || client.value !== data[client.name]) {
                info.textContent = 'Реквизиты изменились. Повторите поиск.'; return;
            }
            if (result && result.companies) {
                var picker = document.createElement('select');
                picker.id=client.id; picker.name=client.name; picker.className=client.className;
                picker.add(new Option('Выберите компанию',''));
                Object.keys(result.companies).forEach(function (id) {
                    picker.add(new Option(result.companies[id],id));
                });
                client.parentNode.replaceChild(picker,client);
                picker.addEventListener('change',function () {
                    var current=form.querySelector('[name$="_retailer"]');
                    if (current) {
                        if (current.tagName==='SELECT') current.options.length=1;
                        current.value='';
                    }
                    if (picker.value) lookup.click();
                });
                info.textContent='Выберите компанию, чтобы найти её торговые точки.';
                picker.focus();
                return;
            }
            if (!result || !result.items) {
                info.textContent = result && result.error || 'Проверьте ключ и код клиента.'; return;
            }
            if (result.client) client.value=result.client;
            var select = document.createElement('select');
            select.id = outlet.id; select.name = outlet.name; select.className = outlet.className;
            select.add(new Option('Выберите торговую точку',''));
            Object.keys(result.items).forEach(function (id) {
                select.add(new Option(result.items[id],id,false,id===outlet.value));
            });
            if (select.length===2 && (!outlet.value || outlet.value===select.options[1].value)) select.selectedIndex=1;
            outlet.parentNode.replaceChild(select,outlet);
            info.textContent = select.value ? 'Точка выбрана. Нажмите «Применить».' : 'Выберите точку и нажмите «Применить».';
            select.focus();
          }).fail(function () { info.textContent = 'Нет ответа. Проверьте подключение и повторите поиск.'; })
          .always(function () { lookup.disabled=false; wait=false; });
    });
})();
