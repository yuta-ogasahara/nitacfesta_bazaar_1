// QR ページ: 表示中の QR が使われたか数秒ごとに確かめ、使われたら・期限が来たら次の QR に替える
(function () {
  "use strict";

  var root = document.getElementById("qr");
  if (!root || typeof qrcode !== "function") return;

  var POLL_MS = 3000;
  var canvas = document.getElementById("qr-code");
  var statusEl = document.getElementById("qr-status");
  var timerEl = document.getElementById("qr-timer");
  var current = null; // { url, ctr, expiresIn, used }
  var shownAt = 0;
  var rotateAt = 0; // この時刻を過ぎたらサーバーが次の QR を返す
  var timer = null;
  var inFlight = false;

  function draw(url) {
    var qr = qrcode(0, "M");
    qr.addData(url);
    qr.make();
    var n = qr.getModuleCount();
    var quiet = 4; // 読み取りに必要な周りの余白（4 マス）
    var cell = Math.floor(canvas.width / (n + quiet * 2));
    var offset = Math.floor((canvas.width - cell * n) / 2);
    var ctx = canvas.getContext("2d");
    ctx.fillStyle = "#fff";
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = "#000";
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (qr.isDark(r, c)) ctx.fillRect(offset + c * cell, offset + r * cell, cell, cell);
      }
    }
  }

  function setStatus(text, color) {
    statusEl.textContent = text;
    statusEl.style.color = color || "";
  }

  function load(forceNew) {
    clearTimeout(timer);
    if (inFlight || document.visibilityState === "hidden") return;
    inFlight = true;
    var url = root.dataset.api + (current ? "&cur=" + current.ctr : "") + (forceNew ? "&new=1" : "");
    fetch(url, { cache: "no-store", credentials: "same-origin" })
      .then(function (res) {
        if (!res.ok) throw new Error(String(res.status));
        return res.json();
      })
      .then(function (data) {
        var changed = !current || data.ctr !== current.ctr;
        if (changed) {
          draw(data.url);
          shownAt = Date.now();
        }
        current = data;
        rotateAt = Date.now() + (data.expiresIn - 30) * 1000;
        if (data.used) {
          setStatus("✓ 使われました。次のQRコードです", "var(--ok)");
        } else if (changed && statusEl.textContent.indexOf("✓") !== 0) {
          setStatus("読み取れます", "");
        }
        canvas.style.opacity = "1";
      })
      .catch(function () {
        setStatus("通信できません。電波を確かめてください", "var(--err)");
        canvas.style.opacity = "0.3"; // 古い QR を読み取られないよう薄くする
      })
      .then(function () {
        inFlight = false;
        timer = setTimeout(load, POLL_MS);
      });
  }

  // 「使われました」は数秒出したら通常の表示に戻す
  setInterval(function () {
    if (!current) return;
    var shownSec = (Date.now() - shownAt) / 1000;
    if (statusEl.textContent.indexOf("✓") === 0 && shownSec > 4) setStatus("読み取れます", "");
    var left = Math.max(0, Math.round((rotateAt - Date.now()) / 1000));
    timerEl.textContent = "あと" + left + "秒で新しいQRコードに変わります";
  }, 500);

  document.getElementById("qr-next").addEventListener("click", function () {
    inFlight = false;
    load(true);
  });
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") load(false);
  });

  // スタッフのスマホの画面が消えないようにする（対応していない端末では何もしない）
  function keepAwake() {
    if (navigator.wakeLock && document.visibilityState === "visible") {
      navigator.wakeLock.request("screen").catch(function () {});
    }
  }
  document.addEventListener("visibilitychange", keepAwake);
  keepAwake();

  load(true);
})();
