<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * With `--throws=direct` only what a function throws itself is added.
 */
final class DirectThrowsTest extends ProjectTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->write('vendor/acme/Renamed.php', '<?php namespace Acme\Renamed; class Failure extends \Exception {}');
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function own() { throw new \LogicException(); }
            public function native($json) { return json_decode($json, false, 512, JSON_THROW_ON_ERROR); }
            public function both($x) { if ($x) { throw new \DomainException(); } $this->own(); }
            public function caller() { $this->own(); }
            /**
             * @throws \LogicException Because of the call.
             * @throws \RuntimeException Written by hand.
             */
            public function documented() { $this->own(); $this->both(true); }
            public function caught() { try { throw new \LogicException(); } catch (\LogicException $e) { } }
            public function fail() { throw new \Acme\Renamed\Failure(); }
            /**
             * @throws \Acme\Failure When it fails.
             */
            public function moved() { $this->fail(); $this->own(); }
        }
        PHP);
    }

    public function testOnlyAddsWhatTheFunctionThrowsItself(): void
    {
        $this->runDoctor('--throws=direct');

        $expected = [
            'own'        => ['LogicException'],
            'native'     => ['JsonException'],
            'both'       => ['DomainException'],
            'caller'     => [],
            'documented' => ['LogicException', 'RuntimeException'],
            'caught'     => [],
            'moved'      => ['Acme\Renamed\Failure'],
        ];
        foreach ($expected as $function => $throws) {
            $this->assertSame($throws, $this->throwsOf('src/Code.php', $function), $function . '()');
        }
        $code = $this->read('src/Code.php');
        foreach (['Because of the call.', 'Written by hand.', 'Failure When it fails.'] as $description) {
            $this->assertStringContainsString($description, $code);
        }

        $this->runDoctor('--throws=direct');
        $this->assertSame($code, $this->read('src/Code.php'), 'Second run changed the file again');
    }

    public function testRemovesTheRestWhenIgnoringAnnotations(): void
    {
        $this->runDoctor('--throws=direct', '--ignore-annotated-throws');

        $this->assertSame([], $this->throwsOf('src/Code.php', 'documented'));
        $this->assertSame(['DomainException'], $this->throwsOf('src/Code.php', 'both'));
    }

    public function testAddsEverythingByDefault(): void
    {
        $this->runDoctor();
        $default = $this->read('src/Code.php');
        $this->assertSame(['DomainException', 'LogicException'], $this->throwsOf('src/Code.php', 'both'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Code.php', 'caller'));

        $this->runDoctor('--throws=all');
        $this->assertSame($default, $this->read('src/Code.php'));
    }
}
