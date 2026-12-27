<?php
// HANZ STORE: server toko. Upload bersama index.html ke hosting yang mendukung PHP. Tidak perlu database.
ini_set('display_errors', '0');
const DATA = __DIR__ . '/data';
const FILES = __DIR__ . '/uploads';
const GUARD = "<?php exit; ?>\n";
const CATALOG = ['joki_packages', 'digital_products', 'game_products', 'menu_items'];
const FIELDS = [
  'joki_packages' => ['name','duration_label','price','sort_order','stock','active'],
  'digital_products' => ['name','photo_url','description','price','status','stock'],
  'game_products' => ['game_name','account_title','photo_url','spec_screenshot_url','description','price','stock_status','stock'],
  'menu_items' => ['name','icon','photo_url','description','price','status','stock'],
];
const SETTINGS = ['store_name','store_logo_url','store_description','wa_joki','wa_cs','wa_channel_url','qris_image_url'];

function out($d, $code = 200) { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail($m, $code = 400) { out(['error' => $m], $code); }
function now() { return (new DateTime())->format('Y-m-d\TH:i:s.uP'); }
function prepare() {
  foreach ([DATA, FILES] as $d) if (!is_dir($d) && !@mkdir($d, 0755, true)) fail('Folder tidak bisa ditulis. Ubah izin folder hosting jadi 755.', 500);
  if (!file_exists(DATA . '/.htaccess')) file_put_contents(DATA . '/.htaccess', "Require all denied\n");
  if (!file_exists(FILES . '/.htaccess')) file_put_contents(FILES . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar)$\">\nRequire all denied\n</FilesMatch>\n");
}
function seed() {
  $pk = [];
  foreach ([['1 Hari',500],['5 Hari',3000],['10 Hari',6000],['1 Bulan',14000]] as $i => $p)
    $pk[] = ['id'=>"pkg$i",'name'=>$p[0],'duration_label'=>$p[0],'price'=>$p[1],'sort_order'=>$i,'active'=>true,'stock'=>null,'created_at'=>now()];
  return ['admin'=>null, 'hits'=>[], 'settings'=>['store_name'=>'HANZ STORE','store_logo_url'=>'','store_description'=>'Joki, japost, jasa logo, dan produk digital.',
      'wa_joki'=>'6288212731436','wa_cs'=>'6282357520974','wa_channel_url'=>'https://whatsapp.com/channel/0029Vb94h2X2f3EIuYdsB50t','qris_image_url'=>'qris.webp'],
    'joki_packages'=>$pk, 'digital_products'=>[], 'game_products'=>[], 'menu_items'=>[], 'orders'=>[], 'japost_orders'=>[]];
}
// Semua baca/tulis lewat sini, dikunci supaya pesanan yang masuk bersamaan tidak saling menimpa.
function db(callable $fn) {
  $lock = fopen(DATA . '/lock', 'c'); flock($lock, LOCK_EX);
  $file = DATA . '/store.php';
  if (file_exists($file)) { $db = json_decode(substr(file_get_contents($file), strlen(GUARD)), true); if (!is_array($db)) fail('File data rusak. Pulihkan data/store.php dari cadangan.', 500); }
  else $db = seed();
  $before = json_encode($db);
  $result = $fn($db);
  if (!file_exists($file) || json_encode($db) !== $before) {
    if (file_put_contents("$file.tmp.php", GUARD . json_encode($db, JSON_UNESCAPED_UNICODE)) === false || !rename("$file.tmp.php", $file)) fail('Gagal menyimpan data.', 500);
  }
  flock($lock, LOCK_UN);
  return $result;
}
function limit($key, $max, $seconds) {
  $k = $key . ':' . md5($_SERVER['REMOTE_ADDR'] ?? '');
  $ok = db(function (&$db) use ($k, $max, $seconds) {
    $t = time();
    foreach ($db['hits'] as $n => $list) { $db['hits'][$n] = array_values(array_filter($list, fn($x) => $x > $t - 3600)); if (!$db['hits'][$n]) unset($db['hits'][$n]); }
    $recent = array_filter($db['hits'][$k] ?? [], fn($x) => $x > $t - $seconds);
    if (count($recent) >= $max) return false;
    $db['hits'][$k][] = $t; return true;
  });
  if (!$ok) fail('Terlalu banyak percobaan. Coba lagi nanti.', 429);
}
function admin() { if (empty($_SESSION['admin'])) fail('Silakan login admin dulu.', 401); }
function str($v, $min, $max, $msg) { $v = is_string($v) ? trim($v) : ''; $n = function_exists('mb_strlen') ? mb_strlen($v) : strlen($v); if ($n < $min || $n > $max) fail($msg); return $v; }
function upload_ok($url, $folder) { return is_string($url) && preg_match("#^uploads/$folder/[a-f0-9]{64}-[a-f0-9]{12}\\.jpg$#", $url) && file_exists(__DIR__ . "/$url"); }
function sold($r) { return ($r['status'] ?? $r['stock_status'] ?? '') === 'HABIS' || (isset($r['active']) && !$r['active']) || (isset($r['stock']) && $r['stock'] <= 0); }
function find($rows, $id) { foreach ($rows as $i => $r) if ($r['id'] === $id) return $i; return null; }
function clean($t, $row) {
  $out = [];
  foreach (FIELDS[$t] as $f) if (array_key_exists($f, $row)) {
    $v = $row[$f];
    if (in_array($f, ['price','stock','sort_order'])) $v = ($v === null || $v === '') ? null : max(0, (int)$v);
    elseif ($f === 'active') $v = (bool)$v;
    elseif ($v !== null) $v = substr((string)$v, 0, 4000);
    $out[$f] = $v;
  }
  return $out;
}

session_set_cookie_params(['httponly'=>true, 'samesite'=>'Strict', 'secure'=>!empty($_SERVER['HTTPS']), 'path'=>'/']);
session_start();
prepare();
$a = $_GET['a'] ?? '';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($post && ($_SERVER['HTTP_X_HANZ'] ?? '') !== '1') fail('Permintaan ditolak.', 403);
$in = $post ? (json_decode(file_get_contents('php://input'), true) ?: $_POST) : $_GET;

if ($a === 'settings') out(db(fn(&$db) => $db['settings']));
if ($a === 'list') {
  $t = $in['t'] ?? '';
  if (!in_array($t, CATALOG)) { if (!in_array($t, ['orders','japost_orders'])) fail('Data tidak dikenal.'); admin(); }
  out(db(fn(&$db) => $db[$t]));
}
if ($a === 'status') {
  $c = strtoupper((string)($in['code'] ?? ''));
  out(db(function (&$db) use ($c) {
    foreach (['orders','japost_orders'] as $t) foreach ($db[$t] as $o) if ($o['transaction_code'] === $c)
      return ['transaction_code'=>$c, 'status'=>$o['status'], 'item_name'=>$o['item_name'] ?? 'Japost', 'price'=>$o['price'] ?? $o['amount'], 'created_at'=>$o['created_at'], 'proof_image_url'=>$o['proof_image_url']];
    return null;
  }));
}
if ($a === 'me') out(['admin'=>!empty($_SESSION['admin']), 'setup'=>db(fn(&$db) => !$db['admin'])]);
if (!$post) fail('Permintaan tidak dikenal.', 404);

if ($a === 'setup' || $a === 'login') {
  limit('login', 8, 900);
  $u = strtolower(str($in['user'] ?? '', 3, 40, 'Username minimal 3 huruf.'));
  $p = (string)($in['pass'] ?? '');
  if ($a === 'setup') {
    if (strlen($p) < 8) fail('Password minimal 8 karakter.');
    db(function (&$db) use ($u, $p) { if ($db['admin']) fail('Akun admin sudah ada.'); $db['admin'] = ['user'=>$u, 'hash'=>password_hash($p, PASSWORD_DEFAULT)]; });
  } else {
    $adm = db(fn(&$db) => $db['admin']);
    if (!$adm || $adm['user'] !== $u || !password_verify($p, $adm['hash'])) fail('Username atau password salah.', 401);
  }
  session_regenerate_id(true); $_SESSION['admin'] = true; out(true);
}
if ($a === 'logout') { $_SESSION = []; session_destroy(); out(true); }

if ($a === 'upload') {
  $folder = $_POST['folder'] ?? '';
  if (!in_array($folder, ['proof','japost','photo','spec','logo','qris'])) fail('Folder tidak dikenal.');
  if (!in_array($folder, ['proof','japost'])) admin(); else limit('upload', 30, 3600);
  $f = $_FILES['file'] ?? null;
  if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 5 * 1024 * 1024) fail('Foto gagal diunggah atau terlalu besar.');
  $info = @getimagesize($f['tmp_name']);
  if (!$info || $info[2] !== IMAGETYPE_JPEG) fail('File harus berupa foto.');
  if (!is_dir(FILES . "/$folder")) mkdir(FILES . "/$folder", 0755, true);
  $url = "uploads/$folder/" . hash_file('sha256', $f['tmp_name']) . '-' . bin2hex(random_bytes(6)) . '.jpg';
  if (!move_uploaded_file($f['tmp_name'], __DIR__ . "/$url")) fail('Gagal menyimpan foto.', 500);
  out(['url'=>$url]);
}

if ($a === 'order' || $a === 'japost') {
  limit('order', 20, 3600);
  $name = str($in['customer_name'] ?? '', 1, 80, 'Nama wajib diisi.');
  $wa = preg_replace('/\D/', '', (string)($in['customer_wa'] ?? ''));
  if (strlen($wa) < 10 || strlen($wa) > 15) fail('Nomor WhatsApp tidak benar.');
  if (!upload_ok($in['proof_image_url'] ?? '', 'proof')) fail('Bukti transfer wajib diunggah.');
  $base = ['id'=>bin2hex(random_bytes(8)), 'customer_name'=>$name, 'customer_wa'=>$wa, 'proof_image_url'=>$in['proof_image_url'], 'status'=>'PENDING', 'created_at'=>now()];
  out(db(function (&$db) use ($a, $in, $base) {
    if ($a === 'order') {
      $type = $in['order_type'] ?? '';
      $t = ['JOKI'=>'joki_packages', 'DIGITAL'=>'digital_products', 'MENU'=>'menu_items'][$type] ?? null;
      $i = $t ? find($db[$t], $in['item_ref_id'] ?? '') : null;
      if ($i === null) fail('Layanan tidak ditemukan.');
      $item = $db[$t][$i];
      if (sold($item)) fail('Stok habis.');
      $code = 'HZ-' . strtoupper(bin2hex(random_bytes(6)));
      $db['orders'][] = $base + ['transaction_code'=>$code, 'order_type'=>$type, 'item_ref_id'=>$item['id'], 'item_name'=>$item['name'], 'price'=>$item['price']];
    } else {
      $amount = (int)($in['amount'] ?? 0);
      if ($amount <= 0) fail('Nominal tidak valid.');
      $desc = str($in['description'] ?? '', 1, 2000, 'Format postingan wajib diisi.');
      if (!upload_ok($in['image_url'] ?? '', 'japost')) fail('Foto postingan wajib diunggah.');
      $game = $in['game_product_id'] ?? null;
      if ($game) { $i = find($db['game_products'], $game); if ($i === null || sold($db['game_products'][$i])) fail('Stok habis.'); }
      $code = 'JP-' . strtoupper(bin2hex(random_bytes(6)));
      $db['japost_orders'][] = $base + ['transaction_code'=>$code, 'amount'=>$amount, 'description'=>$desc, 'image_url'=>$in['image_url'], 'game_product_id'=>$game];
    }
    return $code;
  }));
}

admin();
if ($a === 'save_settings') {
  db(function (&$db) use ($in) { foreach (SETTINGS as $k) if (array_key_exists($k, $in)) $db['settings'][$k] = substr((string)$in[$k], 0, 2000); });
  out(true);
}
$t = $in['t'] ?? '';
$id = $in['id'] ?? '';
if (in_array($a, ['insert','update','remove'])) {
  db(function (&$db) use ($a, $t, $id, $in) {
    if (in_array($t, ['orders','japost_orders'])) {
      // Pesanan cuma bisa di-ACC atau ditolak, sekali saja.
      $i = find($db[$t], $id); $s = $in['row']['status'] ?? '';
      if ($a !== 'update' || $i === null || !in_array($s, ['SELESAI','DITOLAK'])) fail('Aksi tidak diizinkan.');
      $o = $db[$t][$i];
      if ($o['status'] !== 'PENDING') fail('Pesanan ini sudah diproses.');
      $db[$t][$i]['status'] = $s;
      if ($s === 'SELESAI') {
        $it = $t === 'japost_orders' ? 'game_products' : ['JOKI'=>'joki_packages', 'DIGITAL'=>'digital_products', 'MENU'=>'menu_items'][$o['order_type']];
        $j = find($db[$it], $t === 'japost_orders' ? ($o['game_product_id'] ?? '') : $o['item_ref_id']);
        if ($j !== null && isset($db[$it][$j]['stock']) && $db[$it][$j]['stock'] > 0) $db[$it][$j]['stock']--;
      }
      return;
    }
    if (!in_array($t, CATALOG)) fail('Data tidak dikenal.');
    if ($a === 'insert') { $db[$t][] = ['id'=>bin2hex(random_bytes(8)), 'created_at'=>now()] + clean($t, $in['row'] ?? []); return; }
    $i = find($db[$t], $id);
    if ($i === null) fail('Data tidak ditemukan.');
    if ($a === 'remove') array_splice($db[$t], $i, 1); else $db[$t][$i] = array_merge($db[$t][$i], clean($t, $in['row'] ?? []));
  });
  out(true);
}
fail('Permintaan tidak dikenal.', 404);
