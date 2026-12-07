<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Tests\Support\UpgradeFixtures;
use Modules\McpServer\Upgrade\PackageVerifier;
use Modules\McpServer\Upgrade\UpgradeException;
use PHPUnit\Framework\TestCase;

final class PackageVerifierTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        $this->dir = UpgradeFixtures::tempDir();
    }

    protected function tearDown(): void
    {
        UpgradeFixtures::removeTree($this->dir);
    }

    public function testChecksumAcceptsTheMatchingHash(): void
    {
        $zip = UpgradeFixtures::zip($this->dir.'/McpServer-1.2.0.zip', '1.2.0');
        $hash = hash_file('sha256', $zip);

        (new PackageVerifier())->verifyChecksum($zip, $hash.'  McpServer-1.2.0.zip'."\n", 'McpServer-1.2.0.zip');
        (new PackageVerifier())->verifyChecksum($zip, strtoupper($hash).' *McpServer-1.2.0.zip', 'McpServer-1.2.0.zip');
        self::assertTrue(true);
    }

    /** @dataProvider badChecksums */
    public function testChecksumRejectsBadInput(string $content): void
    {
        $zip = UpgradeFixtures::zip($this->dir.'/McpServer-1.2.0.zip', '1.2.0');
        $content = str_replace('{real}', hash_file('sha256', $zip), $content);

        $this->expectException(UpgradeException::class);
        (new PackageVerifier())->verifyChecksum($zip, $content, 'McpServer-1.2.0.zip');
    }

    public static function badChecksums(): array
    {
        return [
            'wrong hash' => [str_repeat('0', 64).'  McpServer-1.2.0.zip'],
            'other archive name' => ['{real}  McpServer-9.9.9.zip'],
            'not sha256sum format' => ['hello'],
            'short hash' => ['abc123  McpServer-1.2.0.zip'],
            'empty' => [''],
        ];
    }

    public function testExtractsAValidArchive(): void
    {
        $zip = UpgradeFixtures::zip($this->dir.'/a.zip', '1.2.0');

        $root = (new PackageVerifier())->extract($zip, $this->dir.'/out', '1.2.0');

        self::assertSame($this->dir.'/out/McpServer', $root);
        self::assertFileExists($root.'/module.json');
        self::assertFileExists($root.'/vendor/autoload.php');
        self::assertDirectoryExists($root.'/Public');
    }

    /** @dataProvider unsafeNames */
    public function testRejectsUnsafeEntryNames(string $name): void
    {
        $path = $this->dir.'/evil.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (['McpServer/module.json', 'McpServer/vendor/autoload.php'] as $good) {
            $zip->addFromString($good, '{}');
        }
        self::assertTrue($zip->addFromString($name, 'x'), 'fixture entry must be creatable');
        $zip->close();

        try {
            (new PackageVerifier())->extract($path, $this->dir.'/out', '1.2.0');
            self::fail('unsafe archive was accepted');
        } catch (UpgradeException $e) {
            self::assertDirectoryDoesNotExist($this->dir.'/out');
            self::assertFileDoesNotExist($this->dir.'/evil.txt');
        }
    }

    public static function unsafeNames(): array
    {
        return [
            'dot-dot' => ['McpServer/../evil.txt'],
            'dot-dot deep' => ['McpServer/a/../../evil.txt'],
            'outside the module dir' => ['Other/evil.txt'],
            'top-level file' => ['evil.txt'],
            'backslash' => ['McpServer\\evil.txt'],
            'prefix lookalike' => ['McpServerEvil/evil.txt'],
        ];
    }

    public function testRejectsSymbolicLinks(): void
    {
        $path = $this->dir.'/link.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('McpServer/module.json', '{}');
        $zip->addFromString('McpServer/link', '/etc/passwd');
        $zip->setExternalAttributesName('McpServer/link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage('symbolic link');
        (new PackageVerifier())->extract($path, $this->dir.'/out', '1.2.0');
    }

    /** @dataProvider badManifests */
    public function testRejectsWrongOrIncompleteModules(array $arguments, string $message): void
    {
        $zip = UpgradeFixtures::zip($this->dir.'/a.zip', ...$arguments);

        $this->expectException(UpgradeException::class);
        $this->expectExceptionMessage($message);
        (new PackageVerifier())->extract($zip, $this->dir.'/out', '1.2.0');
    }

    public static function badManifests(): array
    {
        return [
            'version differs from the release' => [['1.9.9'], 'does not match'],
            'another module' => [['1.2.0', [], [], 'slack'], 'alias mismatch'],
            'no autoloader' => [['1.2.0', [], ['McpServer/vendor/autoload.php']], 'incomplete'],
            'no Public dir' => [['1.2.0', [], ['McpServer/Public/.gitkeep']], 'incomplete'],
            'no manifest' => [['1.2.0', [], ['McpServer/module.json']], 'alias mismatch'],
        ];
    }

    public function testRejectsAFileThatIsNotAZip(): void
    {
        file_put_contents($this->dir.'/x.zip', 'not a zip');

        $this->expectException(UpgradeException::class);
        (new PackageVerifier())->extract($this->dir.'/x.zip', $this->dir.'/out', '1.2.0');
    }
}
