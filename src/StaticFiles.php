<?php
declare(strict_types=1);

namespace ForBirds;

final class StaticFiles
{
    public static function serve(string $method, string $path): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        $file = $path === '/' ? '/index.html' : $path;
        $pages = ['/favicon.ico','/index.html', '/post.html', '/dashboard.html', '/profile.html', '/community.html', '/community.js', '/forum-settings.js', '/recent-posts.js', '/old.css', '/general.css', '/app.css', '/app.js', '/banners.js', '/live-thread.js', '/post-cache.js', '/post-translation.js', '/updates.js', '/markdown.js', '/presentation.js', '/section-state.js', '/flash-player.html', '/flash-player.js', '/flash-player.css', '/ujutnenko.js', '/moderation.js', '/move-dialog.js', '/i18n.js', '/en.js', '/pow-worker.js', '/sha256.js'];
        $banner = null;
        if (str_starts_with($file, '/static/banners/')) {
            $catalog = (new BannerRotation(''))->all();
            $banner = $catalog[rawurldecode(substr($file, strlen('/static/banners/')))] ?? null;
            if (!$banner) return false;
            $file = '/static/banners/' . rawurldecode(substr($file, strlen('/static/banners/')));
        }
        $ruffle = in_array($file, ['/vendor/ruffle/ruffle.js', '/vendor/ruffle/ruffle_web-wasm_mvp_bg.UMWKJ7EM.wasm', '/vendor/ruffle/ruffle_web_bg.QDRSAAAZ.wasm'], true);
        if (!$banner && !$ruffle && !in_array($file, $pages, true)
            && !preg_match('~\A/flags/[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\.(?i:png|gif|jpe?g|webp)\z~', $file)
            && !preg_match('~\A/static/reactions/[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\.(?i:png|gif|jpe?g|webp)\z~', $file)
            && !preg_match('~\A/(?:avatars|icons|static)/[a-zA-Z0-9/_-]+\.(?:png|jpg|jpeg|gif|webp|ico)\z~', $file)) {
            return false;
        }
        if (str_starts_with($file, '/flags/') && !(new FlagCatalog())->find(substr($file, 7))) {
            return false;
        }
        if (str_starts_with($file, '/static/reactions/') && !(new ReactionCatalog())->find(substr($file, strlen('/static/reactions/')))) {
            return false;
        }
        $root = realpath(dirname(__DIR__) . '/public');
        $resolved = realpath($root . $file);
        if (!$resolved || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
            return false;
        }
        $types = ['html' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
            'webp' => 'image/webp', 'ico' => 'image/x-icon', 'wasm' => 'application/wasm'];
        header('Content-Type: ' . ($banner['mime'] ?? $types[strtolower(pathinfo($resolved, PATHINFO_EXTENSION))]) . '; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-cache');
        header('Referrer-Policy: same-origin');
        if ($ruffle) {
            // Only public runtime assets allow CORS, for the opaque sandbox's WASM loader.
            header('Access-Control-Allow-Origin: *');
        }
        if ($file === '/flash-player.html') {
            // A single response bootstraps the opaque sandbox: no CSS/JS subrequests from it.
            $nonce = base64_encode(random_bytes(24));
            header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce' 'wasm-unsafe-eval'; connect-src 'none'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox allow-scripts");
        } else {
            $ancestors = getenv('FORBIRDS_ALLOW_EMBED') === '1' ? '' : "; frame-ancestors 'none'";
            header("Content-Security-Policy: default-src 'self'; script-src 'self'; worker-src 'self'; style-src 'self'; img-src 'self' blob:; media-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'" . $ancestors);
        }
        if ($method !== 'HEAD') {
            if ($file === '/flash-player.html') {
                // Only fixed, locally vendored code is embedded; never SWF or request data.
                $html = file_get_contents($resolved);
                $html = str_replace('<!-- player-style -->', '<style>' . file_get_contents($root . '/flash-player.css') . '</style>', $html);
                foreach (['flash-player.js', 'vendor/ruffle/ruffle.js'] as $script) {
                    $source = str_ireplace('</script', '<\\/script', file_get_contents($root . '/' . $script));
                    $html = str_replace('<!-- ' . $script . ' -->', '<script nonce="' . $nonce . '">' . $source . '</script>', $html);
                }
                echo $html;
            } elseif (in_array($file, ['/index.html', '/post.html', '/dashboard.html', '/profile.html', '/community.html'], true)) {
                $settings = require dirname(__DIR__) . '/config/forum.php';
                $html = file_get_contents($resolved);
                $title = htmlspecialchars($settings['forum_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $footer = htmlspecialchars($settings['forum_footer'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                // Config is text, never executable markup; remove translation keys from branded elements.
                $html = preg_replace_callback('~<title[^>]*>.*?</title>~s', static fn () => '<title>' . $title . '</title>', $html, 1);
                $html = preg_replace_callback('~<td data-forum-footer>.*?</td>~s', static fn () => '<td data-forum-footer>' . $footer . '</td>', $html);
                echo $html;
            } else {
                readfile($resolved);
            }
        }
        return true;
    }
}
