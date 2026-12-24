<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * What PHP itself throws. The code gets executed as well, so that this is about what really happens.
 */
final class PhpThrowsTest extends ProjectTestCase
{
    private const THROWING = [
        'jsonDecode' => ['return json_decode($value, false, 512, JSON_THROW_ON_ERROR);', '{'],
        'jsonEncode' => ['return json_encode($value, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);', NAN],
        'jsonNamed' => ['return json_encode($value, flags: JSON_THROW_ON_ERROR);', NAN],
        'jsonConstant' => ['return json_encode($value, self::FLAGS);', NAN],
        'date' => ['return new \DateTimeImmutable($value);', 'nonsense!'],
        'interval' => ['return new \DateInterval($value);', 'nonsense'],
        'division' => ['return intdiv(1, $value);', 0],
        'enum' => ['return Suit::from($value);', 'nonsense'],
        'reflection' => ['return new \ReflectionClass($value);', 'Nonsense'],
        'reflectedMethod' => ['return (new \ReflectionClass($this))->getMethod($value);', 'nonsense'],
        'inherited' => ['return new Connection($value);', 'nonsense:'],
        'queue' => ['return (new \SplQueue())->dequeue();', null],
        'file' => ['return new \SplFileObject($value);', '/does/not/exist'],
        'explode' => ['return explode($value, "text");', ''],
        'maximum' => ['return max($value);', []],
        'offset' => ['return strpos("text", "x", $value);', 99],
        'format' => ['return sprintf($value, 1);', '%s %s'],
        'composedFormat' => ['return sprintf("%s " . $value, 1);', '%s'],
        'hash' => ['return hash($value, "text");', 'nonsense'],
        'negatedCheck' => ['return !defined($value) ? constant($value) : null;', 'NONSENSE'],
        'constant' => ['return constant($value);', 'NONSENSE'],
        'xml' => ['return @new \SimpleXMLElement($value);', '<'],
    ];

    private const NOT_THROWING = [
        'jsonWithoutFlag' => ['return json_decode($value, false, 512, JSON_BIGINT_AS_STRING);', '{'],
        'jsonDefault' => ['return $this->encode($value);', NAN],
        'now' => ['return new \DateTimeImmutable("now", new \DateTimeZone("UTC"));', null],
        'divisionByTwo' => ['return intdiv($value, 2);', 4],
        'existingCase' => ['return Suit::from("h");', null],
        'reflectionOfObject' => ['return new \ReflectionClass($this);', null],
        'severalValues' => ['return max($value, 1);', 2],
        'withoutOffset' => ['return strpos($value, "x");', 'text'],
        'literalFormat' => ['return sprintf("%s", $value);', 'text'],
        'splitFormat' => ['return sprintf("%s " . "or" . PHP_EOL . "%s", $value, 1);', 'text'],
        'closure' => ['return random_int(...);', null],
        'checkedConstant' => ['return defined($value) ? constant($value) : null;', 'NONSENSE'],
        'checkedClass' => ['if (class_exists($value)) { return new \ReflectionClass($value); } return null;', 'Nonsense'],
        'caught' => ['try { return new \DateTimeImmutable($value); } catch (\Exception $e) { return null; }', 'nonsense!'],
    ];

    public function testReportsWhatIsReallyThrown(): void
    {
        $namespace = 'PhpThrows' . bin2hex(random_bytes(6));
        $this->writeClass($namespace, self::THROWING + self::NOT_THROWING);
        $this->runDoctor();

        require $this->root . '/src/Subject.php';
        $class   = $namespace . '\\Subject';
        $subject = new $class();

        foreach (self::THROWING as $name => [, $value]) {
            try {
                $subject->$name($value);
                $this->fail("$name() does not throw");
            } catch (\PHPUnit\Framework\Exception $failure) {
                throw $failure;
            } catch (\Throwable $thrown) {
                $this->assertContains(get_class($thrown), $this->throwsOf('src/Subject.php', $name), $name . '()');
            }
        }
        foreach (self::NOT_THROWING as $name => [, $value]) {
            $subject->$name($value);
            $this->assertSame([], $this->throwsOf('src/Subject.php', $name), $name . '()');
        }
    }

    public function testVendorIsTrustedToPassValidArguments(): void
    {
        $this->write('composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->write('vendor/acme/lib/Lib.php', <<<'PHP'
<?php
namespace Acme;
enum Suit: string { case Hearts = 'h'; }
class Lib {
    public function combine($keys, $values) { return array_combine($keys, $values); }
    public function suit($value) { return Suit::from($value); }
    public function random() { return random_bytes(8); }
}
PHP
        );
        $this->write('src/Subject.php', <<<'PHP'
<?php
namespace App;
class Subject {
    public function viaVendor(\Acme\Lib $lib, $a, $b) { return $lib->combine($a, $b); }
    public function direct($a, $b) { return array_combine($a, $b); }
    public function data(\Acme\Lib $lib, $a) { return $lib->suit($a); }
    public function random(\Acme\Lib $lib) { return $lib->random(); }
}
PHP
        );

        $this->runDoctor();
        $this->assertSame([], $this->throwsOf('src/Subject.php', 'viaVendor'));
        $this->assertSame(['ValueError'], $this->throwsOf('src/Subject.php', 'direct'));
        $this->assertSame(['ValueError'], $this->throwsOf('src/Subject.php', 'data'));
        $this->assertSame(['Random\\RandomException'], $this->throwsOf('src/Subject.php', 'random'));

        $this->runDoctor('--unknown-data=all');
        $this->assertSame(['ValueError'], $this->throwsOf('src/Subject.php', 'viaVendor'));
    }

    public function testPolyfillsOfExistingFunctionsAndClassesAreIgnored(): void
    {
        $this->write('src/polyfill.php', <<<'PHP'
<?php
namespace {
    if (!function_exists('str_contains')) {
        function str_contains($a, $b) { throw new \LogicException(); }
    }
    if (!class_exists('WeakMap')) {
        class WeakMap { public function count() { throw new \LogicException(); } }
    }
}
namespace App {
    class Subject {
        public function usesFunction() { return str_contains('a', 'b'); }
        public function usesClass() { return (new \WeakMap())->count(); }
    }
}
PHP
        );
        $this->runDoctor();
        $this->assertSame([], $this->throwsOf('src/polyfill.php', 'usesFunction'));
        $this->assertSame([], $this->throwsOf('src/polyfill.php', 'usesClass'));
    }

    /**
     * @param array<string, array{0: string, 1: mixed}> $methods
     */
    private function writeClass(string $namespace, array $methods): void
    {
        $code = "<?php\nnamespace $namespace;\nenum Suit: string { case Hearts = 'h'; }\nclass Connection extends \\PDO {}\nclass Subject {\n"
            . "    private const FLAGS = JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR;\n"
            . "    private function encode(\$value, int \$flags = 0) { return json_encode(\$value, \$flags); }\n";
        foreach ($methods as $name => [$body]) {
            $code .= "    public function $name(\$value) { $body }\n";
        }
        $this->write('src/Subject.php', $code . "}\n");
    }
}
