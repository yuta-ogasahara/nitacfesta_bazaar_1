// カードリーダー SONY RC-S380（NFC Port-100）を WebUSB で動かす。
// NFC タイプ A のタグを見つけ、ISO-DEP（ISO/IEC 14443-4）で APDU をやりとりする。
// 通信の手順は nfcpy（https://github.com/nfcpy/nfcpy, EUPL）の rcs380.py と tt4.py を参考にした。
(function (global) {
  "use strict";

  var FILTERS = [{ vendorId: 0x054c, productId: 0x06c1 }, { vendorId: 0x054c, productId: 0x06c3 }];
  var ACK = [0x00, 0x00, 0xff, 0x00, 0xff, 0x00];
  var PROTOCOL_DEFAULTS = [
    0x00, 0x18, 0x01, 0x01, 0x02, 0x01, 0x03, 0x00, 0x04, 0x00, 0x05, 0x00, 0x06, 0x00, 0x07, 0x08, 0x08, 0x00, 0x09, 0x00,
    0x0a, 0x00, 0x0b, 0x00, 0x0c, 0x00, 0x0e, 0x04, 0x0f, 0x00, 0x10, 0x00, 0x11, 0x00, 0x12, 0x00, 0x13, 0x06,
  ];
  // InSetProtocol の項目
  var GUARD_TIME = 0x00, ADD_CRC = 0x01, CHECK_CRC = 0x02, ADD_PARITY = 0x04, CHECK_PARITY = 0x05, LAST_BITS = 0x07;
  var FRAME_SIZES = [16, 24, 32, 40, 48, 64, 96, 128, 256];

  /** タグとの通信の失敗（外れた・動いた）。リーダー自体の故障とは分ける */
  function TagLost(message) {
    var e = new Error(message);
    e.name = "TagLost";
    return e;
  }

  function sum(bytes) {
    return bytes.reduce(function (a, b) { return (a + b) & 0xff; }, 0);
  }

  function RcS380(device) {
    this.device = device;
    this.pending = [];
  }

  /** ブラウザの選択画面を出す。ボタンを押したときに呼ぶこと */
  RcS380.request = async function (usb) {
    return new RcS380(await usb.requestDevice({ filters: FILTERS }));
  };

  RcS380.prototype.open = async function () {
    var d = this.device;
    if (!d.opened) await d.open();
    if (!d.configuration) await d.selectConfiguration(1);
    var self = this;
    d.configuration.interfaces.some(function (i) {
      var eps = i.alternate.endpoints.filter(function (e) { return e.type === "bulk"; });
      var input = eps.find(function (e) { return e.direction === "in"; });
      var output = eps.find(function (e) { return e.direction === "out"; });
      if (!input || !output) return false;
      self.iface = i.interfaceNumber;
      self.epIn = input.endpointNumber;
      self.epOut = output.endpointNumber;
      self.packet = output.packetSize;
      return true;
    });
    if (self.epIn === undefined) throw new Error("bulk endpoint not found");
    await d.claimInterface(self.iface);
    await self._write(ACK); // 前の処理が途中で残っていたら止める
    await self._command(0x2a, [1]); // SetCommandType
    await self._command(0x06, [0]); // 電波を止める
  };

  RcS380.prototype.close = async function () {
    try {
      await this._command(0x06, [0]);
      await this._write(ACK);
      await this.device.releaseInterface(this.iface);
    } catch (e) { /* もう外れている */ }
    try { await this.device.close(); } catch (e) { /* 同上 */ }
  };

  RcS380.prototype._write = async function (bytes) {
    var r = await this.device.transferOut(this.epOut, new Uint8Array(bytes));
    if (r.status !== "ok") throw new Error("USB write: " + r.status);
    if (bytes.length % this.packet === 0) await this.device.transferOut(this.epOut, new Uint8Array(0));
  };

  RcS380.prototype._fill = async function () {
    var r = await this.device.transferIn(this.epIn, 512);
    if (r.status !== "ok") throw new Error("USB read: " + r.status);
    var v = r.data;
    for (var i = 0; i < v.byteLength; i++) this.pending.push(v.getUint8(i));
  };

  /** 1 フレーム読む。戻り値は { ack: true } か { data: [...] } */
  RcS380.prototype._frame = async function () {
    for (;;) {
      var p = this.pending;
      while (p.length >= 3 && !(p[0] === 0 && p[1] === 0 && p[2] === 0xff)) p.shift();
      if (p.length >= 5) {
        if (p[3] === 0xff && p[4] === 0xff) {
          var size = p.length >= 8 ? 8 + (p[5] | (p[6] << 8)) + 2 : Infinity;
          if (p.length >= size) {
            var frame = p.splice(0, size);
            var data = frame.slice(8, size - 2);
            if (sum(frame.slice(5, 8)) !== 0 || (sum(data) + frame[size - 2]) % 256 !== 0) throw new Error("USB checksum");
            return { data: data };
          }
        } else if (p[3] === 0xff) {
          p.splice(0, 5);
          throw new Error("reader error frame");
        } else if (p.length >= 6) {
          p.splice(0, 6);
          return { ack: true };
        }
      }
      await this._fill();
    }
  };

  RcS380.prototype._command = async function (code, params) {
    var body = [0xd6, code].concat(Array.from(params));
    var len = [body.length & 0xff, body.length >> 8];
    await this._write([0x00, 0x00, 0xff, 0xff, 0xff].concat(len, [(256 - sum(len)) & 0xff], body, [(256 - sum(body)) & 0xff, 0x00]));
    // 前の処理の応答が残っていることがあるので、このコマンドの応答が来るまで読み飛ばす
    for (var i = 0; i < 10; i++) {
      var f = await this._frame();
      if (f.data && f.data[0] === 0xd7 && f.data[1] === code + 1) return f.data.slice(2);
    }
    throw new Error("no response to command " + code);
  };

  RcS380.prototype._set = async function (code, params) {
    var r = await this._command(code, params);
    if (r[0] !== 0) throw new Error("reader status " + r[0]);
  };

  /** 電波で送って応答を受け取る。応答がなければ null、壊れていれば TagLost */
  RcS380.prototype._rf = async function (bytes, timeoutMs) {
    var t = Math.min((Math.ceil(timeoutMs) + 1) * 10, 0xffff);
    var r = await this._command(0x04, [t & 0xff, t >> 8].concat(Array.from(bytes)));
    if (r[0] === 0x80 && !r[1] && !r[2] && !r[3]) return null; // RECEIVE_TIMEOUT
    if (r[0] || r[1] || r[2] || r[3]) throw TagLost("RF error " + r.slice(0, 4));
    return r.slice(5);
  };

  /** タグがあれば UID（16 進）と sak を返す。なければ null */
  RcS380.prototype.sense = async function () {
    await this._set(0x06, [0]); // 電波を一度切り、前の状態を忘れさせる
    await this._set(0x00, [2, 3, 15, 3]); // 106 kbps タイプ A
    await this._set(0x02, PROTOCOL_DEFAULTS);
    await this._set(0x02, [GUARD_TIME, 6, ADD_CRC, 0, CHECK_CRC, 0, CHECK_PARITY, 1, LAST_BITS, 7]);
    try {
      var atqa = await this._rf([0x26], 30);
      if (!atqa || atqa.length !== 2) return null;
      await this._set(0x02, [ADD_PARITY, 1, LAST_BITS, 8]);
      var uid = [];
      for (var i = 0; i < 3; i++) {
        var sel = [0x93, 0x95, 0x97][i];
        await this._set(0x02, [ADD_CRC, 0, CHECK_CRC, 0]);
        var sdd = await this._rf([sel, 0x20], 30);
        if (!sdd || sdd.length !== 5) return null;
        await this._set(0x02, [ADD_CRC, 1, CHECK_CRC, 1]);
        var sak = await this._rf([sel, 0x70].concat(sdd), 30);
        if (!sak || sak.length < 1) return null;
        if (sak[0] & 0x04) uid = uid.concat(sdd.slice(1, 4));
        else return { uid: toHex(uid.concat(sdd.slice(0, 4))), sak: sak[0] };
      }
    } catch (e) {
      if (e.name !== "TagLost") throw e;
    }
    return null;
  };

  /** sense() のあとに呼び、APDU をやりとりできる状態にする */
  RcS380.prototype.activate = async function () {
    var ats = await this._rf([0xe0, 0x80], 30);
    if (!ats || ats.length < 2) throw TagLost("no ATS");
    var t0 = ats[1];
    this.fsc = FRAME_SIZES[Math.min(t0 & 0x0f, 8)];
    // TA・TB・TC は付いているものだけが順に並ぶ
    var tb = t0 & 0x20 ? ats[2 + (t0 & 0x10 ? 1 : 0)] : 0x40;
    var fwi = tb >> 4 > 14 ? 4 : tb >> 4;
    this.fwt = (4096 / 13560) * Math.pow(2, fwi); // ミリ秒
    this.block = 0;
  };

  /** 1 ブロック送って応答を受け取る。失敗したら少しやり直す */
  RcS380.prototype._block = async function (bytes, retry) {
    var send = bytes;
    for (var i = 0; i < 4; i++) {
      var r = null;
      try {
        r = await this._rf(send, this.fwt + 5);
        while (r && (r[0] & 0xfe) === 0xf2) r = await this._rf(r, (r[1] & 0x3f) * this.fwt + 5); // 待ち時間の延長
      } catch (e) {
        if (e.name !== "TagLost") throw e;
        r = null; // 延長の要求が残っていると、それを応答と取り違える
      }
      if (r && r.length > 0) {
        // 前のブロックへの ACK が返ったら、こちらの送信が届いていないので送り直す
        if ((r[0] & 0xf6) === 0xa2 && (r[0] & 1) !== this.block) { send = bytes; continue; }
        return r;
      }
      send = [retry | this.block];
    }
    throw TagLost("no response");
  };

  /** APDU（バイト列）を送り、応答（バイト列）を返す */
  RcS380.prototype.transceive = async function (apdu) {
    var miu = this.fsc - 3;
    var r;
    for (var at = 0; at < apdu.length; at += miu) {
      var more = apdu.length - at > miu;
      r = await this._block([(more ? 0x12 : 0x02) | this.block].concat(Array.from(apdu.slice(at, at + miu))), 0xb2);
      if ((r[0] & 1) !== this.block || (more ? (r[0] & 0xfe) !== 0xa2 : (r[0] & 0xee) !== 0x02)) throw TagLost("protocol error");
      this.block ^= 1;
    }
    var out = r.slice(1);
    while (r[0] & 0x10) {
      r = await this._block([0xa2 | this.block], 0xa2);
      if ((r[0] & 1) !== this.block || (r[0] & 0xee) !== 0x02) throw TagLost("protocol error");
      this.block ^= 1;
      out = out.concat(r.slice(1));
    }
    return out;
  };

  function toHex(bytes) {
    return Array.from(bytes).map(function (b) { return (b < 16 ? "0" : "") + b.toString(16); }).join("").toUpperCase();
  }
  function fromHex(hex) {
    return (hex.match(/../g) || []).map(function (h) { return parseInt(h, 16); });
  }

  /**
   * 置いてあるタグを 1 枚仕上げる。post(body) はサーバー（api/admin/tagwriter）とのやりとり。
   * サーバーが言うとおりにタグへ送り、応答をサーバーに返すことをくり返す
   */
  async function writeTag(reader, post) {
    await reader.activate();
    var r = await post({});
    while (r.apdu) {
      r = await post({ state: r.state, response: toHex(await reader.transceive(fromHex(r.apdu))) });
    }
    return r.done;
  }

  global.RcS380 = RcS380;
  global.writeTag = writeTag;
})(typeof window === "undefined" ? globalThis : window);
