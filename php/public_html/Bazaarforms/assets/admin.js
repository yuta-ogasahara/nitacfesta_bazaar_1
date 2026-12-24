// 管理画面: 集計の自動更新・投票の締め切り / 再開・不正が疑われるセッション
(function () {
  "use strict";

  var root = document.getElementById("admin");
  if (!root) return;
  var urls = root.dataset;

  // DB の負荷を抑えるため 10 秒間隔。タブが裏にある間は更新しない
  var POLL_MS = 10000;

  function fmt(ts) {
    if (!ts) return "";
    return new Date(ts).toLocaleString("ja-JP", { hour12: false });
  }

  /** 要素を作る。children は文字列（テキストとして入る）か要素 */
  function el(tag, attrs, children) {
    var e = document.createElement(tag);
    for (var k in attrs || {}) {
      if (k === "style") e.style.cssText = attrs[k];
      else if (k === "onclick") e.addEventListener("click", attrs[k]);
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k] === true ? "" : attrs[k]);
    }
    (children || []).forEach(function (c) {
      if (c === null || c === undefined || c === false) return;
      e.appendChild(typeof c === "string" || typeof c === "number" ? document.createTextNode(String(c)) : c);
    });
    return e;
  }

  function exportLink(type, label) {
    return el("a", { href: urls.exportUrl + "?type=" + type }, [label]);
  }

  function getJson(url, init) {
    return fetch(url, Object.assign({ cache: "no-store", credentials: "same-origin" }, init || {})).then(function (res) {
      if (!res.ok) throw new Error(String(res.status));
      return res.json();
    });
  }

  // ---------------------------------------------------------------
  // 画面の組み立て。自動更新で書き換わる部分と、操作中の状態を持つ部分（締め切りの確認・不正調査）を分ける
  // ---------------------------------------------------------------
  var dashboard = document.getElementById("dashboard");
  var stats = null;
  var loadError = false;

  var updatedEl = el("p", { class: "center", style: "color:var(--muted);font-size:0.85rem" });
  var votingEl = el("section", { class: "card voting" });
  var kpisEl = el("section", { class: "card kpis" });
  var linksEl = el("section", { class: "card links" }, [
    el("strong", {}, ["CSVエクスポート："]),
    exportLink("organizations", "団体別得票"),
    exportLink("stores", "店舗別タップ"),
    exportLink("suspicious", "要注意セッション"),
    exportLink("excluding_high", "「高」の票を除いた得票"),
    exportLink("taps", "全タップ"),
    exportLink("votes", "全投票"),
  ]);
  var orgsBody = el("tbody");
  var storesBody = el("tbody");
  var gridEl = el("div", { class: "grid" }, [
    el("section", { class: "card" }, [
      el("h2", { style: "margin-top:0" }, ["団体別 得票数"]),
      el("table", {}, [
        el("thead", {}, [el("tr", {}, [el("th", {}, ["#"]), el("th", {}, ["団体"]), el("th", { class: "num" }, ["得票"]), el("th", { style: "width:35%" })])]),
        orgsBody,
      ]),
    ]),
    el("section", { class: "card" }, [
      el("h2", { style: "margin-top:0" }, ["店舗（タグUID）別 タップ数"]),
      el("table", {}, [
        el("thead", {}, [el("tr", {}, [el("th", {}, ["店舗 / UID"]), el("th", { class: "num" }, ["タップ"]), el("th", { class: "num" }, ["人数"]), el("th", { style: "width:25%" })])]),
        storesBody,
      ]),
    ]),
  ]);
  var suspiciousEl = el("section", { class: "card" });
  var built = false;

  function bar(ratio) {
    return el("div", { class: "bar", style: "width:" + ratio * 100 + "%" });
  }

  function renderStats() {
    if (!stats) {
      dashboard.querySelector("#dashboard-loading").textContent = loadError ? "読み込みに失敗しました。再試行中…" : "読み込み中…";
      return;
    }
    if (!built) {
      dashboard.textContent = "";
      [updatedEl, votingEl, kpisEl, linksEl, gridEl, suspiciousEl].forEach(function (e) { dashboard.appendChild(e); });
      renderSuspicious();
      built = true;
    }

    updatedEl.textContent = (loadError ? "⚠ 更新失敗（再試行中）・" : "") + "最終更新 " + fmt(stats.generated_at) + "（" + POLL_MS / 1000 + "秒ごとに自動更新）";
    renderVoting();

    var s = stats.summary;
    kpisEl.textContent = "";
    [[s.votes, "総投票数"], [s.taps, "総タップ数（付与済み投票権）"], [s.unused_balance, "未使用の投票権"], [s.sessions, "参加セッション数"]].forEach(function (kv) {
      kpisEl.appendChild(el("div", { class: "kpi" }, [el("div", { class: "v" }, [kv[0]]), el("div", { class: "k" }, [kv[1]])]));
    });

    var maxVotes = Math.max.apply(null, [1].concat(stats.organizations.map(function (o) { return o.votes; })));
    orgsBody.textContent = "";
    stats.organizations.forEach(function (o, i) {
      orgsBody.appendChild(el("tr", { style: o.is_active ? null : "opacity:0.5" }, [
        el("td", {}, [i + 1]),
        el("td", {}, [o.name + (o.is_active ? "" : "（無効）")]),
        el("td", { class: "num" }, [o.votes]),
        el("td", {}, [bar(o.votes / maxVotes)]),
      ]));
    });

    var maxTaps = Math.max.apply(null, [1].concat(stats.stores.map(function (x) { return x.taps; })));
    storesBody.textContent = "";
    stats.stores.forEach(function (x) {
      storesBody.appendChild(el("tr", {}, [
        el("td", {}, [x.name === null || x.name === undefined ? "（未登録）" : x.name, el("br"), el("code", { style: "font-size:0.75rem" }, [x.uid])]),
        el("td", { class: "num" }, [x.taps]),
        el("td", { class: "num" }, [x.sessions]),
        el("td", {}, [bar(x.taps / maxTaps)]),
      ]));
    });
    if (stats.stores.length === 0) storesBody.appendChild(el("tr", {}, [el("td", { colspan: 4 }, ["まだタップはありません"])]));
  }

  // ---------------------------------------------------------------
  // 自動更新
  // ---------------------------------------------------------------
  var timer;
  var inFlight = false; // 通信中に再度呼ばれて更新ループが二重にならないように
  function load() {
    clearTimeout(timer);
    if (inFlight || document.visibilityState === "hidden") return; // 非表示中は止め、表示に戻ったら再開
    inFlight = true;
    getJson(urls.statsUrl)
      .then(function (data) {
        stats = data;
        loadError = false;
      })
      .catch(function () { loadError = true; })
      .then(function () {
        inFlight = false;
        renderStats();
        timer = setTimeout(load, POLL_MS);
      });
  }
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") load();
  });

  // ---------------------------------------------------------------
  // 投票の締め切り / 再開。誤操作を防ぐため確認画面を挟む
  // ---------------------------------------------------------------
  var votingConfirming = false;
  var votingSending = false;
  var votingError = false;

  function setVoting(state) {
    stats.voting = state;
    renderVoting();
  }

  function applyVoting(next) {
    votingSending = true;
    votingError = false;
    renderVoting();
    getJson(urls.votingUrl, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ closed: next }),
    })
      .then(function (state) {
        votingConfirming = false;
        votingSending = false;
        setVoting(state);
      })
      .catch(function () {
        votingError = true;
        votingSending = false;
        renderVoting();
      });
  }

  function renderVoting() {
    var v = stats.voting;
    var next = !v.closed; // 押したときに切り替わる先
    votingEl.className = "card voting " + (v.closed ? "closed" : "open");
    votingEl.textContent = "";

    votingEl.appendChild(el("div", { class: "voting-row" }, [
      el("div", {}, [
        el("div", { class: "voting-label" }, ["投票の受付"]),
        el("div", { class: "voting-state" }, [v.preparing ? "準備中（まだ受け付けていません）" : v.closed ? "締め切り済み（" + fmt(v.closed_at) + "）" : "受付中"]),
      ]),
      el("button", {
        class: "btn" + (v.closed ? " secondary" : ""),
        type: "button",
        style: "width:auto;padding:10px 18px;font-size:0.95rem",
        onclick: function () { votingConfirming = true; votingError = false; renderVoting(); },
      }, [v.preparing ? "投票の受付を始める" : v.closed ? "受付を再開する" : "投票を締め切る"]),
    ]));

    if (v.closed && !v.preparing) {
      votingEl.appendChild(el("p", { class: "voting-note" }, [
        "結果を確定するため、", exportLink("organizations", "団体別得票"), "と", exportLink("votes", "全投票"), "の CSV を保存してください。",
      ]));
    }

    if (!votingConfirming) return;
    var cancel = function () { if (!votingSending) { votingConfirming = false; renderVoting(); } };
    var modal = el("div", { class: "modal stale" }, [
      el("h2", { style: "margin-top:0" }, [next ? "投票を締め切りますか？" : v.preparing ? "投票の受付を始めますか？" : "投票の受付を再開しますか？"]),
      next
        ? el("ul", {}, [
            el("li", {}, ["来場者は投票できなくなります（処理中の投票は完了を待ってから締め切ります）"]),
            el("li", {}, ["タグにタッチしても投票権はもらえず、「投票は締め切りました」と表示されます"]),
            el("li", {}, ["誤って押した場合は「受付を再開する」で元に戻せます"]),
          ])
        : el("p", {}, ["来場者がタッチで投票権をもらい、投票できるようになります。"]),
      votingError ? el("div", { class: "banner err" }, ["切り替えに失敗しました。もう一度お試しください。"]) : null,
      el("div", { class: "actions" }, [
        el("button", { class: "btn", type: "button", disabled: votingSending, onclick: function () { applyVoting(next); } }, [
          votingSending ? "切り替え中…" : next ? "締め切る" : v.preparing ? "始める" : "再開する",
        ]),
        el("button", { class: "btn secondary", type: "button", disabled: votingSending, onclick: cancel }, ["キャンセル"]),
      ]),
    ]);
    var bg = el("div", { class: "modal-bg stale-bg", role: "dialog", "aria-modal": "true" }, [modal]);
    bg.addEventListener("click", function (e) { if (e.target === bg) cancel(); });
    votingEl.appendChild(bg);
  }

  // ---------------------------------------------------------------
  // 不正が疑われるセッション。集計が重いので、ボタンを押したときだけ取得する
  // ---------------------------------------------------------------
  var susResult = null;
  var susLoading = false;
  var susError = false;

  function checkSuspicious() {
    susLoading = true;
    susError = false;
    renderSuspicious();
    getJson(urls.suspiciousUrl)
      .then(function (r) { susResult = r; })
      .catch(function () { susError = true; })
      .then(function () {
        susLoading = false;
        renderSuspicious();
      });
  }

  function renderSuspicious() {
    var t = susResult && susResult.thresholds;
    suspiciousEl.textContent = "";
    suspiciousEl.appendChild(el("h2", { style: "margin-top:0" }, ["不正が疑われるセッション"]));
    suspiciousEl.appendChild(el("div", { style: "font-size:0.85rem;color:var(--muted);margin-top:0" }, t
      ? [
          el("div", {}, ["条件（「高」から順に表示）"]),
          el("ul", { style: "margin:4px 0;padding-left:1.4em" }, [
            el("li", {}, [levelBadge("high"), " 同じ店舗のタグに" + Math.round(t.sameStoreWindowSec / 60 * 10) / 10 + "分以内で" + t.sameStoreBurst + "回以上"]),
            el("li", {}, [levelBadge("high"), " " + t.selfVoteMinTaps + "回以上タッチし、その" + t.selfVotePercent + "%以上が1店舗で、票の" + t.selfVotePercent + "%以上をその店舗に投票"]),
            el("li", {}, [levelBadge("mid"), " 同じ店舗のタグに合計" + t.sameStoreTotal + "回以上"]),
            el("li", {}, [levelBadge("mid"), " 別の店舗へ" + t.minMoveSec + "秒未満で続けてタッチ"]),
            el("li", {}, [levelBadge("info"), " 合計" + t.totalTaps + "回以上タッチ"]),
          ]),
          el("div", {}, ["表示されたセッションが不正だとは限りません。理由とタップの履歴を見て判断してください。"]),
        ]
      : ["集計が重いため自動更新しません。必要なときにボタンを押してください。"]));
    suspiciousEl.appendChild(el("p", {}, [
      el("button", {
        class: "btn",
        type: "button",
        style: "width:auto;padding:8px 16px;font-size:0.95rem",
        disabled: susLoading,
        onclick: checkSuspicious,
      }, [susLoading ? "集計中…" : susResult ? "もう一度調べる" : "調べる"]),
      susResult ? el("span", { style: "margin-left:12px;font-size:0.85rem;color:var(--muted)" }, [fmt(susResult.generated_at) + " 時点"]) : null,
      susError ? el("span", { style: "margin-left:12px;color:var(--err)" }, ["取得に失敗しました"]) : null,
    ]));
    if (!susResult) return;

    var body = el("tbody");
    susResult.items.forEach(function (s) {
      var open = susOpen[s.session] === true;
      body.appendChild(el("tr", {}, [
        el("td", { style: "white-space:nowrap" }, [levelBadge(s.level), el("br"), el("code", { style: "font-size:0.75rem" }, [s.session])]),
        el("td", { style: "font-size:0.85rem;min-width:18em" }, [el("ul", { style: "margin:0;padding-left:1.1em" }, s.reasons.map(function (r) {
          return el("li", { style: r.level === "high" ? "font-weight:700" : null }, [r.text]);
        }))]),
        el("td", { class: "num" }, [s.taps]),
        el("td", { class: "num" }, [s.balance]),
        el("td", {}, [chips(s.tap_stores, "#e7f0fd", "#0f3f80", "タップなし")]),
        el("td", {}, [chips(s.votes_by_org, "#fde8ef", "#8a1538", "まだ投票していない")]),
        el("td", {}, [
          el("button", {
            class: "btn secondary",
            type: "button",
            style: "width:auto;padding:4px 10px;font-size:0.8rem;white-space:nowrap",
            onclick: function () { susOpen[s.session] = !open; renderSuspicious(); },
          }, [open ? "閉じる" : "タップの履歴"]),
        ]),
      ]));
      if (open) body.appendChild(el("tr", {}, [el("td", { colspan: 7, style: "background:var(--card-alt, #f7f7f7)" }, [tapLog(s)])]));
    });
    if (susResult.items.length === 0) body.appendChild(el("tr", {}, [el("td", { colspan: 7 }, ["該当なし"])]));
    suspiciousEl.appendChild(el("div", { style: "overflow-x:auto" }, [
      el("table", {}, [
        el("thead", {}, [el("tr", {}, [
          el("th", {}, ["段階"]),
          el("th", {}, ["理由"]),
          el("th", { class: "num", style: "white-space:nowrap" }, ["合計タップ"]),
          el("th", { class: "num", style: "white-space:nowrap" }, ["残高"]),
          el("th", {}, ["どこでタップしたか"]),
          el("th", {}, ["どこに投票したか"]),
          el("th", {}),
        ])]),
        body,
      ]),
    ]));
    if (susResult.excluding_high) suspiciousEl.appendChild(excludingHigh(susResult.excluding_high));
  }

  /** 「高」のセッションの票を除いた団体別得票。元の得票・除く票・除いた後を並べ、順位が変わる団体を目立たせる */
  function excludingHigh(x) {
    var originalRank = {};
    x.organizations.slice().sort(function (a, b) { return b.votes - a.votes || a.id - b.id; }).forEach(function (o, i, list) {
      originalRank[o.id] = i > 0 && list[i - 1].votes === o.votes ? originalRank[list[i - 1].id] : i + 1;
    });
    var body = el("tbody", {}, x.organizations.map(function (o) {
      var moved = originalRank[o.id] !== o.rank;
      return el("tr", { style: (o.excluded > 0 ? "background:#fdecea;" : "") + (o.is_active ? "" : "opacity:0.5") }, [
        el("td", { class: "num" }, [String(o.rank)]),
        el("td", {}, [o.name, moved ? el("span", { style: "margin-left:6px;font-size:0.8rem;color:var(--muted)" }, ["（元は" + originalRank[o.id] + "位）"]) : null]),
        el("td", { class: "num" }, [o.votes]),
        el("td", { class: "num", style: o.excluded > 0 ? "color:var(--err);font-weight:700" : "color:var(--muted)" }, [o.excluded > 0 ? "−" + o.excluded : "0"]),
        el("td", { class: "num", style: "font-weight:700" }, [o.adjusted]),
      ]);
    }));
    return el("div", { style: "margin-top:20px" }, [
      el("h3", { style: "margin:0 0 4px" }, ["「高」の票を除いた集計"]),
      el("p", { style: "font-size:0.85rem;color:var(--muted);margin:0 0 8px" }, [
        x.sessions === 0
          ? "「高」と判定されたセッションはありません。"
          : levelBadge("high"),
        x.sessions === 0 ? null : " と判定された " + x.sessions + " セッションの票（合計 " + x.votes + " 票）を除いた場合の順位です。" +
          "判定は目安なので、実際に除くかどうかは理由とタップの履歴を見て決めてください。",
        " ",
        exportLink("excluding_high", "CSV で保存"),
      ]),
      el("div", { style: "overflow-x:auto" }, [
        el("table", {}, [
          el("thead", {}, [el("tr", {}, [
            el("th", { class: "num" }, ["順位"]),
            el("th", {}, ["団体"]),
            el("th", { class: "num", style: "white-space:nowrap" }, ["得票"]),
            el("th", { class: "num", style: "white-space:nowrap" }, ["「高」の票"]),
            el("th", { class: "num", style: "white-space:nowrap" }, ["除いた後"]),
          ])]),
          body,
        ]),
      ]),
    ]);
  }

  var susOpen = {}; // 履歴を開いているセッション

  var LEVELS = {
    high: ["高", "#c62828", "#fff"],
    mid: ["中", "#ef8a00", "#fff"],
    info: ["参考", "#e0e0e0", "#333"],
  };

  /** 要注意の段階（高・中・参考）の札 */
  function levelBadge(level) {
    var l = LEVELS[level] || LEVELS.info;
    return el("span", { style: "display:inline-block;background:" + l[1] + ";color:" + l[2] + ";border-radius:6px;padding:1px 8px;font-size:0.8rem;font-weight:700" }, [l[0]]);
  }

  /** 「店舗名 ×回数」を、回数の多い順に色付きの札で並べる */
  function chips(list, bg, fg, emptyText) {
    if (!list || list.length === 0) return el("span", { style: "color:var(--muted);font-size:0.85rem" }, [emptyText]);
    return el("div", { style: "display:flex;flex-wrap:wrap;gap:4px" }, list.map(function (p) {
      return el("span", { style: "background:" + bg + ";color:" + fg + ";border-radius:999px;padding:2px 9px;font-size:0.85rem;white-space:nowrap" }, [
        p.name + " ", el("b", {}, ["×" + p.count]),
      ]);
    }));
  }

  /** タップの履歴（時刻・店舗・前のタップからの間隔）。短い間隔は赤く目立たせる */
  function tapLog(s) {
    var log = s.tap_log || [];
    if (log.length === 0) return el("span", {}, ["タップの記録はありません"]);
    var rows = log.map(function (t, i) {
      var gap = i === 0 ? null : (new Date(t.at) - new Date(log[i - 1].at)) / 1000;
      var fast = gap !== null && gap < 60; // 1 回の買い物で 1 回なので、1 分未満の連続は目立たせる
      return el("tr", {}, [
        el("td", { class: "num" }, [i + 1]),
        el("td", { style: "white-space:nowrap" }, [fmt(t.at)]),
        el("td", {}, [t.store]),
        el("td", { class: "num", style: fast ? "color:var(--err);font-weight:700" : "color:var(--muted)" }, [
          gap === null ? "—" : gap < 60 ? Math.round(gap) + "秒後" : Math.round(gap / 60) + "分後",
        ]),
      ]);
    });
    return el("div", {}, [
      el("div", { style: "font-size:0.85rem;margin-bottom:4px" }, ["タップの履歴（" + log.length + "回）。前のタップから1分未満は赤字"]),
      el("table", { style: "font-size:0.85rem;width:auto;min-width:50%" }, [
        el("thead", {}, [el("tr", {}, [el("th", { class: "num" }, ["#"]), el("th", {}, ["日時"]), el("th", {}, ["店舗"]), el("th", { class: "num" }, ["間隔"])])]),
        el("tbody", {}, rows),
      ]),
    ]);
  }

  load();
})();
