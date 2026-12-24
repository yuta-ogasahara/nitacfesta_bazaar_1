-- 明石高専祭バザー王投票のテーブル（MySQL 5.7 以上 / MariaDB 10.5 以上）
-- 管理画面を最初に開いたときに自動で作られるので、手で実行する必要はない。
-- 日時はすべて日本時間で保存する。

CREATE TABLE IF NOT EXISTS organizations (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  description VARCHAR(200) NOT NULL DEFAULT '',
  sort_order  INT NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NFC タグ。organization_id があればその団体のタグ。無ければ label（「予備」など）を名前として使う
CREATE TABLE IF NOT EXISTS tags (
  uid             CHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  organization_id BIGINT UNSIGNED NULL,
  label           VARCHAR(100) NOT NULL DEFAULT '',
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  CONSTRAINT tags_org_fk FOREIGN KEY (organization_id) REFERENCES organizations (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- タグごとの「ここまでの番号は使えない」。年度を切り替えて taps を空にしても、前の年度の URL を使わせないため。
-- タグの登録を消しても残す（tags への外部キーは付けない）
CREATE TABLE IF NOT EXISTS tag_counters (
  uid     CHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  min_ctr INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 匿名セッション。id は Cookie のトークンの SHA-256
CREATE TABLE IF NOT EXISTS sessions (
  id           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  balance      INT UNSIGNED NOT NULL DEFAULT 0,
  total_earned INT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  last_seen_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- タップの記録。uid + ctr の組は一度しか使えない
CREATE TABLE IF NOT EXISTS taps (
  uid        CHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ctr        INT UNSIGNED NOT NULL,
  session_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (uid, ctr),
  KEY taps_session_idx (session_id, created_at),
  CONSTRAINT taps_session_fk FOREIGN KEY (session_id) REFERENCES sessions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 投票リクエスト。同じセッション・同じキーは一度だけ処理する
CREATE TABLE IF NOT EXISTS vote_requests (
  session_id      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  idempotency_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  total           INT UNSIGNED NOT NULL,
  created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (session_id, idempotency_key),
  CONSTRAINT vote_requests_session_fk FOREIGN KEY (session_id) REFERENCES sessions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS votes (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  session_id      CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  idempotency_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  organization_id BIGINT UNSIGNED NOT NULL,
  count           INT UNSIGNED NOT NULL,
  created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY votes_org_idx (organization_id),
  CONSTRAINT votes_request_fk FOREIGN KEY (session_id, idempotency_key) REFERENCES vote_requests (session_id, idempotency_key),
  CONSTRAINT votes_org_fk FOREIGN KEY (organization_id) REFERENCES organizations (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 前の年度までの記録（CSV と全データの控え）
CREATE TABLE IF NOT EXISTS archives (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  label      VARCHAR(100) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS archive_files (
  archive_id BIGINT UNSIGNED NOT NULL,
  name       VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  content_gz LONGBLOB NOT NULL,
  PRIMARY KEY (archive_id, name),
  CONSTRAINT archive_files_fk FOREIGN KEY (archive_id) REFERENCES archives (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 設定（1 行だけ）。最初は「準備中」（受付していない）から始まる
CREATE TABLE IF NOT EXISTS settings (
  id               TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  voting_closed    TINYINT(1) NOT NULL DEFAULT 1,
  preparing        TINYINT(1) NOT NULL DEFAULT 1,
  voting_closed_at DATETIME(6) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (id) VALUES (1);

-- 管理画面の「設定」で変えた項目だけが入る。無い項目は config.php か標準の値を使う
CREATE TABLE IF NOT EXISTS app_settings (
  name  VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  value LONGBLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
