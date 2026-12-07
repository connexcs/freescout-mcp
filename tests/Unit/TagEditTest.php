<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Support\TagEdit;
use Modules\McpServer\Mutations\MutationToolService;
use Modules\McpServer\Tests\Support\FakeMutationRepository;
use Modules\McpServer\Tests\Support\FakeMutationRunner;
use PHPUnit\Framework\TestCase;

final class TagEditTest extends TestCase
{
    public function testPreservesUnrelatedIdsAndSupportsClear(): void
    {
        self::assertSame([1, 2, 3], TagEdit::ids([1, 2], [2, 3], 'add'));
        self::assertSame([1], TagEdit::ids([1, 2], [2, 99], 'remove'));
        self::assertSame([3], TagEdit::ids([1, 2], [3], 'replace'));
        self::assertSame([], TagEdit::ids([1, 2], [], 'replace'));
        // Each locked operation uses the latest committed set, preserving a prior add.
        self::assertSame([1, 2, 3], TagEdit::ids(TagEdit::ids([1], [2], 'add'), [3], 'add'));
    }

    public function testNamesAreTrimmedAndDeduplicatedAcrossCase(): void
    {
        self::assertSame(['VIP', 'priority'], TagEdit::names([' vip ', 'VIP', 'priority'], 'add'));
        self::assertSame(['σ'], TagEdit::names(['Σ', 'ς', 'σ'], 'add'));
        self::assertSame(TagEdit::key('Straße'), TagEdit::key('STRASSE'));
        self::assertSame([], TagEdit::names([], 'replace'));
        self::assertSame(['älPHA'], TagEdit::names(['Älpha', 'älPHA'], 'add'));
        self::assertSame(TagEdit::key('Älpha'), TagEdit::key('älPHA'));
    }

    public function testServicePreservesOptionsInFingerprintAndRedactsNames(): void
    {
        $repository = new FakeMutationRepository(); $runner = new FakeMutationRunner();
        $arguments = ['ticket_id' => 7, 'tags' => ['Secret'], 'action' => 'add', 'create_missing' => true, 'idempotency_key' => 'tag-create-0001'];
        (new MutationToolService($repository, $runner))->setTicketTags($arguments);
        self::assertSame(['tags', 7, ['Secret'], 'add', true], $repository->calls[0]);
        self::assertSame('add', $runner->executions[0]['safeMeta']['action']);
        self::assertStringNotContainsString('Secret', json_encode($runner->executions[0]['safeMeta']));
    }

    /** @dataProvider repositoryFailures */
    public function testRepositoryFailuresAreOwnedByExecutorAudit(string $message): void
    {
        $repository = $this->createMock(\Modules\McpServer\Contracts\MutationRepository::class);
        $repository->method('setTicketTags')->willThrowException(new ToolCallException($message));
        $runner = new FakeMutationRunner();
        try {
            (new MutationToolService($repository, $runner))->setTicketTags(['ticket_id' => 7, 'tags' => ['priority'], 'idempotency_key' => 'audit-failure-001']);
            self::fail('Expected repository failure.');
        } catch (ToolCallException $exception) { self::assertSame($message, $exception->getMessage()); }
        self::assertCount(1, $runner->executions);
        self::assertSame([], $runner->validationFailures);
    }

    public static function repositoryFailures(): array
    {
        return [[TagEdit::OWN_TRANSACTION_REQUIRED], [TagEdit::READ_COMMITTED_REQUIRED], [TagEdit::CREATION_DENIED], [TagEdit::MIGRATION_REQUIRED], [TagEdit::LOOKUP_LIMIT]];
    }

    /** @dataProvider invalidNames */
    public function testRejectsInvalidActionsAndNames($tags, string $action): void
    {
        $this->expectException(ToolCallException::class);
        TagEdit::names($tags, $action);
    }

    public static function invalidNames(): array
    {
        return [[[], 'add'], [[], 'remove'], [[' '], 'replace'], [[str_repeat('x', 192)], 'add'], [['x'], 'send'], [null, 'replace'], [array_fill(0, 51, 'x'), 'add']];
    }
}
