/**
 * Ссылка на чат WhatsApp без номера в открытом виде.
 *
 * Номер закодирован (base64) и собирается в браузере, чтобы простые
 * сборщики номеров не вытаскивали его из HTML и не спамили в WhatsApp.
 *
 * Разметка:
 *   <a class="js-chat" href="tel:+74932353070" data-chat="NzkwMjMxNjIyMjg=">Написать</a>
 *
 * Без JS ссылка остаётся телефонной — форма не ломается.
 */
(function () {
  'use strict';

  var MESSAGE = 'Здравствуйте! Пишу с сайта ivu.ru';

  function chatUrl(encoded) {
    try {
      var digits = String(atob(encoded || '')).replace(/\D+/g, '');
      if (digits.length < 10) { return ''; }
      return 'https://wa.me/' + digits + '?text=' + encodeURIComponent(MESSAGE);
    } catch (error) {
      return '';
    }
  }

  function apply(el) {
    if (!el || el.getAttribute('data-chat-ready') === '1') { return; }
    var href = chatUrl(el.getAttribute('data-chat'));
    if (!href) { return; }
    el.setAttribute('href', href);
    el.setAttribute('target', '_blank');
    el.setAttribute('rel', 'noopener noreferrer nofollow');
    el.setAttribute('aria-label', 'Написать в WhatsApp');
    el.setAttribute('data-chat-ready', '1');
  }

  function init() {
    var nodes = document.querySelectorAll('[data-chat]');
    for (var i = 0; i < nodes.length; i += 1) { apply(nodes[i]); }
  }

  // другие скрипты (hours.js, order.js, catalog.js) берут адрес отсюда
  window.ivuChatUrl = function () {
    var sample = document.querySelector('[data-chat]');
    return sample ? chatUrl(sample.getAttribute('data-chat')) : '';
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
