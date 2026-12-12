> **Read-only mirror.** This repository is the subtree split of [`sdks/php`](https://github.com/aboudeif/open-drive/tree/main/sdks/php) from [aboudeif/open-drive](https://github.com/aboudeif/open-drive), published for Packagist. Do not open issues or pull requests here; use the main repository instead. Changes land in the main repository and are mirrored automatically.

# Open Drive PHP SDK

Server-to-server PHP client for [Open Drive](https://github.com/aboudeif/open-drive), the
self-hosted open-source drive. Upload files from your site or backend
(resumable, via tus), organise folders, create share links, search, and
mint short-lived tokens for browser uploads.

- **Zero dependencies** — PHP ≥ 8.1 with `ext-curl` and `ext-json`.
- **Framework-free** — one plain class; works in Laravel, Symfony,
  WordPress or a bare script.
- **Resumable uploads** — `uploadFile()` speaks tus 1.0.0, resumes from
  the server offset after a conflict, and waits for processing to finish.

> **Not on Packagist yet.** Install from this repository (below).
> Packagist publishing is prepared under the package name
> `aboudeif/open-drive`, but it has not been published yet, so
> `composer require aboudeif/open-drive` does not work yet. There is
> deliberately no `version` field in `composer.json` — when it is
> published, versions will come from git tags.

## Install

Clone the Open Drive repository somewhere your project can reach, then
point Composer at this folder with a
[path repository](https://getcomposer.org/doc/05-repositories.md#path):

```jsonc
// your project's composer.json
{
    "repositories": [
        {
            "type": "path",
            "url": "../open-drive/sdks/php",
            "options": { "symlink": true }
        }
    ],
    "require": {
        "aboudeif/open-drive": "*@dev"
    }
}
```

```bash
composer update aboudeif/open-drive
```

No Composer? Require the three source files directly, or register the
same tiny autoloader the tests and example use:

```php
spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenDrive\\';
    if (str_starts_with($class, $prefix)) {
        require '/path/to/open-drive/sdks/php/src/'
            . substr($class, strlen($prefix)) . '.php';
    }
});
```

## Quickstart

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use OpenDrive\OpenDriveClient;

$drive = new OpenDriveClient(
    getenv('OPEN_DRIVE_URL'),      // e.g. https://drive.example.com
    getenv('OPEN_DRIVE_API_KEY'),  // server-side only — never in a browser
);

$uploaded = $drive->uploadFile('/path/to/report.pdf');
$share = $drive->createShareLink(['file_id' => $uploaded['file_id']]);
echo $share['url'], PHP_EOL;
```

A runnable version is in [`examples/php`](https://github.com/aboudeif/open-drive/tree/main/examples/php).

## API

All methods return associative arrays mirroring the server DTOs
(snake_case keys, exactly as the API sends them), so new server fields
reach you without an SDK update. Failures throw
`OpenDrive\OpenDriveException` with `status` (HTTP status, 0 when no
response was received), `errorCode` (the server's stable error code),
`requestId` and `details` properties. The API key is never logged,
never put in a URL and never included in an exception.

| Method | What it does | Scope required |
| --- | --- | --- |
| `me()` | API key owner's profile (id, email, display_name, role, …) — a cheap key check | any authenticated key |
| `storageUsage()` | used_bytes, versions_bytes, by_category, total_bytes (cap), … | `files:read` |
| `list(?parentId, options)` | One folder's children (root when null): `['items' => [...], 'nextPageToken' => ?string]` | `files:read` |
| `getNode(id)` | One file/folder DTO | `files:read` |
| `createFolder(name, ?parentId)` | Create a folder, returns its DTO | `files:write` |
| `uploadFile(path, ?parentId, ?progress)` | Resumable tus upload; returns `['file_id', 'upload_id', 'name', 'size_bytes']` | `uploads:create` or `files:write` |
| `uploadSmall(path, ?parentId)` | One-shot multipart upload for small files; returns the file DTO | `files:write` |
| `download(id)` | File bytes as a string | `files:read` |
| `downloadToFile(id, path)` | Download straight to a local path | `files:read` |
| `createShareLink(options)` | Public share link; returns id, token, url, role, … | `shares:create` |
| `deleteNode(id)` | Move a node to the trash (recoverable) | `files:write` |
| `search(query, options)` | Filename + content search: `['items' => [...], 'nextPageToken' => ?string]` | `files:read` |
| `createUploadToken(folderId, operations, ?lifetimeSecs)` | Mint a short-lived browser upload JWT | `uploads:create` or `files:write` |

Notes:

- **Node DTOs** (`list`, `getNode`, `createFolder`, `uploadSmall`) are
  flat with a `kind` discriminator (`file` / `folder`): `id`, `name`,
  `created_at`, `updated_at`, `version`, `capabilities`, plus file
  fields (`folder_id`, `mime_type`, `category`, `size_bytes`,
  `checksum`, …) or folder fields (`parent_id`, `child_count`,
  `size_bytes`, …). Null-valued fields are omitted by the server.
- **Pagination**: pass `page_size` and feed `nextPageToken` back as
  `page_token` (camelCase `pageSize` / `pageToken` also accepted).
  `list` options: `category`, `classification`, `genre`, `artist`,
  `album`, `scope`, `sort` (`created_at`|`updated_at`|`name`|`size`),
  `order` (`asc`|`desc`). `search` options: `scope`, `parent_id`,
  `kind`, `sort`, `order`.
- **`createShareLink` options**: exactly one of `file_id` /
  `folder_id`; `role` (`viewer` default, `editor`, `uploader`);
  `password`; `expires_at` (epoch **milliseconds**; absent = server
  default expiry); `download_limit`; `label`; `hide_download`. The
  returned `url`/`token` are shown exactly once — store them if you
  need them again.
- **`uploadFile` progress**: the optional callback is invoked after
  each chunk as `$progress(int $uploadedBytes, int $totalBytes)`.
  Chunk size (1 MiB), poll interval and poll timeout are the
  `DEFAULT_*` class constants and can be overridden via the
  constructor's `$options` (`chunkSize`, `pollIntervalMs`,
  `pollTimeoutMs`, `timeoutSecs`).
- **Zero-byte files** cannot complete over tus (the server finalises
  on the chunk that reaches the declared length), so `uploadFile()`
  sends them through `uploadSmall()` and returns the same shape with
  `upload_id => null`. That path needs `files:write`.
- **`uploadSmall`** is capped by the server's `small_upload_max_bytes`
  config (100 MiB by default) and is not resumable — prefer
  `uploadFile()` unless you know the file is small.
- The base URL is the server origin; a trailing slash or `/api/v1` is
  tolerated. tus follow-up requests (PATCH/HEAD/poll) always go to
  this base URL: only the upload id is taken from the server's
  `Location` header, whose host comes from the server's configured
  public URL and may differ from the address your PHP host uses.

### Browser uploads

Never expose your API key to a browser. Instead, mint a short-lived,
folder-bound upload token on your server and hand it to the JS SDK
([`sdk/open-drive-sdk.js`](https://github.com/aboudeif/open-drive/blob/main/sdk/open-drive-sdk.js)):

```php
$token = $drive->createUploadToken($folderId);   // ['token' => 'eyJ…', …]
// Pass $token['token'] to your page; the JS SDK uploads with it.
```

### Laravel

The client is a plain class, so bind it in the container once and
type-hint it anywhere:

```php
// config/services.php
'open_drive' => [
    'url' => env('OPEN_DRIVE_URL'),
    'api_key' => env('OPEN_DRIVE_API_KEY'),
],
```

```php
// app/Providers/AppServiceProvider.php
use OpenDrive\OpenDriveClient;

public function register(): void
{
    $this->app->singleton(OpenDriveClient::class, fn () => new OpenDriveClient(
        config('services.open_drive.url'),
        config('services.open_drive.api_key'),
    ));
}
```

```php
// anywhere — controller, job, command…
public function store(Request $request, OpenDriveClient $drive)
{
    $uploaded = $drive->uploadFile($request->file('attachment')->getRealPath());
    // …
}
```

## Testing / custom HTTP stack

The transport is injectable: pass any callable matching the contract
documented on `OpenDrive\CurlTransport` (request array in, response
array out). The SDK's own tests use this to run against an in-PHP fake
server — no network, no PHPUnit:

```bash
php tests/run.php
```

## License

Apache-2.0, same as Open Drive. See [LICENSE](LICENSE).
