"""
NTAG 424 DNA を明石高専祭バザー王投票（PHP 版）用に設定する。

  python -u ntag424.py check   … 読み取りと Key 0 の認証テストだけ（タグは変更しない）
  python -u ntag424.py write   … URL 書き込み → SDM 設定 → Key 1 変更 → 読み戻して検証
  python -u ntag424.py verify  … URL を読んで、新しい鍵で CMAC を検証するだけ

Key 0 の変更はこのスクリプトでは行わない（別途、確認してから行う）。
参照: NXP NT4H2421Gx データシート, AN12196
"""
import os
import re
import sys
import zlib
import datetime

import nfc
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes
from cryptography.hazmat.primitives.cmac import CMAC

HERE = os.path.dirname(os.path.abspath(__file__))
CONFIG_PHP = os.environ.get("BAZAAR_CONFIG_PHP", os.path.join(HERE, "..", "..", "config.php"))
LOG = os.path.join(HERE, "tag-log.csv")

URL_HOST_PATH = "www.nitacfesta.com/Bazaarforms/t"  # https:// は NDEF の識別子 0x04 で表す
DEFAULT_KEY = bytes(16)


def load_new_key() -> bytes:
    text = open(CONFIG_PHP, encoding="utf-8").read()
    m = re.search(r"'sdm_mac_key'\s*=>\s*'([0-9A-Fa-f]{32})'", text)
    if not m:
        raise SystemExit("config.php に sdm_mac_key が見つかりません")
    return bytes.fromhex(m.group(1))


# ---------------------------------------------------------------- 暗号
def aes_cbc_enc(key, iv, data):
    e = Cipher(algorithms.AES(key), modes.CBC(iv)).encryptor()
    return e.update(data) + e.finalize()


def aes_cbc_dec(key, iv, data):
    d = Cipher(algorithms.AES(key), modes.CBC(iv)).decryptor()
    return d.update(data) + d.finalize()


def aes_ecb_enc(key, data):
    e = Cipher(algorithms.AES(key), modes.ECB()).encryptor()
    return e.update(data) + e.finalize()


def cmac(key, data):
    c = CMAC(algorithms.AES(key))
    c.update(data)
    return c.finalize()


def mac_t(key, data):
    """CMAC の奇数番目のバイト 8 バイト"""
    return cmac(key, data)[1::2]


def pad(data):
    """ISO/IEC 9797-1 パディング方法 2（常に 0x80 を付ける）"""
    data = data + b"\x80"
    return data + bytes((-len(data)) % 16)


def sdm_mac(key, uid_hex, ctr_hex):
    """lib/cmac.ts の computeSdmMac と同じ計算"""
    sv2 = bytes.fromhex("3CC300010080") + bytes.fromhex(uid_hex) + bytes.fromhex(ctr_hex)[::-1]
    return mac_t(cmac(key, sv2), b"").hex().upper()


# ---------------------------------------------------------------- 通信
class TagError(Exception):
    pass


class Ntag424:
    def __init__(self, tag):
        self.tag = tag
        self.ti = None

    def apdu(self, hexstr_or_bytes):
        data = bytes.fromhex(hexstr_or_bytes) if isinstance(hexstr_or_bytes, str) else hexstr_or_bytes
        r = self.tag.transceive(data)
        return r[:-2], r[-2:].hex().upper()

    def native(self, cmd, data=b""):
        apdu = bytes([0x90, cmd, 0x00, 0x00])
        apdu += (bytes([len(data)]) + data) if data else b""
        apdu += b"\x00"
        return self.apdu(apdu)

    def select_app(self):
        _, sw = self.apdu("00A4040007D276000085010100")
        if sw != "9000":
            raise TagError(f"select app failed {sw}")

    # --- AuthenticateEV2First
    def authenticate(self, key_no, key):
        d, sw = self.native(0x71, bytes([key_no, 0x00]))
        if sw != "91AF":
            raise TagError(f"auth step1 failed {sw}")
        rnd_b = aes_cbc_dec(key, bytes(16), d)
        rnd_a = os.urandom(16)
        msg = aes_cbc_enc(key, bytes(16), rnd_a + rnd_b[1:] + rnd_b[:1])
        d, sw = self.native(0xAF, msg)
        if sw != "9100":
            raise TagError(f"auth step2 failed {sw}（鍵が違う可能性）")
        plain = aes_cbc_dec(key, bytes(16), d)
        ti, rnd_a2 = plain[:4], plain[4:20]
        if rnd_a2 != rnd_a[1:] + rnd_a[:1]:
            raise TagError("auth: RndA mismatch")
        ctx = rnd_a[0:2] + bytes(x ^ y for x, y in zip(rnd_a[2:8], rnd_b[0:6])) + rnd_b[6:16] + rnd_a[8:16]
        self.k_enc = cmac(key, bytes.fromhex("A55A00010080") + ctx)
        self.k_mac = cmac(key, bytes.fromhex("5AA500010080") + ctx)
        self.ti = ti
        self.cmd_ctr = 0

    def _ctr(self):
        return self.cmd_ctr.to_bytes(2, "little")

    def full(self, cmd, header, data):
        """CommMode.Full のコマンド（暗号化 + MAC）"""
        iv = aes_ecb_enc(self.k_enc, bytes.fromhex("A55A") + self.ti + self._ctr() + bytes(8))
        enc = aes_cbc_enc(self.k_enc, iv, pad(data)) if data else b""
        mac = mac_t(self.k_mac, bytes([cmd]) + self._ctr() + self.ti + header + enc)
        d, sw = self.native(cmd, header + enc + mac)
        if sw != "9100":
            raise TagError(f"cmd {cmd:02X} failed {sw}")
        self.cmd_ctr += 1
        # 応答 MAC の検証
        if len(d) >= 8:
            expect = mac_t(self.k_mac, b"\x00" + self._ctr() + self.ti + d[:-8])
            if expect != d[-8:]:
                raise TagError(f"cmd {cmd:02X}: response MAC mismatch")
        return d

    # --- 便利関数
    def file_settings(self):
        d, sw = self.native(0xF5, b"\x02")
        return d.hex().upper(), sw

    def read_ndef(self):
        _, sw = self.apdu("00A4000C02E104")
        if sw != "9000":
            raise TagError(f"select E104 failed {sw}")
        d, sw = self.apdu("00B0000002")
        nlen = int.from_bytes(d, "big")
        if nlen == 0:
            return b""
        d, sw = self.apdu(f"00B00002{nlen:02X}")
        if sw != "9000":
            raise TagError(f"read ndef failed {sw}")
        return d

    def write_ndef_plain(self, content):
        _, sw = self.apdu("00A4000C02E104")
        if sw != "9000":
            raise TagError(f"select E104 failed {sw}")
        _, sw = self.apdu(bytes([0x00, 0xD6, 0x00, 0x00, len(content)]) + content)
        if sw != "9000":
            raise TagError(f"write ndef failed {sw}")


def ndef_file():
    """NDEF ファイルの中身と、UID / ctr / cmac の位置（ファイル先頭からのバイト数）"""
    rest = (URL_HOST_PATH + "?uid=" + "0" * 14 + "&ctr=" + "0" * 6 + "&cmac=" + "0" * 16).encode()
    payload = b"\x04" + rest                       # 0x04 = "https://"
    record = bytes([0xD1, 0x01, len(payload), 0x55]) + payload
    content = len(record).to_bytes(2, "big") + record
    offs = {
        "uid": content.index(b"uid=") + 4,
        "ctr": content.index(b"ctr=") + 4,
        "cmac": content.index(b"cmac=") + 5,
    }
    return content, offs


def url_from_ndef(d):
    """短いレコード 1 つの URI レコード（D1 01 <len> 55 <prefix> ...）を読む"""
    if len(d) < 5 or d[1] != 0x01 or d[3] != 0x55:
        return None
    payload = d[4:4 + d[2]]
    prefix = {1: "http://www.", 2: "https://www.", 3: "http://", 4: "https://"}.get(payload[0], "")
    return prefix + payload[1:].decode("ascii", "replace")


def verify_url(url, key):
    m = re.search(r"uid=([0-9A-F]{14})&ctr=([0-9A-F]{6})&cmac=([0-9A-F]{16})$", url or "")
    if not m:
        return False, "URL の形が違う"
    uid, ctr, mac = m.groups()
    expect = sdm_mac(key, uid, ctr)
    return expect == mac, f"uid={uid} ctr={int(ctr, 16)} cmac={mac} 期待値={expect}"


def log(uid, status, note=""):
    new = not os.path.exists(LOG)
    with open(LOG, "a", encoding="utf-8") as f:
        if new:
            f.write("time,uid,status,note\n")
        f.write(f"{datetime.datetime.now().isoformat(timespec='seconds')},{uid},{status},{note}\n")


# ---------------------------------------------------------------- 処理
def run(mode, tag):
    t = Ntag424(tag)
    uid = tag.identifier.hex().upper()
    new_key = load_new_key()
    print("UID:", uid)
    t.select_app()
    fs, sw = t.file_settings()
    print("FileSettings(02):", fs, sw)
    url = url_from_ndef(t.read_ndef())
    print("現在の URL:", url)

    if mode == "check":
        t.select_app()
        t.authenticate(0, DEFAULT_KEY)
        print("Key 0 = 初期値（全部 0）で認証できました")
        return

    if mode == "verify":
        ok, info = verify_url(url, new_key)
        print("検証:", "OK" if ok else "NG", info)
        return

    # ---- write
    content, offs = ndef_file()
    print("書き込む URL:", url_from_ndef(content[2:]), " offsets:", offs)

    # 1. URL（いまは書き込みが誰でもできる設定なので、ISO UpdateBinary で書く）
    t.select_app()
    t.write_ndef_plain(content)
    print("1. URL を書き込みました")

    # 2. SDM 設定（Key 0 で認証、CommMode.Full）
    t.select_app()
    t.authenticate(0, DEFAULT_KEY)
    o3 = lambda v: v.to_bytes(3, "little")
    settings = (
        bytes([0x40])                 # FileOption: SDM 有効, CommMode 平文
        + bytes.fromhex("00E0")       # AccessRights: RW=0 Change=0 / Read=E Write=0
        + bytes([0xC1])               # SDMOptions: UID ミラー, ReadCtr ミラー, ASCII
        + bytes.fromhex("F1E1")       # SDMAccessRights: CtrRet=1 / MetaRead=E(平文) FileRead=1
        + o3(offs["uid"]) + o3(offs["ctr"])
        + o3(offs["cmac"])            # SDMMACInputOffset（= SDMMACOffset、MAC 対象は空）
        + o3(offs["cmac"])            # SDMMACOffset
    )
    t.full(0x5F, b"\x02", settings)
    print("2. SDM を設定しました")

    # 3. Key 1 を新しい鍵に（Key 0 の認証のまま）
    crc = (zlib.crc32(new_key) ^ 0xFFFFFFFF).to_bytes(4, "little")
    data = bytes(a ^ b for a, b in zip(new_key, DEFAULT_KEY)) + b"\x01" + crc
    t.full(0xC4, b"\x01", data)
    print("3. Key 1 を変更しました（鍵バージョン 01）")

    # 4. 読み戻して検証
    t.select_app()
    fs, sw = t.file_settings()
    print("FileSettings(02):", fs, sw)
    url = url_from_ndef(t.read_ndef())
    print("読み戻した URL:", url)
    ok, info = verify_url(url, new_key)
    print("4. 検証:", "OK" if ok else "NG", info)
    log(uid, "written-ok" if ok else "written-NG", info)


FACTORY_SETTINGS = "0000E0EE000100"
TARGET_SETTINGS = "004000E0000100C1F1E12C00003F00004B00004B0000"


def resume(t, uid):
    new_key = load_new_key()
    t.select_app()
    t.authenticate(0, DEFAULT_KEY)
    crc = (zlib.crc32(new_key) ^ 0xFFFFFFFF).to_bytes(4, "little")
    try:
        t.full(0xC4, b"\x01", new_key + b"\x01" + crc)
        print("Key 1 を変更しました", flush=True)
    except TagError as e:
        print(f"Key 1 は変更済みのようです（{e}）", flush=True)
    t.select_app()
    url = url_from_ndef(t.read_ndef())
    ok, info = verify_url(url, new_key)
    print("検証:", "OK" if ok else "NG", info, flush=True)
    log(uid, "written-ok" if ok else "written-NG", info)


def done_uids():
    if not os.path.exists(LOG):
        return set()
    return {l.split(",")[1] for l in open(LOG, encoding="utf-8") if ",written-ok," in l}


def beep(ok):
    try:
        import winsound
        if ok:
            winsound.Beep(1500, 150); winsound.Beep(2000, 150)
        else:
            winsound.Beep(400, 800)
    except Exception:
        pass


def batch(count):
    """新品のタグを count 枚、連続で書き込む。タグを外すと次を待つ"""
    clf = nfc.ContactlessFrontend("usb:054c:06c1")
    written = 0

    def on_connect(tag):
        nonlocal written
        uid = tag.identifier.hex().upper()
        if uid in done_uids():
            print(f"[{uid}] 書き込み済みのタグです。外して次のタグを置いてください", flush=True)
            beep(True)
            return True
        try:
            t = Ntag424(tag)
            t.select_app()
            fs, _ = t.file_settings()
            if fs == TARGET_SETTINGS:
                # 前回 SDM 設定のあとで外れたタグ。Key 1 の変更と検証だけやり直す
                print(f"[{uid}] 途中まで書き込まれたタグです。続きを行います", flush=True)
                resume(t, uid)
                fs = None
            if fs is not None and fs != FACTORY_SETTINGS:
                print(f"[{uid}] 新品の設定ではないので飛ばします（{fs}）", flush=True)
                log(uid, "skipped", f"settings={fs}")
                beep(False)
                return True
            if fs is not None:
                run("write", tag)
            ok = uid in done_uids()
        except Exception as e:
            print(f"[{uid}] エラー: {e}", flush=True)
            log(uid, "error", str(e).replace(",", " "))
            ok = False
        if ok:
            written += 1
            print(f"=== {written}/{count} 枚目 完了（{uid}）。外して次のタグを置いてください ===", flush=True)
        else:
            print(f"=== [{uid}] 失敗。いったん外して、置き直してください ===", flush=True)
        beep(ok)
        return True  # 外されるまで待つ

    try:
        print(f"{count} 枚書き込みます。タグを 1 枚置いてください", flush=True)
        while written < count:
            if not clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}):
                break
        print(f"終了: {written} 枚書き込みました", flush=True)
    finally:
        clf.close()


def main():
    mode = sys.argv[1] if len(sys.argv) > 1 else "check"
    if mode == "batch":
        return batch(int(sys.argv[2]) if len(sys.argv) > 2 else 1)
    if mode not in ("check", "write", "verify"):
        raise SystemExit(__doc__)
    clf = nfc.ContactlessFrontend("usb:054c:06c1")
    try:
        def on_connect(tag):
            try:
                run(mode, tag)
            except TagError as e:
                print("エラー:", e)
            return False
        clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}, terminate=lambda: False)
    finally:
        clf.close()


if __name__ == "__main__":
    main()
