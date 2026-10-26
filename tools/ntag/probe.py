"""NTAG 424 DNA の状態を読むだけ（書き込みはしない）"""
import sys
import nfc

def apdu(tag, hexstr):
    r = tag.transceive(bytes.fromhex(hexstr))
    return r[:-2], r[-2:].hex().upper()

def on_connect(tag):
    print("tag type:", tag.type, " UID:", tag.identifier.hex().upper())
    # NDEF アプリ選択（DF name D2760000850101）
    print("select app:", apdu(tag, "00A4040007D276000085010100")[1])
    # GetVersion（ネイティブ 0x60 をラップ）
    d, sw = apdu(tag, "9060000000")
    ver = d
    while sw == "91AF":
        d, sw = apdu(tag, "90AF000000")
        ver += d
    print("GetVersion:", ver.hex().upper(), sw)
    # GetFileSettings File 02（認証なしでも読める）
    d, sw = apdu(tag, "90F500000102" + "00")
    print("FileSettings(02):", d.hex().upper(), sw)
    # NDEF ファイルを ISO で読む
    print("select file E104:", apdu(tag, "00A4000C02E104")[1])
    d, sw = apdu(tag, "00B0000002")
    nlen = int.from_bytes(d, "big") if sw == "9000" else 0
    d, sw = apdu(tag, f"00B00002{min(nlen, 250):02X}")
    print("NDEF len", nlen, sw)
    print("NDEF raw:", d.hex().upper())
    i = d.find(b"\x55")
    if i >= 0:
        prefix = {1: "http://www.", 2: "https://www.", 3: "http://", 4: "https://"}.get(d[i + 1], "")
        print("URL:", prefix + d[i + 2:].decode("ascii", "replace"))
    return False

clf = nfc.ContactlessFrontend("usb:054c:06c1")
try:
    print("reader:", clf)
    tag = clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]},
                      terminate=lambda: False)
finally:
    clf.close()
