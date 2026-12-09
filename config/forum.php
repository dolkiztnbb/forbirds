<?php
declare(strict_types=1);

// Единый файл эксплуатационных настроек. Не переносите его в public/.
// Секунды и байты, если явно не указано другое. ENV имеет приоритет там, где указан.
// .env автоматически НЕ читается. После изменения перезагрузите PHP-FPM при включённом OPcache.
$env = static fn (string $name, mixed $default): mixed => getenv($name) === false || getenv($name) === '' ? $default : getenv($name);
$storage = $env('FORBIRDS_STORAGE', dirname(__DIR__) . '/storage');
$config = [
    'forum_name' => 'ForBirds',
    'forum_footer' => 'ForBirds Software 1.0',
    'recent_posts_limit' => 10, // Верхняя таблица главной/раздела, максимум 10.
    'storage' => $storage,
    'database' => $storage . '/forum.sqlite',
    'secure_cookie' => $env('FORBIRDS_SECURE_COOKIE', '1') !== '0', // Только HTTPS в production.
    'session_lifetime' => 7 * 86400, // Фиксированный срок входа, не продлевается активностью.

    'posting_guest_interval' => 45,
    'posting_user_interval' => 30,
    'pow_difficulty' => (int) $env('FORBIRDS_POW_DIFFICULTY', 18), // 8–24 бита; CAPTCHA обязательна.
    'pow_lifetime' => 300,
    'post_body_max' => 50000,
    'title_max' => 200,
    'description_max' => 4000,
    'max_files' => 10,
    'avatar_max_bytes' => 2 * 1024 * 1024,
    'max_file_bytes' => 5 * 1024 * 1024,
    'max_post_bytes' => 20 * 1024 * 1024,

    'dm_body_max' => 8000,
    'dm_user_limit' => 10,
    'dm_user_window' => 60,
    'dm_new_pairs_limit' => 20,
    'dm_new_pairs_window' => 86400,
    'report_body_max' => 4000, // Минимум текста жалобы — 10 байт.
    'report_user_limit' => 5,
    'report_user_window' => 3600,

    'live_enabled' => $env('FORBIRDS_LIVE_ENABLED', '1') !== '0',
    'live_max_streams' => (int) $env('FORBIRDS_LIVE_MAX_STREAMS', 2), // Оставляйте свободные PHP-FPM workers.
    'live_duration' => 20, // Read timeout Nginx должен быть больше этого значения.
    'live_heartbeat' => 5,
    'live_check_ms' => 500,
    'updates_enabled' => $env('FORBIRDS_UPDATES_ENABLED', '0') === '1',
    'translate_url' => $env('FORBIRDS_TRANSLATE_URL', ''),
    'translate_key' => $env('FORBIRDS_TRANSLATE_API_KEY', ''),

    // IP-лимиты: имя => [число запросов, окно в секундах]. Не отключают проверки аккаунта/прав.
    'rate_limits' => [
        'write' => [120, 60], 'pow' => [20, 60], 'post' => [10, 60],
        'register' => [5, 3600], 'login' => [10, 900], 'avatar' => [10, 60],
        'translation' => [10, 60], 'direct-message' => [15, 60], 'report' => [10, 3600],
        'site-update' => [5, 300], 'reaction' => [30, 60],
    ],
];

// Защитные границы: неверная конфигурация вызывает ошибку вместо незаметного отключения защиты.
$ranges = [
    'recent_posts_limit' => [1, 10],
    'session_lifetime' => [60, 31536000],
    'posting_guest_interval' => [1, 86400], 'posting_user_interval' => [1, 86400],
    'pow_difficulty' => [8, 24], 'pow_lifetime' => [10, 86400],
    'post_body_max' => [1, 100000], 'title_max' => [1, 1000], 'description_max' => [1, 100000],
    'max_files' => [1, 100], 'avatar_max_bytes' => [1, 10485760], 'max_file_bytes' => [1, 104857600], 'max_post_bytes' => [1, 524288000],
    'dm_body_max' => [1, 100000], 'report_body_max' => [10, 100000],
    'dm_user_limit' => [1, 10000], 'dm_user_window' => [1, 86400],
    'dm_new_pairs_limit' => [1, 10000], 'dm_new_pairs_window' => [1, 604800],
    'report_user_limit' => [1, 10000], 'report_user_window' => [1, 86400],
    'live_max_streams' => [1, 64], 'live_duration' => [5, 120], 'live_heartbeat' => [1, 30],
    'live_check_ms' => [100, 10000],
];
foreach ($ranges as $key => [$min, $max]) {
    if (!is_int($config[$key]) || $config[$key] < $min || $config[$key] > $max) throw new RuntimeException('Invalid forum setting: ' . $key);
}
foreach (['forum_name', 'forum_footer'] as $key) {
    if (!is_string($config[$key]) || trim($config[$key]) === '' || strlen($config[$key]) > 500) throw new RuntimeException('Invalid forum setting: ' . $key);
}
if ($config['max_post_bytes'] < $config['max_file_bytes']) throw new RuntimeException('max_post_bytes must be >= max_file_bytes');
foreach (['write', 'pow', 'post', 'register', 'login', 'avatar', 'translation', 'direct-message', 'report', 'site-update', 'reaction'] as $scope) {
    if (!isset($config['rate_limits'][$scope])) throw new RuntimeException('Missing rate limit: ' . $scope);
}
foreach ($config['rate_limits'] as $scope => $rule) {
    if (!is_array($rule) || count($rule) !== 2 || !is_int($rule[0]) || $rule[0] < 1 || $rule[0] > 100000
        || !is_int($rule[1]) || $rule[1] < 1 || $rule[1] > 86400) throw new RuntimeException('Invalid rate limit: ' . $scope);
}
return $config;
