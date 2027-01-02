<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use voku\AgentLoop\Init\ProjectVersion;

final class ProjectVersionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-project-version-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[DataProvider('installs')]
    public function testAnotherVersionThanTheLockedOneDoesNotWriteSetupFiles(string $directory, string $install): void
    {
        $this->project($directory, 'v0.29.12');

        foreach (['0.29.9', '0.30.0'] as $running) {
            $refusal = (string) ProjectVersion::refusal($this->root, ['install-assets', '--agent=claude'], $running);
            self::assertStringContainsString('uses agent-loop 0.29.12 (' . $directory . 'composer.lock), and ' . $running . ' is running', $refusal);
            self::assertStringContainsString('First run `' . $install . '`, then use ' . $directory . 'vendor/bin/agent-loop.', $refusal);
        }
        self::assertNull(ProjectVersion::refusal($this->root, ['install-assets', '--agent=claude'], '0.29.12'), 'the same version');
    }

    /** @return iterable<string, array{string, string}> */
    public static function installs(): iterable
    {
        yield 'in the project' => ['', 'composer install'];
        yield 'isolated' => ['tools/agent-loop/', 'composer install --working-dir=tools/agent-loop'];
    }

    public function testReadingAndPreviewsWorkWithEveryVersion(): void
    {
        $this->project('', '0.29.12');

        foreach ([['host-status'], ['install-assets', '--dry-run'], ['migrate', '--check']] as $tokens) {
            self::assertNull(ProjectVersion::refusal($this->root, $tokens, '0.29.9'), implode(' ', $tokens));
        }
    }

    public function testWithoutTwoReleasedVersionsThereIsNothingToCompare(): void
    {
        self::assertNull(ProjectVersion::mismatch($this->root, '0.29.9'), 'no Composer project');

        $this->project('', 'dev-main');
        self::assertNull(ProjectVersion::mismatch($this->root, '0.29.9'), 'the project follows a branch');

        $this->project('', '0.29.12');
        self::assertNull(ProjectVersion::mismatch($this->root, 'dev-main'), 'a checkout runs');

        unlink($this->root . '/composer.lock');
        self::assertNull(ProjectVersion::mismatch($this->root, '0.29.9'), 'the project keeps no lock file');
    }

    private function project(string $directory, string $version): void
    {
        $directory = $this->root . '/' . $directory;
        if (!is_dir($directory . 'vendor/bin')) {
            mkdir($directory . 'vendor/bin', 0o775, true);
        }
        touch($directory . 'vendor/bin/agent-loop');
        chmod($directory . 'vendor/bin/agent-loop', 0o775);
        file_put_contents($directory . 'composer.json', '{"require-dev": {"voku/agent-loop": "*"}}');
        file_put_contents($directory . 'composer.lock', json_encode(['packages' => [], 'packages-dev' => [['name' => 'voku/agent-loop', 'version' => $version]]], JSON_THROW_ON_ERROR));
    }
}
