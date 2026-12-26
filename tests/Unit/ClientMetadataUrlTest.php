<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\OAuth\ClientMetadataUrl;
use PHPUnit\Framework\TestCase;

final class ClientMetadataUrlTest extends TestCase
{
    /** @dataProvider validUrls */
    public function testAcceptsHttpsUrlWithNonRootPath(string $url): void
    {
        self::assertTrue(ClientMetadataUrl::isValid($url));
    }

    /** @return array<string, array{string}> */
    public static function validUrls(): array
    {
        return [
            'simple path' => ['https://client.example/oauth/client.json'],
            'upper-case scheme' => ['HTTPS://client.example/client'],
            'ipv6 literal host' => ['https://[2001:db8::1]/client'],
        ];
    }

    /** @dataProvider forbiddenComponentUrls */
    public function testRejectsEachForbiddenComponentOnItsOwn(string $url): void
    {
        self::assertFalse(ClientMetadataUrl::isValid($url));
    }

    /** @return array<string, array{string}> */
    public static function forbiddenComponentUrls(): array
    {
        return [
            'user only' => ['https://user@client.example/client'],
            'user and password' => ['https://user:secret@client.example/client'],
            'query only' => ['https://client.example/client?tenant=1'],
            'empty query value' => ['https://client.example/client?a'],
            'fragment only' => ['https://client.example/client#section'],
            'query and fragment' => ['https://client.example/client?a=1#b'],
            'user and query' => ['https://user@client.example/client?a=1'],
            'all four' => ['https://user:secret@client.example/client?a=1#b'],
        ];
    }

    /** @dataProvider otherwiseInvalidUrls */
    public function testKeepsExistingRules(string $url): void
    {
        self::assertFalse(ClientMetadataUrl::isValid($url));
    }

    /** @return array<string, array{string}> */
    public static function otherwiseInvalidUrls(): array
    {
        return [
            'http scheme' => ['http://client.example/client'],
            'no scheme' => ['client.example/client'],
            'explicit port' => ['https://client.example:8443/client'],
            'no path' => ['https://client.example'],
            'root path' => ['https://client.example/'],
            'parent segment' => ['https://client.example/a/../client'],
            'current segment' => ['https://client.example/a/./client'],
            'whitespace' => ['https://client.example/cli ent'],
            'control character' => ["https://client.example/client\n"],
            'too long' => ['https://client.example/'.str_repeat('a', 2048)],
            'dcr identifier' => ['fsmcp_client_abc'],
        ];
    }
}
