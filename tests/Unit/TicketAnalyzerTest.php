<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Analysis\TicketAnalyzer;
use Modules\McpServer\Analysis\TicketAnalysisSchema;
use Modules\McpServer\Support\ThreadBodyText;
use Modules\McpServer\Tests\Support\FakeReadRepository;
use Modules\McpServer\Tools\ReadToolService;
use PHPUnit\Framework\TestCase;

final class TicketAnalyzerTest extends TestCase
{
    /** @dataProvider issueTypes */
    public function testClassificationsAreTentativeClaimsWithEvidence(string $text, string $expected): void
    {
        $result = $this->analyze([$this->thread(1, $text)]);
        self::assertSame($expected, $result['classification']['label']);
        self::assertTrue($result['classification']['tentative']);
        self::assertSame('customer_claim', $result['issue_description']['source']);
        if ('unknown' !== $expected) { self::assertSame(1, $result['classification']['evidence'][0]['thread_id']); }
        self::assertArrayNotHasKey('root_cause', $result);
        self::assertArrayNotHasKey('suggested_solution', $result);
        $validator = new \Opis\JsonSchema\Validator();
        self::assertTrue($validator->validate(json_decode(json_encode($result)), json_decode(json_encode(TicketAnalysisSchema::output())))->isValid());
    }

    public static function issueTypes(): array
    {
        return [['A regression causes a crash.', 'bug'], ['Could you add a dashboard?', 'feature_request'], ['The service is not configured.', 'configuration'], ['The external provider has an outage.', 'third_party'], ['Please help.', 'unknown'], ['It is not a bug.', 'unknown'], ['This bug needs a configuration change.', 'unknown'], ['A bug. Actually not a bug.', 'unknown'], ["I don't think it is a bug", 'unknown'], ['I do not believe this is a bug', 'unknown'], ['A bug but not a bug', 'unknown']];
    }

    public function testClassificationAggregatesClaimsBeyondEvidenceLimit(): void
    {
        $result = $this->analyze([$this->thread(1, str_repeat('A bug. ', 20).'This is not a bug.')]);
        self::assertCount(20, $result['classification']['evidence']);
        self::assertSame('unknown', $result['classification']['label']);
        self::assertContains('output_truncated', $result['coverage']['reasons']);
    }

    public function testNegatedSignalsAndTeamNotesRemainSeparateFromCustomerClaims(): void
    {
        $result = $this->analyze([
            $this->thread(3, 'Tested and reproduced locally.', 'note', 'user'),
            $this->thread(2, 'Not reproduced and not tested.', 'note', 'user'),
            $this->thread(1, 'Steps to reproduce: click Save. Error: cannot save. $result = send();', 'customer'),
        ]);
        $reproduction = array_values(array_filter($result['signals'], function ($signal) { return 'reproduction' === $signal['kind']; }));
        self::assertSame(['steps_described', 'negated', 'reported'], array_column($reproduction, 'assertion'));
        self::assertSame(['customer_claim', 'team_note', 'team_note'], array_column($reproduction, 'source'));
        self::assertNotEmpty($result['code_snippets']);
        self::assertNotEmpty($result['error_messages']);
    }

    public function testCommonReproductionNegationsIncludeContractionsAndUnicodeApostrophes(): void
    {
        foreach (["Can't reproduce", "Couldn't reproduce", 'Can’t reproduce', 'Couldn’t reproduce', 'Cannot reproduce', 'Could not reproduce', 'Unable to reproduce', 'Not reproduced', 'Not reproducible', "Couldn't replicate"] as $claim) {
            $result = $this->analyze([$this->thread(1, $claim, 'note', 'user')]);
            self::assertSame('negated', $result['signals'][0]['assertion'], $claim);
            self::assertSame('team_note', $result['signals'][0]['source']);
        }
        self::assertSame('reported', $this->analyze([$this->thread(1, 'Can reproduce')])['signals'][0]['assertion']);
        self::assertSame('unknown', $this->analyze([$this->thread(1, 'I don’t think it is a bug')])['classification']['label']);
    }

    public function testEmptyAndMalformedHtmlFallbackRemainSafe(): void
    {
        self::assertNull($this->analyze([])['issue_description']);
        self::assertSame('unknown', $this->analyze([])['classification']['label']);
        $converted = ThreadBodyText::convert("<div>Not a bug<br style='x'>Not reproduced\xFF", function () { throw new \Error(); }, 1, function () {});
        $result = $this->analyze([$this->thread(1, $converted['body'])]);
        self::assertSame('unknown', $result['classification']['label']);
        self::assertSame('negated', $result['signals'][0]['assertion']);
        self::assertIsString(json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testPaginationBoundsAndContinuationAreExplicit(): void
    {
        $repository = new FakeReadRepository(); $repository->tickets[7] = ['id' => 7];
        $repository->threads = array_map(function ($id) { return $this->thread($id, 'A bug.'); }, range(1, 60));
        $tools = new ReadToolService($repository);
        $first = $tools->analyzeTicket(['ticket_id' => 7, 'max_threads' => 30]);
        self::assertCount(2, $repository->threadCalls);
        self::assertSame(30, $first['coverage']['threads_analyzed']);
        self::assertTrue($first['coverage']['partial']);
        self::assertContains('more_threads', $first['coverage']['reasons']);
        $second = $tools->analyzeTicket(['ticket_id' => 7, 'cursor' => $first['coverage']['next_cursor'], 'max_threads' => 30]);
        self::assertNull($second['coverage']['next_cursor']);
        self::assertNotSame($first['classification']['evidence'][0]['thread_id'], $second['classification']['evidence'][0]['thread_id']);
        self::assertLessThan(100000, strlen(json_encode($first)));
    }

    public function testBodyAndAttachmentOutputLimitsAreReported(): void
    {
        $thread = $this->thread(1, str_repeat('Error: failed. ', 6000));
        $thread['attachments'] = array_map(function ($id) { return ['id' => $id, 'name' => str_repeat('n', 500), 'size' => 42]; }, range(1, 30));
        $result = $this->analyze([$thread]);
        self::assertTrue($result['coverage']['partial']);
        self::assertContains('body_truncated', $result['coverage']['reasons']);
        self::assertContains('output_truncated', $result['coverage']['reasons']);
        self::assertCount(20, $result['attachments']);
        self::assertSame(1, $result['attachments'][0]['thread_id']);
        self::assertLessThan(100000, strlen(json_encode($result)));
    }

    public function testInaccessibleTicketDoesNotRetrieveAnyThreads(): void
    {
        $repository = new FakeReadRepository();
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Ticket not found.');
        try { (new ReadToolService($repository))->analyzeTicket(['ticket_id' => 999]); }
        finally { self::assertSame([], $repository->threadCalls); }
    }

    private function thread(int $id, string $body, string $type = 'customer', string $creator = 'customer'): array
    {
        return ['id' => $id, 'body' => $body, 'type' => $type, 'creator' => ['type' => $creator]];
    }

    private function analyze(array $threads): array { return (new TicketAnalyzer())->analyze(7, $threads, null); }
}
