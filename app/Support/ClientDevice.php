<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\DevicePlatform;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The phone or browser a request came from, as far as it says.
 *
 * The phone apps describe themselves in headers (values percent-encoded, since a
 * model name is not always ASCII). A browser sends none, so it is read from its
 * User-Agent. All of it is the client's own word: shown to support on the student
 * page, and never used to decide what anyone may do.
 */
final readonly class ClientDevice
{
    public const HEADER_PLATFORM = 'X-Device-Platform';

    public const HEADER_BRAND = 'X-Device-Brand';

    public const HEADER_MODEL = 'X-Device-Model';

    public const HEADER_OS_VERSION = 'X-Device-OS-Version';

    public const HEADER_APP_VERSION = 'X-App-Version';

    private const MAX_LENGTH = 60;

    /** First match wins: most browsers also claim to be Chrome, and Chrome to be Safari. */
    private const BROWSERS = [
        'Edge' => '~\bEdg(?:e|A|iOS)?/(\d+)~',
        'Opera' => '~\b(?:OPR|OPT)/(\d+)~',
        'Samsung Internet' => '~\bSamsungBrowser/(\d+)~',
        'Firefox' => '~\b(?:Firefox|FxiOS)/(\d+)~',
        'Chrome' => '~\b(?:Chrome|CriOS)/(\d+)~',
        'Safari' => '~\bVersion/(\d+)[\d.]* .*Safari/~',
    ];

    public function __construct(
        public ?DevicePlatform $platform = null,
        public ?string $brand = null,
        public ?string $model = null,
        public ?string $os = null,
        public ?string $osVersion = null,
        public ?string $browser = null,
        public ?string $browserVersion = null,
        public ?string $appVersion = null,
    ) {}

    /** @param string|null $name the `device_name` the app signed in with */
    public static function fromRequest(Request $request, ?string $name = null): self
    {
        $platform = DevicePlatform::tryFrom(strtolower((string) self::header($request, self::HEADER_PLATFORM)));

        if ($platform === null || $platform === DevicePlatform::Web) {
            return self::guess($request->userAgent(), $name);
        }

        return new self(
            platform: $platform,
            brand: self::header($request, self::HEADER_BRAND),
            model: self::header($request, self::HEADER_MODEL),
            os: self::osOf($platform),
            osVersion: self::header($request, self::HEADER_OS_VERSION),
            appVersion: self::header($request, self::HEADER_APP_VERSION),
        );
    }

    /** From a User-Agent, else from the name app builds without the headers give. */
    public static function guess(?string $userAgent, ?string $name = null): self
    {
        if ($userAgent !== null && str_starts_with($userAgent, 'Mozilla/')) {
            return self::browser($userAgent);
        }

        return self::of(match (true) {
            $name === null => null,
            preg_match('/\bandroid app\b/i', $name) === 1 => DevicePlatform::Android,
            preg_match('/\bios app\b/i', $name) === 1 => DevicePlatform::Ios,
            preg_match('/\bbrowser\b/i', $name) === 1 => DevicePlatform::Web,
            default => null,
        });
    }

    /** A device known only by its platform. */
    public static function of(?DevicePlatform $platform): self
    {
        return new self(platform: $platform, os: $platform === null ? null : self::osOf($platform));
    }

    /** @param array<string, mixed> $data what toArray() stored */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => isset($data[$key]) ? (string) $data[$key] : null;

        return new self(
            DevicePlatform::tryFrom((string) $text('platform')),
            $text('brand'),
            $text('model'),
            $text('os'),
            $text('os_version'),
            $text('browser'),
            $text('browser_version'),
            $text('app_version'),
        );
    }

    /** @return array<string, string> only what is known */
    public function toArray(): array
    {
        return array_filter([
            'platform' => $this->platform?->value,
            'brand' => $this->brand,
            'model' => $this->model,
            'os' => $this->os,
            'os_version' => $this->osVersion,
            'browser' => $this->browser,
            'browser_version' => $this->browserVersion,
            'app_version' => $this->appVersion,
        ], static fn (?string $value): bool => $value !== null);
    }

    /** Whether it says more than which platform it is. */
    public function isDetailed(): bool
    {
        return $this->model !== null || $this->osVersion !== null
            || $this->browser !== null || $this->appVersion !== null;
    }

    /** "Xiaomi Redmi Note 12", "Chrome on Windows" - or null when nothing is known. */
    public function title(): ?string
    {
        if ($this->platform === DevicePlatform::Web) {
            return match (true) {
                $this->browser !== null && $this->os !== null => "{$this->browser} on {$this->os}",
                default => $this->browser ?? $this->platform->label(),
            };
        }

        if ($this->model === null) {
            return $this->platform?->label();
        }

        // Some makers put their own name in the model already.
        return $this->brand === null || stripos($this->model, $this->brand) === 0
            ? $this->model
            : Str::ucfirst($this->brand).' '.$this->model;
    }

    /** @return list<string> the rest of it, for the line under the title */
    public function details(): array
    {
        return array_values(array_filter([
            // On the web the title has no room for the phone's model.
            $this->platform === DevicePlatform::Web ? $this->model : null,
            $this->osVersion === null ? null : trim($this->os.' '.$this->osVersion),
            $this->browserVersion === null ? null : "{$this->browser} {$this->browserVersion}",
            $this->appVersion === null ? null : "App {$this->appVersion}",
        ]));
    }

    private static function browser(string $userAgent): self
    {
        $browser = $browserVersion = null;

        foreach (self::BROWSERS as $name => $pattern) {
            if (preg_match($pattern, $userAgent, $match) === 1) {
                [$browser, $browserVersion] = [$name, $match[1]];
                break;
            }
        }

        [$os, $osVersion, $model] = self::system($userAgent);

        // Newer iPhones report an old, frozen iOS. Safari's version is the iOS
        // version, so when it is ahead the reported one is wrong.
        if ($os === 'iOS' && $browser === 'Safari' && (int) $browserVersion > (int) $osVersion) {
            $osVersion = null;
        }

        return new self(
            platform: DevicePlatform::Web,
            model: $model,
            os: $os,
            osVersion: $osVersion,
            browser: $browser,
            browserVersion: $browserVersion,
        );
    }

    /**
     * Windows and macOS report the same version whatever is installed, so none is
     * given for them.
     *
     * @return array{?string, ?string, ?string} system, version, model
     */
    private static function system(string $userAgent): array
    {
        if (preg_match('~\((iPhone|iPad|iPod)[^)]*? OS (\d+(?:_\d+)?)~', $userAgent, $match) === 1) {
            return ['iOS', str_replace('_', '.', $match[2]), $match[1]];
        }

        if (preg_match('~Android (\d+(?:\.\d+)?)(?:; ([^;)]+))?~', $userAgent, $match) === 1) {
            $model = trim(explode(' Build/', $match[2] ?? '')[0]);

            // Chrome hides the phone behind "Android 10; K", whatever it really is.
            if ($model === 'K') {
                return ['Android', null, null];
            }

            // Firefox names no model: "Android 14; Mobile; rv:...".
            $model = in_array($model, ['', 'Mobile', 'Tablet', 'wv'], true) ? null : self::clean($model);

            return ['Android', $match[1], $model];
        }

        return [match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        }, null, null];
    }

    private static function osOf(DevicePlatform $platform): ?string
    {
        return match ($platform) {
            DevicePlatform::Android => 'Android',
            DevicePlatform::Ios => 'iOS',
            DevicePlatform::Web => null,
        };
    }

    private static function header(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        return is_string($value) ? self::clean(rawurldecode($value)) : null;
    }

    private static function clean(string $value): ?string
    {
        // Bytes that are not UTF-8 cannot be stored, and must not fail the request.
        $value = Sanitizer::text(mb_scrub($value, 'UTF-8'));

        return $value === null ? null : mb_substr($value, 0, self::MAX_LENGTH);
    }
}
