// Окно входа через Яндекс ID.
// Показывает кнопку «Войти» в шапке и всплывающее окно авторизации.
// Авторизация не запускается сама: только по нажатию.

(function () {
  "use strict";

  var TOKEN = null;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function currentPageReturn() {
    return window.location.pathname + window.location.search;
  }

  function buildModal() {
    var wrap = el("div", "modal");
    wrap.setAttribute("role", "dialog");
    wrap.setAttribute("aria-modal", "true");
    wrap.setAttribute("aria-labelledby", "auth-modal-title");

    var panel = el("div", "modal__panel");

    var close = el("button", "modal__close", "×");
    close.type = "button";
    close.setAttribute("aria-label", "Закрыть");
    close.addEventListener("click", function () { closeModal(); });
    panel.appendChild(close);

    var title = el("h2", "modal__title", "Вход на сайт");
    title.id = "auth-modal-title";
    panel.appendChild(title);

    var text = el("p", "modal__text",
      "Войдите через Яндекс ID — имя подставится автоматически, а вопрос опубликуется сразу, " +
      "без проверки модератором.");
    panel.appendChild(text);

    var yandexBtn = document.createElement("a");
    yandexBtn.className = "btn";
    yandexBtn.href = "/auth.php?action=start";
    yandexBtn.textContent = "Войти через Яндекс";
    yandexBtn.addEventListener("click", function () {
      yandexBtn.href = "/auth.php?action=start&return=" + encodeURIComponent(currentPageReturn());
    });
    panel.appendChild(yandexBtn);

    var phone = el("p", "modal__text modal__text--muted",
      "Телефон в Яндекс ID не хранится — его можно оставить в форме вопроса, чтобы ответить лично.");
    panel.appendChild(phone);

    var privacy = el("p", "modal__text modal__text--muted",
      "Передаём только имя и почту. Пароль остаётся у Яндекса.");
    panel.appendChild(privacy);

    wrap.appendChild(panel);
    wrap.addEventListener("click", function (event) {
      if (event.target === wrap) closeModal();
    });
    document.body.appendChild(wrap);
    return wrap;
  }

  var modal = null;

  function openModal(itemId) {
    if (!modal) modal = buildModal();
    var btn = modal.querySelector("a.btn");
    var base = "/auth.php?action=start";
    if (itemId) base += "&item=" + encodeURIComponent(itemId);
    btn.href = base;
    modal.classList.add("is-open");
    document.body.classList.add("modal-open");
  }

  function closeModal() {
    if (modal) modal.classList.remove("is-open");
    document.body.classList.remove("modal-open");
  }

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") closeModal();
  });

  window.ivuOpenLogin = function (itemId) { openModal(itemId); };

  // Кнопки, которые открывают окно вместо перехода на страницу Яндекса
  document.addEventListener("click", function (event) {
    var trigger = event.target.closest("[data-login-open]");
    if (!trigger) return;
    event.preventDefault();
    openModal(trigger.getAttribute("data-login-item") || null);
  });

  // Ссылка «Войти» в шапке
  fetch("/auth.php?action=me", { headers: { "Accept": "application/json" } })
    .then(function (response) { return response.json(); })
    .then(function (auth) {
      TOKEN = auth;
      var nav = document.querySelector(".nav");
      if (!nav || !nav.querySelector(".nav__legal")) return;

      var slot = el("span", "nav__auth");
      if (auth.authorized && auth.user) {
        var name = el("span", "nav__auth-name", String(auth.user.name || "Пользователь").split(" ")[0]);
        slot.appendChild(name);
        var out = document.createElement("a");
        out.href = "/auth.php?action=logout";
        out.className = "nav__auth-link";
        out.textContent = "Выйти";
        slot.appendChild(out);
      } else if (auth.configured) {
        var login = document.createElement("a");
        login.href = "/auth.php?action=start";
        login.className = "nav__auth-link";
        login.textContent = "Войти";
        login.setAttribute("data-login-open", "");
        slot.appendChild(login);
      }
      var legal = nav.querySelector(".nav__legal");
      if (legal) {
        nav.insertBefore(slot, legal);
      } else {
        nav.appendChild(slot);
      }
    })
    .catch(function () { /* без авторизации шапка работает как раньше */ });
})();
