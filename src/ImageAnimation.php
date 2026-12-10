<?php
declare(strict_types=1);
namespace ForBirds;

/** Bounded raster-only animation decoding; GD cannot read animated WebP. */
final class ImageAnimation
{
    public const MAX_FRAMES = 100;
    public const MAX_PIXELS = 10000000;

    public static function isAnimatedWebp(string $source): bool
    {
        $head = file_get_contents($source, false, null, 0, 21);
        return $head !== false && strlen($head) === 21 && substr($head, 0, 4) === 'RIFF'
            && substr($head, 8, 8) === 'WEBPVP8X' && (ord($head[20]) & 2) !== 0;
    }

    public static function frames(string $source, string $mime): int
    {
        if (!in_array($mime, ['image/gif', 'image/webp'], true)) return 1;
        $data = file_get_contents($source);
        if ($data === false) throw new \RuntimeException('Cannot read image.');
        $length = strlen($data);
        $count = 0;
        if ($mime === 'image/webp') {
            if ($length < 21 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP') self::invalid();
            // Animation is a VP8X feature. Static WebP decoding stays entirely in GD.
            if (substr($data, 12, 4) !== 'VP8X' || !(ord($data[20]) & 2)) return 1;
            $end = unpack('V', substr($data, 4, 4))[1] + 8;
            if ($end > $length || $end < 30) self::invalid();
            $chunks = 0;
            for ($at = 12; $at < $end;) {
                if ($at + 8 > $end || ++$chunks > 4096) self::invalid();
                $size = unpack('V', substr($data, $at + 4, 4))[1];
                if ($size > $end - $at - 8) self::invalid();
                if (substr($data, $at, 4) === 'ANMF') {
                    if ($size < 16) self::invalid();
                    self::bound(++$count);
                }
                $at += 8 + $size + ($size % 2);
            }
            if (!$count || $at !== $end) self::invalid();
            return $count;
        }
        if ($length < 13 || !in_array(substr($data, 0, 6), ['GIF87a', 'GIF89a'], true)) self::invalid();
        $canvas = unpack('vwidth/vheight', substr($data, 6, 4));
        $at = 13 + ((ord($data[10]) & 128) ? 3 * (1 << ((ord($data[10]) & 7) + 1)) : 0);
        while ($at < $length) {
            $marker = ord($data[$at++]);
            if ($marker === 0x3b) {
                if (!$count) self::invalid();
                return $count;
            }
            if ($marker === 0x21) {
                if ($at >= $length) self::invalid();
                $at++; // extension label, followed by length-prefixed blocks
            } elseif ($marker === 0x2c) {
                if ($at + 9 > $length) self::invalid();
                $frame = unpack('vleft/vtop/vwidth/vheight', substr($data, $at, 8));
                if (!$frame['width'] || !$frame['height'] || $frame['left'] + $frame['width'] > $canvas['width']
                    || $frame['top'] + $frame['height'] > $canvas['height']) self::invalid();
                $packed = ord($data[$at + 8]);
                $at += 9 + (($packed & 128) ? 3 * (1 << (($packed & 7) + 1)) : 0);
                $at++; // LZW minimum code size
                self::bound(++$count);
            } else self::invalid();
            do {
                if ($at >= $length) self::invalid();
                $size = ord($data[$at++]);
                $at += $size;
                if ($at > $length) self::invalid();
            } while ($size !== 0);
        }
        self::invalid();
    }

    private static function bound(int $frames): void
    {
        if ($frames > self::MAX_FRAMES) self::tooLarge();
    }

    private static function preflight(string $source, string $mime, bool $sequence): array
    {
        $frames = self::frames($source, $mime);
        $info = @getimagesize($source);
        if (!$info || ($info['mime'] ?? '') !== $mime || min($info[0], $info[1]) < 1
            || max($info[0], $info[1]) > 12000 || $info[0] * $info[1] > 40000000) self::invalid();
        $pixels = $info[0] * $info[1] * ($sequence ? $frames : 1);
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if (($sequence && $pixels > self::MAX_PIXELS)
            || ($limit > 0 && $pixels * 20 + 16 * 1024 * 1024 > $limit - memory_get_usage(true))) self::tooLarge();
        return [$frames, $info];
    }

    /** Some builds advertise WEBP but lack libwebpmux/demux animation support. */
    public static function available(): bool
    {
        static $available = null;
        if ($available !== null) return $available;
        $available = false;
        if (!class_exists(\Imagick::class) || !\Imagick::queryFormats('WEBP')) return false;
        $sequence = new \Imagick(); $decoded = new \Imagick();
        try {
            foreach (['red', 'blue'] as $color) {
                $frame = new \Imagick();
                $frame->newImage(2, 2, $color, 'webp');
                $frame->setImageDelay(10);
                $sequence->addImage($frame);
                $frame->clear();
            }
            $sequence->setFormat('webp');
            $blob = $sequence->getImagesBlob();
            if (substr($blob, 0, 4) !== 'RIFF' || strpos($blob, 'ANIM') === false) return false;
            $decoded->readImageBlob($blob);
            return $available = $decoded->getNumberImages() === 2;
        } catch (\Throwable) { return false; }
        finally { $sequence->clear(); $decoded->clear(); }
    }

    private static function limited(callable $work): mixed
    {
        if (!self::available()) {
            throw new ApiError(503, 'animation_processing_unavailable', 'Для анимированных превью включите PHP Imagick с поддержкой WebP.');
        }
        // ImageMagick allocations are outside PHP memory_limit. Do not allow disk spill or threads.
        $limits = [\Imagick::RESOURCETYPE_MEMORY => 64 * 1024 * 1024,
            \Imagick::RESOURCETYPE_MAP => 64 * 1024 * 1024, \Imagick::RESOURCETYPE_DISK => 0,
            \Imagick::RESOURCETYPE_THREAD => 1];
        // ImageMagick TIME is process-global, not a per-operation stopwatch. Lowering it
        // in a persistent PHP worker can poison later requests after its deadline.
        // Keep the operator time policy; bound work through pixels/frames and one thread.
        $previous = [];
        try {
            foreach ($limits as $type => $value) {
                $previous[$type] = \Imagick::getResourceLimit($type);
                $unlimited = $previous[$type] < 0;
                \Imagick::setResourceLimit($type, $unlimited ? $value : min($previous[$type], $value));
            }
            return $work();
        } catch (\ImagickException $e) {
            throw new ApiError(422, 'invalid_image', 'Не удалось декодировать изображение.');
        } finally {
            foreach ($previous as $type => $value) \Imagick::setResourceLimit($type, $value);
        }
    }

    /** Only used for animated WebP; GIF's first frame can be decoded by GD. */
    public static function firstFrame(string $source, string $mime): \GdImage
    {
        self::preflight($source, $mime, false);
        return self::limited(static function () use ($source): \GdImage {
            $image = new \Imagick();
            try {
                // Explicit raster coder and first scene, never a user-supplied URL/coder/path.
                $image->readImage('webp:' . $source . '[0]');
                $image->setIteratorIndex(0);
                $image->stripImage();
                $image->setImageFormat('png');
                $decoded = @imagecreatefromstring($image->getImageBlob());
                if (!$decoded) self::invalid();
                return $decoded;
            } finally { $image->clear(); }
        });
    }

    public static function writeWebp(string $source, string $target, string $mime, int $width, int $height): void
    {
        [$frames] = self::preflight($source, $mime, true);
        self::limited(static function () use ($source, $target, $mime, $width, $height, $frames): void {
            $image = new \Imagick(); $coalesced = null; $encoded = new \Imagick();
            try {
                $image->readImage(($mime === 'image/gif' ? 'gif:' : 'webp:') . $source);
                if ($image->getNumberImages() !== $frames) self::invalid();
                $image->setIteratorIndex(0);
                $iterations = $image->getImageIterations();
                // Composite delta rectangles and disposal before resizing to avoid trails/offsets.
                $coalesced = $image->coalesceImages();
                $image->clear();
                $timing = $mime === 'image/webp' ? self::webpTiming(file_get_contents($source)) : null;
                if ($timing !== null) $iterations = $timing['loop'];
                $delays = []; $previous = null; $index = 0;
                foreach ($coalesced as $frame) {
                    $delay = $timing['delays'][$index++] ?? (int) round($frame->getImageDelay() * 1000 / ($frame->getImageTicksPerSecond() ?: 100));
                    $frame->resizeImage($width, $height, \Imagick::FILTER_LANCZOS, 1);
                    $frame->setImagePage(0, 0, 0, 0);
                    $frame->stripImage();
                    $frame->setImageFormat('webp');
                    $frame->setImageCompressionQuality(85);
                    $frame->setImageTicksPerSecond(100);
                    $frame->setImageDelay((int) round($delay / 10));
                    $frame->setImageIterations($iterations);
                    $signature = $frame->getImageSignature();
                    if ($signature === $previous) {
                        $delays[count($delays) - 1] += $delay;
                        $encoded->setImageDelay((int) round(end($delays) / 10));
                    } else {
                        // foreach yields a cursor over the WHOLE coalesced wand. MagickAddImage
                        // clones its image list, not just the cursor's current frame.
                        $single = $frame->getImage();
                        try { $encoded->addImage($single); }
                        finally { $single->clear(); }
                        $delays[] = $delay;
                    }
                    $previous = $signature;
                }
                $encoded->setIteratorIndex(0);
                if (!$encoded->writeImages('webp:' . $target, true)) throw new \RuntimeException('Cannot encode animated preview.');
                // Older ImageMagick versions write the last delay into every WebP frame.
                // Write container timing explicitly, also removing any concatenated trailing RIFF.
                self::normalizeWebp($target, $delays, $iterations);
            } finally {
                $image->clear(); $encoded->clear();
                if ($coalesced !== null) $coalesced->clear();
            }
        });
    }

    private static function webpTiming(string $data): array
    {
        $result = ['delays' => [], 'loop' => 0];
        $end = unpack('V', substr($data, 4, 4))[1] + 8;
        for ($at = 12; $at + 8 <= $end;) {
            $size = unpack('V', substr($data, $at + 4, 4))[1];
            if ($size > $end - $at - 8) self::invalid();
            if (substr($data, $at, 4) === 'ANMF') {
                if ($size < 16) self::invalid();
                $result['delays'][] = unpack('V', substr($data, $at + 20, 3) . "\0")[1];
            }
            if (substr($data, $at, 4) === 'ANIM') {
                if ($size !== 6) self::invalid();
                $result['loop'] = unpack('v', substr($data, $at + 12, 2))[1];
            }
            $at += 8 + $size + ($size % 2);
        }
        return $result;
    }

    private static function normalizeWebp(string $target, array $delays, int $iterations): void
    {
        $data = file_get_contents($target);
        if ($data === false || strlen($data) < 20 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP') {
            throw new \RuntimeException('Invalid WebP encoder output.');
        }
        $end = unpack('V', substr($data, 4, 4))[1] + 8;
        if ($end > strlen($data)) self::invalid();
        $data = substr($data, 0, $end);
        $index = 0;
        for ($at = 12; $at < $end;) {
            if ($at + 8 > $end) self::invalid();
            $size = unpack('V', substr($data, $at + 4, 4))[1];
            if ($size > $end - $at - 8) self::invalid();
            if (substr($data, $at, 4) === 'ANMF') {
                $delay = $delays[$index++] ?? null;
                if ($size < 16 || $delay === null) self::invalid();
                if ($delay > 16777215) self::tooLarge();
                $data = substr_replace($data, substr(pack('V', $delay), 0, 3), $at + 20, 3);
            }
            if (substr($data, $at, 4) === 'ANIM') {
                if ($size !== 6) self::invalid();
                $data = substr_replace($data, pack('v', $iterations), $at + 12, 2);
            }
            $at += 8 + $size + ($size % 2);
        }
        if ($at !== $end || (count($delays) > 1 && $index !== count($delays))) self::invalid();
        if (file_put_contents($target, $data) !== strlen($data)) throw new \RuntimeException('Cannot finalize preview.');
    }

    private static function invalid(): never
    {
        throw new ApiError(422, 'invalid_image', 'Не удалось декодировать изображение.');
    }

    private static function tooLarge(): never
    {
        throw new ApiError(413, 'animation_limit', 'Анимация превышает лимит кадров или памяти.');
    }
}
