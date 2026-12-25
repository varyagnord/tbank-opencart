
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
    var tabs = Array.prototype.slice.call(page.querySelectorAll('.acq-tabs a'));
    var active = page.querySelector('[name=active_section]');
    function show(tab) {
        tabs.forEach(function (item) {
            var selected = item === tab;
            item.tabIndex = selected ? 0 : -1;
            item.setAttribute('aria-selected', String(selected));
            item.parentNode.classList.toggle('active', selected);
            var pane = document.getElementById(item.getAttribute('aria-controls'));
            pane.hidden = !selected;
            if (selected) {
                active.value = pane.id.slice(4);
                page.querySelector('.acq-save').hidden = !pane.querySelector('fieldset');
            }
        });
    }
    tabs.forEach(function (tab, index) {
        tab.removeAttribute('data-toggle');
        tab.addEventListener('click', function (event) {
            event.preventDefault();
            show(tab);
        });
        tab.addEventListener('keydown', function (event) {
            var keys = {ArrowLeft:index-1, ArrowRight:index+1, Home:0, End:tabs.length-1};
            if (!Object.prototype.hasOwnProperty.call(keys, event.key)) return;
            event.preventDefault();
            var next = tabs[(keys[event.key]+tabs.length)%tabs.length];
            show(next);
            next.focus();
        });
        var pane = document.getElementById(tab.getAttribute('aria-controls'));
        pane.addEventListener('invalid', function () {
            var firstInvalid = page.querySelector('input:invalid, select:invalid, textarea:invalid');
            if (pane.contains(firstInvalid)) show(tab);
        }, true);
    });
    if (tabs.length) show(page.querySelector('.acq-tabs li.active a'));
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
