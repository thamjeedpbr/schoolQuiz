<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Downloads a picture an assistant points at, for the AI connector's photo tools.
 *
 * The URL comes from a chat, so this is the server fetching an address somebody
 * else chose - the textbook request-forgery hole. Hence: https only, every
 * address the host resolves to must be public (no localhost, LAN, link-local or
 * cloud-metadata ranges), checked again on each redirect and pinned for the
 * connection so DNS cannot change between the check and the fetch, and a hard
 * size cap read while streaming. What comes back is an ordinary UploadedFile,
 * which then passes the same validation rules as a panel upload.
 */
class RemoteImage
{
    /** The panel's own limit for a photo (`max:4096` kilobytes). */
    public const MAX_BYTES = 4096 * 1024;

    private const MAX_REDIRECTS = 3;

    /** @var Closure(string): list<string> */
    private Closure $resolve;

    /** @param  (Closure(string): list<string>)|null  $resolve  host -> IPs; replaceable in tests */
    public function __construct(?Closure $resolve = null)
    {
        $this->resolve = $resolve ?? static fn (string $host): array => array_values(array_unique(array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        )));
    }

    /**
     * A ChatGPT file object ({download_url, file_name, …}) or a plain URL.
     *
     * @throws ToolError
     */
    public function fetch(mixed $input, string $field): UploadedFile
    {
        [$url, $name] = match (true) {
            is_string($input) => [$input, null],
            is_array($input) && is_string($input['download_url'] ?? null) => [$input['download_url'], $input['file_name'] ?? null],
            is_array($input) && is_string($input['url'] ?? null) => [$input['url'], $input['file_name'] ?? null],
            default => throw new ToolError("`{$field}` must be an https link to the picture."),
        };

        $body = $this->download($url, $field);

        $path = tempnam(sys_get_temp_dir(), 'mcp-img-');
        file_put_contents($path, $body);
        // The media library moves the file it is given; one that never gets
        // that far (a validation failure) is removed when the request ends.
        app()->terminating(static fn () => is_file($path) && @unlink($path));

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $name = is_string($name) && $name !== '' ? basename($name) : $this->nameFrom($url, $mime);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function download(string $url, string $field): string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = $this->check($url, $field);

            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                ])->timeout(15)->connectTimeout(5)->get($url);
            } catch (Throwable) {
                throw new ToolError("Could not download `{$field}` from {$host}.");
            }

            if ($response->redirect()) {
                $next = (string) $response->header('Location');
                $url = Str::startsWith($next, ['http://', 'https://']) ? $next : "https://{$host}".(Str::startsWith($next, '/') ? '' : '/').$next;

                continue;
            }

            if (! $response->successful()) {
                throw new ToolError("Downloading `{$field}` failed: {$host} answered {$response->status()}.");
            }

            if ((int) $response->header('Content-Length') > self::MAX_BYTES) {
                throw new ToolError("`{$field}` is larger than 4 MB.");
            }

            $stream = $response->toPsrResponse()->getBody();
            $body = '';

            while (! $stream->eof()) {
                $body .= $stream->read(65536);

                if (strlen($body) > self::MAX_BYTES) {
                    throw new ToolError("`{$field}` is larger than 4 MB.");
                }
            }

            if ($body === '') {
                throw new ToolError("`{$field}` is empty.");
            }

            return $body;
        }

        throw new ToolError("`{$field}` redirects too many times.");
    }

    /** @return array{0: string, 1: int, 2: string} host, port, the public IP to use */
    private function check(string $url, string $field): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user'])) {
            throw new ToolError("`{$field}` must be an https link.");
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolve)($host);

        if ($ips === []) {
            throw new ToolError("`{$field}`: the host {$host} could not be found.");
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new ToolError("`{$field}` points at a private or internal address, which is not allowed.");
            }
        }

        return [$host, $port, $ips[0]];
    }

    private function nameFrom(string $url, string $mime): string
    {
        $base = basename((string) parse_url($url, PHP_URL_PATH));
        $ext = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/jpeg' => 'jpg',
            default => 'bin',
        };

        return $base !== '' && str_contains($base, '.') ? $base : "image.{$ext}";
    }
}
