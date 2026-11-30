/* Высота первого экрана считается от реальной высоты шапки:
   так «Услуги» видны ровно на краю экрана при любом состоянии плашки. */
(function () {
  "use strict";

  function syncHeaderHeight() {
    var header = document.querySelector(".site-header");
    if (!header) return;
    var bottom = header.getBoundingClientRect().bottom + window.scrollY;
    document.documentElement.style.setProperty("--header-h", Math.round(bottom) + "px");
  }

  syncHeaderHeight();
  window.addEventListener("resize", syncHeaderHeight);
  window.addEventListener("load", syncHeaderHeight);

  if (typeof MutationObserver !== "undefined") {
    new MutationObserver(syncHeaderHeight).observe(document.body, { childList: true, subtree: false });
  }
})();
/* Плашка «сайт в разработке». Закрывается крестиком и больше не показывается. */
(function () {
  "use strict";

  try {
    if (localStorage.getItem("ivuDevNotice") === "off") return;
  } catch (e) {}

  function show() {
    if (document.querySelector(".dev-notice")) return;

    var bar = document.createElement("div");
    bar.className = "dev-notice";
    bar.setAttribute("role", "status");

    var text = document.createElement("span");
    text.className = "dev-notice__text";
    text.appendChild(document.createTextNode("Обновляем сайт — возможны сбои. Если что-то не открывается, "));

    var phone = document.createElement("a");
    phone.className = "dev-notice__phone";
    phone.href = "tel:+74932353070";
    phone.textContent = "позвоните: +7 4932 353070";
    text.appendChild(phone);

    var close = document.createElement("button");
    close.type = "button";
    close.className = "dev-notice__close";
    close.setAttribute("aria-label", "Скрыть уведомление");
    close.textContent = "×";
    close.addEventListener("click", function () {
      try { localStorage.setItem("ivuDevNotice", "off"); } catch (e) {}
      bar.remove();
    });

    bar.appendChild(text);
    bar.appendChild(close);
    document.body.insertBefore(bar, document.body.firstChild);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", show);
  } else {
    show();
  }
})();
// Меню на узких экранах, копирование реквизитов, год в подвале.
// Без библиотек: всё, что нужно визитке, — полсотни строк.

(function () {
  "use strict";

  /* ---------- Мобильное меню ---------- */

  const toggle = document.querySelector(".nav-toggle");
  const nav = document.getElementById("nav");

  if (toggle && nav) {
    const setOpen = (open) => {
      toggle.setAttribute("aria-expanded", String(open));
      nav.classList.toggle("is-open", open);
    };

    toggle.addEventListener("click", () => {
      setOpen(toggle.getAttribute("aria-expanded") !== "true");
    });

    nav.addEventListener("click", (event) => {
      if (event.target.closest("a")) setOpen(false);
    });

    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape") setOpen(false);
    });

    window.addEventListener("resize", () => {
      if (window.innerWidth > 860) setOpen(false);
    });
  }

  /* ---------- Копирование реквизитов ---------- */

  // navigator.clipboard работает на https и localhost, поэтому нужен запасной путь
  function fallbackCopy(text) {
    const area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.top = "-1000px";
    document.body.appendChild(area);
    area.select();

    let ok = false;
    try {
      ok = document.execCommand("copy");
    } catch (error) {
      ok = false;
    }
    document.body.removeChild(area);
    return ok;
  }

  function flash(button) {
    // У кнопки-иконки нет текста: показываем состояние цветом и подписью
    const icon = button.querySelector("svg");

    if (icon) {
      const label = button.getAttribute("aria-label");
      const title = button.getAttribute("title");
      button.classList.add("is-done");
      button.setAttribute("aria-label", "Номер скопирован");
      if (title !== null) button.setAttribute("title", "Скопировано");

      window.setTimeout(() => {
        button.classList.remove("is-done");
        if (label !== null) button.setAttribute("aria-label", label);
        if (title !== null) button.setAttribute("title", title);
      }, 1600);
      return;
    }

    const original = button.textContent;
    button.textContent = "скопировано";
    button.classList.add("is-done");
    window.setTimeout(() => {
      button.textContent = original;
      button.classList.remove("is-done");
    }, 1600);
  }

  document.querySelectorAll(".copy").forEach((button) => {
    button.addEventListener("click", async () => {
      const text = button.dataset.copy || "";
      if (!text) return;

      try {
        await navigator.clipboard.writeText(text);
        flash(button);
      } catch (error) {
        if (fallbackCopy(text)) flash(button);
      }
    });
  });

  /* ---------- Год в подвале ---------- */

  const year = document.getElementById("year");
  if (year) year.textContent = String(new Date().getFullYear());
})();

// Логотипы партнёров: если файл не загрузился, показываем название текстом
(function () {
  "use strict";
  document.querySelectorAll(".partner").forEach((item) => {
    const img = item.querySelector("img");
    if (!img) return;
    const apply = (ok) => item.classList.add(ok ? "has-logo" : "no-logo");
    if (img.complete) apply(img.naturalWidth > 0);
    img.addEventListener("load", () => apply(true));
    img.addEventListener("error", () => apply(false));
  });
})();
  // Лента на главной: свои статьи из блога + пара внешних новостей.
  // Данные отдаёт /news-api.php.
  (function () {
    "use strict";

    const list = document.getElementById("news-list");
    const external = document.getElementById("news-external");
    const section = document.getElementById("news");
    if (!list || !section) return;

    const MONTHS = ["января", "февраля", "марта", "апреля", "мая", "июня", "июля", "августа", "сентября", "октября", "ноября", "декабря"];

    function formatDate(iso) {
      const parts = String(iso).slice(0, 10).split("-");
      if (parts.length !== 3) return "";
      return Number(parts[2]) + " " + (MONTHS[Number(parts[1]) - 1] || "");
    }

    function renderOwn(items) {
      list.textContent = "";
      items.forEach(function (item) {
        const li = document.createElement("li");
        li.className = "news-card";

        const link = document.createElement("a");
        link.className = "news-card__link";
        link.href = item.url;

        if (item.cover) {
          const picture = document.createElement("picture");

          if (item.coverCard) {
            const source = document.createElement("source");
            source.srcset = item.coverCard;
            source.type = "image/webp";
            picture.appendChild(source);
          }

          const img = document.createElement("img");
          img.className = "news-card__img";
          img.src = item.cover;
          img.alt = "";
          img.width = 400;
          img.height = 240;
          img.loading = "lazy";
          picture.appendChild(img);
          link.appendChild(picture);
        }

        const date = document.createElement("span");
        date.className = "news-card__date";
        date.textContent = formatDate(item.date);
        link.appendChild(date);

        const title = document.createElement("span");
        title.className = "news-card__title";
        title.textContent = item.title;
        link.appendChild(title);

        if (item.excerpt) {
          const text = document.createElement("span");
          text.className = "news-card__text";
          text.textContent = item.excerpt;
          link.appendChild(text);
        }

        li.appendChild(link);
        list.appendChild(li);
      });
    }

    function renderExternal(items) {
      if (!external || !items.length) return;
      external.textContent = "";

      const label = document.createElement("p");
      label.className = "news-external__label";
      label.textContent = "Ещё из мира ИТ";
      external.appendChild(label);

      const wrap = document.createElement("ul");
      wrap.className = "news-external__list";

      items.forEach(function (item) {
        const li = document.createElement("li");
        const a = document.createElement("a");
        a.href = item.url;
        a.target = "_blank";
        a.rel = "noopener";
        a.textContent = item.title;
        li.appendChild(a);

        const meta = document.createElement("span");
        meta.className = "news-external__meta";
        meta.textContent = item.source;
        li.appendChild(meta);

        wrap.appendChild(li);
      });

      external.appendChild(wrap);
    }

    fetch("/news-api.php?t=" + Date.now())
      .then(function (response) {
        if (!response.ok) throw new Error("нет данных");
        return response.json();
      })
      .then(function (data) {
        const own = (data && data.own) || [];
        const ext = (data && data.external) || [];

        if (own.length) {
          renderOwn(own);
          renderExternal(ext);
          return;
        }
        // своих статей нет — показываем хотя бы внешние списком
        if (ext.length) {
          list.textContent = "";
          renderExternal(ext);
          return;
        }
        throw new Error("пусто");
      })
      .catch(function () {
        section.remove();
      });
  })();