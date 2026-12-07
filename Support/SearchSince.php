<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

final class SearchSince
{
    public static function parse($value, \DateTimeImmutable $now): string
    {
        if (!is_string($value) || strlen($value) > 64) {
            throw new ToolCallException('Date filter must be an ISO timestamp or a positive duration such as 7d, 24h, or 30m.');
        }
        if (preg_match('/\A([1-9][0-9]{0,6})([dhm])\z/', $value, $match)) {
            $seconds = (int) $match[1] * ['d' => 86400, 'h' => 3600, 'm' => 60][$match[2]];
            $date = $now->sub(new \DateInterval('PT'.$seconds.'S'));
        } else {
            if (!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value)) {
                throw new ToolCallException('Date filter must include seconds and a timezone, or use a positive d/h/m duration.');
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if (false === $date || (is_array($errors) && ($errors['warning_count'] || $errors['error_count']))) {
                throw new ToolCallException('Invalid date filter.');
            }
        }
        $utc = $date->setTimezone(new \DateTimeZone('UTC'));
        if ($utc < new \DateTimeImmutable('1000-01-01T00:00:00Z') || $utc > new \DateTimeImmutable('9999-12-31T23:59:59Z')) {
            throw new ToolCallException('Date filter is outside the supported range (1000–9999 UTC).');
        }
        return $utc->format('Y-m-d H:i:s');
    }
}
