<?php
declare(strict_types=1);

/**
 * 投票権の付与・投票・締め切り。
 * どの処理も「設定の行 → セッションの行」の順にロックする（順番をそろえてデッドロックを避ける）。
 * 締め切り・年度の切り替えは設定の行を排他ロックするので、処理中のタッチ・投票が終わってから切り替わる。
 */

/** 設定の行を共有ロックして読む */
function lock_settings_shared(): array
{
    return db_one('SELECT voting_closed, preparing FROM settings WHERE id = 1 LOCK IN SHARE MODE')
        ?? throw new RuntimeException('settings row is missing');
}

/**
 * uid+ctr の記録と残高 +1 を 1 つのトランザクションで行う。
 *   ok … 付与した / already_mine … 同じ人が受け取り済み / used … 使用済み（前の年度の URL も）
 *   closed … 締め切り後 / preparing … 準備中 / disabled … 停止中のタグ
 */
function redeem_tap(string $sessionId, string $uid, int $ctr): string
{
    return db_transaction(static function () use ($sessionId, $uid, $ctr): string {
        $s = lock_settings_shared();
        if ($s['voting_closed']) {
            return $s['preparing'] ? 'preparing' : 'closed';
        }
        $tag = db_one('SELECT is_active FROM tags WHERE uid = ?', [$uid]);
        if ($tag !== null && !$tag['is_active']) {
            return 'disabled';
        }
        $floor = db_one('SELECT min_ctr FROM tag_counters WHERE uid = ?', [$uid]);
        if ($floor !== null && $ctr <= $floor['min_ctr']) {
            return 'used';
        }

        // 行が無ければ作り、あれば排他ロックする
        db_run('INSERT INTO sessions (id) VALUES (?) ON DUPLICATE KEY UPDATE last_seen_at = CURRENT_TIMESTAMP(6)', [$sessionId]);
        try {
            db_run('INSERT INTO taps (uid, ctr, session_id) VALUES (?, ?, ?)', [$uid, $ctr, $sessionId]);
        } catch (PDOException $e) {
            if (db_errno($e) !== 1062) {
                throw $e;
            }
            $owner = db_one('SELECT session_id FROM taps WHERE uid = ? AND ctr = ?', [$uid, $ctr]);
            return ($owner['session_id'] ?? null) === $sessionId ? 'already_mine' : 'used';
        }
        db_run('UPDATE sessions SET balance = balance + 1, total_earned = total_earned + 1 WHERE id = ?', [$sessionId]);
        return 'ok';
    });
}

/**
 * 残高の確認・減算・票の記録を 1 つのトランザクションで行う。
 * @param list<array{organizationId:int, count:int}> $allocations parse_vote_request() で検証済みのもの
 * @return array{status:string, balance:int} status = ok | duplicate | insufficient | invalid | no_session | closed
 */
function cast_votes(string $sessionId, string $key, array $allocations): array
{
    return db_transaction(static function () use ($sessionId, $key, $allocations): array {
        $s = lock_settings_shared();
        $session = db_one('SELECT balance FROM sessions WHERE id = ? FOR UPDATE', [$sessionId]);
        if ($session === null) {
            return ['status' => 'no_session', 'balance' => 0];
        }
        $balance = (int) $session['balance'];

        // 同じキーの再送は何もしない。締め切り前に受け付けた投票の再送は、締め切り後でも成功扱いにする
        if (db_one('SELECT 1 FROM vote_requests WHERE session_id = ? AND idempotency_key = ?', [$sessionId, $key]) !== null) {
            return ['status' => 'duplicate', 'balance' => $balance];
        }
        if ($s['voting_closed']) {
            return ['status' => 'closed', 'balance' => $balance];
        }

        $ids = array_column($allocations, 'organizationId');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $valid = db_all("SELECT id FROM organizations WHERE is_active = 1 AND id IN ($marks) LOCK IN SHARE MODE", $ids);
        if (count($valid) !== count($ids)) {
            return ['status' => 'invalid', 'balance' => $balance];
        }
        $total = array_sum(array_column($allocations, 'count'));
        if ($total > $balance) {
            return ['status' => 'insufficient', 'balance' => $balance];
        }

        db_run('INSERT INTO vote_requests (session_id, idempotency_key, total) VALUES (?, ?, ?)', [$sessionId, $key, $total]);
        db_insert_many('votes', ['session_id', 'idempotency_key', 'organization_id', 'count'],
            array_map(static fn (array $a): array => [$sessionId, $key, $a['organizationId'], $a['count']], $allocations));
        db_run('UPDATE sessions SET balance = balance - ?, last_seen_at = CURRENT_TIMESTAMP(6) WHERE id = ?', [$total, $sessionId]);
        return ['status' => 'ok', 'balance' => $balance - $total];
    });
}

/** 投票を締め切る / 受付を始める（再開する） */
function set_voting_closed(bool $closed): array
{
    db_run('UPDATE settings SET voting_closed_at = ' . ($closed ? 'COALESCE(voting_closed_at, CURRENT_TIMESTAMP(6))' : 'NULL')
        . ', voting_closed = ?' . ($closed ? '' : ', preparing = 0') . ' WHERE id = 1', [(int) $closed]);
    clear_summary_cache(); // 管理画面にすぐ反映させる
    return get_voting_status();
}
