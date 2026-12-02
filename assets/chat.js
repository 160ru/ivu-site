/**
 * Ссылка на чат в мессенджере без «голого» адреса в HTML.
 *
 * Разметка:
 *   <a class="js-chat" href="tel:+74932353070" data-chat="<base64 URL>">Написать</a>
 *
 * Адрес хранится в base64, собирается в браузере — простые сборщики ссылок
 * не вытаскивают его из разметки. Без JS ссылка остаётся телефонной.
 */
(function () {
  'use strict';

  function decode(encoded) {
    try {
      var url = String(atob(encoded || ''));
      return /^https:\/\//.test(url) ? url : '';
    } catch (error) {
      return '';
    }
  }

  function apply(el) {
    if (!el || el.getAttribute('data-chat-ready') === '1') { return; }
    var href = decode(el.getAttribute('data-chat'));
    if (!href) { return; }
    el.setAttribute('href', href);
    el.setAttribute('target', '_blank');
    el.setAttribute('rel', 'noopener noreferrer nofollow');
    if (!el.getAttribute('aria-label')) {
      el.setAttribute('aria-label', 'Написать в Telegram');
    }
    el.setAttribute('data-chat-ready', '1');
  }

  function init() {
    var nodes = document.querySelectorAll('[data-chat]');
    for (var i = 0; i < nodes.length; i += 1) { apply(nodes[i]); }
  }

  // другие скрипты (hours.js, order.js, catalog.js) берут адрес отсюда
  window.ivuChatUrl = function () {
    var sample = document.querySelector('[data-chat]');
    return sample ? decode(sample.getAttribute('data-chat')) : '';
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
