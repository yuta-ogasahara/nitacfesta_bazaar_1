// 動作確認用: タグが生成するのと同じ /t の URL を作る
//   SDM_MAC_KEY=... node scripts/make-tap-url.ts [uid] [ctr] [base]
//   例) node scripts/make-tap-url.ts 04A1B2C3D4E5F6 1 http://localhost:3000
import { computeSdmMac, parseKey } from "../lib/cmac.ts";

const key = parseKey(process.env.SDM_MAC_KEY);
const uid = (process.argv[2] ?? "04A1B2C3D4E5F6").toUpperCase();
const ctr = Number.parseInt(process.argv[3] ?? "1", 10).toString(16).toUpperCase().padStart(6, "0");
const base = process.argv[4] ?? "http://localhost:3000";

const cmac = computeSdmMac(key, uid, ctr).toString("hex").toUpperCase();
console.log(`${base}/t?uid=${uid}&ctr=${ctr}&cmac=${cmac}`);
