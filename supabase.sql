-- HANZ STORE: tempel SEMUA isi file ini di Supabase > SQL Editor, lalu Run.
create table if not exists public.admins (user_id uuid primary key);
create table if not exists public.settings (
  id int primary key, store_name text default 'HANZ STORE', store_logo_url text default '',
  store_description text default '', wa_joki text default '6288212731436', wa_cs text default '6282357520974',
  wa_channel_url text default 'https://whatsapp.com/channel/0029Vb94h2X2f3EIuYdsB50t', qris_image_url text default '');
create table if not exists public.joki_packages (
  id uuid primary key default gen_random_uuid(), name text not null, duration_label text not null,
  price int not null check (price >= 0), active boolean not null default true, sort_order int not null default 0,
  stock int check (stock >= 0), created_at timestamptz not null default now());
create table if not exists public.game_products (
  id uuid primary key default gen_random_uuid(), game_name text not null, account_title text not null,
  photo_url text, spec_screenshot_url text, description text, price int, stock_status text not null default 'TERSEDIA',
  stock int check (stock >= 0), created_at timestamptz not null default now());
create table if not exists public.digital_products (
  id uuid primary key default gen_random_uuid(), name text not null, photo_url text, description text,
  price int not null check (price >= 0), status text not null default 'TERSEDIA',
  stock int check (stock >= 0), created_at timestamptz not null default now());
create table if not exists public.menu_items (
  id uuid primary key default gen_random_uuid(), name text not null, icon text, photo_url text, description text,
  price int not null check (price >= 0), status text not null default 'TERSEDIA',
  stock int check (stock >= 0), created_at timestamptz not null default now());
create table if not exists public.orders (
  id uuid primary key default gen_random_uuid(), transaction_code text unique not null, order_type text not null,
  item_ref_id uuid, item_name text not null, price int not null, customer_name text not null, customer_wa text not null,
  proof_image_url text not null, status text not null default 'PENDING' check (status in ('PENDING','SELESAI','DITOLAK')),
  created_at timestamptz not null default now());
create table if not exists public.japost_orders (
  id uuid primary key default gen_random_uuid(), transaction_code text unique not null, amount int not null,
  description text not null, image_url text, game_product_id uuid, customer_name text not null, customer_wa text not null,
  proof_image_url text not null, status text not null default 'PENDING' check (status in ('PENDING','SELESAI','DITOLAK')),
  created_at timestamptz not null default now());

insert into public.settings (id) values (1) on conflict do nothing;
insert into public.joki_packages (name, duration_label, price, sort_order)
select * from (values ('1 Hari','1 Hari',500,0),('5 Hari','5 Hari',3000,1),('10 Hari','10 Hari',6000,2),('1 Bulan','1 Bulan',14000,3)) v
where not exists (select 1 from public.joki_packages);

create or replace function public.is_admin() returns boolean language sql security definer set search_path = public as
$$ select exists (select 1 from admins where user_id = auth.uid()) $$;

-- Hak akses: pengunjung cuma baca katalog, hanya admin yang bisa mengubah.
alter table public.admins enable row level security;
do $$ declare t text; begin
  foreach t in array array['settings','joki_packages','game_products','digital_products','menu_items','orders','japost_orders'] loop
    execute format('alter table public.%I enable row level security', t);
    execute format('grant select, insert, update, delete on public.%I to authenticated', t);
    execute format('drop policy if exists admin_all on public.%I', t);
    execute format('create policy admin_all on public.%I for all to authenticated using (public.is_admin()) with check (public.is_admin())', t);
  end loop;
  foreach t in array array['settings','joki_packages','game_products','digital_products','menu_items'] loop
    execute format('grant select on public.%I to anon', t);
    execute format('drop policy if exists public_read on public.%I', t);
    execute format('create policy public_read on public.%I for select using (true)', t);
  end loop;
end $$;

-- Pesanan dibuat lewat fungsi ini. Harga selalu diambil dari database, bukan dari HP pembeli.
create or replace function public.create_order(p_type text, p_item uuid, p_name text, p_wa text, p_proof text)
returns text language plpgsql security definer set search_path = public as $$
declare v_name text; v_price int; v_status text; v_stock int; v_code text;
begin
  if p_type = 'JOKI' then
    select name, price, case when active then 'TERSEDIA' else 'HABIS' end, stock into v_name, v_price, v_status, v_stock from joki_packages where id = p_item;
  elsif p_type = 'DIGITAL' then
    select name, price, status, stock into v_name, v_price, v_status, v_stock from digital_products where id = p_item;
  elsif p_type = 'MENU' then
    select name, price, status, stock into v_name, v_price, v_status, v_stock from menu_items where id = p_item;
  end if;
  if v_name is null then raise exception 'Layanan tidak ditemukan.'; end if;
  if v_status = 'HABIS' or v_stock <= 0 then raise exception 'Stok habis.'; end if;
  if coalesce(length(trim(p_name)),0) not between 1 and 80 or coalesce(length(p_wa),0) not between 8 and 20 then raise exception 'Nama atau nomor tidak valid.'; end if;
  if coalesce(p_proof,'') not like 'https://%' then raise exception 'Bukti transfer wajib diunggah.'; end if;
  v_code := 'HZ-' || upper(substr(replace(gen_random_uuid()::text,'-',''),1,12));
  insert into orders (transaction_code, order_type, item_ref_id, item_name, price, customer_name, customer_wa, proof_image_url)
  values (v_code, p_type, p_item, v_name, v_price, p_name, p_wa, p_proof);
  return v_code;
end $$;

create or replace function public.create_japost(p_amount int, p_desc text, p_image text, p_game uuid, p_name text, p_wa text, p_proof text)
returns text language plpgsql security definer set search_path = public as $$
declare v_code text;
begin
  if coalesce(p_amount,0) <= 0 then raise exception 'Nominal tidak valid.'; end if;
  if coalesce(length(trim(p_desc)),0) not between 1 and 2000 then raise exception 'Deskripsi tidak valid.'; end if;
  if coalesce(length(trim(p_name)),0) not between 1 and 80 or coalesce(length(p_wa),0) not between 8 and 20 then raise exception 'Nama atau nomor tidak valid.'; end if;
  if coalesce(p_proof,'') not like 'https://%' then raise exception 'Bukti transfer wajib diunggah.'; end if;
  if p_game is not null and not exists (select 1 from game_products where id = p_game and stock_status <> 'HABIS' and (stock is null or stock > 0)) then raise exception 'Stok habis.'; end if;
  v_code := 'JP-' || upper(substr(replace(gen_random_uuid()::text,'-',''),1,12));
  insert into japost_orders (transaction_code, amount, description, image_url, game_product_id, customer_name, customer_wa, proof_image_url)
  values (v_code, p_amount, p_desc, p_image, p_game, p_name, p_wa, p_proof);
  return v_code;
end $$;

create or replace function public.get_order(p_code text)
returns table (transaction_code text, status text, item_name text, price int, created_at timestamptz, proof_image_url text)
language sql security definer set search_path = public as $$
  select o.transaction_code, o.status, o.item_name, o.price, o.created_at, o.proof_image_url from orders o where o.transaction_code = p_code
  union all
  select j.transaction_code, j.status, 'Japost'::text, j.amount, j.created_at, j.proof_image_url from japost_orders j where j.transaction_code = p_code
$$;
grant execute on function public.is_admin(), public.create_order(text,uuid,text,text,text), public.create_japost(int,text,text,uuid,text,text,text), public.get_order(text) to anon, authenticated;

-- Stok berkurang otomatis saat admin ACC.
create or replace function public.kurangi_stok() returns trigger language plpgsql security definer set search_path = public as $$
begin
  if old.status = 'PENDING' and new.status = 'SELESAI' then
    if tg_table_name = 'japost_orders' then
      update game_products set stock = stock - 1 where id = new.game_product_id and stock > 0;
    elsif new.order_type = 'JOKI' then update joki_packages set stock = stock - 1 where id = new.item_ref_id and stock > 0;
    elsif new.order_type = 'DIGITAL' then update digital_products set stock = stock - 1 where id = new.item_ref_id and stock > 0;
    elsif new.order_type = 'MENU' then update menu_items set stock = stock - 1 where id = new.item_ref_id and stock > 0;
    end if;
  end if;
  return new;
end $$;
drop trigger if exists stok_orders on public.orders;
create trigger stok_orders after update on public.orders for each row execute function public.kurangi_stok();
drop trigger if exists stok_japost on public.japost_orders;
create trigger stok_japost after update on public.japost_orders for each row execute function public.kurangi_stok();

-- Penyimpanan gambar
insert into storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
values ('hanz-store-media', 'hanz-store-media', true, 5242880, array['image/png','image/jpeg','image/webp']) on conflict (id) do nothing;
drop policy if exists hanz_upload_pembeli on storage.objects;
create policy hanz_upload_pembeli on storage.objects for insert to anon, authenticated
  with check (bucket_id = 'hanz-store-media' and split_part(name,'/',1) in ('proof','japost'));
drop policy if exists hanz_admin_file on storage.objects;
create policy hanz_admin_file on storage.objects for all to authenticated
  using (bucket_id = 'hanz-store-media' and public.is_admin()) with check (bucket_id = 'hanz-store-media' and public.is_admin());
