<?php
declare(strict_types=1);

/** 管理画面の「設定」で変えられる項目（サイト名・ロゴ・パスワード・不正判定の数字・QR リンク） */

const DEFAULT_SITE_NAME = '明石高専祭バザー王投票';
const LOGO_MAX_BYTES = 2 * 1024 * 1024;
const LOGO_TYPES = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp'];

/** 不正判定の数字: 名前 => [最小, 最大]。suspicious_same_store_window_sec は画面では分で入力する */
const THRESHOLD_LIMITS = [
    'suspicious_same_store_window_sec' => [60, 3600],
    'suspicious_same_store_burst' => [2, 100],
    'suspicious_same_store_total' => [2, 1000],
    'suspicious_min_move_sec' => [0, 600],
    'suspicious_self_vote_min_taps' => [1, 1000],
    'suspicious_self_vote_percent' => [1, 100],
    'suspicious_total_taps' => [1, 1000],
];

/**
 * 設定をまとめて読む（ロゴの画像だけは大きいので除く）。同じリクエストの中では 1 回だけ DB に問い合わせる。
 * 更新した直後でまだテーブルが無いとき（管理画面を開くと作られる）は空にする
 * @return array<string, string>
 */
function load_settings(bool $fresh = false): array
{
    static $settings = null;
    if ($settings === null || $fresh) {
        try {
            $settings = array_column(db_all("SELECT name, value FROM app_settings WHERE name <> 'logo'"), 'value', 'name');
        } catch (PDOException $e) {
            if (db_errno($e) !== 1146) {
                throw $e;
            }
            $settings = [];
        }
    }
    return $settings;
}

/** 設定の値。DB につながらないときも画面を出せるよう、失敗したら null にする */
function setting(string $name): ?string
{
    try {
        return load_settings()[$name] ?? null;
    } catch (Throwable) {
        return null;
    }
}

/** @param array<string, ?string> $values null は「標準に戻す」（行を消す） */
function save_settings(array $values): void
{
    db_transaction(static function () use ($values): void {
        foreach ($values as $name => $value) {
            if ($value === null) {
                db_run('DELETE FROM app_settings WHERE name = ?', [$name]);
            } else {
                db_run('INSERT INTO app_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
            }
        }
    });
    load_settings(fresh: true);
}

// ---------------------------------------------------------------- サイト名・ロゴ
function site_name(): string
{
    return setting('site_name') ?? DEFAULT_SITE_NAME;
}

function save_site_name(mixed $name): void
{
    $name = clean_text($name, 40, 'サイト名');
    if ($name === '') {
        throw new InputError('サイト名を入力してください。');
    }
    save_settings(['site_name' => $name]);
}

/** @param mixed $file $_FILES の 1 件 */
function save_logo(mixed $file): void
{
    $error = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new InputError('ロゴの画像を選んでください。');
    }
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($error === UPLOAD_ERR_OK && $file['size'] > LOGO_MAX_BYTES)) {
        throw new InputError('画像が大きすぎます。2MBまでの画像にしてください。');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InputError('画像を受け取れませんでした。もう一度お試しください。');
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false || !isset(LOGO_TYPES[$info[2]]) || $info[0] < 1 || $info[1] < 1) {
        throw new InputError('PNG・JPEG・WebP の画像を選んでください。');
    }
    if ($info[0] > 5000 || $info[1] > 5000) {
        throw new InputError('画像の縦と横は、それぞれ5000ピクセルまでにしてください。');
    }
    $data = (string) file_get_contents($file['tmp_name']);
    save_settings(['logo' => $data, 'logo_meta' => json_encode([
        'type' => LOGO_TYPES[$info[2]], 'width' => $info[0], 'height' => $info[1], 'version' => substr(hash('sha256', $data), 0, 12),
    ])]);
}

/** @return ?array{src:string, width:int, height:int} 出さない設定なら null */
function logo_image(): ?array
{
    $raw = setting('logo_meta');
    if ($raw === 'none') {
        return null;
    }
    $meta = $raw === null ? null : json_decode($raw, true);
    return is_array($meta)
        ? ['src' => url('/logo?v=' . $meta['version']), 'width' => $meta['width'], 'height' => $meta['height']]
        : ['src' => asset('nitacfesta-logo.png'), 'width' => 1054, 'height' => 498];
}

// ---------------------------------------------------------------- 管理画面のログイン
/**
 * config.php のユーザー名・パスワードの目印。画面でパスワードを変えたあとに config.php の方を書き換えると目印が変わり、
 * config.php が優先になる（パスワードを忘れたときの戻し方）
 */
function config_login_mark(): string
{
    return hash_hmac('sha256', 'admin-login:' . config('admin_user') . "\0" . config('admin_password'), parse_key(config('sdm_mac_key')));
}

function admin_user_name(): string
{
    $s = load_settings();
    return login_from_settings($s) ? $s['admin_user'] : (string) config('admin_user');
}

function login_from_settings(array $s): bool
{
    return isset($s['admin_user'], $s['admin_password_hash'], $s['admin_config_mark'])
        && hash_equals($s['admin_config_mark'], config_login_mark());
}

function save_admin_login(string $user, string $password, string $confirm): void
{
    if (!preg_match('/^[A-Za-z0-9_.@-]{1,50}\z/', $user)) {
        throw new InputError('ユーザー名は、半角の英数字と _ . @ - で50文字までにしてください。');
    }
    if (!preg_match('/^[\x21-\x7E]{10,72}\z/', $password)) {
        throw new InputError('パスワードは、半角の英数字と記号で10文字以上72文字までにしてください（空白は使えません）。');
    }
    if ($password !== $confirm) {
        throw new InputError('2回入力したパスワードが違います。');
    }
    save_settings([
        'admin_user' => $user,
        'admin_password_hash' => password_hash($password, PASSWORD_BCRYPT),
        'admin_config_mark' => config_login_mark(),
    ]);
}

// ---------------------------------------------------------------- 不正判定の数字
/** @param array<string, string> $input 画面の入力 */
function save_thresholds(array $input): void
{
    $values = [];
    foreach (THRESHOLD_LIMITS as $name => [$min, $max]) {
        $unit = $name === 'suspicious_same_store_window_sec' ? 60 : 1;
        $v = $input[$name] ?? '';
        if (!preg_match('/^[0-9]{1,5}\z/', $v) || (int) $v * $unit < $min || (int) $v * $unit > $max) {
            throw new InputError('不正の判定の数字を見直してください。入れられる範囲から外れている欄があります。');
        }
        $values[$name] = (string) ((int) $v * $unit);
    }
    save_settings($values);
}

function reset_thresholds(): void
{
    save_settings(array_fill_keys(array_keys(THRESHOLD_LIMITS), null));
}
