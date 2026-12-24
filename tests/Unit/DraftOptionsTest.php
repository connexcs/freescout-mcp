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

    /** @dataProvider markdownImages */
    public function testMarkdownImagesRenderOnlyTheirAltText(string $markdown, string $expected): void
    {
        self::assertSame($expected."\n", DraftBody::render($markdown, 'markdown'));
    }

    public static function markdownImages(): array
    {
        return [
            'inline' => ['See ![a chart](https://images.example.test/a.png?d=1) here', '<p>See a chart here</p>'],
            'empty alt' => ['See ![](https://images.example.test/a.png) here', '<p>See  here</p>'],
            'title' => ['![chart](https://images.example.test/a.png "Hidden title")', '<p>chart</p>'],
            'full reference' => ["![chart][ref]\n\n[ref]: https://images.example.test/a.png \"Hidden title\"", '<p>chart</p>'],
            'shortcut reference' => ["![chart]\n\n[chart]: https://images.example.test/a.png", '<p>chart</p>'],
            'inside link' => ['[![chart](https://images.example.test/a.png)](https://example.test/page)', '<p><a href="https://example.test/page">chart</a></p>'],
            'nested image' => ['![outer ![inner](https://images.example.test/b.png)](https://images.example.test/a.png)', '<p>outer inner</p>'],
            'link in alt' => ['![a [link](https://example.test/page)](https://images.example.test/a.png)', '<p>a link</p>'],
            'data URI' => ['![pixel](data:image/png;base64,iVBORw0KGgo=)', '<p>pixel</p>'],
            'protocol relative' => ['![pixel](//images.example.test/a.png)', '<p>pixel</p>'],
            'formatted alt' => ["![**bold** `a < b`\nnext](https://images.example.test/a.png)", "<p>bold a &lt; b\nnext</p>"],
            'HTML in alt' => ['![<img src=x>](https://images.example.test/a.png)', '<p>&lt;img src=x&gt;</p>'],
            'raw inline HTML' => ['Raw <img src="https://images.example.test/a.png"> image', '<p>Raw &lt;img src="https://images.example.test/a.png"&gt; image</p>'],
            'raw block HTML' => ['<img src="https://images.example.test/a.png">', '&lt;img src="https://images.example.test/a.png"&gt;'],
        ];
    }

    public function testMarkdownWithoutImagesStillRenders(): void
    {
        $html = DraftBody::render("[docs](https://example.test/docs \"Docs\") **bold** *word* `![x](y)`\n\n- one\n\n1. first\n\n```\n![x](y)\n```", 'markdown');
        self::assertStringContainsString('<a href="https://example.test/docs" title="Docs">docs</a>', $html);
        self::assertStringContainsString('<strong>bold</strong> <em>word</em> <code>![x](y)</code>', $html);
        self::assertStringContainsString("<ul>\n<li>one</li>\n</ul>", $html);
        self::assertStringContainsString("<ol>\n<li>first</li>\n</ol>", $html);
        self::assertStringContainsString("<pre><code>![x](y)\n</code></pre>", $html);
        self::assertSame('![x](https://example.test/a.png)', DraftBody::render('![x](https://example.test/a.png)', 'plain'));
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
