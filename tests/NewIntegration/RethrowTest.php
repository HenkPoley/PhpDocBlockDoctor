<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * What comes out of a `catch` that throws the exception it caught.
 */
final class RethrowTest extends ProjectTestCase
{
    public function testSpecificExceptionsStillGetOut(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function fails() { throw new \DomainException(); }
            public function logged() { try { $this->fails(); } catch (\Throwable $e) { error_log('x'); throw $e; } }
            public function swallowed() { try { $this->fails(); } catch (\Throwable $e) { error_log('x'); } }
            public function wrapped() { try { $this->fails(); } catch (\Throwable $e) { throw new \LogicException('', 0, $e); } }
            public function caughtOutside() { try { try { $this->fails(); } catch (\LogicException $e) { throw $e; } } catch (\Exception $e) { } }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['DomainException', 'Throwable'], $this->throwsOf('src/Code.php', 'logged'));
        $this->assertSame([], $this->throwsOf('src/Code.php', 'swallowed'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Code.php', 'wrapped'));
        $this->assertSame([], $this->throwsOf('src/Code.php', 'caughtOutside'));
    }
}
