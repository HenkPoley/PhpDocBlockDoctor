<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Functions that get told what exception to throw. The code gets executed as well.
 */
final class ExceptionArgumentTest extends ProjectTestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function callProvider(): array
    {
        return [
            'default of a magic method' => ['Check::positive($value);', ['DefaultException']],
            'default with a message'    => ['Check::positive($value, "Too low");', ['DefaultException']],
            'passed to a magic method'  => ['Check::positive($value, "Too low", CustomException::class);', ['CustomException']],
            'might be passed'           => ['Check::positive($value, $this->message);', ['DefaultException']],
            'undocumented method'       => ['Check::nonsense($value);', ['BadMethodCallException', 'DefaultException']],
            'default of a parameter'    => ['check($value);', ['DefaultException']],
            'passed as a parameter'     => ['check($value, CustomException::class);', ['CustomException']],
            'passed by name'            => ['check($value, exception: CustomException::class);', ['CustomException']],
            'passed along'              => ['checkAll([$value], CustomException::class);', ['CustomException']],
            'one of two'                => ['check($value, $value < -5 ? CustomException::class : DefaultException::class);', ['CustomException', 'DefaultException']],
            'caught'                    => ['try { check($value, CustomException::class); } catch (CustomException $e) { }', []],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('callProvider')]
    public function testFindsTheExceptionThatIsPassed(string $code, array $expected): void
    {
        $namespace = 'ExceptionArgument' . bin2hex(random_bytes(6));
        $this->write('vendor/acme/check/check.php', str_replace('ACME', $namespace, <<<'PHP'
        <?php
        namespace ACME;
        class DefaultException extends \Exception {}
        class CustomException extends \Exception {}
        class Rules {
            public static function positive($value) { if ($value <= 0) { throw new \InvalidArgumentException('Not positive'); } }
        }
        /**
         * @method static void positive(mixed $value, string $message = '', string $exception = '')
         */
        class Check {
            public static function __callStatic(string $name, array $arguments): void {
                $exception = DefaultException::class;
                $last = end($arguments);
                if (is_string($last) && class_exists($last) && is_subclass_of($last, \Throwable::class)) {
                    $exception = $last;
                    array_pop($arguments);
                }
                try {
                    if (method_exists(Rules::class, $name)) {
                        call_user_func_array([Rules::class, $name], $arguments);
                    } else {
                        throw new \BadMethodCallException($name);
                    }
                } catch (\InvalidArgumentException $e) {
                    throw new $exception($e->getMessage());
                }
            }
        }
        function check($value, string $exception = DefaultException::class) { if ($value <= 0) { throw new $exception('Not positive'); } }
        function checkAll(array $values, string $exception) { foreach ($values as $value) { check($value, $exception); } }
        PHP));
        $this->write('src/Subject.php', str_replace(['ACME', 'CODE'], [$namespace, $code], <<<'PHP'
        <?php
        namespace ACME;
        class Subject {
            private $message = 'Too low';
            public function run($value) { CODE }
        }
        PHP));

        $this->runDoctor();
        $found = array_map(
            static fn(string $class): string => str_replace($namespace . '\\', '', $class),
            $this->throwsOf('src/Subject.php', 'run')
        );
        $this->assertSame($expected, $found);

        require $this->root . '/vendor/acme/check/check.php';
        require $this->root . '/src/Subject.php';
        $class  = $namespace . '\\Subject';
        $thrown = null;
        try {
            (new $class())->run(-1);
        } catch (\Throwable $e) {
            $thrown = str_replace($namespace . '\\', '', get_class($e));
        }
        $expected === [] ? $this->assertNull($thrown) : $this->assertContains($thrown, $expected);
    }
}
