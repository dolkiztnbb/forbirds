<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Backup.php';
require_once __DIR__ . '/Doctor.php';
require_once __DIR__ . '/AuthSession.php';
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
require_once __DIR__ . '/ImageAnimation.php';
require_once __DIR__ . '/ImagePreview.php';
require_once __DIR__ . '/MediaFile.php';
require_once __DIR__ . '/FlashFile.php';
require_once __DIR__ . '/FlagCatalog.php';
require_once __DIR__ . '/PostingGuard.php';
require_once __DIR__ . '/StaticFiles.php';
require_once __DIR__ . '/OldSite.php';
require_once __DIR__ . '/Language.php';

return require dirname(__DIR__) . '/config/forum.php';
