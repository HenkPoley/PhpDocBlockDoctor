<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use HenkPoley\DocBlockDoctor\Application;
use PHPUnit\Framework\TestCase;

/**
 * For tests that run the application on a temporary project.
 */
abstract class ProjectTestCase extends TestCase
{
    protected string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/docblockdoctor-project-' . uniqid('', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    protected function write(string $path, string $contents): void
    {
        $path = $this->root . '/' . $path;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    protected function read(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path);
    }

    protected function runDoctor(string ...$options): void
    {
        $this->assertSame(0, (new Application())->run(array_merge(['doc-block-doctor', '--quiet'], $options, [$this->root])));
    }

    /**
     * @return list<string> The exceptions documented for a function
     */
    protected function throwsOf(string $path, string $function): array
    {
        $pattern = '~(?:/\*\*((?:(?!\*/).)*)\*/\s*)?(?:(?:public|protected|private|static) )*function ' . $function . '\(~s';
        $this->assertSame(1, preg_match($pattern, $this->read($path), $matches), $function . ' not found');
        preg_match_all('/@throws \\\\(\S+)/', $matches[1] ?? '', $throws);

        return $throws[1];
    }
}
