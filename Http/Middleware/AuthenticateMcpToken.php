<?php

namespace Modules\McpServer\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Modules\McpServer\Http\McpErrorResponseFactory;
use Modules\McpServer\Security\AuthenticatedPrincipal;
use Modules\McpServer\Security\BearerTokenParser;
use Modules\McpServer\Security\FailedAuthenticationLimiter;
use Modules\McpServer\Security\McpRequestContext;
use Modules\McpServer\Security\TokenAuthenticator;
use Modules\McpServer\Security\TokenCodec;
use Modules\McpServer\OAuth\OAuthServerConfiguration;
use Modules\McpServer\OAuth\OAuthTokenService;

final class AuthenticateMcpToken
{
    private $authenticator;
    private $parser;
    private $context;
    private $failures;
    private $errors;
    private $codec;
    private $oauth;
    private $oauthConfiguration;

    public function __construct(
        TokenAuthenticator $authenticator,
        BearerTokenParser $parser,
        McpRequestContext $context,
        RateLimiter $limiter,
        McpErrorResponseFactory $errors,
        TokenCodec $codec,
        OAuthTokenService $oauth,
        OAuthServerConfiguration $oauthConfiguration
    ) {
        $this->authenticator = $authenticator;
        $this->parser = $parser;
        $this->context = $context;
        $this->failures = new FailedAuthenticationLimiter($limiter);
        $this->errors = $errors;
        $this->codec = $codec;
        $this->oauth = $oauth;
        $this->oauthConfiguration = $oauthConfiguration;
    }

    public function handle(Request $request, Closure $next)
    {
        $this->context->clear();

        if ('OPTIONS' === $request->getMethod() || !config('mcpserver.enabled', false)) {
            return $next($request);
        }

        // Validate the token before consulting the failure limiter, so failures
        // from a shared source address cannot lock out valid tokens.
        $plainToken = $this->parser->parse($request->headers->get('Authorization'));
        $principal = null === $plainToken ? null : $this->authenticate($plainToken, $request);

        $retryAfter = $this->failures->retryAfter(
            $principal,
            'mcpserver:auth:'.$this->codec->fingerprint((string) $request->ip()),
            max(1, (int) config('mcpserver.unauthenticated_rate_limit', 30))
        );
        if (null !== $retryAfter) {
            return $this->errors->tooManyRequests($request, $retryAfter);
        }

        if (null === $principal) {
            return $this->errors->unauthorized($request, null !== $plainToken);
        }

        $this->context->set($principal);
        $request->attributes->set('mcp_user', $principal->user);
        $request->attributes->set('mcp_token', $principal->token);
        \Auth::setUser($principal->user);

        return $next($request);
    }

    private function authenticate(string $plainToken, Request $request): ?AuthenticatedPrincipal
    {
        if (0 === strpos($plainToken, 'fsmcp_oa_') && $this->oauthConfiguration->enabled()) {
            return $this->oauth->authenticateAccess($plainToken, $request->ip(), $this->oauthConfiguration->resource());
        }

        return $this->authenticator->authenticate($plainToken, $request->ip());
    }
}
