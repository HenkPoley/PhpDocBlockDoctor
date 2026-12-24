<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

class EnumTest extends ProjectTestCase
{
    public function testEnumMethodsPropagateTheirExceptions(): void
    {
        $this->write('src/Status.php', <<<'PHP'
        <?php
        namespace App;
        interface Checks { public function viaInterface(); }
        trait Fails { public function viaTrait() { throw new \DomainException(); } }
        enum Status: string implements Checks {
            use Fails;
            case Active = 'active';
            public static function parse(string $s): self { throw new \UnexpectedValueException(); }
            public function check() { throw new \LogicException(); }
            public function viaSelf() { $this->check(); }
            public function viaInterface() { throw new \RangeException(); }
        }
        PHP);
        $this->write('src/Caller.php', <<<'PHP'
        <?php
        namespace App;
        class Caller {
            private Status $status;
            public function onParameter(Status $s) { $s->check(); }
            public function onProperty() { $this->status->check(); }
            public function onCase() { Status::Active->check(); }
            public function onStatic() { Status::parse('x'); }
            public function onChain() { Status::parse('x')->check(); }
            public function onTrait(Status $s) { $s->viaTrait(); }
            public function onInterface(Checks $c) { $c->viaInterface(); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['UnexpectedValueException'], $this->throwsOf('src/Status.php', 'parse'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Status.php', 'check'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Status.php', 'viaSelf'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Caller.php', 'onParameter'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Caller.php', 'onProperty'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Caller.php', 'onCase'));
        $this->assertSame(['UnexpectedValueException'], $this->throwsOf('src/Caller.php', 'onStatic'));
        $this->assertSame(['LogicException', 'UnexpectedValueException'], $this->throwsOf('src/Caller.php', 'onChain'));
        $this->assertSame(['DomainException'], $this->throwsOf('src/Caller.php', 'onTrait'));
        $this->assertSame(['RangeException'], $this->throwsOf('src/Caller.php', 'onInterface'));
    }
}
