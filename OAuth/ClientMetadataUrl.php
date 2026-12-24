<?php

namespace Modules\McpServer\OAuth;

final class ClientMetadataUrl
{
    /**
     * A Client ID Metadata Document URL must be HTTPS on the default port,
     * with a non-root path and no credentials, query, or fragment.
     */
    public static function isValid(string $url): bool
    {
        if (strlen($url) > 2048 || 1 === preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);

        return false !== $parts
            && 'https' === strtolower((string) ($parts['scheme'] ?? ''))
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && !isset($parts['port'])
            && isset($parts['path'])
            && '/' !== $parts['path']
            && false === strpos($parts['path'], '/../')
            && false === strpos($parts['path'], '/./');
    }
}
