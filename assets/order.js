/**
 * Заказ товара: окно с телефоном.
 *
 * Вызывается из карточек и со страницы товара:
 *   window.ivuOrder("Netcraze Giga (NC-1013)", 18880)
 *
 * Заявка уходит в /callback-api.php: попадает в базу и на почту.
 */
(function () {
  "use strict";

  var CHAT = (function () { try { return "https://wa.me/" + atob("NzkwMjMxNjIyMjg=").replace(/\D+/g, "") + "?text=" + encodeURIComponent("Здравствуйте! Пишу с сайта ivu.ru"); } catch (e) { return "tel:+74932353070"; } })();
  var PHONE = "+7 4932 353070";
  var modal = null;
  var productName = "";
  var requestKind = "";
  var formToken = null;

  // метка формы: защита от ботов, которые шлют запросы напрямую
  function loadToken() {
    return fetch("/form-token.php", { cache: "no-store" })
      .then(function (r) { return r.json(); })
      .then(function (data) { formToken = data; return data; })
      .catch(function () { return null; });
  }
  loadToken();

  function money(value) {
    if (!value) {
      return "";
    }
    return String(value).replace(/\B(?=(\d{3})+(?!\d))/g, " ") + " ₽";
  }

  function build() {
    var wrap = document.createElement("div");
    wrap.className = "modal order-modal";
    wrap.setAttribute("role", "dialog");
    wrap.setAttribute("aria-modal", "true");
    wrap.setAttribute("aria-labelledby", "order-title");

    var panel = document.createElement("div");
    panel.className = "modal__panel order-modal__panel";

    var close = document.createElement("button");
    close.type = "button";
    close.className = "modal__close";
    close.setAttribute("aria-label", "Закрыть");
    close.textContent = "×";
    close.addEventListener("click", hide);
    panel.appendChild(close);

    var title = document.createElement("h2");
    title.className = "modal__title";
    title.id = "order-title";
    title.textContent = "Заказать";
    panel.appendChild(title);

    var about = document.createElement("p");
    about.className = "order-modal__about";
    panel.appendChild(about);

    var form = document.createElement("form");
    form.className = "order-form";
    form.noValidate = true;

    var hp = document.createElement("input");
    hp.type = "text";
    hp.name = "hp";
    hp.className = "hours-form__hp";
    hp.tabIndex = -1;
    hp.autocomplete = "off";
    form.appendChild(hp);

    var phoneLabel = document.createElement("label");
    phoneLabel.className = "order-form__label";
    var phoneText = document.createElement("span");
    phoneText.textContent = "Ваш телефон";
    phoneLabel.appendChild(phoneText);

    var phoneInput = document.createElement("input");
    phoneInput.type = "tel";
    phoneInput.name = "phone";
    phoneInput.className = "hours-form__input";
    phoneInput.placeholder = "+7 900 000-00-00";
    phoneInput.autocomplete = "tel";
    phoneInput.inputMode = "tel";
    phoneInput.required = true;
    phoneLabel.appendChild(phoneInput);
    form.appendChild(phoneLabel);

      var nameLabel = document.createElement("label");
      nameLabel.className = "order-form__label";
      var nameText = document.createElement("span");
      nameText.textContent = "Как к вам обращаться (необязательно)";
      nameLabel.appendChild(nameText);

      var nameInput = document.createElement("input");
      nameInput.type = "text";
      nameInput.name = "name";
      nameInput.className = "hours-form__input";
      nameInput.placeholder = "Иван";
      nameInput.autocomplete = "name";
      nameInput.maxLength = 60;
      nameLabel.appendChild(nameInput);
      form.appendChild(nameLabel);

    var emailLabel = document.createElement("label");
    emailLabel.className = "order-form__label";
    var emailText = document.createElement("span");
    emailText.textContent = "Почта для подтверждения (необязательно)";
    emailLabel.appendChild(emailText);

    var emailInput = document.createElement("input");
    emailInput.type = "email";
    emailInput.name = "email";
    emailInput.className = "hours-form__input";
    emailInput.placeholder = "you@example.ru";
    emailInput.autocomplete = "email";
    emailLabel.appendChild(emailInput);
    form.appendChild(emailLabel);

      var timeLabel = document.createElement("label");
      timeLabel.className = "order-form__label";
      var timeText = document.createElement("span");
      timeText.textContent = "Когда удобно принять звонок";
      timeLabel.appendChild(timeText);

      var timeSelect = document.createElement("select");
      timeSelect.name = "callTime";
      timeSelect.className = "hours-form__input";
      [["", "Любое время в рабочие часы"], ["11:00–14:00", "Утро, 11:00–14:00"], ["14:00–16:00", "День, 14:00–16:00"], ["16:00–18:00", "Вечер, 16:00–18:00"]].forEach(function (pair) {
        var option = document.createElement("option");
        option.value = pair[0];
        option.textContent = pair[1];
        timeSelect.appendChild(option);
      });
      timeLabel.appendChild(timeSelect);
      form.appendChild(timeLabel);

    var hint = document.createElement("p");
    hint.className = "order-form__hint";
    hint.textContent = "Перезвоним, подтвердим наличие и срок. Работаем Пн–Пт с 11:00 до 18:00.";
    form.appendChild(hint);

    var submit = document.createElement("button");
    submit.type = "submit";
    submit.className = "btn";
    submit.textContent = "Жду звонка";
    form.appendChild(submit);

    var status = document.createElement("p");
    status.className = "order-form__status";
    status.setAttribute("role", "status");
    form.appendChild(status);

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var phone = phoneInput.value.trim();
      var digits = phone.replace(/\D+/g, "");
      var name = nameInput.value.trim();
      var email = emailInput.value.trim();

      status.className = "order-form__status";
      if (digits.length < 10) {
        status.textContent = "Проверьте номер — нужно не меньше 10 цифр";
        status.classList.add("order-form__status--err");
        phoneInput.focus();
        return;
      }
      if (nameInput.required && !/\p{L}.*\p{L}/u.test(name)) {
        status.textContent = "Укажите ваше имя.";
        status.classList.add("order-form__status--err");
        nameInput.focus();
        return;
      }
      if (!emailInput.validity.valid) {
        status.textContent = "Укажите корректный адрес электронной почты.";
        status.classList.add("order-form__status--err");
        emailInput.focus();
        return;
      }

      submit.disabled = true;
      status.textContent = "Отправляем…";

      fetch("/callback-api.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          phone: phone,
          name: name,
          callTime: timeSelect.value,
          email: email,
          kind: requestKind,
          ts: formToken ? formToken.ts : 0,
          sig: formToken ? formToken.sig : "",
          note: (requestKind === "consultation" ? "Консультация с главной"
            : requestKind === "availability" ? "Уточнить наличие: " + productName
            : productName ? "Заказ: " + productName : "Заказ с сайта")
            + (timeSelect.value ? " · удобно: " + timeSelect.value : ""),
          hp: hp.value
        })
      })
        .then(function (response) { return response.json(); })
        .then(function (result) {
          if (result.error) throw new Error(result.error);
          var hadEmail = email !== "" && requestKind !== "consultation";
          form.reset();
          status.textContent = hadEmail
            ? "Заявка принята. Перезвоним в рабочее время, подтверждение отправили на почту."
            : "Заявка принята. Перезвоним в рабочее время.";
          status.classList.add("order-form__status--ok");
          submit.disabled = true;

            // цель Метрики: заявка с сайта
            if (typeof window.ym === "function" && window.__ivuMetrikaId) {
              window.ym(window.__ivuMetrikaId, "reachGoal", "order");
            }
        })
        .catch(function (error) {
          status.textContent = error.message || "Не получилось отправить. Позвоните сами.";
          status.classList.add("order-form__status--err");
          submit.disabled = false;
        });
    });

    panel.appendChild(form);

    var alt = document.createElement("p");
    alt.className = "order-modal__alt";
    var callLink = document.createElement("a");
    callLink.className = "product__link";
    callLink.href = "tel:+74932353070";
    callLink.textContent = "Или позвоните: " + PHONE;
    alt.appendChild(callLink);
    panel.appendChild(alt);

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
    return { wrap: wrap, title: title, about: about, input: phoneInput, hint: hint,
      form: form, status: status, submit: submit, timeLabel: timeLabel,
      nameInput: nameInput, nameText: nameText, emailInput: emailInput, emailText: emailText };
  }

  function show(name, price, kind) {
    if (!modal) {
      modal = build();
    }
    productName = name || "";
    requestKind = kind || "";
    var consultation = requestKind === "consultation";
    modal.title.textContent = consultation ? "Обсудить задачу"
      : requestKind === "availability" ? "Уточнить наличие" : "Заказать";
    modal.about.hidden = consultation;
    modal.about.textContent = productName + (price ? " — " + money(price) : "");
    modal.timeLabel.hidden = consultation;
    modal.nameInput.required = consultation;
    modal.emailInput.required = consultation;
    modal.nameText.textContent = consultation ? "Ваше имя" : "Как к вам обращаться (необязательно)";
    modal.emailText.textContent = consultation ? "Электронная почта" : "Почта для подтверждения (необязательно)";
    modal.form.reset();
    modal.status.textContent = "";
    modal.status.className = "order-form__status";
    modal.submit.disabled = false;
      if (modal.hint) {
        modal.hint.textContent = price || requestKind === "availability"
          ? "Перезвоним, подтвердим наличие и срок. Работаем Пн–Пт с 11:00 до 18:00."
          : "Перезвоним в рабочее время, уточним задачу и предложим удобное время. Пн–Пт с 11:00 до 18:00.";
      }
    modal.wrap.classList.add("is-open");
    window.setTimeout(function () {
      if (modal.input) {
        modal.input.focus();
      }
    }, 60);
  }

  function hide() {
    if (modal) {
      modal.wrap.classList.remove("is-open");
    }
  }

  window.ivuOrder = show;

// любая кнопка с data-order открывает то же окно:
// «Аудит ИТ-систем», «Перезвоните» и другие заявки без товара
document.addEventListener("click", function (event) {
  var trigger = event.target.closest("[data-order]");
  if (!trigger) {
    return;
  }
  event.preventDefault();
  show(trigger.getAttribute("data-order") || "Заявка с сайта",
    trigger.getAttribute("data-order-price") || "", trigger.getAttribute("data-order-kind"));
});
})();
