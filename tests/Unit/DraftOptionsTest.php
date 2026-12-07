<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Exception\ToolCallException;
use Modules\McpServer\Support\DraftBody;
use Modules\McpServer\Support\DraftRecipients;
use Modules\McpServer\Mutations\MutationToolService;
use Modules\McpServer\Tests\Support\FakeMutationRepository;
use Modules\McpServer\Tests\Support\FakeMutationRunner;
use PHPUnit\Framework\TestCase;

final class DraftOptionsTest extends TestCase
{
    public function testMarkdownEscapesCodeAndRawHtmlAndRejectsUnsafeLinks(): void
    {
        $html = DraftBody::render("A **bold** *word* and `a < b`\n\n- one\n- two\n\n```php\n<script>alert(1)</script>\n```\n\n<img src=x onerror=alert(1)>\n\n[unsafe](javascript:alert%281%29)", 'markdown');
        self::assertStringContainsString('<strong>bold</strong>', $html);
        self::assertStringContainsString('<em>word</em>', $html);
        self::assertStringContainsString('<ul>', $html);
        self::assertStringContainsString('<pre><code', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img ', $html);
        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertSame('**plain** &lt;x&gt;', DraftBody::render('**plain** <x>', 'plain'));
    }

    public function testOmittedFieldsInheritAndExplicitFieldsReplaceOrClear(): void
    {
        $inherited = ['to' => ['TO@EXAMPLE.TEST'], 'cc' => ['cc@example.test'], 'bcc' => ['bcc@example.test']];
        $all = DraftRecipients::resolve(null, null, null, $inherited);
        self::assertSame(['to@example.test'], $all['to']);
        self::assertSame($inherited['cc'], $all['cc']);
        self::assertSame($inherited['bcc'], $all['bcc']);
        foreach (['to', 'cc', 'bcc'] as $field) {
            $override = [null, null, null];
            $override[array_search($field, ['to', 'cc', 'bcc'], true)] = ['new@example.test'];
            self::assertSame(['new@example.test'], DraftRecipients::resolve(...array_merge($override, [$inherited]))[$field]);
        }
        self::assertSame(['to' => ['to@example.test'], 'cc' => [], 'bcc' => []], DraftRecipients::resolve(null, [], [], $inherited));
        self::assertSame(['to' => ['explicit@example.test'], 'cc' => [], 'bcc' => []], DraftRecipients::resolve(['explicit@example.test'], null, null, []));
    }

    /** @dataProvider missingRecipients */
    public function testRequiresNonemptyTo(?array $to, array $inherited): void
    {
        $this->expectException(ToolCallException::class);
        DraftRecipients::resolve($to, null, null, $inherited);
    }

    public static function missingRecipients(): array { return [[null, []], [[], ['to' => ['customer@example.test']]]]; }

    public function testNewFieldsReachIdempotencyFingerprintWithoutEnteringAudit(): void
    {
        $runner = new FakeMutationRunner(); $repository = new FakeMutationRepository();
        $arguments = ['ticket_id' => 7, 'body' => '**Secret**', 'body_format' => 'markdown', 'to' => ['new@example.test'], 'cc' => [], 'idempotency_key' => 'draft-options-01'];
        (new MutationToolService($repository, $runner))->createDraftReply($arguments);
        self::assertSame($arguments, $runner->executions[0]['requestData']);
        self::assertSame(['new@example.test'], $repository->calls[0][5]);
        self::assertNull($repository->calls[0][4]);
        self::assertSame('markdown', $repository->calls[0][6]);
        self::assertStringNotContainsString('Secret', json_encode($runner->executions[0]['safeMeta']));
        self::assertStringNotContainsString('new@example.test', json_encode($runner->executions[0]['safeMeta']));
    }

    /** @dataProvider invalidOptions */
    public function testRejectsInvalidOptionsBeforeMutation(array $options): void
    {
        $repository = new FakeMutationRepository();
        $this->expectException(ToolCallException::class);
        try {
            (new MutationToolService($repository, new FakeMutationRunner()))->createDraftReply(array_merge(['ticket_id' => 7, 'body' => 'x', 'idempotency_key' => 'draft-options-02'], $options));
        } finally { self::assertSame([], $repository->calls); }
    }

    public static function invalidOptions(): array
    {
        return [[['body_format' => 'html']], [['to' => []]], [['to' => ['bad']]], [['bcc' => null]], [['cc' => array_fill(0, 51, 'a@example.test')]], [['body' => str_repeat('x', 100001)]]];
    }
}
