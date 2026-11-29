<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/BannerRotation.php';
require_once __DIR__ . '/PostCache.php';
require_once __DIR__ . '/PostTranslation.php';
require_once __DIR__ . '/PostTranslationCache.php';
require_once __DIR__ . '/ThreadEvents.php';
require_once __DIR__ . '/SiteUpdater.php';
require_once __DIR__ . '/AbuseIdentity.php';
require_once __DIR__ . '/MediaBans.php';
require_once __DIR__ . '/TextBans.php';
require_once __DIR__ . '/ModerationTools.php';
require_once __DIR__ . '/NetworkAccess.php';
require_once __DIR__ . '/ReactionCatalog.php';
require_once __DIR__ . '/Reactions.php';
require_once __DIR__ . '/Community.php';
require_once __DIR__ . '/Api.php';
require_once __DIR__ . '/ImagePreview.php';
require_once __DIR__ . '/MediaFile.php';
require_once __DIR__ . '/FlashFile.php';
require_once __DIR__ . '/FlagCatalog.php';
require_once __DIR__ . '/PostingGuard.php';
require_once __DIR__ . '/StaticFiles.php';
require_once __DIR__ . '/Language.php';

// No secrets or database files live under public/.
$storage = getenv('FORBIRDS_STORAGE') ?: dirname(__DIR__) . '/storage';
return [
    'storage' => $storage,
    'translate_url' => getenv('FORBIRDS_TRANSLATE_URL') ?: '',
    'translate_key' => getenv('FORBIRDS_TRANSLATE_API_KEY') ?: '',
    'live_enabled' => getenv('FORBIRDS_LIVE_ENABLED') !== '0',
    'live_max_streams' => max(1, min(64, (int) (getenv('FORBIRDS_LIVE_MAX_STREAMS') ?: 2))),
    'updates_enabled' => getenv('FORBIRDS_UPDATES_ENABLED') === '1',
    'database' => $storage . '/forum.sqlite',
    'secure_cookie' => getenv('FORBIRDS_SECURE_COOKIE') !== '0',
    'pow_difficulty' => max(8, min(24, (int) (getenv('FORBIRDS_POW_DIFFICULTY') ?: 18))),
    'max_file_bytes' => 5 * 1024 * 1024,
    'max_post_bytes' => 20 * 1024 * 1024,
];
