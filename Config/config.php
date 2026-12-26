<?php

$appHost = parse_url(env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';

return [
    'enabled' => filter_var(env('MCP_SERVER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'mutations_enabled' => filter_var(env('MCP_SERVER_MUTATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'restrict_recipients' => filter_var(env('MCP_SERVER_RESTRICT_RECIPIENTS', false), FILTER_VALIDATE_BOOLEAN),
    'upgrade_traffic_gate_ready' => filter_var(env('MCP_SERVER_UPGRADE_TRAFFIC_GATE_READY', false), FILTER_VALIDATE_BOOLEAN),
    'server_name' => 'freescout-mcp',
    'server_title' => 'FreeScout MCP Server',
    'server_version' => '1.1.0',
    'allowed_hosts' => array_values(array_unique(array_filter(array_map(
        'trim',
        explode(',', $appHost.','.env('MCP_SERVER_ALLOWED_HOSTS', ''))
    )))),
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', env('MCP_SERVER_ALLOWED_ORIGINS', ''))
    ))),
    'max_body_bytes' => (int) env('MCP_SERVER_MAX_BODY_BYTES', 1024 * 1024),
    'max_tool_output_bytes' => (int) env('MCP_SERVER_MAX_TOOL_OUTPUT_BYTES', 1024 * 1024),
    'catalog_ttl_ms' => (int) env('MCP_SERVER_CATALOG_TTL_MS', 300000),
    'token_pepper' => env('MCP_SERVER_TOKEN_PEPPER', env('APP_KEY', '')),
    'authenticated_rate_limit' => (int) env('MCP_SERVER_RATE_LIMIT', 120),
    'unauthenticated_rate_limit' => (int) env('MCP_SERVER_AUTH_RATE_LIMIT', 30),
    'oauth' => [
        'enabled' => filter_var(env('MCP_SERVER_OAUTH_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'issuer' => env('MCP_SERVER_OAUTH_ISSUER', env('APP_URL', 'http://localhost')),
        'dynamic_registration_enabled' => filter_var(env('MCP_SERVER_OAUTH_DCR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'access_token_lifetime_seconds' => (int) env('MCP_SERVER_OAUTH_ACCESS_TOKEN_LIFETIME', 3600),
        'refresh_token_lifetime_seconds' => (int) env('MCP_SERVER_OAUTH_REFRESH_TOKEN_LIFETIME', 2592000),
        'client_metadata_cache_seconds' => (int) env('MCP_SERVER_OAUTH_CIMD_CACHE', 3600),
    ],
    // Days to keep rows before `php artisan mcpserver:prune` deletes them; 0 keeps them forever.
    // Not cast here: a cast would turn "30days" into 30. RetentionPolicy validates the raw values.
    'retention' => [
        'oauth_days' => env('MCP_SERVER_RETENTION_OAUTH_DAYS', 30),
        'unused_client_days' => env('MCP_SERVER_RETENTION_UNUSED_CLIENT_DAYS', 7),
        'idempotency_days' => env('MCP_SERVER_RETENTION_IDEMPOTENCY_DAYS', 30),
        'audit_days' => env('MCP_SERVER_RETENTION_AUDIT_DAYS', 0),
    ],
    'tag_lookup_scan_limit' => max(200, min(10000, (int) env('MCP_SERVER_TAG_LOOKUP_SCAN_LIMIT', 2000))),
    'search_scan_limit' => max(1000, min(100000, (int) env('MCP_SERVER_SEARCH_SCAN_LIMIT', 5000))),
    'tag_creation_enabled' => filter_var(env('MCP_SERVER_TAG_CREATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'options' => [
        'personal_tokens_enabled' => ['default' => true],
        'allow_non_admin_tokens' => ['default' => true],
        'token_lifetime_days' => ['default' => 90],
        'mutations_enabled' => ['default' => false],
        'oauth_enabled' => ['default' => true],
    ],
];
