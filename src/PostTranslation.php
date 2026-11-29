<?php
declare(strict_types=1);

namespace ForBirds;

/** Fixed operator-configured LibreTranslate endpoint; never accepts a URL from a client. */
final class PostTranslation
{
    public function __construct(private array $config) {}

    public function translate(string $body, string $target): string
    {
        $base = rtrim(trim($this->config['translate_url'] ?? ''), '/');
        $url = parse_url($base);
        if (!$url || !in_array($url['scheme'] ?? '', ['http', 'https'], true) || empty($url['host'])
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new ApiError(503, 'translation_disabled', 'Перевод не настроен на сервере.');
        }
        $payload = ['q' => $body, 'source' => 'auto', 'target' => $target, 'format' => 'text'];
        if (($this->config['translate_key'] ?? '') !== '') $payload['api_key'] = $this->config['translate_key'];
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\nConnection: close\r\n",
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'timeout' => 12, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true,
        ]]);
        // Suppress upstream diagnostics: URLs, keys and post text must not reach clients or logs.
        $stream = @fopen($base . '/translate', 'rb', false, $context);
        if ($stream === false) $this->unavailable();
        try {
            $meta = stream_get_meta_data($stream);
            $status = $meta['wrapper_data'][0] ?? '';
            if (!preg_match('~^HTTP/\S+ 200(?:\s|$)~', $status)) $this->unavailable();
            $raw = @stream_get_contents($stream, 262145);
            $meta = stream_get_meta_data($stream);
            if ($raw === false || strlen($raw) > 262144 || !empty($meta['timed_out'])) $this->unavailable();
            $data = json_decode($raw, true);
            $text = $data['translatedText'] ?? null;
            if (!is_string($text) || trim($text) === '' || !mb_check_encoding($text, 'UTF-8')) $this->unavailable();
            return $text;
        } finally {
            fclose($stream);
        }
    }

    private function unavailable(): never
    {
        throw new ApiError(502, 'translation_unavailable', 'Сервис перевода недоступен. Повторите позже.');
    }
}
