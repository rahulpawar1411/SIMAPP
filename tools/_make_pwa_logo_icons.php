<?php
/**
 * PWA / install icons from real logo.png (navy rounded tile + logo).
 */
$root = dirname(__DIR__);
$srcPath = $root . '/assets/img/logo.png';
$outs = [
    $root . '/assets/img/pwa-icon-192.png' => 192,
    $root . '/assets/img/pwa-icon-512.png' => 512,
    $root . '/assets/img/apple-touch-icon.png' => 180,
];

$src = @imagecreatefrompng($srcPath);
if (!$src) {
    fwrite(STDERR, "Cannot load logo.png\n");
    exit(1);
}
imagesavealpha($src, true);
$sw = imagesx($src);
$sh = imagesy($src);

function contentBounds($src): array
{
    $sw = imagesx($src);
    $sh = imagesy($src);
    $minX = $sw;
    $minY = $sh;
    $maxX = 0;
    $maxY = 0;
    for ($y = 0; $y < $sh; $y++) {
        for ($x = 0; $x < $sw; $x++) {
            $rgba = imagecolorat($src, $x, $y);
            $a = ($rgba & 0x7F000000) >> 24;
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $lum = (int) (0.299 * $r + 0.587 * $g + 0.114 * $b);
            if ($a >= 120) {
                continue;
            }
            if ($lum < 18 && $r < 20 && $g < 20 && $b < 20) {
                continue;
            }
            if ($x < $minX) $minX = $x;
            if ($y < $minY) $minY = $y;
            if ($x > $maxX) $maxX = $x;
            if ($y > $maxY) $maxY = $y;
        }
    }
    if ($maxX <= $minX || $maxY <= $minY) {
        return [0, 0, $sw, $sh];
    }
    $pad = 6;
    $minX = max(0, $minX - $pad);
    $minY = max(0, $minY - $pad);
    $maxX = min($sw - 1, $maxX + $pad);
    $maxY = min($sh - 1, $maxY + $pad);
    return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
}

function roundedTile(GdImage $img, int $size, int $col, float $radiusRatio = 0.18): void
{
    $r = max(4, (int) round($size * $radiusRatio));
    imagefilledrectangle($img, $r, 0, $size - $r - 1, $size - 1, $col);
    imagefilledrectangle($img, 0, $r, $size - 1, $size - $r - 1, $col);
    imagefilledellipse($img, $r, $r, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $size - $r - 1, $r, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $r, $size - $r - 1, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $size - $r - 1, $size - $r - 1, $r * 2, $r * 2, $col);
}

function makeIcon($src, int $bx, int $by, int $bw, int $bh, int $size, bool $maskableSafe = false): GdImage
{
    $img = imagecreatetruecolor($size, $size);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefilledrectangle($img, 0, 0, $size, $size, $clear);

    imagealphablending($img, true);
    $navy = imagecolorallocate($img, 11, 31, 58);

    // Full-bleed navy for maskable; soft round for any/apple
    if ($maskableSafe) {
        imagefilledrectangle($img, 0, 0, $size, $size, $navy);
        $padRatio = 0.18; // keep logo inside safe zone
    } else {
        roundedTile($img, $size, $navy, 0.18);
        $padRatio = 0.10;
    }

    $pad = (int) max(2, round($size * $padRatio));
    $box = $size - ($pad * 2);
    $scale = min($box / $bw, $box / $bh);
    $dw = (int) max(1, round($bw * $scale));
    $dh = (int) max(1, round($bh * $scale));
    $dx = (int) (($size - $dw) / 2);
    $dy = (int) (($size - $dh) / 2);
    imagecopyresampled($img, $src, $dx, $dy, $bx, $by, $dw, $dh, $bw, $bh);
    imagesavealpha($img, true);
    return $img;
}

[$bx, $by, $bw, $bh] = contentBounds($src);
echo "logo content: {$bw}x{$bh}\n";

foreach ($outs as $path => $size) {
    $maskable = str_contains(basename($path), '512');
    $img = makeIcon($src, $bx, $by, $bw, $bh, $size, $maskable);
    imagepng($img, $path, 6);
    imagedestroy($img);
    echo "wrote {$path} (" . filesize($path) . " bytes)\n";
}

// Dedicated maskable 512 (full square navy + safe padding)
$maskPath = $root . '/assets/img/pwa-icon-512-maskable.png';
$mask = makeIcon($src, $bx, $by, $bw, $bh, 512, true);
imagepng($mask, $maskPath, 6);
imagedestroy($mask);
echo "wrote {$maskPath} (" . filesize($maskPath) . " bytes)\n";

imagedestroy($src);
echo "done\n";
