;(function () {
    var nav = document.querySelector('.acq-tabs');
    if (!nav) return;
    var form = nav.closest('form');
    var tabs = Array.prototype.slice.call(nav.querySelectorAll('a[aria-controls]'));
    var active = form.querySelector('[name=active_section]');
    var key = form.id + ':section';
    function pane(tab) { return document.getElementById(tab.getAttribute('aria-controls')); }
    function select(tab, remember) {
        tabs.forEach(function (item) {
            var selected = item === tab;
            var panel = pane(item);
            item.tabIndex = selected ? 0 : -1;
            item.setAttribute('aria-selected', String(selected));
            item.parentNode.classList.toggle('active', selected);
            panel.setAttribute('role','tabpanel');
            panel.setAttribute('aria-labelledby',item.id);
            panel.classList.toggle('active',selected);
            panel.hidden = !selected;
            if (selected && active) {
                active.value = panel.id.slice(4);
                form.closest('.acq-page').querySelector('.acq-save').hidden = !panel.querySelector('fieldset');
            }
        });
        if (remember) {
            var hash = tab.getAttribute('href');
            try { sessionStorage.setItem(key,hash); } catch (ignore) {}
            try { history.replaceState(null,'',hash); } catch (ignore) {}
        }
    }
    function open(tab) {
        if (!active && window.jQuery && jQuery.fn.tab) jQuery(tab).tab('show');
        select(tab,true);
    }
    tabs.forEach(function (tab,index) {
        if (active) tab.removeAttribute('data-toggle');
        tab.addEventListener('click',function (event) {
            event.preventDefault();
            event.stopPropagation();
            open(tab);
        });
        tab.addEventListener('keydown', function (event) {
            var keys = {ArrowLeft:index-1, ArrowRight:index+1, Home:0, End:tabs.length-1};
            if (!Object.prototype.hasOwnProperty.call(keys,event.key)) return;
            event.preventDefault();
            var next = tabs[(keys[event.key]+tabs.length)%tabs.length];
            open(next);
            next.focus();
        });
        pane(tab).addEventListener('invalid',function () {
            if (pane(tab).contains(form.querySelector('input:invalid, select:invalid, textarea:invalid'))) open(tab);
        },true);
    });
    if (window.jQuery) jQuery(nav).on('shown.bs.tab','a',function () { select(this,true); });
    var initial = nav.querySelector('li.active a');
    var wanted = window.location.hash;
    if (!wanted) {
        try { wanted = sessionStorage.getItem(key); } catch (ignore) {}
    }
    if (!form.querySelector('[aria-invalid=true]') && !form.hasAttribute('data-section-fixed')) {
        tabs.forEach(function (item) { if (item.getAttribute('href') === wanted) initial = item; });
    }
    select(initial,false);
    var root=form.closest('.acq-page');
    if (!root) return;
    Array.prototype.forEach.call(root.querySelectorAll('[data-focus-field]'),function (link,index) {
        var input=form.elements.namedItem(link.getAttribute('data-focus-field'));
        var tab=document.getElementById('acq-link-'+link.hash.slice(5));
        if (!input || !tab) return;
        link.id='acq-error-'+index;
        input.setAttribute('aria-invalid','true');
        input.setAttribute('aria-describedby',link.id);
        tab.classList.add('acq-invalid-tab');
        link.addEventListener('click',function (event) {
            event.preventDefault();
            open(tab);
            var field=form.elements.namedItem(link.getAttribute('data-focus-field'));
            var row=field.closest('.acq-field');
            if (row) row.hidden=false;
            var details=field.closest('details');
            if (details) details.open=true;
            field.focus();
            field.scrollIntoView({block:'center'});
        });
    });
})();
