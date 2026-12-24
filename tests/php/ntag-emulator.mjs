// テスト用の模擬装置: NTAG 424 DNA のタグと、カードリーダー RC-S380（WebUSB の device）
import crypto from "node:crypto";

const Z16 = Buffer.alloc(16);
const cbc = (enc, key, iv, data) => {
  const c = (enc ? crypto.createCipheriv : crypto.createDecipheriv)("aes-128-cbc", key, iv).setAutoPadding(false);
  return Buffer.concat([c.update(data), c.final()]);
};
const ecb = (key, block) => cbc(true, key, Z16, block);
const xor = (a, b) => Buffer.from(a.map((v, i) => v ^ b[i]));
const dbl = (b) => {
  let n = BigInt("0x" + b.toString("hex")) << 1n;
  if (n >> 128n) n = (n & ((1n << 128n) - 1n)) ^ 0x87n;
  return Buffer.from(n.toString(16).padStart(32, "0"), "hex");
};
function cmac(key, msg) {
  const k1 = dbl(ecb(key, Z16));
  const whole = msg.length > 0 && msg.length % 16 === 0;
  const m = whole ? Buffer.from(msg) : Buffer.concat([msg, Buffer.from([0x80]), Buffer.alloc(15 - (msg.length % 16))]);
  xor(m.subarray(-16), whole ? k1 : dbl(k1)).copy(m, m.length - 16);
  return cbc(true, key, Z16, m).subarray(-16);
}
const mac8 = (key, msg) => Buffer.from(cmac(key, msg).filter((_, i) => i % 2));
function crc32(buf) {
  let c = 0xffffffff;
  for (const b of buf) { c ^= b; for (let i = 0; i < 8; i++) c = c & 1 ? (c >>> 1) ^ 0xedb88320 : c >>> 1; }
  return c >>> 0; // 最後の反転をしない（JAMCRC）
}
const u16 = (n) => Buffer.from([n & 255, n >> 8]);
const hex = (s) => Buffer.from(s, "hex");

export class Ntag424 {
  constructor(uid = "04AABBCCDDEE01") {
    this.uid = hex(uid);
    this.keys = Array.from({ length: 5 }, () => Buffer.alloc(16));
    this.versions = [0, 0, 0, 0, 0];
    this.settings = hex("00e0ee"); // 2 バイト目以降（FileOption から）。サイズは応答のときに入れる
    this.file = Buffer.alloc(256);
    this.ctr = 0;
    this.writes = 0;
    this.reset();
  }
  reset() { this.app = false; this.selected = null; this.session = null; this.pending = null; this.counted = false; }

  apdu(a) {
    if (a[0] === 0x00) return this.iso(a);
    if (a[0] !== 0x90 || !this.app) return hex("6e00");
    const data = a.length > 5 ? a.subarray(5, 5 + a[4]) : Buffer.alloc(0);
    const [body, sw] = this.native(a[1], data);
    if (sw !== 0x00 && sw !== 0xaf) this.session = null; // エラーで認証が切れる
    return Buffer.concat([body, Buffer.from([0x91, sw])]);
  }
  iso(a) {
    const p = a.subarray(0, 4).toString("hex");
    if (p === "00a40400") {
      if (a.subarray(5, 12).toString("hex") !== "d2760000850101") return hex("6a82");
      this.app = true; this.selected = null; this.session = null;
      return hex("9000");
    }
    if (p === "00a4000c") { this.selected = a.subarray(5, 7).toString("hex"); return hex(this.app && this.selected === "e104" ? "9000" : "6a82"); }
    if (this.selected !== "e104") return hex("6985");
    const [rw, rd, wr] = [this.settings[1] >> 4, this.settings[2] >> 4, this.settings[2] & 15];
    const at = (a[2] << 8) | a[3];
    if (a[1] === 0xb0) return rd === 14 ? Buffer.concat([this.read().subarray(at, at + a[4]), hex("9000")]) : hex("6982");
    if (a[1] === 0xd6) {
      if (rw !== 14 && wr !== 14) return hex("6982");
      a.copy(this.file, at, 5, 5 + a[4]);
      this.writes++;
      return hex("9000");
    }
    return hex("6d00");
  }
  /** SDM が有効なら UID・ctr・cmac を入れた中身。ctr は電波に入ってから最初の読み出しで 1 増える */
  read() {
    const s = this.settings;
    const out = Buffer.from(this.file);
    if (!(s[0] & 0x40)) return out;
    if (!this.counted) { this.ctr++; this.counted = true; }
    const o = [6, 9, 12, 15].map((i) => s.readUIntLE(i, 3));
    if (o[2] !== o[3]) throw new Error("emulator: MAC input must be empty");
    const ctr = Buffer.from([this.ctr & 255, (this.ctr >> 8) & 255, this.ctr >> 16]);
    const ses = cmac(this.keys[s[4] & 15], Buffer.concat([hex("3cc300010080"), this.uid, ctr]));
    out.write(this.uid.toString("hex").toUpperCase(), o[0]);
    out.write(this.ctr.toString(16).toUpperCase().padStart(6, "0"), o[1]);
    out.write(mac8(ses, Buffer.alloc(0)).toString("hex").toUpperCase(), o[3]);
    return out;
  }
  native(cmd, d) {
    const none = Buffer.alloc(0);
    if (cmd === 0x71) {
      this.session = null;
      this.pending = { no: d[0], rndB: crypto.randomBytes(16) };
      return [cbc(true, this.keys[d[0]], Z16, this.pending.rndB), 0xaf];
    }
    if (cmd === 0xaf && this.pending) {
      const { no, rndB: b } = this.pending;
      this.pending = null;
      const p = cbc(false, this.keys[no], Z16, d);
      const a = p.subarray(0, 16);
      if (!p.subarray(16).equals(Buffer.concat([b.subarray(1), b.subarray(0, 1)]))) return [none, 0xae];
      const ti = crypto.randomBytes(4);
      const ctx = Buffer.concat([a.subarray(0, 2), xor(a.subarray(2, 8), b.subarray(0, 6)), b.subarray(6), a.subarray(8)]);
      this.session = { no, ti, n: 0, enc: cmac(this.keys[no], Buffer.concat([hex("a55a00010080"), ctx])), mac: cmac(this.keys[no], Buffer.concat([hex("5aa500010080"), ctx])) };
      return [cbc(true, this.keys[no], Z16, Buffer.concat([ti, a.subarray(1), a.subarray(0, 1), Buffer.alloc(12)])), 0x00];
    }
    if (cmd === 0xf5) return [Buffer.concat([hex("00"), this.settings.subarray(0, 3), hex("000100"), this.settings.subarray(3)]), 0x00];
    if (cmd !== 0x5f && cmd !== 0xc4) return [none, 0x1c];

    const s = this.session;
    if (!s) return [none, 0xae];
    const enc = d.subarray(1, -8);
    if (!mac8(s.mac, Buffer.concat([Buffer.from([cmd]), u16(s.n), s.ti, d.subarray(0, -8)])).equals(d.subarray(-8))) return [none, 0x1e];
    const iv = ecb(s.enc, Buffer.concat([hex("a55a"), s.ti, u16(s.n), Buffer.alloc(8)]));
    const padded = cbc(false, s.enc, iv, enc);
    const plain = padded.subarray(0, padded.lastIndexOf(0x80));
    if (s.no !== 0) return [none, 0x9d];
    if (cmd === 0x5f) {
      if ((this.settings[1] & 15) !== 0) return [none, 0x9d];
      if (plain.length !== (plain[0] & 0x40 ? 18 : 3)) return [none, 0x7e];
      this.settings = Buffer.from(plain);
    } else if (d[0] === 0) {
      if (plain.length !== 17) return [none, 0x7e];
      this.keys[0] = Buffer.from(plain.subarray(0, 16));
      this.versions[0] = plain[16];
      this.session = null;
      return [none, 0x00];
    } else {
      if (plain.length !== 21) return [none, 0x7e];
      const key = xor(plain.subarray(0, 16), this.keys[d[0]]);
      if (crc32(key) !== plain.readUInt32LE(17)) return [none, 0x1e];
      this.keys[d[0]] = key;
      this.versions[d[0]] = plain[16];
    }
    s.n++;
    return [mac8(s.mac, Buffer.concat([hex("00"), u16(s.n), s.ti])), 0x00];
  }
}

/** WebUSB の USBDevice のふりをする RC-S380。tag に Ntag424 を入れると「置いた」ことになる */
export class FakeReader {
  constructor() {
    this.opened = false;
    this.configuration = { interfaces: [{ interfaceNumber: 0, alternate: { endpoints: [
      { type: "bulk", direction: "in", endpointNumber: 1, packetSize: 64 }, { type: "bulk", direction: "out", endpointNumber: 2, packetSize: 64 }] } }] };
    this.tag = null;
    this.out = Buffer.from("0000ffffff0300fdd72b00fe00", "hex"); // 前の処理の応答が残っている状態から始める
    this.level = -1; // -1 = 電波なし、0〜2 = 衝突防止、3 = 選ばれた、4 = ISO-DEP
    this.blocks = 0;
    this.removeAt = Infinity; // この回数だけブロックをやりとりしたらタグが外れる
    this.noise = 0; // この回数に 1 回、応答が壊れる
  }
  async open() { this.opened = true; }
  async close() { this.opened = false; }
  async claimInterface() {}
  async releaseInterface() {}
  async transferIn(_, n) {
    if (this.out.length === 0) throw new Error("emulator: nothing to read (would hang)");
    const b = this.out.subarray(0, Math.min(n, 64)); // わざと 64 バイトずつ返す
    this.out = this.out.subarray(b.length);
    return { status: "ok", data: new DataView(Uint8Array.from(b).buffer) };
  }
  async transferOut(_, u8) {
    const f = Buffer.from(u8);
    if (f.length > 6) {
      const n = f.readUInt16LE(5);
      const body = f.subarray(8, 8 + n);
      const sum = (b) => b.reduce((x, y) => (x + y) & 255, 0);
      if (f.length !== n + 10 || sum(f.subarray(5, 8)) || (sum(body) + f[8 + n]) & 255) throw new Error("emulator: bad frame");
      const r = Buffer.concat([Buffer.from([0xd7, body[1] + 1]), this.command(body[1], body.subarray(2))]);
      const len = u16(r.length);
      this.out = Buffer.concat([this.out, hex("0000ff00ff00"), hex("0000ffffff"), len, Buffer.from([-sum(len) & 255]), r, Buffer.from([-sum(r) & 255, 0])]);
    }
    return { status: "ok", bytesWritten: f.length };
  }
  command(code, d) {
    if (code === 0x06 && d[0] === 0) { this.level = -1; this.tag?.reset(); }
    if (code !== 0x04) return hex("00");
    const res = this.tag ? this.rf(d.subarray(2)) : null;
    if (!res) return hex("80000000");
    if (this.noise && ++this.noiseCount % this.noise === 0) return hex("04000000"); // CRC エラー
    return Buffer.concat([hex("0000000008"), res]);
  }
  noiseCount = 0;
  rf(b) {
    const t = this.tag;
    const uid = [Buffer.concat([hex("88"), t.uid.subarray(0, 3)]), t.uid.subarray(3)];
    if (b.length === 1 && b[0] === 0x26) { if (this.level !== -1) return null; this.level = 0; this.last = null; return hex("4403"); }
    if (this.level >= 0 && this.level < 2 && b[0] === 0x93 + 2 * this.level) {
      const part = uid[this.level];
      const full = Buffer.concat([part, Buffer.from([part.reduce((x, y) => x ^ y)])]);
      if (b[1] === 0x20) return full;
      if (!b.subarray(2).equals(full)) return null;
      this.level = this.level === 0 ? 1 : 3;
      return hex(this.level === 1 ? "04" : "20");
    }
    if (this.level === 3 && b[0] === 0xe0) { this.level = 4; this.pni = 1; this.rx = []; return hex("0677778102" + "80"); }
    if (this.level !== 4) return null;
    if (++this.blocks >= this.removeAt) { this.tag.reset(); this.tag = null; return null; }
    return (this.last = this.isoDep(b));
  }
  isoDep(b) {
    if ((b[0] & 0xfe) === 0xf2) { const r = this.held; this.held = null; return r; }
    if ((b[0] & 0xf6) === 0xb2 || ((b[0] & 0xf6) === 0xa2 && (b[0] & 1) === this.pni)) {
      return (b[0] & 1) === this.pni ? this.last : Buffer.from([0xa2 | this.pni]); // 送り直しの要求
    }
    this.pni ^= 1;
    if ((b[0] & 0xf6) === 0xa2) return this.chunk();
    this.rx.push(b.subarray(1));
    if (b[0] & 0x10) return Buffer.from([0xa2 | this.pni]);
    this.tx = this.tag.apdu(Buffer.concat(this.rx));
    this.rx = [];
    const r = this.chunk();
    if (this.blocks % 5 === 0) { this.held = r; return hex("f201"); } // ときどき待ち時間の延長を求める
    return r;
  }
  chunk() {
    const part = this.tx.subarray(0, 40); // わざと小さく分けて返す
    this.tx = this.tx.subarray(40);
    return Buffer.concat([Buffer.from([(this.tx.length ? 0x12 : 0x02) | this.pni]), part]);
  }
}
