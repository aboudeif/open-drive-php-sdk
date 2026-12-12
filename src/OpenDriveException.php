<?php

declare(strict_types=1);

namespace OpenDrive;

/**
 * Every failure raised by {@see OpenDriveClient}: an HTTP error response
 * from the server, a transport (network/cURL) failure, or a client-side
 * validation problem detected before any request was sent.
 *
 * The API key is never included in the message or any property.
 */
final class OpenDriveException extends \RuntimeException
{
    /**
     * @param string               $message   Human-readable detail (no secrets).
     * @param int                  $status    HTTP status, or 0 when no HTTP
     *                                        response was received (transport
     *                                        failure / client-side validation).
     * @param string               $errorCode Stable machine-readable code: the
     *                                        server's `error.code` when present
     *                                        (e.g. `not_found`,
     *                                        `validation_failed`), otherwise an
     *                                        SDK code such as `transport_error`,
     *                                        `upload_failed` or `upload_timeout`.
     * @param string|null          $requestId Server request id (`X-Request-Id` /
     *                                        `error.request_id`), for support.
     * @param array<string, mixed> $details   Server `error.details`, when sent.
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $errorCode = 'open_drive_error',
        public readonly ?string $requestId = null,
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** HTTP status, or 0 when no HTTP response was received. */
    public function getStatus(): int
    {
        return $this->status;
    }

    /** Stable machine-readable error code (see the constructor docblock). */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** Server request id, when the server sent one. */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
