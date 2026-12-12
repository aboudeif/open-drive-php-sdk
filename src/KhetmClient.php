<?php

declare(strict_types=1);

namespace Khetm;

/**
 * Server-to-server client for a self-hosted Khetm instance.
 *
 * Plain PHP, zero dependencies (ext-curl + ext-json), no framework
 * coupling — drop it into Laravel, Symfony, WordPress or a bare script.
 *
 *   $client = new KhetmClient('https://khetm.example.com', $apiKey);
 *   $result = $client->uploadFile('/path/to/report.pdf');
 *   $share  = $client->createShareLink(['file_id' => $result['file_id']]);
 *   echo $share['url'];
 *
 * Authentication is the `X-API-Key` header on every request. The key is
 * held in memory only: it is never logged, never put in a URL and never
 * included in an exception message. Never expose it to a browser — for
 * browser embedding, mint a short-lived upload token with
 * {@see self::createUploadToken()} and use the JS SDK
 * (`sdk/khetm-sdk.js` in the Khetm repository).
 *
 * Return shapes are associative arrays mirroring the server DTOs
 * (snake_case keys exactly as the API sends them), so new server fields
 * reach you without an SDK update. Each method documents its keys.
 * Failures throw {@see KhetmException}.
 */
final class KhetmClient
{
    /** API mount point on the server. */
    public const API_PREFIX = '/api/v1';

    /** tus protocol version sent on every tus request. */
    public const TUS_VERSION = '1.0.0';

    /** User-Agent sent with every request (identifies the SDK). */
    public const USER_AGENT = 'khetm-php-sdk';

    /** Bytes per tus PATCH chunk (1 MiB, same as the JS SDK). */
    public const DEFAULT_CHUNK_SIZE_BYTES = 1024 * 1024;

    /** Milliseconds between upload-status polls. */
    public const DEFAULT_POLL_INTERVAL_MS = 1000;

    /** Milliseconds before polling for upload completion gives up (5 min). */
    public const DEFAULT_POLL_TIMEOUT_MS = 5 * 60 * 1000;

    /** Default per-request HTTP timeout, in seconds. */
    public const DEFAULT_TIMEOUT_SECS = 60;

    /**
     * How many consecutive 409 offset-mismatch resumes may make no
     * progress before the upload is declared stalled. A resume that
     * advances the offset resets the counter.
     */
    public const MAX_STALLED_RESUMES = 5;

    /** Share roles accepted by {@see self::createShareLink()}. */
    public const SHARE_ROLES = ['viewer', 'editor', 'uploader'];

    /** Default role for a new share link. */
    public const DEFAULT_SHARE_ROLE = 'viewer';

    /** Operations a minted upload token may carry. */
    public const UPLOAD_OPERATIONS = ['upload'];

    // HTTP statuses the client branches on.
    private const HTTP_OK = 200;
    private const HTTP_CREATED = 201;
    private const HTTP_NO_CONTENT = 204;
    private const HTTP_NOT_FOUND = 404;
    private const HTTP_CONFLICT = 409;

    /** Server origin, no trailing slash, no API prefix. */
    private readonly string $baseUrl;

    /** The API key. Memory-only; never logged or put in a URL. */
    private readonly string $apiKey;

    /** @var \Closure(array<string, mixed>): array{status: int, headers: array<string, string>, body: string} */
    private readonly \Closure $transport;

    private readonly int $chunkSizeBytes;
    private readonly int $pollIntervalMs;
    private readonly int $pollTimeoutMs;
    private readonly int $timeoutSecs;

    /**
     * @param string        $baseUrl   Server origin, e.g.
     *                                 `https://khetm.example.com`. A trailing
     *                                 slash or a trailing `/api/v1` is
     *                                 tolerated and stripped.
     * @param string        $apiKey    API key created in Khetm settings.
     *                                 Scopes needed depend on the methods you
     *                                 call (see the README table).
     * @param callable|null $transport Injectable HTTP transport for tests or
     *                                 a custom HTTP stack; see
     *                                 {@see CurlTransport} for the contract.
     *                                 Defaults to the cURL implementation.
     * @param array{chunkSize?: int, pollIntervalMs?: int, pollTimeoutMs?: int, timeoutSecs?: int} $options
     *                                 Overrides for the DEFAULT_* constants.
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        ?callable $transport = null,
        array $options = [],
    ) {
        $baseUrl = rtrim(trim($baseUrl), '/');
        if (str_ends_with($baseUrl, self::API_PREFIX)) {
            $baseUrl = substr($baseUrl, 0, -strlen(self::API_PREFIX));
        }
        if ($baseUrl === '') {
            throw new KhetmException(
                'KhetmClient requires a non-empty base URL',
                0,
                'invalid_argument',
            );
        }
        if (trim($apiKey) === '') {
            throw new KhetmException(
                'KhetmClient requires a non-empty API key',
                0,
                'invalid_argument',
            );
        }
        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->transport = \Closure::fromCallable($transport ?? new CurlTransport());
        $this->chunkSizeBytes = self::positiveOption($options, 'chunkSize', self::DEFAULT_CHUNK_SIZE_BYTES);
        $this->pollIntervalMs = self::positiveOption($options, 'pollIntervalMs', self::DEFAULT_POLL_INTERVAL_MS);
        $this->pollTimeoutMs = self::positiveOption($options, 'pollTimeoutMs', self::DEFAULT_POLL_TIMEOUT_MS);
        $this->timeoutSecs = self::positiveOption($options, 'timeoutSecs', self::DEFAULT_TIMEOUT_SECS);
    }

    // ------------------------------------------------------------------
    // Identity & storage
    // ------------------------------------------------------------------

    /**
     * The API key owner's profile — a cheap "is my key valid?" check.
     * Works with any authenticated key, whatever its scopes.
     *
     * @return array<string, mixed> Keys: id, email, display_name, role,
     *                              quota_bytes (?int), locale, theme,
     *                              compression_preset, avatar_url (?string),
     *                              created_at, updated_at (epoch ms).
     */
    public function me(): array
    {
        $data = $this->jsonData('GET', '/me');
        $user = $data['user'] ?? $data;
        return is_array($user) ? $user : [];
    }

    /**
     * Storage usage and the effective quota cap.
     * Requires the `files:read` scope.
     *
     * @return array<string, mixed> Keys: used_bytes, versions_bytes,
     *                              by_category {image, video, audio, other},
     *                              calculated_at (epoch ms), total_bytes
     *                              (effective cap), quota_user_editable.
     */
    public function storageUsage(): array
    {
        $data = $this->jsonData('GET', '/storage/usage');
        $storage = $data['storage'] ?? $data;
        return is_array($storage) ? $storage : [];
    }

    // ------------------------------------------------------------------
    // Browsing
    // ------------------------------------------------------------------

    /**
     * List one folder's children (the root folder when $parentId is null).
     * Requires the `files:read` scope.
     *
     * @param array<string, mixed> $options Server query parameters:
     *        category, classification, genre, artist, album, scope
     *        (`folder`|`all`), sort (`created_at`|`updated_at`|`name`|`size`),
     *        order (`asc`|`desc`), page_size, page_token. The camelCase
     *        aliases pageSize / pageToken are also accepted.
     * @return array{items: list<array<string, mixed>>, nextPageToken: ?string}
     *         Each item is a flat node DTO with a `kind` discriminator
     *         (`file`|`folder`): id, name, kind, created_at, updated_at,
     *         version, is_deleted, capabilities, plus file fields
     *         (folder_id, mime_type, category, size_bytes, checksum, …) or
     *         folder fields (parent_id, child_count, size_bytes, …).
     *         Null-valued fields are omitted by the server. Pass
     *         nextPageToken back as page_token for the next page; it is
     *         null at the end of the list.
     */
    public function list(?string $parentId = null, array $options = []): array
    {
        $query = self::pickOptions($options, [
            'category', 'classification', 'genre', 'artist', 'album',
            'scope', 'sort', 'order', 'page_size', 'page_token',
        ]);
        if ($parentId !== null && $parentId !== '') {
            $query['parent_id'] = $parentId;
        }
        return $this->paginated('/nodes', $query);
    }

    /**
     * One node (file or folder) by id. Requires the `files:read` scope.
     *
     * @return array<string, mixed> Flat node DTO, same shape as list items.
     */
    public function getNode(string $id): array
    {
        return $this->jsonData('GET', '/nodes/' . rawurlencode($id));
    }

    /**
     * Create a folder. Requires the `files:write` scope.
     *
     * @return array<string, mixed> The created folder DTO (id, parent_id,
     *                              name, kind=`folder`, version, …).
     */
    public function createFolder(string $name, ?string $parentId = null): array
    {
        $body = ['kind' => 'folder', 'name' => $name];
        if ($parentId !== null && $parentId !== '') {
            $body['parent_id'] = $parentId;
        }
        return $this->jsonData('POST', '/folders', $body);
    }

    /**
     * Move a node to the trash (recoverable server-side; this is not a
     * permanent delete). Requires the `files:write` scope.
     */
    public function deleteNode(string $id): void
    {
        $response = $this->send('DELETE', '/nodes/' . rawurlencode($id));
        if ($response['status'] !== self::HTTP_NO_CONTENT && $response['status'] !== self::HTTP_OK) {
            throw self::errorFromResponse($response);
        }
    }

    /**
     * Full-text + filename search. Requires the `files:read` scope.
     *
     * @param array<string, mixed> $options Server query parameters: scope
     *        (`all`|`folder`), parent_id, kind
     *        (`image`|`audio`|`video`|`other`), sort
     *        (`relevance`|`updated_at`|`name`|`created_at`), order,
     *        page_size, page_token (camelCase aliases accepted).
     * @return array{items: list<array<string, mixed>>, nextPageToken: ?string}
     *         Each hit: id, folder_id, name, name_highlight, excerpt,
     *         category, mime (?string), updated_at_ms, created_at_ms,
     *         indexed, thumbnail_status.
     */
    public function search(string $query, array $options = []): array
    {
        $params = self::pickOptions($options, [
            'scope', 'parent_id', 'kind', 'sort', 'order',
            'page_size', 'page_token',
        ]);
        $params['q'] = $query;
        return $this->paginated('/search', $params);
    }

    // ------------------------------------------------------------------
    // Uploads
    // ------------------------------------------------------------------

    /**
     * Upload a local file with the tus resumable protocol: create the
     * upload session, PATCH it in chunks (resuming from the server's
     * offset after a 409), then poll until the server finishes
     * processing and the durable file id exists.
     *
     * Requires the `uploads:create` or `files:write` scope.
     *
     * A zero-byte file cannot complete over tus (the server finalises
     * on the chunk that reaches the declared length, and there is no
     * chunk), so it is sent through {@see self::uploadSmall()} instead
     * and normalised to the same return shape (upload_id = null). That
     * path needs `files:write`.
     *
     * @param string        $path     Local file path. The stored file name
     *                                is the path's basename.
     * @param string|null   $parentId Destination folder id; null = root.
     * @param callable|null $progress Called after each chunk as
     *                                $progress(int $uploadedBytes, int $totalBytes).
     * @return array{file_id: string, upload_id: ?string, name: string, size_bytes: int}
     */
    public function uploadFile(string $path, ?string $parentId = null, ?callable $progress = null): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new KhetmException(
                'Upload source is not a readable file: ' . $path,
                0,
                'invalid_argument',
            );
        }
        $size = filesize($path);
        if ($size === false) {
            throw new KhetmException(
                'Could not determine the size of: ' . $path,
                0,
                'invalid_argument',
            );
        }
        $name = basename($path);

        if ($size === 0) {
            $file = $this->uploadSmall($path, $parentId);
            if ($progress !== null) {
                $progress(0, 0);
            }
            return [
                'file_id' => (string) ($file['id'] ?? ''),
                'upload_id' => null,
                'name' => (string) ($file['name'] ?? $name),
                'size_bytes' => 0,
            ];
        }

        [$uploadId, $uploadUrl] = $this->tusCreate($name, $size, $parentId);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new KhetmException(
                'Could not open upload source: ' . $path,
                0,
                'invalid_argument',
            );
        }
        try {
            $knownFileId = null;
            $offset = 0;
            $stalledResumes = 0;
            while ($offset < $size) {
                $length = min($this->chunkSizeBytes, $size - $offset);
                if (fseek($handle, $offset) !== 0) {
                    throw new KhetmException(
                        'Could not seek in upload source: ' . $path,
                        0,
                        'invalid_argument',
                    );
                }
                $chunk = fread($handle, $length);
                if ($chunk === false || $chunk === '') {
                    throw new KhetmException(
                        'Could not read upload source: ' . $path,
                        0,
                        'invalid_argument',
                    );
                }

                $response = $this->sendAbsolute('PATCH', $uploadUrl, [
                    'Tus-Resumable' => self::TUS_VERSION,
                    'Content-Type' => 'application/offset+octet-stream',
                    'Upload-Offset' => (string) $offset,
                ], $chunk);

                if ($response['status'] === self::HTTP_CONFLICT) {
                    // Offset mismatch: ask the server where it is and
                    // resume from there (tus core protocol).
                    $serverOffset = $this->tusServerOffset($uploadUrl);
                    if ($serverOffset <= $offset) {
                        $stalledResumes++;
                        if ($stalledResumes > self::MAX_STALLED_RESUMES) {
                            throw new KhetmException(
                                'Upload stalled: the server offset did not advance',
                                self::HTTP_CONFLICT,
                                'upload_failed',
                                $response['headers']['x-request-id'] ?? null,
                            );
                        }
                    } else {
                        $stalledResumes = 0;
                    }
                    $offset = $serverOffset;
                    if ($progress !== null && $offset <= $size) {
                        $progress($offset, $size);
                    }
                    continue;
                }
                if ($response['status'] !== self::HTTP_NO_CONTENT && $response['status'] !== self::HTTP_OK) {
                    throw self::errorFromResponse($response);
                }

                $next = isset($response['headers']['upload-offset'])
                    ? (int) $response['headers']['upload-offset']
                    : $offset + strlen($chunk);
                if ($next <= $offset) {
                    throw new KhetmException(
                        'Upload stalled: the server offset did not advance',
                        $response['status'],
                        'upload_failed',
                        $response['headers']['x-request-id'] ?? null,
                    );
                }
                $offset = $next;
                $stalledResumes = 0;
                // The server sends the promoted file id on the final
                // PATCH (`X-File-Id`); when present, polling is skipped.
                $knownFileId = $response['headers']['x-file-id']
                    ?? $response['headers']['x-khetm-file-id']
                    ?? $knownFileId;
                if ($progress !== null) {
                    $progress(min($offset, $size), $size);
                }
            }
        } finally {
            fclose($handle);
        }

        $fileId = $knownFileId ?? $this->tusWaitForFileId($uploadId);
        return [
            'file_id' => $fileId,
            'upload_id' => $uploadId,
            'name' => $name,
            'size_bytes' => $size,
        ];
    }

    /**
     * Upload a small local file in one multipart request. Simpler than
     * tus but not resumable, and capped by the server's
     * `small_upload_max_bytes` config (100 MiB by default) — prefer
     * {@see self::uploadFile()} unless you know the file is small.
     * Requires the `files:write` scope.
     *
     * @return array<string, mixed> The created file DTO (id, folder_id,
     *                              name, kind=`file`, mime_type, category,
     *                              size_bytes, version, …).
     */
    public function uploadSmall(string $path, ?string $parentId = null): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new KhetmException(
                'Upload source is not a readable file: ' . $path,
                0,
                'invalid_argument',
            );
        }
        $fields = [
            'file' => [
                'path' => $path,
                'filename' => basename($path),
                'mime' => self::guessMime($path),
            ],
        ];
        if ($parentId !== null && $parentId !== '') {
            $fields['parent_id'] = $parentId;
        }
        $response = $this->send('POST', '/files', [], null, $fields);
        return self::unwrapData($response);
    }

    // ------------------------------------------------------------------
    // Downloads
    // ------------------------------------------------------------------

    /**
     * Download a file's bytes into memory. Requires the `files:read`
     * scope. For large files prefer {@see self::downloadToFile()} —
     * though note the current transport still buffers the body; stream
     * via a custom transport if that matters.
     */
    public function download(string $id): string
    {
        $response = $this->send('GET', '/files/' . rawurlencode($id) . '/download');
        if ($response['status'] !== self::HTTP_OK) {
            throw self::errorFromResponse($response);
        }
        return $response['body'];
    }

    /**
     * Download a file to a local path (parent directory must exist).
     * Requires the `files:read` scope.
     */
    public function downloadToFile(string $id, string $path): void
    {
        $bytes = $this->download($id);
        if (file_put_contents($path, $bytes) === false) {
            throw new KhetmException(
                'Could not write download to: ' . $path,
                0,
                'invalid_argument',
            );
        }
    }

    // ------------------------------------------------------------------
    // Shares & browser-embed tokens
    // ------------------------------------------------------------------

    /**
     * Create a public share link for one file or folder.
     * Requires the `shares:create` scope.
     *
     * @param array<string, mixed> $options Exactly one of file_id /
     *        folder_id (required); role (`viewer`|`editor`|`uploader`,
     *        default `viewer`); password (?string); expires_at (?int,
     *        epoch milliseconds — absent means the server default
     *        expiry); download_limit (?int); label (?string);
     *        hide_download (bool, viewer-only deterrent).
     * @return array<string, mixed> Keys: id, token, url (the public link,
     *                              returned exactly once), role, label,
     *                              has_password, expires_at, download_limit,
     *                              hide_download, created_at.
     */
    public function createShareLink(array $options): array
    {
        $hasFile = isset($options['file_id']) && $options['file_id'] !== '';
        $hasFolder = isset($options['folder_id']) && $options['folder_id'] !== '';
        if ($hasFile === $hasFolder) {
            throw new KhetmException(
                'createShareLink requires exactly one of file_id / folder_id',
                0,
                'invalid_argument',
            );
        }
        $role = (string) ($options['role'] ?? self::DEFAULT_SHARE_ROLE);
        if (!in_array($role, self::SHARE_ROLES, true)) {
            throw new KhetmException(
                'Invalid share role: ' . $role . ' (expected one of '
                . implode(', ', self::SHARE_ROLES) . ')',
                0,
                'invalid_argument',
            );
        }
        $body = self::pickOptions($options, [
            'file_id', 'folder_id', 'password', 'expires_at',
            'download_limit', 'label', 'hide_download',
        ]);
        $body['role'] = $role;
        return $this->jsonData('POST', '/shares', $body);
    }

    /**
     * Mint a short-lived upload JWT for browser embedding: hand the
     * token (never your API key) to the JS SDK
     * (`sdk/khetm-sdk.js`) on your page. The token is bound to one
     * folder. Requires the `uploads:create` or `files:write` scope.
     *
     * @param string       $folderId     Folder browser uploads land in.
     * @param list<string> $operations   Subset of {@see self::UPLOAD_OPERATIONS};
     *                                   defaults to `['upload']`.
     * @param int|null     $lifetimeSecs Requested lifetime; the server
     *                                   clamps it to its configured bounds.
     * @return array<string, mixed> Keys: token, token_type (`Bearer`),
     *                              expires_at, expires_in_secs, folder_id,
     *                              operations.
     */
    public function createUploadToken(
        string $folderId,
        array $operations = self::UPLOAD_OPERATIONS,
        ?int $lifetimeSecs = null,
    ): array {
        $body = ['folder_id' => $folderId, 'operations' => array_values($operations)];
        if ($lifetimeSecs !== null) {
            $body['lifetime_secs'] = $lifetimeSecs;
        }
        return $this->jsonData('POST', '/tokens/upload', $body);
    }

    // ------------------------------------------------------------------
    // tus internals
    // ------------------------------------------------------------------

    /**
     * Create a tus upload session.
     *
     * @return array{0: string, 1: string} Upload id and absolute upload URL.
     */
    private function tusCreate(string $name, int $size, ?string $parentId): array
    {
        $metadata = ['filename ' . base64_encode($name)];
        if ($parentId !== null && $parentId !== '') {
            $metadata[] = 'parent_id ' . base64_encode($parentId);
        }
        $response = $this->send('POST', '/uploads', [
            'Tus-Resumable' => self::TUS_VERSION,
            'Upload-Length' => (string) $size,
            'Upload-Metadata' => implode(',', $metadata),
        ]);
        if ($response['status'] !== self::HTTP_CREATED && $response['status'] !== self::HTTP_OK) {
            throw self::errorFromResponse($response);
        }
        $location = $response['headers']['location'] ?? '';
        if ($location === '') {
            throw new KhetmException(
                'Upload creation returned no Location header',
                $response['status'],
                'upload_failed',
                $response['headers']['x-request-id'] ?? null,
            );
        }
        // The server builds Location from its configured public_url,
        // which may be a different host than the one this client is
        // configured with (proxy / split-horizon setups). Extract only
        // the upload id and keep every follow-up request (PATCH, HEAD,
        // status poll) on the configured base URL — never send the API
        // key to a foreign host just because a header named it.
        $path = (string) (parse_url($location, PHP_URL_PATH) ?? $location);
        $segments = array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== ''));
        $uploadId = rawurldecode((string) end($segments));
        if ($uploadId === '') {
            throw new KhetmException(
                'Upload creation returned an unusable Location header',
                $response['status'],
                'upload_failed',
                $response['headers']['x-request-id'] ?? null,
            );
        }
        $uploadUrl = $this->baseUrl . self::API_PREFIX . '/uploads/' . rawurlencode($uploadId);
        return [$uploadId, $uploadUrl];
    }

    /** The server's current offset for an upload session (tus HEAD). */
    private function tusServerOffset(string $uploadUrl): int
    {
        $response = $this->sendAbsolute('HEAD', $uploadUrl, [
            'Tus-Resumable' => self::TUS_VERSION,
        ]);
        if ($response['status'] !== self::HTTP_OK && $response['status'] !== self::HTTP_NO_CONTENT) {
            throw self::errorFromResponse($response);
        }
        return (int) ($response['headers']['upload-offset'] ?? '0');
    }

    /**
     * Poll the upload status until the server finishes processing.
     * Statuses: created / uploading / processing → completed (with
     * file_id) or failed / expired. A failed session reads as 404 from
     * the status endpoint, so that maps to `upload_failed` too.
     */
    private function tusWaitForFileId(string $uploadId): string
    {
        $deadline = microtime(true) + $this->pollTimeoutMs / 1000;
        for (;;) {
            $response = $this->send('GET', '/uploads/' . rawurlencode($uploadId));
            if ($response['status'] === self::HTTP_NOT_FOUND) {
                throw new KhetmException(
                    'Upload session not found (it may have failed or expired)',
                    self::HTTP_NOT_FOUND,
                    'upload_failed',
                    $response['headers']['x-request-id'] ?? null,
                );
            }
            $status = self::unwrapData($response);
            $state = (string) ($status['status'] ?? '');
            if ($state === 'completed' && !empty($status['file_id'])) {
                return (string) $status['file_id'];
            }
            if ($state === 'failed' || $state === 'expired') {
                throw new KhetmException(
                    'Upload ' . $state,
                    $response['status'],
                    'upload_failed',
                    $response['headers']['x-request-id'] ?? null,
                );
            }
            if (microtime(true) >= $deadline) {
                throw new KhetmException(
                    'Upload processing timed out after ' . $this->pollTimeoutMs . ' ms',
                    0,
                    'upload_timeout',
                    $response['headers']['x-request-id'] ?? null,
                );
            }
            usleep($this->pollIntervalMs * 1000);
        }
    }

    // ------------------------------------------------------------------
    // HTTP plumbing
    // ------------------------------------------------------------------

    /**
     * Send one request to an API path (relative to /api/v1).
     *
     * @param array<string, string>      $headers
     * @param array<string, mixed>|null  $multipart
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function send(
        string $method,
        string $path,
        array $headers = [],
        ?string $body = null,
        ?array $multipart = null,
    ): array {
        return $this->sendAbsolute($method, $this->baseUrl . self::API_PREFIX . $path, $headers, $body, $multipart);
    }

    /**
     * Send one request to an absolute URL, adding auth + defaults.
     *
     * @param array<string, string>     $headers
     * @param array<string, mixed>|null $multipart
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sendAbsolute(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?array $multipart = null,
    ): array {
        $headers = array_merge([
            'X-API-Key' => $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ], $headers);

        $response = ($this->transport)([
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'multipart' => $multipart,
            'timeout' => $this->timeoutSecs,
        ]);

        // Normalise: header names lower-cased, body always a string.
        $normalisedHeaders = [];
        foreach (($response['headers'] ?? []) as $name => $value) {
            $normalisedHeaders[strtolower((string) $name)] = (string) $value;
        }
        return [
            'status' => (int) ($response['status'] ?? 0),
            'headers' => $normalisedHeaders,
            'body' => (string) ($response['body'] ?? ''),
        ];
    }

    /**
     * JSON request returning the unwrapped `data` member of the
     * `{data, meta}` envelope (a bare JSON body is tolerated).
     *
     * @param array<string, mixed>|null $body JSON-encodable body, if any.
     * @return array<string, mixed>
     */
    private function jsonData(string $method, string $path, ?array $body = null): array
    {
        $headers = [];
        $encoded = null;
        if ($body !== null) {
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                throw new KhetmException(
                    'Could not JSON-encode the request body',
                    0,
                    'invalid_argument',
                );
            }
            $headers['Content-Type'] = 'application/json';
        }
        return self::unwrapData($this->send($method, $path, $headers, $encoded));
    }

    /**
     * Paginated GET: the envelope puts items in `data` and the cursor
     * in `meta.next_page_token`.
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, nextPageToken: ?string}
     */
    private function paginated(string $path, array $query): array
    {
        $query = array_filter($query, static fn (mixed $v): bool => $v !== null && $v !== '');
        if ($query !== []) {
            $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $response = $this->send('GET', $path);
        if ($response['status'] >= 400) {
            throw self::errorFromResponse($response);
        }
        $decoded = self::decodeJson($response);
        $items = $decoded['data'] ?? $decoded['items'] ?? [];
        $token = $decoded['meta']['next_page_token'] ?? $decoded['next_page_token'] ?? null;
        return [
            'items' => is_array($items) ? array_values($items) : [],
            'nextPageToken' => is_string($token) && $token !== '' ? $token : null,
        ];
    }

    /**
     * Unwrap a `{data, meta}` envelope, throwing on HTTP errors.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<string, mixed>
     */
    private static function unwrapData(array $response): array
    {
        if ($response['status'] >= 400) {
            throw self::errorFromResponse($response);
        }
        if ($response['status'] === self::HTTP_NO_CONTENT || trim($response['body']) === '') {
            return [];
        }
        $decoded = self::decodeJson($response);
        $data = $decoded['data'] ?? $decoded;
        return is_array($data) ? $data : [];
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<string, mixed>
     */
    private static function decodeJson(array $response): array
    {
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new KhetmException(
                'Server returned a non-JSON response (HTTP ' . $response['status'] . ')',
                $response['status'],
                'invalid_response',
                $response['headers']['x-request-id'] ?? null,
            );
        }
        return $decoded;
    }

    /**
     * Map an HTTP error response to an exception. Handles the envelope
     * shape `{error: {code, message, details?, request_id}}`, the bare
     * tus shape `{code, message}`, and non-JSON bodies.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     */
    private static function errorFromResponse(array $response): KhetmException
    {
        $status = $response['status'];
        $requestId = $response['headers']['x-request-id'] ?? null;
        $decoded = json_decode($response['body'], true);
        if (is_array($decoded)) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : $decoded;
            $code = isset($error['code']) && is_string($error['code']) && $error['code'] !== ''
                ? $error['code']
                : 'http_' . $status;
            $message = isset($error['message']) && is_string($error['message']) && $error['message'] !== ''
                ? $error['message']
                : $code;
            if (isset($error['request_id']) && is_string($error['request_id'])) {
                $requestId = $error['request_id'];
            }
            $details = is_array($error['details'] ?? null) ? $error['details'] : [];
            return new KhetmException($message, $status, $code, $requestId, $details);
        }
        return new KhetmException(
            'Request failed with HTTP ' . $status,
            $status,
            'http_' . $status,
            $requestId,
        );
    }

    /**
     * Keep only the allowed option keys (dropping nulls), mapping the
     * camelCase pagination aliases to their server names.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $allowed
     * @return array<string, mixed>
     */
    private static function pickOptions(array $options, array $allowed): array
    {
        $aliases = ['pageSize' => 'page_size', 'pageToken' => 'page_token'];
        foreach ($aliases as $camel => $snake) {
            if (array_key_exists($camel, $options) && !array_key_exists($snake, $options)) {
                $options[$snake] = $options[$camel];
            }
        }
        $picked = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $options) && $options[$key] !== null) {
                $picked[$key] = $options[$key];
            }
        }
        return $picked;
    }

    /** Best-effort MIME type for the multipart file field. */
    private static function guessMime(string $path): string
    {
        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($path);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        return 'application/octet-stream';
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function positiveOption(array $options, string $key, int $default): int
    {
        if (!array_key_exists($key, $options)) {
            return $default;
        }
        $value = $options[$key];
        if (!is_int($value) || $value <= 0) {
            throw new KhetmException(
                'Option ' . $key . ' must be a positive integer',
                0,
                'invalid_argument',
            );
        }
        return $value;
    }
}
