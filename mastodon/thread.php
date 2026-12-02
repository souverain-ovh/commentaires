<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../discussion-index.php';

define('MASTODON_HOST', fc_mastodon_host());
define('MASTODON_BASE_URL', fc_mastodon_base_url());
define('MASTODON_USERNAME', fc_mastodon_username());
define('MAX_POSTS_TO_SEARCH', fc_max_posts_to_search());
const PAGE_SIZE = 40;
const SEARCH_TIME_LIMIT = 20;
const MAX_THREADS = 40;

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

function respond(array $data, int $status = 200): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

function requireSameOriginAjax(): void
{
    $marker = (string)($_SERVER['HTTP_X_FEDERATED_COMMENTS_REQUEST'] ?? '');

    if (!hash_equals('1', $marker)) {
        respond([
            'ok' => false,
            'error' => 'Requête non autorisée.'
        ], 403);
    }

    $origin = rtrim(
        (string)($_SERVER['HTTP_ORIGIN'] ?? ''),
        '/'
    );

    if ($origin !== '' && $origin !== fc_site_origin()) {
        respond([
            'ok' => false,
            'error' => 'Origine non autorisée.'
        ], 403);
    }

    $fetchSite = strtolower(
        (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')
    );

    if (
        $fetchSite !== '' &&
        !in_array($fetchSite, ['same-origin', 'none'], true)
    ) {
        respond([
            'ok' => false,
            'error' => 'Contexte de requête non autorisé.'
        ], 403);
    }
}

function requireJsonRequest(): void
{
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);

    if ($contentLength > 4096) {
        respond([
            'ok' => false,
            'error' => 'Requête trop volumineuse.'
        ], 413);
    }

    $contentType = strtolower(
        trim(
            explode(
                ';',
                (string)($_SERVER['CONTENT_TYPE'] ?? '')
            )[0]
        )
    );

    if ($contentType !== 'application/json') {
        respond([
            'ok' => false,
            'error' => 'Type de contenu non pris en charge.'
        ], 415);
    }
}

function publicIp(string $ip): bool
{
    return fc_public_ip($ip);
}

function resolvePublicIp(string $host): ?string
{
    $type = DNS_A;

    if (defined('DNS_AAAA')) {
        $type |= DNS_AAAA;
    }

    $records = @dns_get_record($host, $type);
    $addresses = [];

    if (is_array($records)) {
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $addresses[] = (string)$record['ip'];
            }

            if (!empty($record['ipv6'])) {
                $addresses[] = (string)$record['ipv6'];
            }
        }
    }

    if (!$addresses) {
        $ipv4 = @gethostbynamel($host);

        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }
    }

    $addresses = array_values(array_unique($addresses));

    if (!$addresses) {
        return null;
    }

    foreach ($addresses as $ip) {
        if (!publicIp($ip)) {
            return null;
        }
    }

    foreach ($addresses as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $ip;
        }
    }

    return $addresses[0];
}

function curlResolveEntry(string $host, string $ip): string
{
    $address = str_contains($ip, ':')
        ? '[' . $ip . ']'
        : $ip;

    return $host . ':443:' . $address;
}

function mastodonGet(string $path, string $resolvedIp, float $deadline): array
{
    $remaining = (int)floor(($deadline - microtime(true)) * 1000);
    if ($remaining <= 0) {
        throw new RuntimeException('Délai de recherche dépassé.');
    }
    $url = MASTODON_BASE_URL . $path;

    $curl = curl_init($url);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_RESOLVE => [
            curlResolveEntry(MASTODON_HOST, $resolvedIp)
        ],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => min(8000, $remaining),
        CURLOPT_TIMEOUT_MS => $remaining,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => fc_user_agent(),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json'
        ]
    ];

    if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }

    curl_setopt_array($curl, $options);

    $body = fc_curl_exec_bounded($curl, 8_000_000);
    $error = curl_error($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    curl_close($curl);

    if ($body === false || $error !== '') {
        error_log('FederatedComments thread.php cURL: ' . $error);

        throw new RuntimeException(
            'Impossible de contacter Mastodon.'
        );
    }

    if ($status < 200 || $status >= 300) {
        error_log(
            'FederatedComments thread.php HTTP ' .
            $status . ' for ' . $path
        );

        throw new RuntimeException(
            'Mastodon a retourné une réponse inattendue.', $status
        );
    }

    $data = json_decode($body, true);

    if (!is_array($data)) {
        throw new RuntimeException(
            'Réponse Mastodon invalide.'
        );
    }

    return $data;
}

function normalizeArticleUrl(string $url): ?string
{
    return fc_normalize_article_url($url);
}

function statusContainsArticle(array $status, string $articleUrl): bool
{
    return fc_status_contains_article($status, $articleUrl);
}

/** Read all matching public roots within the existing search limit.
 *  Keep the newest root for publishing; never publish to multiple roots. */
function loadArticleDiscussions(string $articleUrl, string $accountId, callable $get): array
{
    $maxId = null;
    $examined = 0;
    $roots = [];
    $root = null;
    $descendants = [];
    $replyBytes = 0;
    $partial = false;
    $contexts = 0;
    $seenPages = [];
    $pages = 0;

    while ($examined < MAX_POSTS_TO_SEARCH && $pages < 40) {
        $pages++;
        $path = '/api/v1/accounts/' . rawurlencode($accountId) .
            '/statuses?limit=' . PAGE_SIZE . '&exclude_replies=true&exclude_reblogs=true';
        if ($maxId !== null) {
            $path .= '&max_id=' . rawurlencode($maxId);
        }
        try {
            $statuses = $get($path);
            if (!array_is_list($statuses)) {
                throw new RuntimeException('Liste Mastodon invalide.');
            }
        } catch (Throwable $error) {
            if (!$roots) { throw $error; }
            $partial = true;
            break;
        }
        if (!$statuses) { break; }
        foreach ($statuses as $status) {
            if ($examined >= MAX_POSTS_TO_SEARCH) { break; }
            $examined++;
            if (!is_array($status) || ($status['visibility'] ?? '') !== 'public' ||
                !fc_mastodon_root_matches_article($status, (string)($status['url'] ?? ''), $articleUrl)) {
                continue;
            }
            $id = (string)($status['id'] ?? '');
            if ($id === '' || fc_mastodon_status_id((string)$status['url']) !== $id || isset($roots[$id])) {
                continue;
            }
            $roots[$id] = true;
            $root ??= $status;
            if ($contexts >= MAX_THREADS) {
                $partial = true;
                continue;
            }
            $contexts++;
            try {
                $context = $get('/api/v1/statuses/' . rawurlencode($id) . '/context');
                if (!is_array($context['descendants'] ?? null)) {
                    throw new RuntimeException('Discussion Mastodon invalide.');
                }
                foreach ($context['descendants'] as $reply) {
                    // Do not republish non-listed, followers-only or direct replies on the website.
                    if (!is_array($reply) || ($reply['visibility'] ?? '') !== 'public' ||
                        empty($reply['id'])) { continue; }
                    $replyId = (string)$reply['id'];
                    if (isset($descendants[$replyId])) { continue; }
                    $size = strlen(json_encode($reply, JSON_INVALID_UTF8_SUBSTITUTE));
                    if ($replyBytes + $size > 6_000_000 || count($descendants) >= 5000) {
                        $partial = true;
                        continue;
                    }
                    $replyBytes += $size;
                    $descendants[$replyId] = $reply;
                }
            } catch (Throwable $error) {
                $partial = true;
                error_log('FederatedComments context: ' . $error->getMessage());
            }
        }
        $last = end($statuses);
        $lastId = is_array($last) ? (string)($last['id'] ?? '') : '';
        if ($lastId === '' || isset($seenPages[$lastId])) {
            $partial = true;
            break;
        }
        $seenPages[$lastId] = true;
        $maxId = $lastId;
        // A short filtered page need not be the last page. Continue until empty or bounded.
    }
    if ($pages >= 40 || $examined >= MAX_POSTS_TO_SEARCH) { $partial = true; }
    return [
        'ok' => true,
        'found' => $root !== null,
        'examined' => $examined,
        'matched' => count($roots),
        'partial' => $partial,
        'root' => $root,
        'context' => ['ancestors' => [], 'descendants' => array_values($descendants)]
    ];
}

/** Refresh account-wide references, then verify every matching root and fetch its current replies. */
function loadIndexedDiscussions(string $article, callable $get, ?callable $refreshGet = null): array
{
    $refreshGet ??= $get;
    [$index, $examined, $refreshError, $mode] = fc_index_refresh('mastodon',
        static function (array &$state) use ($refreshGet): callable {
            $get = $refreshGet;
            $account = $get('/api/v1/accounts/lookup?acct=' . rawurlencode(MASTODON_USERNAME));
            $accountId = (string)($account['id'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $accountId)) throw new RuntimeException('Compte Mastodon introuvable.');
            if ($state['author'] !== null && $state['author'] !== $accountId) throw new RuntimeException('Identité Mastodon modifiée.',409);
            $state['author'] = $accountId;
            return static function (?string $cursor) use ($get, $accountId): array {
                $path = '/api/v1/accounts/' . rawurlencode($accountId) . '/statuses?limit=' . PAGE_SIZE . '&exclude_replies=true&exclude_reblogs=true';
                if ($cursor !== null) $path .= '&max_id=' . rawurlencode($cursor);
                $posts = $get($path);
                if (!array_is_list($posts)) throw new RuntimeException('Liste Mastodon invalide.');
                $markers = []; $entries = [];
                foreach ($posts as $post) {
                    $id = (string)($post['id'] ?? '');
                    if (!is_array($post) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) throw new RuntimeException('Publication Mastodon invalide.');
                    $markers[] = $id;
                    $entry = fc_index_mastodon_entry($post);
                    if ($entry !== null) $entries[] = $entry;
                }
                return ['entries'=>$entries,'markers'=>$markers,'next'=>$markers ? end($markers) : null,'count'=>count($posts)];
            };
        }, max(1, min(25, (int)ceil(MAX_POSTS_TO_SEARCH / PAGE_SIZE))), microtime(true) + 10);
    $refs = fc_index_refs($index, $article);
    $partial = $refreshError || empty($index['ever_complete']) || $index['pending'] !== null;
    $root = null; $descendants = []; $replyBytes = 0; $matched = 0;
    foreach ($refs as $i=>$id) {
        if ($i >= MAX_THREADS) { $partial = true; break; }
        try {
            $status = $get('/api/v1/statuses/' . rawurlencode($id));
            if ((string)($status['id'] ?? '') !== $id || ($status['visibility'] ?? '') !== 'public' ||
                !fc_mastodon_root_matches_article($status, (string)($status['url'] ?? ''), $article)) continue;
            $root ??= $status; $matched++;
            $context = $get('/api/v1/statuses/' . rawurlencode($id) . '/context');
            if (!is_array($context['descendants'] ?? null)) throw new RuntimeException('Discussion Mastodon invalide.');
            foreach ($context['descendants'] as $reply) {
                if (!is_array($reply) || ($reply['visibility'] ?? '') !== 'public' || empty($reply['id'])) continue;
                $replyId = (string)$reply['id'];
                if (isset($descendants[$replyId])) continue;
                $size = strlen(json_encode($reply, JSON_INVALID_UTF8_SUBSTITUTE));
                if ($replyBytes + $size > 6_000_000 || count($descendants) >= 5000) { $partial = true; continue; }
                $replyBytes += $size; $descendants[$replyId] = $reply;
            }
        } catch (Throwable $e) {
            if (!in_array($e->getCode(), [401,403,404,410], true)) {
                $partial = true;
                error_log('FederatedComments indexed thread: ' . $e->getMessage());
            }
        }
    }
    return ['ok'=>true,'found'=>$root !== null,'examined'=>$examined,'matched'=>$matched,'partial'=>$partial,
        'index_mode'=>$mode,'index_complete'=>!empty($index['ever_complete']),'indexed_roots'=>count($index['entries']),
        'root'=>$root,'context'=>['ancestors'=>[],'descendants'=>array_values($descendants)]];
}

/** Local moderation: hide individual Mastodon replies, without altering the index. */
function fc_filter_moderated_replies(array $replies, string $directory): array
{
    // The moderation policy is deliberately outside the public web root.
    if (!is_dir($directory) || !is_readable($directory) || realpath($directory) !== $directory) {
        throw new RuntimeException('Dossier de modération privé indisponible.');
    }
    $file = $directory . '/moderation.json';
    if (is_link($file)) throw new RuntimeException('Fichier de modération invalide.');
    if (!file_exists($file)) return $replies;
    if (!is_file($file) || !is_readable($file)) throw new RuntimeException('Fichier de modération illisible.');
    $raw = file_get_contents($file, false, null, 0, 262145);
    if ($raw === false || strlen($raw) > 262144) throw new RuntimeException('Fichier de modération invalide.');
    $policy = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($policy) || !is_array($policy['mastodon'] ?? null) || !array_is_list($policy['mastodon'])) {
        throw new RuntimeException('Liste de modération invalide.');
    }
    $blocked = [];
    foreach ($policy['mastodon'] as $value) {
        if (!is_string($value) || $value === '' || strlen($value) > 2048) {
            throw new RuntimeException('Référence de modération invalide.');
        }
        $blocked[$value] = true;
    }
    return array_values(array_filter($replies, static function (array $reply) use ($blocked): bool {
        foreach (['id', 'uri', 'url'] as $key) {
            if (isset($reply[$key]) && is_string($reply[$key]) && isset($blocked[$reply[$key]])) return false;
        }
        return true;
    }));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond([
        'ok' => false,
        'error' => 'Méthode POST requise.'
    ], 405);
}

requireSameOriginAjax();
requireJsonRequest();

try {
    $input = fc_read_json_request(4096);
} catch (RuntimeException | InvalidArgumentException | LengthException $error) {
    respond([
        'ok' => false,
        'error' => $error->getMessage()
    ], in_array($error->getCode(), [400, 413, 415], true) ? $error->getCode() : 400);
}

$articleUrl = normalizeArticleUrl(
    trim((string)($input['article_url'] ?? ''))
);

if ($articleUrl === null || str_contains($articleUrl, '?')) {
    respond([
        'ok' => false,
        'error' => 'URL d’article invalide.'
    ], 400);
}

$resolvedIp = resolvePublicIp(MASTODON_HOST);

if ($resolvedIp === null) {
    respond([
        'ok' => false,
        'error' => 'Le serveur Mastodon ne peut pas être contacté de manière sûre.'
    ], 502);
}

try {
    $deadline = microtime(true) + SEARCH_TIME_LIMIT;
    $apiRequests = 0;
    $get = static function(string $path) use ($resolvedIp, $deadline, &$apiRequests): array {
        $apiRequests++; return mastodonGet($path, $resolvedIp, $deadline);
    };
    $refreshDeadline = min($deadline, microtime(true) + 10);
    $refreshGet = static function(string $path) use ($resolvedIp, $refreshDeadline, &$apiRequests): array {
        $apiRequests++; return mastodonGet($path, $resolvedIp, $refreshDeadline);
    };
    try {
        $result = loadIndexedDiscussions($articleUrl, $get, $refreshGet);
    } catch (Throwable $indexError) {
        // Missing or unwritable private directory: keep the previous functional implementation.
        error_log('FederatedComments index fallback: ' . $indexError->getMessage());
        $account = $get('/api/v1/accounts/lookup?acct=' . rawurlencode(MASTODON_USERNAME));
        $accountId = (string)($account['id'] ?? '');
        if ($accountId === '') throw new RuntimeException('Compte Mastodon introuvable.');
        $result = loadArticleDiscussions($articleUrl, $accountId, $get);
        $result['index_mode'] = 'fallback';
    }
    $moderationDir = fc_index_directory(true);
    if ($moderationDir !== null) {
        // Reject accidental reuse of an index belonging to another installation.
        fc_index_read($moderationDir);
        $result['context']['descendants'] = fc_filter_moderated_replies($result['context']['descendants'], $moderationDir);
    }
    $result['api_requests'] = $apiRequests;
    respond($result);
} catch (Throwable $error) {
    error_log('FederatedComments thread.php: ' . $error->getMessage());
    respond(['ok' => false, 'error' => 'Impossible de charger la discussion Mastodon.'], 502);
}
