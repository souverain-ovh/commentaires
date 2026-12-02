<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../discussion-index.php';

define('BSKY_HOST', (string)parse_url(fc_bluesky_api(), PHP_URL_HOST));
define('BSKY_PORT', (int)(parse_url(fc_bluesky_api(), PHP_URL_PORT) ?? 443));
define('BSKY_BASE_URL', fc_bluesky_api());
define('BSKY_HANDLE', fc_bluesky_handle());
define('PAGE_SIZE', (int)fc_config()['bluesky']['page_size']);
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

    return $host . ':' . BSKY_PORT . ':' . $address;
}

function blueskyGet(string $path, string $resolvedIp, float $deadline): array
{
    $remaining = (int)floor(($deadline - microtime(true)) * 1000);
    if ($remaining <= 0) {
        throw new RuntimeException('Délai de recherche dépassé.');
    }
    $url = BSKY_BASE_URL . $path;

    $curl = curl_init($url);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_RESOLVE => [
            curlResolveEntry(BSKY_HOST, $resolvedIp)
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
        error_log('FederatedComments atproto/index.php cURL: ' . $error);

        throw new RuntimeException(
            'Impossible de contacter Bluesky.'
        );
    }

    if ($status < 200 || $status >= 300) {
        error_log(
            'FederatedComments atproto/index.php HTTP ' .
            $status . ' for ' . $path
        );

        throw new RuntimeException(
            'Bluesky a retourné une réponse inattendue.', $status
        );
    }

    $data = json_decode($body, true);

    if (!is_array($data)) {
        throw new RuntimeException(
            'Réponse Bluesky invalide.'
        );
    }

    return $data;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['ok'=>false,'error'=>'Méthode POST requise.'],405);
requireSameOriginAjax(); requireJsonRequest();
try {
    $input = fc_read_json_request(4096);
    $article = fc_normalize_article_url(trim((string)($input['article_url'] ?? '')));
    if ($article === null || str_contains($article, '?')) throw new InvalidArgumentException('URL d’article invalide.',400);
} catch (RuntimeException | InvalidArgumentException | LengthException $e) {
    respond(['ok'=>false,'error'=>$e->getMessage()], in_array($e->getCode(),[400,413,415],true) ? $e->getCode() : 400);
}
$apiRequests = 0;
try {
    [$index,$examined,$refreshError,$mode] = fc_index_refresh('atproto',
        static function(array &$state) use (&$apiRequests): callable {
            $ip = resolvePublicIp(BSKY_HOST);
            if ($ip === null) throw new RuntimeException('AppView indisponible.');
            $deadline = microtime(true) + 10;
            $get = static function(string $path) use ($ip,$deadline,&$apiRequests): array {
                $apiRequests++; return blueskyGet($path,$ip,$deadline);
            };
            $profile = $get('/xrpc/app.bsky.actor.getProfile?actor=' . rawurlencode(BSKY_HANDLE));
            $did = (string)($profile['did'] ?? '');
            if (!preg_match('/^did:[a-z]+:[A-Za-z0-9._:%-]{1,2048}$/D',$did)) throw new RuntimeException('Identité ATProto invalide.');
            if ($state['author'] !== null && $state['author'] !== $did) throw new RuntimeException('Identité ATProto modifiée.',409);
            $state['author'] = $did;
            return static function(?string $cursor) use ($get,$did): array {
                $path = '/xrpc/app.bsky.feed.getAuthorFeed?actor=' . rawurlencode($did) . '&limit=' . PAGE_SIZE . '&filter=posts_no_replies';
                if ($cursor !== null) $path .= '&cursor=' . rawurlencode($cursor);
                $data = $get($path);
                if (!is_array($data['feed'] ?? null) || !array_is_list($data['feed'])) throw new RuntimeException('Fil Bluesky invalide.');
                $markers = []; $entries = [];
                foreach ($data['feed'] as $item) {
                    $uri = $item['post']['uri'] ?? null;
                    if (!is_string($uri) || $uri === '') throw new RuntimeException('Publication ATProto invalide.');
                    // A repost is not a root, but remains a stable feed pagination marker.
                    $markers[] = $uri . '|' . (string)($item['reason']['indexedAt'] ?? '');
                    $entry = fc_index_bsky_entry($item,$did);
                    if ($entry !== null) $entries[] = $entry;
                }
                $next = $data['cursor'] ?? null;
                if ($next === '') $next = null;
                if ($next !== null && (!is_string($next) || strlen($next) > 4096 || !$markers)) throw new RuntimeException('Curseur ATProto invalide.');
                return ['entries'=>$entries,'markers'=>$markers,'next'=>$next,'count'=>count($data['feed'])];
            };
        }, max(1, min(10, (int)ceil(fc_max_posts_to_search() / PAGE_SIZE))), microtime(true)+10);
    $refs = fc_index_refs($index,$article);
    $partial = $refreshError || empty($index['ever_complete']) || $index['pending'] !== null || count($refs) > MAX_THREADS;
    respond(['ok'=>true,'author'=>$index['author'],'roots'=>array_slice($refs,0,MAX_THREADS),
        'examined'=>$examined,'matched'=>count($refs),'partial'=>$partial,'index_mode'=>$mode,
        'index_complete'=>!empty($index['ever_complete']),'indexed_roots'=>count($index['entries']),'api_requests'=>$apiRequests]);
} catch (Throwable $e) {
    error_log('FederatedComments ATProto index fallback: ' . $e->getMessage());
    respond(['ok'=>false,'fallback'=>true,'error'=>'Index privé indisponible.'],503);
}
