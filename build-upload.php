<?php

// Makes builds/bingwa-pap-website.zip: everything cPanel needs, with no passwords, practice data or test tools.
// It has no top folder, so it can be extracted right in the folder of the address.
$from = __DIR__.'/platform';
$work = sys_get_temp_dir().'/bingwa-upload-'.bin2hex(random_bytes(4));
$zipFile = __DIR__.'/builds/bingwa-pap-website.zip';

$copy = function (string $path) use ($from, $work) {
    is_dir(dirname("$work/$path")) || mkdir(dirname("$work/$path"), 0755, true);
    copy("$from/$path", "$work/$path") || exit("Could not copy $path\n");
};
$tree = fn (string $dir) => new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

// The site writes public/.htaccess itself. Were it in the zip, every update would wipe out the PHP version that cPanel keeps there.
foreach (['app', 'bootstrap', 'config', 'database/migrations', 'public', 'resources', 'routes'] as $folder) {
    foreach ($tree("$from/$folder") as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($from) + 1));
        if ($file->isFile() && ! str_starts_with($path, 'bootstrap/cache/') && ! in_array($path, ['public/hot', 'public/.htaccess'], true)) {
            $copy($path);
        }
    }
}
foreach (['artisan', 'index.php', 'composer.json', 'composer.lock', '.env.production.example'] as $file) {
    $copy($file);
}
$empty = ['bootstrap/cache', 'storage/app/private', 'storage/app/backups', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'];
foreach ($empty as $folder) {
    is_dir("$work/$folder") || mkdir("$work/$folder", 0755, true);
    file_put_contents("$work/$folder/.gitignore", "*\n!.gitignore\n");
}

echo "Installing the libraries for the live site...\n";
$composer = is_file('C:/php84/composer.phar') ? 'C:/php84/composer.phar' : 'composer.phar';
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($composer).' install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir='.escapeshellarg($work), $code);
$code === 0 || exit("Composer failed, so no file was made.\n");

echo "Packing...\n";
@unlink($zipFile);
$zip = new ZipArchive;
$zip->open($zipFile, ZipArchive::CREATE) === true || exit("Could not create the zip.\n");
$count = 0;
foreach ($tree($work) as $file) {
    if ($file->isFile()) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($work) + 1));
        $zip->addFile($file->getPathname(), $path);
        $zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100644 << 16);
        $count++;
    }
}
// Extracted last, so the site sees the new version only when all of it is there. See bootstrap/preflight.php.
$zip->addFromString('bootstrap/version.txt', gmdate('Y-m-d H:i:s').' '.bin2hex(random_bytes(4)));
$zip->setExternalAttributesName('bootstrap/version.txt', ZipArchive::OPSYS_UNIX, 0100644 << 16);
$count++;
$zip->close() || exit("Could not finish the zip.\n");

foreach ($tree($work) as $file) {
    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
}
@rmdir($work);
printf("Done: %d files, %.1f MB\n%s\n", $count, filesize($zipFile) / 1048576, $zipFile);
