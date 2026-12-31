<?php

// Runs before everything else, also on an old PHP, so the syntax in this file stays simple.

function bingwa_stop($title, $lines)
{
    header('HTTP/1.1 503 Service Unavailable');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bingwa Pap</title><style>'
        .'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#050C08;color:#ECF8F1;font:16px/1.55 Figtree,system-ui,sans-serif}'
        .'main{max-width:560px;margin:20px;padding:26px;border:1px solid #2B4839;border-radius:20px;background:#0E1C15;box-shadow:0 0 60px -20px #2BF29A}'
        .'h1{margin:0 0 6px;font-size:24px}p,li{color:#B9CFC4}li{margin:10px 0}ul{padding-left:20px}a{color:#45E8A2;font-weight:600}</style></head><body><main><h1>'
        .htmlspecialchars($title).'</h1><ul>';
    foreach ($lines as $line) {
        echo '<li>'.htmlspecialchars($line).'</li>';
    }
    echo '</ul><p><a href="">Check again</a></p></main></body></html>';
    exit;
}

/** Puts the address rules in this folder's .htaccess, above anything that cPanel wrote there. True when they were missing. */
function bingwa_rules($folder, $name)
{
    $file = $folder.'/.htaccess';
    $old = is_file($file) ? (string) file_get_contents($file) : '';
    if (strpos($old, '# Bingwa Pap') !== false) {
        return false;
    }
    $rules = file_get_contents(__DIR__.'/web/'.$name.'.htaccess');
    if (@file_put_contents($file, $rules.($old === '' ? '' : "\n".$old), LOCK_EX) === false) {
        bingwa_stop('One file could not be made', ['The site may not write the file .htaccess in the folder '.basename($folder).'. In cPanel, open File Manager and set the permissions of that folder to 755.']);
    }

    return true;
}

$bingwa_root = dirname(__DIR__);

if (PHP_VERSION_ID < 80401) {
    bingwa_stop('This address needs PHP 8.4', [
        'It runs PHP '.PHP_VERSION.' now.',
        'In cPanel, open MultiPHP Manager, tick this address, choose PHP 8.4 and press Apply. Wait a minute, then check again.',
    ]);
}

// After a new zip was extracted, the saved copies of the old version must go. The cron job makes new ones.
// Without a settings file the site is not installed: then a saved copy, if any, is all that keeps the installer closed.
$bingwa_new = (string) @file_get_contents(__DIR__.'/version.txt');
if ($bingwa_new !== '' && $bingwa_new !== (string) @file_get_contents(__DIR__.'/cache/version.txt')) {
    $bingwa_saved = (array) glob($bingwa_root.'/storage/framework/views/*.php');
    if (is_file($bingwa_root.'/.env')) {
        $bingwa_saved[] = __DIR__.'/cache/config.php';
        $bingwa_saved[] = __DIR__.'/cache/routes-v7.php';
        $bingwa_saved[] = __DIR__.'/cache/events.php';
    }
    foreach ($bingwa_saved as $bingwa_name) {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($bingwa_name, true);
        }
        @unlink($bingwa_name);
    }
    @file_put_contents(__DIR__.'/cache/version.txt', $bingwa_new, LOCK_EX);
}

if (! is_file($bingwa_root.'/.env') && ! is_file($bingwa_root.'/bootstrap/cache/config.php')) {
    $bingwa_problems = [];
    if (! is_file($bingwa_root.'/vendor/autoload.php')) {
        $bingwa_problems[] = 'Some files are missing. Upload bingwa-pap-website.zip again and extract it in this folder.';
    }
    $bingwa_missing = [];
    foreach (['ctype', 'curl', 'dom', 'fileinfo', 'filter', 'iconv', 'intl', 'json', 'mbstring', 'openssl', 'pdo_mysql', 'session', 'tokenizer', 'xml', 'zlib'] as $bingwa_name) {
        if (! extension_loaded($bingwa_name)) {
            $bingwa_missing[] = $bingwa_name;
        }
    }
    if ($bingwa_missing) {
        $bingwa_problems[] = 'PHP is missing: '.implode(', ', $bingwa_missing).'. In cPanel, open Select PHP Version, then Extensions, and tick them. If you do not see that page, ask your host to switch them on for PHP 8.4.';
    }
    $bingwa_closed = [];
    foreach (['', 'bootstrap/cache', 'storage/app/private', 'storage/app/backups', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $bingwa_name) {
        $bingwa_folder = rtrim($bingwa_root.'/'.$bingwa_name, '/');
        if (! is_dir($bingwa_folder)) {
            @mkdir($bingwa_folder, 0755, true);
        }
        if (! is_writable($bingwa_folder)) {
            $bingwa_closed[] = $bingwa_name === '' ? basename($bingwa_root) : $bingwa_name;
        }
    }
    if ($bingwa_closed) {
        $bingwa_problems[] = 'The site may not write in: '.implode(', ', $bingwa_closed).'. In cPanel, open File Manager and set the permissions of these folders to 755.';
    }
    if ($bingwa_problems) {
        bingwa_stop('Almost there', $bingwa_problems);
    }
}
