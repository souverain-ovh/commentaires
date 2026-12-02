<?php
declare(strict_types=1);
// Souverain.ovh — public publication references only. Never store visitors or replies.
require_once __DIR__ . '/lib.php';
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

const FC_INDEX_REFRESH = 300;
const FC_INDEX_BOOTSTRAP_REFRESH = 30;
const FC_INDEX_RESCAN = 604800;

/** One private directory per installation. An absent default directory enables legacy search. */
function fc_index_expected_directory(): string {
    $doc = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if (!$doc || $doc === DIRECTORY_SEPARATOR) throw new RuntimeException('Racine web inconnue.');
    $configured = fc_config()['index_directory'] ?? '';
    if (!is_string($configured)) throw new RuntimeException('Chemin index invalide.');
    $expected = $configured === '' ? dirname($doc) . '/_commentaires-index-private' : rtrim($configured, '/');
    if (!str_starts_with($expected, '/') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $expected) ||
        str_contains($expected, "\0") || str_contains($expected, '//') ||
        $expected === '' || $expected === $doc || str_starts_with($expected . '/', $doc . '/')) {
        throw new RuntimeException('Index hors racine web requis.');
    }
    return $expected;
}
function fc_index_directory(bool $allowAbsentDefault = false): ?string {
    $doc = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $expected = fc_index_expected_directory();
    clearstatcache(true, $expected);
    if ($allowAbsentDefault && (fc_config()['index_directory'] ?? '') === '' &&
        !file_exists($expected) && !is_link($expected)) return null;
    $dir = realpath($expected);
    if (!$dir || $dir !== $expected || !is_dir($dir) || !is_readable($dir) || !is_writable($dir) ||
        str_starts_with($dir . '/', $doc . '/') || ((fileperms($dir) & 0077) !== 0)) {
        throw new RuntimeException('Index privé indisponible (dossier réel, accessible, mode 0700 requis).');
    }
    return $dir;
}
function fc_index_owner(): string {
    return hash('sha256', json_encode([fc_site_origin(), fc_base_path(), fc_mastodon_base_url(),
        fc_mastodon_username(), fc_bluesky_api(), fc_bluesky_handle()], JSON_THROW_ON_ERROR));
}
function fc_index_lock(string $path, int $mode) {
    if (is_link($path)) throw new RuntimeException('Verrou index invalide.');
    $fp = fopen($path, 'c+b');
    if (!$fp) throw new RuntimeException('Verrou index indisponible.');
    @chmod($path, 0600);
    if (!flock($fp, $mode)) { fclose($fp); return null; }
    return $fp;
}
function fc_index_read(string $dir): array {
    $file = $dir . '/index.json';
    if (is_link($file)) throw new RuntimeException('Index invalide.');
    if (!file_exists($file)) return ['version'=>1, 'owner'=>fc_index_owner(), 'networks'=>[]];
    $raw = file_get_contents($file);
    if ($raw === false) throw new RuntimeException('Lecture index impossible.');
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['owner'] ?? null) !== fc_index_owner() || !is_array($data['networks'] ?? null)) {
        throw new RuntimeException('Format index inconnu.');
    }
    return $data;
}
function fc_index_snapshot(string $dir, string $network): array {
    // Atomic rename allows an unlocked reader to observe the old or the new file.
    $data = fc_index_read($dir);
    $s = $data['networks'][$network] ?? [];
    return is_array($s) ? $s : [];
}
function fc_index_save(string $dir, string $network, array $state): void {
    $lock = fc_index_lock($dir . '/index.lock', LOCK_EX);
    if (!$lock) throw new RuntimeException('Verrou index indisponible.');
    $tmp = null;
    try {
        $data = fc_index_read($dir);
        $data['networks'][$network] = $state;
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tmp = tempnam($dir, '.index-');
        if (!$tmp || !chmod($tmp, 0600)) throw new RuntimeException('Fichier index temporaire indisponible.');
        if (file_put_contents($tmp, $json) !== strlen($json)) throw new RuntimeException('Écriture index incomplète.');
        if (!rename($tmp, $dir . '/index.json')) throw new RuntimeException('Remplacement index impossible.');
        $tmp = null;
    } finally {
        if ($tmp !== null && is_file($tmp)) @unlink($tmp);
        flock($lock, LOCK_UN); fclose($lock);
    }
}
function fc_index_new_state(): array {
    return ['entries'=>[], 'head'=>null, 'pending'=>null, 'backfill'=>null,
        'complete'=>false, 'ever_complete'=>false, 'last_refresh'=>0, 'last_full'=>0, 'author'=>null];
}
function fc_index_urls(array $links): array {
    $urls = [];
    foreach ($links as $link) {
        if (!is_string($link) || strlen($link) > 2048) continue;
        $url = fc_normalize_article_url($link);
        if ($url !== null && !str_contains($url, '?') && !str_starts_with($url, fc_url())) $urls[$url] = true;
    }
    return array_keys($urls);
}
function fc_index_mastodon_entry(array $post): ?array {
    $id = (string)($post['id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) return null;
    $account = $post['account'] ?? [];
    if (!is_array($account) || ($account['username'] ?? '') !== fc_mastodon_username() ||
        !in_array($account['acct'] ?? '', [fc_mastodon_username(),fc_mastodon_username() . '@' . fc_mastodon_host()], true) ||
        rtrim((string)($account['url'] ?? ''), '/') !== fc_mastodon_base_url() . '/@' . fc_mastodon_username() ||
        fc_mastodon_status_id((string)($post['url'] ?? '')) !== $id ||
        !empty($post['in_reply_to_id']) || !empty($post['reblog'])) return null;
    $links = [];
    if (($post['visibility'] ?? '') === 'public') {
        $links[] = $post['card']['url'] ?? null;
        preg_match_all('~href=(?:"([^"]+)"|\'([^\']+)\')~i', (string)($post['content'] ?? ''), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $links[] = html_entity_decode($match[1] !== '' ? $match[1] : ($match[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return ['id'=>$id,'urls'=>fc_index_urls($links),'date'=>(string)($post['created_at'] ?? '')];
}
function fc_index_bsky_entry(array $item, string $did): ?array {
    $post = $item['post'] ?? null;
    if (!is_array($post) || ($item['reason']['$type'] ?? '') === 'app.bsky.feed.defs#reasonRepost' ||
        ($post['author']['did'] ?? '') !== $did || !empty($post['record']['reply'])) return null;
    $id = (string)($post['uri'] ?? '');
    if (!preg_match('~^at://' . preg_quote($did, '~') . '/app\.bsky\.feed\.post/[A-Za-z0-9._\~:-]{1,512}$~D', $id)) return null;
    $record = $post['record'] ?? [];
    $links = [];
    preg_match_all('~https://[^\s<>"\']+~iu', (string)($record['text'] ?? ''), $matches);
    foreach ($matches[0] ?? [] as $url) $links[] = rtrim($url, '.,!?;:)]}');
    foreach ($record['facets'] ?? [] as $facet) foreach ($facet['features'] ?? [] as $feature) $links[] = $feature['uri'] ?? null;
    $links[] = $post['embed']['external']['uri'] ?? null;
    return ['id'=>$id,'urls'=>fc_index_urls($links),'date'=>(string)($record['createdAt'] ?? '')];
}
function fc_index_apply(array &$s, array $page): void {
    foreach ($page['entries'] as $entry) {
        $id = $entry['id'];
        if ($entry['urls']) $s['entries'][$id] = ['urls'=>$entry['urls'],'date'=>$entry['date']];
        else unset($s['entries'][$id]); // A positively observed edit or visibility change, not age.
    }
}
/** Scan head until the previous anchor; separately backfill older pages. Both resumable. */
function fc_index_scan(array &$s, callable $fetch, int $budget, int $now, float $deadline, int &$examined = 0): int {
    $examined = 0;
    $s['last_refresh'] = $now;
    if ($s['pending'] === null) $s['pending'] = ['cursor'=>null,'target'=>null,'stop'=>$s['head']];
    while ($budget > 0 && microtime(true) < $deadline && $s['pending'] !== null) {
        $p = $s['pending'];
        $page = $fetch($p['cursor']); $budget--; $examined += $page['count'];
        fc_index_apply($s, $page);
        $p['target'] ??= $page['markers'][0] ?? null;
        $hit = $p['stop'] !== null && in_array($p['stop'], $page['markers'], true);
        if ($p['stop'] === null || $hit || $page['next'] === null) {
            // First page seeds both the head and the resumable archive walk.
            if ($p['stop'] === null && $s['head'] === null) {
                $s['backfill'] = $page['next'];
                $s['complete'] = false;
                if ($page['next'] === null) { $s['complete'] = true; $s['ever_complete'] = true; $s['last_full'] = $now; }
            }
            $s['head'] = $p['target'] ?? $s['head'];
            $s['pending'] = null;
        } else {
            if ($page['next'] === $p['cursor']) throw new RuntimeException('Pagination bloquée.');
            $p['cursor'] = $page['next']; $s['pending'] = $p;
        }
    }
    if ($s['complete'] && $now - $s['last_full'] >= FC_INDEX_RESCAN) {
        $s['complete'] = false; $s['backfill'] = null;
    }
    while ($budget > 0 && microtime(true) < $deadline && !$s['complete'] && $s['pending'] === null) {
        $cursor = $s['backfill'];
        $page = $fetch($cursor); $budget--; $examined += $page['count'];
        fc_index_apply($s, $page);
        if ($page['next'] === null) { $s['complete'] = true; $s['ever_complete'] = true; $s['last_full'] = $now; $s['backfill'] = null; }
        else {
            if ($page['next'] === $cursor) throw new RuntimeException('Pagination archive bloquée.');
            $s['backfill'] = $page['next'];
        }
    }
    return $examined;
}
function fc_index_refresh(string $network, callable $factory, int $coldPages, float $deadline): array {
    if (!in_array($network, ['mastodon','atproto'], true)) throw new InvalidArgumentException('Réseau invalide.');
    $dir = fc_index_directory();
    $state = fc_index_snapshot($dir, $network);
    $now = time(); $examined = 0; $error = false;
    if ($state && $now - (int)$state['last_refresh'] < (!empty($state['ever_complete']) ? FC_INDEX_REFRESH : FC_INDEX_BOOTSTRAP_REFRESH)) return [$state, 0, (bool)($state['refresh_error'] ?? false), 'warm'];
    $lock = fc_index_lock($dir . '/' . $network . '.lock', LOCK_EX | LOCK_NB);
    if (!$lock) {
        if (!$state) throw new RuntimeException('Initialisation index en cours.');
        return [$state, 0, true, 'busy'];
    }
    try {
        $state = fc_index_snapshot($dir, $network);
        if ($state && $now - (int)$state['last_refresh'] < (!empty($state['ever_complete']) ? FC_INDEX_REFRESH : FC_INDEX_BOOTSTRAP_REFRESH)) return [$state, 0, (bool)($state['refresh_error'] ?? false), 'warm'];
        $cold = !$state;
        $state = $state ?: fc_index_new_state();
        try {
            $fetch = $factory($state);
            $state['identity_changed'] = false;
            $examined = fc_index_scan($state, $fetch, $cold ? $coldPages : 3, $now, $deadline, $examined);
        } catch (Throwable $e) {
            $error = true; $state['last_refresh'] = $now;
            if ($e->getCode() === 409) $state['identity_changed'] = true;
            // Retry from the latest page after a bad cursor; retain all references.
            if ($e->getCode() === 400) { $state['pending'] = null; if (!$state['complete']) $state['backfill'] = null; }
            error_log('FederatedComments index ' . $network . ': ' . $e->getMessage());
        }
        $state['refresh_error'] = $error;
        fc_index_save($dir, $network, $state);
        return [$state, $examined, $error, $cold ? 'cold' : 'refresh'];
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
function fc_index_refs(array $state, string $article): array {
    if (!empty($state['identity_changed'])) return [];
    $refs = [];
    foreach ($state['entries'] ?? [] as $id=>$entry) if (in_array($article, $entry['urls'] ?? [], true)) $refs[] = ['id'=>(string)$id,'date'=>(string)($entry['date'] ?? '')];
    usort($refs, static fn($a,$b)=>((strtotime($b['date']) ?: 0) <=> (strtotime($a['date']) ?: 0)) ?: strcmp($b['id'],$a['id']));
    return array_column($refs, 'id');
}
