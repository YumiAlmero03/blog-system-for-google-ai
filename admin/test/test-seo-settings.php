<?php
/**
 * Checks SEO validation, role permissions, metadata precedence, tracking tags, and public fields.
 *
 * Uses temporary settings/sessions, submits valid and invalid updates, and inspects generated head
 * markup.
 *
 * Run from www: php admin/test/test-seo-settings.php
 * A successful run prints a pass message; failed assertions exit with an error.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dir = sys_get_temp_dir() . '/seo-settings-' . bin2hex(random_bytes(6)); mkdir($dir,0700);
putenv('APP_STORAGE_DIR=' . $dir); putenv('DB_TYPE=sqlite'); putenv('SITE_BASE_URL'); ini_set('session.save_path',$dir);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/public-head.php';
function seo_check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function seo_reject(array $input,string $class): void {
    try { seo_settings_save($input); } catch (Throwable $e) { seo_check($e instanceof $class,'Wrong validation exception'); return; }
    throw new RuntimeException('Invalid update accepted');
}
try {
    $_SESSION['user']=['role'=>'super_user'];
    seo_check((seo_settings()['ahrefs_site_verification'] ?? null)==='', 'Unconfigured Ahrefs verification is empty');
    seo_check(!str_contains(public_head_html(),'ahrefs-site-verification'), 'Unconfigured Ahrefs tag is omitted');
    // Environment files may configure an origin; use its effective value in that case.
    $url=site_base_url();
    $ahrefsToken='ahrefs&"token';
    $settings=seo_settings_save(['website_name'=>'Test & Site','website_url'=>$url,'google_analytics_id'=>'G-ABC1234567','google_tag_id'=>'GTM-WNT87BPK','google_search_console_verification'=>'verify_token-123','ahrefs_site_verification'=>'  ' . $ahrefsToken . '  ','default_seo_title'=>'Global title','default_meta_description'=>'Global description','default_og_image'=>'/uploads/blogs/test.webp']);
    seo_check(blog_website_title()==='Test & Site','Existing website_title reused');
    seo_check($settings['website_url']===$url.'/','Existing URL resolver used');
    seo_check($settings['default_og_image']===$url.'/uploads/blogs/test.webp','Absolute OG image');
    seo_check($settings['google_tag_id']==='GTM-WNT87BPK','Google Tag ID saved');
    seo_check($settings['ahrefs_site_verification']===$ahrefsToken && blog_setting_get('ahrefs_site_verification')===$ahrefsToken,'Ahrefs token trimmed and saved');
    blog_setting_set('unrelated_private_setting','must-not-leak');
    seo_check(array_keys(seo_settings())===array_keys(SEO_SETTING_KEYS),'Public allowlist');
    unset($GLOBALS['seo_tracking_rendered']); $html=public_head_html();
    seo_check(str_contains($html,'<title>Global title</title>') && str_contains($html,'content="Global description"'),'Global defaults');
    seo_check(str_contains($html,'content="Test &amp; Site"') && str_contains($html,'content="verify_token-123"'),'Escaped site name and verification');
    seo_check(str_contains($html,'<meta name="google-site-verification" content="verify_token-123">') && str_contains($html,'<meta name="ahrefs-site-verification" content="ahrefs&amp;&quot;token">'),'Independent Google and escaped Ahrefs verification tags');
    seo_check(substr_count($html.public_head_html(),'name="ahrefs-site-verification"')===1,'Ahrefs verification once per request');
    seo_check(substr_count($html.public_head_html(),'googletagmanager.com/gtag/js')===1,'Analytics once per request');
    seo_check(substr_count($html.public_head_html(),'googletagmanager.com/gtm.js')===1 && str_contains($html,'"GTM-WNT87BPK"'),'Google Tag rendered once per request');
    $page=public_head_html(['title'=>'Specific blog title','description'=>'Specific description','image'=>'/uploads/blogs/specific.webp']);
    seo_check(str_contains($page,'Specific blog title') && str_contains($page,'Specific description') && !str_contains($page,'Global title'),'Page overrides');
    foreach ([['google_analytics_id'=>'<script>'],['google_analytics_id'=>'UA-123'],['google_analytics_id'=>'G-ABC'],['google_tag_id'=>'<script>'],['google_tag_id'=>'BAD-123'],['google_tag_id'=>'gtm-lower'],['website_url'=>'javascript:alert(1)'],['website_url'=>'https://example.test/path'],['default_og_image'=>'javascript:alert(1)'],['google_search_console_verification'=>'<meta name="x">'],['default_meta_description'=>['bad']],['jwt_secret'=>'leak']] as $bad) seo_reject($bad,InvalidArgumentException::class);
    seo_check(seo_settings()['google_analytics_id']==='G-ABC1234567' && seo_settings()['google_tag_id']==='GTM-WNT87BPK','Invalid updates leave settings intact');
    foreach (['<meta name="ahrefs-site-verification">',"token\nmore",['token']] as $bad) seo_reject(['ahrefs_site_verification'=>$bad],InvalidArgumentException::class);
    $_SESSION['user']=['role'=>'editor']; seo_reject(['ahrefs_site_verification'=>'editor-update'],DomainException::class);
    seo_check(seo_settings()['ahrefs_site_verification']===$ahrefsToken,'Invalid and unauthorized Ahrefs updates leave the token intact');
    $_SESSION['user']=['role'=>'admin']; seo_settings_save(['ahrefs_site_verification'=>'']);
    seo_check(seo_settings()['ahrefs_site_verification']==='' && seo_settings()['google_search_console_verification']==='verify_token-123','Admin clears Ahrefs without affecting Search Console');
    seo_settings_save(['google_analytics_id'=>'','google_tag_id'=>'','google_search_console_verification'=>'']); unset($GLOBALS['seo_tracking_rendered']);
    $empty=public_head_html(); seo_check(!str_contains($empty,'gtag') && !str_contains($empty,'gtm.js') && !str_contains($empty,'google-site-verification') && !str_contains($empty,'ahrefs-site-verification'),'Empty tracking and verification values omitted');
    seo_check(str_contains(public_head_html(['fallback_image'=>'/uploads/blogs/fallback.webp']),'test.webp'),'Global OG precedes fallback');
    seo_settings_save(['default_og_image'=>'']);
    seo_check(str_contains(public_head_html(['fallback_image'=>'/uploads/blogs/fallback.webp']),'fallback.webp'),'Existing image fallback');
    $_SESSION['user']=['role'=>'editor']; seo_reject(['website_name'=>'Forbidden'],DomainException::class);
    $_SESSION['user']=['role'=>'admin']; seo_settings_save(['website_name'=>'Admin update']);
    seo_check(seo_settings()['website_name']==='Admin update','Admin access');
    $count=(int)blogs_pdo()->query("SELECT COUNT(*) FROM app_settings WHERE setting_key='website_name'")->fetchColumn();
    seo_check($count===0,'No duplicate website name field');
    echo "PASS: reused settings, public allowlist, validation, admin/editor permissions, metadata precedence, OG URLs, tracking tags, Ahrefs verification, and cache invalidation.\n";
} finally {
    session_write_close(); foreach (glob($dir.'/*') ?: [] as $file) if (is_file($file)) unlink($file); rmdir($dir);
}
