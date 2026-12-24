<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Mutations\MutationToolService;
use Modules\McpServer\Support\RecipientRestriction;
use Modules\McpServer\Tests\Support\FakeMutationRepository;
use Modules\McpServer\Tests\Support\FakeMutationRunner;
use PHPUnit\Framework\TestCase;

final class RecipientRestrictionTest extends TestCase
{
    /** @dataProvider allowedRecipients */
    public function testAllowsAddressesAlreadyOnTheTicket(array $requested, array $known): void
    {
        RecipientRestriction::assertKnown($requested, $known);
        $this->addToAssertionCount(1);
    }

    public static function allowedRecipients(): array
    {
        return [
            'nothing requested' => [[], []],
            'exact' => [['a@example.test'], ['b@example.test', 'a@example.test']],
            'known differs in case and spacing' => [['a@example.test'], [' A@Example.TEST ']],
            'requested differs in case' => [['A@EXAMPLE.TEST'], ['a@example.test']],
            'known list has empty values' => [['a@example.test'], [null, '', 'a@example.test']],
        ];
    }

    /** @dataProvider rejectedRecipients */
    public function testRejectsOtherAddressesWithoutEchoingThem(array $requested, array $known): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessageMatches('/\A'.preg_quote(RecipientRestriction::NOT_ON_TICKET, '/').'\z/');
        RecipientRestriction::assertKnown($requested, $known);
    }

    public static function rejectedRecipients(): array
    {
        return [
            'nothing known' => [['new@example.test'], []],
            'one of several' => [['a@example.test', 'new@example.test'], ['a@example.test']],
            'suffix lookalike' => [['a@example.test.invalid'], ['a@example.test']],
            'same domain' => [['new@example.test'], ['a@example.test']],
        ];
    }

    /** @dataProvider restrictedOperations */
    public function testRejectionIsLeftToTheExecutorToAuditAsDenied(string $method, array $arguments, string $message): void
    {
        $repository = new FakeMutationRepository();
        $repository->recipientFailure = new ToolCallException($message);
        $runner = new FakeMutationRunner();

        try {
            (new MutationToolService($repository, $runner))->$method($arguments + ['body' => 'x', 'idempotency_key' => 'restrict-key-01']);
            self::fail('Expected recipient restriction failure.');
        } catch (ToolCallException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertCount(1, $runner->executions);
        self::assertSame([], $runner->validationFailures);
    }

    public static function restrictedOperations(): array
    {
        return [
            'reply' => ['sendReply', ['ticket_id' => 7, 'cc' => ['new@example.test'], 'confirm_send' => true], RecipientRestriction::NOT_ON_TICKET],
            'draft' => ['createDraftReply', ['ticket_id' => 7, 'to' => ['new@example.test']], RecipientRestriction::NOT_ON_TICKET],
            'ticket' => ['createTicket', ['mailbox_id' => 1, 'subject' => 'x', 'customer_email' => 'new@example.test', 'confirm_send' => true], RecipientRestriction::UNKNOWN_CUSTOMER],
        ];
    }
}
