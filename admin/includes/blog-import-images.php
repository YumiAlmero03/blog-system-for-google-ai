<?php
declare(strict_types=1);
require_once __DIR__ . '/blog-storage.php';
require_once __DIR__ . '/image-validation.php';

const BLOG_IMPORT_MAX_IMAGE_BYTES = 3 * 1024 * 1024;

function blog_import_private_temp_dir(): string
{
    $temp = realpath(sys_get_temp_dir());
    if (!$temp) throw new RuntimeException('Temporary storage is unavailable.');
    foreach ([site_root_path(), bloggerist_root_path(), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
        if ($root === '' || !($root = realpath($root))) continue;
        if ($temp === $root || str_starts_with($temp, rtrim($root, '/') . '/')) {
            throw new RuntimeException('Configure a PHP temporary directory outside the public web root.');
        }
    }
    return $temp;
}

function blog_import_image_addresses(string $host): array
{
    $addresses = [];
    foreach (@dns_get_record($host . '.', DNS_A | DNS_AAAA) ?: [] as $row) {
        if (isset($row['ip'])) array_unshift($addresses, $row['ip']);
        if (isset($row['ipv6'])) $addresses[] = $row['ipv6'];
    }
    return $addresses;
}

function blog_import_public_address(string $ip): bool
{
    $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) return false;
    // Include multicast, translation/tunnelling prefixes and special-use ranges
    // that older PHP versions do not reject with NO_PRIV_RANGE / NO_RES_RANGE.
    if (str_contains($ip, ':')) {
        return blog_ip_matches_cidr($ip, '2000::/3') && !blog_ip_matches_cidr($ip, '2002::/16')
            && !blog_ip_matches_cidr($ip, '2001::/23') && !blog_ip_matches_cidr($ip, '2001:db8::/32')
            && !blog_ip_matches_cidr($ip, '3fff::/20');
    }
    foreach (['0.0.0.0/8','100.64.0.0/10','192.0.0.0/24','192.0.2.0/24','192.88.99.0/24',
        '198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/3'] as $range) {
        if (blog_ip_matches_cidr($ip, $range)) return false;
    }
    return true;
}

// Parse a narrow, unambiguous authority. Reject numeric shorthand, credentials,
// alternate ports and mixed public/private DNS answers before opening a socket.
function blog_import_image_target(string $url, ?callable $resolve = null): array
{
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
        || !preg_match('~^(https?)://(\[[a-f0-9:.]+\]|[a-z0-9.-]+)(?::([0-9]+))?(?:[/?#]|$)~i', $url, $parts)) {
        throw new RuntimeException('Invalid image URL.');
    }
    $host = strtolower(trim($parts[2], '[]'));
    $port = strtolower($parts[1]) === 'https' ? 443 : 80;
    if (isset($parts[3]) && $parts[3] !== (string) $port) throw new RuntimeException('Unsupported image port.');
    $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
    if (!$literal && (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || !preg_match('/\.[a-z][a-z0-9-]*$/D', $host) || preg_match('/\.0x[a-f0-9]+$/iD', $host))) {
        throw new RuntimeException('Invalid image host.');
    }
    $resolve ??= 'blog_import_image_addresses';
    $ips = $literal ? [$host] : $resolve($host);
    if (!$ips) throw new RuntimeException('Image host did not resolve.');
    foreach ($ips as $ip) {
        if (!blog_import_public_address($ip)) {
            throw new RuntimeException('Image address is not public.');
        }
    }
    $ip = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];
    return $literal ? [] : ["$host:$port:$ip"];
}

function blog_import_image_request(string $url, array $addresses, int $timeout, callable $write): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('Remote image fetching requires cURL.');
    $ch = curl_init($url);
    $options = [
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_RESOLVE => $addresses,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeout), CURLOPT_TIMEOUT_MS => $timeout,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'BlogImporter/2.0', CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/png,image/jpeg'],
        CURLOPT_MAXFILESIZE => BLOG_IMPORT_MAX_IMAGE_BYTES, CURLOPT_WRITEFUNCTION => $write,
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR] = 'http,https';
    else $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
    if (!curl_setopt_array($ch, $options) || curl_exec($ch) === false) {
        throw new RuntimeException('Image download failed or exceeded 3 MB (cURL ' . curl_errno($ch) . ').');
    }
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
}

function blog_import_download_image(string $url, string $path, ?callable $resolve = null, ?callable $request = null): void
{
    $request ??= 'blog_import_image_request';
    $deadline = microtime(true) + 20;
    for ($redirects = 0; $redirects <= 3; $redirects++) {
        $addresses = blog_import_image_target($url, $resolve);
        $timeout = (int) (($deadline - microtime(true)) * 1000);
        if ($timeout <= 0) throw new RuntimeException('Image download timed out.');
        $file = fopen($path, 'wb');
        if (!$file) throw new RuntimeException('Cannot prepare image download.');
        $bytes = 0;
        try {
            [$status, $next] = $request($url, $addresses, $timeout, static function ($ch, string $chunk) use ($file, &$bytes): int {
                $bytes += strlen($chunk);
                return $bytes > BLOG_IMPORT_MAX_IMAGE_BYTES ? 0 : (int) fwrite($file, $chunk);
            });
        } finally {
            fclose($file);
        }
        if ($status === 200 && $bytes > 0 && $bytes <= BLOG_IMPORT_MAX_IMAGE_BYTES) return;
        if (!in_array($status, [301, 302, 303, 307, 308], true) || !$next) {
            throw new RuntimeException("Image unavailable (HTTP $status).");
        }
        $url = $next;
    }
    throw new RuntimeException('Too many image redirects.');
}

// Content-addressed names make replay safe even after a crash between the two
// upload roots. Publish each validated file with an atomic rename.
function blog_import_localize_remote_image(string $url, ?callable $download = null): string
{
    $download ??= 'blog_import_download_image';
    $temporary = tempnam(blog_import_private_temp_dir(), 'blog-import-remote-');
    if (!$temporary) throw new RuntimeException('Cannot prepare remote image.');
    try {
        $download($url, $temporary);
        clearstatcache(true, $temporary);
        if (filesize($temporary) > BLOG_IMPORT_MAX_IMAGE_BYTES) throw new RuntimeException('Image exceeds 3 MB.');
        $validation = validate_blog_image_file($temporary);
        if (!$validation['ok']) throw new RuntimeException('Remote image failed validation.');
        $extension = allowed_blog_image_mimes()[$validation['mime']][0];
        $hash = hash_file('sha256', $temporary);
        $name = substr($hash, 0, 32) . '.' . $extension;
        foreach ([dirname(__DIR__), dirname(__DIR__, 2)] as $root) {
            $directory = $root . '/uploads/blogs';
            if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create image directory.');
            }
            $destination = $directory . '/' . $name;
            if (is_file($destination) && hash_file('sha256', $destination) === $hash) continue;
            $part = $directory . '/.' . $name . '.' . bin2hex(random_bytes(8)) . '.tmp';
            try {
                if (!copy($temporary, $part) || !chmod($part, 0644) || !rename($part, $destination)) {
                    throw new RuntimeException('Cannot store remote image.');
                }
            } finally {
                if (is_file($part)) @unlink($part);
            }
        }
        return '/uploads/blogs/' . $name;
    } finally {
        @unlink($temporary);
    }
}
