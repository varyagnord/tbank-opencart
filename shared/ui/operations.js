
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
        document.querySelector('.acq-vault button[type=submit]').textContent = operation.options[operation.selectedIndex].text;
    }
    operation.addEventListener('change', update);
    provider.addEventListener('change', update);
    update();
})();
