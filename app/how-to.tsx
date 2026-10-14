"use client";

import { useState } from "react";

const STEPS = [
  { title: "バザーで商品を買う", body: "お店で食品などを購入します。" },
  {
    title: "スマホをタッチする",
    body: "お店にある「投票用タグ」にスマホをかざし、画面に出てきた通知（リンク）を開きます。",
  },
  {
    title: "票をゲット！",
    body: "1回タッチするごとに「1票」もらえます。いろんなお店を回って、票をたくさん貯めることもできます。",
  },
  {
    title: "好きな団体に投票する",
    body: "この画面から、一番おいしかった・応援したいお店に貯めた票を投票してください！",
  },
];

/** 「使い方」ボタン。押すと投票のしかたを下から出てくる画面で表示する */
export default function HowTo() {
  const [open, setOpen] = useState(false);

  return (
    <>
      <div className="howto-open">
        <button type="button" onClick={() => setOpen(true)}>
          使い方
        </button>
      </div>

      {open && (
        <div className="modal-bg" role="dialog" aria-modal="true" aria-labelledby="howto-title" onClick={() => setOpen(false)}>
          <div className="modal howto" onClick={(e) => e.stopPropagation()}>
            <h2 id="howto-title" style={{ marginTop: 0 }}>バザー王 投票のしかた</h2>
            <ol className="howto-steps">
              {STEPS.map((s, i) => (
                <li key={s.title}>
                  <span className="howto-num">{i + 1}</span>
                  <div>
                    <div className="howto-title">{s.title}</div>
                    <p>{s.body}</p>
                  </div>
                </li>
              ))}
            </ol>
            <div className="actions">
              <button className="btn" type="button" onClick={() => setOpen(false)}>
                閉じる
              </button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
