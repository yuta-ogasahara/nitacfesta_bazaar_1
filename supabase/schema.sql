-- =====================================================================
-- 学園祭 NFC 投票システム スキーマ
-- Supabase の SQL Editor に貼り付けて実行する（何度実行しても安全）
-- =====================================================================

-- ---------------------------------------------------------------------
-- 投票先団体（ハードコードせず、このテーブルで管理する）
-- ---------------------------------------------------------------------
create table if not exists public.organizations (
  id          bigint generated always as identity primary key,
  name        text    not null,
  description text,
  sort_order  integer not null default 0,
  is_active   boolean not null default true,
  created_at  timestamptz not null default now()
);

-- ---------------------------------------------------------------------
-- 店舗（任意）。NFC タグの UID と店舗名の対応表。未登録 UID も受け付ける
-- ---------------------------------------------------------------------
create table if not exists public.stores (
  uid  text primary key check (uid ~ '^[0-9A-F]{14}$'),
  name text not null
);

-- ---------------------------------------------------------------------
-- 匿名セッション。id は Cookie トークンの SHA-256（HEX）。生トークンは保存しない
-- ---------------------------------------------------------------------
create table if not exists public.sessions (
  id           text primary key check (id ~ '^[0-9a-f]{64}$'),
  balance      integer not null default 0 check (balance >= 0),
  total_earned integer not null default 0 check (total_earned >= 0),
  created_at   timestamptz not null default now(),
  last_seen_at timestamptz not null default now()
);

-- ---------------------------------------------------------------------
-- タップ記録（リプレイ防止）。uid + ctr の組は一度しか使えない
-- ---------------------------------------------------------------------
create table if not exists public.taps (
  uid        text    not null check (uid ~ '^[0-9A-F]{14}$'),
  ctr        integer not null check (ctr between 0 and 16777215),
  session_id text    not null references public.sessions(id),
  created_at timestamptz not null default now(),
  primary key (uid, ctr)
);
create index if not exists taps_session_idx on public.taps (session_id, created_at);
create index if not exists taps_created_idx on public.taps (created_at);

-- ---------------------------------------------------------------------
-- 投票リクエスト（冪等性キー）。同一セッション・同一キーは一度だけ処理
-- ---------------------------------------------------------------------
create table if not exists public.vote_requests (
  session_id      text not null references public.sessions(id),
  idempotency_key text not null check (char_length(idempotency_key) between 8 and 100),
  total           integer not null check (total > 0),
  created_at      timestamptz not null default now(),
  primary key (session_id, idempotency_key)
);

-- ---------------------------------------------------------------------
-- 票（1 リクエストで複数団体に分配できる）
-- ---------------------------------------------------------------------
create table if not exists public.votes (
  id              bigint generated always as identity primary key,
  session_id      text    not null,
  idempotency_key text    not null,
  organization_id bigint  not null references public.organizations(id),
  count           integer not null check (count > 0),
  created_at      timestamptz not null default now(),
  foreign key (session_id, idempotency_key)
    references public.vote_requests(session_id, idempotency_key)
);
create index if not exists votes_org_idx on public.votes (organization_id);
create index if not exists votes_session_idx on public.votes (session_id);

-- ---------------------------------------------------------------------
-- 設定（1 行だけ）。投票の締め切り状態を持つ
-- ---------------------------------------------------------------------
create table if not exists public.settings (
  id               boolean primary key default true check (id),
  voting_closed    boolean not null default false,
  voting_closed_at timestamptz
);
insert into public.settings (id) values (true) on conflict (id) do nothing;

-- ---------------------------------------------------------------------
-- RLS: 全テーブル有効化・ポリシーなし → anon / authenticated からは一切読めない。
-- アプリはサーバー側で service_role キーを使う（RLS をバイパス）
-- ---------------------------------------------------------------------
alter table public.organizations enable row level security;
alter table public.stores        enable row level security;
alter table public.sessions      enable row level security;
alter table public.taps          enable row level security;
alter table public.vote_requests enable row level security;
alter table public.votes         enable row level security;
alter table public.settings      enable row level security;

-- =====================================================================
-- 関数
-- =====================================================================

-- ---------------------------------------------------------------------
-- タップ受付: uid+ctr の記録と残高+1 を単一トランザクションで行う
--   status = 'ok'           : 付与成功
--          = 'already_mine' : 同じセッションが既に使用済み（再送）。付与済みなので成功扱い
--          = 'used'         : 他のセッションが使用済み
--          = 'closed'       : 投票が締め切られている（何も記録しない）
-- ---------------------------------------------------------------------
create or replace function public.redeem_tap(p_session text, p_uid text, p_ctr integer)
returns table (status text, balance integer)
language plpgsql
security definer
set search_path = public
as $$
declare
  v_owner  text;
  v_bal    integer;
  v_closed boolean;
begin
  -- 締め切り操作と同時に走っても取りこぼさないよう、設定行を共有ロックして読む
  select st.voting_closed into v_closed from settings st where st.id for share;
  if coalesce(v_closed, false) then
    select s.balance into v_bal from sessions s where s.id = p_session;
    return query select 'closed'::text, coalesce(v_bal, 0);
    return;
  end if;

  insert into sessions (id) values (p_session) on conflict (id) do nothing;

  insert into taps (uid, ctr, session_id) values (p_uid, p_ctr, p_session)
  on conflict (uid, ctr) do nothing;

  if not found then
    select t.session_id into v_owner from taps t where t.uid = p_uid and t.ctr = p_ctr;
    select s.balance into v_bal from sessions s where s.id = p_session;
    return query select
      case when v_owner = p_session then 'already_mine' else 'used' end, v_bal;
    return;
  end if;

  update sessions s
     set balance = s.balance + 1,
         total_earned = s.total_earned + 1,
         last_seen_at = now()
   where s.id = p_session
  returning s.balance into v_bal;

  return query select 'ok'::text, v_bal;
end;
$$;

-- ---------------------------------------------------------------------
-- 投票確定: 残高チェック・減算・票記録を単一トランザクションで行う
--   p_allocations = [{"organization_id": 1, "count": 2}, ...]
--   戻り値 jsonb: { status, balance }
--     status = 'ok' | 'duplicate' | 'insufficient' | 'invalid' | 'no_session' | 'closed'
-- ---------------------------------------------------------------------
create or replace function public.cast_votes(p_session text, p_key text, p_allocations jsonb)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_bal     integer;
  v_total   integer;
  v_items   integer;
  v_valid   integer;
  v_distinct integer;
  v_closed  boolean;
begin
  -- 同一セッションの並行リクエストを直列化する
  select s.balance into v_bal from sessions s where s.id = p_session for update;
  if not found then
    return jsonb_build_object('status', 'no_session', 'balance', 0);
  end if;

  -- 冪等性: 同じキーの再送は何もしない
  if exists (select 1 from vote_requests r
              where r.session_id = p_session and r.idempotency_key = p_key) then
    return jsonb_build_object('status', 'duplicate', 'balance', v_bal);
  end if;

  -- 締め切り後は受け付けない（締め切り前に受け付けた投票の再送は上の duplicate で成功扱い）
  select st.voting_closed into v_closed from settings st where st.id for share;
  if coalesce(v_closed, false) then
    return jsonb_build_object('status', 'closed', 'balance', v_bal);
  end if;

  if p_allocations is null or jsonb_typeof(p_allocations) <> 'array' then
    return jsonb_build_object('status', 'invalid', 'balance', v_bal);
  end if;

  with a as (
    select (e->>'organization_id')::bigint as org_id, (e->>'count')::integer as cnt
      from jsonb_array_elements(p_allocations) e
  )
  select count(*),
         coalesce(sum(cnt), 0),
         count(*) filter (where cnt > 0 and exists (
           select 1 from organizations o where o.id = a.org_id and o.is_active)),
         count(distinct org_id)
    into v_items, v_total, v_valid, v_distinct
    from a;

  if v_items = 0 or v_valid <> v_items or v_distinct <> v_items then
    return jsonb_build_object('status', 'invalid', 'balance', v_bal);
  end if;

  if v_total > v_bal then
    return jsonb_build_object('status', 'insufficient', 'balance', v_bal);
  end if;

  insert into vote_requests (session_id, idempotency_key, total)
  values (p_session, p_key, v_total);

  insert into votes (session_id, idempotency_key, organization_id, count)
  select p_session, p_key, (e->>'organization_id')::bigint, (e->>'count')::integer
    from jsonb_array_elements(p_allocations) e;

  update sessions s
     set balance = s.balance - v_total, last_seen_at = now()
   where s.id = p_session
  returning s.balance into v_bal;

  return jsonb_build_object('status', 'ok', 'balance', v_bal);
end;
$$;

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
    'voting', (select jsonb_build_object('closed', st.voting_closed, 'closed_at', st.voting_closed_at)
                 from settings st where st.id),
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

-- ---------------------------------------------------------------------
-- 投票の締め切り / 再開（管理画面のボタンから呼ぶ）
-- ---------------------------------------------------------------------
create or replace function public.set_voting_closed(p_closed boolean)
returns jsonb
language plpgsql
security definer
set search_path = public
as $$
declare
  v_result jsonb;
begin
  -- 処理中のタッチ・投票（設定行を共有ロック中）が終わるのを待ってから切り替わる
  update settings st
     set voting_closed = p_closed,
         voting_closed_at = case when p_closed then coalesce(st.voting_closed_at, now()) else null end
   where st.id
  returning jsonb_build_object('closed', st.voting_closed, 'closed_at', st.voting_closed_at) into v_result;
  return v_result;
end;
$$;

revoke all on function public.admin_summary()                            from public, anon, authenticated;
revoke all on function public.admin_suspicious(integer, integer, integer) from public, anon, authenticated;
grant execute on function public.admin_summary()                            to service_role;
grant execute on function public.admin_suspicious(integer, integer, integer) to service_role;
revoke all on function public.set_voting_closed(boolean) from public, anon, authenticated;
grant execute on function public.set_voting_closed(boolean) to service_role;

-- 関数は service_role からのみ実行可能にする
revoke all on function public.redeem_tap(text, text, integer)   from public, anon, authenticated;
revoke all on function public.cast_votes(text, text, jsonb)     from public, anon, authenticated;
grant execute on function public.redeem_tap(text, text, integer) to service_role;
grant execute on function public.cast_votes(text, text, jsonb)   to service_role;
