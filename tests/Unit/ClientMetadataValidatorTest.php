<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\OAuth\ClientMetadataValidator;
use Modules\McpServer\OAuth\OAuthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientMetadataValidatorTest extends TestCase
{
    public function testAcceptsHttpsAndLoopbackRedirectsAndRequiresExactMatch(): void
    {
        $validator = new ClientMetadataValidator();
        $metadata = $validator->validate([
            'client_id' => 'https://client.example/mcp.json',
            'client_name' => 'Example',
            'redirect_uris' => ['https://client.example/callback', 'http://127.0.0.1:48123/callback'],
            'token_endpoint_auth_method' => 'none',
        ], 'https://client.example/mcp.json');

        $validator->assertExactRedirect($metadata, 'https://client.example/callback');
        $this->expectException(OAuthException::class);
        $validator->assertExactRedirect($metadata, 'https://client.example/callback/');
    }

    #[DataProvider('unsafeRedirects')]
    public function testRejectsUnsafeRedirects(string $redirect): void
    {
        $this->expectException(OAuthException::class);
        (new ClientMetadataValidator())->validate([
            'client_id' => 'client', 'client_name' => 'Bad', 'redirect_uris' => [$redirect],
        ]);
    }

    /** @return array<string, array{string}> */
    public static function unsafeRedirects(): array
    {
        return [
            'plain remote HTTP' => ['http://example.com/callback'],
            'fragment' => ['https://example.com/callback#token'],
            'userinfo' => ['https://user@example.com/callback'],
            'custom scheme' => ['claude://oauth/callback'],
        ];
    }

    public function testRejectsMismatchedMetadataDocumentIdentity(): void
    {
        $this->expectException(OAuthException::class);
        (new ClientMetadataValidator())->validate([
            'client_id' => 'https://attacker.example/client.json',
            'client_name' => 'Mismatch',
            'redirect_uris' => ['https://client.example/callback'],
        ], 'https://client.example/client.json');
    }

    public function testReturnsOnlyKnownFields(): void
    {
        $metadata = (new ClientMetadataValidator())->validate([
            'client_id' => 'client',
            'client_name' => ' Example ',
            'redirect_uris' => ['https://client.example/callback'],
            'grant_types' => ['authorization_code'],
            'client_uri' => 'https://client.example',
            'scope' => 'mcp:read',
            'logo_uri' => ['not', 'a', 'string'],
            'software_id' => str_repeat('a', 2048),
            'software_version' => str_repeat('a', 2049),
            'contacts' => ['someone@client.example'],
            'padding' => str_repeat('x', 10000),
        ]);

        self::assertSame([
            'client_id' => 'client',
            'client_name' => 'Example',
            'redirect_uris' => ['https://client.example/callback'],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'application_type' => 'web',
            'client_uri' => 'https://client.example',
            'scope' => 'mcp:read',
            'software_id' => str_repeat('a', 2048),
        ], $metadata);
    }

    public function testReturnsOnlyKnownFieldsForMetadataDocuments(): void
    {
        $url = 'https://client.example/mcp.json';
        $metadata = (new ClientMetadataValidator())->validate([
            'client_id' => $url, 'client_name' => 'Example',
            'redirect_uris' => ['https://client.example/callback'], 'extra' => ['nested' => true],
        ], $url);

        self::assertSame($url, $metadata['client_id']);
        self::assertArrayNotHasKey('extra', $metadata);
    }

    public function testAcceptsMetadataAtTheLimits(): void
    {
        $redirects = [];
        for ($i = 10; $i < 30; ++$i) {
            $redirects[] = str_pad('https://client.example/'.$i, 2048, 'a');
        }
        $metadata = (new ClientMetadataValidator())->validate([
            'client_id' => 'client', 'client_name' => 'Limits', 'redirect_uris' => $redirects,
        ]);

        self::assertSame($redirects, $metadata['redirect_uris']);
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('oversizedMetadata')]
    public function testRejectsOversizedMetadata(array $override, string $error): void
    {
        try {
            (new ClientMetadataValidator())->validate($override + [
                'client_id' => 'client', 'client_name' => 'Big', 'redirect_uris' => ['https://client.example/callback'],
            ]);
            self::fail('Oversized metadata was accepted.');
        } catch (OAuthException $exception) {
            self::assertSame($error, $exception->error);
        }
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function oversizedMetadata(): array
    {
        return [
            'too many redirects' => [['redirect_uris' => array_fill(0, 21, 'https://client.example/callback')], 'invalid_client_metadata'],
            'long redirect' => [['redirect_uris' => [str_pad('https://client.example/', 2049, 'a')]], 'invalid_redirect_uri'],
            'long grant type' => [['grant_types' => ['authorization_code', str_repeat('a', 101)]], 'invalid_client_metadata'],
            'non-string grant type' => [['grant_types' => ['authorization_code', ['nested']]], 'invalid_client_metadata'],
            'too many response types' => [['response_types' => array_fill(0, 11, 'code')], 'invalid_client_metadata'],
        ];
    }

    public function testAcceptsCodexVariableLoopbackPortWithoutWeakeningRedirectMatching(): void
    {
        $validator = new ClientMetadataValidator();
        $metadata = $validator->validate([
            'client_id' => 'https://chatgpt.com/oauth/codex/example/client.json',
            'client_name' => 'Codex',
            'redirect_uris' => ['http://127.0.0.1/callback'],
        ]);

        $validator->assertExactRedirect($metadata, 'http://127.0.0.1:49152/callback');
        foreach (['http://127.0.0.1:49152/other', 'http://localhost:49152/callback', 'http://127.0.0.1:0/callback'] as $unsafe) {
            try {
                $validator->assertExactRedirect($metadata, $unsafe);
                self::fail('Accepted an unregistered redirect: '.$unsafe);
            } catch (OAuthException $exception) {
                self::assertSame('invalid_request', $exception->error);
            }
        }
    }
}
