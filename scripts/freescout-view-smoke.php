<?php

// Compiles every module Blade view with FreeScout's own Blade compiler and parses the
// generated PHP, so a template error fails CI instead of surfacing on a live admin page.
// It does not render the views (that needs a booted application and a database).

if (!isset($argv[1])) {
    fwrite(STDERR, "Usage: php scripts/freescout-view-smoke.php /path/to/freescout [/path/to/McpServer]\n");
    exit(2);
}

$freeScoutRoot = realpath($argv[1]);
if (false === $freeScoutRoot || !is_file($freeScoutRoot.'/vendor/autoload.php')) {
    fwrite(STDERR, "The supplied directory is not a Composer-installed FreeScout checkout.\n");
    exit(2);
}
require $freeScoutRoot.'/vendor/autoload.php';

$moduleRoot = isset($argv[2]) ? realpath($argv[2]) : dirname(__DIR__);
$viewsDir = false === $moduleRoot ? false : realpath($moduleRoot.'/Resources/views');
if (false === $viewsDir) {
    fwrite(STDERR, "Cannot find the module's Resources/views directory.\n");
    exit(2);
}

// The check is only meaningful if the parser really rejects invalid PHP.
try {
    token_get_all('<?php echo (;', TOKEN_PARSE);
    fwrite(STDERR, "View smoke self-check failed: the PHP parser accepted invalid code.\n");
    exit(1);
} catch (\ParseError $e) {
    // expected
}

$files = new \Illuminate\Filesystem\Filesystem();
$compiler = new \Illuminate\View\Compilers\BladeCompiler($files, sys_get_temp_dir());

$count = 0;
$failed = false;
$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($viewsDir, \FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (substr($file->getFilename(), -10) !== '.blade.php') {
        continue;
    }

    $relative = substr($file->getPathname(), strlen($viewsDir) + 1);
    try {
        $php = $compiler->compileString((string) file_get_contents($file->getPathname()));
        token_get_all($php, TOKEN_PARSE);
        $count++;
    } catch (\Throwable $e) {
        fwrite(STDERR, 'View '.$relative.' does not compile: '.get_class($e).': '.$e->getMessage()."\n");
        $failed = true;
    }
}

if ($failed || $count < 1) {
    fwrite(STDERR, $count < 1 ? "No Blade views were found to check.\n" : "View smoke test failed.\n");
    exit(1);
}

fwrite(STDOUT, 'All '.$count." module Blade views compile and parse with FreeScout's Blade compiler.\n");
