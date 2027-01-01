// Витрины «Новая интересная техника» и «Барахолка».
// Данные отдаёт catalog-api.php (PHP + SQLite на Бегете).

(function () {
  "use strict";

  var root = document.getElementById("catalog");
  if (!root) return;

  var category = root.getAttribute("data-category") || "new";
  var filters = document.querySelector(".catalog-filters");
  if (filters) filters.hidden = false;
  var API = "catalog-api.php";
  var PER = 24;

  var urlGroup = new URLSearchParams(window.location.search).get("group") || "";
  var state = { page: 1, query: "", loading: false, total: 0, group: urlGroup };

  var emptyText = {
    new: "Пока пусто. Новая интересная техника появится здесь, как только выставим первые позиции.",
    used: "Пока пусто. Барахолка откроется, как только появятся первые лоты."
  };

  var grid = document.createElement("div");
  grid.className = "catalog-grid";

  var status = document.createElement("p");
  status.className = "catalog-status";

  var moreWrap = document.createElement("p");
  moreWrap.className = "catalog-more";

  var groupsWrap = document.createElement("div");
  groupsWrap.className = "catalog-topics";
  groupsWrap.setAttribute("role", "group");
  groupsWrap.setAttribute("aria-label", "Разделы каталога");

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function money(value) {
    var number = Number(value);
    if (!number || number <= 0) return "цена по запросу";
    return number.toLocaleString("ru-RU") + " ₽";
  }

  function gallery(item) {
    var photos = item.photos || [];
    var wrap = document.createElement("a");
    wrap.className = "product__media";
    wrap.href = "tovar/" + item.id;
    wrap.setAttribute("aria-label", item.title || "Товар");

    if (!photos.length) {
      wrap.classList.add("product__media--empty");
      wrap.appendChild(el("span", "product__nophoto", "без фото"));
      return wrap;
    }

    var file = photos[0];
    var picture = document.createElement("picture");

    var source = document.createElement("source");
    source.srcset = "uploads/products/card/" + file.replace(/\.jpg$/i, ".webp");
    source.type = "image/webp";
    picture.appendChild(source);

    var img = document.createElement("img");
    img.src = "uploads/products/" + file;
    img.alt = "";
    img.loading = "lazy";
    img.width = 640;
    img.height = 480;
    picture.appendChild(img);
    wrap.appendChild(picture);

    return wrap;
  }

  function card(item) {
    var article = el("article", "product");
    article.appendChild(gallery(item));

    var body = el("div", "product__body");

    var meta = el("p", "product__meta");
    if (item.sold) {
      meta.appendChild(el("span", "product__badge product__badge--sold", "продано"));
    } else if (/заказ/iu.test(item.date || "")) {
      meta.appendChild(el("span", "product__badge product__badge--order", "Под заказ"));
      meta.appendChild(el("span", "product__badge", "Доставка 3–5 дней"));
    } else if (/^в наличии$/iu.test((item.date || "").trim())) {
      meta.appendChild(el("span", "product__badge", "В наличии"));
    } else {
      meta.appendChild(el("span", "product__badge", "Наличие уточняйте"));
    }
    if (item.condition && !/^нов/i.test(String(item.condition))) {
      meta.appendChild(el("span", "product__badge", item.condition));
    }
    if (meta.childNodes.length) body.appendChild(meta);

    var titleNode = el("h2", "product__title");
    var titleLink = document.createElement("a");
    titleLink.href = "tovar/" + item.id;
    titleLink.textContent = item.title || "Без названия";
    titleNode.appendChild(titleLink);
    body.appendChild(titleNode);

    body.appendChild(el("p", "product__price", money(item.price)));

    if ((item.likes || 0) + (item.dislikes || 0) > 0) {
      var cardVotes = el("p", "product__votes");
      cardVotes.appendChild(el("span", "vote-chip vote-chip--static", "👍 " + (item.likes || 0) + "  👎 " + (item.dislikes || 0)));
      body.appendChild(cardVotes);
    }

    if (item.best_offer > 0) {
      body.appendChild(el("p", "product__offer", "Лучшее предложение: " + money(item.best_offer)));
    }

    if (item.desc) body.appendChild(el("p", "product__desc", item.desc));

    var articles = item.articles || [];
    if (articles.length) {
      var articleBlock = el("div", "product__article");
      var mainArticle = articles[0];
      var link = el("a", "link-arrow", "Читать статью →");
      link.href = mainArticle.url;
      link.setAttribute("aria-label", "Читать статью: " + mainArticle.title);
      articleBlock.appendChild(link);
      articleBlock.appendChild(el("p", "product__article-title", mainArticle.title));
      if (mainArticle.excerpt) {
        articleBlock.appendChild(el("p", "product__article-excerpt", mainArticle.excerpt));
      }
      articles.slice(1).forEach(function (extra) {
        var extraLink = el("a", "link-arrow product__article-extra", extra.title + " →");
        extraLink.href = extra.url;
        articleBlock.appendChild(extraLink);
      });
      body.appendChild(articleBlock);
    }

    var footer = el("div", "product__footer");

    if (!item.sold) {
      var order = document.createElement("button");
      order.type = "button";
      order.className = "btn btn--sm product__order";
      order.textContent = "Уточнить наличие";
      order.addEventListener("click", function () {
        if (window.ivuOrder) {
          window.ivuOrder(item.title, item.price, "availability");
        }
      });
      footer.appendChild(order);
    }

    var questionsLink = document.createElement("button");
    questionsLink.type = "button";
    questionsLink.className = "link-question";
    questionsLink.textContent = "Вопросы" + (item.comments ? " (" + item.comments + ")" : "");
    if (item.pending_comments > 0) {
      var pendingLabel = "На модерации — " + item.pending_comments;
      var badge = el("span", "link-question__badge", item.pending_comments);
      badge.title = pendingLabel;
      questionsLink.setAttribute("aria-label", questionsLink.textContent + ". " + pendingLabel);
      questionsLink.appendChild(badge);
    }
    questionsLink.addEventListener("click", function () {
      openQuestions(item);
    });
    footer.appendChild(questionsLink);

    body.appendChild(footer);

    if (item.avito) {
      var avito = document.createElement("a");
      avito.className = "link-arrow product__avito";
      avito.href = item.avito;
      avito.target = "_blank";
      avito.rel = "noopener";
      avito.textContent = "Смотреть на Авито →";
      body.appendChild(avito);
    }

    article.appendChild(body);
    return article;
  }

  // ---------- окно вопросов ----------
  var modal = null;

  function buildModal() {
    var wrap = el("div", "modal");
    wrap.setAttribute("role", "dialog");
    wrap.setAttribute("aria-modal", "true");

    var panel = el("div", "modal__panel");

    var close = document.createElement("button");
    close.type = "button";
    close.className = "modal__close";
    close.setAttribute("aria-label", "Закрыть");
    close.textContent = "×";
    close.addEventListener("click", closeQuestions);
    panel.appendChild(close);

    var title = el("h2", "modal__title");
    panel.appendChild(title);

    var questions = el("div", "modal__list");
    var list = el("div");
    questions.appendChild(list);
    var askLink = el("a", "link-question", "Задать вопрос");
    questions.appendChild(askLink);
    panel.appendChild(questions);

    var form = document.createElement("form");
    form.className = "modal__form";
    form.noValidate = true;

    var hp = document.createElement("input");
    hp.type = "text";
    hp.name = "hp";
    hp.className = "modal__hp";
    hp.tabIndex = -1;
    hp.autocomplete = "off";
    hp.setAttribute("aria-hidden", "true");
    form.appendChild(hp);

    var nameLabel = el("label", "modal__label");
    nameLabel.appendChild(el("span", null, "Ваше имя"));
    var nameInput = document.createElement("input");
    nameInput.type = "text";
    nameInput.name = "name";
    nameInput.required = true;
    nameInput.maxLength = 60;
    nameLabel.appendChild(nameInput);
    form.appendChild(nameLabel);

    var phoneLabel = el("label", "modal__label");
    phoneLabel.appendChild(el("span", null, "Телефон (необязательно)"));
    var phoneInput = el("input");
    phoneInput.type = "tel";
    phoneInput.name = "phone";
    phoneInput.maxLength = 40;
    phoneInput.autocomplete = "tel";
    phoneLabel.appendChild(phoneInput);
    form.appendChild(phoneLabel);

    var emailLabel = el("label", "modal__label");
    emailLabel.appendChild(el("span", null, "Почта (необязательно)"));
    var emailInput = el("input");
    emailInput.type = "email";
    emailInput.name = "email";
    emailInput.maxLength = 254;
    emailInput.autocomplete = "email";
    emailLabel.appendChild(emailInput);
    form.appendChild(emailLabel);
    form.appendChild(el("p", "modal__status", "Контакты нужны сотрудникам магазина для ответа."));

    var textLabel = el("label", "modal__label");
    textLabel.appendChild(el("span", null, "Вопрос"));
    var textInput = document.createElement("textarea");
    textInput.name = "text";
    textInput.required = true;
    textInput.maxLength = 1500;
    textLabel.appendChild(textInput);
    form.appendChild(textLabel);

    var submit = document.createElement("button");
    submit.type = "submit";
    submit.className = "btn btn--sm";
    submit.textContent = "Отправить вопрос";
    form.appendChild(submit);

    var status = el("p", "modal__status");
    form.appendChild(status);

    panel.appendChild(form);

    var loginBox = el("div", "modal__login");
    var loginText = el("p", "modal__login-text", "");
    var loginLink = document.createElement("a");
    loginLink.className = "btn btn--sm";
    loginLink.textContent = "Войти через Яндекс";
    loginBox.appendChild(loginText);
    loginBox.appendChild(loginLink);
    panel.appendChild(loginBox);

    wrap.appendChild(panel);

    wrap.addEventListener("click", function (event) {
      if (event.target === wrap) closeQuestions();
    });

    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape") closeQuestions();
    });

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      status.textContent = "";
      status.className = "modal__status";

      var payload = {
        item: modalItemId,
        name: nameInput.value.trim(),
        text: textInput.value.trim(),
        phone: phoneInput.value.trim(),
        email: emailInput.value.trim(),
        hp: hp.value
      };

      if (payload.name.length < 2) {
        status.textContent = "Напишите, как к вам обращаться";
        status.classList.add("modal__status--err");
        return;
      }
      if (payload.text.length < 10) {
        status.textContent = "Вопрос слишком короткий — добавьте пару слов";
        status.classList.add("modal__status--err");
        return;
      }
      if (!emailInput.reportValidity()) return;

      submit.disabled = true;
      status.textContent = "Отправляем…";

      fetch("/comments-api.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload)
      })
        .then(function (response) { return response.json(); })
        .then(function (data) {
          if (data.error) throw new Error(data.error);
          form.reset();
          status.textContent = "Спасибо! Вопрос получили — ответим и опубликуем после проверки.";
          status.classList.add("modal__status--ok");
        })
        .catch(function (error) {
          status.textContent = error.message || "Не удалось отправить. Попробуйте позже.";
          status.classList.add("modal__status--err");
        })
        .then(function () { submit.disabled = false; });
    });

    modal = { wrap: wrap, title: title, list: list, askLink: askLink, form: form, loginBox: loginBox, loginLink: loginLink, loginText: loginText, nameInput: nameInput, emailInput: emailInput };
    document.body.appendChild(wrap);
    return modal;
  }

  var modalItemId = 0;

  function renderComments(items) {
    modal.list.textContent = "";
    if (!items.length) {
      modal.list.appendChild(el("p", "modal__empty", "Пока вопросов нет."));
      return;
    }
    items.forEach(function (comment) {
      var box = el("div", "modal__comment");
      var head = el("p", "modal__comment-head");
      head.appendChild(el("strong", null, comment.name));
      head.appendChild(el("span", null, comment.date));
      box.appendChild(head);
      box.appendChild(el("p", "modal__comment-text", comment.text));
      modal.list.appendChild(box);
    });
  }

  function openQuestions(item) {
    if (!modal) buildModal();
    modalItemId = item.id;
    modal.title.textContent = "Вопросы по товару";
    modal.askLink.href = "/tovar/" + item.id + "#comment-form";
    modal.loginLink.href = "/auth.php?action=start&item=" + encodeURIComponent(item.id);
      modal.loginLink.setAttribute("data-login-open", "");
      modal.loginLink.setAttribute("data-login-item", String(item.id));
    modal.list.textContent = "";
    modal.list.appendChild(el("p", "modal__empty", "Загружаем…"));
    modal.wrap.classList.add("is-open");

    fetch("/auth.php?action=me")
      .then(function (response) { return response.json(); })
      .then(function (auth) {
        var needLogin = auth.configured && !auth.authorized;
        // форму показываем всегда: вопрос можно задать и без входа,
        // но у вошедших он публикуется сразу
        modal.form.style.display = "";
        modal.loginBox.style.display = needLogin ? "block" : "none";

        if (needLogin) {
          modal.loginText.textContent = "Войдите через Яндекс ID — вопрос опубликуется сразу, без проверки модератором.";
        } else if (auth.configured && auth.authorized) {
          modal.nameInput.defaultValue = (auth.user && auth.user.name) || "Пользователь Яндекса";
          modal.nameInput.value = modal.nameInput.defaultValue;
          modal.nameInput.readOnly = true;
          modal.emailInput.defaultValue = (auth.user && auth.user.email) || "";
        }
      })
      .catch(function () { /* без ответа сервера показываем форму как есть */ });

    fetch("/comments-api.php?item=" + item.id)
      .then(function (response) { return response.json(); })
      .then(function (data) {
        renderComments(data.items || []);
      })
      .catch(function () {
        renderComments([]);
      });
  }

  function closeQuestions() {
    if (modal) modal.wrap.classList.remove("is-open");
  }

  function render(items, append) {
    if (!append) grid.textContent = "";
    items.forEach(function (item) {
      grid.appendChild(card(item));
    });
  }

  // Карточка-приглашение в конце сетки: ведёт к следующей странице товаров
  function promoCard() {
    var promo = el("article", "product product--promo");
    var body = el("div", "product__body");

    var promoMeta = el("p", "product__meta");
    promoMeta.appendChild(el("span", "product__badge", "Ещё в каталоге"));
    body.appendChild(promoMeta);

    var title = el("h2", "product__title", "Ещё больше техники с доставкой в Иваново");
    body.appendChild(title);

    body.appendChild(el("p", "product__desc",
      "Здесь показана только часть ассортимента: много интересных моделей мы ещё не выложили на сайт. " +
      "Спросите — подберём и привезём по Иванову и Ивановской области."));

    var footer = el("div", "product__footer");
    var more = document.createElement("button");
    more.type = "button";
    more.className = "btn btn--sm";
    more.textContent = "Показать ещё товары";
    more.addEventListener("click", function () {
      state.page += 1;
      load(true);
    });
    footer.appendChild(more);
    body.appendChild(footer);

    var ask = document.createElement("a");
    ask.className = "link-arrow";
    ask.href = "https://vk.me/ivu37";
    ask.target = "_blank";
    ask.rel = "noopener nofollow";
    ask.textContent = "Спросить в ВК →";
    body.appendChild(ask);

    promo.appendChild(body);
    return promo;
  }

  /** Показывает карточку-приглашение, только если есть следующая страница. */
  function refreshPromo(pages) {
    var existing = grid.querySelector(".product--promo");
    if (existing) existing.remove();
    if (state.page < pages) {
      grid.appendChild(promoCard());
    }
  }

  function updateStatus() {
    if (!state.total) {
      status.textContent = "";
      return;
    }
    var shownCount = grid.querySelectorAll(".product:not(.product--promo)").length;
    status.textContent = "Показано " + shownCount + " из " + state.total;
  }

  function updateMore(pages) {
    moreWrap.textContent = "";
    if (state.page < pages) {
      var button = document.createElement("button");
      button.type = "button";
      button.className = "btn btn--ghost";
      button.textContent = "Показать ещё";
      button.addEventListener("click", function () {
        state.page += 1;
        load(true);
      });
      moreWrap.appendChild(button);
    }
  }

  function renderGroups(data) {
    groupsWrap.textContent = "";
    var groups = data.groups || [];
    if (groups.length < 2) return;

    var active = data.group || "";
    var sum = 0;
    groups.forEach(function (group) { sum += Number(group.count) || 0; });

    function make(key, label, count) {
      var link = document.createElement("a");
      link.className = "catalog-topic" + (active === key ? " catalog-topic--active" : "");
      link.href = key ? "kupit/" + key + "/" : "kupit/";
      link.textContent = label;
      link.appendChild(el("span", "catalog-topic__count", String(count)));
      link.addEventListener("click", function (event) {
        event.preventDefault();
        state.group = key;
        state.page = 1;
        var url = new URL(window.location.href);
        if (key) {
          url.searchParams.set("group", key);
        } else {
          url.searchParams.delete("group");
        }
        history.replaceState(null, "", url.pathname + url.search + url.hash);
        state.page = 1;
        load(false);
      });
      return link;
    }

    groupsWrap.appendChild(make("", "Все", sum));
    groups.forEach(function (group) {
      groupsWrap.appendChild(make(group.key, group.label, group.count));
    });
  }

  function load(append) {
    if (state.loading) return;
    state.loading = true;
    status.textContent = "Загружаем…";

    var url = API + "?cat=" + encodeURIComponent(category) +
      "&page=" + state.page + "&per=" + PER +
      (state.query ? "&q=" + encodeURIComponent(state.query) : "") +
      (state.priceMin ? "&price_min=" + state.priceMin : "") +
      (state.priceMax ? "&price_max=" + state.priceMax : "") +
      (state.stock ? "&stock=1" : "") +
      (state.group ? "&group=" + encodeURIComponent(state.group) : "") +
      (state.sort && state.sort !== "new" ? "&sort=" + encodeURIComponent(state.sort) : "");

    fetch(url, { headers: { "Accept": "application/json" } })
      .then(function (response) {
        if (!response.ok) throw new Error("HTTP " + response.status);
        return response.json();
      })
      .then(function (data) {
        state.total = data.total || 0;
        var items = data.items || [];

        if (!append) {
          root.textContent = "";
          renderGroups(data);
          if (groupsWrap.children.length > 1) {
            root.appendChild(groupsWrap);
          }
          root.appendChild(grid);
          root.appendChild(status);
          root.appendChild(moreWrap);
        }

        if (!items.length && !append) {
          grid.textContent = "";
          grid.appendChild(el("p", "catalog-empty",
            state.query
              ? "По запросу «" + state.query + "» ничего не нашлось."
              : (emptyText[category] || emptyText.new)));
          status.textContent = "";
          updateMore(1);
          return;
        }

        render(items, append);
        refreshPromo(data.pages || 1);
        updateStatus();
        updateMore(data.pages || 1);
      })
      .catch(function () {
        // При сбое API остаются обычные ссылки на карточки с сервера.
        if (root.querySelector("[data-initial-catalog]")) {
          if (filters) filters.hidden = true;
          return;
        }
        root.textContent = "";
        root.appendChild(el("p", "catalog-empty", "Не удалось загрузить каталог. Обновите страницу."));
      })
      .then(function () {
        state.loading = false;
      });
  }

  // поиск и фильтры
  var searchBox = document.getElementById("catalog-search");
  var minBox = document.getElementById("filter-min");
  var maxBox = document.getElementById("filter-max");
  var sortBox = document.getElementById("filter-sort");
  var stockBox = document.getElementById("filter-stock");
  var resetBtn = document.getElementById("filter-reset");
  var filtersToggle = document.getElementById("catalog-filters-toggle");
  if (filtersToggle) {
    filtersToggle.hidden = false;
    filtersToggle.addEventListener("click", function () {
      var expanded = filtersToggle.getAttribute("aria-expanded") === "true";
      filtersToggle.setAttribute("aria-expanded", String(!expanded));
    });
  }

  // На /kupit/ все товары и ссылки уже в HTML. У барахолки остаётся своя загрузка через API.
  if (root.hasAttribute("data-server-catalog")) {
    root.addEventListener("click", function (event) {
      var link = event.target.closest("[data-questions]");
      if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      openQuestions({ id: Number(link.dataset.questions) });
    });

    var timer;
    var request;
    function updateCatalog(event) {
      clearTimeout(timer);
      if (request) request.abort();
      root.removeAttribute("aria-busy");
      if (event.type === "submit") event.preventDefault();
      if (!filters.checkValidity()) return;
      var url = new URL(filters.action);
      new FormData(filters).forEach(function (value, key) {
        if (value.trim() && !(key === "sort" && value === "new")) url.searchParams.set(key, value.trim());
      });
      timer = setTimeout(async function () {
        var controller = new AbortController();
        request = controller;
        root.setAttribute("aria-busy", "true");
        try {
          var response = await fetch(url, { signal: controller.signal });
          if (!response.ok) throw new Error("HTTP " + response.status);
          var page = new DOMParser().parseFromString(await response.text(), "text/html");
          var results = page.querySelector("[data-server-catalog]");
          if (!results) throw new Error("Каталог недоступен");
          if (controller.signal.aborted) return;
          root.replaceChildren(...results.childNodes);
          document.title = page.title;
          history.replaceState(null, "", url);
        } catch (error) {
          if (!controller.signal.aborted && event.type === "submit") location.assign(url);
        } finally {
          if (request === controller) root.removeAttribute("aria-busy");
        }
      }, event.type === "input" && event.target.matches("input[type=search], input[type=number]") ? 400 : 0);
    }
    filters.addEventListener("input", updateCatalog);
    filters.addEventListener("submit", updateCatalog);
    return;
  }

  function collectFilters() {
    state.query = searchBox ? searchBox.value.trim() : "";
    state.priceMin = minBox && minBox.value ? Math.max(0, parseInt(minBox.value, 10) || 0) : 0;
    state.priceMax = maxBox && maxBox.value ? Math.max(0, parseInt(maxBox.value, 10) || 0) : 0;
    state.sort = sortBox ? sortBox.value : "new";
    state.stock = stockBox ? stockBox.checked : false;
  }

  function reloadWithFilters() {
    collectFilters();
    state.page = 1;
    load(false);
  }

  var debounce = null;
  function debouncedReload() {
    clearTimeout(debounce);
    debounce = setTimeout(reloadWithFilters, 400);
  }

  if (searchBox) searchBox.addEventListener("input", debouncedReload);
  if (minBox) minBox.addEventListener("input", debouncedReload);
  if (maxBox) maxBox.addEventListener("input", debouncedReload);
  if (sortBox) sortBox.addEventListener("change", reloadWithFilters);
  if (stockBox) stockBox.addEventListener("change", reloadWithFilters);

  if (resetBtn) {
    resetBtn.addEventListener("click", function () {
      if (searchBox) searchBox.value = "";
      if (minBox) minBox.value = "";
      if (maxBox) maxBox.value = "";
      if (sortBox) sortBox.value = "new";
      if (stockBox && !stockBox.hidden) stockBox.checked = true;
      state.group = "";
      var url = new URL(window.location.href);
      url.searchParams.delete("group");
      history.replaceState(null, "", url.pathname + url.search + url.hash);
      reloadWithFilters();
    });
  }

  collectFilters();
  load(false);
})();
