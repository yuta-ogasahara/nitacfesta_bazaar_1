<?php
// config.php にコピーして値を設定する。config.php は Web から見えない場所（bazaar-app/）に置くこと
return [
    // ---- データベース（XServer のサーバーパネル > MySQL設定 で作ったもの） ----
    // ホスト名は「MySQL設定」のページの下に書いてある（例: localhost や mysql1234.xserver.jp）
    'db_host' => 'localhost',
    'db_name' => '',
    'db_user' => '',
    'db_password' => '',

    // ---- NTAG 424 DNA ----
    // SDM の MAC 計算に使う AES-128 鍵（SDMFileRead に設定した鍵）。HEX 32 桁
    // 生成例: php -r 'echo strtoupper(bin2hex(random_bytes(16))), "\n";'
    'sdm_mac_key' => '00000000000000000000000000000000',

    // 全タグ共通の Key 0（マスターキー）。新しいタグを管理画面で書き込むときだけ要る。HEX 32 桁
    'ntag_key0' => '',
    // タグに書き込む住所。変えると、それから書き込むタグだけに使われる
    // 'tag_url' => 'https://www.nitacfesta.com/Bazaarforms/t',

    // ---- 管理画面（Basic 認証） ----
    // 管理画面の「設定」で変えると、そちらが使われる。忘れたときは、ここを新しい値に書き換えるとここの値に戻る。
    // 「設定」で変えておらず、ここのパスワードも空だと、管理画面には誰も入れない
    'admin_user' => 'admin',
    'admin_password' => '',

    // ---- 不正検知のしきい値（書かなければこの値。管理画面の「設定」で変えると、そちらが使われる） ----
    'suspicious_same_store_window_sec' => 300, // 同じ店舗のタグに、この秒数の中で…
    'suspicious_same_store_burst' => 4,        //   …この回数以上タッチ → 高
    'suspicious_same_store_total' => 5,        // 同じ店舗のタグに合計この回数以上 → 中
    'suspicious_min_move_sec' => 20,           // 別の店舗へこの秒数未満で続けてタッチ → 中
    'suspicious_self_vote_min_taps' => 5,      // この回数以上タッチし、下の割合以上が 1 店舗で、
    'suspicious_self_vote_percent' => 70,      //   票もこの割合（%）以上をその店舗に投票 → 高
    'suspicious_total_taps' => 25,             // 合計この回数以上 → 参考

    // ---- QR コード（NFC が読めないスマホ用） ----
    'qr_ttl_sec' => 90,   // 発行から何秒使えるか
    'qr_link_salt' => '', // 変えると QR ページのリンクがすべて変わる。管理画面の「設定」で作り直したあとは使われない

    // ---- 公開場所 ----
    // https://www.nitacfesta.com/Bazaarforms で公開する場合は '/Bazaarforms'（末尾の / は付けない）
    'base_path' => '/Bazaarforms',
    // https で公開するなら true のまま。http://localhost で動作確認するときだけ false にする
    'cookie_secure' => true,

    // ---- 以前の Supabase 版からデータを取り込むときだけ書く。取り込んだら消してよい ----
    // 'supabase_url' => 'https://xxxxxxxxxxxx.supabase.co',
    // 'supabase_service_role_key' => '',
];
