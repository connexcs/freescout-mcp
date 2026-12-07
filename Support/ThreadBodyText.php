<?php

namespace Modules\McpServer\Support;

final class ThreadBodyText
{
    public static function convert(string $html, callable $converter, int $threadId, callable $logger): array
    {
        $fallback = false;
        try {
            $text = $converter();
            if (!is_string($text)) {
                throw new \UnexpectedValueException('Thread body converter did not return text.');
            }
        } catch (\Throwable $exception) {
            $fallback = true;
            // Do not log the exception message or the body: both can contain email content.
            try {
                $logger(['thread_id' => $threadId, 'exception_type' => get_class($exception)]);
            } catch (\Throwable $loggingException) {
                // A logging outage must not prevent reading a ticket.
            }
            $text = html_entity_decode(strip_tags(str_ireplace(
                ['<br>', '<br/>', '<br />', '</p>', '</div>', '</tr>'],
                "\n",
                $html
            )), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        }

        // Normalize before truncation so malformed email bytes cannot break JSON output.
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return ['body' => mb_substr($text, 0, 50000, 'UTF-8'), 'body_fallback' => $fallback];
    }
}
