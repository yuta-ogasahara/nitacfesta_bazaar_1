<?php
declare(strict_types=1);

test('CSV: BOM 付き・CRLF・引用符と数式インジェクション対策', static function () {
    $csv = to_csv(['名前', '値'], [['a,b', '=1+1'], ['say "hi"', null], [3, true]]);
    expect_same("\u{FEFF}名前,値\r\n\"a,b\",'=1+1\r\n\"say \"\"hi\"\"\",\r\n3,true\r\n", $csv);
});

test('セッション: トークンは base64url 43 文字で、検証に通る', static function () {
    $t = new_session_token();
    expect_same(43, strlen($t));
    expect_true(is_valid_session_token($t));
    expect_same(false, is_valid_session_token($t . "\n"));
    expect_same(false, is_valid_session_token(substr($t, 1)));
    expect_same(false, is_valid_session_token(null));
});

test('セッション: DB 用 ID は Node 版と同じ SHA-256（HEX 小文字）', static function () {
    // node -e 'console.log(require("crypto").createHash("sha256").update("abc").digest("hex"))'
    expect_same('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', session_id_from_token('abc'));
});
