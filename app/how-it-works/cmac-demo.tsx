"use client";

import { useEffect, useState } from "react";
import { computeSunMacSteps, type SunMacSteps } from "@/lib/cmac-web";

// NXP AN12196 の例で使われているデモ用の鍵（全ゼロ）。本番の鍵とは無関係
const DEMO_KEY = "00000000000000000000000000000000";
const UID_RE = /^[0-9A-F]{14}$/;

function bytes(hex: string) {
  return hex.match(/../g) ?? [];
}

export default function CmacDemo() {
  const [uid, setUid] = useState("041E3C8A2D6B80");
  const [ctr, setCtr] = useState(6);
  const [steps, setSteps] = useState<SunMacSteps | null>(null);
  const [received, setReceived] = useState("");
  const [supported, setSupported] = useState(true);

  const ctrHex = ctr.toString(16).toUpperCase().padStart(6, "0");
  const uidOk = UID_RE.test(uid);

  useEffect(() => {
    if (!uidOk) return;
    if (typeof crypto === "undefined" || !crypto.subtle) {
      setSupported(false);
      return;
    }
    let alive = true;
    computeSunMacSteps(DEMO_KEY, uid, ctrHex)
      .then((s) => {
        if (!alive) return;
        setSteps(s);
        setReceived(s.mac);
      })
      .catch(() => setSupported(false));
    return () => {
      alive = false;
    };
  }, [uid, ctrHex, uidOk]);

  if (!supported) {
    return <p className="demo-note">このブラウザでは暗号APIが使えないため、デモを表示できません。</p>;
  }

  const receivedNorm = received.trim().toUpperCase();
  const match = steps && receivedNorm === steps.mac;

  return (
    <div className="demo">
      <div className="demo-row">
        <label htmlFor="demo-uid">UID（タグ固有の番号）</label>
        <input
          id="demo-uid"
          className="mono"
          value={uid}
          maxLength={14}
          inputMode="text"
          autoCapitalize="characters"
          spellCheck={false}
          onChange={(e) => setUid(e.target.value.toUpperCase().replace(/[^0-9A-F]/g, ""))}
        />
        {!uidOk && <div className="demo-note">16進数14桁で入力してください</div>}
      </div>

      <div className="demo-row">
        <label>カウンタ（タッチ回数）</label>
        <div className="demo-counter">
          <span className="mono big">{ctr}</span>
          <span className="mono muted">= 0x{ctrHex}</span>
          <button type="button" className="demo-btn" onClick={() => setCtr((c) => Math.min(c + 1, 0xffffff))}>
            タッチする（+1）
          </button>
        </div>
      </div>

      {steps && uidOk && (
        <>
          <div className="demo-url mono">
            /t?uid=<span className="hl-uid">{uid}</span>&amp;ctr=<span className="hl-ctr">{ctrHex}</span>&amp;cmac=
            <span className="hl-mac">{steps.mac}</span>
          </div>

          <ol className="demo-steps">
            <li>
              <div className="step-title">① 材料を並べる（SV2）</div>
              <div className="mono wrap">
                <span className="muted">3CC300010080</span>
                <span className="hl-uid">{uid}</span>
                <span className="hl-ctr">{bytes(ctrHex).reverse().join("")}</span>
              </div>
              <div className="demo-note">固定値 ＋ UID ＋ カウンタ（バイト順を逆にして並べる）</div>
            </li>
            <li>
              <div className="step-title">② その回だけの鍵を作る</div>
              <div className="mono wrap">{steps.sessionKey}</div>
              <div className="demo-note">CMAC(秘密鍵, SV2)。カウンタが1つ違えば、まったく別の鍵になる</div>
            </li>
            <li>
              <div className="step-title">③ 署名を計算する</div>
              <div className="mono wrap">
                {bytes(steps.fullMac).map((b, i) => (
                  <span key={i} className={i % 2 === 1 ? "hl-mac" : "muted"}>
                    {b}
                  </span>
                ))}
              </div>
              <div className="demo-note">CMAC(②の鍵, 空データ) → 16バイト。色の付いた奇数番目の8バイトを使う</div>
            </li>
          </ol>

          <div className="demo-row">
            <label htmlFor="demo-recv">サーバーに届いた cmac（書き換えてみよう）</label>
            <input
              id="demo-recv"
              className="mono"
              value={received}
              maxLength={16}
              autoCapitalize="characters"
              spellCheck={false}
              onChange={(e) => setReceived(e.target.value.toUpperCase().replace(/[^0-9A-F]/g, ""))}
            />
            <div className={`demo-verdict ${match ? "ok" : "ng"}`}>
              {match ? "✓ 一致：本物のタグから来たURLです" : "✗ 不一致：偽造・改ざんされたURLとして拒否します"}
            </div>
          </div>
        </>
      )}

      <p className="demo-note">
        デモ用の鍵 <span className="mono">00…00</span>（NXP社の公開資料 AN12196 の例と同じ）で、このスマホの中で計算しています。実際のタグとサーバーは、誰にも公開していない別の鍵を使っています。
      </p>
    </div>
  );
}
