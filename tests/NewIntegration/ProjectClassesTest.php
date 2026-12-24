<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use HenkPoley\DocBlockDoctor\Application;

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

    public function testReadsPackagesNamedCache(): void
    {
        $exception = '<?php namespace Psr\Cache; class CacheException extends \Exception {}';
        $this->write('vendor/psr/cache/src/CacheException.php', $exception);
        $code = '<?php class %s { public function run() { throw new \Psr\Cache\CacheException(); } }';
        $this->write('src/Code.php', sprintf($code, 'Code'));
        $this->write('src/cache/Generated.php', sprintf($code, 'Generated'));

        $this->runDoctor();

        $this->assertSame(['Psr\Cache\CacheException'], $this->throwsOf('src/Code.php', 'run'));
        $this->assertSame([], $this->throwsOf('src/cache/Generated.php', 'run'), 'Generated files are left alone');
    }

    public function testWarnsOnceAboutAClassThatDoesNotExist(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        class Code {
            /** @throws \Gone Because of this. */
            public function run() { throw new \LogicException(); }
        }
        PHP);

        ob_start();
        (new Application())->run(['doc-block-doctor', $this->root]);
        $output = (string) ob_get_clean();

        $this->assertSame(['Gone', 'LogicException'], $this->throwsOf('src/Code.php', 'run'));
        $this->assertSame(1, substr_count($output, 'Warning: cannot find \Gone, which Code::run documents to throw'));
    }
}
