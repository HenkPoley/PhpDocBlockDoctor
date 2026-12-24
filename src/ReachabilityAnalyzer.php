<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Finds the calls and throws in a function that may be executed, given what is known
 * about its arguments. Skips only what provably cannot happen, such as the code after
 * `if (is_array($x)) { return $x; }` when it is called with an array.
 */
final class ReachabilityAnalyzer
{
    /** Attribute of functions of which part of the body was dropped */
    public const IS_INCOMPLETE = 'isIncomplete';

    private const MAX_NESTING = 6;

    /** In place of the type of an argument that was not passed to an interface method */
    private const OMITTED = 'omitted';

    private TypeFacts $typeFacts;

    private NodeFinder $nodeFinder;

    private VariableUsage $variableUsage;

    private TypeInference $typeInference;

    /** @var array<string, array{0: list<string>|null, 1: bool}|null> By scope, null while in progress */
    private array $returnTypes = [];

    private int $nesting = 0;

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function __construct(CallResolver $callResolver, TypeFacts $typeFacts, AstUtils $astUtils, NodeFinder $nodeFinder)
    {
        $this->typeFacts     = $typeFacts;
        $this->nodeFinder    = $nodeFinder;
        $this->variableUsage = new VariableUsage($callResolver, $nodeFinder);
        $this->typeInference = new TypeInference(
            $callResolver,
            $typeFacts,
            $astUtils,
            $this->variableUsage,
            /** @param array<string, list<string>>|null $facts */
            fn(string $funcKey, Node\FunctionLike $callee, ?string $class, Expr $call, Scope $caller, ?array $facts): array
                => $this->inferReturnType(new Scope($funcKey, $callee, $class, $this->bindArguments($funcKey, $callee, $call, $caller, $facts)))
        );
    }

    /**
     * @return list<array{0: Expr, 1: array<string, list<string>>|null}> The calls and throws that may be executed, and
     *         the types of the variables there. Null within closures and such, that have variables of their own.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function analyze(Scope $scope): array
    {
        $stmts = $scope->func->getStmts() ?? [];
        if ($this->nodeFinder->findFirstInstanceOf($stmts, Node\Stmt\Goto_::class) !== null) {
            // Execution can continue about anywhere, so do not rule out anything
            /** @var list<Expr> $nodes */
            $nodes = $this->nodeFinder->find($stmts, static fn(Node $node): bool => $node instanceof Expr\Throw_ || $node instanceof Expr\CallLike);

            return array_map(static fn(Expr $node): array => [$node, null], $nodes);
        }

        return (new FunctionWalker($scope, $this->typeInference, $this->nodeFinder))->getReachable();
    }

    /**
     * Determine what is known about the parameters of a function, given a call to it.
     *
     * @param array<string, list<string>>|null $callerFacts
     * @return array<string, list<string>>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function bindArguments(string $funcKey, Node\FunctionLike $callee, ?Expr $call, ?Scope $caller, ?array $callerFacts): array
    {
        $arguments = $call instanceof Expr\CallLike ? self::getArguments($call, $funcKey) : null;
        $exception = null;
        if ($arguments === null && $call instanceof Expr\CallLike && $caller !== null && self::isMagic($funcKey)) {
            $passed = AstUtils::getArguments($call) ?? [];
            $last   = end($passed);
            if ($last !== false && !$last->unpack && $last->name === null) {
                [$type, $isCertain] = $this->typeInference->getArgumentType($caller, $last->value, $callerFacts);
                $exception          = $isCertain && $type !== null && count($type) === 1 && strncmp($type[0], 'class:', 6) === 0 ? substr($type[0], 6) : null;
            }
        }

        return $this->bind($funcKey, $callee, /** @param list<string>|null $default */ function (string $name, int $i, ?array $default) use ($arguments, $exception, $caller, $callerFacts): array {
            if ($exception !== null && $i === 1) {
                return [['array:' . $exception], true];
            }
            $value = $arguments[$name] ?? $arguments[$i] ?? null;
            if ($value !== null && $caller !== null) {
                return $this->typeInference->getArgumentType($caller, $value, $callerFacts);
            }

            return [$arguments === null ? null : $default, true];
        });
    }

    public static function isMagic(string $funcKey): bool
    {
        return preg_match('/::__call(static)?$/i', $funcKey) === 1;
    }

    /**
     * Pass what is known about the arguments of an interface method to one of its implementations.
     *
     * @return array<string, list<string>>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function passArguments(Scope $interface, string $funcKey, Node\FunctionLike $implementation): array
    {
        $parameters = $interface->func->getParams();

        return $this->bind($funcKey, $implementation, /** @param list<string>|null $default */ static function (string $_, int $i, ?array $default) use ($interface, $parameters): array {
            $parameter = $parameters[$i] ?? null;
            $type      = $parameter !== null && !$parameter->variadic && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)
                ? $interface->facts[$parameter->var->name] ?? null
                : null;

            if ($type === [self::OMITTED]) {
                return [$default, true];
            }

            return $type !== null && $type[0] === TypeFacts::ASSUMED ? [array_slice($type, 1), false] : [$type, true];
        });
    }

    /**
     * @param callable(string, int, list<string>|null): array{0: list<string>|null, 1: bool} $getArgument
     * @return array<string, list<string>>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function bind(string $funcKey, Node\FunctionLike $callee, callable $getArgument): array
    {
        $file      = GlobalCache::getFilePathForKey($funcKey) ?? '';
        $declaring = Scope::getDeclaringClass($funcKey);

        // What a default value refers to is relative to the called function
        $scope     = new Scope($funcKey, $callee, $declaring, []);

        $facts = [];
        foreach (array_values($callee->getParams()) as $i => $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name) || $param->byRef || !$this->isRelevant($funcKey, $callee, $param->var->name)) {
                continue;
            }
            $name = $param->var->name;
            if ($param->variadic) {
                $facts[$name] = ['array'];

                continue;
            }
            $default  = $param->default === null ? null : $this->typeInference->getType($scope, $param->default, null);
            $declared = $this->typeFacts->fromType($param->type, $file, $declaring, null);
            if ($declared !== null && $default === ['null']) {
                $declared = TypeFacts::union($declared, $default);
            }
            if ($callee->getStmts() === null && $param->default !== null) {
                // Implementations may have another default
                $default = [self::OMITTED];
            }
            [$argument, $isCertain] = $getArgument($name, $i, $default);
            if ($argument === [self::OMITTED]) {
                $facts[$name] = $argument;

                continue;
            }
            $type = $this->typeFacts->coerce($argument, $declared, $param->type);
            if ($type !== null) {
                $facts[$name] = $isCertain || $type === $declared ? $type : array_merge([TypeFacts::ASSUMED], $type);
            }
        }

        return $facts;
    }

    /**
     * @return array<int|string, Expr>|null Null when it is not certain which argument is for which parameter
     */
    private static function getArguments(Expr\CallLike $call, string $funcKey): ?array
    {
        $passed = AstUtils::getArguments($call);
        if ($passed === null) {
            return null;
        }
        if (!$call instanceof Expr\New_) {
            // Eloquent scopes and such have a different signature than how they are called
            $name     = $call instanceof Expr\FuncCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall ? $call->name : null;
            $called   = $name instanceof Node\Name ? $name->getLast() : ($name instanceof Node\Identifier ? $name->toString() : '');
            $declared = preg_split('/::|\\\\/', $funcKey);
            if ($declared === false || strcasecmp($called, $declared[count($declared) - 1]) !== 0) {
                return null;
            }
        }
        $arguments = [];
        foreach ($passed as $i => $argument) {
            if ($argument->unpack) {
                return null;
            }
            $arguments[$argument->name === null ? $i : $argument->name->toString()] = $argument->value;
        }

        return $arguments;
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return list<string>|null See TypeFacts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getType(Scope $scope, Expr $expr, ?array $facts): ?array
    {
        return $this->typeInference->getArgumentType($scope, $expr, $facts)[0];
    }

    /**
     * See TypeInference::getNamedExceptions()
     *
     * @param array<string, list<string>>|null $facts
     * @return array{0: list<string>, 1: bool}
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getNamedExceptions(Scope $scope, Expr\Variable $variable, ?array $facts): array
    {
        return $this->typeInference->getNamedExceptions($scope, $variable, $facts);
    }

    /**
     * Whether it can matter for the outcome what is known about a parameter.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function isRelevant(string $funcKey, Node\FunctionLike $func, string $parameter): bool
    {
        if ($func->getStmts() === null) {
            // To be passed to the implementations
            return true;
        }
        $variables = $this->variableUsage->get($funcKey, $func);

        return isset($variables['reads'][$parameter]) && ($variables['writes'][$parameter] ?? 1) > 0;
    }

    /**
     * The type that a function returns when called in a certain way, as follows from its code.
     *
     * @return array{0: list<string>|null, 1: bool} The type, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function inferReturnType(Scope $scope): array
    {
        ksort($scope->facts);
        $key = $scope->funcKey . '|' . ($scope->thisClass ?? '') . '|' . serialize($scope->facts);
        if (array_key_exists($key, $this->returnTypes)) {
            return $this->returnTypes[$key] ?? [null, true];
        }
        if ($this->nesting >= self::MAX_NESTING
            || $scope->func->getAttribute(self::IS_INCOMPLETE) === true
            || $this->nodeFinder->findFirst($scope->func->getStmts() ?? [], static fn(Node $node): bool => $node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom || $node instanceof Node\Stmt\Goto_) !== null
        ) {
            return [null, true];
        }

        $this->returnTypes[$key] = null;
        $this->nesting++;
        $result = (new FunctionWalker($scope, $this->typeInference, $this->nodeFinder))->getReturnType();
        $this->nesting--;

        return $this->returnTypes[$key] = $result;
    }
}
