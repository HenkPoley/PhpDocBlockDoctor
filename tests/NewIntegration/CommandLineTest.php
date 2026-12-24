<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use PHPUnit\Framework\TestCase;

class CommandLineTest extends TestCase
{
    /**
     * Runs the actual binary, from a directory without a vendor/ directory.
     *
     * @param list<string> $arguments
     * @return array{0: int, 1: string, 2: string} Exit code, stdout, and stderr
     */
    private function runBinary(array $arguments): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/doc-block-doctor'], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir());
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    public function testHelpWorksFromAnyDirectory(): void
    {
        [$exitCode, $stdout] = $this->runBinary(['--help']);

        $this->assertSame(0, $exitCode);
        $this->assertStringStartsWith('Usage:', $stdout);
    }
}
