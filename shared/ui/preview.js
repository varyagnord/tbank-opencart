(function () {
  var root = document.currentScript && document.currentScript.parentNode;
  if (!root || !root.matches('.acq-preview')) root = document.querySelector('.acq-preview:not([data-ready])');
  if (!root || root.dataset.ready) return;
  root.dataset.ready = '1';
  var button = root.querySelector('button'), result = root.querySelector('[aria-live]');
  button.onclick = function () {
    button.disabled = true;
    result.textContent = 'Проверяем…';
    fetch(button.dataset.url, {method: 'POST', credentials: 'same-origin', redirect: 'error'})
      .then(function (res) { if (!res.ok) throw Error(); return res.text(); })
      .then(function (html) {
        var node = new DOMParser().parseFromString(html, 'text/html').querySelector('.acq-result');
        if (!node) throw Error();
        result.textContent = node.textContent;
      })
      .catch(function () { result.textContent = 'Обновите заказ и проверьте способ оплаты.'; })
      .then(function () { button.disabled = false; });
  };
})();
