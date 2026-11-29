<?php
namespace App\Services;

/**
 * Parse Google Maps / Apple Maps / plain lat,lng paste into coordinates.
 * Users paste a share link — they do not type latitude/longitude manually.
 */
class MapsLocationParser
{
    /**
     * @return array{lat:float,lng:float,source:string,url?:string}|null
     */
    public static function parse(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }

        // Expand short links when possible (maps.app.goo.gl, goo.gl/maps)
        if (self::looksLikeShortMapsUrl($text)) {
            $expanded = self::expandShortUrl($text);
            if ($expanded !== null && $expanded !== '') {
                $text = $expanded;
            }
        }

        $coords = self::extractCoords($text);
        if ($coords === null) {
            return null;
        }

        return [
            'lat' => $coords['lat'],
            'lng' => $coords['lng'],
            'source' => 'maps_link',
            'url' => self::normalizeMapsUrl($text, $coords['lat'], $coords['lng']),
        ];
    }

    public static function looksLikeShortMapsUrl(string $text): bool
    {
        return (bool) preg_match(
            '#https?://(maps\.app\.goo\.gl|goo\.gl/maps|g\.co/|maps\.google\.com/\S+)#i',
            $text
        ) || (bool) preg_match('#^https?://maps\.app\.goo\.gl/\S+#i', $text);
    }

    public static function expandShortUrl(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init(trim($url));
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'ReeferON-DF/1.0',
            CURLOPT_NOBODY => true,
            CURLOPT_HEADER => true,
        ]);
        curl_exec($ch);
        $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 400 && is_string($final) && $final !== '') {
            return $final;
        }
        // Fallback: GET body (some hosts block HEAD)
        $ch = curl_init(trim($url));
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'ReeferON-DF/1.0',
            CURLOPT_RANGE => '0-0',
        ]);
        curl_exec($ch);
        $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        return is_string($final) && $final !== '' ? $final : null;
    }

    /**
     * @return array{lat:float,lng:float}|null
     */
    public static function extractCoords(string $text): ?array
    {
        $candidates = [];

        // @lat,lng,zoom
        if (preg_match('/@(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // !3dLAT!4dLNG (Google place pin)
        if (preg_match('/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // q=lat,lng or query=lat,lng
        if (preg_match('/[?&](?:q|query)=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // ll=lat,lng
        if (preg_match('/[?&]ll=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // destination=lat,lng
        if (preg_match('/[?&]destination=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // /maps/search/lat,lng or /dir/.../lat,lng/
        if (preg_match('#/(?:search|place|dir)/[^/]*?(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)#', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }
        // Plain "19.0760, 72.8777" (or space / tab)
        if (preg_match('/(?:^|[^\d.-])(-?\d{1,2}\.\d{3,})\s*[, ]\s*(-?\d{1,3}\.\d{3,})(?:[^\d.]|$)/', $text, $m)) {
            $candidates[] = [(float) $m[1], (float) $m[2]];
        }

        foreach ($candidates as [$lat, $lng]) {
            if (self::valid($lat, $lng)) {
                return ['lat' => $lat, 'lng' => $lng];
            }
        }
        return null;
    }

    public static function valid(float $lat, float $lng): bool
    {
        return is_finite($lat) && is_finite($lng)
            && $lat >= -90 && $lat <= 90
            && $lng >= -180 && $lng <= 180
            // Reject 0,0 accidental empties
            && !(abs($lat) < 0.00001 && abs($lng) < 0.00001);
    }

    public static function normalizeMapsUrl(string $original, float $lat, float $lng): string
    {
        $t = trim($original);
        if (preg_match('#^https?://#i', $t) && !self::looksLikeShortMapsUrl($t)) {
            return $t;
        }
        return 'https://maps.google.com/?q=' . rawurlencode($lat . ',' . $lng);
    }
}
