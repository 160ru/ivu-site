/**
 * Нерабочее время: звонок не начинается сразу, а предлагает написать.
 *
 * Работаем Пн–Пт, 11:00–18:00 по Москве. Если сейчас не рабочее время,
 * клик по номеру телефона перехватывается и открывается окно с выбором:
 * написать нам (форма заявки), позвонить всё равно или посмотреть часы работы.
 */
(function () {
  "use strict";

  var OPEN_HOUR = 11;
  var CLOSE_HOUR = 18;
  var WORKDAYS = ["Mon", "Tue", "Wed", "Thu", "Fri"];
  // Утверждённый производственный календарь РФ для пятидневной недели.
  // Постановления Правительства РФ № 1466 от 24.09.2025 и № 1187 от 17.09.2026.
  // Для следующих лет список переносов нужно обновлять после утверждения календаря.
  var CLOSED = [
    "2026-12-31",
    "2027-01-01", "2027-01-02", "2027-01-03", "2027-01-04", "2027-01-05",
    "2027-01-06", "2027-01-07", "2027-01-08", "2027-01-09", "2027-01-10",
    "2027-02-22", "2027-02-23", "2027-03-08",
    "2027-05-01", "2027-05-03", "2027-05-09", "2027-05-10",
    "2027-06-12", "2027-06-14", "2027-11-04", "2027-11-05", "2027-12-31"
  ];
  var SHORTENED = ["2027-02-20", "2027-04-30", "2027-06-11", "2027-11-03"];
  var EXTRA_WORKDAYS = ["2027-02-20"];
  var WEEKDAY = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

  function msk() {
    var parts = new Intl.DateTimeFormat("en-GB", {
      timeZone: "Europe/Moscow",
      year: "numeric", month: "2-digit", day: "2-digit",
      hour: "2-digit", minute: "2-digit", hourCycle: "h23"
    }).formatToParts(new Date());

    var values = {};
    parts.forEach(function (part) { values[part.type] = part.value; });
    var date = values.year + "-" + values.month + "-" + values.day;
    return {
      date: date,
      hour: parseInt(values.hour, 10),
      minute: parseInt(values.minute, 10),
      time: values.hour + ":" + values.minute
    };
  }

  function weekday(date) {
    return WEEKDAY[new Date(date + "T00:00:00Z").getUTCDay()];
  }

  function hoursFor(date) {
    if (CLOSED.indexOf(date) !== -1) return null;
    // Постоянные федеральные праздники; переносы будущих лет добавляются отдельно.
    var md = date.slice(5);
    if ((md >= "01-01" && md <= "01-08") || ["02-23", "03-08", "05-01", "05-09", "06-12", "11-04"].indexOf(md) !== -1) return null;
    if (EXTRA_WORKDAYS.indexOf(date) === -1 && WORKDAYS.indexOf(weekday(date)) === -1) return null;
    return { open: OPEN_HOUR, close: SHORTENED.indexOf(date) !== -1 ? CLOSE_HOUR - 1 : CLOSE_HOUR };
  }

  function addDays(date, days) {
    var d = new Date(date + "T00:00:00Z");
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
  }

  function dateLabel(date) {
    return new Intl.DateTimeFormat("ru-RU", {
      timeZone: "UTC", day: "numeric", month: "long"
    }).format(new Date(date + "T00:00:00Z"));
  }

  function isOpen(now) {
    var hours = hoursFor(now.date);
    return !!hours && now.hour >= hours.open && now.hour < hours.close;
  }

  function nextOpeningDate(now) {
    var hours = hoursFor(now.date);
    if (hours && now.hour < hours.open) return now.date;
    var date = addDays(now.date, 1);
    while (!hoursFor(date)) date = addDays(date, 1);
    return date;
  }

  function nextOpening(now) {
    var date = nextOpeningDate(now);
    var label = date === now.date ? "сегодня" : date === addDays(now.date, 1) ? "завтра" : dateLabel(date);
    return label + " в " + OPEN_HOUR + ":00";
  }

  function nextOpeningShort(now) {
    return nextOpening(now).replace(/^сегодня /, "");
  }

  function fromTime(when) {
    return when.replace(" в " + OPEN_HOUR + ":00", " с " + OPEN_HOUR + ":00");
  }
  function afterTime(when) {
    return when.replace(" в " + OPEN_HOUR + ":00", " после " + OPEN_HOUR + ":00");
  }

  function scheduleNotice(now) {
    if (now.date >= "2026-12-29" && now.date <= "2027-01-10") {
      return "31 декабря — 10 января: выходные. 11 января работаем с 11:00.";
    }
    // Показываем ближайшие исключения из обычного режима на неделю вперёд.
    var notices = [];
    for (var i = 0; i <= 7; i++) {
      var date = addDays(now.date, i);
      var hours = hoursFor(date);
      var regular = WORKDAYS.indexOf(weekday(date)) !== -1;
      if (!hours && regular) notices.push(dateLabel(date) + " — выходной");
      else if (hours && (!regular || hours.close !== CLOSE_HOUR)) {
        notices.push(dateLabel(date) + " — " + hours.open + ":00–" + hours.close + ":00");
      }
    }
    return notices.join("; ") + (notices.length ? "." : "");
  }

  // ---------- окно ----------
  var modal = null;
  var openingText = "";
  var formToken = null;

  fetch("/form-token.php", { cache: "no-store" })
    .then(function (r) { return r.json(); })
    .then(function (data) { formToken = data; })
    .catch(function () {});

  function buildModal() {
    var wrap = document.createElement("div");
    wrap.className = "modal hours-modal";
    wrap.setAttribute("role", "dialog");
    wrap.setAttribute("aria-modal", "true");
    wrap.setAttribute("aria-labelledby", "hours-modal-title");

    var panel = document.createElement("div");
    panel.className = "modal__panel hours-modal__panel";

    var close = document.createElement("button");
    close.type = "button";
    close.className = "modal__close";
    close.setAttribute("aria-label", "Закрыть");
    close.textContent = "×";
    close.addEventListener("click", hide);
    panel.appendChild(close);

    var title = document.createElement("h2");
    title.className = "modal__title";
    title.id = "hours-modal-title";
    title.textContent = "Офис закрыт";
    panel.appendChild(title);

    var text = document.createElement("p");
    text.className = "hours-modal__text";
    panel.appendChild(text);

    var hours = document.createElement("p");
    hours.className = "hours-modal__hours";
    hours.textContent = "Работаем по будням с 11:00 до 18:00, суббота и воскресенье — выходные.";
    panel.appendChild(hours);

    var note = document.createElement("p");
    note.className = "hours-modal__note";
    panel.appendChild(note);

    var actions = document.createElement("div");
    actions.className = "hours-modal__actions";

    var chat = document.createElement("a");
    chat.className = "btn btn--sm";
    chat.href = "https://vk.me/ivu37";
    chat.target = "_blank";
    chat.rel = "noopener nofollow";
    chat.textContent = "Написать в VK";
    actions.appendChild(chat);

    var call = document.createElement("a");
    call.className = "btn btn--sm btn--ghost";
    call.href = "tel:+74932353070";
    call.setAttribute("data-hours-bypass", "1");
    call.textContent = "Всё равно позвонить";
    actions.appendChild(call);

    panel.appendChild(actions);

    // ---- заявка на обратный звонок ----
    var form = document.createElement("form");
    form.className = "hours-form";
    form.noValidate = true;

    var hp = document.createElement("input");
    hp.type = "text";
    hp.name = "hp";
    hp.className = "hours-form__hp";
    hp.tabIndex = -1;
    hp.autocomplete = "off";
    form.appendChild(hp);

    var formTitle = document.createElement("p");
    formTitle.className = "hours-form__title";
    formTitle.textContent = "Или оставьте номер — перезвоним первым делом";
    form.appendChild(formTitle);

    var row = document.createElement("div");
    row.className = "hours-form__row";

    var input = document.createElement("input");
    input.type = "tel";
    input.name = "phone";
    input.className = "hours-form__input";
    input.placeholder = "+7 900 000-00-00";
    input.autocomplete = "tel";
    input.inputMode = "tel";
    input.required = true;
    input.setAttribute("aria-label", "Ваш телефон");
    row.appendChild(input);

    var submit = document.createElement("button");
    submit.type = "submit";
    submit.className = "btn btn--sm btn--ghost";
    submit.textContent = "Перезвоните мне";
    row.appendChild(submit);

    form.appendChild(row);

    var formStatus = document.createElement("p");
    formStatus.className = "hours-form__status";
    formStatus.setAttribute("role", "status");
    form.appendChild(formStatus);

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var phone = input.value.trim();
      var digits = phone.replace(/\D+/g, "");

      formStatus.className = "hours-form__status";
      if (digits.length < 10) {
        formStatus.textContent = "Проверьте номер — нужно не меньше 10 цифр";
        formStatus.classList.add("hours-form__status--err");
        input.focus();
        return;
      }

      submit.disabled = true;
      formStatus.textContent = "Отправляем…";

      fetch("/callback-api.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          phone: phone,
          hp: hp.value,
          ts: formToken ? formToken.ts : 0,
          sig: formToken ? formToken.sig : ""
        })
      })
        .then(function (response) { return response.json(); })
        .then(function (result) {
          if (result.error) throw new Error(result.error);
          form.reset();
          formStatus.textContent = "Спасибо! Перезвоним в рабочее время — " + fromTime(openingText) + ".";
          formStatus.classList.add("hours-form__status--ok");
          submit.disabled = true;
        })
        .catch(function (error) {
          formStatus.textContent = error.message || "Не получилось отправить. Позвоните сами.";
          formStatus.classList.add("hours-form__status--err");
          submit.disabled = false;
        });
    });

    panel.appendChild(form);

    wrap.appendChild(panel);
    wrap.addEventListener("click", function (event) {
      if (event.target === wrap) {
        hide();
      }
    });
    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape") {
        hide();
      }
    });

    document.body.appendChild(wrap);
    return { wrap: wrap, text: text, note: note, hours: hours, previous: null };
  }

  function show(phoneHref) {
    if (!modal) {
      modal = buildModal();
    }
    var now = msk();
    var when = nextOpening(now);
    openingText = when;
    modal.hours.textContent = "Обычный график: пн–пт, 11:00–18:00. " + scheduleNotice(now);
    modal.text.textContent = "Извините, сейчас " + now.time + " — не рабочее время офиса. Откроемся " + when + ".";
    modal.note.textContent = "В чате ответим " + afterTime(when) + ". Если вопрос срочный — " +
      "оставьте в сообщении номер телефона, перезвоним первым делом.";
    if (phoneHref) {
      modal.previous = phoneHref;
    }
    modal.wrap.classList.add("is-open");
  }

  function hide() {
    if (modal) {
      modal.wrap.classList.remove("is-open");
    }
  }

  // ---------- перехват звонков ----------
  document.addEventListener("click", function (event) {
    var link = event.target.closest ? event.target.closest('a[href^="tel:"]') : null;
    if (!link) {
      return;
    }
    if (link.getAttribute("data-hours-bypass") === "1") {
      return;
    }

    var now = msk();
    if (isOpen(now)) {
      return;
    }

    event.preventDefault();
    show(link.getAttribute("href"));
  });

  // ---------- пометка на странице ----------
  // статус рядом с часами работы: зелёный «сейчас открыто» / красный «нерабочее время офиса»
  function renderStatus(now) {
    var notice = scheduleNotice(now);
    document.querySelectorAll("[data-hours-exception]").forEach(function (element) {
      element.textContent = notice;
      element.hidden = !notice;
    });
    var host = document.getElementById("hours-now");
    if (!host) {
      return;
    }

    var open = isOpen(now);
    var closeHour = open ? hoursFor(now.date).close : CLOSE_HOUR;
    var when = nextOpening(now);

    // коротко в плашке, подробно — в подсказке и для скринридеров
    host.textContent = open ? "открыто до " + closeHour + ":00" : "офис откроется " + nextOpeningShort(now);
    host.className = "hours-now " + (open ? "hours-now--open" : "hours-now--closed");
    host.title = open
      ? "Офис открыт до " + closeHour + ":00"
      : "Сейчас " + now.time + " — офис закрыт. Откроемся " + when + ".";

    // пояснение под часами: заявку примем и в нерабочее время
    var note = document.getElementById("hours-note");
    if (note) {
      if (open) {
        note.hidden = true;
        note.textContent = "";
      } else {
        note.hidden = false;
        note.textContent = "Заявку примем и сейчас — перезвоним " + fromTime(when) + ".";
      }
    }

    // часы работы зеленеют, пока офис открыт — во всех расписаниях на странице
    document.querySelectorAll(".sch__time").forEach(function (hours) {
      hours.classList.toggle("sch__time--open", open);
    });

    // в выходные строка «Сб, Вс — выходные» выделяется красным
    document.querySelectorAll(".sch__off").forEach(function (off) {
      off.classList.toggle("sch__off--today", !hoursFor(now.date));
    });

    // в нерабочее время вместо «Позвонить» — «Написать»
    var call = document.getElementById("hero-call");
    if (call) {
      if (open) {
        call.textContent = "Позвонить";
        call.setAttribute("href", "tel:+74932353070");
        call.removeAttribute("data-order");
        call.removeAttribute("data-order-kind");
        call.removeAttribute("target");
        call.removeAttribute("rel");
      } else {
        call.textContent = "Написать в VK";
        call.setAttribute("href", "https://vk.me/ivu37");
        call.setAttribute("target", "_blank");
        call.setAttribute("rel", "noopener nofollow");
      }
    }
  }

  function init() {
    renderStatus(msk());
    // раз в минуту: в 11:00 позеленеет, в 18:00 станет красным
    window.setInterval(function () {
      renderStatus(msk());
    }, 60000);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
