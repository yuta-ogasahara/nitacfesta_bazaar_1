-- =====================================================================
-- 002: 管理画面の集計を「軽い集計（自動更新）」と「不正の疑い（必要時のみ）」に分割
--   - admin_stats() を廃止し、admin_summary() と admin_suspicious() に置き換える
--   - 不正の疑いの判定を「短い時間に何回タッチしたか」に変更
-- 既存のプロジェクトでは、この SQL を SQL Editor で 1 回実行する（何度実行しても安全）
-- =====================================================================

drop function if exists public.admin_stats(integer, integer);

-- ---------------------------------------------------------------------
-- 軽い集計: 合計・団体別得票・店舗別タップ数（管理画面が定期的に呼ぶ）
-- ---------------------------------------------------------------------
create or replace function public.admin_summary()
returns jsonb
language sql
stable
security definer
set search_path = public
as $$
  with
  org_totals as (
    select o.id, o.name, o.is_active, coalesce(sum(v.count), 0)::integer as votes
      from organizations o
      left join votes v on v.organization_id = o.id
     group by o.id
  ),
  store_taps as (
    select t.uid, st.name,
           count(*)::integer as taps,
           count(distinct t.session_id)::integer as sessions,
           max(t.created_at) as last_tap_at
      from taps t
      left join stores st on st.uid = t.uid
     group by t.uid, st.name
  )
  select jsonb_build_object(
    'generated_at', now(),
    'summary', jsonb_build_object(
      'sessions',       (select count(*) from sessions),
      'taps',           (select count(*) from taps),
      'votes',          (select coalesce(sum(count), 0) from votes),
      'unused_balance', (select coalesce(sum(balance), 0) from sessions)
    ),
    'organizations', coalesce((select jsonb_agg(to_jsonb(x) order by x.votes desc, x.id) from org_totals x), '[]'::jsonb),
    'stores',        coalesce((select jsonb_agg(to_jsonb(x) order by x.taps desc) from store_taps x), '[]'::jsonb)
  );
$$;

-- ---------------------------------------------------------------------
-- 不正の疑いがあるセッション（重いので、管理画面でボタンを押したときだけ呼ぶ）
--   p_tap_threshold    : 合計タップ数がこの回数以上
--   p_burst_window_sec : 「短い時間」の長さ（秒）
--   p_burst_count      : その時間内のタップ数がこの回数以上
-- ---------------------------------------------------------------------
create or replace function public.admin_suspicious(
  p_tap_threshold integer, p_burst_window_sec integer, p_burst_count integer)
returns jsonb
language plpgsql
stable
security definer
set search_path = public
as $$
declare
  v_window interval := make_interval(secs => p_burst_window_sec);
  v_result jsonb;
begin
  with
  windows as (
    -- 各タップから v_window 以内に、同じセッションが何回タップしたか
    select t1.session_id, t1.created_at,
           (select count(*) from taps t2
             where t2.session_id = t1.session_id
               and t2.created_at >= t1.created_at
               and t2.created_at <  t1.created_at + v_window)::integer as cnt
      from taps t1
  ),
  bursts as (
    select session_id, max(cnt) as max_burst from windows group by session_id
  ),
  flagged as (
    select s.id, s.balance, s.total_earned, s.created_at, s.last_seen_at, b.max_burst,
           (select count(distinct t.uid) from taps t where t.session_id = s.id)::integer as distinct_uids
      from sessions s
      join bursts b on b.session_id = s.id
     where s.total_earned >= p_tap_threshold or b.max_burst >= p_burst_count
     order by b.max_burst desc, s.total_earned desc
     limit 200
  )
  select jsonb_build_object(
    'generated_at', now(),
    'items', coalesce(jsonb_agg(jsonb_build_object(
      'session', left(f.id, 12),
      'taps', f.total_earned,
      'max_burst', f.max_burst,
      'balance', f.balance,
      'distinct_uids', f.distinct_uids,
      'created_at', f.created_at,
      'last_seen_at', f.last_seen_at) order by f.max_burst desc, f.total_earned desc), '[]'::jsonb))
    into v_result
    from flagged f;
  return v_result;
end;
$$;

revoke all on function public.admin_summary()                            from public, anon, authenticated;
revoke all on function public.admin_suspicious(integer, integer, integer) from public, anon, authenticated;
grant execute on function public.admin_summary()                            to service_role;
grant execute on function public.admin_suspicious(integer, integer, integer) to service_role;
