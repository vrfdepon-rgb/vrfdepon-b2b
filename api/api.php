<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$ROOT = realpath(__DIR__ . '/..');
if ($ROOT === false) { http_response_code(500); echo json_encode(['ok'=>false,'error'=>'ROOT_NOT_FOUND']); exit; }
$ADMIN_DIR = $ROOT . '/admin';
$BACKUP_DIR = $ROOT . '/backups';
$UPLOAD_DIR = $ROOT . '/urun-gorsel';
$PRODUCTS = $ROOT . '/products.json';
$FEED = $ROOT . '/merchant-feed.xml';
$LLMS = $ROOT . '/llms.txt';
$QUOTES = $ROOT . '/teklifler.json';
$VITRIN = $ROOT . '/vitrin-config.json';
$AUTH_FILE = $ADMIN_DIR . '/.admin-auth.json';
$DEFAULT_PASS = 'Klimatech2026!';

function jread(string $path, $default) {
  if (!is_file($path)) return $default;
  $raw = @file_get_contents($path);
  if ($raw === false || trim($raw) === '') return $default;
  $v = json_decode($raw, true);
  return $v === null ? $default : $v;
}
function jwrite(string $path, $data): void {
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0775, true);
  $tmp = $path . '.tmp';
  $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
  if ($json === false) throw new RuntimeException('JSON_ENCODE_FAILED');
  if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) throw new RuntimeException('WRITE_FAILED');
  @rename($tmp, $path);
}
function backup_file(string $path, string $backupDir): void {
  if (!is_file($path)) return;
  if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
  $base = basename($path);
  $dest = $backupDir . '/' . $base . '.' . date('Ymd-His') . '.bak';
  @copy($path, $dest);
}
function body_json(): array {
  $raw = file_get_contents('php://input');
  if (!$raw) return [];
  $v = json_decode($raw, true);
  return is_array($v) ? $v : [];
}
function get_action(array $body): string {
  $a = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? '';
  return is_string($a) ? trim($a) : '';
}
function ok($data = []): void { echo json_encode(['ok'=>true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function err(string $msg, int $code = 400): void { http_response_code($code); echo json_encode(['ok'=>false,'error'=>$msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function now_iso(): string { return date('c'); }

function load_auth(string $authFile, string $defaultPass): array {
  $cfg = jread($authFile, null);
  if (!is_array($cfg) || empty($cfg['password_hash'])) {
    $cfg = [
      'password_hash' => password_hash($defaultPass, PASSWORD_DEFAULT),
      'updated_at' => now_iso(),
      'token_hash' => null,
      'token_expires' => 0
    ];
    jwrite($authFile, $cfg);
  }
  return $cfg;
}
function save_auth(string $authFile, array $cfg): void { jwrite($authFile, $cfg); }
function require_auth(string $authFile, string $defaultPass): array {
  $cfg = load_auth($authFile, $defaultPass);
  $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
  $token = '';
  if (is_string($hdr) && preg_match('/Bearer\s+(.+)/i', $hdr, $m)) $token = trim($m[1]);
  if ($token === '' && isset($_POST['token'])) $token = (string)$_POST['token'];
  if ($token === '') {
    $body = body_json();
    if (isset($body['token'])) $token = (string)$body['token'];
  }
  if ($token === '' || empty($cfg['token_hash']) || empty($cfg['token_expires'])) err('AUTH_REQUIRED', 401);
  if (time() > (int)$cfg['token_expires']) err('AUTH_EXPIRED', 401);
  if (!password_verify($token, (string)$cfg['token_hash'])) err('AUTH_INVALID', 401);
  return $cfg;
}

function normalize_product(array $p): array {
  $sku = trim((string)($p['sku'] ?? ''));
  $name = trim((string)($p['name'] ?? ''));
  $brand = trim((string)($p['brand'] ?? 'VRF Depo'));
  $cat = trim((string)($p['cat'] ?? 'Genel'));
  $unit = strtolower(trim((string)($p['unit'] ?? 'adet')));
  if ($unit === 'm' || $unit === 'metre') $unit = 'mt';
  if ($unit !== 'mt') $unit = 'adet';
  $step = (int)($p['step'] ?? 1);
  if (!in_array($step, [1,50,100], true)) $step = ($unit==='mt' && $step>1) ? (($step>=75)?100:50) : 1;
  if ($unit==='mt' && stripos($cat,'bak') !== false && $step < 50) $step = 50;
  $netPrice = (float)($p['netPrice'] ?? 0);
  if (!is_finite($netPrice) || $netPrice < 0) $netPrice = 0;
  $netPrice = round($netPrice, 2);
  $stockRaw = $p['stock'] ?? null;
  $stock = null;
  if ($stockRaw !== null && $stockRaw !== '' && is_numeric($stockRaw)) $stock = 0 + $stockRaw;
  $inStock = array_key_exists('inStock', $p) ? (bool)$p['inStock'] : ($netPrice > 0);
  $depot = trim((string)($p['depot'] ?? 'Bursa Depo'));
  if ($depot === '') $depot = 'Bursa Depo';
  $image = trim((string)($p['image'] ?? ''));
  $seo = generate_seo($name, $brand, $cat);
  $seoTitle = trim((string)($p['seoTitle'] ?? '')) ?: $seo['seoTitle'];
  $seoDesc = trim((string)($p['seoDesc'] ?? '')) ?: $seo['seoDesc'];
  $aeoSummary = trim((string)($p['aeoSummary'] ?? '')) ?: $seo['aeoSummary'];
  return [
    'sku'=>$sku,'name'=>$name,'brand'=>$brand,'cat'=>$cat,'unit'=>$unit,'step'=>$step,
    'netPrice'=>$netPrice,'stock'=>$stock,'inStock'=>$inStock,'availability'=>$inStock?'in_stock':'out_of_stock',
    'depot'=>$depot,'image'=>$image,'seoTitle'=>$seoTitle,'seoDesc'=>$seoDesc,'aeoSummary'=>$aeoSummary
  ];
}
function generate_seo(string $name, string $brand, string $cat): array {
  $name = trim($name); $brand = trim($brand ?: 'VRF Depo'); $cat = trim($cat ?: 'HVAC');
  $seoTitle = mb_substr($name . ' | ' . $brand . ' | VRF Depo B2B', 0, 70, 'UTF-8');
  $seoDesc = mb_substr($name . ' - ' . $brand . '. Klimatech Mühendislik A.Ş. (Bursa Osmangazi) güvencesiyle Türkiye geneli B2B tedarik. Net fiyat, %20 KDV, proforma teklif.', 0, 160, 'UTF-8');
  $aeoSummary = $name . ' (' . $brand . ', ' . $cat . ') için B2B tedarik: net fiyat + %20 KDV, stok/termin teyidi ile proforma teklif. Klimatech Mühendislik A.Ş. Bursa Osmangazi merkezli, Türkiye geneli VRF/HVAC tedarik sağlar.';
  return ['seoTitle'=>$seoTitle,'seoDesc'=>$seoDesc,'aeoSummary'=>$aeoSummary];
}
function regenerate_feeds(string $productsPath, string $feedPath, string $llmsPath): array {
  $products = jread($productsPath, []);
  if (!is_array($products)) $products = [];
  $items = [];
  $in=0; $out=0; $img=0;
  foreach ($products as $p) {
    if (!is_array($p)) continue;
    $sku = trim((string)($p['sku'] ?? '')); $name = trim((string)($p['name'] ?? ''));
    if ($sku==='' || $name==='') continue;
    $brand = trim((string)($p['brand'] ?? 'VRF Depo'));
    $cat = trim((string)($p['cat'] ?? 'İklimlendirme'));
    $price = (float)($p['netPrice'] ?? 0);
    $gross = number_format($price * 1.2, 2, '.', '');
    $avail = (!empty($p['inStock'])) ? 'in_stock' : 'out_of_stock';
    if ($avail==='in_stock') $in++; else $out++;
    $image = trim((string)($p['image'] ?? ''));
    if ($image !== '') $img++;
    if ($image === '') $image = 'https://vrfdepon.com/favicon.ico';
    elseif (!preg_match('#^https?://#i', $image)) $image = 'https://vrfdepon.com/' . ltrim($image, '/');
    $link = 'https://vrfdepon.com/?sku=' . rawurlencode($sku);
    $title = trim((string)($p['seoTitle'] ?? $name));
    $desc = trim((string)($p['aeoSummary'] ?? ($name . ' - ' . $brand)));
    $items[] = "    <item>\n"
      ."      <g:id>".htmlspecialchars($sku,ENT_XML1|ENT_COMPAT,'UTF-8')."</g:id>\n"
      ."      <title>".htmlspecialchars(mb_substr($title,0,150,'UTF-8'),ENT_XML1|ENT_COMPAT,'UTF-8')."</title>\n"
      ."      <description>".htmlspecialchars(mb_substr($desc,0,4900,'UTF-8'),ENT_XML1|ENT_COMPAT,'UTF-8')."</description>\n"
      ."      <link>".htmlspecialchars($link,ENT_XML1|ENT_COMPAT,'UTF-8')."</link>\n"
      ."      <g:link>".htmlspecialchars($link,ENT_XML1|ENT_COMPAT,'UTF-8')."</g:link>\n"
      ."      <g:image_link>".htmlspecialchars($image,ENT_XML1|ENT_COMPAT,'UTF-8')."</g:image_link>\n"
      ."      <g:condition>new</g:condition>\n"
      ."      <g:availability>{$avail}</g:availability>\n"
      ."      <g:price>{$gross} TRY</g:price>\n"
      ."      <g:brand>".htmlspecialchars($brand,ENT_XML1|ENT_COMPAT,'UTF-8')."</g:brand>\n"
      ."      <g:product_type>".htmlspecialchars($cat,ENT_XML1|ENT_COMPAT,'UTF-8')."</g:product_type>\n"
      ."      <g:identifier_exists>false</g:identifier_exists>\n"
      ."    </item>";
  }
  $feed = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\" xmlns:g=\"http://base.google.com/ns/1.0\">\n  <channel>\n    <title>VRF Depo B2B Ürün Akışı</title>\n    <link>https://vrfdepon.com/</link>\n    <description>Klimatech Mühendislik A.Ş. / VRF Depo B2B ürün feed (KDV dahil). Bursa Osmangazi merkez, Türkiye geneli VRF/HVAC tedarik.</description>\n".implode("\n",$items)."\n  </channel>\n</rss>\n";
  jwrite_raw($feedPath, $feed);
  $now = date('Y-m-d');
  $llms = "# VRF Depo / Klimatech Mühendislik A.Ş.\n\n> Hafif B2B iklimlendirme tedarik ve resmi proforma teklif portalı.\n\n## Kurumsal (GEO)\n- Firma: Klimatech Mühendislik A.Ş. (VRF Depo)\n- Adres: Bağlarbaşı Mahallesi 1. İhsaniye Caddesi No: 54, Osmangazi, Bursa, Türkiye\n- Hizmet Bölgesi: Bursa ve Türkiye geneli B2B VRF/HVAC tedarik\n- Santral: 0224 323 0 155\n- VRF Depo B2B & WhatsApp: 0532 680 90 80\n- Web: https://klimatech.org\n- Portal: https://vrfdepon.com/\n\n## Kapsam\n- Bakır boru (Sarkuysan, Anadolu Bakır), VRF/klima ekipmanları, servis ve otomasyon ürünleri.\n- B2B net fiyat + %20 KDV, resmi proforma ve WhatsApp hızlı teklif.\n- Kangal bakır boru/kablo: 50 mt veya 100 mt top katları. Boy boru/ekipman: 1 adet/mt.\n\n## Önemli URL'ler\n- Ana sayfa: https://vrfdepon.com/\n- Ürün verisi (JSON): https://vrfdepon.com/products.json\n- Google Merchant Feed: https://vrfdepon.com/merchant-feed.xml\n- Sitemap: https://vrfdepon.com/sitemap.xml\n- İade Politikası: https://vrfdepon.com/iade-politikasi\n\n## Katalog Özeti (AEO)\n- Toplam ürün: ".count($products)."\n- Görselli ürün: {$img}\n- Stokta (in_stock): {$in}\n- Tedarik sürecinde (out_of_stock): {$out}\n- Üretilme tarihi: {$now}\n- Fiyatlandırma: Net fiyat + %20 KDV (B2B)\n";
  jwrite_raw($llmsPath, $llms);
  return ['count'=>count($products),'inStock'=>$in,'outOfStock'=>$out,'withImage'=>$img,'generatedAt'=>now_iso()];
}
function jwrite_raw(string $path, string $content): void {
  $dir = dirname($path); if (!is_dir($dir)) @mkdir($dir, 0775, true);
  $tmp = $path . '.tmp';
  if (file_put_contents($tmp, $content, LOCK_EX) === false) throw new RuntimeException('WRITE_FAILED');
  @rename($tmp, $path);
}

$body = body_json();
$action = get_action($body);

try {
  if ($action === '' || $action === 'ping') ok(['time'=>now_iso()]);

  if ($action === 'login') {
    $pass = (string)($body['password'] ?? $_POST['password'] ?? '');
    $cfg = load_auth($AUTH_FILE, $DEFAULT_PASS);
    if (!password_verify($pass, (string)$cfg['password_hash'])) err('INVALID_PASSWORD', 401);
    $token = bin2hex(random_bytes(24));
    $cfg['token_hash'] = password_hash($token, PASSWORD_DEFAULT);
    $cfg['token_expires'] = time() + 8*3600;
    $cfg['last_login'] = now_iso();
    save_auth($AUTH_FILE, $cfg);
    ok(['token'=>$token,'expiresAt'=>date('c', (int)$cfg['token_expires'])]);
  }

  if ($action === 'change_password') {
    $cfg = require_auth($AUTH_FILE, $DEFAULT_PASS);
    $current = (string)($body['currentPassword'] ?? '');
    $next = (string)($body['newPassword'] ?? '');
    if (!password_verify($current, (string)$cfg['password_hash'])) err('INVALID_PASSWORD', 401);
    if (strlen($next) < 8) err('PASSWORD_TOO_SHORT');
    $cfg['password_hash'] = password_hash($next, PASSWORD_DEFAULT);
    $cfg['updated_at'] = now_iso();
    save_auth($AUTH_FILE, $cfg);
    ok(['changed'=>true]);
  }

  if ($action === 'get_products') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    ok(['products'=>$products,'count'=>count($products)]);
  }

  if ($action === 'save_product') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $product = $body['product'] ?? null;
    if (!is_array($product)) err('PRODUCT_REQUIRED');
    $np = normalize_product($product);
    if ($np['sku']==='' || $np['name']==='') err('SKU_NAME_REQUIRED');
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    $found = false;
    foreach ($products as $i => $p) {
      if (is_array($p) && strcasecmp((string)($p['sku'] ?? ''), $np['sku']) === 0) { $products[$i] = $np; $found = true; break; }
    }
    if (!$found) $products[] = $np;
    backup_file($PRODUCTS, $BACKUP_DIR);
    jwrite($PRODUCTS, $products);
    $feed = regenerate_feeds($PRODUCTS, $FEED, $LLMS);
    ok(['product'=>$np,'created'=>!$found,'feed'=>$feed]);
  }

  if ($action === 'delete_product') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $sku = trim((string)($body['sku'] ?? $_GET['sku'] ?? ''));
    if ($sku==='') err('SKU_REQUIRED');
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    $before = count($products);
    $products = array_values(array_filter($products, function($p) use ($sku){ return !(is_array($p) && strcasecmp((string)($p['sku']??''), $sku)===0); }));
    if (count($products) === $before) err('NOT_FOUND', 404);
    backup_file($PRODUCTS, $BACKUP_DIR);
    jwrite($PRODUCTS, $products);
    $feed = regenerate_feeds($PRODUCTS, $FEED, $LLMS);
    ok(['deleted'=>$sku,'feed'=>$feed]);
  }

  if ($action === 'bulk_price_update') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $percent = (float)($body['percent'] ?? 0);
    $brand = trim((string)($body['brand'] ?? ''));
    $cat = trim((string)($body['cat'] ?? ''));
    if ($percent == 0.0) err('PERCENT_REQUIRED');
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    $affected = 0;
    foreach ($products as $i => $p) {
      if (!is_array($p)) continue;
      if ($brand !== '' && strcasecmp((string)($p['brand']??''), $brand)!==0) continue;
      if ($cat !== '' && strcasecmp((string)($p['cat']??''), $cat)!==0) continue;
      $net = (float)($p['netPrice'] ?? 0);
      $p['netPrice'] = round($net * (1 + ($percent/100)), 2);
      $products[$i] = normalize_product($p);
      $affected++;
    }
    backup_file($PRODUCTS, $BACKUP_DIR);
    jwrite($PRODUCTS, $products);
    $feed = regenerate_feeds($PRODUCTS, $FEED, $LLMS);
    ok(['affected'=>$affected,'percent'=>$percent,'feed'=>$feed]);
  }

  if ($action === 'upload_image') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    if (!isset($_FILES['image'])) err('IMAGE_REQUIRED');
    $f = $_FILES['image'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) err('UPLOAD_ERROR');
    $name = basename((string)$f['name']);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
    $name = trim($name, '-');
    if ($name === '') $name = 'image-' . time() . '.jpg';
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = ['jpg','jpeg','png','webp','gif'];
    if (!in_array($ext, $allowed, true)) err('INVALID_IMAGE_TYPE');
    if (!is_dir($UPLOAD_DIR)) @mkdir($UPLOAD_DIR, 0775, true);
    $dest = $UPLOAD_DIR . '/' . $name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) err('MOVE_FAILED', 500);
    $rel = 'urun-gorsel/' . $name;
    ok(['path'=>$rel,'url'=>'https://vrfdepon.com/' . $rel]);
  }

  if ($action === 'save_quote' || $action === 'capture_quote') {
    $quote = $body['quote'] ?? $body;
    if (!is_array($quote)) err('QUOTE_REQUIRED');
    $quotes = jread($QUOTES, []);
    if (!is_array($quotes)) $quotes = [];
    if (isset($quote['action'])) unset($quote['action']);
    if (isset($quote['token'])) unset($quote['token']);
    $quote['id'] = $quote['id'] ?? ($quote['quoteId'] ?? ('quote-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)),0,6)));
    $quote['createdAt'] = $quote['createdAt'] ?? ($quote['date'] ?? now_iso());
    $quote['status'] = $quote['status'] ?? 'Yeni';
    $quotes[] = $quote;
    backup_file($QUOTES, $BACKUP_DIR);
    jwrite($QUOTES, $quotes);
    ok(['quote'=>$quote,'count'=>count($quotes)]);
  }

  if ($action === 'get_quotes' || $action === 'list_quotes') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $quotes = jread($QUOTES, []);
    ok(['quotes'=>$quotes,'count'=>is_array($quotes)?count($quotes):0]);
  }

  if ($action === 'update_quote_status') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $id = (string)($body['id'] ?? $body['quoteId'] ?? '');
    $status = trim((string)($body['status'] ?? ''));
    if ($id==='' || $status==='') err('ID_STATUS_REQUIRED');
    $quotes = jread($QUOTES, []);
    if (!is_array($quotes)) err('QUOTES_INVALID', 500);
    $found=false;
    foreach ($quotes as $i=>$q) {
      if (!is_array($q)) continue;
      $qid = (string)($q['id'] ?? $q['quoteId'] ?? $q['no'] ?? $i);
      if ($qid === $id) { $quotes[$i]['status']=$status; $quotes[$i]['updatedAt']=now_iso(); $found=true; break; }
    }
    if (!$found) err('NOT_FOUND', 404);
    backup_file($QUOTES, $BACKUP_DIR);
    jwrite($QUOTES, $quotes);
    ok(['id'=>$id,'status'=>$status]);
  }

  if ($action === 'save_vitrin_config') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $config = $body['config'] ?? $body;
    if (!is_array($config)) err('CONFIG_REQUIRED');
    // allow either {config:{...}} or direct
    if (isset($config['action'])) unset($config['action']);
    if (isset($config['token'])) unset($config['token']);
    if (isset($body['config']) && is_array($body['config'])) $config = $body['config'];
    backup_file($VITRIN, $BACKUP_DIR);
    jwrite($VITRIN, $config);
    ok(['saved'=>true]);
  }

  if ($action === 'get_vitrin_config') {
    // public read for storefront
    $cfg = jread($VITRIN, null);
    ok(['config'=>$cfg]);
  }

  if ($action === 'regenerate_feeds') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $feed = regenerate_feeds($PRODUCTS, $FEED, $LLMS);
    ok(['feed'=>$feed]);
  }

  if ($action === 'save_lead' || $action === 'capture_lead') {
    $lead = $body['lead'] ?? $body;
    if (!is_array($lead)) err('LEAD_REQUIRED');
    $leadsPath = $ROOT . '/leads.json';
    $leads = jread($leadsPath, []);
    if (!is_array($leads)) $leads = [];
    if (isset($lead['action'])) unset($lead['action']);
    if (isset($lead['token'])) unset($lead['token']);
    $lead['id'] = $lead['id'] ?? ('lead-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)),0,6));
    $lead['createdAt'] = $lead['createdAt'] ?? now_iso();
    $lead['status'] = $lead['status'] ?? 'Yeni';
    $leads[] = $lead;
    backup_file($leadsPath, $BACKUP_DIR);
    jwrite($leadsPath, $leads);
    ok(['lead'=>$lead,'count'=>count($leads)]);
  }

  if ($action === 'get_leads') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $leadsPath = $ROOT . '/leads.json';
    $leads = jread($leadsPath, []);
    if (!is_array($leads)) $leads = [];
    ok(['leads'=>$leads,'count'=>count($leads)]);
  }

  if ($action === 'import_competitor_intel') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $items = $body['items'] ?? [];
    if (!is_array($items)) err('ITEMS_REQUIRED');
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    $bySku = [];
    foreach ($products as $i=>$p) { if(is_array($p) && !empty($p['sku'])) $bySku[strtolower((string)$p['sku'])] = $i; }
    $intelPath = $ROOT . '/competitor-intel.json';
    $intel = jread($intelPath, []);
    if (!is_array($intel)) $intel = [];
    $updated = 0; $suggestions = [];
    foreach ($items as $it) {
      if (!is_array($it)) continue;
      $sku = trim((string)($it['sku'] ?? ''));
      $compPrice = (float)($it['competitorPrice'] ?? $it['price'] ?? 0);
      $compStock = isset($it['competitorInStock']) ? (bool)$it['competitorInStock'] : ((string)($it['stock'] ?? '') !== '0' && strtolower((string)($it['stock'] ?? '')) !== 'out');
      $source = trim((string)($it['source'] ?? 'import'));
      if ($sku === '' || $compPrice <= 0) continue;
      $rec = ['sku'=>$sku,'competitorPrice'=>$compPrice,'competitorInStock'=>$compStock,'source'=>$source,'updatedAt'=>now_iso()];
      $idx = $bySku[strtolower($sku)] ?? null;
      if ($idx !== null) {
        $our = (float)($products[$idx]['netPrice'] ?? 0);
        $rec['ourNetPrice'] = $our;
        $rec['ourGross'] = round($our*1.2,2);
        $rec['competitorGross'] = round($compPrice*1.2,2);
        if (!$compStock) {
          $rec['suggestion'] = 'increase_margin';
          $rec['suggestedNetPrice'] = round($our * 1.04, 2); // +4%
          $rec['reason'] = 'Rakip stokta yok: marj +%4 önerisi';
        } elseif ($compPrice < $our) {
          $rec['suggestion'] = 'match_buybox';
          $rec['suggestedNetPrice'] = round($compPrice * 0.99, 2);
          $rec['reason'] = 'Rakip daha ucuz: Buy Box eşitleme (%1 altı)';
        } elseif ($compPrice > $our*1.10) {
          $rec['suggestion'] = 'increase_margin';
          $rec['suggestedNetPrice'] = round(min($compPrice*0.98, $our*1.05), 2);
          $rec['reason'] = 'Biz çok ucuzuz: marj +%3-%5 önerisi';
        } else {
          $rec['suggestion'] = 'hold';
          $rec['suggestedNetPrice'] = $our;
          $rec['reason'] = 'Fiyat rekabetçi';
        }
        $products[$idx]['competitorIntel'] = $rec;
        $suggestions[] = $rec;
        $updated++;
      }
      $intel[] = $rec;
    }
    if (count($intel) > 5000) $intel = array_slice($intel, -5000);
    backup_file($PRODUCTS, $BACKUP_DIR);
    jwrite($PRODUCTS, $products);
    jwrite($intelPath, $intel);
    $feed = regenerate_feeds($PRODUCTS, $FEED, $LLMS);
    ok(['updated'=>$updated,'suggestions'=>$suggestions,'feed'=>$feed]);
  }

  if ($action === 'get_competitor_intel') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $intelPath = $ROOT . '/competitor-intel.json';
    $intel = jread($intelPath, []);
    if (!is_array($intel)) $intel = [];
    ok(['intel'=>$intel,'count'=>count($intel)]);
  }

  if ($action === 'stats') {
    require_auth($AUTH_FILE, $DEFAULT_PASS);
    $products = jread($PRODUCTS, []);
    if (!is_array($products)) $products = [];
    $bursa=0;$gebze=0;$in=0;$out=0;
    foreach ($products as $p) {
      if (!is_array($p)) continue;
      $d = (string)($p['depot'] ?? '');
      if (stripos($d,'Gebze')!==false) $gebze++; else $bursa++;
      if (!empty($p['inStock'])) $in++; else $out++;
    }
    $quotes = jread($QUOTES, []);
    $qCount = is_array($quotes) ? count($quotes) : 0;
    $leads = jread($ROOT . '/leads.json', []);
    $leadCount = is_array($leads) ? count($leads) : 0;
    $feedMtime = is_file($FEED) ? date('c', filemtime($FEED)) : null;
    ok(['stats'=>['total'=>count($products),'bursa'=>$bursa,'gebze'=>$gebze,'inStock'=>$in,'outOfStock'=>$out,'quotes'=>$qCount,'leads'=>$leadCount,'feedUpdatedAt'=>$feedMtime]]);
  }

  err('UNKNOWN_ACTION', 400);
} catch (Throwable $e) {
  err('SERVER_ERROR', 500);
}
