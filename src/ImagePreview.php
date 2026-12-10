<?php
declare(strict_types=1);

namespace ForBirds;

use RuntimeException;

/** Private WebP attachment previews (including animation); avatars/legacy stay JPEG. */
final class ImagePreview
{
    public function __construct(private string $storage, private string $directory = 'previews')
    {
        if (!in_array($directory, ['previews', 'avatars'], true)) {
            throw new RuntimeException('Invalid image directory.');
        }
    }

    public static function isImage(string $mime): bool
    {
        return in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    public function path(string $name, ?string $format = null): string
    {
        if (!preg_match('/\A[a-f0-9]{48}\z/', $name)) {
            throw new RuntimeException('Invalid internal image name.');
        }
        $format ??= $this->directory === 'avatars' ? 'jpg' : 'webp';
        if (!in_array($format, ['jpg', 'webp'], true)) throw new RuntimeException('Invalid preview format.');
        return $this->storage . '/' . $this->directory . '/' . $name . '.' . $format;
    }

    /** Shared first-frame decoder keeps perceptual bans active for animated WebP. */
    public static function decode(string $source, string $mime): \GdImage
    {
        if ($mime === 'image/webp' && ImageAnimation::isAnimatedWebp($source)) {
            return ImageAnimation::firstFrame($source, $mime);
        }
        $decoder = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif', 'image/webp' => 'imagecreatefromwebp'][$mime] ?? '';
        if (!$decoder || !function_exists($decoder)) {
            throw new ApiError(503, 'image_processing_unavailable', 'Для превью включите PHP GD с поддержкой JPEG, PNG, GIF и WebP.');
        }
        $image = @$decoder($source);
        if (!$image) throw new ApiError(422, 'invalid_image', 'Не удалось декодировать изображение.');
        return $image;
    }

    public function ensure(string $source, string $name, string $mime, ?string $format = null): string
    {
        $format ??= $this->directory === 'avatars' ? 'jpg' : 'webp';
        $target = $this->path($name, $format);
        if (is_file($target)) {
            return $target;
        }
        $decoders = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif', 'image/webp' => 'imagecreatefromwebp'];
        $decoder = $decoders[$mime] ?? '';
        if (!$decoder || !function_exists($decoder) || !function_exists('imagejpeg') || ($format === 'webp' && !function_exists('imagewebp'))) {
            throw new ApiError(503, 'image_processing_unavailable', 'Для превью включите PHP GD с поддержкой JPEG, PNG, GIF и WebP.');
        }
        $info = @getimagesize($source);
        if (!$info || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1
            || $info[0] > 12000 || $info[1] > 12000 || $info[0] * $info[1] > 40000000) {
            throw new ApiError(422, 'invalid_image', 'Изображение повреждено или превышает допустимые размеры.');
        }
        // Leave room for GD's decoded pixels, resampling and PHP overhead rather than risking a fatal OOM.
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && $info[0] * $info[1] * 10 + 16 * 1024 * 1024 > $limit - memory_get_usage(true)) {
            throw new ApiError(413, 'image_memory_limit', 'Для обработки изображения недостаточно памяти. Уменьшите его размеры.');
        }
        $frames = ImageAnimation::frames($source, $mime);
        $animated = $format === 'webp' && ($frames > 1 || ($mime === 'image/webp' && ImageAnimation::isAnimatedWebp($source)));
        $scale = min(1, 256 / max($info[0], $info[1]));
        $width = max(1, (int) floor($info[0] * $scale));
        $height = max(1, (int) floor($info[1] * $scale));
        $thumbnail = null;
        if (!$animated) {
            $image = self::decode($source, $mime);
            $thumbnail = imagecreatetruecolor($width, $height);
            if ($format === 'webp') {
                imagealphablending($thumbnail, false);
                imagesavealpha($thumbnail, true);
                imagefill($thumbnail, 0, 0, imagecolorallocatealpha($thumbnail, 0, 0, 0, 127));
            } else imagefill($thumbnail, 0, 0, imagecolorallocate($thumbnail, 255, 255, 255));
            imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
            unset($image);
        }
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create private preview directory.');
        }
        $tmp = tempnam($directory, '.preview-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot create preview file.');
        }
        try {
            if ($animated) ImageAnimation::writeWebp($source, $tmp, $mime, $width, $height);
            elseif (!($format === 'webp' ? imagewebp($thumbnail, $tmp, 85) : imagejpeg($thumbnail, $tmp, 85))) {
                throw new RuntimeException('Cannot encode preview.');
            }
            chmod($tmp, 0600);
            // Concurrent lazy requests can finish together; Windows does not replace an existing target.
            if (!@rename($tmp, $target) && !is_file($target)) {
                throw new RuntimeException('Cannot publish preview.');
            }
        } finally {
            unset($thumbnail);
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
        return $target;
    }
}
