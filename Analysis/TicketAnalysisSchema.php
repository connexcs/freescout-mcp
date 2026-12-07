<?php

namespace Modules\McpServer\Analysis;

final class TicketAnalysisSchema
{
    public static function output(): array
    {
        $evidence = self::object([
            'thread_id' => ['type' => 'integer'],
            'source' => ['type' => 'string', 'enum' => ['customer_claim', 'team_note', 'team_reply', 'unknown']],
            'excerpt' => ['type' => 'string', 'maxLength' => 1000],
        ]);
        $classified = $evidence;
        $classified['properties']['label'] = ['type' => 'string', 'enum' => ['bug', 'feature_request', 'configuration', 'third_party']];
        $classified['properties']['polarity'] = ['type' => 'string', 'enum' => ['reported', 'negated']];
        $classified['required'] = array_keys($classified['properties']);
        $signal = $evidence;
        $signal['properties']['kind'] = ['type' => 'string', 'enum' => ['reproduction', 'team_testing']];
        $signal['properties']['assertion'] = ['type' => 'string', 'enum' => ['reported', 'negated', 'steps_described']];
        $signal['required'] = array_keys($signal['properties']);
        return self::object([
            'ticket_id' => ['type' => 'integer'], 'method' => ['type' => 'string', 'const' => 'deterministic_heuristics'],
            'issue_description' => ['anyOf' => [$evidence, ['type' => 'null']]],
            'classification' => self::object([
                'label' => ['type' => 'string', 'enum' => ['bug', 'feature_request', 'configuration', 'third_party', 'unknown']],
                'tentative' => ['type' => 'boolean', 'const' => true], 'evidence' => self::items($classified, 20),
            ]),
            'signals' => self::items($signal, 20), 'code_snippets' => self::items($evidence, 10), 'error_messages' => self::items($evidence, 10),
            'attachments' => self::items(self::object([
                'thread_id' => ['type' => 'integer'], 'id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'maxLength' => 200],
                'mime_type' => ['type' => ['string', 'null'], 'maxLength' => 100], 'size' => ['type' => ['integer', 'null']],
            ]), 20),
            'coverage' => self::object([
                'threads_analyzed' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                'next_cursor' => ['type' => ['string', 'null']], 'partial' => ['type' => 'boolean'],
                'reasons' => self::items(['type' => 'string', 'enum' => ['more_threads', 'body_truncated', 'output_truncated']], 3),
            ]),
        ]);
    }

    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    private static function items(array $schema, int $maximum): array { return ['type' => 'array', 'items' => $schema, 'maxItems' => $maximum]; }
}
