<?php

declare(strict_types=1);

namespace OpenDrive;

/**
 * Default HTTP transport for {@see OpenDriveClient}, built on ext-curl.
 * Zero dependencies beyond ext-curl / ext-json.
 *
 * Transport contract (the same shape a custom transport callable passed
 * to the client must accept and return):
 *
 *   Request:  array{
 *               method: string,                       // GET, POST, PATCH, HEAD, DELETE…
 *               url: string,                          // absolute URL
 *               headers: array<string, string>,       // header name => value
 *               body: ?string,                        // raw request body, if any
 *               multipart: ?array<string, mixed>,     // form fields, if any;
 *                                                     // a field is either a string
 *                                                     // or a file descriptor
 *                                                     // array{path: string,
 *                                                     //       filename: string,
 *                                                     //       mime?: string}
 *               timeout: int,                         // seconds
 *             }
 *   Response: array{
 *               status: int,
 *               headers: array<string, string>,       // names in any case;
 *                                                     // the client lower-cases them
 *               body: string,
 *             }
 *
 * A transport signals a network-level failure by throwing
 * {@see OpenDriveException} (this implementation does); HTTP error
 * statuses are returned, not thrown — the client maps them.
 */
final class CurlTransport
{
    /**
     * @param array<string, mixed> $request See the class docblock.
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function __invoke(array $request): array
    {
        $handle = curl_init((string) $request['url']);
        if ($handle === false) {
            throw new OpenDriveException(
                'Could not initialise cURL',
                0,
                'transport_error',
            );
        }

        $method = strtoupper((string) $request['method']);
        $headers = [];
        foreach (($request['headers'] ?? []) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        // Suppress `Expect: 100-continue`: some servers/proxies stall a
        // second waiting for it on large tus PATCH bodies.
        $headers[] = 'Expect:';

        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int) ($request['timeout'] ?? OpenDriveClient::DEFAULT_TIMEOUT_SECS),
            // Redirects are not followed: the client handles tus
            // `Location` itself, and an API redirect would hide a
            // misconfigured base URL.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);

        if ($method === 'HEAD') {
            curl_setopt($handle, CURLOPT_NOBODY, true);
        }

        $multipart = $request['multipart'] ?? null;
        if (is_array($multipart)) {
            $fields = [];
            foreach ($multipart as $name => $value) {
                if (is_array($value)) {
                    // File descriptor → CURLFile (sets the multipart
                    // filename the server stores the upload under).
                    $fields[$name] = new \CURLFile(
                        (string) $value['path'],
                        isset($value['mime']) ? (string) $value['mime'] : null,
                        (string) ($value['filename'] ?? basename((string) $value['path'])),
                    );
                } else {
                    $fields[$name] = (string) $value;
                }
            }
            curl_setopt($handle, CURLOPT_POSTFIELDS, $fields);
        } elseif (($request['body'] ?? null) !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, (string) $request['body']);
        }

        $body = curl_exec($handle);
        if ($body === false) {
            $message = curl_error($handle);
            curl_close($handle);
            // The cURL message contains the URL/host, never credentials:
            // the API key travels in a header, not the URL.
            throw new OpenDriveException(
                'HTTP transport failed: ' . $message,
                0,
                'transport_error',
            );
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $method === 'HEAD' ? '' : (string) $body,
        ];
    }
}
