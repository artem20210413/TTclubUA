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
     * Key problems come as {"error":{"code":"API_KEY_…",…}}, an exhausted package as
     * {"error":"У Вашому пакеті закінчились запити. …"}. Only the codes that a new key fixes are
     * listed: a code we have not seen must not get a wrong advice.
     */
    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $keyCodes = ['API_KEY_DISABLED', 'API_KEY_INVALID', 'API_KEY_MISSING'];

        return match (true) {
            in_array($response->json('error.code'), $keyCodes, true) => self::KEY_REJECTED,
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
