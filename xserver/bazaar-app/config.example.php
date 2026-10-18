<?php
// config.php にコピーして値を設定する。config.php は Web から見えない場所（bazaar-app/）に置くこと
return [
    // ---- Supabase ----
    // プロジェクト設定 > API から取得。service_role キーは絶対にブラウザへ出さないこと
    'supabase_url' => 'https://xxxxxxxxxxxx.supabase.co',
    'supabase_service_role_key' => 'eyJhbGciOi...',

    // ---- NTAG 424 DNA ----
    // SDM の MAC 計算に使う AES-128 鍵（SDMFileRead に設定した鍵）。HEX 32 桁
    // 生成例: php -r 'echo strtoupper(bin2hex(random_bytes(16))), "\n";'
    'sdm_mac_key' => '00000000000000000000000000000000',

    // ---- 管理画面（Basic 認証） ----
    // パスワードが空だと管理画面には誰も入れない
    'admin_user' => 'admin',
    'admin_password' => '',

    // ---- 不正検知のしきい値 ----
    // このタップ数以上のセッションを要注意として表示
    'suspicious_tap_threshold' => 10,
    // 「短い時間」（秒）の中で suspicious_burst_count 回以上タップしたセッションを要注意として表示
    'suspicious_burst_window_sec' => 300,
    'suspicious_burst_count' => 6,

    // ---- 公開場所 ----
    // https://www.nitacfesta.com/Bazaarforms で公開する場合は '/Bazaarforms'（末尾の / は付けない）
    'base_path' => '/Bazaarforms',
    // https で公開するなら true のまま。http://localhost で動作確認するときだけ false にする
    'cookie_secure' => true,
];
