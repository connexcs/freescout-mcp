<?php

namespace Modules\McpServer\OAuth;

final class ClientMetadataValidator
{
    private const MAX_STRING_LENGTH = 2048;
    private const MAX_REDIRECT_URIS = 20;
    private const MAX_LIST_ENTRIES = 10;
    private const MAX_LIST_ENTRY_LENGTH = 100;
    private const OPTIONAL_STRINGS = ['client_uri', 'logo_uri', 'scope', 'software_id', 'software_version'];

    /**
     * Returns only the known fields, so nothing else a client submits is stored.
     *
     * @param array<string, mixed> $metadata @return array<string, mixed>
     */
    public function validate(array $metadata, ?string $expectedClientId = null): array
    {
        $clientId = $expectedClientId ?? (isset($metadata['client_id']) && is_string($metadata['client_id']) ? $metadata['client_id'] : '');
        $name = isset($metadata['client_name']) && is_string($metadata['client_name']) ? trim($metadata['client_name']) : '';
        $redirects = $metadata['redirect_uris'] ?? null;

        if (null !== $expectedClientId && (!isset($metadata['client_id']) || !is_string($metadata['client_id']) || !hash_equals($expectedClientId, $metadata['client_id']))) {
            throw new OAuthException('invalid_client', 'The metadata client_id does not match its document URL.');
        }
        if ('' === $clientId || '' === $name || strlen($name) > 150 || !is_array($redirects) || [] === $redirects) {
            throw new OAuthException('invalid_client_metadata', 'client_name and at least one redirect_uri are required.');
        }
        if (count($redirects) > self::MAX_REDIRECT_URIS) {
            throw new OAuthException('invalid_client_metadata', 'At most '.self::MAX_REDIRECT_URIS.' redirect_uris are accepted.');
        }
        if (($metadata['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            throw new OAuthException('invalid_client_metadata', 'Only public clients using token_endpoint_auth_method none are supported.');
        }
        if (isset($metadata['grant_types']) && (!is_array($metadata['grant_types']) || !in_array('authorization_code', $metadata['grant_types'], true))) {
            throw new OAuthException('invalid_client_metadata', 'The authorization_code grant is required.');
        }
        if (isset($metadata['response_types']) && (!is_array($metadata['response_types']) || !in_array('code', $metadata['response_types'], true))) {
            throw new OAuthException('invalid_client_metadata', 'The code response type is required.');
        }
        foreach (['grant_types', 'response_types'] as $field) {
            if (isset($metadata[$field]) && !$this->isShortStringList($metadata[$field])) {
                throw new OAuthException('invalid_client_metadata', $field.' must be a short list of strings.');
            }
        }
        if (isset($metadata['application_type']) && !in_array($metadata['application_type'], ['web', 'native'], true)) {
            throw new OAuthException('invalid_client_metadata', 'application_type must be web or native.');
        }

        $validated = [];
        foreach ($redirects as $redirect) {
            if (!is_string($redirect) || strlen($redirect) > self::MAX_STRING_LENGTH || !$this->validRedirectUri($redirect)) {
                throw new OAuthException('invalid_redirect_uri', 'Redirect URIs must use HTTPS or loopback HTTP without fragments, in at most '.self::MAX_STRING_LENGTH.' characters.');
            }
            $validated[] = $redirect;
        }

        $result = [
            'client_id' => $clientId,
            'client_name' => $name,
            'redirect_uris' => array_values(array_unique($validated)),
            'token_endpoint_auth_method' => 'none',
            'grant_types' => array_values($metadata['grant_types'] ?? ['authorization_code', 'refresh_token']),
            'response_types' => array_values($metadata['response_types'] ?? ['code']),
            'application_type' => $metadata['application_type'] ?? 'web',
        ];
        foreach (self::OPTIONAL_STRINGS as $field) {
            if (isset($metadata[$field]) && is_string($metadata[$field]) && strlen($metadata[$field]) <= self::MAX_STRING_LENGTH) {
                $result[$field] = $metadata[$field];
            }
        }

        return $result;
    }

    public function assertExactRedirect(array $metadata, string $redirectUri): void
    {
        foreach ($metadata['redirect_uris'] ?? [] as $registered) {
            if (is_string($registered) && (hash_equals($registered, $redirectUri) || $this->matchesVariableLoopbackPort($registered, $redirectUri))) {
                return;
            }
        }

        throw new OAuthException('invalid_request', 'redirect_uri is not registered for this client.');
    }

    private function isShortStringList(array $values): bool
    {
        if (count($values) > self::MAX_LIST_ENTRIES) {
            return false;
        }
        foreach ($values as $value) {
            if (!is_string($value) || strlen($value) > self::MAX_LIST_ENTRY_LENGTH) {
                return false;
            }
        }

        return true;
    }

    private function validRedirectUri(string $uri): bool
    {
        if (1 === preg_match('/[\x00-\x20\x7f]/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        if (false === $parts || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        return 'https' === $scheme || ('http' === $scheme && in_array($host, ['localhost', '127.0.0.1', '::1'], true));
    }

    private function matchesVariableLoopbackPort(string $registered, string $requested): bool
    {
        $expected = parse_url($registered);
        $actual = parse_url($requested);
        if (false === $expected || false === $actual || isset($expected['port']) || !isset($actual['port'])) {
            return false;
        }
        $host = strtolower((string) ($expected['host'] ?? ''));
        if (!in_array($host, ['127.0.0.1', '::1'], true) || $actual['port'] < 1 || $actual['port'] > 65535) {
            return false;
        }

        foreach (['scheme', 'host', 'path', 'query'] as $part) {
            if (($expected[$part] ?? null) !== ($actual[$part] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
