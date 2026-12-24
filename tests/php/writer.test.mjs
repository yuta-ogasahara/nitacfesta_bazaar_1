// 新品タグの書き込みのテスト。run.php から呼ばれる: node writer.test.mjs <BASE> <Key 0> <SDM の鍵>
// 本物の rcs380.js とサーバーを、模擬のリーダーとタグ（ntag-emulator.mjs）につないで動かす
import { Ntag424, FakeReader } from "./ntag-emulator.mjs";
import "../../php/public_html/Bazaarforms/assets/rcs380.js";

const [base, key0, sdmKey] = process.argv.slice(2);
const TARGET = "4000e0c1f1e12c00003f00004b00004b0000";
let count = 0, failed = 0;
function same(actual, expected, what) {
  count++;
  if (JSON.stringify(actual) !== JSON.stringify(expected)) { failed++; console.log(`NG  ${what}\n    期待: ${JSON.stringify(expected)}\n    実際: ${JSON.stringify(actual)}`); }
}
const post = (assign) => async (body) => {
  const res = await fetch(base + "/api/admin/tagwriter", {
    method: "POST", body: JSON.stringify({ assign, ...body }),
    headers: { "Content-Type": "application/json", Origin: new URL(base).origin, Authorization: "Basic " + btoa("admin:pw") },
  });
  const r = await res.json();
  if (r.error) throw new Error(r.error);
  return r;
};
async function connect(tag, options = {}) {
  const usb = Object.assign(new FakeReader(), { tag }, options);
  const reader = await RcS380.request({ requestDevice: async () => usb });
  await reader.open();
  return { usb, reader };
}
/** タグを 1 回置いて書き込む。失敗したらメッセージを返す */
async function write(tag, options = {}, assign = "spare") {
  const { reader } = await connect(tag, options);
  try {
    const found = await reader.sense();
    if (!found) return "no tag";
    return await writeTag(reader, post(assign));
  } catch (e) {
    return e.name === "TagLost" ? "TagLost" : e.message;
  }
}
const uid = (n) => "04C0FFEE" + n.toString(16).toUpperCase().padStart(6, "0");
const state = (t) => [t.keys[0].toString("hex").toUpperCase(), t.keys[1].toString("hex").toUpperCase(), t.settings.toString("hex"), t.versions[0], t.versions[1]];
const finished = [key0, sdmKey, TARGET, 1, 1];

// 新品
const first = new Ntag424(uid(1));
const { reader } = await connect(null);
same(await reader.sense(), null, "タグがなければ null");
{
  const c = await connect(first);
  same(await c.reader.sense(), { uid: uid(1), sak: 0x20 }, "タグを見つける");
}
same(await write(first, {}, "organizations"), { uid: uid(1), name: "書込テスト団体", isNew: true }, "新品のタグを、タグがない団体に割り当てる");
same(state(first), finished, "鍵と設定が本番のものになる");
same(first.file.subarray(0, 44).toString("latin1").includes("www.nitacfesta.com/Bazaarforms/t?uid="), true, "URL が入る");
const writes = first.writes;
same((await write(first)).isNew, false, "仕上がったタグを置いても、登録はそのまま");
same(first.writes, writes, "仕上がったタグは書き直さない");
same((await write(new Ntag424(uid(2)), {}, "organizations")).name, "予備1", "全部の団体にタグがあれば予備にする");

// 使い古しのタグ
const old = new Ntag424(uid(3));
old.settings = Buffer.from("00e0ee", "hex");
old.file.write("古い中身", 0);
old.keys[1] = Buffer.from(sdmKey, "hex");
same((await write(old)).uid, uid(3), "Key 1 がすでに本番の鍵のタグ");
same(state(old), finished, "同上（仕上がり）");
const moved = new Ntag424(uid(4));
await write(moved);
moved.file.write("xxx", 8);
same((await write(moved)).uid, uid(4), "URL が違うタグは、本番の鍵で書き直せる");
same(state(moved), finished, "同上（仕上がり）");

// 書き直せないタグ
const alien = new Ntag424(uid(5));
alien.keys[0].fill(7);
same((await write(alien)).includes("書き直せないタグです。Key 0"), true, "Key 0 が分からないタグ");
same([alien.writes, alien.settings.toString("hex")], [0, "00e0ee"], "同上（何も変えない）");
const alien1 = new Ntag424(uid(6));
alien1.keys[1].fill(7);
same((await write(alien1)).includes("Key 1 が分からない鍵"), true, "Key 1 が分からないタグ");
const other = new Ntag424(uid(7));
other.iso = () => Buffer.from("6a82", "hex");
same((await write(other)).includes("NTAG 424 DNA ではない"), true, "ほかの種類のタグ");

// 途中で外れても、置き直せば仕上がる。すべてのタイミングで試す
const probe = await connect(new Ntag424(uid(8)));
await probe.reader.sense();
await writeTag(probe.reader, post("spare"));
const total = probe.usb.blocks;
let lost = 0;
const cut = async (n) => {
  const t = new Ntag424(uid(1000 + n));
  const r1 = await write(t, { removeAt: n });
  if (r1 === "TagLost") lost++;
  const r2 = await write(t);
  same([r2.uid, ...state(t)], [uid(1000 + n), ...finished], `${n} 回目のやりとりで外れて置き直す（1 回目: ${JSON.stringify(r1)}）`);
};
const jobs = Array.from({ length: total }, (_, i) => i + 1);
await Promise.all(Array.from({ length: 6 }, async () => { while (jobs.length) await cut(jobs.shift()); }));
same(lost, total, "外れたことに気づく");

// 電波の乱れ
for (const noise of [3, 4, 7]) {
  const t = new Ntag424(uid(20 + noise));
  const c = await connect(t);
  await c.reader.sense();
  c.usb.noise = noise;
  same((await writeTag(c.reader, post("spare"))).uid, uid(20 + noise), `${noise} 回に 1 回応答が壊れても仕上がる`);
}

// 預けた途中経過の改ざん・使い回し
const begin = await post("spare")({});
const broken = Buffer.from(begin.state, "base64");
broken[broken.length - 1] ^= 1;
const err = (p) => p.then(() => null, (e) => e.message);
same((await err(post("spare")({ state: broken.toString("base64"), response: "9000" })))?.includes("置き直して"), true, "改ざんした途中経過は断る");
same((await err(post("spare")({ state: begin.state, response: "zz" })))?.includes("正しくありません"), true, "16 進でない応答は断る");
same(begin.state.includes(key0), false, "鍵を外に出さない");

console.log(failed ? `NG: ${count} 件中 ${failed} 件` : `OK: ${count} 件（やりとり ${total} 回）`);
process.exit(failed ? 1 : 0);
