<?php
require_once __DIR__ . '/config.php';

/* UTF-8 OUTPUT + CONNECTION */
header('Content-Type: text/html; charset=UTF-8');
try {
    $pdo->exec("SET NAMES utf8mb4");
    $pdo->exec("SET CHARACTER SET utf8mb4");
    $pdo->exec("SET SESSION collation_connection = 'utf8mb4_unicode_ci'");
} catch (Throwable $e) {}

/* =========================
   SLUG
========================= */
$slug = trim($_GET['slug'] ?? '');
if ($slug === '') {
    http_response_code(404);
    exit('404');
}

/* =========================
   SLUG CHECK
========================= */
$stmt = $pdo->prepare("
    SELECT user_id, is_active
    FROM user_slugs
    WHERE slug = ?
    LIMIT 1
");
$stmt->execute([$slug]);
$slugRow = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$slugRow) {
    http_response_code(404);
    exit('Kullanıcı bulunamadı');
}

if ((int)$slugRow['is_active'] !== 1) {
    $stmt = $pdo->prepare("
        SELECT slug 
        FROM user_slugs
        WHERE user_id = ? AND is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$slugRow['user_id']]);
    if ($activeSlug = $stmt->fetchColumn()) {
        header("Location: /" . $activeSlug, true, 301);
        exit;
    }
}

$userId = (int)$slugRow['user_id'];

/* =========================
   USER
========================= */
$stmt = $pdo->prepare("
    SELECT id, username
    FROM users
    WHERE id = ? AND status = 1
    LIMIT 1
");
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    http_response_code(404);
    exit('Kullanıcı pasif');
}

$username = $user['username'];

/* =========================
   VISIT LOG
========================= */
try {
    $stmt = $pdo->prepare("
        INSERT INTO visits (user_id, ip_address, user_agent, created_at)
        VALUES (?, ?, ?, NOW())
    ");
    $stmt->execute([
        $userId,
        $_SERVER['REMOTE_ADDR'] ?? null,
        $_SERVER['HTTP_USER_AGENT'] ?? null
    ]);
} catch (Throwable $e) {
    // hata olursa sayfa bozulmasın
}

/* =========================
   SETTINGS
========================= */
$stmt = $pdo->prepare("SELECT * FROM settings WHERE user_id = ?");
$stmt->execute([$userId]);
$settings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

/* =========================
   TOTAL FOLLOWERS (NEW)
========================= */
$showTotalFollowers = !isset($settings['show_total_followers']) || (int)$settings['show_total_followers'] === 1;

$totalFollowers = 0;
try {
    $stmt = $pdo->prepare("
        SELECT SUM(follower_count)
        FROM user_socials
        WHERE user_id = ?
          AND us.is_active = 1
          AND follower_count IS NOT NULL
    ");
} catch (Throwable $e) {
    // Bu blok yanlış yazılmış olabilir; aşağıda doğru sorgu var
}

try {
    $stmt = $pdo->prepare("
        SELECT SUM(follower_count)
        FROM user_socials
        WHERE user_id = ?
          AND is_active = 1
          AND follower_count IS NOT NULL
    ");
    $stmt->execute([$userId]);
    $totalFollowers = (int)$stmt->fetchColumn();
} catch (Throwable $e) {
    $totalFollowers = 0;
}

function formatFollowers(int $n): string {
    if ($n >= 1000000) return round($n / 1000000, 1) . 'M';
    if ($n >= 1000)    return round($n / 1000, 1) . 'K';
    return (string)$n;
}

/* =========================
   THEME (tema modu)
========================= */
$themeRow = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM tema WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $themeRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $themeRow = [];
}

$themeMode = $themeRow['theme_mode']
    ?? $themeRow['mode']
    ?? $settings['theme_mode']
    ?? $settings['mode']
    ?? 'auto';

$themeMode = strtolower(trim((string)$themeMode));
if (!in_array($themeMode, ['auto', 'light', 'dark'], true)) {
    $themeMode = 'auto';
}

/* opsiyonel renk/gradient değişkenleri (varsa kullan) */
$accentColor   = $themeRow['accent_color']   ?? $settings['accent_color']   ?? '';
$gradientStart = $themeRow['gradient_start'] ?? $settings['gradient_start'] ?? '';
$gradientEnd   = $themeRow['gradient_end']   ?? $settings['gradient_end']   ?? '';

/* MAĞAZA AÇIK / KAPALI */
$shopEnabled = isset($settings['shop_enabled']) && (int)$settings['shop_enabled'] === 1;

/* =========================
   LINKS
========================= */
$stmt = $pdo->prepare("
    SELECT title, description, url, icon, color, type
    FROM links
    WHERE user_id = ? AND is_active = 1
    ORDER BY order_id ASC
");
$stmt->execute([$userId]);
$links = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================
   SHOP ITEMS (SADECE is_active)
========================= */
$shopItems = [];
if ($shopEnabled) {
    $stmt = $pdo->prepare("
        SELECT id, title, price, currency, image_url
        FROM shop_items
        WHERE user_id = ?
          AND is_active = 1
        ORDER BY order_id ASC
    ");
    $stmt->execute([$userId]);
    $shopItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =========================
   SOCIALS
========================= */
$stmt = $pdo->prepare("
    SELECT
        sp.title,
        sp.icon,
        sp.base_url,
        us.value,
        us.wa_text,
        us.follower_count
    FROM user_socials us
    JOIN social_platforms sp ON sp.id = us.platform_id
    WHERE us.user_id = ?
      AND us.is_active = 1
    ORDER BY us.sort_order ASC
");
$stmt->execute([$userId]);
$socials = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================
   TOTAL REACH
========================= */
$stmt = $pdo->prepare("
    SELECT SUM(follower_count)
    FROM user_socials
    WHERE user_id = ?
      AND is_active = 1
      AND follower_count IS NOT NULL
");
$stmt->execute([$userId]);
$totalReach = (int)($stmt->fetchColumn() ?? 0);

/* =========================
   PROFILE DATA
========================= */
$profileImage = !empty($settings['profile_picture_url'])
    ? $settings['profile_picture_url']
    : '/assets/img/system-profile.png';

$profileName  = $settings['profile_name'] ?? $username;
$profileTitle = $settings['profile_title'] ?? '';

$profileData = json_encode([
    'name'           => $profileName,
    'title'          => $profileTitle,
    'profilePicture' => $profileImage,
    'links'          => $links,
    'shopEnabled'    => $shopEnabled,
    'shop'           => $shopItems,
    'socials'        => $socials,
    'shareUrl'       => 'https://linkio.tr/' . $slug,

    // ✅ TOTAL REACH (SADE INT)
    'totalReach'     => $totalReach,

    /* theme data */
    'themeMode'      => $themeMode,
    'accentColor'    => $accentColor,
    'gradientStart'  => $gradientStart,
    'gradientEnd'    => $gradientEnd
], JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title><?= htmlspecialchars($profileName) ?> | Linkio</title>

<!-- OPEN GRAPH / WHATSAPP / IMESSAGE -->
<meta property="og:type" content="website">
<meta property="og:site_name" content="Linkio">
<meta property="og:url" content="https://linkio.tr/<?= htmlspecialchars($slug) ?>">
<meta property="og:title" content="<?= htmlspecialchars($profileName) ?> | Linkio">
<meta property="og:description" content="<?= htmlspecialchars($profileTitle ?: 'Linkio profil sayfası') ?>">
<meta property="og:image" content="https://linkio.tr/assets/favicon/icon-512.png">

<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= htmlspecialchars($profileName) ?> | Linkio">
<meta name="twitter:description" content="<?= htmlspecialchars($profileTitle ?: 'Linkio profil sayfası') ?>">
<meta name="twitter:image" content="https://linkio.tr/assets/favicon/icon-512.png">

<!-- FAVICON -->
<link rel="icon" href="/assets/favicon/favicon.ico?v=1">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon/favicon-32.png?v=1">
<link rel="icon" type="image/png" sizes="16x16" href="/assets/favicon/favicon-16.png?v=1">
<link rel="apple-touch-icon" href="/assets/favicon/apple-touch-icon.png?v=1">

<!-- STYLES -->
<link rel="stylesheet" href="/assets/css/style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<!-- THEME: Flash engellemek için en üstte uygula -->
<script>
(function(){
  try{
    const dbMode = <?= json_encode($themeMode, JSON_UNESCAPED_UNICODE) ?>; // auto/light/dark
    const dbAccent = <?= json_encode($accentColor, JSON_UNESCAPED_UNICODE) ?>;
    const dbGs = <?= json_encode($gradientStart, JSON_UNESCAPED_UNICODE) ?>;
    const dbGe = <?= json_encode($gradientEnd, JSON_UNESCAPED_UNICODE) ?>;

    const urlTheme = new URLSearchParams(location.search).get('theme'); // ?theme=dark|light|auto
    const lsTheme = localStorage.getItem('linkio_theme'); // dark|light|auto
    let mode = (urlTheme || lsTheme || dbMode || 'auto') + '';
    mode = mode.trim().toLowerCase();
    if(!['auto','light','dark'].includes(mode)) mode = 'auto';

    if(mode === 'auto'){
      const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
      mode = prefersDark ? 'dark' : 'light';
    }

    document.documentElement.setAttribute('data-theme', mode);
    document.documentElement.style.colorScheme = mode;

    if(dbAccent) document.documentElement.style.setProperty('--accent', dbAccent);
    if(dbGs) document.documentElement.style.setProperty('--gradient-start', dbGs);
    if(dbGe) document.documentElement.style.setProperty('--gradient-end', dbGe);
  }catch(e){}
})();
</script>

<style>
#shop-section{ padding-bottom:120px; }

.li-shop-grid{
  display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  gap:14px;
}
@media(min-width:900px){
  .li-shop-grid{ grid-template-columns:repeat(3,minmax(0,1fr)); }
}
.li-shop-card{
  background:#f3f4f6;
  border-radius:20px;
  padding:12px;
  text-decoration:none;
}
.li-shop-inner{
  background:#fff;
  border-radius:18px;
  padding:14px;
  text-align:center;
}
.li-shop-image{
  aspect-ratio:1/1;
  overflow:hidden;
  border-radius:14px;
  margin-bottom:10px;
}
.li-shop-image img{
  width:100%;
  height:100%;
  object-fit:contain;
}
.li-shop-title{
  font-size:14px;
  font-weight:700;
  color:#2563eb;
  line-height:1.3;
  margin-bottom:4px;
}
.li-shop-price{
  font-size:13px;
  font-weight:600;
  color:#111827;
}

#share-button{
  background:linear-gradient(90deg,#2563eb,#1d4ed8);
  color:#fff;
  border:none;
  box-shadow:0 8px 20px rgba(37,99,235,.35);
}
#share-button i{ color:#fff; }

.linkio-sticky-cta{
  position:fixed;
  left:50%;
  transform:translateX(-50%);
  bottom:18px;
  z-index:9999;
  padding:12px 20px;
  border-radius:999px;
  background:#111827;
  color:#fff;
  text-decoration:none;
  font-weight:700;
}

/* TOTAL FOLLOWERS STYLE */
.total-followers{
  margin-top:6px;
  font-size:14px;
  font-weight:700;
  opacity:.85;
}

/* THEME: mevcut tasarımı bozmadan sadece tema değişince okunabilirliği koru */
:root[data-theme="dark"] .li-shop-card{ background:#0b1220; }
:root[data-theme="dark"] .li-shop-inner{ background:#0f172a; }
:root[data-theme="dark"] .li-shop-title{ color:#60a5fa; }
:root[data-theme="dark"] .li-shop-price{ color:#e5e7eb; }
:root[data-theme="dark"] .linkio-sticky-cta{ background:#0f172a; color:#e5e7eb; }
</style>
</head>

<body>

<div id="cursor-dot"></div>
<div id="cursor-outline"></div>

<main class="container">

<header class="profile-header">
    <img class="profile-picture" src="<?= htmlspecialchars($profileImage) ?>">
    <h1 id="typing-name">
        <span id="typing-text"></span><span id="typing-cursor">|</span>
    </h1>
    <p id="profile-title"></p>

    <div class="profile-tabs">
        <button data-tab="links" class="active">Links</button>
        <?php if ($shopEnabled): ?>
            <button data-tab="shop">Shop</button>
        <?php endif; ?>
    </div>

    <?php if ($showTotalFollowers && !empty($totalFollowers) && $totalFollowers > 0): ?>
        <div class="total-followers">
            ⭐ <?= formatFollowers($totalFollowers) ?> Total Reach
        </div>
    <?php endif; ?>

    <div class="action-buttons">
        <button id="share-button" type="button">
            <i class="fas fa-share-alt"></i> Paylaş
        </button>
    </div>
</header>

<section id="links-section" class="links-section"></section>

<?php if ($shopEnabled): ?>
<section id="shop-section" style="display:none">
    <div class="li-shop-grid" id="li-shop-grid"></div>
</section>
<?php endif; ?>

<div id="social-media-icons" class="social-media-icons"></div>

</main>

<a class="linkio-sticky-cta" href="/register?ref=<?= urlencode($slug) ?>">
    Linkio'da <?= htmlspecialchars($profileName) ?> ile katılın
</a>

<script>
const profileData = <?= $profileData ?>;
</script>

<script src="/assets/js/script.js"></script>

<script>
(function(){
  const tabs=document.querySelectorAll('.profile-tabs button');
  const linksSection=document.getElementById('links-section');
  const shopSection=document.getElementById('shop-section');
  const shopGrid=document.getElementById('li-shop-grid');
  let rendered=false;

  function formatPrice(p,c){
    const n=Number(p);
    if(Number.isNaN(n)) return '';
    return n.toFixed(2).replace('.',',')+' '+(c||'₺');
  }

  function renderShop(){
    if(!shopSection||rendered) return;
    rendered=true;

    if(!profileData.shop.length){
      shopGrid.innerHTML='<div style="opacity:.6">Henüz ürün yok</div>';
      return;
    }

    shopGrid.innerHTML=profileData.shop.map(p=>`
      <a class="li-shop-card" href="/shop/go.php?id=${p.id}">
        <div class="li-shop-inner">
          <div class="li-shop-image">
            <img src="${p.image_url||'/assets/img/default-product.jpg'}">
          </div>
          <div class="li-shop-title">${p.title||''}</div>
          ${p.price?`<div class="li-shop-price">${formatPrice(p.price,p.currency)}</div>`:''}
        </div>
      </a>
    `).join('');
  }

  function setTab(tab){
    tabs.forEach(b=>b.classList.toggle('active',b.dataset.tab===tab));
    if(tab==='shop'&&shopSection){
      linksSection.style.display='none';
      shopSection.style.display='block';
      renderShop();
    }else{
      if(shopSection) shopSection.style.display='none';
      linksSection.style.display='';
    }
  }

  tabs.forEach(b=>b.addEventListener('click',()=>setTab(b.dataset.tab)));
})();

if('BroadcastChannel'in window){
  const bc=new BroadcastChannel('linkio_shop_toggle');
  bc.onmessage=()=>location.reload();
}

(function(){
  try{
    if(!('BroadcastChannel' in window)) return;
    const bcTheme = new BroadcastChannel('linkio_theme_toggle');
    bcTheme.onmessage = (e)=>{
      const incoming = (e && e.data && e.data.theme) ? (''+e.data.theme) : '';
      if(incoming){
        const m = incoming.trim().toLowerCase();
        if(['auto','light','dark'].includes(m)){
          localStorage.setItem('linkio_theme', m);
          location.reload();
        }
      }else{
        location.reload();
      }
    };
  }catch(e){}
})();
</script>

</body>
</html>
