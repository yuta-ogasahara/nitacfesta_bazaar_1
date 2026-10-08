import Link from "next/link";
import { currentSessionId } from "@/lib/current-session";
import { getSessionView, getVotingStatus, listActiveOrganizations } from "@/lib/queries";
import VoteForm from "./vote-form";
import TapBanner from "./tap-banner";
import TabGuard from "./tab-guard";
import FestaLogo from "./festa-logo";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export default async function Home({
  searchParams,
}: {
  searchParams: Promise<{ tap?: string; voted?: string; n?: string }>;
}) {
  const { tap, voted, n } = await searchParams;
  const sessionId = await currentSessionId();

  let data;
  try {
    const [orgs, view, voting] = await Promise.all([
      listActiveOrganizations(),
      sessionId ? getSessionView(sessionId) : Promise.resolve(null),
      getVotingStatus(),
    ]);
    data = { orgs, view, voting };
  } catch (e) {
    console.error("[home] load failed", e);
    return (
      <main>
        <h1>明石高専祭バザー王投票</h1>
        <div className="banner warn">
          通信エラーで読み込めませんでした。投票権は失われていません。少し待ってから再読み込みしてください。
        </div>
        <a className="btn" href="/">再読み込み</a>
      </main>
    );
  }

  const { orgs, view, voting } = data;
  const balance = view?.balance ?? 0;
  const orgName = new Map(orgs.map((o) => [o.id, o.name]));

  return (
    <main className="home">
      <FestaLogo />
      <h1>明石高専祭バザー王投票</h1>
      {/* 投票を送ったときだけ作り直す（残高の再読み込みでは作り直さず、一度消したメッセージを再び出さない） */}
      <TapBanner key={`${tap ?? ""}-${voted ?? ""}-${n ?? ""}`} tap={tap} voted={voted} />
      <TabGuard />

      {/* 残高と投票先は「何票をどこに入れるか」というひとつながりの操作なので、1 つのブロックにまとめて線で区切る */}
      <section className="card panel">
        <div className="balance">
          <div className="label">あなたの投票権</div>
          <div>
            <span className="num">{balance}</span>
            <span className="unit">票</span>
          </div>
        </div>
        <hr className="panel-divider" />
        {voting.closed ? (
          <div className="empty">
            <p className="big">投票は締め切りました</p>
            <p>ご参加ありがとうございました。結果の発表をお待ちください。</p>
          </div>
        ) : balance === 0 ? (
          <div className="empty">
            <p className="big">食品を購入してタグにタッチしてください</p>
            <p>購入1回ごとに投票権が1個もらえます。好きなだけ貯めてから、まとめて投票できます。</p>
          </div>
        ) : (
          <VoteForm organizations={orgs} balance={balance} />
        )}
      </section>

      {view && view.history.length > 0 && (
        <section className="card">
          <h2 style={{ marginTop: 0 }}>あなたの投票履歴</h2>
          <ul className="history">
            {view.history.map((h, i) => (
              <li key={i}>
                {orgName.get(h.organizationId) ?? "（終了した団体）"}：{h.count}票
              </li>
            ))}
          </ul>
        </section>
      )}

      <section className="notice">
        <div style={{ fontWeight: "bold", marginBottom: "8px" }}>⚠️ ご注意</div>
        <ul style={{ margin: 0, paddingLeft: "1.5rem", lineHeight: "1.6" }}>
          <li>投票権はこのブラウザのCookieに保存されます（有効期限は3日間です）。</li>
          <li><strong>Cookieの削除、プライベートブラウズの使用、別のブラウザ・端末への変更</strong>を行うと、投票権が消滅し<strong>復旧できません</strong>。</li>
          <li>必ず、<strong>タグにタッチしたときに開いたブラウザのまま</strong>投票してください。</li>
        </ul>
      </section>

      <p className="center small" style={{ marginTop: 24 }}>
        <Link href="/how-it-works">このシステムのしくみ（技術解説）→</Link>
      </p>
    </main>
  );
}
