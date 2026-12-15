<?php
/**
 * core/config/front.php — default frontend configuration
 *
 * Project overrides go in PROJECT_ROOT/config/front.php
 * and are merged on top of these defaults.
 */

return [
    'database' => [
        'path'      => STORAGE_PATH . '/database/',
        'file'      => 'cms.db',
        'full_path' => STORAGE_PATH . '/database/cms.db',
    ],
    'paths' => [
        'root'        => PROJECT_ROOT,
        'front_views' => CORE_PATH . '/views/front',
        'public'      => PUBLIC_PATH,
        'storage'     => STORAGE_PATH,
        'themes'      => THEMES_PATH,
    ],
    'twig' => [
        'cache'      => STORAGE_PATH . '/cache/twig',
        'auto_reload' => true,
    ],
    'theme' => [
        'active' => 'default',
    ],

    // Image presets (media derivatives). Opt-in: `enabled` is false in core so
    // existing sites keep serving originals only. Turn it on per site in
    // config/front.php (and config/admin.php is not needed - admin reads the
    // same `load_config('front')` shape through Media). Originals are never
    // touched; derivatives go to storage/uploads/{derived}/{preset}/... .
    'images' => [
        'enabled' => false,
        'format'  => 'webp',
        'quality' => 80,
        'derived' => '_derived',
        'presets' => [
            'thumb' => ['width' => 240,  'quality' => 76],
            'card'  => ['width' => 480,  'quality' => 78],
            'half'  => ['width' => 800,  'quality' => 80],
            'full'  => ['width' => 1600, 'quality' => 82],
        ],
    ],

];
