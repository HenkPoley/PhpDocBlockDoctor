<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * Without options, composer.json tells which directories are of the project itself.
 */
final class ProjectDirectoriesTest extends ProjectTestCase
{
    private const FAILS = " { public function run() { throw new \\RuntimeException(); } }\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/", "Lib\\\\": ["lib/", "missing/"]}}, "autoload-dev": {"psr-4": {"Specs\\\\": "specs/"}}}');
        $this->write('app/A.php', "<?php\nnamespace App;\nclass A" . self::FAILS);
        $this->write('lib/B.php', "<?php\nnamespace Lib;\nclass B" . self::FAILS);
        $this->write('specs/C.php', "<?php\nnamespace Specs;\nclass C" . self::FAILS);
        $this->write('vendor/acme/D.php', "<?php\nnamespace Acme;\nclass D" . self::FAILS);
    }

    public function testOnlyModifiesTheAutoloadedDirectories(): void
    {
        $this->runDoctor();

        $this->assertSame(['RuntimeException'], $this->throwsOf('app/A.php', 'run'));
        $this->assertSame(['RuntimeException'], $this->throwsOf('lib/B.php', 'run'));
        $this->assertSame([], $this->throwsOf('specs/C.php', 'run'));
        $this->assertSame([], $this->throwsOf('vendor/acme/D.php', 'run'));
    }

    public function testVendorIsOnlyModifiedOnRequest(): void
    {
        $this->runDoctor('--write-dirs=vendor');

        $this->assertSame([], $this->throwsOf('app/A.php', 'run'));
        $this->assertSame(['RuntimeException'], $this->throwsOf('vendor/acme/D.php', 'run'));
    }
}
