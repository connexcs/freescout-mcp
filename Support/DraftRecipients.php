<?php

namespace Modules\McpServer\Support;

use Mcp\Exception\ToolCallException;

final class DraftRecipients
{
    /** Null means omitted; an explicit empty CC/BCC list clears the field. */
    public static function resolve(?array $to, ?array $cc, ?array $bcc, array $inherited): array
    {
        $result = [];
        foreach (['to' => $to, 'cc' => $cc, 'bcc' => $bcc] as $field => $override) {
            $values = $override ?? ($inherited[$field] ?? []);
            if (!is_array($values) || count($values) > 50) { throw new ToolCallException('Invalid draft recipients.'); }
            $normalized = [];
            foreach ($values as $value) {
                if (!is_string($value) || strlen($value) > 191 || false === filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    throw new ToolCallException('Invalid draft recipients; provide explicit recipient overrides.');
                }
                $normalized[] = mb_strtolower($value);
            }
            $result[$field] = array_values(array_unique($normalized));
        }
        if (!$result['to']) { throw new ToolCallException('Ticket has no reply recipient.'); }
        return $result;
    }
}
