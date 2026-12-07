<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80300 || !class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Building requires PHP 8.3+ and ext-zip.\n");
    exit(1);
}

$root = dirname(__DIR__);
$build = $root . '/build';
if (!is_dir($build) && !mkdir($build, 0755, true)) {
    throw new RuntimeException('Cannot create build directory.');
}

// The plugin header is the single source of the version number.
$header = (string) file_get_contents($root . '/backlane.php');
if (!preg_match('/^ \* Version:\s*([0-9A-Za-z.+-]+)\s*$/m', $header, $match)) {
    throw new RuntimeException('Cannot read the plugin version.');
}

$target = $build . '/backlane-' . $match[1] . '.zip';
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot open archive.');
}

$files = ['backlane.php', 'autoload.php', 'functions.php', 'LICENSE', 'README.md'];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
sort($files);
foreach ($files as $file) {
    if (!$zip->addFile($root . '/' . $file, 'backlane/' . $file)) {
        throw new RuntimeException('Cannot add file: ' . $file);
    }
    // Fixed timestamps keep builds reproducible.
    $zip->setMtimeName('backlane/' . $file, 946684800);
}
if (!$zip->close()) {
    throw new RuntimeException('Cannot finish archive.');
}

echo $target . "\n";
