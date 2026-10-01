import type { Metadata } from "next";
import Link from "next/link";
import CmacDemo from "./cmac-demo";

export const metadata: Metadata = {
  title: "投票システムのしくみ | フードバザー投票",
  description: "NFCタグと暗号で「1回の購入＝1票」を守るしくみの技術解説",
};

export default function HowItWorks() {
  return (
    <main className="article">
      <p className="eyebrow">技術解説</p>
      <h1>この投票システムのしくみ</h1>
      <p className="lead">
        タグにスマホをかざすだけで投票権がもらえるこのシステム。実は裏側で<strong>暗号</strong>と<strong>データベース</strong>が、「1回の購入につき1票」というルールを守っています。
      </p>

      <nav className="toc card">
        <div className="toc-title">目次</div>
        <ol>
          <li><a href="#flow">全体の流れ</a></li>
          <li><a href="#tag">毎回URLが変わるNFCタグ</a></li>
          <li><a href="#cmac">署名の計算（体験デモ）</a></li>
          <li><a href="#forge">なぜ偽造できないのか</a></li>
          <li><a href="#replay">同じURLを使い回せない理由</a></li>
          <li><a href="#preview">開発中に起きたバグの話</a></li>
          <li><a href="#session">ログインなしで投票権を管理する</a></li>
          <li><a href="#vote">二重投票を防ぐ</a></li>
          <li><a href="#stack">使っている技術</a></li>
        </ol>
      </nav>

      <section id="flow">
        <h2><span className="sec-num">1</span>全体の流れ</h2>
        <div className="flow">
          <div className="flow-box">
            <div className="flow-icon">🍜</div>
            <div>食品を買う</div>
          </div>
          <div className="flow-arrow">→</div>
          <div className="flow-box">
            <div className="flow-icon">📱</div>
            <div>タグにタッチ</div>
          </div>
          <div className="flow-arrow">→</div>
          <div className="flow-box">
            <div className="flow-icon">🔐</div>
            <div>サーバーが署名を検証</div>
          </div>
          <div className="flow-arrow">→</div>
          <div className="flow-box">
            <div className="flow-icon">🗳️</div>
            <div>投票権 +1</div>
          </div>
        </div>
        <p>
          スマホをタグにかざすと、タグが<strong>そのタッチ専用のURL</strong>をスマホに渡します。スマホがそのURLを開くと、サーバーは「本物のタグが作ったURLか」「まだ使われていないか」を確認し、問題なければ投票権を1つ増やします。
        </p>
      </section>

      <section id="tag">
        <h2><span className="sec-num">2</span>毎回URLが変わるNFCタグ</h2>
        <p>
          ふつうのNFCタグには、決まったURLが1つ書き込まれているだけです。これだと、URLをコピーして友達に送れば何回でも投票権がもらえてしまいます。
        </p>
        <p>
          そこでこのシステムでは、NXP社の <strong>NTAG 424 DNA</strong> というタグを使っています。このタグは中にAES暗号の回路と秘密鍵を持っていて、<strong>タッチされるたびに新しいURLを作り出します</strong>
          （SUN: Secure Unique NFC という機能）。
        </p>
        <div className="url-anatomy card">
          <div className="mono wrap">
            /t?uid=<span className="hl-uid">04A1B2C3D4E5F6</span>&amp;ctr=<span className="hl-ctr">00002A</span>&amp;cmac=
            <span className="hl-mac">0E0FFFB31F4C25E8</span>
          </div>
          <dl>
            <dt><span className="hl-uid">uid</span></dt>
            <dd>タグごとに決まっている7バイトの番号。どの店舗のタグかがわかる</dd>
            <dt><span className="hl-ctr">ctr</span></dt>
            <dd>タッチされるたびに1ずつ増えるカウンタ。タグの中で数えていて、外から巻き戻せない</dd>
            <dt><span className="hl-mac">cmac</span></dt>
            <dd>uid と ctr から、秘密鍵を使って計算した「署名」。毎回まったく違う値になる</dd>
          </dl>
        </div>
      </section>

      <section id="cmac">
        <h2><span className="sec-num">3</span>署名の計算（体験デモ）</h2>
        <p>
          署名には <strong>AES-CMAC</strong>（RFC 4493）という、AES暗号を使ってメッセージ認証コードを作る方式を使っています。タグとサーバーは同じ秘密鍵を持っているので、サーバーもタグと同じ計算をして答え合わせができます。
        </p>
        <p>
          下のデモで、カウンタを1つ進めたり、UIDを1文字変えたりしてみてください。署名がまったく別の値に変わるはずです。
        </p>
        <CmacDemo />
      </section>

      <section id="forge">
        <h2><span className="sec-num">4</span>なぜ偽造できないのか</h2>
        <ul className="points">
          <li>
            <strong>秘密鍵はタグの中とサーバーにしかない。</strong>
            タグの鍵は書き込み専用で、読み出す命令そのものがありません。
          </li>
          <li>
            <strong>1ビット違えば答えがまったく変わる。</strong>
            AESの性質上、uid や ctr を少しでも書き換えると、正しい署名を予想する手がかりがなくなります。
          </li>
          <li>
            <strong>当てずっぽうでは当たらない。</strong>
            署名は64ビットなので組み合わせは約1,800京（2⁶⁴）通り。1秒に1,000回試しても、全部試すには約5.8億年かかります。
          </li>
          <li>
            <strong>比較の時間からもヒントを与えない。</strong>
            「何文字目まで合っていたか」で処理時間が変わらないよう、定数時間で比較しています。
          </li>
        </ul>
      </section>

      <section id="replay">
        <h2><span className="sec-num">5</span>同じURLを使い回せない理由</h2>
        <p>
          署名が本物でも、同じURLを何度も開けたら意味がありません。そこでサーバーは、使ったURLの <span className="mono">uid</span> と <span className="mono">ctr</span> の組をデータベースに記録しています。この組は<strong>データベースの主キー</strong>になっているので、同じ組を2回登録することは仕組み上できません。
        </p>
        <ul className="points">
          <li>他の人が同じURLを開いた → 「このURLは使用済みです」</li>
          <li>自分が同じURLを開き直した → 「受け取り済み」（二重にはもらえない）</li>
          <li>
            ctr を書き換えて新しいURLにしようとした → 署名が合わないので拒否
          </li>
        </ul>
        <div className="aside card">
          <strong>設計のこだわり：</strong>
          「ctr は前回より大きくないとダメ」というルールは、あえて入れていません。入れてしまうと、電波が悪くて送信できなかったURLを後から開き直したとき、その間に他の人がタッチしていると投票権がもらえなくなってしまうからです。偽造は署名で防げているので、「なくさない」ことを優先しました。
        </div>
      </section>

      <section id="preview">
        <h2><span className="sec-num">6</span>開発中に起きたバグの話</h2>
        <p>
          テスト中、URLをメッセージアプリで自分のスマホに送って開いたら、
          <strong>4つとも「使用済み」</strong>になってしまったことがありました。
        </p>
        <p>
          サーバーの記録を調べると、本人が開く十数秒前に、4つのURLが<strong>同じ秒に、別々の誰か</strong>によって開かれていました。犯人は、メッセージアプリがリンクのプレビュー（サムネイル）を作るためのアクセスでした。
        </p>
        <p>
          そこで、URLを開いただけ（HTTPの <span className="mono">GET</span>）では投票権を使わず、開いたページが自動で送り直す <span className="mono">POST</span> で初めて投票権を渡すように変えました。プレビューを作るプログラムはページ内のJavaScriptを実行しないので、勝手に投票権を使われることはなくなりました。
        </p>
        <p className="muted small">
          「GETでデータを変更してはいけない」というWebの原則を、身をもって体験した出来事でした。
        </p>
      </section>

      <section id="session">
        <h2><span className="sec-num">7</span>ログインなしで投票権を管理する</h2>
        <p>
          来場者に会員登録をしてもらうのは大変なので、このシステムにはログインがありません。代わりに、最初にアクセスしたときにランダムな合言葉（256ビットの乱数）を作り、ブラウザの <strong>Cookie</strong> に保存しています。
        </p>
        <ul className="points">
          <li>投票権の残高はスマホではなく<strong>サーバー側</strong>に記録しています</li>
          <li>
            サーバーには合言葉そのものではなく、<strong>SHA-256でハッシュ化した値</strong>だけを保存しています。万が一データベースの中身が漏れても、そこから合言葉は逆算できません
          </li>
          <li>Cookie は JavaScript から読めない設定（HttpOnly）で、暗号化通信（HTTPS）でしか送られません</li>
          <li>名前やメールアドレスなどの個人情報は一切集めていません</li>
        </ul>
        <p className="muted small">
          そのぶん、Cookieを消したり別のブラウザで開いたりすると、本人であることを証明する手段がなく、投票権は元に戻せません。匿名性とのトレードオフです。
        </p>
      </section>

      <section id="vote">
        <h2><span className="sec-num">8</span>二重投票を防ぐ</h2>
        <p>
          「投票する」ボタンを押すと、サーバーは次の処理を<strong>1つのトランザクション</strong>として実行します。途中で失敗したら全部なかったことになるので、「票は入ったのに残高が減らない」といった中途半端な状態になりません。
        </p>
        <ol className="points">
          <li>あなたの残高の行をロックする（同時に2回押されても順番に処理）</li>
          <li>同じ投票をすでに受け付けていないか確認する</li>
          <li>残高が足りるか確認する（画面の表示は信用せず、サーバーで数え直す）</li>
          <li>残高を減らし、票を記録する</li>
        </ol>
        <p>
          ボタンを押すたびに<strong>冪等性キー</strong>というランダムなIDを一緒に送っています。電波が切れて「届いたかわからない」ときにもう一度押しても、同じIDなら2回目は無視されるので、二重投票になりません。
        </p>
      </section>

      <section id="stack">
        <h2><span className="sec-num">9</span>使っている技術</h2>
        <table className="stack">
          <tbody>
            <tr><th>NFCタグ</th><td>NXP NTAG 424 DNA（AES-128, SUN/SDM）</td></tr>
            <tr><th>Webアプリ</th><td>Next.js 16（App Router）+ TypeScript</td></tr>
            <tr><th>データベース</th><td>Supabase（PostgreSQL）</td></tr>
            <tr><th>サーバー</th><td>Vercel（東京リージョン）</td></tr>
            <tr><th>暗号処理</th><td>Node.js の crypto（AES-CMAC は RFC 4493 に沿って実装）</td></tr>
          </tbody>
        </table>
      </section>

      <div className="back">
        <Link className="btn" href="/">投票ページへ戻る</Link>
      </div>
    </main>
  );
}
