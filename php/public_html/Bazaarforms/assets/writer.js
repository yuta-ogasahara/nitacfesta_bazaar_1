// 新品タグの書き込みの画面。タグを置く → 仕上げる → 外すのを待つ、をくり返す
(function () {
  "use strict";
  var root = document.getElementById("writer");
  if (!root) return;
  var $ = function (id) { return document.getElementById("writer-" + id); };
  if (!navigator.usb) {
    document.getElementById("unsupported").hidden = false;
    $("start").disabled = true;
    return;
  }

  var running = false;
  var writing = false;
  var written = {};

  function show(kind, big, small) {
    $("status").dataset.kind = kind;
    $("big").textContent = big;
    $("small").textContent = small || "";
  }
  function sleep(ms) {
    return new Promise(function (ok) { setTimeout(ok, ms); });
  }

  function poster(assign) {
    return async function (body) {
      var res;
      try {
        res = await fetch(root.dataset.api, {
          method: "POST", credentials: "same-origin", cache: "no-store",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(Object.assign({ assign: assign }, body)),
        });
      } catch (e) {
        throw Object.assign(new Error("インターネットにつながりません。つながったら、タグを置き直してください。"), { shown: true });
      }
      var data = await res.json().catch(function () { return {}; });
      if (!res.ok || data.error) {
        throw Object.assign(new Error(data.error || "サーバーでエラーが起きました（" + res.status + "）。ページを再読み込みしてください。"), { shown: true });
      }
      return data;
    };
  }

  /** タグが外されるまで待つ。読み取りの失敗で早とちりしないよう、2 回続けて見えなければ外れたとする */
  async function waitRemoved(reader) {
    for (var miss = 0; running && miss < 2; ) {
      await sleep(200);
      miss = (await reader.sense()) ? 0 : miss + 1;
    }
  }

  async function loop(reader, post) {
    var next = ["wait", "タグを置いてください", ""];
    while (running) {
      show.apply(null, next);
      var tag = null;
      while (running && !(tag = await reader.sense())) await sleep(200);
      if (!running) return;
      if (!(tag.sak & 0x20)) {
        show("err", "使えないタグです", "NTAG 424 DNA ではありません。外してください。");
      } else {
        show("busy", "書き込み中…", "タグを動かさないでください");
        writing = true;
        try {
          var done = await writeTag(reader, post);
          if (!written[done.uid]) {
            written[done.uid] = true;
            var li = document.createElement("li");
            li.textContent = done.name + "（UID " + done.uid + "）" + (done.isNew ? "" : " 登録済みのタグ");
            $("list").appendChild(li);
            $("count").textContent = $("list").children.length;
          }
          show("ok", done.name, "完了しました。タグを外して「" + done.name + "」のシールを貼り、次のタグを置いてください");
        } catch (e) {
          if (e.name === "TagLost") show("err", "タグが外れました", "置き直してください。続きから書き込みます");
          else if (e.shown) show("err", "失敗しました", e.message);
          else throw e;
        } finally {
          writing = false;
        }
      }
      await waitRemoved(reader);
      // 完了・失敗の表示は、次のタグを置くまで残す
      next = [$("status").dataset.kind, $("big").textContent, $("small").textContent];
    }
  }

  $("start").addEventListener("click", async function () {
    var reader;
    try {
      reader = await RcS380.request(navigator.usb);
    } catch (e) {
      if (e.name === "NotFoundError") return; // 選ばずに閉じた
      throw e;
    }
    var assign = root.querySelector("input[name=assign]:checked").value;
    $("setup").hidden = true;
    $("status").hidden = false;
    $("result").hidden = false;
    show("busy", "リーダーにつないでいます…");
    running = true;
    try {
      await reader.open();
      await loop(reader, poster(assign));
      $("status").hidden = true;
    } catch (e) {
      console.error(e);
      show("err", "リーダーが使えません", "リーダーを挿し直して、もう一度「始める」を押してください。直らないときは、下の「つながらないとき」を見てください。（" + e.message + "）");
    }
    running = false;
    await reader.close();
    $("setup").hidden = false;
  });

  $("stop").addEventListener("click", function () { running = false; });
  window.addEventListener("beforeunload", function (e) { if (writing) e.preventDefault(); });
})();
