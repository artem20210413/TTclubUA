<?php

namespace App\Enum;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Why AUTO.RIA answered 403. The value is the template key in telegram.autoria_access_denied.
 */
enum EnumAutoriaRejection: string
{
    case KEY_REJECTED = 'key_rejected';
    case PACKAGE_EXHAUSTED = 'package_exhausted';
    case UNKNOWN = 'unknown';

    /**
     * Key problems come as {"error":{"code":"API_KEY_DISABLED|API_KEY_INVALID|API_KEY_MISSING",…}},
     * an exhausted package as {"error":"У Вашому пакеті закінчились запити. …"}.
     */
    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');

        return match (true) {
            is_array($error) && Str::startsWith($error['code'] ?? null, 'API_KEY_') => self::KEY_REJECTED,
            is_string($error) && Str::contains($error, 'закінчились запити') => self::PACKAGE_EXHAUSTED,
            default => self::UNKNOWN,
        };
    }

    /**
     * The developer cabinet page where the problem is fixed.
     */
    public function cabinetUrl(): string
    {
        return match ($this) {
            self::PACKAGE_EXHAUSTED => 'https://developers.ria.com/payment/',
            self::KEY_REJECTED, self::UNKNOWN => 'https://developers.ria.com/account/',
        };
    }
}
