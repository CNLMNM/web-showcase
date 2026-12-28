<?php
// web/lab/showcase/Fun/perler_share.php
// 免資料庫之拼豆分享預覽頁與動態 PNG 縮圖產生器（支援 WhatsApp / LINE / Discord OG 預覽）

ini_set('display_errors', '0');
error_reporting(E_ALL);

function perler_get_base_origin() {
    $https = $_SERVER['HTTPS'] ?? '';
    $fwd   = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    $is_https = (
        (is_string($https) && $https !== '' && strtolower($https) !== 'off')
        || (is_string($fwd) && strtolower($fwd) === 'https')
    );
    $scheme = $is_https ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'hkngag.student.ust.hk';
    $host   = str_replace(["\r", "\n"], '', trim((string) $host));
    return $scheme . '://' . $host;
}

function perler_rle_decode($rle, $size) {
    $total = $size * $size;
    $flat  = '';
    $num   = '';
    $len   = strlen($rle);
    for ($i = 0; $i < $len; $i++) {
        $ch = $rle[$i];
        if ($ch >= '0' && $ch <= '9') {
            $num .= $ch;
        } else {
            $count = ($num !== '') ? intval($num) : 1;
            if ($count < 1) $count = 1;
            if ($count > $total) $count = $total;
            $flat .= str_repeat($ch, $count);
            $num = '';
            if (strlen($flat) > $total) {
                return null;
            }
        }
    }
    if (strlen($flat) !== $total) {
        return null;
    }
    $grid = [];
    for ($r = 0; $r < $size; $r++) {
        $grid[] = substr($flat, $r * $size, $size);
    }
    return $grid;
}

function perler_decode_payload($raw_data) {
    if (!is_string($raw_data) || $raw_data === '' || strlen($raw_data) > 12000) {
        return null;
    }
    $b64 = strtr($raw_data, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad > 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $json = base64_decode($b64, true);
    if ($json === false) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || ($data['v'] ?? 0) !== 1) {
        return null;
    }
    $size = isset($data['s']) ? intval($data['s']) : 0;
    if ($size < 6 || $size > 64) {
        return null;
    }
    if (!isset($data['p']) || !is_array($data['p']) || !isset($data['g']) || !is_string($data['g'])) {
        return null;
    }
    $grid = perler_rle_decode($data['g'], $size);
    if ($grid === null) {
        return null;
    }
    $palette = [];
    foreach ($data['p'] as $item) {
        if (!is_array($item) || count($item) < 2) continue;
        $k   = (string) $item[0];
        $hex = (string) $item[1];
        if (strlen($k) === 1 && preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
            $palette[$k] = [
                'r' => hexdec(substr($hex, 1, 2)),
                'g' => hexdec(substr($hex, 3, 2)),
                'b' => hexdec(substr($hex, 5, 2)),
            ];
        }
    }
    $beads = 0;
    foreach ($grid as $row) {
        for ($c = 0; $c < $size; $c++) {
            $ch = $row[$c];
            if ($ch === '.') continue;
            if (!isset($palette[$ch])) return null;
            $beads++;
        }
    }
    if ($beads < 4) {
        return null;
    }
    $name = isset($data['n']) && is_string($data['n']) && trim($data['n']) !== ''
        ? trim($data['n'])
        : '自訂拼豆作品';
    if (function_exists('mb_substr')) {
        $name = mb_substr($name, 0, 20, 'UTF-8');
    } else {
        $name = substr($name, 0, 40);
    }

    return [
        'name'       => $name,
        'size'       => $size,
        'palette'    => $palette,
        'grid'       => $grid,
        'beads'      => $beads,
        'colorCount' => count($palette),
    ];
}

$raw_data = isset($_GET['data']) && is_string($_GET['data']) ? trim($_GET['data']) : '';
$is_img   = isset($_GET['img']) && $_GET['img'] === '1';
$level    = perler_decode_payload($raw_data);

// ==========================================
// 1. 動態輸出 600x600 拼豆 PNG 縮圖 (?img=1&data=...)
// ==========================================
if ($is_img) {
    if ($level === null || !function_exists('imagecreatetruecolor')) {
        header('Location: /assets/img/og-cover.jpg', true, 302);
        exit();
    }

    $canvasSize = 600;
    $pad        = 44;
    $size       = $level['size'];
    $inner      = $canvasSize - $pad * 2;
    $cell       = max(2, (int) floor($inner / $size));
    $boardPx    = $cell * $size;
    $offsetX    = (int) floor(($canvasSize - $boardPx) / 2);
    $offsetY    = (int) floor(($canvasSize - $boardPx) / 2);

    $im = imagecreatetruecolor($canvasSize, $canvasSize);
    $bgColor     = imagecolorallocate($im, 255, 248, 241); // 暖米白底
    $frameColor  = imagecolorallocate($im, 242, 230, 216); // 釘板底框
    $borderColor = imagecolorallocate($im, 234, 216, 197); // 邊框線
    $pegColor    = imagecolorallocate($im, 215, 198, 180); // 透明格小釘點

    imagefilledrectangle($im, 0, 0, $canvasSize, $canvasSize, $bgColor);
    imagefilledrectangle($im, $offsetX - 16, $offsetY - 16, $offsetX + $boardPx + 16, $offsetY + $boardPx + 16, $frameColor);
    imagerectangle($im, $offsetX - 16, $offsetY - 16, $offsetX + $boardPx + 16, $offsetY + $boardPx + 16, $borderColor);

    $gdColors = [];
    foreach ($level['palette'] as $k => $rgb) {
        $gdColors[$k] = imagecolorallocate($im, $rgb['r'], $rgb['g'], $rgb['b']);
    }

    $gap = ($cell >= 12) ? 1 : 0;
    for ($r = 0; $r < $size; $r++) {
        $row = $level['grid'][$r];
        $y1  = $offsetY + $r * $cell;
        for ($c = 0; $c < $size; $c++) {
            $ch = $row[$c];
            $x1 = $offsetX + $c * $cell;
            if ($ch === '.') {
                if ($cell >= 10) {
                    $cx = $x1 + (int) ($cell / 2);
                    $cy = $y1 + (int) ($cell / 2);
                    imagefilledellipse($im, $cx, $cy, 3, 3, $pegColor);
                }
                continue;
            }
            imagefilledrectangle(
                $im,
                $x1 + $gap,
                $y1 + $gap,
                $x1 + $cell - 1 - $gap,
                $y1 + $cell - 1 - $gap,
                $gdColors[$ch]
            );
        }
    }

    // 底部留白處印上極簡淡色浮水印（不遮擋拼豆圖案）
    $wmColor = imagecolorallocate($im, 176, 158, 144);
    $wmText  = 'hkngag.student.ust.hk | Perler Workshop';
    $wmFont  = 2;
    $wmX     = (int) floor(($canvasSize - imagefontwidth($wmFont) * strlen($wmText)) / 2);
    $wmY     = $canvasSize - 22;
    imagestring($im, $wmFont, $wmX, $wmY, $wmText, $wmColor);

    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=604800');
    imagepng($im);
    imagedestroy($im);
    exit();
}

// ==========================================
// 2. 輸出社群 Open Graph 預覽頁 ＋ 真人自動跳轉至遊戲
// ==========================================
$origin      = perler_get_base_origin();
$dir_path    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/lab/showcase/Fun/perler_share.php')), '/');
$game_url    = $origin . $dir_path . '/%E6%8B%BC%E8%B1%86%E5%B7%A5%E5%9D%8A.html';
$target_url  = ($raw_data !== '') ? ($game_url . '#data=' . rawurlencode($raw_data)) : $game_url;

$og_title = ($level !== null)
    ? ('療癒拼豆工坊｜' . $level['name'])
    : '療癒拼豆工坊 — 不規則像素拼豆整理遊戲';

$og_desc = ($level !== null)
    ? ("來挑戰「{$level['name']}」拼豆關卡！尺寸 {$level['size']}×{$level['size']} · {$level['colorCount']} 色 · 共 {$level['beads']} 顆拼豆，點擊直接開玩！")
    : '溫暖療癒的不規則像素拼豆整理遊戲，支援自訂圖片轉拼豆！';

$og_image = ($level !== null)
    ? ($origin . $dir_path . '/perler_share.php?img=1&data=' . rawurlencode($raw_data))
    : ($origin . '/assets/img/og-cover.jpg');

$self_url = $origin . ($_SERVER['REQUEST_URI'] ?? ($dir_path . '/perler_share.php'));

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="zh-Hant">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title><?php echo htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8'); ?></title>
  <meta name="description" content="<?php echo htmlspecialchars($og_desc, ENT_QUOTES, 'UTF-8'); ?>" />

  <meta property="og:site_name" content="療癒拼豆工坊" />
  <meta property="og:locale" content="zh_HK" />
  <meta property="og:type" content="website" />
  <meta property="og:title" content="<?php echo htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta property="og:description" content="<?php echo htmlspecialchars($og_desc, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta property="og:url" content="<?php echo htmlspecialchars($self_url, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta property="og:image" content="<?php echo htmlspecialchars($og_image, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta property="og:image:type" content="image/png" />
  <meta property="og:image:width" content="600" />
  <meta property="og:image:height" content="600" />

  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" content="<?php echo htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta name="twitter:description" content="<?php echo htmlspecialchars($og_desc, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta name="twitter:image" content="<?php echo htmlspecialchars($og_image, ENT_QUOTES, 'UTF-8'); ?>" />

  <script>
    window.location.replace(<?php echo json_encode($target_url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>);
  </script>
</head>
<body style="font-family:sans-serif;text-align:center;padding:40px;background:#fff8f1;color:#3c2f2f;">
  <h2><?php echo htmlspecialchars($og_title, ENT_QUOTES, 'UTF-8'); ?></h2>
  <p><?php echo htmlspecialchars($og_desc, ENT_QUOTES, 'UTF-8'); ?></p>
  <p><a href="<?php echo htmlspecialchars($target_url, ENT_QUOTES, 'UTF-8'); ?>">👉 點此立即進入拼豆工坊遊玩</a></p>
</body>
</html>
