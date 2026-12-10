<?php

declare(strict_types=1);

namespace Befit\Security;

use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RefreshCookie
{
    private const NAME = '__Host-befit_refresh';

    public static function read(
        ServerRequestInterface $request
    ): string {
        $cookies = $request->getCookieParams();
        $token = $cookies[self::NAME] ?? '';

        if (!is_string($token)) {
            return '';
        }

        return preg_match('/^[a-f0-9]{64}$/D', $token)
            ? $token
            : '';
    }

    public static function attach(
        ResponseInterface $response,
        string $token,
        string $expiresAt
    ): ResponseInterface {
        $expiry = new DateTimeImmutable($expiresAt);
        $maxAge = max(0, $expiry->getTimestamp() - time());

        $cookie = self::NAME . '=' . $token
            . '; Path=/'
            . '; Max-Age=' . $maxAge
            . '; Expires=' . gmdate(
                'D, d M Y H:i:s',
                $expiry->getTimestamp()
            ) . ' GMT'
            . '; Secure'
            . '; HttpOnly'
            . '; SameSite=Strict';

        return $response
            ->withAddedHeader('Set-Cookie', $cookie)
            ->withHeader('Cache-Control', 'no-store');
    }

    public static function clear(
        ResponseInterface $response
    ): ResponseInterface {
        $cookie = self::NAME . '='
            . '; Path=/'
            . '; Max-Age=0'
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
            . '; Secure'
            . '; HttpOnly'
            . '; SameSite=Strict';

        return $response
            ->withAddedHeader('Set-Cookie', $cookie)
            ->withHeader('Cache-Control', 'no-store');
    }
}
