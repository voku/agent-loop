<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\ConnectedFiles;

final class ConnectedFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-connected-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testNamesBothDirectionsAndWhatIsOpen(): void
    {
        $this->write('web/index.html', "<link rel=stylesheet href=app.css>\n<script src=js/app.js></script><img src=a.png>");
        $this->write('view/head.php', '<?php echo 1 ?><script src="/js/app.js"></script>');
        $this->write('web/js/app.js', "import './part.js'; import '@/x'; import './gone.js'; import(name); import 'node:fs'; new URL('./no.wasm', import.meta.url)");
        $this->write('web/js/part.js', '');
        $this->write('web/app.css', '');
        $this->write('web/a.png', '');

        self::assertSame([
            'web/js/app.js loads web/js/part.js',
            'web/js/app.js is loaded by view/head.php:1 (possibly), web/index.html:2',
            'web/js/app.js also loads, not resolved: @/x in line 1 (neither a path nor a known package), ./gone.js in line 1 (no such file), import in line 1 (an expression)',
            'web/index.html loads web/app.css, web/js/app.js',
            'view/head.php loads web/js/app.js (possibly)',
        ], ConnectedFiles::lines($this->root, ['web/js/app.js', 'web/index.html', 'view/head.php', 'web', 'README.md', 'gone.css']));
        self::assertSame([], ConnectedFiles::lines($this->root, ['src/']));
    }

    public function testAHugeListIsCutAndCounted(): void
    {
        $scope = [];
        for ($number = 1; $number <= 12; ++$number) {
            $scope[] = $file = sprintf('p%02d.css', $number);
            $this->write($file, '@import "base.css";');
        }
        $this->write('base.css', '');

        self::assertSame(
            ['base.css is loaded by p01.css:1, p02.css:1, p03.css:1, p04.css:1, p05.css:1, p06.css:1 and 6 more'],
            ConnectedFiles::lines($this->root, ['base.css']),
        );
        $lines = ConnectedFiles::lines($this->root, $scope);
        self::assertCount(11, $lines);
        self::assertSame('2 more files of the scope were not searched for connected files', $lines[10]);
    }

    private function write(string $path, string $text): void
    {
        @mkdir(dirname($this->root . '/' . $path), 0o777, true);
        file_put_contents($this->root . '/' . $path, $text);
    }
}
