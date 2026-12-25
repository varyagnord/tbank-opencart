(function installTbankHelp(entries) {
  if (window.TbankHelp) {
    window.TbankHelp.register(entries);
    return;
  }
  var helpEntries = {};
  function helpButton(id, control) {
    var entry = helpEntries[id];
    if (!entry) return $();
    var $button = $('<button type="button" class="tbank-help-btn" aria-expanded="false"><svg viewBox="0 0 12 12" width="11" height="11" aria-hidden="true"><path d="M4.1 4.15C4.1 2.95 5 2.15 6.05 2.15C7.15 2.15 7.95 2.9 7.95 3.9C7.95 4.8 7.4 5.3 6.6 5.75C6.1 6.05 5.95 6.4 5.95 7.1" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="6" cy="9.5" r="0.95" fill="currentColor"/></svg></button>')
      .attr({'data-help-id':id, 'aria-label':'Подсказка: ' + entry.title});
    if (control) $button.attr('data-control', control);
    var $card = $('<em class="tbank-help-card" role="tooltip"></em>').append(
      $('<strong class="tbank-help-title"></strong>').text(entry.title),
      $('<em class="tbank-help-body"></em>').text(entry.summary),
      $('<em class="tbank-help-cue"></em>').text('Кликните ? · варианты и кейсы'));
    return $('<em class="tbank-help-wrap"></em>').append($button, $card);
  }
  function register(data) {
    $.extend(helpEntries, data);
    $('[data-mark-help]').each(function() {
      $(this).replaceWith(helpButton(this.getAttribute('data-mark-help'), this.getAttribute('data-control')));
    });
  }
  window.TbankHelp = {button:helpButton, register:register};
  register(entries);
  var $helpPortal = $('<div id="tbank-help-portal" role="dialog" aria-modal="false"></div>').appendTo('body');
  var activeHelpBtn = null;
  var activeHelpEntry = null;
  var activeHelpTab = 'main';

  function readActiveValuesFromSelector(sel) {
    var vals = [];
    if (!sel) return vals;
    var parts = String(sel).split(',');
    for (var i = 0; i < parts.length; i++) {
      var part = $.trim(parts[i]);
      if (!part) continue;
      var $el;
      try {
        var $dialog = $(activeHelpBtn).closest('.modal');
        $el = ($dialog.length ? $dialog : $('#form-payment-tbank')).find(part);
      } catch (error) {
        continue;
      }
      if (!$el.length) continue;
      if ($el.is(':checkbox')) {
        vals.push($el.is(':checked') ? '1' : '0');
      } else {
        var v = $el.val();
        if ($el.is('#tb-mark-attr') && v && v !== '0') vals.push(/^\d+$/.test(v) ? 'attribute' : 'column');
        if (v !== undefined && v !== null) vals.push(String(v));
      }
    }
    return vals;
  }

  function fitHelpCard(wrap) {
    var card = wrap.querySelector('[role=tooltip]');
    if (!card || !card.offsetWidth) return;
    card.style.transform = '';
    var rect = card.getBoundingClientRect();
    var offset = Math.max(8 - rect.left, Math.min(0, document.documentElement.clientWidth - 8 - rect.right));
    if (offset) card.style.transform = 'translateX(' + offset + 'px)';
  }
  $(document).on('mouseenter focusin', '.tbank-help-wrap', function() { fitHelpCard(this); });
  $(window).on('resize', function() {
    $('.tbank-help-card:visible').each(function() { fitHelpCard(this.parentNode); });
  });

  function positionHelpPortal() {
    if (!activeHelpBtn || !$helpPortal.hasClass('is-open')) return;
    var rect = activeHelpBtn.getBoundingClientRect();
    var vw = window.innerWidth || document.documentElement.clientWidth;
    var vh = window.innerHeight || document.documentElement.clientHeight;
    var margin = 12;
    var gap = 8;
    var popW = $helpPortal.outerWidth() || 380;
    var popH = $helpPortal.outerHeight() || 220;

    var left = rect.left - 8;
    if (left + popW > vw - margin) left = vw - popW - margin;
    if (left < margin) left = margin;

    var spaceAbove = rect.top - margin;
    var spaceBelow = vh - rect.bottom - margin;
    var top = (spaceAbove >= popH + gap || spaceAbove > spaceBelow)
      ? (rect.top - popH - gap)
      : (rect.bottom + gap);
    if (top < margin) top = margin;
    if (top + popH > vh - margin) top = Math.max(margin, vh - popH - margin);

    $helpPortal.css({ top: Math.round(top) + 'px', left: Math.round(left) + 'px' });
  }

  function closeHelpPortal(restoreFocus) {
    var trigger = activeHelpBtn;
    if (activeHelpBtn) {
      $(activeHelpBtn).removeClass('is-pinned').attr('aria-expanded', 'false');
    }
    activeHelpBtn = null;
    activeHelpEntry = null;
    $helpPortal.removeClass('is-open').empty();
    $('body').removeClass('tbank-help-portal-open');
    if (restoreFocus && trigger && document.contains(trigger)) trigger.focus();
  }

  function renderHelpPortal() {
    if (!activeHelpEntry || !activeHelpBtn) return;
    var entry = activeHelpEntry;
    var opts = Array.isArray(entry.options) ? entry.options : [];
    var cases = Array.isArray(entry.cases) ? entry.cases : [];
    var showTabs = cases.length > 0 && (opts.length > 0 || !!entry.summary || !!entry.impact || !!entry.note);
    var activeVals = readActiveValuesFromSelector($(activeHelpBtn).attr('data-control') || '');

    $helpPortal.empty().attr('aria-label', entry.title || 'Подсказка');

    var $head = $('<div class="tbank-hp-head"></div>');
    $head.append($('<div class="tbank-hp-title"></div>').text(entry.title || 'Подсказка'));
    var $close = $('<button type="button" class="tbank-hp-close" aria-label="Закрыть подсказку">&times;</button>');
    $close.on('click', function(e) { e.preventDefault(); e.stopPropagation(); closeHelpPortal(true); });
    $head.append($close);
    $helpPortal.append($head);

    if (showTabs) {
      var $tabs = $('<div class="tbank-hp-tabs" role="tablist"></div>');
      var mainLabel = opts.length ? ('Варианты (' + opts.length + ')') : 'Описание';
      var $tMain = $('<button type="button" class="tbank-hp-tab" role="tab"></button>')
        .text(mainLabel)
        .attr('aria-selected', activeHelpTab === 'main' ? 'true' : 'false')
        .toggleClass('is-active', activeHelpTab === 'main')
        .on('click', function() { activeHelpTab = 'main'; renderHelpPortal(); $helpPortal.find('[aria-selected=true]').focus(); });
      var $tCases = $('<button type="button" class="tbank-hp-tab" role="tab"></button>')
        .text('Кейсы (' + cases.length + ')')
        .attr('aria-selected', activeHelpTab === 'cases' ? 'true' : 'false')
        .toggleClass('is-active', activeHelpTab === 'cases')
        .on('click', function() { activeHelpTab = 'cases'; renderHelpPortal(); $helpPortal.find('[aria-selected=true]').focus(); });
      $tabs.append($tMain, $tCases);
      $helpPortal.append($tabs);
    }

    var $body = $('<div class="tbank-hp-body"></div>');
    if (activeHelpTab === 'main' || !showTabs) {
      if (entry.summary) {
        $body.append($('<p class="tbank-hp-summary"></p>').text(entry.summary));
      }
      for (var i = 0; i < opts.length; i++) {
        var o = opts[i];
        var isAct = activeVals.indexOf(String(o.value)) !== -1;
        var $opt = $('<div class="tbank-hp-opt"></div>').toggleClass('is-active', isAct);
        var $oh = $('<div class="tbank-hp-opt-head"></div>');
        $oh.append($('<span class="tbank-hp-opt-label"></span>').text(o.label));
        if (isAct) {
          $oh.append($('<span class="tbank-hp-opt-active"></span>').text('выбрано'));
        }
        $opt.append($oh);
        $opt.append($('<p class="tbank-hp-opt-desc"></p>').text(o.description));
        $body.append($opt);
      }
      if (!showTabs && cases.length) {
        for (var j = 0; j < cases.length; j++) {
          var cs0 = cases[j];
          var $c0 = $('<div class="tbank-hp-case"></div>');
          $c0.append($('<div class="tbank-hp-case-title"></div>').text(cs0.title));
          $c0.append($('<p class="tbank-hp-case-text"></p>').text(cs0.text));
          $body.append($c0);
        }
      }
      if (entry.impact) {
        var $imp = $('<p class="tbank-hp-impact"></p>');
        $imp.append($('<strong></strong>').text('На что влияет: '));
        $imp.append(document.createTextNode(entry.impact));
        $body.append($imp);
      }
    } else {
      for (var k = 0; k < cases.length; k++) {
        var cs = cases[k];
        var $c = $('<div class="tbank-hp-case"></div>');
        $c.append($('<div class="tbank-hp-case-title"></div>').text(cs.title));
        $c.append($('<p class="tbank-hp-case-text"></p>').text(cs.text));
        $body.append($c);
      }
    }

    if (entry.note) {
      var $note = $('<div class="tbank-hp-note"></div>');
      if (entry.noteLabel) {
        $note.append($('<strong></strong>').text(entry.noteLabel + ': '));
      }
      $note.append(document.createTextNode(entry.note));
      $body.append($note);
    }

    $helpPortal.append($body);
    $helpPortal.addClass('is-open');
    $('body').addClass('tbank-help-portal-open');
    positionHelpPortal();
  }

  $(document).on('click', '.tbank-help-btn', function(e) {
    e.preventDefault();
    e.stopPropagation();
    if (activeHelpBtn === this) {
      closeHelpPortal();
      return;
    }
    var id = String($(this).attr('data-help-id') || '');
    var entry = helpEntries[id];
    if (!entry) return;
    if (activeHelpBtn) {
      $(activeHelpBtn).removeClass('is-pinned').attr('aria-expanded', 'false');
    }
    var $dialog = $(this).closest('.modal');
    $helpPortal.appendTo($dialog.length ? $dialog : 'body');
    activeHelpBtn = this;
    activeHelpEntry = entry;
    activeHelpTab = 'main';
    $(this).addClass('is-pinned').attr('aria-expanded', 'true');
    renderHelpPortal();
    $helpPortal.find('.tbank-hp-close').focus();
  });

  $(document).on('mousedown', function(e) {
    if (!activeHelpBtn) return;
    var target = e.target;
    if ($(target).closest('#tbank-help-portal, .tbank-help-btn').length) return;
    closeHelpPortal();
  });

  // Bootstrap also binds Escape on the enclosing receipt dialog. Close only the upper layer.
  document.addEventListener('keydown', function(e) {
    if (activeHelpBtn && (e.key === 'Escape' || e.keyCode === 27)) {
      e.preventDefault();
      e.stopPropagation();
      closeHelpPortal(true);
    }
  }, true);

  $(document).on('hide.bs.modal', '.modal', function() {
    if (activeHelpBtn && $.contains(this, activeHelpBtn)) closeHelpPortal();
    if ($.contains(this, $helpPortal[0])) $helpPortal.appendTo('body');
  });
  $(window).on('resize scroll', positionHelpPortal);
})(TBANK_HELP_DATA);
