<?php
/**
 * Счётчик Яндекс.Метрики — отдаётся как внешний скрипт.
 *
 * Подключается во всех страницах строкой:
 *   <script src="/metrika.php" defer></script>
 *
 * Пока номер счётчика не задан (YANDEX_METRIKA в data/config.php),
 * файл отдаёт пустой скрипт — сайт работает как раньше.
 */

declare(strict_types=1);

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=600');

$config = dirname(__DIR__) . '/data/config.php';
if (is_file($config)) {
    require_once $config;
}

$id = defined('YANDEX_METRIKA') ? preg_replace('/\D+/', '', (string) YANDEX_METRIKA) : '';
if ($id === '') {
    // счётчик не настроен — ничего не выводим
    exit("/* Метрика не настроена */\n");
}

$idJson = json_encode($id, JSON_UNESCAPED_SLASHES);
?>
(function () {
  "use strict";
  var id = <?= $idJson ?>;
  if (!id) { return; }

  // если счётчик уже вставлен вручную — второй раз не грузим
  if (window.__ivuMetrikaLoaded) { return; }
  window.__ivuMetrikaLoaded = true;
  window.__ivuMetrikaId = id;

  (function (m, e, t, r, i, k, a) {
    m[i] = m[i] || function () { (m[i].a = m[i].a || []).push(arguments); };
    m[i].l = 1 * new Date();
    k = e.createElement(t); a = e.getElementsByTagName(t)[0];
    k.async = 1; k.src = r; a.parentNode.insertBefore(k, a);
  })(window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");

  ym(id, "init", {
    clickmap: true,
    trackLinks: true,
    accurateTrackBounce: true,
    webvisor: true
  });

  // noscript-пиксель
  var img = document.createElement("img");
  img.src = "https://mc.yandex.ru/watch/" + id;
  img.style.position = "absolute";
  img.style.left = "-9999px";
  img.alt = "";
  document.addEventListener("DOMContentLoaded", function () {
    document.body.appendChild(img);
  });
})();
