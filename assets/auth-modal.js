// Окно входа через Яндекс ID + мгновенная авторизация (виджет Яндекса).
// Ничего не запускается само: виджет показывает карточку входа только тем,
// кто уже вошёл в Яндекс в этом браузере, и только если это разрешено.

(function () {
  "use strict";

  var modal = null;
  var authState = null;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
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
    close.addEventListener("click", closeModal);
    panel.appendChild(close);

    var title = el("h2", "modal__title", "Вход на сайт");
    title.id = "auth-modal-title";
    panel.appendChild(title);

    panel.appendChild(el("p", "modal__text",
      "Войдите через Яндекс ID — имя подставится автоматически, а вопрос опубликуется сразу, " +
      "без проверки модератором."));

    var yandexBtn = document.createElement("a");
    yandexBtn.className = "btn";
    yandexBtn.href = "/auth.php?action=start";
    yandexBtn.textContent = "Войти через Яндекс";
    yandexBtn.addEventListener("click", function () {
      yandexBtn.href = "/auth.php?action=start&return=" + encodeURIComponent(window.location.pathname + window.location.search);
    });
    panel.appendChild(yandexBtn);

    panel.appendChild(el("p", "modal__text modal__text--muted",
      "Телефон в Яндекс ID не хранится — его можно оставить в форме вопроса, чтобы ответить лично."));
    panel.appendChild(el("p", "modal__text modal__text--muted",
      "Передаём только имя и почту. Пароль остаётся у Яндекса."));

    wrap.appendChild(panel);
    wrap.addEventListener("click", function (event) {
      if (event.target === wrap) closeModal();
    });
    document.body.appendChild(wrap);
    return wrap;
  }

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

  document.addEventListener("click", function (event) {
    var trigger = event.target.closest("[data-login-open]");
    if (!trigger) return;
    event.preventDefault();
    openModal(trigger.getAttribute("data-login-item") || null);
  });

  // ---------- шапка ----------
  function renderNav(auth) {
    var nav = document.querySelector(".nav");
    if (!nav) return;

    var old = nav.querySelector(".nav__auth");
    if (old) old.remove();

    var slot = el("span", "nav__auth");
    if (auth && auth.authorized && auth.user) {
      var firstName = String(auth.user.name || "Пользователь").split(" ")[0];
      slot.appendChild(el("span", "nav__auth-name", firstName));
      var out = document.createElement("a");
      out.href = "/auth.php?action=logout";
      out.className = "nav__auth-link";
      out.textContent = "Выйти";
      slot.appendChild(out);
    } else if (auth && auth.configured) {
      var login = document.createElement("a");
      login.href = "/auth.php?action=start";
      login.className = "nav__auth-link nav__auth-login";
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
  }

  // ---------- мгновенная авторизация ----------
  function initSuggest(auth) {
    if (!auth || auth.authorized || !auth.client_id) return;
    if (!auth.suggest_ready) return; // включается после регистрации Redirect URI в приложении

    // Карточка виджета фиксированной ширины и висит в правом верхнем углу:
    // на телефоне и на страницах с плотным верхом (статьи, каталог) она
    // перекрывает текст. Показываем её только на главной, остальное — кнопка «Войти».
    if (window.matchMedia("(max-width: 760px)").matches) return;
    var pathName = window.location.pathname;
    if (pathName !== "/" && pathName !== "/index.html") return;
    if (typeof window.YaAuthSuggest === "undefined") return;

    // SDK добавляет iframe сам, поэтому задаём название для скринридера через DOM.
    var suggestFrameObserver = new MutationObserver(function () {
      var frame = document.querySelector('iframe[src^="https://autofill.yandex.ru/suggest"]');
      if (!frame) return;
      if (!frame.title.trim()) frame.title = "Вход через Яндекс ID";
      suggestFrameObserver.disconnect();
    });
    suggestFrameObserver.observe(document.body, { childList: true, subtree: true, attributeFilter: ["src"] });

    window.YaAuthSuggest.init(
      {
        client_id: auth.client_id,
        response_type: "token",
        redirect_uri: auth.suggest_redirect || "https://ivu.ru/auth-suggest.php"
      },
      "https://ivu.ru"
    )
      .then(function (result) { return result.handler(); })
      .then(function (data) {
        if (!data || !data.access_token) return null;
        return fetch("/auth.php?action=suggest", {
          method: "POST",
          headers: { "Content-Type": "application/json", "Accept": "application/json" },
          body: JSON.stringify({ token: data.access_token })
        }).then(function (response) { return response.json(); });
      })
      .then(function (result) {
        if (result && result.ok) {
          renderNav({ authorized: true, configured: true, user: result.user });
          document.dispatchEvent(new CustomEvent("ivu:authorized", { detail: result.user }));
        }
      })
      .catch(function () {
        suggestFrameObserver.disconnect();
        // Виджет недоступен — остаётся кнопка «Войти».
      });
  }

  fetch("/auth.php?action=me", { headers: { "Accept": "application/json" } })
    .then(function (response) { return response.json(); })
    .then(function (auth) {
      authState = auth;
      renderNav(auth);
      initSuggest(auth);
    })
    .catch(function () { /* без авторизации сайт работает как раньше */ });
})();
