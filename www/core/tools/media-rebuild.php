<?php
/**
 * CLI: rebuild image presets for every raster image in storage/uploads.
 *
 * Originals are never modified. Only the configured presets are written
 * (storage/uploads/_derived/<preset>/...). Requires images.enabled = true in
 * the site config.
 *
 * Usage (run as the web user so the files stay writable for PHP):
 *   php www/core/tools/media-rebuild.php             # build missing / stale
 *   php www/core/tools/media-rebuild.php --force     # re-encode everything
 *   sudo -u www-data php www/core/tools/media-rebuild.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$coreDir = dirname(__DIR__);            // www/core
$projectRoot = dirname(__DIR__, 3);     // <project>

if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', $projectRoot);
}
define('CORE_PATH', $coreDir);
define('ROOT_PATH', PROJECT_ROOT);
define('STORAGE_PATH', PROJECT_ROOT . '/storage');
define('CONFIG_PATH', PROJECT_ROOT . '/config');
define('THEMES_PATH', PROJECT_ROOT . '/themes');
define('PLUGINS_PATH', PROJECT_ROOT . '/plugins');
define('PUBLIC_PATH', PROJECT_ROOT . '/www');

require CORE_PATH . '/vendor/autoload.php';

spl_autoload_register(function ($class) {
    if (strpos($class, 'Core\\') === 0) {
        $f = CORE_PATH . '/src/Core/' . str_replace('\\', '/', substr($class, 5)) . '.php';
        if (is_file($f)) {
            require_once $f;
            return;
        }
    }
});

// Same merge as bootstrap: core defaults overlaid with the project config.
$coreCfg = require CORE_PATH . '/config/front.php';
$projCfgPath = CONFIG_PATH . '/front.php';
$projCfg = is_file($projCfgPath) ? (require $projCfgPath) : [];
$config = array_replace_recursive($coreCfg, is_array($projCfg) ? $projCfg : []);

$force = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force' || $arg === '-f') {
        $force = true;
    }
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php www/core/tools/media-rebuild.php [--force]\n";
        exit(0);
    }
}

$media = new \Core\Media($config);
if (!$media->isEnabled()) {
    echo "Image presets are disabled (images.enabled = false in config/front.php). Nothing to do.\n";
    exit(0);
}

$presets = $media->presets();
echo "Presets: ";
foreach ($presets as $name => $p) {
    echo $name . '=' . $p['width'] . 'px/' . $p['format'] . ($p['height'] ? 'x' . $p['height'] : '') . '  ';
}
echo "\n";

$t0 = microtime(true);
$stats = $media->rebuildAll($force);
printf(
    "Originals: %d, generated: %d, skipped (too small): %d, failed: %d, %.1fs\n",
    $stats['originals'], $stats['generated'], $stats['skipped'], $stats['failed'], microtime(true) - $t0
);
exit($stats['failed'] > 0 ? 1 : 0);
