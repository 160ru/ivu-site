(function () {
  "use strict";

  var blocks = document.querySelectorAll("[data-vote-block]");
  if (!blocks.length) {
    return;
  }

  blocks.forEach(function (block) {
    var type = block.dataset.type || "post";
    var id = parseInt(block.dataset.id, 10) || 0;
    var auth = block.dataset.auth === "1";
    var my = parseInt(block.dataset.my, 10) || 0;
    var likes = parseInt(block.dataset.likes, 10) || 0;
    var dislikes = parseInt(block.dataset.dislikes, 10) || 0;

    var buttons = block.querySelectorAll("[data-vote-btn]");
    var hint = block.querySelector("[data-vote-hint]");
    var likeCount = block.querySelector('[data-vote-count="1"]');
    var dislikeCount = block.querySelector('[data-vote-count="-1"]');

    if (!id) {
      return;
    }

    function paint() {
      if (likeCount) {
        likeCount.textContent = String(likes);
      }
      if (dislikeCount) {
        dislikeCount.textContent = String(dislikes);
      }
      buttons.forEach(function (button) {
        var value = parseInt(button.dataset.voteBtn, 10) || 0;
        var active = value === my;
        button.classList.toggle("vote__btn--on", active);
        button.setAttribute("aria-pressed", active ? "true" : "false");
      });
    }

    function setHint(text) {
      if (hint) {
        hint.textContent = text;
      }
    }

    function askLogin() {
      if (typeof window.ivuOpenLogin === "function") {
        window.ivuOpenLogin();
        return;
      }
      var back = encodeURIComponent(window.location.pathname + window.location.search);
      window.location.href = "/auth.php?action=start&return=" + back;
    }

    function send(value) {
      if (!auth) {
        askLogin();
        return;
      }

      buttons.forEach(function (button) {
        button.disabled = true;
      });
      setHint("Отправляем…");

      fetch("/votes-api.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "same-origin",
        body: JSON.stringify({ type: type, id: id, value: value })
      })
        .then(function (response) {
          return response.json().then(function (data) {
            return { ok: response.ok, data: data };
          });
        })
        .then(function (result) {
          if (!result.ok || !result.data.ok) {
            throw new Error((result.data && result.data.error) || "Не удалось сохранить голос");
          }
          likes = result.data.counts.likes;
          dislikes = result.data.counts.dislikes;
          my = result.data.counts.my;
          paint();
          if (my === 1) {
            setHint("Ваш голос: полезно. Спасибо!");
          } else if (my === -1) {
            setHint("Ваш голос: не полезно. Спасибо, это помогает.");
          } else {
            setHint("Голос снят.");
          }
        })
        .catch(function (error) {
          setHint(error.message || "Не удалось сохранить голос");
        })
        .then(function () {
          buttons.forEach(function (button) {
            button.disabled = false;
          });
        });
    }

    buttons.forEach(function (button) {
      button.addEventListener("click", function () {
        var value = parseInt(button.dataset.voteBtn, 10) || 0;
        send(my === value ? 0 : value);
      });
    });

    paint();
  });
})();
