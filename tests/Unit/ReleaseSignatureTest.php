<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\ReleaseSignature;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class ReleaseSignatureTest extends TestCase
{
    private $dir;
    private $zip;
    private $secret;
    private $public;

    protected function setUp(): void
    {
        $this->dir = UpgradeFixtures::tempDir();
        $this->zip = UpgradeFixtures::zip($this->dir.'/McpServer-1.2.0.zip', '1.2.0');
        $keyPair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($keyPair);
        $this->public = base64_encode(sodium_crypto_sign_publickey($keyPair));
    }

    protected function tearDown(): void
    {
        UpgradeFixtures::removeTree($this->dir);
    }

    private function signature(): string
    {
        return base64_encode(sodium_crypto_sign_detached(file_get_contents($this->zip), $this->secret))."\n";
    }

    private function otherKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    }

    private function assertRejected(array $keys, string $signature, string $message): void
    {
        try {
            (new ReleaseSignature($keys))->verify($this->zip, $signature);
            self::fail('Expected an UpgradeException.');
        } catch (UpgradeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testAcceptsASignatureFromAnyTrustedKey(): void
    {
        (new ReleaseSignature([$this->public]))->verify($this->zip, $this->signature());
        (new ReleaseSignature([$this->otherKey(), $this->public]))->verify($this->zip, $this->signature());
        $this->addToAssertionCount(2);
    }

    public function testRejectsAnUntrustedKeyAndAnEmptyKeyList(): void
    {
        $this->assertRejected([$this->otherKey()], $this->signature(), 'Signature mismatch');
        $this->assertRejected([], $this->signature(), 'Signature mismatch');
    }

    public function testRejectsATamperedArchive(): void
    {
        $signature = $this->signature();
        file_put_contents($this->zip, 'x', FILE_APPEND);

        $this->assertRejected([$this->public], $signature, 'Signature mismatch');
    }

    public function testRejectsMalformedSignatures(): void
    {
        foreach (['', 'not base64!', base64_encode('short'), $this->signature().$this->signature()] as $signature) {
            $this->assertRejected([$this->public], $signature, 'signature file is malformed');
        }
    }

    public function testMalformedTrustedKeysFailClosed(): void
    {
        foreach (['', 'not base64!', base64_encode('short'), null] as $key) {
            self::assertTrue((new ReleaseSignature([$key]))->isRequired());
            $this->assertRejected([$this->public, $key], $this->signature(), 'keys are malformed');
        }
    }

    public function testShippedKeysAreWellFormed(): void
    {
        $keys = require dirname(__DIR__, 2).'/Upgrade/release-signing-keys.php';

        self::assertIsArray($keys);
        self::assertSame($keys !== [], ReleaseSignature::shipped()->isRequired());
        foreach ($keys as $key) {
            self::assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen((string) base64_decode($key, true)));
        }
    }

    public function testMissingSodiumAborts(): void
    {
        $upgrade = dirname(__DIR__, 2).'/Upgrade';
        $code = 'require $argv[1]."/UpgradeException.php"; require $argv[1]."/ReleaseSignature.php";'
            .'try { (new Modules\McpServer\Upgrade\ReleaseSignature([$argv[2]]))->verify($argv[3], $argv[4]); echo "accepted"; }'
            .'catch (Modules\McpServer\Upgrade\UpgradeException $e) { echo $e->getMessage(); }';
        $arguments = ['-r', $code, '--', $upgrade, $this->public, $this->zip, trim($this->signature())];

        [, $output] = $this->php($arguments);
        self::assertSame('accepted', $output);

        [, $output] = $this->php(array_merge(['-d', 'disable_functions=sodium_crypto_sign_verify_detached'], $arguments));
        self::assertStringContainsString('sodium extension is required', $output);
    }

    public function testSigningScriptProducesASignatureTheUpdaterAccepts(): void
    {
        $script = $this->signingScript([$this->public]);
        [$code, $output] = $this->php([$script, $this->zip], ['RELEASE_SIGNING_KEY' => base64_encode($this->secret)]);

        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString(base64_encode($this->secret), $output);
        (new ReleaseSignature([$this->public]))->verify($this->zip, file_get_contents($this->zip.'.sig'));
    }

    public function testSigningScriptWarnsWithoutAKeyUnlessSignaturesAreEnforced(): void
    {
        [$code, $output] = $this->php([$this->signingScript([]), $this->zip]);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('::warning::', $output);

        [$code, $output] = $this->php([$this->signingScript([$this->public]), $this->zip]);
        self::assertSame(1, $code);
        self::assertStringContainsString('requires signed releases', $output);
        self::assertFileDoesNotExist($this->zip.'.sig');
    }

    public function testSigningScriptRefusesBadOrUntrustedKeys(): void
    {
        [$code] = $this->php([$this->signingScript([]), $this->zip], ['RELEASE_SIGNING_KEY' => 'nonsense']);
        self::assertSame(1, $code);

        [$code, $output] = $this->php([$this->signingScript([$this->otherKey()]), $this->zip], ['RELEASE_SIGNING_KEY' => base64_encode($this->secret)]);
        self::assertSame(1, $code);
        self::assertStringContainsString('does not verify', $output);
        self::assertFileDoesNotExist($this->zip.'.sig');
    }

    /** Copies the signing script next to a key list of the test's choosing. */
    private function signingScript(array $keys): string
    {
        $root = dirname(__DIR__, 2);
        @mkdir($this->dir.'/scripts');
        @mkdir($this->dir.'/Upgrade');
        copy($root.'/scripts/sign-release.php', $this->dir.'/scripts/sign-release.php');
        foreach (['UpgradeException.php', 'ReleaseSignature.php'] as $file) {
            copy($root.'/Upgrade/'.$file, $this->dir.'/Upgrade/'.$file);
        }
        file_put_contents($this->dir.'/Upgrade/release-signing-keys.php', '<?php return '.var_export($keys, true).';');

        return $this->dir.'/scripts/sign-release.php';
    }

    /** @return array{0: int, 1: string} */
    private function php(array $arguments, array $environment = []): array
    {
        $environment += ['RELEASE_SIGNING_KEY' => ''];
        $process = proc_open(array_merge([PHP_BINARY], $arguments), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment + getenv());
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), trim($output)];
    }
}
