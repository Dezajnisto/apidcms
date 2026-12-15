<?php
/**
 * Core\Media — image presets (derivatives) for files in storage/uploads.
 *
 * The original file is never modified or replaced: it stays in
 * storage/uploads/<path> and keeps being the fallback source. For every
 * configured preset the class writes a lighter copy to
 * storage/uploads/<derived>/<preset>/<path>.<format> (WebP by default).
 *
 * Two entry points:
 *   - imgTag($src, $opts)  — Twig `img()` helper: <picture> with a WebP
 *     source (srcset + sizes) and the original as <img> fallback. Without
 *     presets enabled it degrades to a plain <img> with loading/decoding
 *     and width/height attributes.
 *   - ensure($rel, $preset) — generates a derivative on demand (lazily when
 *     a page is rendered, or right after an upload in the file manager).
 *
 * Everything is opt-in: `images.enabled` is false in the core config until
 * the site turns it on in config/front.php (see docs). No derived files are
 * written while it is off.
 *
 * Engine: Imagick when available (keeps alpha, respects EXIF orientation),
 * pure GD as a fallback. Failures never break a page: a missing derivative
 * simply drops that candidate from srcset.
 */

namespace Core;

class Media
{
    /** @var array */
    private $cfg;

    /** @var array<string, array|false> getimagesize() cache per request */
    private $infoCache = [];

    /** @var bool|null Imagick availability, detected lazily */
    private $hasImagick = null;

    /**
     * @param array $config full site config (merged core + project), the
     *                      `images` section is used.
     */
    public function __construct(array $config)
    {
        $images = (isset($config['images']) && is_array($config['images'])) ? $config['images'] : [];
        $this->cfg = array_replace_recursive([
            'enabled'  => false,
            'format'   => 'webp',
            'quality'  => 80,
            'derived'  => '_derived',
            'presets'  => [
                'thumb' => ['width' => 240, 'quality' => 76],
                'card'  => ['width' => 480, 'quality' => 78],
                'half'  => ['width' => 800, 'quality' => 80],
                'full'  => ['width' => 1600, 'quality' => 82],
            ],
        ], $images);
    }

    // ---------------------------------------------------------------- config

    public function isEnabled(): bool
    {
        return !empty($this->cfg['enabled']);
    }

    /** Normalised presets: name => [width, height, quality, format]. */
    public function presets(): array
    {
        $out = [];
        $defaultFormat = strtolower((string) ($this->cfg['format'] ?? 'webp'));
        $defaultQuality = (int) ($this->cfg['quality'] ?? 80);
        foreach ((array) ($this->cfg['presets'] ?? []) as $name => $p) {
            if (!is_array($p) || !preg_match('/^[a-z0-9_-]+$/i', (string) $name)) {
                continue;
            }
            $width = isset($p['width']) ? (int) $p['width'] : 0;
            if ($width <= 0) {
                continue;
            }
            $format = strtolower((string) ($p['format'] ?? $defaultFormat));
            if (!in_array($format, ['webp', 'jpg', 'jpeg', 'png', 'avif'], true)) {
                $format = 'webp';
            }
            $out[(string) $name] = [
                'width'   => $width,
                'height'  => isset($p['height']) ? (int) $p['height'] : 0,
                'quality' => isset($p['quality']) ? (int) $p['quality'] : $defaultQuality,
                'format'  => $format === 'jpg' ? 'jpeg' : $format,
            ];
        }
        // Smallest first: srcset must be ordered by width ascending.
        uasort($out, function ($a, $b) {
            return $a['width'] <=> $b['width'];
        });
        return $out;
    }

    public function derivedDir(): string
    {
        $dir = preg_replace('/[^a-z0-9_-]/i', '', (string) ($this->cfg['derived'] ?? '_derived'));
        return $dir !== '' ? $dir : '_derived';
    }

    /** MIME type reported in <source type="...">. */
    public function mimeFor(string $format): string
    {
        switch ($format) {
            case 'webp':
                return 'image/webp';
            case 'avif':
                return 'image/avif';
            case 'png':
                return 'image/png';
            default:
                return 'image/jpeg';
        }
    }

    // ----------------------------------------------------------------- paths

    /**
     * "/storage/uploads/articles/a/cover.jpg" → "articles/a/cover.jpg".
     * Returns null for anything outside uploads, for the derived folder and
     * for path traversal attempts.
     */
    public function relFromSrc(string $src): ?string
    {
        $src = trim($src);
        if ($src === '') {
            return null;
        }
        $path = parse_url($src, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        $prefix = '/storage/uploads/';
        if (strpos($path, $prefix) !== 0) {
            return null;
        }
        $rel = ltrim(substr($path, strlen($prefix)), '/');
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, $this->derivedDir() . '/') === 0) {
            return null;
        }
        return $rel;
    }

    public function absFromRel(string $rel): string
    {
        return STORAGE_PATH . '/uploads/' . $rel;
    }

    public function derivedRel(string $rel, string $preset): string
    {
        $p = $this->presets()[$preset] ?? null;
        $ext = pathinfo($rel, PATHINFO_EXTENSION);
        $base = substr($rel, 0, strlen($rel) - strlen($ext) - 1);
        $fmt = $p ? $p['format'] : 'webp';
        // file name gets a short preset suffix too, so two presets with
        // different formats never collide inside one folder
        return $this->derivedDir() . '/' . $preset . '/' . $base . '.' . ($fmt === 'jpeg' ? 'jpg' : $fmt);
    }

    public function derivedUrl(string $rel, string $preset): string
    {
        return '/storage/uploads/' . $this->derivedRel($rel, $preset);
    }

    // -------------------------------------------------------------- metadata

    /**
     * Original image dimensions + mime (cached per request).
     * @return array{width:int,height:int,mime:string,type:int}|null
     */
    public function imageInfo(string $abs): ?array
    {
        if (isset($this->infoCache[$abs])) {
            return $this->infoCache[$abs] ?: null;
        }
        $info = @getimagesize($abs);
        if (!$info || empty($info[0]) || empty($info[1])) {
            $this->infoCache[$abs] = false;
            return null;
        }
        $this->infoCache[$abs] = [
            'width'  => (int) $info[0],
            'height' => (int) $info[1],
            'mime'   => (string) $info['mime'],
            'type'   => (int) $info[2],
        ];
        return $this->infoCache[$abs];
    }

    private function isRaster(string $rel): bool
    {
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
    }

    // ------------------------------------------------------------- generation

    /**
     * Make sure a derivative exists and is not older than the original.
     *
     * @return array{url:string,path:string,width:int,height:int,format:string,mime:string}|null
     */
    public function ensure(string $rel, string $preset): ?array
    {
        if (!$this->isEnabled() || !$this->isRaster($rel)) {
            return null;
        }
        $presets = $this->presets();
        if (!isset($presets[$preset])) {
            return null;
        }
        $p = $presets[$preset];
        $abs = $this->absFromRel($rel);
        if (!is_file($abs)) {
            return null;
        }
        $info = $this->imageInfo($abs);
        if (!$info) {
            return null;
        }
        // Never upscale: a 300px original gets no 480px derivative.
        if ($info['width'] < $p['width']) {
            return null;
        }

        $dstRel = $this->derivedRel($rel, $preset);
        $dst = $this->absFromRel($dstRel);

        $targetW = $p['width'];
        $targetH = (int) round($info['height'] * ($targetW / $info['width']));
        if ($p['height'] > 0) {
            $targetH = $p['height'];
        }

        if (!is_file($dst) || filemtime($dst) < filemtime($abs)) {
            if (!$this->generate($abs, $dst, $p, $info)) {
                return null;
            }
        }

        return [
            'url'    => '/storage/uploads/' . $dstRel,
            'path'   => $dst,
            'width'  => $targetW,
            'height' => $targetH,
            'format' => $p['format'],
            'mime'   => $this->mimeFor($p['format']),
        ];
    }

    /** Generate every configured preset for one uploaded file. */
    public function generateAll(string $rel): array
    {
        $made = [];
        if (!$this->isEnabled() || !$this->isRaster($rel) || !is_file($this->absFromRel($rel))) {
            return $made;
        }
        foreach (array_keys($this->presets()) as $name) {
            $r = $this->ensure($rel, $name);
            if ($r) {
                $made[$name] = $r['url'];
            }
        }
        return $made;
    }

    /**
     * Delete all derivatives of one original (used when the original is
     * deleted or renamed in the file manager).
     */
    public function removeDerived(string $rel): void
    {
        foreach (array_keys($this->presets()) as $name) {
            $file = $this->absFromRel($this->derivedRel($rel, $name));
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    public function renameDerived(string $oldRel, string $newRel): void
    {
        foreach (array_keys($this->presets()) as $name) {
            $from = $this->absFromRel($this->derivedRel($oldRel, $name));
            $to = $this->absFromRel($this->derivedRel($newRel, $name));
            if (is_file($from)) {
                $dir = dirname($to);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                @rename($from, $to);
            }
        }
    }

    /** Recursively delete the derived folder of a deleted directory. */
    public function removeDerivedDir(string $relDir): void
    {
        $relDir = trim($relDir, '/');
        if ($relDir === '') {
            return;
        }
        foreach (array_keys($this->presets()) as $name) {
            $dir = STORAGE_PATH . '/uploads/' . $this->derivedDir() . '/' . $name . '/' . $relDir;
            if (is_dir($dir)) {
                $this->rrmdir($dir);
            }
        }
    }

    public function renameDerivedDir(string $oldRelDir, string $newRelDir): void
    {
        $oldRelDir = trim($oldRelDir, '/');
        $newRelDir = trim($newRelDir, '/');
        if ($oldRelDir === '' || $newRelDir === '') {
            return;
        }
        foreach (array_keys($this->presets()) as $name) {
            $from = STORAGE_PATH . '/uploads/' . $this->derivedDir() . '/' . $name . '/' . $oldRelDir;
            $to = STORAGE_PATH . '/uploads/' . $this->derivedDir() . '/' . $name . '/' . $newRelDir;
            if (is_dir($from)) {
                $parent = dirname($to);
                if (!is_dir($parent)) {
                    @mkdir($parent, 0755, true);
                }
                @rename($from, $to);
            }
        }
    }

    /**
     * Walk storage/uploads and (re)build every preset for every raster
     * image. Used by the admin button and the CLI tool.
     *
     * @return array{originals:int,generated:int,skipped:int,failed:int,presets:array}
     */
    public function rebuildAll(bool $force = false): array
    {
        $stats = ['originals' => 0, 'generated' => 0, 'skipped' => 0, 'failed' => 0, 'presets' => array_keys($this->presets())];
        if (!$this->isEnabled()) {
            return $stats;
        }
        $root = STORAGE_PATH . '/uploads';
        if (!is_dir($root)) {
            return $stats;
        }
        $derivedDir = $this->derivedDir();
        $presets = $this->presets();
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function ($current, $key, $iterator) use ($root, $derivedDir) {
                    if ($current->isDir()) {
                        $rel = substr($current->getPathname(), strlen($root) + 1);
                        // skip the derived folder itself and its subtrees
                        return $rel !== $derivedDir && strpos($rel, $derivedDir . '/') !== 0;
                    }
                    return true;
                }
            )
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (!$this->isRaster($rel)) {
                continue;
            }
            $stats['originals']++;
            foreach ($presets as $name => $p) {
                if ($force) {
                    $dst = $this->absFromRel($this->derivedRel($rel, $name));
                    if (is_file($dst)) {
                        @unlink($dst);
                    }
                }
                $before = is_file($this->absFromRel($this->derivedRel($rel, $name)));
                $res = $this->ensure($rel, $name);
                if ($res === null) {
                    // too small for this preset (no upscale) or failed
                    if ($this->imageInfo($file->getPathname()) && $this->imageInfo($file->getPathname())['width'] >= $p['width']) {
                        $stats['failed']++;
                    } else {
                        $stats['skipped']++;
                    }
                    continue;
                }
                if (!$before || $force) {
                    $stats['generated']++;
                }
            }
        }
        return $stats;
    }

    // ------------------------------------------------------------- processing

    private function hasImagick(): bool
    {
        if ($this->hasImagick === null) {
            $this->hasImagick = class_exists('\\Imagick');
        }
        return $this->hasImagick;
    }

    /**
     * Write one derivative. Always writes to a temp file first and renames,
     * so a concurrent request never reads a half-written image.
     */
    private function generate(string $src, string $dst, array $p, array $info): bool
    {
        $dir = dirname($dst);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        $tmp = $dst . '.tmp' . bin2hex(random_bytes(4));
        $ok = false;
        try {
            if ($this->hasImagick()) {
                $ok = $this->generateImagick($src, $tmp, $p);
            }
            if (!$ok) {
                $ok = $this->generateGd($src, $tmp, $p, $info);
            }
        } catch (\Throwable $e) {
            $ok = false;
        }
        if ($ok && is_file($tmp) && filesize($tmp) > 0) {
            @chmod($tmp, 0644);
            if (!@rename($tmp, $dst)) {
                @unlink($tmp);
                return false;
            }
            $this->infoCache = []; // dimensions of derivatives are recomputed on demand
            return true;
        }
        if (is_file($tmp)) {
            @unlink($tmp);
        }
        return false;
    }

    private function generateImagick(string $src, string $dst, array $p): bool
    {
        $im = new \Imagick($src);
        // Respect EXIF orientation before resizing (phone photos).
        if (method_exists($im, 'autoOrient')) {
            $im->autoOrient();
        } elseif (method_exists($im, 'autoOrientImage')) {
            $im->autoOrientImage();
        }
        $w = $p['width'];
        if ($p['height'] > 0) {
            // exact box: scale to cover, then centre crop
            $im->cropThumbnailImage($w, $p['height']);
        } elseif ($im->getImageWidth() > $w) {
            $im->resizeImage($w, 0, \Imagick::FILTER_LANCZOS, 1, false);
        }
        $im->stripImage();
        $fmt = strtoupper($p['format']);
        $im->setImageFormat($fmt);
        $im->setImageCompressionQuality($p['quality']);
        if ($p['format'] === 'webp') {
            $im->setOption('webp:method', '4');
        }
        $im->writeImage($dst);
        $im->clear();
        $im->destroy();
        return true;
    }

    private function generateGd(string $src, string $dst, array $p, array $info): bool
    {
        if (!extension_loaded('gd')) {
            return false;
        }
        $type = $info['type'];
        switch ($type) {
            case IMAGETYPE_JPEG:
                $im = @imagecreatefromjpeg($src);
                break;
            case IMAGETYPE_PNG:
                $im = @imagecreatefrompng($src);
                break;
            case IMAGETYPE_GIF:
                $im = @imagecreatefromgif($src);
                break;
            case IMAGETYPE_WEBP:
                $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false;
                break;
            default:
                $im = false;
        }
        if (!$im) {
            return false;
        }
        $ow = imagesx($im);
        $oh = imagesy($im);
        $tw = $p['width'];
        $th = $p['height'] > 0 ? $p['height'] : (int) round($oh * ($tw / $ow));

        $canvas = imagecreatetruecolor($tw, $th);
        // keep alpha for png/webp/gif sources
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $tw, $th, $transparent);

        if ($p['height'] > 0) {
            // cover + centre crop
            $scale = max($tw / $ow, $th / $oh);
            $sw = (int) round($ow * $scale);
            $sh = (int) round($oh * $scale);
            $dx = (int) round(($tw - $sw) / 2);
            $dy = (int) round(($th - $sh) / 2);
            imagecopyresampled($canvas, $im, $dx, $dy, 0, 0, $sw, $sh, $ow, $oh);
        } else {
            imagecopyresampled($canvas, $im, 0, 0, 0, 0, $tw, $th, $ow, $oh);
        }

        $fmt = $p['format'];
        $q = $p['quality'];
        switch ($fmt) {
            case 'webp':
                $ok = function_exists('imagewebp') && imagewebp($canvas, $dst, $q);
                break;
            case 'avif':
                $ok = function_exists('imageavif') && imageavif($canvas, $dst, $q);
                break;
            case 'png':
                $ok = imagepng($canvas, $dst, max(0, min(9, (int) round((100 - $q) / 10))));
                break;
            default:
                // JPEG has no alpha: flatten onto white
                $flat = imagecreatetruecolor($tw, $th);
                imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
                imagecopy($flat, $canvas, 0, 0, 0, 0, $tw, $th);
                $ok = imagejpeg($flat, $dst, $q);
                imagedestroy($flat);
        }
        imagedestroy($canvas);
        imagedestroy($im);
        return (bool) $ok;
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            if (is_dir($p)) {
                $this->rrmdir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------ Twig helper

    /**
     * URL of the best derivative for one preset (or the original when the
     * preset is not available). Handy for JSON-LD / og:image / src attributes.
     */
    public function url(string $src, string $preset = ''): string
    {
        if ($preset === '' || !$this->isEnabled()) {
            return $src;
        }
        $rel = $this->relFromSrc($src);
        if ($rel === null) {
            return $src;
        }
        $res = $this->ensure($rel, $preset);
        return $res ? $res['url'] : $src;
    }

    /**
     * Build the <picture> (or plain <img>) tag.
     *
     * Options:
     *   alt, class, id, title, sizes (default "100vw"),
     *   loading ("lazy" default; "eager" forces immediate load),
     *   priority (true → loading=eager + fetchpriority=high),
     *   decoding (default "async"), fetchpriority,
     *   width, height (override the intrinsic size attributes),
     *   picture_class (class for the <picture> wrapper).
     */
    public function imgTag(string $src, array $opts = []): string
    {
        $alt = (string) ($opts['alt'] ?? '');
        $class = (string) ($opts['class'] ?? '');
        $sizes = (string) ($opts['sizes'] ?? '100vw');
        $loading = (string) ($opts['loading'] ?? 'lazy');
        if (!empty($opts['priority'])) {
            $opts['loading'] = 'eager';
            if (empty($opts['fetchpriority'])) {
                $opts['fetchpriority'] = 'high';
            }
        } else {
            $opts['loading'] = $loading;
        }
        $decoding = (string) ($opts['decoding'] ?? 'async');

        $rel = $this->relFromSrc($src);
        $info = null;
        if ($rel !== null) {
            $abs = $this->absFromRel($rel);
            if (is_file($abs)) {
                $info = $this->imageInfo($abs);
            }
        }

        // Collect candidates: one per preset that is not wider than the original.
        $candidates = [];
        $sourceType = null;
        if ($rel !== null && $info && $this->isEnabled()) {
            foreach ($this->presets() as $name => $p) {
                $res = $this->ensure($rel, $name);
                if ($res) {
                    $candidates[] = $res['url'] . ' ' . $res['width'] . 'w';
                    if ($sourceType === null) {
                        $sourceType = $res['mime'];
                    } elseif ($sourceType !== $res['mime']) {
                        // mixed formats inside one <source> are not allowed
                        $sourceType = '__mixed__';
                    }
                }
            }
        }

        $imgAttrs = ['src' => $src, 'alt' => $alt];
        if ($info && empty($opts['width'])) {
            $imgAttrs['width'] = $info['width'];
        }
        if ($info && empty($opts['height'])) {
            $imgAttrs['height'] = $info['height'];
        }
        foreach (['width', 'height', 'loading', 'decoding', 'fetchpriority', 'id', 'title'] as $k) {
            if (!empty($opts[$k])) {
                $imgAttrs[$k] = (string) $opts[$k];
            }
        }
        if ($class !== '') {
            $imgAttrs['class'] = $class;
        }

        $imgHtml = '<img' . $this->attrs($imgAttrs) . '>';

        if (!$candidates || $sourceType === '__mixed__' || $sourceType === null) {
            return $imgHtml;
        }

        $pictureAttrs = '';
        if (!empty($opts['picture_class'])) {
            $pictureAttrs = ' class="' . $this->e((string) $opts['picture_class']) . '"';
        }
        return '<picture' . $pictureAttrs . '>'
            . '<source type="' . $this->e($sourceType) . '" srcset="' . $this->e(implode(', ', $candidates)) . '"'
            . ($sizes !== '' ? ' sizes="' . $this->e($sizes) . '"' : '') . '>'
            . $imgHtml
            . '</picture>';
    }

    private function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $k => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $out .= ' ' . $k . '="' . $this->e((string) $v) . '"';
        }
        return $out;
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
