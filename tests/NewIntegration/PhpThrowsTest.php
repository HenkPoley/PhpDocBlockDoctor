<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

final class PhpThrowsTest extends ProjectTestCase
{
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
}
