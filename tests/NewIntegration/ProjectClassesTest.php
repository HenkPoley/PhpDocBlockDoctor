<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * Which classes exist depends on the analyzed project, not on what is installed for this tool.
 */
final class ProjectClassesTest extends ProjectTestCase
{
    public function testFindsInterfacesOfTheProject(): void
    {
        $this->write('vendor/acme/http/TransportException.php', '<?php namespace Acme; interface TransportException extends \Throwable {}');
        $this->write('vendor/acme/http/Client.php', <<<'PHP'
        <?php
        namespace Acme;
        interface Client {
            /** @throws TransportException When there is no network. */
            public function get(): string;
        }
        PHP);
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function run(\Acme\Client $client) { return $client->get(); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['Acme\TransportException'], $this->throwsOf('src/Code.php', 'run'));
    }

    public function testDoesNotFindTheDependenciesOfThisTool(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function run() { throw new \PhpParser\Error('This class is not in the project'); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame([], $this->throwsOf('src/Code.php', 'run'));
    }
}
