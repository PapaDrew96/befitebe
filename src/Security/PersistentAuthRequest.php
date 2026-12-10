<?php

declare(strict_types=1);

namespace Befit\Security;

use Befit\Exception\ApiException;
use Psr\Http\Message\ServerRequestInterface;

final class PersistentAuthRequest
{
    public function __construct(
        private readonly array $allowedOrigins
    ) {
    }

    public function assertTrusted(
        ServerRequestInterface $request
    ): void {
        $origin = trim(
            $request->getHeaderLine('Origin')
        );

        if (
            $origin === ''
            || $origin === 'null'
            || $origin === '*'
            || !in_array(
                $origin,
                $this->allowedOrigins,
                true
            )
        ) {
            throw ApiException::forbidden(
                'Request origin is not allowed.'
            );
        }

        if (strtoupper($request->getMethod()) !== 'POST') {
            throw new ApiException(
                405,
                'HTTP method not allowed.',
                [],
                'METHOD_NOT_ALLOWED'
            );
        }

        $contentType = strtolower(trim(explode(
            ';',
            $request->getHeaderLine('Content-Type'),
            2
        )[0]));

        if ($contentType !== 'application/json') {
            throw new ApiException(
                415,
                'Requests must use application/json.',
                [],
                'UNSUPPORTED_MEDIA_TYPE'
            );
        }
    }
}
