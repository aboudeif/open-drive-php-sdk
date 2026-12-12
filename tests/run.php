<?php

declare(strict_types=1);

/**
 * Self-contained test runner — no PHPUnit, no Composer, no network.
 *
 *   php tests/run.php
 *
 * The client is exercised through its injectable transport against
 * FakeOpenDriveServer below, an in-PHP implementation of the API
 * contract (envelope, DTO shapes, tus create/PATCH/HEAD/poll, error
 * bodies) mirroring crates/server/src/routes/{files,shares,tus}.rs.
 * Exits 0 when every check passes, 1 otherwise.
 */

use OpenDrive\OpenDriveClient;
use OpenDrive\OpenDriveException;

// Tiny PSR-4 autoloader so the tests run without `composer install`.
// (With Composer, vendor/autoload.php does this instead.)
spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenDrive\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// ---------------------------------------------------------------------
// Fake server
// ---------------------------------------------------------------------

final class FakeOpenDriveServer
{
    /** @var list<array<string, mixed>> Every request received, in order. */
    public array $requests = [];

    /** When true, the first tus PATCH stores its chunk but answers 409. */
    public bool $conflictOnFirstPatch = false;

    /** When true, the final tus PATCH carries X-File-Id (no polling). */
    public bool $fileIdHeaderOnComplete = false;

    /** Status answers for GET /uploads/{id} before completion. */
    public int $processingPolls = 0;

    /** When true, the upload status poll reports `failed`. */
    public bool $failUpload = false;

    /** @var array<string, array<string, mixed>> tus sessions by id. */
    public array $uploads = [];

    private int $uploadSeq = 0;
    private bool $conflictSpent = false;

    /** @param array<string, mixed> $request */
    public function __invoke(array $request): array
    {
        $this->requests[] = $request;
        $method = strtoupper((string) $request['method']);
        $parts = parse_url((string) $request['url']);
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);
        $headers = [];
        foreach (($request['headers'] ?? []) as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }

        // Auth: every route requires the API key header.
        if (($headers['x-api-key'] ?? '') !== 'test-api-key') {
            return self::error(401, 'unauthorized');
        }

        if ($method === 'GET' && $path === '/api/v1/me') {
            return self::envelope(['user' => [
                'id' => 'user-1', 'email' => 'a@example.com',
                'display_name' => 'Abdullah', 'role' => 'admin',
                'quota_bytes' => null, 'locale' => 'en', 'theme' => 'light',
                'compression_preset' => 'balanced', 'avatar_url' => null,
                'created_at' => 1000, 'updated_at' => 2000,
            ]]);
        }
        if ($method === 'GET' && $path === '/api/v1/storage/usage') {
            return self::envelope(['storage' => [
                'used_bytes' => 123, 'versions_bytes' => 45,
                'by_category' => ['image' => 100, 'video' => 0, 'audio' => 0, 'other' => 23],
                'calculated_at' => 3000, 'total_bytes' => 107374182400,
                'quota_user_editable' => true,
            ]]);
        }
        if ($method === 'GET' && $path === '/api/v1/nodes') {
            $items = [[
                'id' => 'file-1', 'folder_id' => 'root-1', 'owner_id' => 'user-1',
                'name' => 'report.pdf', 'kind' => 'file',
                'mime_type' => 'application/pdf', 'category' => 'other',
                'size_bytes' => 42, 'version' => 1, 'is_deleted' => false,
                'created_at' => 1000, 'updated_at' => 1000,
            ]];
            return [
                'status' => 200,
                'headers' => ['Content-Type' => 'application/json', 'X-Request-Id' => 'req-list'],
                'body' => (string) json_encode([
                    'data' => $items,
                    'meta' => ['request_id' => 'req-list', 'next_page_token' => 'tok-2'],
                ]),
            ];
        }
        if ($method === 'GET' && preg_match('#^/api/v1/nodes/([^/]+)$#', $path, $m) === 1) {
            if ($m[1] === 'missing') {
                return self::error(404, 'not_found');
            }
            return self::envelope([
                'id' => $m[1], 'parent_id' => null, 'owner_id' => 'user-1',
                'name' => 'Docs', 'kind' => 'folder', 'version' => 3,
                'child_count' => 2, 'size_bytes' => 42, 'is_deleted' => false,
                'created_at' => 1000, 'updated_at' => 1000,
            ]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/v1/nodes/([^/]+)$#', $path) === 1) {
            return ['status' => 204, 'headers' => ['X-Request-Id' => 'req-del'], 'body' => ''];
        }
        if ($method === 'POST' && $path === '/api/v1/folders') {
            $body = json_decode((string) $request['body'], true);
            if (($body['kind'] ?? '') !== 'folder' || empty($body['name'])) {
                return self::error(422, 'validation_failed', 'file.invalid_create');
            }
            return self::envelope([
                'id' => 'folder-9', 'parent_id' => $body['parent_id'] ?? null,
                'owner_id' => 'user-1', 'name' => $body['name'], 'kind' => 'folder',
                'version' => 1, 'child_count' => 0, 'size_bytes' => 0,
                'is_deleted' => false, 'created_at' => 1000, 'updated_at' => 1000,
            ], 201);
        }
        if ($method === 'POST' && $path === '/api/v1/files') {
            $fields = $request['multipart'] ?? [];
            $file = $fields['file'] ?? null;
            if (!is_array($file) || !isset($file['path'], $file['filename'])) {
                return self::error(422, 'validation_failed', 'upload.missing_file');
            }
            return self::envelope([
                'id' => 'file-small', 'folder_id' => $fields['parent_id'] ?? 'root-1',
                'owner_id' => 'user-1', 'name' => $file['filename'], 'kind' => 'file',
                'mime_type' => $file['mime'] ?? null, 'category' => 'other',
                'size_bytes' => filesize((string) $file['path']), 'version' => 1,
                'is_deleted' => false, 'created_at' => 1000, 'updated_at' => 1000,
            ], 201);
        }
        if ($method === 'GET' && preg_match('#^/api/v1/files/([^/]+)/download$#', $path, $m) === 1) {
            if ($m[1] === 'missing') {
                return self::error(404, 'not_found');
            }
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Disposition' => 'attachment; filename="report.pdf"',
                    'X-Request-Id' => 'req-dl',
                ],
                'body' => "file-bytes\x00\x01",
            ];
        }
        if ($method === 'POST' && $path === '/api/v1/shares') {
            $body = json_decode((string) $request['body'], true);
            return self::envelope([
                'id' => 'share-1', 'token' => 'tok-abc',
                'url' => 'https://drive.example.com/s/tok-abc',
                'role' => $body['role'] ?? 'viewer',
                'label' => $body['label'] ?? null,
                'has_password' => !empty($body['password']),
                'expires_at' => $body['expires_at'] ?? null,
                'download_limit' => $body['download_limit'] ?? null,
                'hide_download' => $body['hide_download'] ?? false,
                'created_at' => 1000,
            ]);
        }
        if ($method === 'GET' && $path === '/api/v1/search') {
            return [
                'status' => 200,
                'headers' => ['Content-Type' => 'application/json', 'X-Request-Id' => 'req-search'],
                'body' => (string) json_encode([
                    'data' => [[
                        'id' => 'file-1', 'folder_id' => 'root-1', 'name' => 'report.pdf',
                        'name_highlight' => '<b>report</b>.pdf', 'excerpt' => 'quarterly report',
                        'category' => 'other', 'mime' => 'application/pdf',
                        'updated_at_ms' => 1000, 'created_at_ms' => 1000,
                        'indexed' => true, 'thumbnail_status' => 'none',
                    ]],
                    'meta' => ['request_id' => 'req-search', 'next_page_token' => null],
                ]),
            ];
        }
        if ($method === 'POST' && $path === '/api/v1/tokens/upload') {
            $body = json_decode((string) $request['body'], true);
            return self::envelope([
                'token' => 'jwt-xyz', 'token_type' => 'Bearer',
                'expires_at' => 9999, 'expires_in_secs' => 3600,
                'folder_id' => $body['folder_id'] ?? '',
                'operations' => $body['operations'] ?? ['upload'],
            ]);
        }

        // --- tus ---
        if ($method === 'POST' && $path === '/api/v1/uploads') {
            if (($headers['tus-resumable'] ?? '') !== '1.0.0') {
                return self::error(412, 'tus.unsupported_version');
            }
            $metadata = [];
            foreach (explode(',', (string) ($headers['upload-metadata'] ?? '')) as $pair) {
                $kv = explode(' ', trim($pair), 2);
                if (count($kv) === 2) {
                    $metadata[$kv[0]] = base64_decode($kv[1], true);
                }
            }
            if (empty($metadata['filename'])) {
                return self::error(422, 'validation_failed', 'tus.missing_filename');
            }
            $id = 'upload-' . (++$this->uploadSeq);
            $this->uploads[$id] = [
                'length' => (int) ($headers['upload-length'] ?? 0),
                'offset' => 0,
                'metadata' => $metadata,
                'body' => '',
                'polls' => 0,
            ];
            return [
                'status' => 201,
                'headers' => [
                    // Deliberately a different host than the client's
                    // base URL: the server builds Location from its
                    // configured public_url. The client must extract
                    // only the id and stay on its configured base URL.
                    'Location' => 'https://public.example.net/api/v1/uploads/' . $id,
                    'Upload-Offset' => '0',
                    'Tus-Resumable' => '1.0.0',
                    'X-Request-Id' => 'req-tus-create',
                ],
                'body' => '',
            ];
        }
        if (preg_match('#^/api/v1/uploads/([^/]+)$#', $path, $m) === 1 && isset($this->uploads[$m[1]])) {
            $id = $m[1];
            if ($method === 'HEAD') {
                return [
                    'status' => 200,
                    'headers' => [
                        'Upload-Offset' => (string) $this->uploads[$id]['offset'],
                        'Upload-Length' => (string) $this->uploads[$id]['length'],
                        'Tus-Resumable' => '1.0.0',
                        'X-Request-Id' => 'req-tus-head',
                    ],
                    'body' => '',
                ];
            }
            if ($method === 'PATCH') {
                if (($headers['content-type'] ?? '') !== 'application/offset+octet-stream') {
                    return self::error(415, 'tus.invalid_content_type');
                }
                $chunk = (string) $request['body'];
                if ($this->conflictOnFirstPatch && !$this->conflictSpent) {
                    // The chunk landed but the response was "lost":
                    // store it, then answer 409 so the client HEADs.
                    $this->conflictSpent = true;
                    $this->uploads[$id]['body'] .= $chunk;
                    $this->uploads[$id]['offset'] += strlen($chunk);
                    return self::error(409, 'offset_mismatch');
                }
                $offset = (int) ($headers['upload-offset'] ?? -1);
                if ($offset !== $this->uploads[$id]['offset']) {
                    return self::error(409, 'offset_mismatch');
                }
                $this->uploads[$id]['body'] .= $chunk;
                $this->uploads[$id]['offset'] += strlen($chunk);
                $responseHeaders = [
                    'Upload-Offset' => (string) $this->uploads[$id]['offset'],
                    'Tus-Resumable' => '1.0.0',
                    'X-Request-Id' => 'req-tus-patch',
                ];
                if ($this->uploads[$id]['offset'] >= $this->uploads[$id]['length']
                    && $this->fileIdHeaderOnComplete) {
                    $responseHeaders['X-File-Id'] = 'file-tus-1';
                }
                return ['status' => 204, 'headers' => $responseHeaders, 'body' => ''];
            }
            if ($method === 'GET') {
                $this->uploads[$id]['polls']++;
                if ($this->failUpload) {
                    return self::envelope([
                        'id' => $id, 'status' => 'failed', 'file_id' => null,
                        'upload_length' => $this->uploads[$id]['length'],
                        'upload_offset' => $this->uploads[$id]['offset'],
                    ]);
                }
                $done = $this->uploads[$id]['offset'] >= $this->uploads[$id]['length']
                    && $this->uploads[$id]['polls'] > $this->processingPolls;
                return self::envelope([
                    'id' => $id,
                    'status' => $done ? 'completed' : 'processing',
                    'file_id' => $done ? 'file-tus-1' : null,
                    'upload_length' => $this->uploads[$id]['length'],
                    'upload_offset' => $this->uploads[$id]['offset'],
                ]);
            }
        }

        return self::error(404, 'not_found');
    }

    /** @return list<array<string, mixed>> Requests matching method + path suffix. */
    public function find(string $method, string $pathSuffix): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $r): bool => strtoupper((string) $r['method']) === $method
                && str_ends_with((string) parse_url((string) $r['url'], PHP_URL_PATH), $pathSuffix),
        ));
    }

    private static function envelope(array $data, int $status = 200): array
    {
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json', 'X-Request-Id' => 'req-1'],
            'body' => (string) json_encode(['data' => $data, 'meta' => ['request_id' => 'req-1']]),
        ];
    }

    private static function error(int $status, string $code, ?string $detail = null): array
    {
        $error = ['code' => $code, 'message' => $detail ?? $code, 'request_id' => 'req-err'];
        if ($detail !== null) {
            $error['details'] = ['detail' => $detail];
        }
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json', 'X-Request-Id' => 'req-err'],
            'body' => (string) json_encode(['error' => $error]),
        ];
    }
}

// ---------------------------------------------------------------------
// Tiny assertion harness
// ---------------------------------------------------------------------

$checks = 0;
$failures = 0;

function check(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if ($condition) {
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        echo "  FAIL {$label}\n";
    }
}

function checkThrows(callable $fn, string $label, ?string $errorCode = null, ?int $status = null): void
{
    try {
        $fn();
        check(false, $label . ' (no exception thrown)');
    } catch (OpenDriveException $e) {
        $ok = ($errorCode === null || $e->errorCode === $errorCode)
            && ($status === null || $e->status === $status);
        check($ok, $label . " (code={$e->errorCode}, status={$e->status})");
    }
}

function tempFile(string $contents, string $name = 'hello.txt'): string
{
    $dir = sys_get_temp_dir() . '/open-drive-php-sdk-tests';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir . '/' . $name;
    file_put_contents($path, $contents);
    return $path;
}

function client(FakeOpenDriveServer $server, array $options = []): OpenDriveClient
{
    // Trailing /api/v1 on the base URL must be tolerated.
    return new OpenDriveClient(
        'https://drive.example.com/api/v1/',
        'test-api-key',
        $server,
        array_merge(['chunkSize' => 4, 'pollIntervalMs' => 1, 'pollTimeoutMs' => 5000], $options),
    );
}

// ---------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------

echo "identity, storage, browsing\n";
$server = new FakeOpenDriveServer();
$client = client($server);

$me = $client->me();
check($me['email'] === 'a@example.com' && $me['display_name'] === 'Abdullah', 'me() unwraps data.user');

$usage = $client->storageUsage();
check($usage['used_bytes'] === 123 && $usage['by_category']['image'] === 100, 'storageUsage() unwraps data.storage');

$page = $client->list('folder-1', ['sort' => 'name', 'order' => 'asc', 'pageSize' => 10]);
check($page['items'][0]['name'] === 'report.pdf' && $page['items'][0]['kind'] === 'file', 'list() returns items');
check($page['nextPageToken'] === 'tok-2', 'list() returns meta next_page_token as nextPageToken');
$listRequest = $server->find('GET', '/api/v1/nodes')[0];
check(
    str_contains((string) $listRequest['url'], 'parent_id=folder-1')
    && str_contains((string) $listRequest['url'], 'page_size=10')
    && str_contains((string) $listRequest['url'], 'sort=name'),
    'list() builds the query string (camelCase pageSize mapped)',
);

$node = $client->getNode('folder-1');
check($node['kind'] === 'folder' && $node['child_count'] === 2, 'getNode() returns the node DTO');

$folder = $client->createFolder('Invoices', 'folder-1');
check($folder['id'] === 'folder-9' && $folder['parent_id'] === 'folder-1', 'createFolder() returns the folder DTO');
$folderBody = json_decode((string) $server->find('POST', '/api/v1/folders')[0]['body'], true);
check($folderBody === ['kind' => 'folder', 'name' => 'Invoices', 'parent_id' => 'folder-1'], 'createFolder() sends kind=folder');

$hits = $client->search('report', ['page_size' => 5]);
check($hits['items'][0]['excerpt'] === 'quarterly report' && $hits['nextPageToken'] === null, 'search() returns hits + null token at the end');
check(str_contains((string) $server->find('GET', '/api/v1/search')[0]['url'], 'q=report'), 'search() sends q');

$client->deleteNode('file-1');
check(count($server->find('DELETE', '/api/v1/nodes/file-1')) === 1, 'deleteNode() issues DELETE (204)');

$allKeyed = array_reduce(
    $server->requests,
    static fn (bool $carry, array $r): bool => $carry && (($r['headers']['X-API-Key'] ?? '') === 'test-api-key'),
    true,
);
check($allKeyed, 'every request carries X-API-Key');
check(
    !str_contains((string) json_encode(array_column($server->requests, 'url')), 'test-api-key'),
    'the API key never appears in a URL',
);

echo "shares, tokens, downloads, small upload\n";
$share = $client->createShareLink([
    'file_id' => 'file-1', 'role' => 'viewer', 'password' => 'secret',
    'expires_at' => 1893456000000, 'download_limit' => 5,
    'label' => 'For the client', 'hide_download' => true,
]);
check($share['url'] === 'https://drive.example.com/s/tok-abc' && $share['has_password'] === true, 'createShareLink() returns token + url');
$shareBody = json_decode((string) $server->find('POST', '/api/v1/shares')[0]['body'], true);
check(
    $shareBody['file_id'] === 'file-1' && $shareBody['expires_at'] === 1893456000000
    && $shareBody['download_limit'] === 5 && $shareBody['hide_download'] === true,
    'createShareLink() sends the documented body fields',
);
$shareDefault = $client->createShareLink(['folder_id' => 'folder-1']);
check($shareDefault['role'] === 'viewer', 'createShareLink() defaults role to viewer');

$token = $client->createUploadToken('folder-1', ['upload'], 600);
check($token['token'] === 'jwt-xyz' && $token['folder_id'] === 'folder-1', 'createUploadToken() returns the minted token');
$tokenBody = json_decode((string) $server->find('POST', '/api/v1/tokens/upload')[0]['body'], true);
check($tokenBody === ['folder_id' => 'folder-1', 'operations' => ['upload'], 'lifetime_secs' => 600], 'createUploadToken() sends folder/operations/lifetime');

check($client->download('file-1') === "file-bytes\x00\x01", 'download() returns raw bytes');
$downloadPath = tempFile('', 'downloaded.bin');
$client->downloadToFile('file-1', $downloadPath);
check(file_get_contents($downloadPath) === "file-bytes\x00\x01", 'downloadToFile() writes the bytes');

$smallPath = tempFile('small contents', 'small.txt');
$small = $client->uploadSmall($smallPath, 'folder-1');
check($small['id'] === 'file-small' && $small['folder_id'] === 'folder-1', 'uploadSmall() returns the file DTO');
$multipart = $server->find('POST', '/api/v1/files')[0]['multipart'];
check(
    ($multipart['parent_id'] ?? '') === 'folder-1'
    && ($multipart['file']['filename'] ?? '') === 'small.txt'
    && ($multipart['file']['path'] ?? '') === $smallPath,
    'uploadSmall() sends multipart file + parent_id fields',
);

echo "error mapping & client-side validation\n";
checkThrows(static fn () => $client->getNode('missing'), 'getNode(missing) maps the error envelope', 'not_found', 404);
try {
    $client->getNode('missing');
} catch (OpenDriveException $e) {
    check($e->requestId === 'req-err', 'exception carries the server request id');
    check(!str_contains($e->getMessage(), 'test-api-key'), 'exception message never contains the API key');
}
checkThrows(static fn () => $client->download('missing'), 'download(missing) maps the JSON error on a raw endpoint', 'not_found', 404);
checkThrows(static fn () => $client->createShareLink([]), 'createShareLink() without a target is rejected client-side', 'invalid_argument', 0);
checkThrows(
    static fn () => $client->createShareLink(['file_id' => 'a', 'folder_id' => 'b']),
    'createShareLink() with both targets is rejected client-side',
    'invalid_argument',
    0,
);
checkThrows(
    static fn () => $client->createShareLink(['file_id' => 'a', 'role' => 'owner']),
    'createShareLink() with an unknown role is rejected client-side',
    'invalid_argument',
    0,
);
checkThrows(static fn () => new OpenDriveClient('', 'k'), 'empty base URL is rejected', 'invalid_argument', 0);
checkThrows(static fn () => new OpenDriveClient('https://x.example', ''), 'empty API key is rejected', 'invalid_argument', 0);
checkThrows(static fn () => $client->uploadFile('/no/such/file.bin'), 'uploadFile() of a missing file is rejected', 'invalid_argument', 0);

echo "tus upload: chunks + polling\n";
$server = new FakeOpenDriveServer();
$server->processingPolls = 2; // two `processing` answers, then completed
$client = client($server);
$contents = '0123456789ABCDEF'; // 16 bytes, 4-byte chunks → 4 PATCHes
$uploadPath = tempFile($contents, 'report final.pdf');
$progress = [];
$result = $client->uploadFile($uploadPath, 'folder-1', static function (int $done, int $total) use (&$progress): void {
    $progress[] = [$done, $total];
});
check($result === ['file_id' => 'file-tus-1', 'upload_id' => 'upload-1', 'name' => 'report final.pdf', 'size_bytes' => 16], 'uploadFile() returns file_id/upload_id/name/size_bytes');
check(count($server->find('PATCH', '/api/v1/uploads/upload-1')) === 4, 'uploadFile() PATCHes one chunk per chunkSize');
check($server->uploads['upload-1']['body'] === $contents, 'server reassembled the exact file bytes');
check($progress === [[4, 16], [8, 16], [12, 16], [16, 16]], 'progress callback fires after each chunk');
$create = $server->find('POST', '/api/v1/uploads')[0];
check(
    ($create['headers']['Upload-Length'] ?? '') === '16'
    && ($create['headers']['Tus-Resumable'] ?? '') === '1.0.0'
    && str_contains((string) ($create['headers']['Upload-Metadata'] ?? ''), 'filename ' . base64_encode('report final.pdf'))
    && str_contains((string) ($create['headers']['Upload-Metadata'] ?? ''), 'parent_id ' . base64_encode('folder-1')),
    'tus creation sends Upload-Length + base64 filename/parent_id metadata',
);
$patch = $server->find('PATCH', '/api/v1/uploads/upload-1')[0];
check(
    ($patch['headers']['Content-Type'] ?? '') === 'application/offset+octet-stream'
    && ($patch['headers']['Upload-Offset'] ?? '') === '0',
    'tus PATCH sends offset content type + Upload-Offset',
);
check(count($server->find('GET', '/api/v1/uploads/upload-1')) === 3, 'uploadFile() polls until completed (2 processing + 1 completed)');
$followUpsOnBaseUrl = array_reduce(
    array_merge(
        $server->find('PATCH', '/api/v1/uploads/upload-1'),
        $server->find('GET', '/api/v1/uploads/upload-1'),
    ),
    static fn (bool $carry, array $r): bool => $carry
        && str_starts_with((string) $r['url'], 'https://drive.example.com/'),
    true,
);
check($followUpsOnBaseUrl, 'tus follow-ups stay on the configured base URL (foreign Location host not followed)');

echo "tus upload: 409 resume via HEAD\n";
$server = new FakeOpenDriveServer();
$server->conflictOnFirstPatch = true;
$client = client($server);
$result = $client->uploadFile($uploadPath);
check($result['file_id'] === 'file-tus-1', 'uploadFile() completes after a 409');
check(count($server->find('HEAD', '/api/v1/uploads/upload-1')) === 1, 'a 409 triggers exactly one HEAD resume');
check($server->uploads['upload-1']['body'] === $contents, 'resumed upload reassembled the exact bytes (no duplicated chunk)');

echo "tus upload: X-File-Id header skips polling\n";
$server = new FakeOpenDriveServer();
$server->fileIdHeaderOnComplete = true;
$client = client($server);
$result = $client->uploadFile($uploadPath);
check($result['file_id'] === 'file-tus-1', 'uploadFile() uses the X-File-Id header');
check(count($server->find('GET', '/api/v1/uploads/upload-1')) === 0, 'no status polling when X-File-Id is present');

echo "tus upload: failure + zero-byte fallback\n";
$server = new FakeOpenDriveServer();
$server->failUpload = true;
$client = client($server);
checkThrows(static fn () => $client->uploadFile($uploadPath), 'a failed upload status throws', 'upload_failed');

$server = new FakeOpenDriveServer();
$client = client($server);
$emptyPath = tempFile('', 'empty.txt');
$result = $client->uploadFile($emptyPath, 'folder-1');
check(
    $result['file_id'] === 'file-small' && $result['upload_id'] === null && $result['size_bytes'] === 0,
    'zero-byte uploadFile() falls back to multipart with the same shape',
);
check(count($server->find('POST', '/api/v1/uploads')) === 0, 'zero-byte upload never starts a tus session');

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
