<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Support\RetentionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    public function testEachSettingControlsItsOwnCutoff(): void
    {
        $policy = new RetentionPolicy([
            'oauth_days' => 30, 'unused_client_days' => 7, 'idempotency_days' => '14', 'audit_days' => 365,
        ], new \DateTimeImmutable('2026-03-31 12:00:00', new \DateTimeZone('UTC')));

        self::assertSame('2026-03-01 12:00:00', $policy->oauthCutoff());
        self::assertSame('2026-03-24 12:00:00', $policy->unusedClientCutoff());
        self::assertSame('2026-03-17 12:00:00', $policy->idempotencyCutoff());
        self::assertSame('2025-03-31 12:00:00', $policy->auditCutoff());
    }

    #[DataProvider('disabledValues')]
    public function testUnusableSettingsKeepRowsForever(mixed $value): void
    {
        $policy = new RetentionPolicy(['oauth_days' => $value], new \DateTimeImmutable());

        self::assertNull($policy->oauthCutoff());
    }

    /** @return array<string, array{mixed}> */
    public static function disabledValues(): array
    {
        return [
            'zero' => [0], 'zero string' => ['0'], 'negative' => [-5], 'negative string' => ['-1'],
            'empty' => [''], 'text' => ['soon'], 'null' => [null], 'array' => [[30]],
            'true' => [true], 'false' => [false], 'float' => [30.0], 'decimal string' => ['3.5'],
            'unit suffix' => ['30days'], 'leading space' => [' 30'], 'trailing newline' => ["30\n"],
            'plus sign' => ['+30'], 'exponent' => ['3e1'], 'leading zero' => ['030'],
        ];
    }

    public function testMissingSettingsKeepRowsForever(): void
    {
        $policy = new RetentionPolicy([], new \DateTimeImmutable());

        self::assertNull($policy->oauthCutoff());
        self::assertNull($policy->unusedClientCutoff());
        self::assertNull($policy->idempotencyCutoff());
        self::assertNull($policy->auditCutoff());
    }

    public function testCutoffUsesTheTimeZoneOfTheClock(): void
    {
        $now = new \DateTimeImmutable('2026-06-10 01:30:00', new \DateTimeZone('Asia/Tokyo'));

        self::assertSame('2026-06-09 01:30:00', (new RetentionPolicy(['oauth_days' => 1], $now))->oauthCutoff());
    }

    public function testHugeValuesAreClamped(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));

        self::assertSame(
            (new RetentionPolicy(['audit_days' => 36500], $now))->auditCutoff(),
            (new RetentionPolicy(['audit_days' => PHP_INT_MAX], $now))->auditCutoff()
        );
        self::assertSame(
            (new RetentionPolicy(['audit_days' => 36500], $now))->auditCutoff(),
            (new RetentionPolicy(['audit_days' => str_repeat('9', 40)], $now))->auditCutoff()
        );
    }

    public function testShippedDefaultsKeepAuditRowsForever(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/Config/config.php');

        foreach (['OAUTH_DAYS' => 30, 'UNUSED_CLIENT_DAYS' => 7, 'IDEMPOTENCY_DAYS' => 30, 'AUDIT_DAYS' => 0] as $name => $days) {
            // No cast: it would turn "30days" into 30 before RetentionPolicy can reject it.
            self::assertStringContainsString("=> env('MCP_SERVER_RETENTION_".$name."', ".$days.')', $config);
        }
    }
}
