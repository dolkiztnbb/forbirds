<?php
declare(strict_types=1);
namespace ForBirds;

/** Script-free, public-only HTML4 reader; never exposes API paths supplied by a visitor. */
final class OldSite
{
    private Api $api;
    private string $lang = 'ru';
    private array $query = [];
    private const EN = [
        'Главная' => 'Home', 'Все темы' => 'All topics', 'Разделы' => 'Sections',
        'Сообщество' => 'People', 'Современная версия' => 'Modern version',
        'Поиск' => 'Search', 'Искать' => 'Search', 'Обновления' => 'News',
        'Недавние посты' => 'Recent posts', 'Заголовок' => 'Title', 'Текст поста' => 'Post text',
        'Раздел' => 'Section', 'Тем пока нет.' => 'No topics yet.', 'Постов пока нет.' => 'No posts yet.',
        'Ответы' => 'Replies', 'Ответов' => 'Replies', 'Аноним' => 'Anonymous', 'Профиль' => 'Profile',
        'Назад' => 'Previous', 'Далее' => 'Next', 'Страница' => 'Page', 'Скачать' => 'Download',
        'Спойлер: скачать' => 'Spoiler: download', 'Сообщения пользователя' => 'User posts',
        'Имя' => 'Name', 'Сообщений' => 'Posts', 'Дата регистрации' => 'Joined',
        'Только чтение. Для входа, публикации и личных сообщений используйте современную версию.' => 'Read only. Use the modern version to sign in, post and read private messages.',
        'Ошибка' => 'Error', 'Страница недоступна.' => 'Page unavailable.',
        'Некорректные параметры.' => 'Invalid parameters.', 'Разрешены только GET и HEAD.' => 'Only GET and HEAD are allowed.',
        'Сайт временно недоступен.' => 'Site temporarily unavailable.',
    ];

    public static function serve(array $config): never
    {
        (new self())->respond($config);
    }

    private function respond(array $config): never
    {
        $method = $_SERVER['REQUEST_METHOD'];
        $this->lang = ($_GET['lang'] ?? '') === 'en' ? 'en' : 'ru';
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Language: ' . $this->lang);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        try {
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                header('Allow: GET, HEAD');
                throw new ApiError(405, 'method_not_allowed', 'Разрешены только GET и HEAD.');
            }
            try { $lock = (new SiteUpdater($config))->enterRequest(); }
            catch (\RuntimeException) { throw new ApiError(503, 'maintenance', 'Сайт временно недоступен.'); }
            if (!is_file($config['database']) || !is_file($config['storage'] . '/app.key')) {
                throw new ApiError(503, 'not_installed', 'Сайт временно недоступен.');
            }
            $this->query = $this->parameters();
            // No login/session initialization in the reader. Existing modern cookies cannot widen access.
            $_SESSION = [];
            $_SERVER['HTTP_X_FORBIRDS_PUBLIC_VIEW'] = '1';
            $this->api = new Api(Database::connect($config['database']), $config);
            $sections = $this->get('/api/sections');
            [$title, $body] = $this->content($sections);
            $sidebar = '<b>' . $this->t('Разделы') . '</b><ul>';
            foreach ($sections as $section) {
                $sidebar .= '<li>' . $this->a($section['title'], ['section_id' => $section['id']]) . '</li>';
            }
            $sidebar .= '</ul>';
            foreach ($sections as $section) {
                $sidebar .= '<p>' . $this->a($section['title'], ['section_id' => $section['id']]) . '<br>';
                foreach ($section['recent_posts'] as $post) {
                    $sidebar .= $this->a($post['title'], ['view' => 'post', 'id' => $post['id']]) . '<br>';
                }
                $sidebar .= '</p>';
            }
            $news = $this->get('/api/threads', ['news' => '1', 'limit' => '5']);
            $newsHtml = '<table class="table" cellspacing="2" cellpadding="1"><tr><th colspan="2">' . $this->t('Обновления') . '</th></tr>';
            foreach ($news['items'] as $item) {
                $newsHtml .= '<tr><td class="news-date">' . self::h($item['created_at']) . '</td><td>' . $this->a($item['title'], ['view' => 'thread', 'id' => $item['id']]) . '</td></tr>';
            }
            $newsHtml .= '</table>';
            $banner = (new BannerRotation($config['storage']))->current(time());
            // WebP/AVIF are not supported by IE5; do not load a broken rotating image.
            $bannerUrl = preg_match('/\.(gif|jpe?g|png)$/i', $banner['url']) ? $banner['url'] : '/static/banner.png';
            $bannerHtml = is_file(dirname(__DIR__) . '/public' . rawurldecode($bannerUrl))
                ? '<img src="' . self::h($bannerUrl) . '" width="600" height="200" alt="' . self::h($config['forum_name']) . '">'
                : '<table align="center" width="600" cellspacing="0" cellpadding="0"><tr><td height="200">&nbsp;</td></tr></table>';
            $top = '<div class="sub">' . $this->a($this->word('Главная')) . ' | ' . $this->a($this->word('Все темы'), ['view' => 'all']) . ' | '
                . $this->a($this->word('Сообщество'), ['view' => 'people']) . ' | <a href="/">' . $this->t('Современная версия') . '</a> | '
                . $this->a($this->lang === 'ru' ? 'English' : 'Русский', array_replace($this->query, ['lang' => $this->lang === 'ru' ? 'en' : 'ru'])) . '</div>'
                . '<div class="banner">' . $bannerHtml . '</div>'
                . '<div class="title">' . $this->t('Поиск') . '</div>' . $this->searchForm('all') . $newsHtml
                . '<p class="notice">' . $this->t('Только чтение. Для входа, публикации и личных сообщений используйте современную версию.') . '</p>';
            $html = $this->document($config['forum_name'] . ' — ' . $title, $top . '<div class="title">' . self::h($title)
                . '</div><table class="layout" cellspacing="0" cellpadding="0"><tr><td class="sidebar" width="200">' . $sidebar
                . '</td><td class="main-content">' . $body . '</td></tr></table><div class="footer">' . self::h($config['forum_footer']) . '</div>');
        } catch (ApiError $e) {
            http_response_code($e->status);
            $message = match ($e->status) {
                405 => 'Разрешены только GET и HEAD.', 422 => 'Некорректные параметры.',
                503 => 'Сайт временно недоступен.', default => 'Страница недоступна.',
            };
            $html = $this->document($this->t('Ошибка'), '<div class="title">' . $this->t('Ошибка') . '</div><p>' . $this->t($message) . '</p>' . $this->a($this->word('Главная')));
        } catch (\Throwable $e) {
            error_log((string) $e);
            http_response_code(500);
            $html = $this->document($this->t('Ошибка'), '<p>' . $this->t('Сайт временно недоступен.') . '</p>');
        }
        if ($method !== 'HEAD') echo $html;
        exit;
    }

    private function parameters(): array
    {
        $result = ['lang' => $this->lang, 'view' => 'home', 'page' => 1];
        foreach (['view', 'lang', 'q', 'page', 'section_id', 'id'] as $key) {
            if (!isset($_GET[$key])) continue;
            $value = $_GET[$key];
            if (!is_string($value) || !preg_match('//u', $value)) $this->invalid();
            if (in_array($key, ['page', 'section_id', 'id'], true)) {
                if (!preg_match('/\A[1-9][0-9]{0,8}\z/', $value)) $this->invalid();
                $value = (int) $value;
            }
            $result[$key] = $value;
        }
        if (!in_array($result['view'], ['home', 'all', 'thread', 'post', 'profile', 'people'], true)
            || !in_array($result['lang'], ['ru', 'en'], true)
            || (isset($result['q']) && (strlen($result['q']) > 200 || strlen(trim($result['q'])) < 2))) $this->invalid();
        if (in_array($result['view'], ['thread', 'post', 'profile'], true) && !isset($result['id'])) $this->invalid();
        return $result;
    }

    private function content(array $sections): array
    {
        $q = $this->query;
        if ($q['view'] === 'post') {
            $location = $this->get('/api/posts/' . $q['id'] . '/location');
            $q = $this->query = array_replace($q, ['view' => 'thread', 'id' => $location['thread_id'], 'page' => $location['page']]);
        }
        if ($q['view'] === 'thread') {
            $data = $this->get('/api/threads/' . $q['id'], ['page' => $q['page'], 'limit' => 20]);
            $out = $this->post($data['post'], $data['title']);
            foreach ($data['replies']['items'] as $post) $out .= $this->post($post);
            return [$data['title'], $out . $this->pagination($data['replies'])];
        }
        if ($q['view'] === 'profile') {
            $user = $this->get('/api/users/' . $q['id']);
            $posts = $this->get('/api/users/' . $q['id'] . '/posts', ['page' => $q['page'], 'limit' => 20]);
            $out = '<table class="post-table"><tr><td class="post-author">' . $this->avatar($user['avatar_url']) . '</td><td class="post-content"><b>'
                . self::h($user['username']) . '</b><p>' . $this->plain($user['description']) . '</p>' . $this->t('Дата регистрации') . ': ' . self::h($user['created_at']) . '</td></tr></table>';
            $out .= '<div class="sub">' . $this->t('Сообщения пользователя') . '</div><table class="table">';
            foreach ($posts['items'] as $item) $out .= '<tr><td>' . $this->a($item['title'], ['view' => 'post', 'id' => $item['id']]) . '</td><td>' . self::h($item['excerpt']) . '</td></tr>';
            return [$user['username'], $out . '</table>' . $this->pagination($posts)];
        }
        if ($q['view'] === 'people') {
            $data = $this->get('/api/users', ['q' => $q['q'] ?? '', 'page' => $q['page'], 'limit' => 20]);
            $out = $this->searchForm('people') . '<table class="table"><tr><th>' . $this->t('Имя') . '</th><th>' . $this->t('Сообщений') . '</th></tr>';
            foreach ($data['items'] as $user) $out .= '<tr><td>' . $this->a($user['username'], ['view' => 'profile', 'id' => $user['id']]) . '</td><td>' . $user['post_count'] . '</td></tr>';
            return [$this->t('Сообщество'), $out . '</table>' . $this->pagination($data)];
        }
        $filter = ['page' => $q['page'], 'limit' => 20, 'include' => 'posts'];
        $title = $this->t($q['view'] === 'home' ? 'Главная' : 'Все темы');
        if (isset($q['section_id'])) {
            $section = array_values(array_filter($sections, fn ($s) => $s['id'] === $q['section_id']))[0] ?? null;
            if (!$section) throw new ApiError(404, 'not_found', 'Страница недоступна.');
            $filter['section_id'] = $q['section_id']; $title = $section['title'];
        } elseif (isset($q['q'])) {
            $filter['q'] = $q['q']; $title = $this->t('Поиск') . ': ' . $q['q'];
        } elseif ($q['view'] === 'home') $filter['featured'] = '1';
        $data = $this->get('/api/threads', $filter);
        $recent = $this->get('/api/posts/recent', isset($q['section_id']) ? ['section_id' => $q['section_id']] : []);
        $out = $this->recent($recent['items'], !isset($q['section_id']));
        foreach ($data['items'] as $item) {
            $post = $item['post'];
            $out .= $this->post($post, $item['title']) . '<p class="post-links">' . $this->a($this->word('Ответы'), ['view' => 'thread', 'id' => $item['id']]) . ' (' . $item['reply_count'] . ')</p>';
        }
        if (!$data['items']) $out .= '<p>' . $this->t('Тем пока нет.') . '</p>';
        return [$title, $out . $this->pagination($data)];
    }

    private function recent(array $items, bool $showSection): string
    {
        $out = '<div class="sub">' . $this->t('Недавние посты') . '</div><table class="table"><tr><th class="recent-title" width="200">' . $this->t('Заголовок') . '</th><th>' . $this->t('Текст поста') . '</th>'
            . ($showSection ? '<th class="recent-section" width="200">' . $this->t('Раздел') . '</th>' : '') . '</tr>';
        foreach ($items as $item) {
            $out .= '<tr><td>' . $this->a((mb_strlen($item['title'], 'UTF-8') > 25 ? mb_substr($item['title'], 0, 24, 'UTF-8') . '…' : $item['title']), ['view' => 'post', 'id' => $item['id']]) . '</td><td>' . self::h($item['excerpt']) . '</td>';
            if ($showSection) $out .= '<td>' . $this->a($item['section_title'], ['section_id' => $item['section_id']]) . '</td>';
            $out .= '</tr>';
        }
        return $out . '</table><hr>';
    }

    private function post(array $post, string $title = ''): string
    {
        $name = $post['username'] ?? $this->t('Аноним');
        $author = $post['user_id'] ? $this->a($name, ['view' => 'profile', 'id' => $post['user_id']]) : self::h($name);
        $out = '<a name="post-' . $post['id'] . '" id="post-' . $post['id'] . '"></a><table class="post-table" cellspacing="0" cellpadding="0"><tr><td class="post-author" width="140"><div class="author-name">' . $author
            . '</div><div class="author-rank">' . self::h($post['author_role'] ?? '') . '</div>' . $this->avatar($post['avatar_url']) . $this->flag($post['flag'])
            . '</td><td class="post-content"><div class="post-header">';
        if ($title !== '') $out .= '<b>' . $this->a($title, ['view' => 'thread', 'id' => $post['thread_id']]) . '</b> ';
        $out .= self::h($post['created_at']) . ' ' . $this->a('№' . $post['id'], ['view' => 'post', 'id' => $post['id']]) . '</div><hr><div class="post-body">' . $this->plain($post['body']) . '</div>';
        foreach ($post['attachments'] as $file) {
            if (!$file['download_url']) continue;
            $out .= '<div class="file-box">';
            if ($file['is_image'] && !$file['spoiler']) $out .= '<a href="' . self::h($file['download_url']) . '"><img src="' . self::h($file['preview_url'] . '?format=jpg') . '" alt="' . self::h($file['original_name']) . '"></a><br>';
            $out .= '<a href="' . self::h($file['download_url']) . '">' . $this->t($file['spoiler'] ? 'Спойлер: скачать' : 'Скачать') . ': ' . self::h($file['original_name']) . '</a> (' . (int) $file['byte_size'] . ' bytes)</div>';
        }
        foreach ($post['reactions'] as $reaction) {
            if (!$reaction['count']) continue;
            $out .= '<span class="reaction">';
            if (preg_match('/\.(gif|png|jpe?g)$/i', $reaction['file'])) $out .= '<img src="' . self::h($reaction['url']) . '" width="24" height="24" alt="' . self::h($reaction['label']) . '"> ';
            else $out .= self::h($reaction['label']) . ' ';
            $out .= (int) $reaction['count'] . '</span> ';
        }
        return $out . '</td></tr></table>';
    }

    private function flag(?array $flag): string
    {
        if (!$flag) return '';
        $image = preg_match('/\.(gif|png|jpe?g)$/i', $flag['file'])
            ? '<img src="' . self::h($flag['url']) . '" width="24" height="16" alt=""> ' : '';
        return '<div class="user-flag">' . $image . self::h($flag['label']) . '</div>';
    }

    private function avatar(string $url): string
    {
        return '<img class="avatar" src="' . self::h($url) . '" width="100" height="100" alt="">';
    }

    private function pagination(array $data): string
    {
        $out = '<p class="pagination">' . $this->t('Страница') . ' ' . $data['page'] . ' ';
        if ($data['page'] > 1) $out .= $this->a($this->word('Назад'), array_replace($this->query, ['page' => $data['page'] - 1])) . ' ';
        if ($data['has_more']) $out .= $this->a($this->word('Далее'), array_replace($this->query, ['page' => $data['page'] + 1]));
        return $out . '</p>';
    }

    private function searchForm(string $view): string
    {
        return '<form action="/old.html" method="get" accept-charset="UTF-8"><input type="hidden" name="view" value="' . $view . '"><input type="hidden" name="lang" value="' . $this->lang
            . '"><input type="text" name="q" size="24" maxlength="' . ($view === 'people' ? 64 : 200) . '" value="' . self::h($this->query['q'] ?? '') . '"><input type="submit" value="' . $this->t('Искать') . '"></form>';
    }

    private function plain(string $body): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $body);
        foreach ($lines as &$line) {
            $class = match (mb_substr($line, 0, 1)) { '>' => 'quote-green', '<' => 'quote-orange', '^' => 'quote-blue', default => '' };
            $line = self::h($line);
            $line = preg_replace_callback('/&gt;&gt;([1-9][0-9]{0,8})(?![0-9])/', fn ($m) => $this->a('>>' . $m[1], ['view' => 'post', 'id' => (int) $m[1]]), $line);
            if ($class !== '') $line = '<span class="' . $class . '">' . $line . '</span>';
        }
        return implode('<br>', $lines);
    }

    private function get(string $path, array $query = []): array
    {
        $previous = $_GET;
        $_GET = $query;
        try { return $this->api->dispatch('GET', $path); }
        finally { $_GET = $previous; }
    }

    private function a(string $label, array $query = []): string
    {
        $query = array_replace(['lang' => $this->lang], $query);
        $fragment = ($query['view'] ?? '') === 'post' ? '#post-' . (int) $query['id'] : '';
        return '<a href="/old.html?' . self::h(http_build_query($query, '', '&', PHP_QUERY_RFC3986)) . $fragment . '">' . self::h($label) . '</a>';
    }

    private function t(string $text): string
    {
        return self::h($this->word($text));
    }

    private function word(string $text): string
    {
        return $this->lang === 'en' ? (self::EN[$text] ?? $text) : $text;
    }

    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function document(string $title, string $body): string
    {
        return '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd">'
            . '<html lang="' . $this->lang . '"><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"><title>' . self::h($title)
            . '</title><link rel="stylesheet" type="text/css" href="/old.css"></head><body>' . $body . '</body></html>';
    }

    private function invalid(): never
    {
        throw new ApiError(422, 'invalid_legacy_query', 'Некорректные параметры.');
    }
}
