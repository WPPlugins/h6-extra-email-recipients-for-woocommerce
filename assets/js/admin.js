/**
 * H6 Extra Email Recipients - settings screen.
 *
 * Every control is a plain form input with the name the settings sanitiser reads,
 * so saving works without this script. This adds the tabs, adding and reordering
 * staff rules, and live summaries on top.
 */
(function ($) {
  'use strict';

  var S = window.H6EER || {};
  var t = S.i18n || {};
  var dirty = false;
  var counter = 0;

  function fmt(str) {
    var args = Array.prototype.slice.call(arguments, 1);
    var i = 0;
    return String(str || '').replace(/%(\d+\$)?[sd]/g, function (m, pos) {
      return pos ? args[parseInt(pos, 10) - 1] : args[i++];
    });
  }

  /* ------------------------------------------------------------------ tabs */

  function activateTab(key, focus) {
    var $tab = $('#h6eer-tab-' + key);
    if (!$tab.length) { return; }
    $('.h6eer-tab').removeClass('is-active').attr({ 'aria-selected': 'false', tabindex: '-1' });
    $tab.addClass('is-active').attr({ 'aria-selected': 'true', tabindex: '0' });
    $('.h6eer-tab-panel').prop('hidden', true);
    $('#h6eer-panel-' + key).prop('hidden', false);
    try { sessionStorage.setItem('h6eerTab', key); } catch (e) {}
    if (focus) { $tab.trigger('focus'); }
  }

  function initialTab() {
    var hash = (window.location.hash || '').replace('#', '');
    if (hash && $('#h6eer-tab-' + hash).length) { return hash; }
    var params = new URLSearchParams(window.location.search);
    if (params.get('h6eer_tab') && $('#h6eer-tab-' + params.get('h6eer_tab')).length) { return params.get('h6eer_tab'); }
    if (params.get('h6eer_order') || params.get('h6eer_typed')) { return 'test'; }
    try {
      var saved = sessionStorage.getItem('h6eerTab');
      if (saved && $('#h6eer-tab-' + saved).length) { return saved; }
    } catch (e) {}
    return 'customers';
  }

  $(document).on('click', '.h6eer-tab', function () { activateTab($(this).data('tab')); });
  $(document).on('click', '.h6eer-go-tab', function () { activateTab($(this).data('tab'), true); });
  $(document).on('keydown', '.h6eer-tab', function (e) {
    var $tabs = $('.h6eer-tab');
    var i = $tabs.index(this);
    var next = null;
    if (e.key === 'ArrowRight') { next = (i + 1) % $tabs.length; }
    if (e.key === 'ArrowLeft') { next = (i - 1 + $tabs.length) % $tabs.length; }
    if (e.key === 'Home') { next = 0; }
    if (e.key === 'End') { next = $tabs.length - 1; }
    if (next !== null) {
      e.preventDefault();
      activateTab($tabs.eq(next).data('tab'), true);
    }
  });

  /* --------------------------------------------------------- unsaved flag */

  function markDirty() {
    dirty = true;
    $('.h6eer-unsaved').prop('hidden', false);
  }
  $(document).on('change input', '#h6eer-settings-form :input', markDirty);
  $(document).on('submit', '#h6eer-settings-form', function () { dirty = false; });
  $(window).on('beforeunload', function () {
    if (dirty) { return t.confirmLeave || true; }
  });

  /* ----------------------------------------------------- simple controls */

  function showAddressRows() {
    var count = parseInt($('.h6eer-address-count').val(), 10) || 1;
    $('.h6eer-address-row').each(function () {
      $(this).prop('hidden', parseInt($(this).data('position'), 10) > count);
    });
  }
  $(document).on('change', '.h6eer-address-count', showAddressRows);

  $(document).on('change', '.h6eer-enabled-box', function () {
    var $text = $(this).siblings('.h6eer-toggle-text');
    $text.text(this.checked ? $text.data('on') : $text.data('off'));
    var $row = $(this).closest('.h6eer-row');
    $row.toggleClass('is-off', !this.checked);
    $row.find('.h6eer-row-body').prop('hidden', !this.checked);
  });

  $(document).on('change', '.h6eer-text-box', function () {
    var $text = $(this).siblings('.h6eer-toggle-text');
    $text.text(this.checked ? $text.data('on') : $text.data('off'));
  });

  $(document).on('change', '.h6eer-status-box', function () {
    var names = [];
    $('.h6eer-status-box:checked').each(function () { names.push($(this).data('label')); });
    $('.h6eer-status-summary')
      .text(names.length ? fmt(t.statusesSome, names.join(', ')) : (t.statusesNone || ''))
      .toggleClass('is-warning', !names.length);
  });

  /* --------------------------------------------------------- staff rules */

  function ruleSummary($row) {
    var list = String($row.find('.h6eer-recipients').val() || '').split(/[\s,;]+/).filter(Boolean);
    var title = list.length ? (list.length > 1 ? fmt(t.andMore, list[0], list.length - 1) : list[0]) : (t.nobody || '');
    var names = [];
    $row.find('.h6eer-categories option:selected, .h6eer-products option:selected').each(function () {
      names.push($.trim($(this).text()));
    });
    $row.find('.h6eer-field-title').text(title);
    $row.find('.h6eer-row-sub').text(names.length ? fmt(t.whenHas, names.join(', ')) : (t.everyOrder || ''));
  }

  $(document).on('change input', '.h6eer-rule :input', function () { ruleSummary($(this).closest('.h6eer-rule')); });

  function openEditor($row, open) {
    $row.toggleClass('is-editing', open);
    $row.find('.h6eer-editor').prop('hidden', !open);
    $row.find('.h6eer-edit-toggle').attr('aria-expanded', open ? 'true' : 'false');
  }

  $(document).on('click', '.h6eer-edit-toggle', function () {
    var $row = $(this).closest('.h6eer-row');
    openEditor($row, !$row.hasClass('is-editing'));
  });
  $(document).on('click', '.h6eer-done-edit', function () {
    var $row = $(this).closest('.h6eer-row');
    openEditor($row, false);
    $row.find('.h6eer-edit-toggle').trigger('focus');
  });

  $(document).on('click', '.h6eer-remove-rule', function () {
    if (!window.confirm(t.confirmRemove || 'Remove?')) { return; }
    var $row = $(this).closest('.h6eer-rule');
    var $list = $row.closest('.h6eer-rule-list');
    if ($row.hasClass('is-new')) {
      $row.remove();
    } else {
      $row.find('.h6eer-delete').val('1');
      $row.hide();
    }
    if (!$list.children(':visible').length) { $list.prop('hidden', true); }
    markDirty();
  });

  $(document).on('click', '.h6eer-add-rule', function () {
    var email = String($(this).data('email'));
    var html = $('#h6eer-rule-template').html()
      .split('{{email}}').join(email)
      .split('{{i}}').join('n' + Date.now() + (counter++));
    var $row = $(html);
    var $list = $(this).closest('.h6eer-email-rules').find('.h6eer-rule-list');
    $list.prop('hidden', false).append($row);
    $row.find('.h6eer-plain-select').removeClass('h6eer-plain-select').addClass('wc-enhanced-select');
    $row.find('.h6eer-plain-product-search').removeClass('h6eer-plain-product-search').addClass('wc-product-search');
    $(document.body).trigger('wc-enhanced-select-init');
    $row.find('.h6eer-recipients').trigger('focus');
    markDirty();
  });

  function initSortable() {
    if (!$.fn.sortable) { return; }
    $('.h6eer-rule-list').sortable({
      handle: '.h6eer-handle',
      items: '> .h6eer-rule',
      placeholder: 'h6eer-row-placeholder',
      update: markDirty
    });
  }

  $(function () {
    activateTab(initialTab());
    showAddressRows();
    initSortable();
  });
})(jQuery);
