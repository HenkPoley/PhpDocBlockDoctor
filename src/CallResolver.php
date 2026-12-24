<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

/**
 * Finds the functions a call may end up in, by inferring the classes of expressions.
 *
 * AstUtils::getCalleeKey() recognizes a number of fixed code shapes. This builds upon
 * that with types from anywhere in the analyzed code, and with knowledge about the
 * indirections that Laravel uses: facades, the service container, and Eloquent.
 */
final class CallResolver
{
    private const MAX_DEPTH = 12;

    private const FACADE = 'Illuminate\\Support\\Facades\\Facade';

    private const APPLICATION = 'Illuminate\\Foundation\\Application';

    private const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    private const ELOQUENT_BUILDER = 'Illuminate\\Database\\Eloquent\\Builder';

    /** Query methods that return an instance of the model that the query is for. */
    private const MODEL_RETURNING = [
        'create', 'createorfirst', 'find', 'findorfail', 'findornew', 'first', 'firstorcreate', 'firstorfail',
        'firstornew', 'forcecreate', 'make', 'sole', 'updateorcreate',
    ];

    /** Methods registered at runtime (`macro()`), thus impossible to find in the code. */
    private const MACROS = [
        'Illuminate\\Http\\Request::validate' => 'Illuminate\\Validation\\Validator::validate',
        'Illuminate\\Http\\Request::validateWithBag' => 'Illuminate\\Validation\\Validator::validateWithBag',
    ];

    private AstUtils $astUtils;

    private NodeFinder $nodeFinder;

    /** The function that is being looked at, and the types of the variables there */
    private ?Scope $scope = null;

    /** @var array<string, list<string>>|null */
    private ?array $facts = null;

    /** @var array<string, list<string>>|null */
    private ?array $children = null;

    /** @var array<string, array<string, string>> Lowercase name to type, by class */
    private array $magicMethods = [];

    /** @var array<string, array<string, true>> Lowercase names of the `@method` tags, by class */
    private array $documentedMethods = [];

    public function __construct(AstUtils $astUtils, NodeFinder $nodeFinder)
    {
        $this->astUtils   = $astUtils;
        $this->nodeFinder = $nodeFinder;
    }

    /**
     * The functions and methods that a call may execute.
     *
     * @param array<string, list<string>>|null $facts Types of the variables at the call, see TypeFacts
     * @return list<array{key: string, class: string|null}> The class is what `$this` would be within the callee
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function getTargets(Expr $call, Scope $scope, ?array $facts): array
    {
        return $this->within($scope, $facts, fn(): array => $this->resolveCall($call, $scope->funcKey, $scope->func, 0));
    }

    /**
     * @template T
     * @param array<string, list<string>>|null $facts
     * @param callable(): T $callback
     * @return T
     */
    private function within(Scope $scope, ?array $facts, callable $callback)
    {
        $previous = [$this->scope, $this->facts];
        [$this->scope, $this->facts] = [$scope, $facts];
        try {
            return $callback();
        } finally {
            [$this->scope, $this->facts] = $previous;
        }
    }

    /**
     * Type according to the `@method` tag of a magic method.
     *
     * @return list<string>|null
     */
    public function getMagicReturnType(string $class, string $method, TypeFacts $typeFacts): ?array
    {
        foreach ($this->getLineage($class) as $ancestor) {
            if (!isset($this->magicMethods[$ancestor])) {
                $node = GlobalCache::getClassNode($ancestor);
                $doc  = $node === null ? null : $node->getDocComment();
                $this->magicMethods[$ancestor] = [];
                preg_match_all('/@method\s+(?:static\s+)?(\S+)\s+(\w+)\s*\(/', $doc === null ? '' : $doc->getText(), $matches, PREG_SET_ORDER);
                foreach ($matches as [, $type, $name]) {
                    $this->magicMethods[$ancestor][strtolower($name)] = $type;
                }
            }
            $type = $this->magicMethods[$ancestor][strtolower($method)] ?? null;
            if ($type !== null) {
                return $typeFacts->fromTag('return', '@return ' . $type, GlobalCache::getClassFilePath($ancestor), $class);
            }
        }

        return null;
    }

    /**
     * Whether there is a `@method` tag for the method that is called.
     */
    public function isDocumentedCall(string $class, Expr $call): bool
    {
        $method = self::getMethodName($call);
        if ($method === null) {
            return false;
        }
        foreach ($this->getLineage($class) as $ancestor) {
            if (!isset($this->documentedMethods[$ancestor])) {
                $node = GlobalCache::getClassNode($ancestor);
                $doc  = $node === null ? null : $node->getDocComment();
                preg_match_all('/@method\s[^(\n]*?(\w+)\s*\(/', $doc === null ? '' : $doc->getText(), $matches);
                $this->documentedMethods[$ancestor] = array_fill_keys(array_map('strtolower', $matches[1]), true);
            }
            if (isset($this->documentedMethods[$ancestor][strtolower($method)])) {
                return true;
            }
        }

        return false;
    }

    public function getClassOfName(Node\Name $name, Scope $scope): ?string
    {
        return $this->within($scope, null, fn(): ?string => $this->classesOfNameOrExpr($name, $scope->funcKey, $scope->func, 0)[0] ?? null);
    }

    /**
     * @return array{0: list<string>|null, 1: bool} See TypeFacts, and whether it is certain because it is a native type
     */
    public function getPropertyType(string $class, string $property, TypeFacts $typeFacts): array
    {
        foreach ($this->getLineage($class) as $ancestor) {
            $node = GlobalCache::getClassNode($ancestor);
            if ($node === null) {
                continue;
            }
            $file = GlobalCache::getClassFilePath($ancestor);
            foreach ($node->getProperties() as $declaration) {
                foreach ($declaration->props as $item) {
                    if ($item->name->toString() === $property) {
                        $doc = $declaration->getDocComment();
                        if ($declaration->type !== null || $doc === null) {
                            return [$typeFacts->fromType($declaration->type, $file, $ancestor, $ancestor), true];
                        }
                        $type = $typeFacts->fromTag('var', $doc->getText(), $file, $class);

                        return [$item->default === null ? TypeFacts::union($type, ['null']) : $type, false];
                    }
                }
            }
            $constructor = $node->getMethod('__construct');
            foreach ($constructor === null ? [] : $constructor->params as $param) {
                if ($param->flags !== 0 && $param->var instanceof Expr\Variable && $param->var->name === $property) {
                    $type = $typeFacts->fromType($param->type, $file, $ancestor, $ancestor);

                    return [$param->default === null ? $type : TypeFacts::union($type, ['null']), true];
                }
            }
        }

        return [null, true];
    }

    /**
     * Classes of the exceptions that a `throw` expression may throw, for as far as
     * these are not literally in there. E.g. `throw $this->createException()`.
     *
     * @param array<string, list<string>>|null $facts
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function getThrownClasses(Expr $thrown, Scope $scope, ?array $facts): array
    {
        return $this->within($scope, $facts, fn(): array => $this->inferThrown($thrown, $scope->funcKey, $scope->func));
    }

    /**
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferThrown(Expr $thrown, string $funcKey, Node\FunctionLike $func): array
    {
        $classes = $this->inferClasses($thrown, $funcKey, $func, 0);

        if ($classes === []) {
            // Undocumented fluent and static constructors; most likely these return the exception itself.
            $root = $thrown;
            while ($root instanceof Expr\MethodCall) {
                $root = $root->var;
            }
            if ($root instanceof Expr\New_ || $root instanceof Expr\StaticCall) {
                $classes = $this->classesOfNameOrExpr($root->class, $funcKey, $func, 0);
            }
        }

        return array_values(array_filter($classes, [$this, 'isThrowable']));
    }

    /**
     * @return list<array{key: string, class: string|null}> The class is what `$this` would be within the callee
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function resolveCall(Expr $call, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $targets = [];
        if ($call instanceof Expr\FuncCall) {
            $key = $this->resolveFunctionName($call, $funcKey);

            return $key === null ? [] : [['key' => $key, 'class' => null]];
        }

        $method = self::getMethodName($call);
        if ($method === null || !($call instanceof Expr\New_ || $call instanceof Expr\StaticCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)) {
            return [];
        }
        $classes = $this->inferReceivers($call, $funcKey, $func, $depth);

        $thisClass = $this->getClassOfFunction($func, $funcKey);
        $isOnThis  = $call instanceof Expr\StaticCall
            ? $call->class instanceof Node\Name && in_array($call->class->toLowerString(), ['self', 'static', 'parent'], true)
            : !$call instanceof Expr\New_ && $call->var instanceof Expr\Variable && $call->var->name === 'this';
        if ($isOnThis && !($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toLowerString() === 'parent')) {
            // Descendants cannot override a private method
            $key  = GlobalCache::findAstNodeKey((Scope::getDeclaringClass($funcKey) ?? '') . '::' . $method);
            $node = $key === null ? null : GlobalCache::getAstNode($key);
            if ($key !== null && $node instanceof Node\Stmt\ClassMethod && $node->isPrivate()) {
                return [['key' => $key, 'class' => $thisClass]];
            }
        }

        foreach ($classes as $class) {
            $target = $this->findMethod($class, $method);
            if ($target !== null) {
                if ($isOnThis && $target['class'] === $class) {
                    // `parent::foo()` does not change what `$this` is
                    $target['class'] = $thisClass;
                }
                $targets[] = $target;
            }
        }

        if ($targets === [] && !$call instanceof Expr\NullsafeMethodCall) {
            $file = GlobalCache::getFilePathForKey($funcKey) ?? '';
            $key  = $this->astUtils->getCalleeKey($call, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file), $func);
            $class = $key === null ? false : strstr($key, '::', true);
            if ($key !== null && GlobalCache::getAstNode($key) !== null && ($class === false || !self::isNativeClass($class))) {
                $targets[] = ['key' => $key, 'class' => $class === false ? null : $class];
            }
        }

        return $targets;
    }

    public static function getMethodName(Expr $call): ?string
    {
        if ($call instanceof Expr\New_) {
            return '__construct';
        }
        $name = $call instanceof Expr\StaticCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall ? $call->name : null;

        return $name instanceof Node\Identifier ? $name->toString() : null;
    }

    /**
     * @param Expr\New_|Expr\StaticCall|Expr\MethodCall|Expr\NullsafeMethodCall $call
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferReceivers(Expr $call, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        return $call instanceof Expr\New_ || $call instanceof Expr\StaticCall
            ? $this->classesOfNameOrExpr($call->class, $funcKey, $func, $depth)
            : $this->inferClasses($call->var, $funcKey, $func, $depth + 1);
    }

    /**
     * The name of the function when it is one of PHP itself, or at least not of the analyzed code.
     */
    public function getNativeFunction(Expr\FuncCall $call, Scope $scope): ?string
    {
        return $call->name instanceof Node\Name && $this->resolveFunctionName($call, $scope->funcKey) === null ? $call->name->toLowerString() : null;
    }

    /**
     * The classes of PHP itself of which a method gets called. That may be on a descendant, that did not override it.
     *
     * @param Expr\New_|Expr\StaticCall|Expr\MethodCall|Expr\NullsafeMethodCall $call
     * @param array<string, list<string>>|null $facts
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function getNativeClasses(Expr $call, string $method, Scope $scope, ?array $facts): array
    {
        $native = [];
        foreach ($this->within($scope, $facts, fn(): array => $this->inferReceivers($call, $scope->funcKey, $scope->func, 0)) as $class) {
            if ($this->findMethod($class, $method) !== null) {
                continue;
            }
            foreach ($this->getLineage($class) as $ancestor) {
                $node = GlobalCache::getClassNode($ancestor);
                if ($node instanceof Node\Stmt\Enum_ && $node->scalarType !== null) {
                    $native[] = 'BackedEnum';
                } elseif (self::isNativeClass($ancestor) && method_exists($ancestor, $method)) {
                    $native[] = $ancestor;

                    break;
                }
            }
        }

        return array_values(array_unique($native));
    }

    /**
     * Whether it is a class of PHP itself. Any definition of it in the code is a polyfill, that does not get used.
     *
     * @psalm-assert-if-true class-string $class
     * @phpstan-assert-if-true class-string $class
     */
    public static function isNativeClass(string $class): bool
    {
        return (class_exists($class, false) || interface_exists($class, false)) && (new \ReflectionClass($class))->isInternal();
    }

    /**
     * The expression that is the value of a class constant.
     */
    public function getConstant(string $class, string $name): ?Expr
    {
        foreach ($this->getLineage($class) as $ancestor) {
            $node = GlobalCache::getClassNode($ancestor);
            foreach ($node === null ? [] : $node->getConstants() as $declaration) {
                foreach ($declaration->consts as $constant) {
                    if ($constant->name->toString() === $name) {
                        return $constant->value;
                    }
                }
            }
        }

        return null;
    }

    private function resolveFunctionName(Expr\FuncCall $call, string $funcKey): ?string
    {
        if (!$call->name instanceof Node\Name) {
            return null;
        }
        /** @var mixed $resolved Set by the NameResolver for fully qualified, and `use function` names */
        $resolved   = $call->name->getAttribute('resolvedName');
        $candidates = $resolved instanceof Node\Name ? [$resolved->toString()] : [];
        if (!$call->name->isFullyQualified()) {
            $namespace    = GlobalCache::getFileNamespace(GlobalCache::getFilePathForKey($funcKey) ?? '');
            $candidates[] = ($namespace === '' ? '' : $namespace . '\\') . $call->name->toString();
        }
        // PHP falls back to the global function
        $candidates[] = $call->name->toString();

        foreach ($candidates as $candidate) {
            if (function_exists($candidate) && (new \ReflectionFunction($candidate))->isInternal()) {
                // Any other definition is a polyfill, that does not get used
                return null;
            }
            $key = GlobalCache::findAstNodeKey($candidate);
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Find a method in a class, its traits and parents, or in whatever the class forwards to.
     *
     * @param array<string, true> $visited
     * @return array{key: string, class: string}|null
     */
    private function findMethod(string $class, string $method, array $visited = []): ?array
    {
        if (isset($visited[$class])) {
            return null;
        }
        $visited[$class] = true;

        $lineage = $this->getLineage($class);
        foreach ($lineage as $ancestor) {
            $key = GlobalCache::findAstNodeKey($ancestor . '::' . $method);
            if ($key !== null && !self::isNativeClass($ancestor)) {
                return ['key' => $key, 'class' => $class];
            }
        }

        foreach ($lineage as $ancestor) {
            $macro = self::MACROS[$ancestor . '::' . $method] ?? null;
            if ($macro !== null && GlobalCache::getAstNode($macro) !== null) {
                return ['key' => $macro, 'class' => $class];
            }
        }

        if ($method === '__construct') {
            return null;
        }

        $forwardTo = [];
        if (in_array(self::FACADE, $lineage, true)) {
            $accessor  = GlobalCache::getFacadeAccessor($class);
            $forwardTo = array_merge($accessor === null ? [] : [$accessor], GlobalCache::getClassReferences($class, 'see'));
        } elseif (in_array(self::MODEL, $lineage, true)) {
            foreach ($lineage as $ancestor) {
                $scope = GlobalCache::findAstNodeKey($ancestor . '::scope' . $method);
                if ($scope !== null) {
                    return ['key' => $scope, 'class' => self::ELOQUENT_BUILDER];
                }
            }
            $forwardTo = [self::ELOQUENT_BUILDER];
        }
        foreach ($forwardTo as $other) {
            $target = $this->findMethod($other, $method, $visited);
            if ($target !== null) {
                return $target;
            }
        }

        foreach ($lineage as $ancestor) {
            foreach (GlobalCache::getClassReferences($ancestor, 'mixin') as $mixin) {
                $target = $this->findMethod($mixin, $method, $visited);
                if ($target !== null) {
                    return ['key' => $target['key'], 'class' => $class];
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function getDescendants(string $class): array
    {
        if ($this->children === null) {
            $this->children = [];
            foreach (GlobalCache::getClassParents() as $child => $parent) {
                if ($parent !== null) {
                    $this->children[$parent][] = $child;
                }
            }
            foreach (GlobalCache::getInterfaceImplementations() as $interface => $classes) {
                $this->children[$interface] = array_merge($this->children[$interface] ?? [], array_values($classes));
            }
        }
        $descendants = [];
        $queue       = $this->children[$class] ?? [];
        while ($queue !== []) {
            $current = array_pop($queue);
            if (!isset($descendants[$current])) {
                $descendants[$current] = $current;
                $queue                 = array_merge($queue, $this->children[$current] ?? []);
            }
        }

        return array_values($descendants);
    }

    /**
     * Whether some descendant may have its own version of a method.
     */
    public function isOverridden(string $class, string $method): bool
    {
        foreach ($this->getDescendants($class) as $descendant) {
            foreach (array_merge([$descendant], GlobalCache::getTraitsForClass($descendant)) as $declaring) {
                if (GlobalCache::findAstNodeKey($declaring . '::' . $method) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The class itself, followed by everything it inherits code from, in order of precedence.
     *
     * @return list<string>
     */
    private function getLineage(string $class): array
    {
        $lineage    = [];
        $interfaces = [];
        for ($current = $class; $current !== null && $current !== '' && !in_array($current, $lineage, true); $current = GlobalCache::getClassParent($current)) {
            $lineage[] = $current;
            $traits    = GlobalCache::getTraitsForClass($current);
            while ($traits !== []) {
                $trait = array_shift($traits);
                if (!in_array($trait, $lineage, true)) {
                    $lineage[] = $trait;
                    $traits    = array_merge($traits, GlobalCache::getTraitsForClass($trait));
                }
            }
            $interfaces = array_merge($interfaces, GlobalCache::getInterfacesForClass($current));
        }
        while ($interfaces !== []) {
            $interface = array_shift($interfaces);
            if (!in_array($interface, $lineage, true)) {
                $lineage[]  = $interface;
                $interfaces = array_merge($interfaces, GlobalCache::getInterfacesForClass($interface));
            }
        }

        return $lineage;
    }

    /**
     * @param Node\Name|Expr|Node\Stmt\Class_ $class
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function classesOfNameOrExpr(Node $class, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        if ($class instanceof Node\Name) {
            $lower = $class->toLowerString();
            if ($this->scope !== null && $this->scope->funcKey === $funcKey && ($lower === 'self' || $lower === 'parent')) {
                $self  = $this->getSelf($funcKey, $this->scope->thisClass);
                $found = $lower === 'self' || $self === null ? $self : GlobalCache::getClassParent($self);

                return $found === null ? [] : [$found];
            }

            return $this->classesOfType($class, GlobalCache::getFilePathForKey($funcKey) ?? '', $this->getClassOfFunction($func, $funcKey));
        }
        if ($class instanceof Expr) {
            return $this->inferClasses($class, $funcKey, $func, $depth + 1);
        }
        if ($class->extends !== null) {
            return $this->classesOfType($class->extends, GlobalCache::getFilePathForKey($funcKey) ?? '', null);
        }

        return [];
    }

    /**
     * @return list<string> The classes that the value of the expression may be an instance of
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferClasses(Expr $expr, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        if ($expr instanceof Expr\New_) {
            return $this->classesOfNameOrExpr($expr->class, $funcKey, $func, $depth);
        }
        if ($expr instanceof Expr\Clone_ || $expr instanceof Expr\Assign) {
            return $this->inferClasses($expr->expr, $funcKey, $func, $depth + 1);
        }
        if ($expr instanceof Expr\Ternary) {
            return $this->inferAny([$expr->if ?? $expr->cond, $expr->else], $funcKey, $func, $depth);
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return $this->inferAny([$expr->left, $expr->right], $funcKey, $func, $depth);
        }
        if ($expr instanceof Expr\Match_) {
            return $this->inferAny(array_map(static fn(Node\MatchArm $arm): Expr => $arm->body, $expr->arms), $funcKey, $func, $depth);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->inferVariable($expr, $expr->name, $funcKey, $func, $depth);
        }
        if (($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) && $expr->name instanceof Node\Identifier) {
            $classes = [];
            foreach ($this->inferClasses($expr->var, $funcKey, $func, $depth + 1) as $class) {
                if ($expr->var instanceof Expr\Variable && $expr->var->name === 'this') {
                    $class = $this->getClassOfOwnProperty($class, $funcKey, $expr->name->toString());
                }
                $classes = array_merge($classes, $this->classesOfProperty($class, $expr->name->toString()));
            }

            return array_values(array_unique($classes));
        }
        if ($expr instanceof Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
            $classes = [];
            foreach ($this->classesOfNameOrExpr($expr->class, $funcKey, $func, $depth) as $class) {
                $classes = array_merge($classes, $this->classesOfProperty($class, $expr->name->toString()));
            }

            return array_values(array_unique($classes));
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier) {
            foreach ($this->classesOfNameOrExpr($expr->class, $funcKey, $func, $depth) as $class) {
                $enum = GlobalCache::getClassNode($class);
                foreach ($enum instanceof Node\Stmt\Enum_ ? $enum->stmts : [] as $stmt) {
                    if ($stmt instanceof Node\Stmt\EnumCase && $stmt->name->toString() === $expr->name->toString()) {
                        return [$class];
                    }
                }
            }

            return [];
        }
        if ($expr instanceof Expr\FuncCall || $expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\StaticCall) {
            return $this->inferReturn($expr, $funcKey, $func, $depth);
        }

        return [];
    }

    /**
     * @param Expr[] $exprs
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferAny(array $exprs, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        $classes = [];
        foreach ($exprs as $expr) {
            $classes = array_merge($classes, $this->inferClasses($expr, $funcKey, $func, $depth + 1));
        }

        return array_values(array_unique($classes));
    }

    /**
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferVariable(Expr\Variable $variable, string $name, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        $file    = GlobalCache::getFilePathForKey($funcKey) ?? '';
        $context = $this->getClassOfFunction($func, $funcKey);
        if ($name === 'this') {
            return $context === null ? [] : [$context];
        }

        $assigned = $this->astUtils->findPriorAssignment($name, $variable, $func);
        if ($assigned instanceof Expr) {
            /** @var mixed $assign */
            $assign = $assigned->getAttribute('parent');
            /** @var mixed $statement */
            $statement = $assign instanceof Node ? $assign->getAttribute('parent') : null;
            $doc       = $statement instanceof Node\Stmt\Expression ? $statement->getDocComment() : null;
            $classes   = $doc === null ? [] : $this->classesOfDocTag($doc->getText(), 'var', $file, $context);

            return $classes !== [] ? $classes : $this->inferClasses($assigned, $funcKey, $func, $depth + 1);
        }

        if ($this->scope !== null && $this->scope->funcKey === $funcKey && isset($this->facts[$name])) {
            $known = TypeFacts::getClasses($this->facts[$name]) ?? [];
            if ($known !== []) {
                return $known;
            }
        }

        // Parameters of the closures around the variable, and finally those of the function itself.
        $scope = $variable;
        while ($scope instanceof Node) {
            if ($scope instanceof Node\FunctionLike) {
                foreach ($scope->getParams() as $param) {
                    if (!$param->var instanceof Expr\Variable || $param->var->name !== $name) {
                        continue;
                    }
                    $classes = $param->type instanceof Node ? $this->classesOfType($param->type, $file, $context) : [];
                    $doc     = $scope->getDocComment();
                    if ($classes === [] && $doc !== null) {
                        $classes = $this->classesOfDocTag($doc->getText(), 'param', $file, $context, $name);
                    }

                    return $classes;
                }
                if ($scope === $func) {
                    break;
                }
            }
            if ($scope instanceof Node\Stmt\Catch_ && $scope->var instanceof Expr\Variable && $scope->var->name === $name) {
                // Handled by ThrowsGatherer
                return [];
            }
            /** @var mixed $scope */
            $scope = $scope->getAttribute('parent');
        }

        return [];
    }

    /**
     * @param Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferReturn(Expr $call, string $funcKey, Node\FunctionLike $func, int $depth): array
    {
        $fromContainer = $this->inferFromContainer($call, $funcKey, $func, $depth);
        if ($fromContainer !== null) {
            return [$fromContainer];
        }
        $model = $this->inferQueriedModel($call, $funcKey, $func, $depth);
        if ($model !== null) {
            return [$model];
        }

        $classes = [];
        foreach ($this->resolveCall($call, $funcKey, $func, $depth + 1) as $target) {
            $callee = GlobalCache::getAstNode($target['key']);
            if (!$callee instanceof Node\FunctionLike) {
                continue;
            }
            $file  = GlobalCache::getFilePathForKey($target['key']) ?? '';
            $type  = $callee->getReturnType();
            $doc   = $callee->getDocComment();
            $found = $type instanceof Node ? $this->classesOfType($type, $file, $target['class']) : [];
            if ($found === [] && $doc !== null) {
                $found = $this->classesOfDocTag($doc->getText(), 'return', $file, $target['class']);
            }
            if ($found === [] && !$type instanceof Node) {
                foreach ($this->nodeFinder->findInstanceOf($callee->getStmts() ?? [], Node\Stmt\Return_::class) as $return) {
                    if ($return->expr instanceof Expr\New_) {
                        $found = array_merge($found, $this->classesOfNameOrExpr($return->expr->class, $target['key'], $callee, $depth + 1));
                    }
                }
            }
            $classes = array_merge($classes, $found);
        }

        return array_values(array_unique($classes));
    }

    /**
     * `app(Foo::class)`, `resolve(Foo::class)`, `app()->make(Foo::class)`, and `App::make(Foo::class)`.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferFromContainer(Expr $call, string $funcKey, Node\FunctionLike $func, int $depth): ?string
    {
        if ($call instanceof Expr\FuncCall) {
            $function = $this->resolveFunctionName($call, $funcKey);
            if ($function === 'app' && $call->getRawArgs() === [] && GlobalCache::getClassNode(self::APPLICATION) !== null) {
                return self::APPLICATION;
            }
            if ($function !== 'app' && $function !== 'resolve') {
                return null;
            }
        } elseif (($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) && $call->name instanceof Node\Identifier) {
            if (!in_array($call->name->toLowerString(), ['make', 'makewith', 'get'], true)) {
                return null;
            }
            $receivers = $call instanceof Expr\StaticCall
                ? $this->classesOfNameOrExpr($call->class, $funcKey, $func, $depth)
                : $this->inferClasses($call->var, $funcKey, $func, $depth + 1);
            $isContainer = false;
            foreach ($receivers as $receiver) {
                $isContainer = $isContainer
                    || $receiver === 'Illuminate\\Support\\Facades\\App'
                    || in_array('Psr\\Container\\ContainerInterface', $this->getLineage($receiver), true);
            }
            if (!$isContainer) {
                return null;
            }
        } else {
            return null;
        }

        $argument = $call->getRawArgs()[0] ?? null;

        return $argument instanceof Node\Arg ? $this->classOfLiteral($argument->value, $funcKey, $func) : null;
    }

    /**
     * `User::where(…)->firstOrFail()` returns a User.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function inferQueriedModel(Expr $call, string $funcKey, Node\FunctionLike $func, int $depth): ?string
    {
        if ((!$call instanceof Expr\MethodCall && !$call instanceof Expr\StaticCall)
            || !$call->name instanceof Node\Identifier
            || !in_array($call->name->toLowerString(), self::MODEL_RETURNING, true)
        ) {
            return null;
        }
        $root = $call;
        while ($root instanceof Expr\MethodCall) {
            $root = $root->var;
        }
        if (!$root instanceof Expr\StaticCall) {
            return null;
        }
        foreach ($this->classesOfNameOrExpr($root->class, $funcKey, $func, $depth) as $class) {
            $target = in_array(self::MODEL, $this->getLineage($class), true)
                ? $this->findMethod($class, $call->name->toString())
                : null;
            if ($target !== null && $target['class'] === self::ELOQUENT_BUILDER) {
                return $class;
            }
        }

        return null;
    }

    /**
     * What `self` is: for methods of a trait that is the class that uses the trait.
     */
    private function getSelf(string $funcKey, ?string $thisClass): ?string
    {
        $declaring = strstr($funcKey, '::', true);
        if ($declaring === false) {
            return null;
        }
        if (!GlobalCache::getClassNode($declaring) instanceof Node\Stmt\Trait_) {
            return $declaring;
        }
        for ($class = $thisClass; $class !== null && $class !== ''; $class = GlobalCache::getClassParent($class)) {
            $traits = [$class];
            while ($traits !== []) {
                $trait = array_pop($traits);
                if ($trait === $declaring) {
                    return $class;
                }
                $traits = array_merge($traits, GlobalCache::getTraitsForClass($trait));
            }
        }

        return $declaring;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function classOfLiteral(Expr $expr, string $funcKey, Node\FunctionLike $func): ?string
    {
        if ($expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier
            && $expr->name->toLowerString() === 'class'
        ) {
            return $this->classesOfNameOrExpr($expr->class, $funcKey, $func, 0)[0] ?? null;
        }

        return null;
    }

    /**
     * Descendants can have a property by the same name, but a method uses the private one of its own class.
     */
    public function getClassOfOwnProperty(string $thisClass, string $funcKey, string $property): string
    {
        $self = $this->getSelf($funcKey, $thisClass);
        $node = $self === null || $self === $thisClass ? null : GlobalCache::getClassNode($self);
        if ($self === null || $node === null) {
            return $thisClass;
        }
        foreach ($node->getProperties() as $declaration) {
            foreach ($declaration->props as $item) {
                if ($declaration->isPrivate() && $item->name->toString() === $property) {
                    return $self;
                }
            }
        }
        $constructor = $node->getMethod('__construct');
        foreach ($constructor === null ? [] : $constructor->params as $param) {
            if (($param->flags & Modifiers::PRIVATE) !== 0 && $param->var instanceof Expr\Variable && $param->var->name === $property) {
                return $self;
            }
        }

        return $thisClass;
    }

    /**
     * @return list<string>
     */
    private function classesOfProperty(string $class, string $property): array
    {
        foreach ($this->getLineage($class) as $ancestor) {
            $node = GlobalCache::getClassNode($ancestor);
            if (!$node instanceof ClassLike) {
                continue;
            }
            $file = GlobalCache::getClassFilePath($ancestor);
            foreach ($node->getProperties() as $declaration) {
                foreach ($declaration->props as $item) {
                    if ($item->name->toString() !== $property) {
                        continue;
                    }
                    $doc     = $declaration->getDocComment();
                    $classes = $doc === null ? [] : $this->classesOfDocTag($doc->getText(), 'var', $file, $class);
                    if ($classes === [] && $declaration->type instanceof Node) {
                        $classes = $this->classesOfType($declaration->type, $file, $class);
                    }

                    return $classes;
                }
            }
            $constructor = $node->getMethod('__construct');
            foreach ($constructor === null ? [] : $constructor->params as $param) {
                if ($param->flags !== 0 && $param->type instanceof Node && $param->var instanceof Expr\Variable && $param->var->name === $property) {
                    return $this->classesOfType($param->type, $file, $class);
                }
            }
        }

        return [];
    }

    /**
     * @param string|null $context What `self`, `static` and `parent` relate to
     * @return list<string>
     */
    private function classesOfType(Node $type, string $file, ?string $context): array
    {
        if ($type instanceof Node\NullableType) {
            return $this->classesOfType($type->type, $file, $context);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $classes = [];
            foreach ($type->types as $part) {
                $classes = array_merge($classes, $this->classesOfType($part, $file, $context));
            }

            return array_values(array_unique($classes));
        }
        if (!$type instanceof Node\Name) {
            return [];
        }

        $lower = $type->toLowerString();
        if ($lower === 'self' || $lower === 'static') {
            return $context === null ? [] : [$context];
        }
        if ($lower === 'parent') {
            $parent = $context === null ? null : GlobalCache::getClassParent($context);

            return $parent === null ? [] : [$parent];
        }

        return $this->onlyExisting($this->astUtils->resolveNameNodeToFqcn($type, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file), false));
    }

    /**
     * @return list<string>
     */
    private function classesOfDocTag(string $doc, string $tag, string $file, ?string $context, ?string $variable = null): array
    {
        $pattern = '/@' . $tag . '\s+([^\s<(]+)(?:<[^\r\n]*>)?(\S*)' . ($variable === null ? '' : '\s+(?:\.\.\.)?\$' . preg_quote($variable, '/') . '\b') . '/';
        if (preg_match($pattern, $doc, $matches) !== 1) {
            return [];
        }

        $classes = [];
        foreach (explode('|', $matches[1] . $matches[2]) as $name) {
            $name = ltrim($name, '?');
            if (in_array($name, ['$this', 'static', 'self'], true)) {
                if ($context !== null) {
                    $classes[] = $context;
                }
            } elseif (preg_match('/^[\\\\\w]+$/', $name) === 1) {
                $fqcn    = $this->astUtils->resolveStringToFqcn($name, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file));
                $classes = array_merge($classes, $this->onlyExisting($fqcn));
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Drops names that are not a class; such as generic template types.
     *
     * @return list<string>
     */
    private function onlyExisting(string $fqcn): array
    {
        return GlobalCache::getClassNode($fqcn) !== null || class_exists($fqcn, false) || interface_exists($fqcn, false) ? [$fqcn] : [];
    }

    /**
     * Laravel's `throw_if($condition, $exception)` and `throw_unless()`.
     *
     * @param array<string, list<string>>|null $facts
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function getHelperThrows(Expr\FuncCall $call, Scope $scope, ?array $facts): array
    {
        $funcKey = $scope->funcKey;
        $func    = $scope->func;
        if (!in_array($this->resolveFunctionName($call, $funcKey), ['throw_if', 'throw_unless'], true)) {
            return [];
        }
        $argument = $call->getRawArgs()[1] ?? null;
        if (!$argument instanceof Node\Arg || $argument->value instanceof Node\Scalar\String_) {
            return ['RuntimeException'];
        }
        $literal = $this->within($scope, $facts, fn(): ?string => $this->classOfLiteral($argument->value, $funcKey, $func));

        return $literal !== null ? [$literal] : $this->getThrownClasses($argument->value, $scope, $facts);
    }

    private function isThrowable(string $class): bool
    {
        return $this->astUtils->isSubclassUsingCache($class, 'Throwable');
    }

    private function getClassOfFunction(Node\FunctionLike $func, string $funcKey): ?string
    {
        if ($this->scope !== null && $this->scope->funcKey === $funcKey) {
            return $this->scope->thisClass;
        }

        return $this->astUtils->getContextClassName($func, GlobalCache::getFileNamespace(GlobalCache::getFilePathForKey($funcKey) ?? ''));
    }
}
