<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Support\ClientDevice;
use Illuminate\Http\Request;

function deviceRequest(array $headers, string $userAgent = 'Dart/3.14 (dart:io)'): Request
{
    $request = Request::create('/');
    $request->headers->set('User-Agent', $userAgent);
    $request->headers->add($headers);

    return $request;
}

it('reads what the phone app says about itself', function () {
    $device = ClientDevice::fromRequest(deviceRequest([
        'X-Device-Platform' => 'android',
        'X-Device-Brand' => 'xiaomi',
        'X-Device-Model' => 'Redmi%20Note%2012',
        'X-Device-OS-Version' => '14',
        'X-App-Version' => '1.0.12%20(13)',
    ]));

    expect($device->platform)->toBe(DevicePlatform::Android)
        ->and($device->title())->toBe('Xiaomi Redmi Note 12')
        ->and($device->details())->toBe(['Android 14', 'App 1.0.12 (13)'])
        ->and(ClientDevice::fromArray($device->toArray()))->toEqual($device);
});

it('survives headers that are too long, not text, or markup', function () {
    $device = ClientDevice::fromRequest(deviceRequest([
        'X-Device-Platform' => 'ios',
        'X-Device-Model' => '<b>iPhone</b>'.str_repeat('x', 500),
        'X-Device-OS-Version' => '%FF%FE18',
    ]));

    expect(mb_strlen((string) $device->model))->toBe(60)
        ->and($device->model)->toStartWith('iPhonex')
        ->and(json_encode($device->toArray()))->toBeString();
});

it('reads a browser from its user agent', function (string $userAgent, string $title, array $details) {
    $device = ClientDevice::fromRequest(deviceRequest([], $userAgent), 'Android app');

    expect($device->platform)->toBe(DevicePlatform::Web)
        ->and($device->title())->toBe($title)
        ->and($device->details())->toBe($details);
})->with([
    'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36', 'Chrome on Windows', ['Chrome 142']],
    'Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 Edg/142.0.0.0', 'Edge on Windows', ['Edge 142']],
    'Chrome on Android hides the phone' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Mobile Safari/537.36', 'Chrome on Android', ['Chrome 142']],
    'Samsung Internet' => ['Mozilla/5.0 (Linux; Android 13; SM-A145F Build/TP1A) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36', 'Samsung Internet on Android', ['SM-A145F', 'Android 13', 'Samsung Internet 27']],
    'Firefox on Android' => ['Mozilla/5.0 (Android 14; Mobile; rv:140.0) Gecko/140.0 Firefox/140.0', 'Firefox on Android', ['Android 14', 'Firefox 140']],
    'Safari on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari on iOS', ['iPhone', 'iOS 17.5', 'Safari 17']],
    'Safari with a frozen iOS version' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1', 'Safari on iOS', ['iPhone', 'Safari 26']],
    'Chrome on iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome on iOS', ['iPad', 'iOS 17.4', 'Chrome 140']],
    'Safari on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari on macOS', ['Safari 18']],
]);

it('falls back to the name older app builds sign in with', function () {
    expect(ClientDevice::fromRequest(deviceRequest([]), 'Android app')->platform)->toBe(DevicePlatform::Android)
        ->and(ClientDevice::fromRequest(deviceRequest([]), 'iOS app')->platform)->toBe(DevicePlatform::Ios)
        ->and(ClientDevice::fromRequest(deviceRequest([]), 'app')->platform)->toBeNull();
});
