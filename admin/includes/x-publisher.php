<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function x_publisher_enabled(): bool
{
    return in_array(strtolower((string) env_value('X_AUTO_POST_ENABLED')), ['1', 'true', 'yes', 'on'], true);
}

function x_percent_encode(string $value): string
{
    return str_replace(['%7E', '+'], ['~', '%20'], rawurlencode($value));
}

function x_post_text(string $title, string $url): string
{
    $suffix = "\n" . $url;
    $available = 280 - mb_strlen($suffix);
    if ($available < 1) throw new InvalidArgumentException('Blog URL is too long for an X post.');
    $title = trim($title);
    if (mb_strlen($title) > $available) $title = rtrim(mb_substr($title, 0, max(1, $available - 1))) . '…';
    return $title . $suffix;
}

function x_publish_blog(array $post, string $url): array
{
    $consumerKey = env_value('X_API_CONSUMER_KEY');
    $consumerSecret = env_value('X_API_CONSUMER_SECRET');
    $token = env_value('X_ACCESS_TOKEN');
    $tokenSecret = env_value('X_ACCESS_TOKEN_SECRET');
    if (!$consumerKey || !$consumerSecret || !$token || !$tokenSecret) throw new RuntimeException('X API credentials are incomplete.');
    $endpoint = 'https://api.x.com/2/tweets';
    $oauth = ['oauth_consumer_key'=>$consumerKey, 'oauth_nonce'=>bin2hex(random_bytes(16)), 'oauth_signature_method'=>'HMAC-SHA1', 'oauth_timestamp'=>(string)time(), 'oauth_token'=>$token, 'oauth_version'=>'1.0'];
    $params = [];
    foreach ($oauth as $key=>$value) $params[x_percent_encode($key)] = x_percent_encode($value);
    ksort($params);
    $pairs = [];
    foreach ($params as $key=>$value) $pairs[] = $key . '=' . $value;
    $base = 'POST&' . x_percent_encode($endpoint) . '&' . x_percent_encode(implode('&', $pairs));
    $oauth['oauth_signature'] = base64_encode(hash_hmac('sha1', $base, x_percent_encode($consumerSecret) . '&' . x_percent_encode($tokenSecret), true));
    $header = 'OAuth ' . implode(', ', array_map(static fn($key, $value) => x_percent_encode($key) . '="' . x_percent_encode($value) . '"', array_keys($oauth), array_values($oauth)));
    $payload = json_encode(['text'=>x_post_text((string)$post['title'], $url)], JSON_UNESCAPED_SLASHES);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>['Authorization: ' . $header, 'Content-Type: application/json'], CURLOPT_POSTFIELDS=>$payload, CURLOPT_TIMEOUT=>30]);
    $body = curl_exec($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
    if ($body === false || $status < 200 || $status >= 300) throw new RuntimeException('X API request failed (' . $status . '): ' . ($error ?: substr((string)$body, 0, 500)));
    $decoded = json_decode((string)$body, true);
    return is_array($decoded) ? $decoded : ['raw'=>$body];
}

function x_publish_scheduled_posts(array $posts): array
{
    if (!$posts || !x_publisher_enabled()) return ['posted'=>0, 'skipped'=>count($posts)];
    $site = rtrim((string) site_base_url(), '/');
    if ($site === '') throw new RuntimeException('SITE_BASE_URL is required for X auto-posting.');
    $ledgerPath = blog_storage_dir() . '/x-posts.json';
    $ledger = is_file($ledgerPath) ? (json_decode((string)file_get_contents($ledgerPath), true) ?: []) : [];
    $posted = 0;
    foreach ($posts as $post) {
        $id = (string)($post['id'] ?? $post['slug']);
        if (($ledger[$id]['status'] ?? null) === 'posted') continue;
        $url = $site . '/blog/' . rawurlencode((string)$post['slug']) . '/';
        try { $result = x_publish_blog($post, $url); $ledger[$id] = ['status'=>'posted','post_id'=>$result['data']['id'] ?? null,'at'=>time()]; $posted++; }
        catch (Throwable $e) { $ledger[$id] = ['status'=>'failed','error'=>$e->getMessage(),'at'=>time()]; error_log('X scheduled post failed for ' . $id . ': ' . $e->getMessage()); }
    }
    file_put_contents($ledgerPath, json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return ['posted'=>$posted, 'skipped'=>count($posts)-$posted];
}
