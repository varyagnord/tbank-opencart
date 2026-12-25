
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
