<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * What comes out of a `catch` that throws the exception it caught.
 */
final class RethrowTest extends ProjectTestCase
{
    public function testSpecificExceptionsStillGetOut(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function fails() { throw new \DomainException(); }
            public function logged() { try { $this->fails(); } catch (\Throwable $e) { error_log('x'); throw $e; } }
            public function swallowed() { try { $this->fails(); } catch (\Throwable $e) { error_log('x'); } }
            public function wrapped() { try { $this->fails(); } catch (\Throwable $e) { throw new \LogicException('', 0, $e); } }
            public function caughtOutside() { try { try { $this->fails(); } catch (\LogicException $e) { throw $e; } } catch (\Exception $e) { } }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['DomainException', 'Throwable'], $this->throwsOf('src/Code.php', 'logged'));
        $this->assertSame([], $this->throwsOf('src/Code.php', 'swallowed'));
        $this->assertSame(['LogicException'], $this->throwsOf('src/Code.php', 'wrapped'));
        $this->assertSame([], $this->throwsOf('src/Code.php', 'caughtOutside'));
    }

    public function testThrownByWayOfAnotherVariable(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function fails() { throw new \DomainException(); }
            public function unknown($f) { $last = null; try { $f(); } catch (\Exception $e) { $last = $e; } if ($last !== null) { throw $last; } }
            public function specific() { $last = null; try { $this->fails(); } catch (\Exception $e) { $last = $e; } if ($last) { throw $last; } }
            public function caller() { $this->specific(); }
            public function retry() { foreach ([1, 2] as $i) { try { return $this->fails(); } catch (\Exception $e) { $last = $e; } } throw $last; }
            public function retryFirst() { while (true) { if (isset($last)) { throw $last; } try { $this->fails(); } catch (\Exception $e) { $last = $e; } } }
            public function either($f) { try { $f(); } catch (\LogicException $e) { $last = $e; } catch (\RuntimeException $e) { $last = $e; } throw $last; }
            public function first() { $first = null; try { $this->fails(); } catch (\Exception $e) { $first = $first ?? $e; } throw $first; }
            public function assignedIfNull() { try { $this->fails(); } catch (\Exception $e) { $first ??= $e; } throw $first; }
            public function fallback() { $last = null; try { $this->fails(); } catch (\Exception $e) { $last = $e; } throw $last ?? new \LengthException(); }
            public function defaulted() { $last = null; try { $this->fails(); } catch (\Exception $e) { $last = $e; } $last = $last ?? new \LengthException(); throw $last; }
            public function afterwards() { $e = null; try { $this->fails(); } catch (\Exception $e) { } if ($e) { throw $e; } }
            public function sameType() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } if ($last instanceof \Exception) { throw $last; } }
            public function maybeType($x) { try { $this->fails(); } catch (\Exception $e) { $last = $e; } if ($last instanceof \LengthException || $x) { throw $last; } }
            public function inClosure() { return array_map(function () { try { $this->fails(); } catch (\Exception $e) { $last = $e; } throw $last; }, [1]); }
        }
        PHP);

        $this->runDoctor();

        $expected = [
            'unknown'        => ['Exception'],
            'specific'       => ['DomainException', 'Exception'],
            'caller'         => ['DomainException', 'Exception'],
            'retry'          => ['DomainException', 'Exception'],
            'retryFirst'     => ['DomainException', 'Exception'],
            'either'         => ['LogicException', 'RuntimeException'],
            'first'          => ['DomainException', 'Exception'],
            'assignedIfNull' => ['DomainException', 'Exception'],
            'fallback'       => ['DomainException', 'Exception', 'LengthException'],
            'defaulted'      => ['DomainException', 'Exception', 'LengthException'],
            'afterwards'     => ['DomainException', 'Exception'],
            'sameType'       => ['DomainException', 'Exception'],
            'maybeType'      => ['DomainException', 'Exception', 'LengthException'],
            'inClosure'      => ['DomainException', 'Exception'],
        ];
        foreach ($expected as $function => $throws) {
            $this->assertSame($throws, $this->throwsOf('src/Code.php', $function), $function . '()');
        }
    }

    public function testNotThrownByWayOfAnotherVariable(): void
    {
        $this->write('src/Code.php', <<<'PHP'
        <?php
        namespace App;
        class Code {
            public function fails() { throw new \DomainException(); }
            public function replaced() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } $last = new \LengthException(); throw $last; }
            public function onlyLogged() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } error_log((string) $last); }
            public function thrownBefore() { $last = new \LengthException(); if (rand()) { throw $last; } try { $this->fails(); } catch (\Exception $e) { $last = $e; } }
            public function caughtLater() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } try { throw $last; } catch (\Exception $e) { } }
            public function caughtAgain() { $last = null; while (true) { try { if ($last) { throw $last; } $this->fails(); } catch (\Exception $e) { $last = $e; } } }
            public function returned() { try { $this->fails(); } catch (\Exception $e) { return; } try { rand(); } catch (\LengthException $e) { } throw $e; }
            public function selected() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } if ($last instanceof \LengthException) { throw $last; } }
            public function otherScope() { try { $this->fails(); } catch (\Exception $e) { $last = $e; } return function ($last) { throw $last; }; }
        }
        PHP);

        $this->runDoctor();

        $expected = [
            'replaced'     => ['LengthException'],
            'onlyLogged'   => [],
            'thrownBefore' => ['LengthException'],
            'caughtLater'  => [],
            'caughtAgain'  => [],
            'returned'     => ['LengthException'],
            'selected'     => ['LengthException'],
            'otherScope'   => [],
        ];
        foreach ($expected as $function => $throws) {
            $this->assertSame($throws, $this->throwsOf('src/Code.php', $function), $function . '()');
        }
    }
}
