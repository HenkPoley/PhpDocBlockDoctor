<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use HenkPoley\DocBlockDoctor\Application;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Exceptions that provably cannot occur are left out, and all others are not.
 */
final class ImpossibleThrowsTest extends ProjectTestCase
{
    private const LIBRARY = <<<'PHP'
        <?php
        namespace Lib;

        class A extends \RuntimeException {}
        class B extends \RuntimeException {}
        class C extends \RuntimeException {}
        class Status { const NOT_FOUND = 404; }

        interface Shape { public function area($unit = null); }
        class Circle implements Shape { public function area($unit = null) { if ($unit === null) { return 1; } throw new A(); } }
        class Square implements Shape { public function area($unit = null) { throw new B(); } }

        interface Disk { public function read(); }
        interface CloudDisk extends Disk {}
        class S3 implements CloudDisk { public function read() { throw new A(); } }

        function code($code) { if ($code == 404) { throw new A(); } throw new B(); }
        /**
         * @throws A
         * @throws B
         * @throws C Not to be found in the code
         */
        function annotated($code) { if ($code === 404) { throw new A(); } throw new B(); }
        function typed($x) {
            if (is_array($x)) { return $x; }
            if ($x instanceof \Closure) { throw new A(); }
            throw new B();
        }
        function matched($x) {
            return match (true) { is_null($x), is_array($x) => $x, $x instanceof Shape => $x->area(), default => throw new B() };
        }
        function defaulted($x = null) { return $x === null ? 0 : throw new A(); }
        function newDefault(Shape $x = new Square()) { return $x->area(); }
        function invoked(\Closure $f) { if (!$f->__invoke()) { return; } throw new A(); }
        function each(array $list) { foreach ($list as $item) { throw new A(); } }
        function wrapped(array $list) { each(array_filter($list)); }
        function narrowed($x) { if (!is_string($x)) { return; } inner($x); }
        function inner($x) { if (!is_string($x)) { throw new A(); } }
        function either($x) { if (is_string($x) || is_array($x)) { inner($x); } }
        function area(Shape $shape) { return $shape->area(); }
        function isText($x) { return is_string($x); }
        function viaHelper($x) { if (isText($x)) { return; } throw new A(); }

        // The value is not what was passed
        function reassigned($x) { $x = $_GET['x']; if ($x === null) { return; } throw new A(); }
        function change(&$x) { $x = 1; }
        function changed($x) { change($x); if ($x === null) { return; } throw new A(); }
        function changedLater($x) { if ($x === null) { return; } change($x); throw new A(); }
        function looped($x) { while (rand()) { if ($x !== null) { throw new A(); } $x = 1; } }
        function counted($x) { $x++; if ($x === 0) { return; } throw new A(); }
        function extracted($x, $all) { extract($all); if ($x === null) { return; } throw new A(); }
        function jumped($x) { if ($x === null) { goto end; } return; end: throw new A(); }
        function skipped($x) { if ($x !== null) { check: throw new A(); } goto check; }
        function jumpedTo($x) { if ($x === null) { goto end; } return false; end: return true; }
        function captured($x) { $f = function () use (&$x) { $x = 1; }; $f(); if ($x === null) { return; } throw new A(); }
        function shadowed($x) { return array_map(function ($x) { if ($x !== null) { throw new A(); } }, [1]); }
        function appended() { $list = []; $list[] = 1; each($list); }

        /** @return array */
        function wrongDoc() { return $GLOBALS['anything']; }
        /** @return array */
        function maybeNull() { return $GLOBALS['anything']; }
        function check($x) { if (!is_array($x)) { throw new A(); } }
        function checkCall($x) { if (!is_array($x)) { code(404); } }

        abstract class Template {
            public function run() { return $this->step(); }
            protected function step() { throw new A(); }
            public function guarded() { if ($this->isReady()) { return; } throw new B(); }
            protected function isReady() { return true; }
        }
        class Overrides extends Template { protected function step() { return 1; } }
        class Inherits extends Template {}
        class NotReady extends Template { protected function isReady() { return false; } }

        class Base {
            private $item;
            public function __construct(private Shape $shape) {}
            public function area() { return $this->shape->area(1); }
            private function hidden() { throw new A(); }
            public function reveal() { $this->hidden(); }
        }
        class Child extends Base {
            public function __construct(private Circle $shape) { parent::__construct(new Square()); }
            private function hidden() { }
        }
        trait Helps { public function help() { return self::NAME === 'x' ? 0 : $this->own(); } }
        class Helper { use Helps; const NAME = 'x'; private function own() { throw new A(); } }
        PHP;

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function provideCalls(): array
    {
        return [
            'literal argument'                    => ['\Lib\code(404);', ['A']],
            'other literal argument'              => ['\Lib\code(403);', ['B']],
            'class constant'                      => ['\Lib\code(\Lib\Status::NOT_FOUND);', ['A']],
            'unknown argument'                    => ['\Lib\code($x);', ['A', 'B']],
            'spread arguments'                    => ['\Lib\code(...$x);', ['A', 'B']],
            'named argument'                      => ['\Lib\code(code: 404);', ['A']],
            'annotation without known origin'     => ['\Lib\annotated(404);', ['A', 'C']],
            'annotations, unknown argument'       => ['\Lib\annotated($x);', ['A', 'B', 'C']],
            'array'                               => ['\Lib\typed([1]);', []],
            'closure'                             => ['\Lib\typed(fn() => 1);', ['A']],
            'string'                              => ['\Lib\typed("a");', ['B']],
            'match'                               => ['\Lib\matched([]);', []],
            'match on object'                     => ['\Lib\matched(new \Lib\Square());', ['B']],
            'match on scalar'                     => ['\Lib\matched(1);', ['B']],
            'default value'                       => ['\Lib\defaulted();', []],
            'object as default value'             => ['\Lib\newDefault();', ['B']],
            'invoked closure'                     => ['\Lib\invoked(fn() => 1);', ['A']],
            'creates a closure instead'           => ['if (is_null(...)) { \Lib\code(404); } strlen(...);', ['A']],
            'instead of the default value'        => ['\Lib\defaulted($x);', ['A']],
            'loop over nothing'                   => ['\Lib\each([]);', []],
            'loop over something'                 => ['\Lib\each([1]);', ['A']],
            'loop over unknown array'             => ['\Lib\each((array) $x);', ['A']],
            'filtered nothing'                    => ['\Lib\wrapped([]);', []],
            'filtered something'                  => ['\Lib\wrapped([1]);', ['A']],
            'narrowed by early return'            => ['\Lib\narrowed($x);', []],
            'one of several'                      => ['\Lib\either($x);', ['A']],
            'inferred return value'               => ['\Lib\viaHelper("a");', []],
            'inferred other return value'         => ['\Lib\viaHelper(1);', ['A']],
            'concrete class for interface'        => ['\Lib\area(new \Lib\Circle());', []],
            'other concrete class for interface'  => ['\Lib\area(new \Lib\Square());', ['B']],
            'unknown implementation'              => ['\Lib\area($x);', ['B']],
            'argument for unknown implementation' => ['/** @var \Lib\Shape $x */ $x->area(1);', []],
            'only implemented by way of another'  => ['(function (\Lib\Disk $d) { $d->read(); })($x);', ['A']],
            'reassigned'                          => ['\Lib\reassigned(null);', ['A']],
            'changed by reference'                => ['\Lib\changed(null);', ['A']],
            'changed by reference afterwards'     => ['\Lib\changedLater(null);', []],
            'changed in a loop'                   => ['\Lib\looped(null);', ['A']],
            'incremented'                         => ['\Lib\counted(0);', ['A']],
            'extract'                             => ['\Lib\extracted(null, $x);', ['A']],
            'goto'                                => ['\Lib\jumped(null);', ['A']],
            'goto from a condition'               => ['\Lib\skipped(null);', ['A']],
            'goto in a called function'           => ['if (\Lib\jumpedTo(null)) { \Lib\code(404); }', ['A']],
            'captured by reference'               => ['\Lib\captured(null);', ['A']],
            'shadowed by closure parameter'       => ['\Lib\shadowed(null);', ['A']],
            'appended to empty array'             => ['\Lib\appended();', ['A']],
            'check in case an annotation is wrong' => ['\Lib\check(\Lib\wrongDoc());', ['A']],
            'call that contradicts an annotation' => ['\Lib\checkCall(\Lib\maybeNull());', []],
            'overridden method'                   => ['(new \Lib\Overrides())->run();', []],
            'inherited method'                    => ['(new \Lib\Inherits())->run();', ['A']],
            'return value may be overridden'      => ['(function (\Lib\Template $t) { $t->guarded(); })($x);', ['B']],
            'return value is not overridden'      => ['(new \Lib\Inherits())->guarded();', []],
            'return value is overridden'          => ['(new \Lib\NotReady())->guarded();', ['B']],
            'private property of parent'          => ['(new \Lib\Child(new \Lib\Circle()))->area();', ['A', 'B']],
            'private method of parent'            => ['(new \Lib\Child(new \Lib\Circle()))->reveal();', ['A']],
            'private method used by trait'        => ['(new \Lib\Helper())->help();', ['A']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideCalls')]
    public function testThrows(string $call, array $expected): void
    {
        $this->write('vendor/lib/lib.php', self::LIBRARY);
        $this->write('app/Code.php', "<?php\nnamespace App;\nclass Code {\n    public function run(\$x) { {$call} }\n}\n");

        $this->runDoctor();

        $this->assertSame(array_map(static fn(string $class): string => 'Lib\\' . $class, $expected), $this->throwsOf('app/Code.php', 'run'));
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->write('vendor/lib/lib.php', self::LIBRARY);
        $this->write('app/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function outer() { $this->inner(null); }
            public function inner($x) { if ($x === null) { return; } \Lib\annotated($x); }
            public function ping($x) { if ($x === null) { return; } $this->pong($x); \Lib\annotated($x); }
            public function pong($x) { $this->ping($x); $this->ping(null); }
        }
        PHP);

        $this->runDoctor();
        $first = $this->read('app/Code.php');
        $this->runDoctor();

        $this->assertSame($first, $this->read('app/Code.php'));
        $this->assertSame([], $this->throwsOf('app/Code.php', 'outer'));
        $this->assertSame(['Lib\\A', 'Lib\\B', 'Lib\\C'], $this->throwsOf('app/Code.php', 'inner'));
        $this->assertSame(['Lib\\A', 'Lib\\B', 'Lib\\C'], $this->throwsOf('app/Code.php', 'pong'));
    }

    public function testUnknownData(): void
    {
        $this->write('vendor/laravel/framework/Arrayable.php', '<?php namespace Illuminate\Contracts\Support; interface Arrayable { public function toArray(); }');
        $this->write('app/Code.php', <<<'PHP'
        <?php
        namespace App;
        use Illuminate\Contracts\Support\Arrayable;
        class Order implements Arrayable { public function toArray() { throw new \DomainException(); } }
        class Code {
            public function unknown($x) { return $this->convert($x); }
            public function known(Order $x) { return $this->convert($x); }
            private function convert($x) { return $x instanceof Arrayable ? $x->toArray() : $x; }
        }
        PHP);
        $code = $this->read('app/Code.php');

        ob_start();
        (new Application())->run(['doc-block-doctor', '--verbose', $this->root]);
        $output = (string) ob_get_clean();
        $this->assertStringContainsString('Of 2 functions, exceptions may be missing', $output);
        $this->assertStringContainsString('app/Code.php:8 App\\Code::convert (2)', $output);
        $this->assertSame([], $this->throwsOf('app/Code.php', 'unknown'));
        $this->assertSame(['DomainException'], $this->throwsOf('app/Code.php', 'known'));

        $this->write('app/Code.php', $code);
        $this->runDoctor('--unknown-data=all');
        $this->assertSame(['DomainException'], $this->throwsOf('app/Code.php', 'unknown'));
        $this->assertSame(['DomainException'], $this->throwsOf('app/Code.php', 'known'));
    }

    public function testEventsOnlyUseTheQueueForQueuedListeners(): void
    {
        $framework = 'vendor/laravel/framework/';
        $this->write($framework . 'ShouldQueue.php', '<?php namespace Illuminate\Contracts\Queue; interface ShouldQueue {}');
        $this->write($framework . 'ShouldBroadcast.php', '<?php namespace Illuminate\Contracts\Broadcasting; interface ShouldBroadcast {}');
        $this->write($framework . 'Contract.php', '<?php namespace Illuminate\Contracts\Events; interface Dispatcher { public function dispatch($event); }');
        $this->write($framework . 'Dispatcher.php', <<<'PHP'
        <?php
        namespace Illuminate\Events;
        class Dispatcher implements \Illuminate\Contracts\Events\Dispatcher {
            public function dispatch($event) {
                if ($event instanceof \Illuminate\Contracts\Broadcasting\ShouldBroadcast) { $this->broadcastEvent($event); }
                $this->invokeListeners($event);
            }
            protected function invokeListeners($event) { $this->createClassListener($event); }
            public function createClassListener($listener) { $this->createQueuedHandlerCallable($listener); throw new \LogicException(); }
            protected function createQueuedHandlerCallable($class) { throw new \OverflowException(); }
            protected function broadcastEvent($event) { throw new \UnderflowException(); }
        }
        PHP);
        $this->write('app/Code.php', <<<'PHP'
        <?php
        namespace App;
        use Illuminate\Contracts\Events\Dispatcher;
        class Ignored {}
        class Handled {}
        class Queued {}
        class Broadcast implements \Illuminate\Contracts\Broadcasting\ShouldBroadcast {}
        class Listener { public function handle(Handled $event) {} }
        class QueuedListener implements \Illuminate\Contracts\Queue\ShouldQueue { public function handle(Queued $event) {} }
        class Code {
            public function ignored(Dispatcher $d) { $d->dispatch(new Ignored()); }
            public function handled(Dispatcher $d) { $d->dispatch(new Handled()); }
            public function queued(Dispatcher $d) { $d->dispatch(new Queued()); }
            public function broadcast(Dispatcher $d) { $d->dispatch(new Broadcast()); }
            public function unknown(Dispatcher $d, $event) { $d->dispatch($event); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame([], $this->throwsOf('app/Code.php', 'ignored'));
        $this->assertSame(['LogicException'], $this->throwsOf('app/Code.php', 'handled'));
        $this->assertSame(['LogicException', 'OverflowException'], $this->throwsOf('app/Code.php', 'queued'));
        $this->assertSame(['UnderflowException'], $this->throwsOf('app/Code.php', 'broadcast'));
        $this->assertSame(['LogicException', 'OverflowException', 'UnderflowException'], $this->throwsOf('app/Code.php', 'unknown'));
    }

    public function testTracesTheRouteOfAnException(): void
    {
        $this->write('app/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function outer($x) { $this->middle(); }
            public function middle() { $this->middle(); $this->inner(); }
            public function inner() { throw new \DomainException(); }
        }
        PHP);

        $this->runDoctor('--trace-throw-origins');

        $this->assertMatchesRegularExpression(
            '~@throws \\\\DomainException \S*Code\.php:4 <- App\\\\Code::middle <- App\\\\Code::inner <- \S*Code\.php:6\n~',
            $this->read('app/Code.php')
        );
    }
}
