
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
        if (wait) { e.preventDefault(); if (info) say('Дождитесь окончания поиска.','busy'); return; }
        if (e.defaultPrevented || !e.submitter || !bar.contains(e.submitter)) return;
        e.submitter.classList.add('acq-pending');
        e.submitter.setAttribute('aria-busy','true');
    }, true);
    if (!lookup || !key || !window.jQuery) return;
    var spec = JSON.parse(key.dataset.discovery || 'null');
    if (!spec) return;
    var client=form.elements[spec.company], outlet=form.elements[spec.outlet];
    if (!client || !outlet) return;
    var original=[client.value,outlet.value], revision=0, timer, request;
    var info=document.createElement('p');
    info.className='acq-discovery';
    info.setAttribute('role','status');
    key.parentNode.appendChild(info);
    var hint=form.querySelector('[data-connection-hint]');
    var pair=form.querySelector('.acq-check strong');
    function say(text,kind) {
        info.textContent=text;
        info.dataset.state=kind || '';
        if (hint) hint.hidden=!!text;
        if (pair) pair.textContent=client.value && outlet.value ? 'Выбрано' : 'Не выбрано';
    }
    function show(field,on) { field.closest('.acq-field').hidden=!on; }
    function field(old,items,title,value) {
        var next=document.createElement(items?'select':'input');
        next.id=old.id; next.name=old.name; next.className=old.className;
        if (items) {
            next.add(new Option(title,''));
            Object.keys(items).forEach(function (id) { next.add(new Option(items[id],id)); });
        } else next.autocomplete='off';
        next.value=value || '';
        var label=old.closest('.acq-field').querySelector('label');
        if (label) {
            if (!label.dataset.original) label.dataset.original=label.textContent;
            label.textContent=items ? (old===client?'Компания':'Торговая точка') : label.dataset.original;
        }
        old.parentNode.replaceChild(next,old);
        show(next,false);
        return next;
    }
    function cancel() {
        revision++;
        clearTimeout(timer);
        wait=false;
        if (request && request.abort) request.abort();
        request=null;
        lookup.disabled=false;
        key.removeAttribute('aria-busy');
    }
    function resetPair(values) {
        client=field(client,null,'',values[0]);
        outlet=field(outlet,null,'',values[1]);
    }
    function failed(message) {
        if (client.tagName==='INPUT' && !client.value) show(client,true);
        else show(outlet,true);
        say(message,'error');
    }
    function search() {
        cancel();
        if (!key.disabled && !key.value.trim() && key.dataset.saved!=='1') {
            say('Сначала вставьте ключ API.','error'); key.focus(); return;
        }
        var id=client.value.trim();
        if (id && !/^[a-z0-9]{9}$/i.test(id)) {
            show(client,true); say('Проверьте код клиента. В нём должно быть девять букв и цифр.','error'); return;
        }
        var data={command:'discover',lookup:'inline',api_key:key.value}, stamp=revision;
        data[client.name]=id;
        wait=true; lookup.disabled=true;
        key.setAttribute('aria-busy','true');
        say(id?'Ищем торговые точки…':'Ищем компанию и торговую точку…','busy');
        request=window.jQuery.ajax({url:form.action,type:'POST',data:data,dataType:'json',timeout:25000})
          .done(function (result) {
            if (stamp!==revision || key.value!==data.api_key || client.value.trim()!==id) return;
            if (result && result.companies && Object.keys(result.companies).length) {
                client=field(client,result.companies,'Выберите компанию','');
                client.setAttribute('aria-label','Компания');
                show(client,true);
                say('Выберите компанию. Затем мы найдём её торговые точки.');
                return;
            }
            if (result && result.client) client.value=result.client;
            if (!result || !result.items || !Object.keys(result.items).length) {
                failed(result && result.error || 'Проверьте доступ ключа и повторите поиск.'); return;
            }
            var ids=Object.keys(result.items), one=ids.length===1;
            outlet=field(outlet,result.items,'Выберите торговую точку',one?ids[0]:'');
            show(outlet,!one);
            if (!one) say('Выберите торговую точку для приёма платежей.');
            else say('Точка выбрана. '+result.items[ids[0]]+'. Нажмите «Применить».','ok');
        }).fail(function () {
            if (stamp===revision) failed('Нет ответа от банка. Повторите поиск.');
        }).always(function () {
            if (stamp!==revision) return;
            wait=false; lookup.disabled=false; key.removeAttribute('aria-busy');
        });
    }
    function schedule() {
        var stamp=revision;
        wait=true;
        timer=setTimeout(function () { if (stamp===revision) search(); },350);
    }
    show(client,client.hasAttribute('aria-invalid'));
    show(outlet,outlet.hasAttribute('aria-invalid'));
    key.addEventListener('input',function () {
        cancel();
        var value=key.value.trim();
        resetPair(value?[]:original);
        say('');
        if (!value) return;
        if (/^(Bearer +)?[\w-]+\.[\w-]+\.[\w-]+$/i.test(value)) schedule();
        else say('Вставьте JWT целиком, включая оба разделителя.','error');
    });
    form.addEventListener('input',function (e) {
        if (e.target!==client || client.tagName!=='INPUT') return;
        cancel(); outlet=field(outlet,null,'','');
        if (/^[a-z0-9]{9}$/i.test(client.value.trim())) schedule();
        else say('Введите код клиента из девяти символов.');
    });
    form.addEventListener('change',function (e) {
        if (e.target===client && client.tagName==='SELECT') {
            cancel(); outlet=field(outlet,null,'','');
            if (client.value) search(); else say('Выберите компанию.');
        } else if (e.target===outlet) {
            say(outlet.value?'Точка выбрана. Нажмите «Применить».':'Выберите торговую точку.',outlet.value?'ok':'');
        }
    });
    lookup.addEventListener('click',function (e) {
        e.preventDefault();
        if (form.getAttribute('aria-busy')==='true') return;
        if (client.closest('.acq-field').hidden || client.tagName==='SELECT') resetPair([]);
        else outlet=field(outlet,null,'','');
        search();
    });
})();
