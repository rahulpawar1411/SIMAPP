<?php
/**
 * Browser-tab favicon from real logo.png (fitted on navy rounded tile).
 */
$root = dirname(__DIR__);
$srcPath = $root . '/assets/img/logo.png';
$outs = [
    $root . '/assets/img/favicon-16.png' => 16,
    $root . '/assets/img/favicon-32.png' => 32,
    $root . '/assets/img/favicon.png' => 48,
    $root . '/assets/img/favicon-180.png' => 180,
];

$src = @imagecreatefrompng($srcPath);
if (!$src) {
    fwrite(STDERR, "Cannot load logo.png\n");
    exit(1);
}
imagesavealpha($src, true);
$sw = imagesx($src);
$sh = imagesy($src);
echo "logo: {$sw}x{$sh}\n";

/**
 * Crop near-black letterbox from logo so mark fills the tile better.
 */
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
            // Skip fully transparent or near-black background
            if ($a >= 120) {
                continue;
            }
            if ($lum < 18 && $a > 40) {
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
    // small padding around content
    $pad = 4;
    $minX = max(0, $minX - $pad);
    $minY = max(0, $minY - $pad);
    $maxX = min($sw - 1, $maxX + $pad);
    $maxY = min($sh - 1, $maxY + $pad);
    return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
}

[$bx, $by, $bw, $bh] = contentBounds($src);
echo "content: {$bw}x{$bh} @ {$bx},{$by}\n";

function roundedTile(GdImage $img, int $size, int $col): void
{
    $r = max(2, (int) round($size * 0.22));
    imagefilledrectangle($img, $r, 0, $size - $r - 1, $size - 1, $col);
    imagefilledrectangle($img, 0, $r, $size - 1, $size - $r - 1, $col);
    imagefilledellipse($img, $r, $r, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $size - $r - 1, $r, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $r, $size - $r - 1, $r * 2, $r * 2, $col);
    imagefilledellipse($img, $size - $r - 1, $size - $r - 1, $r * 2, $r * 2, $col);
}

function makeLogoFavicon($src, int $bx, int $by, int $bw, int $bh, int $size): GdImage
{
    $img = imagecreatetruecolor($size, $size);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    $clear = imagecolorallocatealpha($img, 0, 0, 0, 127);
    imagefilledrectangle($img, 0, 0, $size, $size, $clear);

    imagealphablending($img, true);
    $navy = imagecolorallocate($img, 11, 31, 58);
    roundedTile($img, $size, $navy);

    // Fit cropped logo inside tile with padding
    $pad = (int) max(1, round($size * 0.10));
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

foreach ($outs as $path => $size) {
    $img = makeLogoFavicon($src, $bx, $by, $bw, $bh, $size);
    imagepng($img, $path, 6);
    imagedestroy($img);
    echo "wrote {$path} (" . filesize($path) . " bytes)\n";
}

// SVG wrapper referencing PNG for crispness is awkward; keep SVG as navy + embedded note via PNG link in HTML.
// Simple SVG that points browsers to use PNG is unnecessary — HTML already lists PNG/SVG.
// Replace favicon.svg with a solid navy + hint using foreignObject is overkill.
// Instead write SVG that embeds the logo as a data URI from favicon-32 for modern tabs.
$png32 = file_get_contents($root . '/assets/img/favicon-32.png');
$b64 = base64_encode($png32);
$svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 32 32">'
    . '<image width="32" height="32" xlink:href="data:image/png;base64,' . $b64 . '"/>'
    . '</svg>';
file_put_contents($root . '/assets/img/favicon.svg', $svg);
echo "wrote favicon.svg\n";

imagedestroy($src);
echo "done\n";
