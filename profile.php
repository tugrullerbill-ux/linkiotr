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
} catch (Throwable $e) {}

/* =========================
   SETTINGS
========================= */
$stmt = $pdo->prepare("SELECT * FROM settings WHERE user_id = ?");
$stmt->execute([$userId]);
$settings = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

/* =========================
   TOTAL FOLLOWERS (NEW)
========================= */
$showTotalFollowers = !isset($settings['show_total_followers'])
    || (int)$settings['show_total_followers'] === 1;

$totalFollowers = 0;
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
   SHOP ITEMS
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
    'totalFollowers' => ($showTotalFollowers && $totalFollowers > 0)
        ? formatFollowers($totalFollowers)
        : null,
    'shareUrl'       => 'https://linkio.tr/' . $slug,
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

<link rel="stylesheet" href="/assets/css/style.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
.total-followers{
  margin-top:6px;
  font-size:14px;
  font-weight:700;
  opacity:.85;
}
</style>
</head>

<body>

<main class="container">

<header class="profile-header">
    <img class="profile-picture" src="<?= htmlspecialchars($profileImage) ?>">
    <h1><?= htmlspecialchars($profileName) ?></h1>

    <?php if ($profileTitle): ?>
        <p><?= htmlspecialchars($profileTitle) ?></p>
    <?php endif; ?>

    <?php if ($showTotalFollowers && $totalFollowers > 0): ?>
        <div class="total-followers">
            ⭐ <?= formatFollowers($totalFollowers) ?> Total Reach
        </div>
    <?php endif; ?>
</header>

<section id="links-section" class="links-section"></section>
<div id="social-media-icons" class="social-media-icons"></div>

</main>

<script>
const profileData = <?= $profileData ?>;
</script>

<script src="/assets/js/script.js"></script>

</body>
</html>
