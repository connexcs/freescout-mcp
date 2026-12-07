<?php

namespace Modules\McpServer\Analysis;

/** Deterministic English-language signals, never a diagnosis or verification. */
final class TicketAnalyzer
{
    public function analyze(int $ticketId, array $threads, ?string $nextCursor): array
    {
        $classification = []; $signals = []; $code = []; $errors = []; $attachments = [];
        $description = null; $budget = 50000; $reasons = []; $positive = []; $negative = [];
        if (null !== $nextCursor) { $reasons['more_threads'] = true; }
        // Repositories return newest first. Describe the oldest customer message in this window.
        foreach (array_reverse($threads) as $thread) {
            $source = $this->source($thread);
            $body = mb_convert_encoding((string) ($thread['body'] ?? ''), 'UTF-8', 'UTF-8');
            $length = mb_strlen($body, 'UTF-8');
            $take = min(5000, $budget);
            if ($length > $take || $length >= 50000) { $reasons['body_truncated'] = true; }
            $body = mb_substr($body, 0, $take, 'UTF-8'); $budget -= mb_strlen($body, 'UTF-8');
            if (null === $description && 'customer_claim' === $source && '' !== trim($body)) {
                $description = $this->evidence($thread, $source, mb_substr($body, 0, 1000, 'UTF-8'));
            }
            // Limit work per line as well as per body; no email-supplied regex is evaluated.
            foreach (preg_split('/[\r\n]+|(?<=[.!?])\s+/u', $body) ?: [] as $line) {
                foreach (mb_str_split($line, 500, 'UTF-8') as $sentence) {
                    $sentence = trim($sentence);
                    if ('' === $sentence) { continue; }
                    $evidence = $this->evidence($thread, $source, $sentence);
                    $search = str_replace(["\u{2018}", "\u{2019}"], "'", $sentence);
                    $patterns = [
                        'bug' => '/\b(bug|defect|regression|crash(?:es|ed)?)\b/i',
                        'feature_request' => '/\b(feature request|enhancement|would be nice|could you add|would like to add)\b/i',
                        'configuration' => '/\b(configuration|misconfigured|not configured|settings|setup)\b/i',
                        'third_party' => '/\b(third[- ]party|external (?:service|provider)|upstream (?:issue|outage))\b/i',
                    ];
                    foreach ($patterns as $label => $pattern) {
                        preg_match_all($pattern, $search, $matches, PREG_OFFSET_CAPTURE);
                        foreach ($matches[0] as $match) {
                            $negated = $this->negated($search, $match[1]);
                            // Aggregate every inspected claim even after the evidence array is full.
                            if ($negated) { $negative[$label] = true; } else { $positive[$label] = true; }
                            $this->append($classification, array_merge($evidence, ['label' => $label, 'polarity' => $negated ? 'negated' : 'reported']), 20, $reasons);
                        }
                    }
                    if (preg_match('/\b(reproduced|replicated|reproducible|(?:can|able to|cannot|could not|unable to|can\x27t|couldn\x27t) (?:reproduce|replicate)|steps to reproduce|reproduction steps)\b/i', $search, $match, PREG_OFFSET_CAPTURE)) {
                        $assertion = ($this->negated($search, $match[0][1]) || preg_match('/^(?:cannot|could not|unable to|can\x27t|couldn\x27t)/i', $match[0][0])) ? 'negated' : (preg_match('/\b(steps to reproduce|reproduction steps)\b/i', $sentence) ? 'steps_described' : 'reported');
                        $this->append($signals, array_merge($evidence, ['kind' => 'reproduction', 'assertion' => $assertion]), 20, $reasons);
                    }
                    if ('team_note' === $source && preg_match('/\b(tested|verified|confirmed)\b/i', $search, $match, PREG_OFFSET_CAPTURE)) {
                        $this->append($signals, array_merge($evidence, ['kind' => 'team_testing', 'assertion' => $this->negated($search, $match[0][1]) ? 'negated' : 'reported']), 20, $reasons);
                    }
                    if (preg_match('/\b(error|exception|warning|fatal|failed|cannot|unable to)\b/i', $sentence)) {
                        $this->append($errors, $evidence, 10, $reasons);
                    }
                    if (preg_match('/(?:\$[a-z_]\w*|\b(?:function|class|return|import|SELECT|INSERT)\s+|\b\w+\s*\([^)]*\)\s*[{;]|```)/i', $sentence)) {
                        $this->append($code, $evidence, 10, $reasons);
                    }
                }
            }
            foreach ($thread['attachments'] ?? [] as $attachment) {
                $this->append($attachments, ['thread_id' => (int) $thread['id'], 'id' => (int) $attachment['id'],
                    'name' => mb_substr(mb_convert_encoding((string) ($attachment['name'] ?? ''), 'UTF-8', 'UTF-8'), 0, 200, 'UTF-8'),
                    'mime_type' => isset($attachment['mime_type']) ? mb_substr(mb_convert_encoding((string) $attachment['mime_type'], 'UTF-8', 'UTF-8'), 0, 100, 'UTF-8') : null,
                    'size' => isset($attachment['size']) ? (int) $attachment['size'] : null], 20, $reasons);
            }
        }
        $labels = array_keys(array_diff_key($positive, $negative));
        // Contradictory or ambiguous claims remain unknown, including positive/negative conflicts.
        $label = count($labels) === 1 && !array_intersect_key($positive, $negative) ? $labels[0] : 'unknown';
        return ['ticket_id' => $ticketId, 'method' => 'deterministic_heuristics', 'issue_description' => $description,
            'classification' => ['label' => $label, 'tentative' => true, 'evidence' => $classification],
            'signals' => $signals, 'code_snippets' => $code, 'error_messages' => $errors, 'attachments' => $attachments,
            'coverage' => ['threads_analyzed' => count($threads), 'next_cursor' => $nextCursor, 'partial' => (bool) $reasons, 'reasons' => array_keys($reasons)]];
    }

    private function source(array $thread): string
    {
        if ('customer' === ($thread['creator']['type'] ?? null) || 'customer' === ($thread['type'] ?? null)) { return 'customer_claim'; }
        if ('user' === ($thread['creator']['type'] ?? null)) { return 'note' === ($thread['type'] ?? null) ? 'team_note' : 'team_reply'; }
        return 'unknown';
    }

    private function evidence(array $thread, string $source, string $excerpt): array
    {
        return ['thread_id' => (int) $thread['id'], 'source' => $source, 'excerpt' => $excerpt];
    }

    private function negated(string $text, int $offset): bool
    {
        $before = substr($text, 0, $offset);
        $clauses = preg_split('/\b(?:but|however|yet|instead)\b/i', $before);
        $before = $clauses[count($clauses) - 1];
        return (bool) preg_match('/\b(?:not|no|never|cannot|can\x27t|couldn\x27t|unable to|hasn\x27t|haven\x27t|isn\x27t|wasn\x27t|didn\x27t|don\x27t)\b(?:\W+\w+){0,8}\W*$/i', $before);
    }

    private function append(array &$items, array $item, int $limit, array &$reasons): void
    {
        if (count($items) >= $limit) { $reasons['output_truncated'] = true; return; }
        $items[] = $item;
    }
}
