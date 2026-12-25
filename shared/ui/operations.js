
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
    var fiscal = page.querySelector('#acq-fiscal');
    var zone = page.querySelector('#acq-timezone');
    if (fiscal && zone) {
        function updateZone() {
            zone.parentNode.hidden = fiscal.value === 'bank';
        }
        fiscal.addEventListener('change', updateZone);
        updateZone();
    }
})();
