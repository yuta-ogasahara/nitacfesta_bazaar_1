-- サンプルデータ（本番前に実際の団体・店舗に置き換える）
insert into public.organizations (name, description, sort_order) values
  ('1年1組', '焼きそば', 10),
  ('1年2組', 'たこ焼き', 20),
  ('2年1組', 'クレープ', 30),
  ('2年2組', 'フランクフルト', 40),
  ('軽音楽部', 'チュロス', 50);

-- タグの UID と店舗名（UID は大文字 HEX 14 桁）
insert into public.stores (uid, name) values
  ('04A1B2C3D4E5F6', '1年1組 焼きそば'),
  ('04112233445566', '1年2組 たこ焼き')
on conflict (uid) do update set name = excluded.name;
