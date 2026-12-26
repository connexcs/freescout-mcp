<?php

namespace Modules\McpServer\Tests\Unit;

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Server\Stateless\RequestMeta;
use Modules\McpServer\KnowledgeBase\KnowledgeBaseRepository;
use Modules\McpServer\KnowledgeBase\KnowledgeBaseToolService;
use Modules\McpServer\Security\McpRequestContext;
use Modules\McpServer\Services\McpServerFactory;
use Modules\McpServer\Tests\Support\FakeKnowledgeBaseHost;
use Modules\McpServer\Tests\Support\FakeReadRepository;
use Modules\McpServer\Tools\ReadToolCatalogue;
use Modules\McpServer\Tools\ReadToolService;
use PHPUnit\Framework\TestCase;

final class ReadToolCatalogueTest extends TestCase
{
    public function testListsPermissionSafeReadOnlyTools(): void
    {
        $protocol = (new McpServerFactory([], new ReadToolCatalogue(new ReadToolService(new FakeReadRepository()))))->build();
        $body = $this->call($protocol, 'tools/list');
        $tools = $body['result']['tools'];
        $names = array_column($tools, 'name');

        self::assertCount(10, $tools);
        self::assertSame('freescout_get_ticket', $tools[0]['name']);
        self::assertContains('freescout_get_ticket_tags', $names);
        self::assertContains('freescout_search_tags', $names);
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint']);
            self::assertFalse($tool['annotations']['destructiveHint']);
        }
        // Only lookups of internal records are closed-world; the rest return externally authored text.
        self::assertSame([
            'freescout_get_ticket' => true,
            'freescout_get_ticket_context' => true,
            'freescout_get_ticket_threads' => true,
            'freescout_analyze_ticket' => true,
            'freescout_search_tickets' => true,
            'freescout_get_mailboxes' => false,
            'freescout_search_customers' => true,
            'freescout_search_users' => false,
            'freescout_get_ticket_tags' => false,
            'freescout_search_tags' => false,
        ], array_combine($names, array_map(static fn (array $tool) => $tool['annotations']['openWorldHint'], $tools)));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testKnowledgeBaseToolsAreReadOnlyAndOpenWorld(): void
    {
        FakeKnowledgeBaseHost::install();
        $knowledgeBase = new KnowledgeBaseToolService(new KnowledgeBaseRepository(new McpRequestContext()));
        $protocol = (new McpServerFactory([], new ReadToolCatalogue(new ReadToolService(new FakeReadRepository()), $knowledgeBase)))->build();
        $annotations = array_column($this->call($protocol, 'tools/list')['result']['tools'], 'annotations', 'name');

        self::assertCount(14, $annotations);
        $names = ['freescout_search_kb_articles', 'freescout_get_kb_article', 'freescout_search_kb_categories', 'freescout_get_kb_category'];
        foreach ($names as $name) {
            self::assertArrayHasKey($name, $annotations);
            self::assertTrue($annotations[$name]['openWorldHint'], $name);
            self::assertTrue($annotations[$name]['readOnlyHint'], $name);
            self::assertFalse($annotations[$name]['destructiveHint'], $name);
        }
    }

    public function testCallsToolAndReturnsStructuredContent(): void
    {
        $repository = new FakeReadRepository();
        $repository->tickets[7] = ['id' => 7, 'subject' => 'Allowed'];
        $protocol = (new McpServerFactory([], new ReadToolCatalogue(new ReadToolService($repository))))->build();
        $body = $this->call($protocol, 'tools/call', ['name' => 'freescout_get_ticket', 'arguments' => ['ticket_id' => 7]]);

        self::assertSame(7, $body['result']['structuredContent']['ticket']['id']);
        self::assertFalse($body['result']['isError']);
    }

    public function testReadsTagsForAccessibleTicket(): void
    {
        $repository = new FakeReadRepository();
        $repository->tickets[7] = ['id' => 7, 'subject' => 'Allowed'];
        $protocol = (new McpServerFactory([], new ReadToolCatalogue(new ReadToolService($repository))))->build();
        $body = $this->call($protocol, 'tools/call', ['name' => 'freescout_get_ticket_tags', 'arguments' => ['ticket_id' => 7]]);

        self::assertSame('priority', $body['result']['structuredContent']['tags'][0]['name']);
        self::assertFalse($body['result']['isError']);
    }

    private function call($protocol, string $method, array $params = []): array
    {
        $params['_meta'] = [
            RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
            RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
        ];
        $headers = [
            'MCP-Protocol-Version' => ProtocolVersion::V2026_07_28->value,
            'Mcp-Method' => $method,
        ];
        if (isset($params['name'])) {
            $headers['Mcp-Name'] = $params['name'];
        }
        $result = $protocol->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR), $headers);

        self::assertSame(200, $result->httpStatus, $result->toJson());

        return json_decode($result->toJson(), true, 512, JSON_THROW_ON_ERROR);
    }
}
