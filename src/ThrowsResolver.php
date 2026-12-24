<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Determines which exceptions may come out of functions, by following their calls.
 *
 * What a function throws may depend on how it is called: on the class of `$this`, and on the
 * types of its arguments. Every distinct way of calling a function thus is a separate scope,
 * in a graph through which the exceptions flow from callee to caller.
 */
final class ThrowsResolver
{
    /** Above this number of ways to call a function, no more distinction is made between arguments. */
    private const MAX_SCOPES_PER_FUNCTION = 50;

    private const MAX_CLASSES_PER_FUNCTION = 500;

    /** Laravel only uses these after something like `Event::fake()`, which is for tests */
    private const TEST_DOUBLES = 'Illuminate\\Support\\Testing\\Fakes\\';

    /** Only does something after `Carbon::setTestNow()` */
    private const TEST_CLOCK = 'Carbon\\Factory::handleTestNowClosure';

    /** Interfaces for anything that can hold data, as opposed to those for a service */
    private const DATA_INTERFACES = [
        'Illuminate\\Contracts\\Support\\Arrayable',
        'Illuminate\\Contracts\\Support\\Htmlable',
        'Illuminate\\Contracts\\Support\\Jsonable',
        'Illuminate\\Contracts\\Support\\Responsable',
        'JsonSerializable',
        'Stringable',
    ];

    /** Not a valid name for a variable, so this cannot conflict */
    private const EVENT = '#event';

    /** For when a magic method is called for a method that its class documents to have */
    private const DOCUMENTED = '#documented';

    private AstUtils $astUtils;

    private NodeFinder $nodeFinder;

    private CallResolver $callResolver;

    private ReachabilityAnalyzer $analyzer;

    private EventListeners $eventListeners;

    private PhpThrows $phpThrows;

    /** @var string|false Directory of which the functions are not followed any further */
    private $shallowDir;

    /** @var string|false */
    private $vendorDir;

    /** Do not assume that data of an unknown type can be of any class */
    private bool $ignoreUnknownData;

    /** @var list<int> Scopes for which that was not assumed */
    private array $unknownData = [];

    /** @var list<int> */
    private array $roots = [];

    /** @var list<Scope> */
    private array $scopes = [];

    /** @var array<string, int> */
    private array $scopeIds = [];

    /** @var array<string, int> */
    private array $scopesPerFunction = [];

    /** @var array<int, string> Exceptions thrown by the scope itself, as a set of bits */
    private array $thrown = [];

    /** @var array<int, list<array{0: int, 1: Expr|null, 2: bool}>> The callee, the call, and whether that is in a `try` */
    private array $edges = [];

    /** @var array<int, string> What follows from the code, regardless of the annotations of the function itself */
    private array $found = [];

    /** @var array<string, int> */
    private array $exceptionIds = [];

    /** @var list<string> */
    private array $exceptions = [];

    /** @var array<string, bool> */
    private array $caught = [];

    /** @var array<string, list<string>> */
    private array $unattributedThrows = [];

    /**
     * @param string|false $shallowDir
     * @param string|false $vendorDir Directory with code that is supposed to pass valid arguments to PHP
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function __construct(AstUtils $astUtils, NodeFinder $nodeFinder, $shallowDir, bool $ignoreUnknownData = false, $vendorDir = false)
    {
        $this->astUtils     = $astUtils;
        $this->nodeFinder   = $nodeFinder;
        $this->shallowDir   = $shallowDir;
        $this->vendorDir    = $vendorDir;
        $this->ignoreUnknownData = $ignoreUnknownData;
        $this->callResolver = new CallResolver($astUtils, $nodeFinder);
        $typeFacts          = new TypeFacts($astUtils);
        $this->eventListeners = new EventListeners($astUtils, $typeFacts);
        $this->analyzer     = new ReachabilityAnalyzer($this->callResolver, $typeFacts, $astUtils, $nodeFinder);
        $this->phpThrows    = new PhpThrows($this->callResolver, $this->analyzer);
    }

    /**
     * @param list<string> $funcKeys
     * @return array<string, array{throws: list<string>, direct: list<string>, origins: array<string, string[]>}> The
     *         direct ones are those that the function throws itself
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function resolve(array $funcKeys, bool $withOrigins): array
    {
        $roots = [];
        foreach ($funcKeys as $funcKey) {
            $id = $this->getGeneralScopeId($funcKey);
            if ($id !== null) {
                $roots[$funcKey] = $id;
            }
        }
        $this->roots = array_values($roots);
        // Grows while going over it
        for ($id = 0; $id < count($this->scopes); $id++) {
            $this->explore($id);
        }

        $resolved = $this->propagate();
        $origins = $withOrigins ? $this->traceOrigins($resolved, array_values($roots)) : [];

        $result = [];
        foreach ($roots as $funcKey => $id) {
            $throws = $this->fromBits($resolved[$id]);
            sort($throws);
            $result[$funcKey] = ['throws' => $throws, 'direct' => $this->fromBits($this->thrown[$id]), 'origins' => $origins[$id] ?? []];
        }

        return $result;
    }

    /**
     * Where exceptions may be missing, because the type of the data is unknown there.
     *
     * @return array{functions: int, places: array<string, int>} How many of the functions use such
     *         data in total, and by place
     */
    public function getUnknownData(): array
    {
        $callers = [];
        foreach ($this->edges as $caller => $edges) {
            foreach ($edges as [$callee]) {
                $callers[$callee][$caller] = true;
            }
        }
        $isUnknown = array_fill_keys($this->unknownData, true);
        $places    = [];
        foreach ($this->edges as $caller => $edges) {
            foreach ($edges as [$callee, $call]) {
                if ($call !== null && isset($isUnknown[$callee])) {
                    $funcKey = $this->scopes[$caller]->funcKey;
                    $places[(GlobalCache::getFilePathForKey($funcKey) ?? '') . ':' . $call->getStartLine() . ' ' . $funcKey][$caller] = true;
                }
            }
        }
        $isRoot = array_fill_keys($this->roots, true);
        $all    = [];
        $counts = [];
        foreach ($places as $place => $found) {
            for ($queue = array_keys($found), $i = 0; $i < count($queue); $i++) {
                foreach ($callers[$queue[$i]] ?? [] as $caller => $_) {
                    if (!isset($found[$caller])) {
                        $found[$caller] = true;
                        $queue[]        = $caller;
                    }
                }
            }
            $found = array_intersect_key($found, $isRoot);
            if ($found !== []) {
                $counts[$place] = count($found);
                $all           += $found;
            }
        }
        arsort($counts);

        return ['functions' => count($all), 'places' => $counts];
    }

    /**
     * How a function behaves when nothing is known about the call.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getGeneralScopeId(string $funcKey): ?int
    {
        $func = GlobalCache::getAstNode($funcKey);

        return $func === null ? null : $this->getScopeId($funcKey, Scope::getDeclaringClass($funcKey), $this->analyzer->bindArguments($funcKey, $func, null, null, null));
    }

    /**
     * @param array<string, list<string>> $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getScopeId(string $funcKey, ?string $thisClass, array $facts): ?int
    {
        $func = GlobalCache::getAstNode($funcKey);
        if ($func === null) {
            return null;
        }
        ksort($facts);
        $key = $funcKey . '|' . ($thisClass ?? '') . '|' . serialize($facts);
        if (isset($this->scopeIds[$key])) {
            return $this->scopeIds[$key];
        }
        $id                                  = count($this->scopes);
        $this->scopes[]                      = new Scope($funcKey, $func, $thisClass, $facts);
        $this->scopeIds[$key]                = $id;
        $this->scopesPerFunction[$funcKey]   = ($this->scopesPerFunction[$funcKey] ?? 0) + 1;
        $this->thrown[$id]                   = '';
        $this->edges[$id]                    = [];
        if (GlobalCache::getAnnotatedThrowsForKey($funcKey) !== []) {
            // To compare with
            $this->getGeneralScopeId($funcKey);
        }

        return $id;
    }

    /**
     * Find what a scope throws and calls.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function explore(int $id): void
    {
        $scope     = $this->scopes[$id];
        $func      = $scope->func;
        $isShallow = $this->isShallow($scope->funcKey);
        if ($func->getStmts() === null) {
            foreach ($isShallow ? [] : $this->getImplementations($id) as $implementation => $class) {
                $callee = GlobalCache::getAstNode($implementation);
                if ($callee !== null) {
                    $this->addEdge($id, $this->getScopeId($implementation, $class, $this->analyzer->passArguments($scope, $implementation, $callee)), null, false);
                }
            }

            return;
        }

        $file      = GlobalCache::getFilePathForKey($scope->funcKey) ?? '';
        $namespace = GlobalCache::getFileNamespace($file);
        $useMap    = GlobalCache::getFileUseMap($file);
        $thrown    = $this->getUnattributedThrows($scope->funcKey, $func);
        $event     = $this->getEvent($scope);
        $ignored   = $event === null ? [] : $this->eventListeners->getUnreachable($event);
        $ignored[] = self::TEST_CLOCK;

        foreach ($this->analyzer->analyze($scope) as [$node, $facts]) {
            $exceptions = [];
            if ($node instanceof Expr\Throw_) {
                $attributed = self::getAttributedThrows($node);
                if (isset($scope->facts[self::DOCUMENTED])) {
                    $attributed = array_diff($attributed, ['BadMethodCallException']);
                }
                if ($node->expr instanceof Expr\New_ && $node->expr->class instanceof Expr\Variable) {
                    [$exceptions, $isComplete] = $this->analyzer->getNamedExceptions($scope, $node->expr->class, $facts);
                    $attributed                = $isComplete ? [] : $attributed;
                }
                $thrown = array_merge($thrown, $attributed);
                if (!$node->expr instanceof Expr\New_) {
                    $exceptions = $this->callResolver->getThrownClasses($node->expr, $scope, $facts);
                }
            } elseif ($node instanceof Expr\FuncCall) {
                $exceptions = $this->callResolver->getHelperThrows($node, $scope, $facts);
            }
            $isResolved = $exceptions !== [];
            if (!$isResolved && !$isShallow && $node instanceof Expr\CallLike) {
                $exceptions = $this->phpThrows->getThrown($node, $scope, $facts, $this->ignoreUnknownData && self::isInDir($scope->funcKey, $this->vendorDir));
            }
            foreach ($exceptions as $exception) {
                if (!$this->astUtils->isExceptionCaught($node, $exception, $func, $namespace, $useMap)) {
                    $thrown[] = $exception;
                    GlobalCache::addThrowOrigin($scope->funcKey, $exception, $scope->funcKey . ' <- ' . $file . ':' . $node->getStartLine());
                }
            }
            if ($isResolved || $isShallow || $node instanceof Expr\Throw_) {
                continue;
            }

            $isInTry = null;
            foreach ($this->callResolver->getTargets($node, $scope, $facts) as $target) {
                $callee = GlobalCache::getAstNode($target['key']);
                if ($callee === null || in_array($target['key'], $ignored, true)) {
                    continue;
                }
                $isInTry ??= self::isInTry($node, $func);
                $this->addEdge($id, $this->getCalleeScopeId($target['key'], $callee, $target['class'], $node, $scope, $facts, $event), $node, $isInTry);
            }
        }

        $this->thrown[$id] = $this->toBits(array_filter(
            array_unique($thrown),
            static fn(string $fqcn): bool => AstUtils::classOrInterfaceExistsNoAutoload($fqcn)
        ));
    }

    private function addEdge(int $caller, ?int $callee, ?Expr $call, bool $isInTry): void
    {
        if ($callee !== null && $callee !== $caller) {
            $this->edges[$caller][] = [$callee, $call, $isInTry];
        }
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @param string|null $event What the event dispatcher is dispatching
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getCalleeScopeId(string $funcKey, Node\FunctionLike $callee, ?string $class, Expr $call, Scope $caller, ?array $facts, ?string $event): ?int
    {
        $count = $this->scopesPerFunction[$funcKey] ?? 0;
        if ($class === null || $count > self::MAX_CLASSES_PER_FUNCTION) {
            $class = Scope::getDeclaringClass($funcKey);
        }

        $calleeFacts = $this->analyzer->bindArguments($funcKey, $callee, $count > self::MAX_SCOPES_PER_FUNCTION ? null : $call, $caller, $facts);
        if ($event !== null && Scope::getDeclaringClass($funcKey) === EventListeners::DISPATCHER) {
            $calleeFacts[self::EVENT] = ['new:' . $event];
        }
        if (ReachabilityAnalyzer::isMagic($funcKey) && $class !== null && $this->callResolver->isDocumentedCall($class, $call)) {
            $calleeFacts[self::DOCUMENTED] = ['true'];
        }

        return $this->getScopeId($funcKey, $class, $calleeFacts);
    }

    /**
     * Class of the event that is being dispatched, while in the event dispatcher.
     */
    private function getEvent(Scope $scope): ?string
    {
        $event = $scope->facts[self::EVENT] ?? ($scope->funcKey === EventListeners::DISPATCHER . '::dispatch' ? $scope->facts['event'] ?? [] : []);

        return count($event) === 1 && strncmp($event[0], 'new:', 4) === 0 ? TypeFacts::getClasses($event)[0] ?? null : null;
    }

    /**
     * @return array<string, string> Method key to the class of `$this`
     */
    private function getImplementations(int $id): array
    {
        $scope                = $this->scopes[$id];
        [$interface, $method] = explode('::', $scope->funcKey, 2) + [1 => ''];
        if (!GlobalCache::getClassNode($interface) instanceof Node\Stmt\Interface_) {
            return [];
        }
        if ($this->ignoreUnknownData && in_array($interface, self::DATA_INTERFACES, true) && ($scope->thisClass === null || $scope->thisClass === $interface)) {
            $this->unknownData[] = $id;

            return [];
        }
        $classes = GlobalCache::getImplementations($interface);
        $isInterface = static fn(string $class): bool => GlobalCache::getClassNode($class) instanceof Node\Stmt\Interface_;
        $seen        = [];
        while ($classes !== [] && array_filter($classes, $isInterface) === $classes && array_diff($classes, $seen) !== []) {
            // Only implemented by way of interfaces that extend this one
            $seen = $classes;
            foreach ($seen as $class) {
                $classes = array_merge($classes, GlobalCache::getImplementations($class));
            }
        }
        if ($scope->thisClass !== null && $scope->thisClass !== $interface) {
            $type    = $scope->thisClass;
            $classes = array_filter(
                array_merge($classes, $this->callResolver->getDescendants($type)),
                fn(string $class): bool => $this->astUtils->isSubclassUsingCache($class, $type)
            );
        }
        $implementations = [];
        foreach ($classes as $class) {
            $key = GlobalCache::findAstNodeKey($class . '::' . $method);
            if ($key !== null && $key !== $scope->funcKey && strncmp($class, self::TEST_DOUBLES, strlen(self::TEST_DOUBLES)) !== 0) {
                $implementations[$key] = $class;
            }
        }

        return $implementations;
    }

    private function isShallow(string $funcKey): bool
    {
        return self::isInDir($funcKey, $this->shallowDir);
    }

    /**
     * @param string|false $dir
     */
    private static function isInDir(string $funcKey, $dir): bool
    {
        return $dir !== false && strncmp(GlobalCache::getFilePathForKey($funcKey) ?? '', $dir . DIRECTORY_SEPARATOR, strlen($dir) + 1) === 0;
    }

    private static function isInTry(Node $node, Node $boundary): bool
    {
        /** @var mixed $parent */
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node && $parent !== $boundary) {
            if ($parent instanceof Node\Stmt\TryCatch) {
                return true;
            }
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function getAttributedThrows(Expr\Throw_ $throw): array
    {
        /** @var list<string> $exceptions */
        $exceptions = $throw->getAttribute(ThrowsGatherer::THROWN_CLASSES, []);

        return $exceptions;
    }

    /**
     * Exceptions of which it is unknown what `throw` they come from.
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function getUnattributedThrows(string $funcKey, Node\FunctionLike $func): array
    {
        if (!isset($this->unattributedThrows[$funcKey])) {
            $throws = GlobalCache::getDirectThrowsForKey($funcKey);
            if ($throws !== []) {
                foreach ($this->nodeFinder->findInstanceOf($func->getStmts() ?? [], Expr\Throw_::class) as $throw) {
                    $throws = array_diff($throws, self::getAttributedThrows($throw));
                }
            }
            $this->unattributedThrows[$funcKey] = array_values($throws);
        }

        return $this->unattributedThrows[$funcKey];
    }

    /**
     * Determine the exceptions of all scopes, callees first.
     *
     * An annotated exception is certain not to occur, when it is known where in the code it comes
     * from, and that cannot be reached with these arguments. Otherwise the annotation is trusted.
     * Functions that call each other cannot explain each other's annotations.
     *
     * @return array<int, string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function propagate(): array
    {
        $resolved = [];
        foreach ($this->getGroups() as $group) {
            $found = [];
            foreach ($group as $id) {
                $found[$id] = $this->thrown[$id];
            }
            $found   = $this->propagateWithin($found, $resolved);
            $initial = $found;
            foreach ($group as $id) {
                $annotated = $this->toBits(GlobalCache::getAnnotatedThrowsForKey($this->scopes[$id]->funcKey));
                if ($annotated === '') {
                    continue;
                }
                $general       = $this->getGeneralScopeId($this->scopes[$id]->funcKey);
                $explained     = $general === null ? '' : $found[$general] ?? $this->found[$general];
                $initial[$id] |= self::without($annotated, self::without($explained, $found[$id]));
                // Only needed for the general ones, that others compare with
                $this->found[$id] = $found[$id];
            }
            $resolved += $this->propagateWithin($initial, $resolved);
        }
        $this->found = [];

        return $resolved;
    }

    /**
     * Let the exceptions flow to the callers within a group, until nothing changes anymore.
     *
     * @param array<int, string> $exceptions Those of the group
     * @param array<int, string> $resolved Those of all groups that are called by this one
     * @return array<int, string>
     *
     * @throws \LogicException
     */
    private function propagateWithin(array $exceptions, array $resolved): array
    {
        do {
            $isChanged = false;
            foreach ($exceptions as $caller => $_) {
                foreach ($this->edges[$caller] as [$callee, $call, $isInTry]) {
                    $new = self::without($exceptions[$callee] ?? $resolved[$callee], $exceptions[$caller]);
                    if ($isInTry && $call !== null && $new !== '') {
                        $new = $this->withoutCaught($new, $call, $caller);
                    }
                    if ($new !== '') {
                        $exceptions[$caller] |= $new;
                        $isChanged            = true;
                    }
                }
            }
        } while ($isChanged && count($exceptions) > 1);

        return $exceptions;
    }

    /**
     * Group the scopes that (indirectly) call each other, ordered such that callees precede their
     * callers. This is Tarjan's algorithm, without recursion as the call chains can be long.
     *
     * @return list<list<int>>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getGroups(): array
    {
        $callees = [];
        foreach ($this->scopes as $id => $scope) {
            $callees[$id] = array_column($this->edges[$id], 0);
            if (GlobalCache::getAnnotatedThrowsForKey($scope->funcKey) !== []) {
                $general = $this->getGeneralScopeId($scope->funcKey);
                if ($general !== null) {
                    $callees[$id][] = $general;
                }
            }
        }

        $groups  = [];
        $index   = [];
        $low     = [];
        $stack   = [];
        $onStack = [];
        foreach (array_keys($callees) as $start) {
            if (isset($index[$start])) {
                continue;
            }
            $index[$start]   = $low[$start] = count($index);
            $stack[]         = $start;
            $onStack[$start] = true;
            $work            = [[$start, 0]];
            while ($work !== []) {
                $top        = count($work) - 1;
                [$id, $next] = $work[$top];
                if (isset($callees[$id][$next])) {
                    $work[$top][1]++;
                    $callee = $callees[$id][$next];
                    if (!isset($index[$callee])) {
                        $index[$callee]   = $low[$callee] = count($index);
                        $stack[]          = $callee;
                        $onStack[$callee] = true;
                        $work[]           = [$callee, 0];
                    } elseif (isset($onStack[$callee])) {
                        $low[$id] = min($low[$id], $index[$callee]);
                    }

                    continue;
                }
                array_pop($work);
                if ($top > 0) {
                    $caller       = $work[$top - 1][0];
                    $low[$caller] = min($low[$caller], $low[$id]);
                }
                if ($low[$id] === $index[$id]) {
                    $group = [];
                    do {
                        /** @var int $member */
                        $member = array_pop($stack);
                        unset($onStack[$member]);
                        $group[] = $member;
                    } while ($member !== $id);
                    $groups[] = $group;
                }
            }
        }

        return $groups;
    }

    /**
     * @throws \LogicException
     */
    private function withoutCaught(string $bits, Expr $call, int $caller): string
    {
        return $this->toBits(array_filter($this->fromBits($bits), fn(string $exception): bool => !$this->isCaught($exception, $call, $caller)));
    }

    /**
     * @throws \LogicException
     */
    private function isCaught(string $exception, Expr $call, int $caller): bool
    {
        $key = spl_object_id($call) . ':' . $exception;
        if (!isset($this->caught[$key])) {
            $scope              = $this->scopes[$caller];
            $file               = GlobalCache::getFilePathForKey($scope->funcKey) ?? '';
            $this->caught[$key] = $this->astUtils->isExceptionCaught($call, $exception, $scope->func, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file));
        }

        return $this->caught[$key];
    }

    /**
     * Describe where the exceptions of functions come from: by each of the calls in the function,
     * and from there on by the shortest route.
     *
     * @param array<int, string> $resolved
     * @param list<int> $roots
     * @return array<int, array<string, list<string>>>
     *
     * @throws \LogicException
     */
    private function traceOrigins(array $resolved, array $roots): array
    {
        $callers = [];
        foreach ($this->edges as $caller => $edges) {
            foreach ($edges as $i => [$callee]) {
                $callers[$callee][] = [$caller, $i];
            }
        }

        $origins = [];
        foreach ($this->exceptions as $exception) {
            // Which of the edges to follow, or null for the functions that throw it themselves
            $next = [];
            foreach ($this->scopes as $id => $_) {
                if ($this->hasBit($this->thrown[$id], $exception) && $this->getOwnOrigins($id, $exception) !== []) {
                    $next[$id] = null;
                }
            }
            for ($queue = array_keys($next), $i = 0; $i < count($queue); $i++) {
                foreach ($callers[$queue[$i]] ?? [] as [$caller, $edge]) {
                    if (!array_key_exists($caller, $next) && $this->hasBit($resolved[$caller], $exception) && $this->mayPass($exception, $caller, $edge)) {
                        $next[$caller] = $edge;
                        $queue[]       = $caller;
                    }
                }
            }
            foreach ($roots as $root) {
                if (array_key_exists($root, $next)) {
                    $origins[$root][$exception] = $this->getChains($root, $exception, $next);
                }
            }
        }

        return $origins;
    }

    /**
     * @param array<int, int|null> $next
     * @return list<string>
     *
     * @throws \LogicException
     */
    private function getChains(int $root, string $exception, array $next): array
    {
        $chains = $next[$root] === null ? $this->getOwnOrigins($root, $exception) : [];
        foreach ($this->edges[$root] as $edge => [$callee]) {
            if (count($chains) >= GlobalCache::MAX_ORIGIN_CHAINS) {
                break;
            }
            if (!array_key_exists($callee, $next) || !$this->mayPass($exception, $root, $edge)) {
                continue;
            }
            $callSite = null;
            $route    = '';
            for ($id = $root, $step = $edge; $step !== null; $step = $next[$id]) {
                [$callee, $call] = $this->edges[$id][$step];
                // Otherwise it is not a call, but an implementation of an interface method
                if ($call !== null) {
                    $funcKey    = $this->scopes[$id]->funcKey;
                    $callSite ??= (GlobalCache::getFilePathForKey($funcKey) ?? '') . ':' . $call->getStartLine() . ' <- ';
                    $route    .= $funcKey . ' <- ';
                }
                $id = $callee;
                if ($id === $root) {
                    // Recursion, the other calls tell where it comes from
                    continue 2;
                }
            }
            foreach ($this->getOwnOrigins($id, $exception) as $origin) {
                $chains[] = ($callSite ?? '') . $route . $origin;
            }
        }

        return array_slice(array_values(array_unique($chains)), 0, GlobalCache::MAX_ORIGIN_CHAINS);
    }

    /**
     * @return list<string>
     */
    private function getOwnOrigins(int $id, string $exception): array
    {
        return array_values(GlobalCache::getThrowOriginsForKey($this->scopes[$id]->funcKey)[$exception] ?? []);
    }

    /**
     * Whether an exception is not caught at the call.
     *
     * @throws \LogicException
     */
    private function mayPass(string $exception, int $caller, int $edge): bool
    {
        [, $call, $isInTry] = $this->edges[$caller][$edge];

        return !$isInTry || $call === null || !$this->isCaught($exception, $call, $caller);
    }

    /**
     * @param iterable<string> $exceptions
     */
    private function toBits(iterable $exceptions): string
    {
        $bits = '';
        foreach ($exceptions as $exception) {
            if (!isset($this->exceptionIds[$exception])) {
                $this->exceptionIds[$exception] = count($this->exceptions);
                $this->exceptions[]             = $exception;
            }
            $id   = $this->exceptionIds[$exception];
            $bits = str_pad($bits, ($id >> 3) + 1, "\0");

            $bits[$id >> 3] = chr(ord($bits[$id >> 3]) | (1 << ($id & 7)));
        }

        return $bits;
    }

    /**
     * @return list<string>
     */
    private function fromBits(string $bits): array
    {
        $exceptions = [];
        for ($i = 0, $length = strlen($bits); $i < $length; $i++) {
            $byte = ord($bits[$i]);
            for ($bit = 0; $byte !== 0; $bit++, $byte >>= 1) {
                if (($byte & 1) === 1) {
                    $exceptions[] = $this->exceptions[($i << 3) + $bit];
                }
            }
        }

        return $exceptions;
    }

    private function hasBit(string $bits, string $exception): bool
    {
        $id = $this->exceptionIds[$exception];

        return isset($bits[$id >> 3]) && (ord($bits[$id >> 3]) & (1 << ($id & 7))) !== 0;
    }

    private static function without(string $bits, string $other): string
    {
        return rtrim($bits & ~str_pad($other, strlen($bits), "\0"), "\0");
    }
}
