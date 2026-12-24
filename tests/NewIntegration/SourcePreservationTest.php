<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

use HenkPoley\DocBlockDoctor\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rewriting must never damage code or documentation around the annotations,
 * and a second run must not change anything anymore.
 */
class SourcePreservationTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/docblockdoctor-' . uniqid('', true) . '.php';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: list<string>}>
     */
    public static function sourceProvider(): array
    {
        $body = "{ throw new \\RuntimeException('x'); }";

        return [
            'add, class on the same line' => [
                "<?php\nclass A { public function foo() $body }\n",
                "<?php\nclass A { /**\n * @throws \\RuntimeException\n */\npublic function foo() $body }\n",
            ],
            'add, open tag on the same line' => [
                "<?php function foo() $body\n",
                "<?php /**\n * @throws \\RuntimeException\n */\nfunction foo() $body\n",
            ],
            'update, class on the same line' => [
                "<?php\nclass A { /** Doc. */ public function foo() $body }\n",
                "<?php\nclass A { /**\n * Doc.\n *\n * @throws \\RuntimeException\n */ public function foo() $body }\n",
            ],
            'latin1 docblock' => [
                "<?php\nclass A {\n    /**\n     * Caf\xe9.\n     *\n     * @return int\n     */\n    public function foo() $body\n}\n",
                "<?php\nclass A {\n    /**\n     * Caf\xe9.\n     *\n     * @return int\n     *\n     * @throws \\RuntimeException\n     */\n    public function foo() $body\n}\n",
            ],
            'remove' => [
                "<?php\nclass A {\n    /**\n     * @throws \\NoSuchThing\n     */\n    public function foo() {}\n}\n",
                "<?php\nclass A {\n    public function foo() {}\n}\n",
                ['--ignore-annotated-throws'],
            ],
            'remove, CRLF' => [
                "<?php\r\nclass A {\r\n    /**\r\n     * @throws \\NoSuchThing\r\n     */\r\n    public function foo() {}\r\n}\r\n",
                "<?php\r\nclass A {\r\n    public function foo() {}\r\n}\r\n",
                ['--ignore-annotated-throws'],
            ],
            'stray carriage return in a string' => [
                "<?php\nclass A {\n    const X = \"a\rb\";\n    public function foo() $body\n}\n",
                "<?php\nclass A {\n    const X = \"a\rb\";\n    /**\n     * @throws \\RuntimeException\n     */\n    public function foo() $body\n}\n",
            ],
            'multi-line description' => [
                "<?php\n/**\n * Doc.\n *\n * @throws \\LogicException first\n *     second\n * @return int\n */\nfunction foo() $body\n",
                "<?php\n/**\n * Doc.\n *\n * @return int\n *\n * @throws \\LogicException first\n *     second\n * @throws \\RuntimeException\n */\nfunction foo() $body\n",
            ],
            'multi-line description ending on the closing line' => [
                "<?php\n/**\n * @throws \\LogicException first\n *     second */\nfunction foo() $body\n",
                "<?php\n/**\n * @throws \\LogicException first\n *     second\n * @throws \\RuntimeException\n */\nfunction foo() $body\n",
            ],
            'union of exceptions' => [
                "<?php\n/**\n * @throws \\LogicException|\\DomainException Why.\n */\nfunction foo() $body\n",
                "<?php\n/**\n * @throws \\DomainException Why.\n * @throws \\LogicException Why.\n * @throws \\RuntimeException\n */\nfunction foo() $body\n",
            ],
            'group use with comments' => [
                "<?php\r\n// Before\r\nuse Foo\\{Bar}; // After\r\nuse Foo\\{function f};\r\n",
                "<?php\r\n// Before\r\nuse Foo\\Bar; // After\r\nuse function Foo\\f;\r\n",
            ],
            'class that does not exist' => [
                "<?php\n/**\n * @throws \\NoSuchThing When it is\n *   not there.\n */\nfunction foo() $body\n",
                "<?php\n/**\n * @throws \\NoSuchThing When it is\n *   not there.\n * @throws \\RuntimeException\n */\nfunction foo() $body\n",
            ],
            'class that moved to another namespace' => [
                "<?php\n/**\n * @throws \\Old\\RuntimeException When it is bad.\n */\nfunction foo() $body\n",
                "<?php\n/**\n * @throws \\RuntimeException When it is bad.\n */\nfunction foo() $body\n",
            ],
            'call site line numbers after a removal' => [
                "<?php\n/**\n * @throws \\NoSuchThing\n */\nfunction bar() {}\nfunction foo() $body\n",
                "<?php\nfunction bar() {}\n/**\n * @throws \\RuntimeException :6\n */\nfunction foo() $body\n",
                ['--trace-throw-call-sites', '--ignore-annotated-throws'],
            ],
        ];
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('sourceProvider')]
    public function testRewriteIsLosslessAndIdempotent(string $source, string $expected, array $options = []): void
    {
        file_put_contents($this->file, $source);

        $this->runDoctor($options);
        $this->assertSame($expected, file_get_contents($this->file));

        $this->runDoctor($options);
        $this->assertSame($expected, file_get_contents($this->file), 'Second run changed the file again');
    }

    /**
     * @return array<string, array{0: string, 1?: list<string>}>
     */
    public static function completeProvider(): array
    {
        $body = "{ if (rand()) { throw new \\RuntimeException('x'); } throw new \\LogicException('y'); }";

        return [
            'other order' => ["<?php\n/**\n * @throws \\RuntimeException B.\n * @throws \\LogicException A.\n */\nfunction foo() $body\n"],
            'no empty line before, tag after' => ["<?php\n/**\n * Doc.\n * @throws \\LogicException\n * @throws \\RuntimeException\n * @return int\n */\nfunction foo() $body\n"],
            'union' => ["<?php\n/** @throws \\RuntimeException|\\LogicException Why. */\nfunction foo() $body\n"],
            'short names' => ["<?php\nnamespace A;\nuse RuntimeException;\nuse LogicException as Mistake;\n/**\n * @throws RuntimeException\n * @throws Mistake\n */\nfunction foo() $body\n"],
            'same exception twice' => ["<?php\n/**\n * @throws \\LogicException One.\n * @throws \\RuntimeException\n * @throws \\LogicException Two.\n */\nfunction foo() $body\n"],
            'annotations ignored' => ["<?php\n/**\n * @throws \\RuntimeException B.\n * @throws \\LogicException A.\n */\nfunction foo() $body\n", ['--ignore-annotated-throws']],
            'nothing thrown' => ["<?php\n/**\n * Doc.\n *\n *\n * @return void\n *\n */\nfunction foo() {}\n"],
        ];
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('completeProvider')]
    public function testLeavesDocBlockAloneThatIsComplete(string $source, array $options = []): void
    {
        file_put_contents($this->file, $source);

        $this->runDoctor($options);
        $this->assertSame($source, file_get_contents($this->file));
    }

    /**
     * @param list<string> $options
     */
    private function runDoctor(array $options): void
    {
        $argv = array_merge(['doc-block-doctor', '--quiet'], $options, [$this->file]);
        $this->assertSame(0, (new Application())->run($argv));
    }
}
