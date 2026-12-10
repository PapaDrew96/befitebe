<?php

declare(strict_types=1);

namespace Befit\Controller;

use Befit\Exception\ApiException;
use Befit\Http\ApiResponse;
use Befit\Security\PersistentAuthRequest;
use Befit\Security\RefreshCookie;
use Befit\Service\AuthService;
use Befit\Service\PersistentAuthService;
use Befit\Service\UserService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AuthController extends BaseController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly UserService $users,
        private readonly PersistentAuthService $persistentAuth,
        private readonly PersistentAuthRequest $persistentRequest,
        private readonly bool $persistentLoginEnabled
    ) {
    }

    public function login(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $body = $this->body($request);

        $webLogin = array_key_exists('remember_me', $body);
        $rememberMe = ($body['remember_me'] ?? false) === true;

        if ($webLogin) {
            $this->persistentRequest->assertTrusted($request);
        }

        $tokenName = trim(
            $request->getHeaderLine('User-Agent')
        ) ?: 'pwa';

        $result = $this->auth->login(
            $body,
            $tokenName,
            $rememberMe && $this->persistentLoginEnabled
        );

        if ($webLogin) {
            $previousRefreshToken = RefreshCookie::read($request);

            if ($previousRefreshToken !== '') {
                $this->persistentAuth->revokeByRefreshToken(
                    $previousRefreshToken
                );
            }
        }

        if (isset($result['refresh_token'])) {
            return $this->persistentResponse(
                $response,
                $result,
                'Login successful.'
            );
        }

        $response = ApiResponse::success(
            $response,
            $result,
            'Login successful.'
        )->withHeader('Cache-Control', 'no-store');

        return $webLogin
            ? RefreshCookie::clear($response)
            : $response;
    }

    public function refresh(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $this->persistentRequest->assertTrusted($request);

        if (!$this->persistentLoginEnabled) {
            throw new ApiException(
                503,
                'Persistent login is temporarily unavailable.',
                [],
                'PERSISTENT_LOGIN_DISABLED'
            );
        }

        $result = $this->persistentAuth->refresh(
            RefreshCookie::read($request)
        );

        return $this->persistentResponse(
            $response,
            $result,
            'Session refreshed successfully.'
        );
    }

    public function logout(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $user = $request->getAttribute('auth_user');
        $sessionId = (int) ($user['auth_session_id'] ?? 0);

        if ($sessionId > 0) {
            $this->persistentRequest->assertTrusted($request);

            $this->persistentAuth->revoke(
                $this->userId($request),
                $sessionId
            );

            return RefreshCookie::clear(
                ApiResponse::success(
                    $response,
                    null,
                    'Logged out successfully.'
                )
            );
        }

        $this->auth->logout(
            $this->userId($request),
            (string) $request->getAttribute('auth_token_hash')
        );

        return ApiResponse::success(
            $response,
            null,
            'Logged out successfully.'
        )->withHeader('Cache-Control', 'no-store');
    }

    public function logoutSession(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $this->persistentRequest->assertTrusted($request);

        $this->persistentAuth->revokeByRefreshToken(
            RefreshCookie::read($request)
        );

        return RefreshCookie::clear(
            ApiResponse::success(
                $response,
                null,
                'Logged out successfully.'
            )
        );
    }

    public function me(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        return ApiResponse::success(
            $response,
            $this->users->get($this->userId($request))
        );
    }

    private function persistentResponse(
        ResponseInterface $response,
        array $result,
        string $message
    ): ResponseInterface {
        $refreshToken = (string) $result['refresh_token'];
        $refreshExpiresAt = (string) $result['refresh_expires_at'];

        unset(
            $result['refresh_token'],
            $result['refresh_expires_at']
        );

        $result['persistent_login'] = true;

        return RefreshCookie::attach(
            ApiResponse::success(
                $response,
                $result,
                $message
            ),
            $refreshToken,
            $refreshExpiresAt
        );
    }
}
