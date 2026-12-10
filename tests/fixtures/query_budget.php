<?php
declare(strict_types=1);
$config = require dirname(__DIR__, 2) . '/src/bootstrap.php';
$storage = $config['storage'];
mkdir($storage, 0700, true);
file_put_contents($storage . '/app.key', str_repeat('c', 64));
$db = \ForBirds\Database::connect($config['database']);
\ForBirds\Database::migrate($db);
$db->exec("INSERT INTO users(id,username,password_hash,role) VALUES(1,'budget','hash','user');
    INSERT INTO sections(id,slug,title) VALUES(1,'budget','Budget');");
$db->beginTransaction();
for ($i = 1; $i <= 20; $i++) {
    $db->exec("INSERT INTO threads(id,section_id,title) VALUES($i,1,'Thread $i')");
    $db->exec("INSERT INTO posts(id,thread_id,user_id,is_root,body,status,bump_order) VALUES($i,$i,1,1,'Body $i','approved',$i)");
}
for ($i = 21; $i <= 45; $i++) $db->exec("INSERT INTO posts(id,thread_id,user_id,is_root,body,status) VALUES($i,1,1,0,'Reply $i','approved')");
$insert = $db->prepare("INSERT INTO attachments(post_id,storage_name,original_name,mime_type,byte_size,sha256) VALUES(?,?,'file.txt','text/plain',1,?)");
for ($i = 1; $i <= 45; $i++) $insert->execute([$i, str_pad(dechex($i),48,'0',STR_PAD_LEFT), hash('sha256','file'.$i)]);
$db->commit(); $db = null;

class BudgetPDO extends PDO
{
    public array $sql = [];
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sql[] = $query;
        return parent::prepare($query, $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->sql[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
$db = new BudgetPDO('sqlite:' . $config['database'], null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$_SESSION = []; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$read = static function (string $path, array $query) use ($db,$config): array {
    $api = new \ForBirds\Api($db,$config);
    $_GET = $query; $db->sql = [];
    $start = hrtime(true);
    $data = $api->dispatch('GET',$path);
    return ['data'=>$data,'queries'=>count($db->sql),'sql'=>$db->sql,'ms'=>(hrtime(true)-$start)/1e6];
};
$one = $read('/api/threads',['include'=>'posts','limit'=>'1']);
$twenty = $read('/api/threads',['include'=>'posts','limit'=>'20']);
$legacy = $read('/api/threads',['limit'=>'20']);
$oldQueries = $legacy['queries']; $same = true;
foreach ($twenty['data']['items'] as $item) {
    $single = $read('/api/posts/'.$item['post_id'],[]);
    $oldQueries += $single['queries'];
    $same = $same && $single['data'] === $item['post'];
}
$threadOne = $read('/api/threads/1',['limit'=>'1']);
$threadTwenty = $read('/api/threads/1',['limit'=>'20']);
$live = $read('/api/threads/1',['limit'=>'3','live'=>'1']);
$attachmentQueries = count(array_filter($threadTwenty['sql'],static fn($sql)=>str_starts_with($sql,'SELECT * FROM attachments')));
$reactionQueries = count(array_filter($threadTwenty['sql'],static fn($sql)=>str_contains($sql,'FROM post_reactions')));
$plans = [];
foreach ([
    "SELECT max(bump_order) FROM posts WHERE thread_id=1 AND status='approved' AND is_hidden=0 AND is_blocked=0",
    "SELECT id FROM posts WHERE status='approved' AND is_hidden=0 AND is_blocked=0 ORDER BY id DESC LIMIT 10",
    "SELECT id FROM posts WHERE thread_id=1 AND is_root=0 ORDER BY id LIMIT 20"
] as $sql) $plans[] = array_column($db->query('EXPLAIN QUERY PLAN '.$sql)->fetchAll(),'detail');
// Approximate matching must work even for a partially indexed legacy row (no SHA).
$db->prepare('INSERT INTO media_bans(sha256,dhash,ahash,actor_id) VALUES(?,?,?,1)')
    ->execute([hash('sha256','denied'), str_repeat('0',64), str_repeat('0',64)]);
$files = [
    'exact'=>['sha256'=>hash('sha256','denied'),'dhash'=>null,'ahash'=>null],
    'near'=>['sha256'=>hash('sha256','near'),'dhash'=>str_repeat('0',63).'1','ahash'=>str_repeat('0',63).'1'],
    'far'=>['sha256'=>hash('sha256','far'),'dhash'=>str_repeat('f',64),'ahash'=>str_repeat('f',64)],
    'partial'=>['sha256'=>null,'dhash'=>str_repeat('0',64),'ahash'=>str_repeat('0',64)],
];
$screen = new \ForBirds\MediaBans($db);
$batch = $screen->matchesMany($files);
$mediaSame = $batch === array_map(fn($file)=>$screen->matches($file), $files)
    && $screen->matchesMany(['partial'=>$files['partial']]) === ['partial'=>true];
\ForBirds\Database::migrate($db); // second run must not recreate indexes or change data
echo json_encode(['feed_one'=>$one['queries'],'feed_twenty'=>$twenty['queries'],'old_feed_twenty'=>$oldQueries,
    'same'=>$same,'media_same'=>$mediaSame,'thread_one'=>$threadOne['queries'],'thread_twenty'=>$threadTwenty['queries'],
    'attachment_queries'=>$attachmentQueries,'reaction_queries'=>$reactionQueries,'feed_items'=>count($twenty['data']['items']),
    'live_page'=>count($live['data']['replies']['items']),'live_tail'=>count($live['data']['live_tail']),
    'plans'=>$plans,'sample_ms'=>['feed'=>$twenty['ms'],'thread'=>$threadTwenty['ms']]],JSON_THROW_ON_ERROR);
