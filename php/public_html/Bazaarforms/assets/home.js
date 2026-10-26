// 投票画面: 使い方・1 回だけのメッセージ・古いタブの案内・投票フォーム
(function () {
  "use strict";

  var home = document.getElementById("home");
  if (!home) return;
  var HOME_URL = home.dataset.home;

  function show(el) { el.hidden = false; }
  function hide(el) { el.hidden = true; }

  // ---------------------------------------------------------------
  // 使い方（下から出てくる画面）
  // ---------------------------------------------------------------
  var howto = document.getElementById("howto");
  document.getElementById("howto-open").addEventListener("click", function () { show(howto); });
  howto.addEventListener("click", function (e) {
    // 背景か「閉じる」を押したら閉じる（中身を押しても閉じない）
    if (e.target === howto || e.target.hasAttribute("data-close")) hide(howto);
  });

  // ---------------------------------------------------------------
  // 1 回だけ出すメッセージ（投票権の獲得・投票完了など）
  // ---------------------------------------------------------------
  var flash = document.getElementById("flash");
  if (flash) {
    // 再読み込みでメッセージが残らないよう URL から ?tap= / ?voted= を消す
    window.history.replaceState(null, "", HOME_URL);
    // 別のタブに移ったら消す（古いタブに戻ったとき、また獲得したように見えないように）
    document.addEventListener("visibilitychange", function () {
      if (document.visibilityState === "hidden") hide(flash);
    });
  }

  // ---------------------------------------------------------------
  // 古いタブの案内
  //   NFC タグをタッチするたびにブラウザが新しいタブを開くため（OS の仕様で防げない）、
  //   古いタブが残っても困らないようにする。
  //   - タブに戻ってきたら、残高などが変わっていれば最新に更新する
  //   - 新しいタブが開いたら、古いタブに「閉じて大丈夫」と表示する
  // ---------------------------------------------------------------
  var REFRESH_INTERVAL_MS = 2000;
  var lastRefresh = 0;
  var sending = false; // 投票の送信中は再読み込みしない

  function refreshIfChanged(force) {
    var now = Date.now();
    if (!force && now - lastRefresh < REFRESH_INTERVAL_MS) return;
    lastRefresh = now;
    fetch(home.dataset.stateUrl, { cache: "no-store", credentials: "same-origin" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (s) {
        if (!s || sending) return;
        var changed =
          String(s.balance) !== home.dataset.balance ||
          (s.closed ? "1" : "0") !== home.dataset.closed ||
          String(s.history) !== home.dataset.history;
        if (changed) window.location.replace(HOME_URL);
      })
      .catch(function () { /* 電波が悪いときは今の表示のままにする */ });
  }

  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") refreshIfChanged(false);
  });
  window.addEventListener("pageshow", function (e) {
    if (e.persisted) refreshIfChanged(false); // 戻るボタン等でキャッシュから復元された場合
  });

  var stale = document.getElementById("stale");
  var tabId = Math.random().toString(36).slice(2);
  var channel = null;
  if (typeof BroadcastChannel !== "undefined") {
    channel = new BroadcastChannel("bz-tabs");
    channel.onmessage = function (e) {
      if (e.data && e.data.type === "newer-tab" && e.data.id !== tabId) show(stale);
    };
    channel.postMessage({ type: "newer-tab", id: tabId });
  }
  document.getElementById("stale-continue").addEventListener("click", function () {
    hide(stale);
    if (channel) channel.postMessage({ type: "newer-tab", id: tabId });
    refreshIfChanged(true);
  });

  // ---------------------------------------------------------------
  // 投票フォーム
  // ---------------------------------------------------------------
  var form = document.getElementById("vote-form");
  if (!form) return;

  var balance = Number(form.dataset.balance);
  var counts = {}; // 団体 ID → 選択中の票数
  // 同じ投票内容の再送には同じキーを使う（通信エラー後の再試行で二重投票しない）
  var idempotencyKey = null;

  var orgEls = Array.prototype.slice.call(form.querySelectorAll(".org"));
  var totalEl = document.getElementById("vote-total");
  var remainingEl = document.getElementById("vote-remaining");
  var openBtn = document.getElementById("vote-open");
  var msgEl = document.getElementById("vote-msg");
  var confirmEl = document.getElementById("vote-confirm");
  var confirmList = document.getElementById("vote-confirm-list");
  var confirmWarn = document.getElementById("vote-confirm-warn");
  var submitBtn = document.getElementById("vote-submit");
  var cancelBtn = document.getElementById("vote-cancel");

  function total() {
    var t = 0;
    for (var id in counts) t += counts[id];
    return t;
  }

  function newKey() {
    if (window.crypto && typeof window.crypto.randomUUID === "function") return window.crypto.randomUUID();
    return Date.now() + "-" + Math.random().toString(36).slice(2) + "-" + Math.random().toString(36).slice(2);
  }

  function setMessage(kind, text) {
    msgEl.className = "banner " + kind;
    msgEl.textContent = text;
    show(msgEl);
    // 確認画面の中にも出す（通信エラー時に、確認画面を開いたまま再送できるように）
    if (kind === "warn") {
      confirmWarn.textContent = text;
      show(confirmWarn);
    } else {
      hide(confirmWarn);
    }
  }

  function clearMessage() {
    hide(msgEl);
    hide(confirmWarn);
  }

  function render() {
    var t = total();
    var remaining = balance - t;
    orgEls.forEach(function (el) {
      var c = counts[el.dataset.id] || 0;
      el.querySelector(".count").textContent = String(c);
      el.querySelector('[data-delta="-1"]').disabled = c === 0 || sending;
      el.querySelector('[data-delta="1"]').disabled = remaining <= 0 || sending;
    });
    totalEl.textContent = String(t);
    remainingEl.textContent = String(remaining);
    openBtn.disabled = t === 0 || sending;
    submitBtn.disabled = sending;
    cancelBtn.disabled = sending;
    submitBtn.textContent = sending ? "送信中…" : t + "票を投票する";
  }

  function change(id, delta) {
    var cur = counts[id] || 0;
    var next = cur + delta;
    if (next < 0) return;
    if (delta > 0 && total() + delta > balance) return; // 残高超過はブロック
    idempotencyKey = null; // 内容が変わったら新しいキー
    if (next === 0) delete counts[id];
    else counts[id] = next;
    render();
  }

  orgEls.forEach(function (el) {
    el.querySelectorAll("[data-delta]").forEach(function (btn) {
      btn.addEventListener("click", function () { change(el.dataset.id, Number(btn.dataset.delta)); });
    });
  });

  function openConfirm() {
    confirmList.textContent = "";
    orgEls.forEach(function (el) {
      var c = counts[el.dataset.id] || 0;
      if (c === 0) return;
      var li = document.createElement("li");
      li.appendChild(document.createTextNode(el.dataset.name + "："));
      var strong = document.createElement("strong");
      strong.textContent = c + "票";
      li.appendChild(strong);
      confirmList.appendChild(li);
    });
    show(confirmEl);
  }

  function closeConfirm() {
    if (!sending) hide(confirmEl);
  }

  openBtn.addEventListener("click", openConfirm);
  cancelBtn.addEventListener("click", closeConfirm);
  confirmEl.addEventListener("click", function (e) {
    if (e.target === confirmEl) closeConfirm();
  });

  /** 画面を最新にして、理由をメッセージで出す */
  function reloadWith(err) {
    window.location.replace(HOME_URL + "?err=" + encodeURIComponent(err));
  }

  function submit() {
    var t = total();
    if (sending || t === 0 || t > balance) return;
    sending = true;
    clearMessage();
    render();
    if (!idempotencyKey) idempotencyKey = newKey();

    var allocations = [];
    orgEls.forEach(function (el) {
      var c = counts[el.dataset.id] || 0;
      if (c > 0) allocations.push({ organizationId: Number(el.dataset.id), count: c });
    });

    fetch(form.dataset.api, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ idempotencyKey: idempotencyKey, allocations: allocations }),
    })
      .then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (body) {
          return { ok: res.ok, body: body };
        });
      })
      .then(function (r) {
        var status = r.body && r.body.status;
        if (r.ok && (status === "ok" || status === "duplicate")) {
          // 残高が 0 になるとフォームごと消えるので、完了メッセージはページ側で出す
          // n は送信ごとの番号。続けて同じ票数を投票しても、メッセージを出し直せるようにする
          window.location.replace(HOME_URL + "?voted=" + t + "&n=" + Date.now());
          return; // 画面が切り替わるまでボタンは押せないままにする
        }
        if (status === "insufficient" || status === "closed" || status === "invalid") {
          reloadWith(status);
          return;
        }
        sending = false;
        setMessage("warn", "通信エラーが発生しました。もう一度投票してください。二重投票にはなりません。");
        render();
      })
      .catch(function () {
        sending = false;
        setMessage("warn", "通信エラーが発生しました。電波の良い場所で、もう一度投票してください。二重投票にはなりません。");
        render();
      });
  }

  submitBtn.addEventListener("click", submit);
  render();
})();
