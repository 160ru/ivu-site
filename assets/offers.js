(function () {
  "use strict";

  var block = document.querySelector("[data-offer-block]");
  if (!block) {
    return;
  }

  var openBtn = block.querySelector("[data-offer-open]");
  var closeBtn = block.querySelector("[data-offer-close]");
  var form = block.querySelector("[data-offer-form]");
  var status = block.querySelector("[data-offer-status]");
  var best = block.querySelector(".offer__best");
  var itemId = parseInt(block.dataset.item, 10) || 0;

  function show(el, visible) {
    if (el) {
      el.hidden = !visible;
    }
  }

  function setStatus(text, isError) {
    if (!status) {
      return;
    }
    status.textContent = text;
    status.className = "offer__status" + (isError ? " offer__status--err" : "");
  }

  function paintBest(max, count) {
    if (!best) {
      return;
    }
    if (max > 0) {
      best.classList.remove("offer__best--empty");
      best.innerHTML = "Лучшее предложение: <strong>" + max.toLocaleString("ru-RU") + " ₽</strong>" +
        (count > 1 ? " · предложений: " + count : "");
    }
  }

  if (openBtn) {
    openBtn.addEventListener("click", function () {
      show(form, true);
      show(openBtn, false);
      setStatus("", false);
      var amount = form ? form.querySelector('input[name="amount"]') : null;
      if (amount) {
        amount.focus();
      }
    });
  }

  if (closeBtn) {
    closeBtn.addEventListener("click", function () {
      show(form, false);
      show(openBtn, true);
    });
  }

  if (!form) {
    return;
  }

  form.addEventListener("submit", function (event) {
    event.preventDefault();

    var submitBtn = form.querySelector('button[type="submit"]');
    var payload = {
      item: itemId,
      amount: parseInt((form.querySelector('input[name="amount"]') || {}).value, 10) || 0,
      name: (form.querySelector('input[name="name"]') || {}).value || "",
      contact: (form.querySelector('input[name="contact"]') || {}).value || "",
      comment: (form.querySelector('textarea[name="comment"]') || {}).value || "",
      hp: (form.querySelector('input[name="hp"]') || {}).value || ""
    };

    if (submitBtn) {
      submitBtn.disabled = true;
    }
    setStatus("Отправляем…", false);

    fetch("/offers-api.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      credentials: "same-origin",
      body: JSON.stringify(payload)
    })
      .then(function (response) {
        return response.json().then(function (data) {
          return { ok: response.ok, data: data };
        });
      })
      .then(function (result) {
        if (!result.ok || !result.data.ok) {
          throw new Error((result.data && result.data.error) || "Не удалось отправить предложение");
        }
        paintBest(result.data.max, result.data.count);
        form.reset();
        show(form, false);
        show(openBtn, true);
        setStatus("Спасибо! Предложение получили, свяжемся и обсудим.", false);
      })
      .catch(function (error) {
        setStatus(error.message || "Не удалось отправить предложение", true);
      })
      .then(function () {
        if (submitBtn) {
          submitBtn.disabled = false;
        }
      });
  });
})();
