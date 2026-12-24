<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * Code may use newer syntax than the PHP version that runs the tool supports.
 */
final class NewSyntaxTest extends ProjectTestCase
{
    public function testReadsTheNewestSyntax(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public private(set) int $asymmetric = 1;
            public string $hooked { get => 'x'; }
            public function run() { 'x' |> strtoupper(...); throw new \LogicException(); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['LogicException'], $this->throwsOf('src/Code.php', 'run'));
    }
}
