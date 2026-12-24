<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Determines the types of expressions and the outcome of conditions, given what is known about
 * the variables. See TypeFacts for how types are described.
 */
final class TypeInference
{
    private const MAX_DEPTH = 10;

    /** Functions that return an empty array, when the first argument is one */
    private const KEEPS_EMPTY = [
        'array_diff', 'array_diff_key', 'array_filter', 'array_intersect', 'array_intersect_key', 'array_keys', 'array_reverse',
        'array_slice', 'array_unique', 'array_values',
    ];

    private CallResolver $callResolver;

    private TypeFacts $typeFacts;

    private AstUtils $astUtils;

    private VariableUsage $variableUsage;

    private NativeTypes $nativeTypes;

    /** @var callable(string, Node\FunctionLike, string|null, Expr, Scope, array<string, list<string>>|null): array{0: list<string>|null, 1: bool} */
    private $inferReturnType;

    /** Whether any annotation was used since this was last reset */
    private bool $isAssuming = false;

    /** @var array<string, true> To not go round in circles, keys are a scope and the name of a variable */
    private array $inProgress = [];

    /**
     * @param callable(string, Node\FunctionLike, string|null, Expr, Scope, array<string, list<string>>|null): array{0: list<string>|null, 1: bool} $inferReturnType
     *        Determines what a function returns by going through its code, and whether that is certain. Gets the
     *        function, the class of `$this`, the call to it, and the scope and types of the variables at the call.
     */
    public function __construct(CallResolver $callResolver, TypeFacts $typeFacts, AstUtils $astUtils, VariableUsage $variableUsage, callable $inferReturnType)
    {
        $this->callResolver    = $callResolver;
        $this->typeFacts       = $typeFacts;
        $this->astUtils        = $astUtils;
        $this->variableUsage   = $variableUsage;
        $this->nativeTypes     = new NativeTypes($typeFacts);
        $this->inferReturnType = $inferReturnType;
    }

    /**
     * Add to the facts what is learned about variables from the outcome of a condition.
     *
     * @param array<string, list<string>>|null $facts
     * @return array<string, list<string>>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function narrow(Scope $scope, Expr $condition, bool $outcome, ?array $facts): ?array
    {
        if ($facts === null) {
            return null;
        }
        if ($condition instanceof Expr\BooleanNot) {
            return $this->narrow($scope, $condition->expr, !$outcome, $facts);
        }
        if ($condition instanceof Expr\BinaryOp\BooleanAnd || $condition instanceof Expr\BinaryOp\LogicalAnd
            || $condition instanceof Expr\BinaryOp\BooleanOr || $condition instanceof Expr\BinaryOp\LogicalOr
        ) {
            $isAnd = $condition instanceof Expr\BinaryOp\BooleanAnd || $condition instanceof Expr\BinaryOp\LogicalAnd;

            // When `$a && $b` is false, or `$a || $b` is true, it can be either of these
            return $isAnd === $outcome
                ? $this->narrow($scope, $condition->right, $outcome, $this->narrow($scope, $condition->left, $outcome, $facts))
                : $facts;
        }

        $subject = $condition;
        $check   = static fn(string $type): ?bool => TypeFacts::isTruthy([$type]);
        $implied = null;
        if ($condition instanceof Expr\Instanceof_) {
            $class = $condition->class instanceof Node\Name && !$condition->class->isSpecialClassName() ? $this->resolveClass($scope, $condition->class) : null;
            if ($class === null) {
                return $facts;
            }
            $subject = $condition->expr;
            $check   = fn(string $type): ?bool => $this->typeFacts->isInstanceOf([$type], $class);
            $implied = $this->typeFacts->isKnownClass($class) ? ['obj:' . $class] : null;
        } elseif ($condition instanceof Expr\Isset_ && count($condition->vars) === 1) {
            $subject = $condition->vars[0];
            $check   = static fn(string $type): bool => $type !== 'null';
        } elseif ($condition instanceof Expr\Empty_) {
            $subject = $condition->expr;
            $outcome = !$outcome;
        } elseif ($condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\NotIdentical) {
            $outcome = $outcome === $condition instanceof Expr\BinaryOp\Identical;
            $isLeft  = $condition->left instanceof Expr\Variable;
            $subject = $isLeft ? $condition->left : $condition->right;
            [$other, $isCertain] = $this->getArgumentType($scope, $isLeft ? $condition->right : $condition->left, $facts);
            if ($other === null || !$isCertain) {
                return $facts;
            }
            $check   = static fn(string $type): ?bool => TypeFacts::isEqual([$type], $other, true);
            $implied = $other;
        } elseif ($condition instanceof Expr\FuncCall && $condition->name instanceof Node\Name) {
            $argument = AstUtils::getFirstArgument($condition);
            $function = $condition->name->toLowerString();
            $implied  = TypeFacts::getCheckedType($function);
            if ($argument === null || !TypeFacts::isCheck($function)) {
                return $facts;
            }
            $subject = $argument;
            $check   = static fn(string $type): ?bool => TypeFacts::check($function, [$type]);
        }
        if (!$subject instanceof Expr\Variable || !is_string($subject->name) || $subject->name === 'this') {
            return $facts;
        }
        $variables = $this->variableUsage->get($scope->funcKey, $scope->func);
        if (isset($variables['writes'][$subject->name]) || isset($variables['appends'][$subject->name]) || isset($variables['assigns'][$subject->name])) {
            return $facts;
        }

        $known     = $facts[$subject->name] ?? null;
        $isAssumed = $known !== null && $known[0] === TypeFacts::ASSUMED;
        if ($known === null) {
            if ($outcome && $implied !== null) {
                $facts[$subject->name] = $implied;
            }

            return $facts;
        }
        $left = array_values(array_filter(
            $isAssumed ? array_slice($known, 1) : $known,
            static fn(string $alternative): bool => $check($alternative) !== !$outcome
        ));
        if ($outcome && $implied !== null && count($left) === 1 && $check($left[0]) === null) {
            // `instanceof` is more specific than what was known, unless both apply
            $left = $this->typeFacts->intersect($left[0], $implied);
        }
        if ($left !== []) {
            $facts[$subject->name] = $isAssumed ? array_merge([TypeFacts::ASSUMED], $left) : $left;
        } elseif ($isAssumed) {
            // The annotation is apparently wrong
            unset($facts[$subject->name]);
        }

        return $facts;
    }

    private function resolveClass(Scope $scope, Node\Name $name): string
    {
        $file = GlobalCache::getFilePathForKey($scope->funcKey) ?? '';

        return $this->astUtils->resolveNameNodeToFqcn($name, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file), false);
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return array{0: bool|null, 1: bool} The outcome, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function decide(Scope $scope, Expr $condition, ?array $facts): array
    {
        $this->isAssuming = false;
        $outcome          = $this->evaluate($scope, $condition, $facts);

        return [$outcome, !$this->isAssuming];
    }

    /**
     * The type of an argument, for as far as known.
     *
     * @param array<string, list<string>>|null $facts
     * @return array{0: list<string>|null, 1: bool} The type, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getArgumentType(Scope $scope, Expr $expr, ?array $facts): array
    {
        $this->isAssuming = false;
        $type             = $this->getType($scope, $expr, $facts);

        return [$type, !$this->isAssuming];
    }

    public static function isBoolean(Expr $expr): bool
    {
        return $expr instanceof Expr\Instanceof_
            || $expr instanceof Expr\BooleanNot
            || $expr instanceof Expr\Isset_
            || $expr instanceof Expr\Empty_
            || ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && strncmp($expr->name->toLowerString(), 'is_', 3) === 0)
            || ($expr instanceof Expr\BinaryOp && !$expr instanceof Expr\BinaryOp\Coalesce)
            || ($expr instanceof Expr\ConstFetch && in_array($expr->name->toLowerString(), ['true', 'false'], true));
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function evaluate(Scope $scope, Expr $condition, ?array $facts, int $depth = 0): ?bool
    {
        if ($condition instanceof Expr\BooleanNot) {
            $outcome = $this->evaluate($scope, $condition->expr, $facts, $depth);

            return $outcome === null ? null : !$outcome;
        }
        if ($condition instanceof Expr\BinaryOp\BooleanAnd || $condition instanceof Expr\BinaryOp\LogicalAnd) {
            $left  = $this->evaluate($scope, $condition->left, $facts, $depth);
            $right = $this->evaluate($scope, $condition->right, $facts, $depth);

            return $left === false || $right === false ? false : ($left === true && $right === true ? true : null);
        }
        if ($condition instanceof Expr\BinaryOp\BooleanOr || $condition instanceof Expr\BinaryOp\LogicalOr) {
            $left  = $this->evaluate($scope, $condition->left, $facts, $depth);
            $right = $this->evaluate($scope, $condition->right, $facts, $depth);

            return $left === true || $right === true ? true : ($left === false && $right === false ? false : null);
        }
        if ($condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\Equal
            || $condition instanceof Expr\BinaryOp\NotIdentical || $condition instanceof Expr\BinaryOp\NotEqual
        ) {
            $isStrict = $condition instanceof Expr\BinaryOp\Identical || $condition instanceof Expr\BinaryOp\NotIdentical;
            $isNot    = $condition instanceof Expr\BinaryOp\NotIdentical || $condition instanceof Expr\BinaryOp\NotEqual;
            $outcome  = TypeFacts::isEqual($this->getType($scope, $condition->left, $facts, $depth + 1), $this->getType($scope, $condition->right, $facts, $depth + 1), $isStrict);

            return $outcome === null ? null : $outcome !== $isNot;
        }
        if ($condition instanceof Expr\Instanceof_) {
            $class = $condition->class;
            if (!$class instanceof Node\Name || in_array($class->toLowerString(), ['self', 'static', 'parent'], true)) {
                return null;
            }

            return $this->typeFacts->isInstanceOf($this->getType($scope, $condition->expr, $facts, $depth + 1), $this->resolveClass($scope, $class));
        }
        if ($condition instanceof Expr\Isset_ && count($condition->vars) === 1 && $condition->vars[0] instanceof Expr\Variable) {
            $outcome = TypeFacts::check('is_null', $this->getType($scope, $condition->vars[0], $facts, $depth + 1));

            return $outcome === null ? null : !$outcome;
        }
        if ($condition instanceof Expr\Empty_) {
            $outcome = TypeFacts::isTruthy($this->getType($scope, $condition->expr, $facts, $depth + 1));

            return $outcome === null ? null : !$outcome;
        }
        if ($condition instanceof Expr\FuncCall && $condition->name instanceof Node\Name) {
            $argument = AstUtils::getFirstArgument($condition);
            $outcome  = $argument === null
                ? null
                : TypeFacts::check($condition->name->toLowerString(), $this->getType($scope, $argument, $facts, $depth + 1));
            $outcome ??= $this->evaluateClassName($scope, $condition, $facts, $depth);
            if ($outcome !== null) {
                return $outcome;
            }
        }

        return TypeFacts::isTruthy($this->getType($scope, $condition, $facts, $depth + 1));
    }

    /**
     * Whether it is the name of an existing exception, for as far as that is what is checked.
     *
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function evaluateClassName(Scope $scope, Expr\FuncCall $check, ?array $facts, int $depth): ?bool
    {
        $function  = $check->name instanceof Node\Name ? $check->name->toLowerString() : '';
        $arguments = AstUtils::getArguments($check);
        if (!in_array($function, ['class_exists', 'is_subclass_of', 'is_a'], true) || !isset($arguments[0]) || $arguments[0]->unpack) {
            return null;
        }
        $name = $this->getType($scope, $arguments[0]->value, $facts, $depth + 1);
        if ($function === 'class_exists') {
            return $name !== null && array_filter($name, static fn(string $type): bool => strncmp($type, 'class:', 6) !== 0) === [] ? true : null;
        }
        if (!isset($arguments[1]) || ($function === 'is_a' && !isset($arguments[2]))) {
            return null;
        }

        return $this->typeFacts->isNameOfDescendant($name, $this->getType($scope, $arguments[1]->value, $facts, $depth + 1), $function === 'is_a');
    }

    /**
     * The exceptions that a variable has the name of, as for `throw new $exception()`.
     *
     * @param array<string, list<string>>|null $facts
     * @return array{0: list<string>, 1: bool} And whether these are all of them
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getNamedExceptions(Scope $scope, Expr\Variable $variable, ?array $facts): array
    {
        $name = $variable->name;
        if ($facts === null || isset($facts['this']) || !is_string($name)) {
            return [[], false];
        }
        $variables = $this->variableUsage->get($scope->funcKey, $scope->func);
        $assigns   = $variables['assigns'][$name] ?? [];
        $types     = [];
        if ($assigns === [] || isset($variables['writes'][$name])) {
            $types[] = $this->getType($scope, $variable, $facts);
        } else {
            [$assigns, $isReplaced] = $this->variableUsage->getReachingAssigns($assigns, $variable, $scope->func);
            if (!$isReplaced) {
                $types[] = $facts[$name] ?? null;
            }
            foreach ($assigns as $assign) {
                $outcome = $this->isExecuted($scope, $assign, $facts);
                if ($outcome === false) {
                    continue;
                }
                if ($outcome === true) {
                    $types = [];
                }
                $types[] = $this->getType($scope, $assign->expr, $facts);
            }
        }

        $exceptions = [];
        $isComplete = $types !== [];
        foreach ($types as $type) {
            foreach ($type ?? [''] as $alternative) {
                if (strncmp($alternative, 'class:', 6) === 0) {
                    $exceptions[] = substr($alternative, 6);
                } elseif ($alternative !== TypeFacts::ASSUMED) {
                    $isComplete = false;
                }
            }
        }

        return [array_values(array_unique($exceptions)), $isComplete];
    }

    /**
     * Whether an assignment certainly is, or is not, executed.
     *
     * @param array<string, list<string>> $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function isExecuted(Scope $scope, Expr\Assign $assign, array $facts): ?bool
    {
        /** @var mixed $statement */
        $statement = $assign->getAttribute('parent');
        /** @var mixed $if */
        $if = $statement instanceof Node\Stmt\Expression ? $statement->getAttribute('parent') : null;
        if ($if === $scope->func) {
            return true;
        }
        if (!$if instanceof Node\Stmt\If_ || $if->getAttribute('parent') !== $scope->func || !in_array($statement, $if->stmts, true)) {
            return null;
        }
        [$outcome, $isCertain] = $this->decide($scope, $if->cond, $facts);

        return $isCertain ? $outcome : null;
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getType(Scope $scope, Expr $expr, ?array $facts, int $depth = 0): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        if ($expr instanceof Expr\Array_) {
            return [$expr->items === [] ? 'empty-array' : 'array'];
        }
        if ($expr instanceof Expr\Cast\Array_) {
            return $this->getType($scope, $expr->expr, $facts, $depth + 1) === ['empty-array'] ? ['empty-array'] : ['array'];
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return ['int:' . $expr->value];
        }
        if ($expr instanceof Node\Scalar\String_) {
            return [$expr->value !== '' && $expr->value !== '0' ? 'truthy-string' : 'string'];
        }
        if ($expr instanceof Node\Scalar\InterpolatedString || $expr instanceof Expr\BinaryOp\Concat || $expr instanceof Expr\Cast\String_) {
            return ['string'];
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return ['float'];
        }
        if ($expr instanceof Expr\ConstFetch) {
            $name = $expr->name->toLowerString();

            if (in_array($name, ['null', 'true', 'false'], true)) {
                return [$name];
            }
        }
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction || ($expr instanceof Expr\CallLike && AstUtils::getArguments($expr) === null)) {
            return ['new:Closure'];
        }
        if ($expr instanceof Expr\Instanceof_ || $expr instanceof Expr\BooleanNot || $expr instanceof Expr\Isset_ || $expr instanceof Expr\Empty_
            || $expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\NotIdentical || $expr instanceof Expr\BinaryOp\Equal || $expr instanceof Expr\BinaryOp\NotEqual
        ) {
            $outcome = $this->evaluate($scope, $expr, $facts, $depth + 1);

            return $outcome === null ? ['false', 'true'] : [$outcome ? 'true' : 'false'];
        }
        if ($expr instanceof Expr\Assign) {
            return $this->getType($scope, $expr->expr, $facts, $depth + 1);
        }
        if ($expr instanceof Expr\Ternary) {
            $outcome = $this->evaluate($scope, $expr->cond, $facts, $depth + 1);
            if ($outcome === false) {
                return $this->getType($scope, $expr->else, $facts, $depth + 1);
            }
            $if = $this->getType($scope, $expr->if ?? $expr->cond, $expr->if === null ? $facts : $this->narrowSafely($scope, $expr->cond, true, $facts), $depth + 1);

            return $outcome === true ? $if : TypeFacts::union($if, $this->getType($scope, $expr->else, $this->narrowSafely($scope, $expr->cond, false, $facts), $depth + 1));
        }
        if ($expr instanceof Expr\Match_) {
            return $this->getMatchType($scope, $expr, $facts, $depth);
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $left = $this->getType($scope, $expr->left, $facts, $depth + 1);
            if ($left === null) {
                return null;
            }
            if (!in_array('null', $left, true)) {
                return $left;
            }
            $left  = array_values(array_diff($left, ['null']));
            $right = $this->getType($scope, $expr->right, $facts, $depth + 1);

            return $left === [] ? $right : TypeFacts::union($left, $right);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->getVariableType($scope, $expr->name, $expr, $facts, $depth);
        }
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            $class = $this->callResolver->getClassOfName($expr->class, $scope);

            return $class === null ? null : [($expr->class->toLowerString() === 'static' ? 'obj:' : 'new:') . $class];
        }
        if ($expr instanceof Expr\ClassConstFetch) {
            if ($expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class') {
                // Of other classes the name is of no use
                $class = $expr->class instanceof Node\Name && !$expr->class->isSpecialClassName() ? $this->resolveClass($scope, $expr->class) : null;

                return [$class !== null && $this->astUtils->isSubclassUsingCache($class, 'Throwable') ? 'class:' . $class : 'truthy-string'];
            }
        }
        if ($expr instanceof Expr\ConstFetch || $expr instanceof Expr\ClassConstFetch || $expr instanceof Expr\BinaryOp\BitwiseOr) {
            $integer = $this->getInteger($scope, $expr);

            return $integer === null ? null : ['int:' . $integer];
        }
        if ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->name instanceof Node\Identifier && $scope->thisClass !== null) {
            [$type, $isCertain] = $this->callResolver->getPropertyType(
                $this->callResolver->getClassOfOwnProperty($scope->thisClass, $scope->funcKey, $expr->name->toString()),
                $expr->name->toString(),
                $this->typeFacts
            );
            $this->isAssuming   = $this->isAssuming || !$isCertain;

            return $type;
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && TypeFacts::isCheck($expr->name->toLowerString())) {
            $argument = AstUtils::getFirstArgument($expr);
            $outcome  = $argument === null ? null : TypeFacts::check($expr->name->toLowerString(), $this->getType($scope, $argument, $facts, $depth + 1));

            return $outcome === null ? ['false', 'true'] : [$outcome ? 'true' : 'false'];
        }
        if ($expr instanceof Expr\FuncCall || $expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) {
            return $this->getReturnType($scope, $expr, $facts, $depth);
        }

        return null;
    }

    /**
     * Value of a constant or a combination of these, when it is certain. Of the constants of PHP that are only
     * the options for the JSON functions, as others may depend on the version and the platform.
     */
    private function getInteger(Scope $scope, Expr $expr, int $depth = 0): ?int
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch) {
            $name = $expr->name->getLast();
            /** @var mixed $value */
            $value = strncmp($name, 'JSON_', 5) === 0 ? get_defined_constants()[$name] ?? null : null;

            return is_int($value) ? $value : null;
        }
        if ($expr instanceof Expr\BinaryOp\BitwiseOr) {
            $left  = $this->getInteger($scope, $expr->left, $depth + 1);
            $right = $this->getInteger($scope, $expr->right, $depth + 1);

            return $left === null || $right === null ? null : $left | $right;
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->class->toLowerString() !== 'static' && $expr->name instanceof Node\Identifier) {
            $class = $this->callResolver->getClassOfName($expr->class, $scope);
            $value = $class === null ? null : $this->callResolver->getConstant($class, $expr->name->toString());

            return $value === null ? null : $this->getInteger($scope, $value, $depth + 1);
        }

        return null;
    }

    /**
     * As narrow(), without affecting whether anything is assumed.
     *
     * @param array<string, list<string>>|null $facts
     * @return array<string, list<string>>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function narrowSafely(Scope $scope, Expr $condition, bool $outcome, ?array $facts): ?array
    {
        $isAssuming       = $this->isAssuming;
        $facts            = $this->narrow($scope, $condition, $outcome, $facts);
        $this->isAssuming = $isAssuming;

        return $facts;
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getMatchType(Scope $scope, Expr\Match_ $match, ?array $facts, int $depth): ?array
    {
        $isTrue  = $match->cond instanceof Expr\ConstFetch && $match->cond->name->toLowerString() === 'true';
        $types   = [];
        $default = null;
        foreach ($match->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm->body;

                continue;
            }
            $armFacts = $facts;
            $outcome  = null;
            $cond     = count($arm->conds) === 1 ? current($arm->conds) : false;
            if ($isTrue && $cond !== false && self::isBoolean($cond)) {
                $outcome  = $this->evaluate($scope, $cond, $facts, $depth + 1);
                $armFacts = $this->narrowSafely($scope, $cond, true, $facts);
                $facts    = $this->narrowSafely($scope, $cond, false, $facts);
            }
            if ($outcome !== false && !$arm->body instanceof Expr\Throw_) {
                $types[] = $this->getType($scope, $arm->body, $armFacts, $depth + 1);
            }
            if ($outcome === true) {
                return TypeFacts::union(...$types);
            }
        }
        if ($default !== null && !$default instanceof Expr\Throw_) {
            $types[] = $this->getType($scope, $default, $facts, $depth + 1);
        }

        return TypeFacts::union(...$types);
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getVariableType(Scope $scope, string $name, Expr\Variable $variable, ?array $facts, int $depth): ?array
    {
        if ($name === 'this') {
            return $scope->thisClass === null ? null : ['obj:' . $scope->thisClass];
        }
        if ($facts === null) {
            return null;
        }
        $inProgress = spl_object_id($scope) . $name;
        $variables  = $this->variableUsage->get($scope->funcKey, $scope->func);
        $assigns    = isset($facts['this']) ? [] : $variables['assigns'][$name] ?? [];
        $known     = $facts[$name] ?? null;
        if ($known !== null && $known[0] === TypeFacts::ASSUMED) {
            $this->isAssuming = true;
            $known            = array_slice($known, 1);
        }
        $isWritten = isset($variables['writes'][$name]) && ($variable->getStartFilePos() < 0 || $variable->getStartFilePos() > $variables['writes'][$name]);
        if ($assigns === [] || $isWritten || isset($this->inProgress[$inProgress])) {
            if ($assigns !== [] || $isWritten) {
                return null;
            }

            return $known !== null && isset($variables['appends'][$name]) && array_intersect($known, ['null', 'false', 'empty-array']) !== []
                ? TypeFacts::union($known, ['array'])
                : $known;
        }

        [$assigns, $isReplaced] = $this->variableUsage->getReachingAssigns($assigns, $variable, $scope->func);

        $types = [];
        if (!$isReplaced) {
            $types[] = in_array($name, $this->getParameterNames($scope), true) ? $known : ['null'];
        }
        $this->inProgress[$inProgress] = true;
        foreach ($assigns as $assign) {
            $type    = $this->getType($scope, $assign->expr, $facts, $depth + 1);
            $types[] = $type;
            if ($type === null) {
                break;
            }
        }
        unset($this->inProgress[$inProgress]);
        $type = TypeFacts::union(...$types);
        if ($type !== null && isset($variables['appends'][$name]) && array_intersect($type, ['null', 'false', 'empty-array']) !== []) {
            // Turns into a filled array when an element is added
            $type = TypeFacts::union($type, ['array']);
        }

        return $type;
    }

    /**
     * @return list<string>
     */
    private function getParameterNames(Scope $scope): array
    {
        $names = [];
        foreach ($scope->func->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $names[] = $param->var->name;
            }
        }

        return $names;
    }

    /**
     * @param Expr\FuncCall|Expr\MethodCall|Expr\StaticCall $call
     * @param array<string, list<string>>|null $facts
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getReturnType(Scope $scope, Expr $call, ?array $facts, int $depth): ?array
    {
        $targets = $this->callResolver->getTargets($call, $scope, $facts);
        if ($targets === [] && $call instanceof Expr\MethodCall) {
            return $call->name instanceof Node\Identifier ? $this->getUnresolvedReturnType($this->getType($scope, $call->var, $facts, $depth + 1), $call->name->toString()) : null;
        }
        if ($targets === [] && $call instanceof Expr\FuncCall && $call->name instanceof Node\Name) {
            $argument = AstUtils::getFirstArgument($call);
            $function = $call->name->toLowerString();
            if ($function === 'end' && $argument instanceof Expr\Variable && is_string($argument->name)
                && !isset($this->variableUsage->get($scope->funcKey, $scope->func)['appends'][$argument->name])
            ) {
                $type = $this->getType($scope, $argument, $facts, $depth + 1);

                return $type !== null && count($type) === 1 && strncmp($type[0], 'array:', 6) === 0 ? ['class:' . substr($type[0], 6)] : null;
            }
            if ($argument !== null && ($function === 'count' || in_array($function, self::KEEPS_EMPTY, true))
                && $this->getType($scope, $argument, $facts, $depth + 1) === ['empty-array']
            ) {
                return [$function === 'count' ? 'int:0' : 'empty-array'];
            }
        }
        if ($targets === []) {
            return $call instanceof Expr\FuncCall && $call->name instanceof Node\Name ? $this->nativeTypes->getFunctionType($call->name->toString()) : null;
        }
        $isAssuming = $this->isAssuming;
        $types      = [];
        foreach ($targets as $target) {
            $callee = GlobalCache::getAstNode($target['key']);
            if ($callee === null || $callee->returnsByRef()) {
                return null;
            }
            $file   = GlobalCache::getFilePathForKey($target['key']) ?? '';
            $native = $this->typeFacts->fromType($callee->getReturnType(), $file, Scope::getDeclaringClass($target['key']), $target['class']);
            [$type, $isCertain] = $this->getInferredReturnType($scope, $call, $target['key'], $callee, $target['class'], $facts);
            $type = $this->typeFacts->coerce($type, $native, $callee->getReturnType());
            if ($type === $native) {
                $isCertain = true;
            }
            $doc = $callee->getDocComment();
            if ($type === null && $doc !== null) {
                $type      = $this->typeFacts->fromTag('return', $doc->getText(), $file, $target['class']);
                $isCertain = false;
            }
            $isAssuming = $isAssuming || !$isCertain;
            $types[]    = $type;
        }
        $this->isAssuming = $isAssuming;

        return TypeFacts::union(...$types);
    }

    /**
     * @param Expr\FuncCall|Expr\MethodCall|Expr\StaticCall $call
     * @param array<string, list<string>>|null $facts
     * @return array{0: list<string>|null, 1: bool} The type, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function getInferredReturnType(Scope $scope, Expr $call, string $funcKey, Node\FunctionLike $callee, ?string $class, ?array $facts): array
    {
        if ($callee->getStmts() === null) {
            return [null, true];
        }
        $isCertain = true;
        if (!$call instanceof Expr\FuncCall && $callee instanceof Node\Stmt\ClassMethod) {
            // Which method gets called depends on what the object really is
            if ($class === null || (!$callee->isPrivate() && !$callee->isFinal() && $this->callResolver->isOverridden($class, $callee->name->toString()))) {
                return [null, true];
            }
            $isCertain = $call instanceof Expr\StaticCall
                ? $call->class instanceof Node\Name
                : $call->var instanceof Expr\New_ || ($call->var instanceof Expr\Variable && $call->var->name === 'this');
        }
        [$type, $isInferredCertain] = ($this->inferReturnType)($funcKey, $callee, $class ?? Scope::getDeclaringClass($funcKey), $call, $scope, $facts);

        return [$type, $isCertain && $isInferredCertain];
    }

    /**
     * @param list<string>|null $receiver
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function getUnresolvedReturnType(?array $receiver, string $method): ?array
    {
        $types = [];
        foreach (TypeFacts::getClasses($receiver) ?? [] as $class) {
            if (GlobalCache::getClassNode($class) !== null) {
                $types[]          = $this->callResolver->getMagicReturnType($class, $method, $this->typeFacts);
                $this->isAssuming = true;

                continue;
            }
            $types[] = $this->nativeTypes->getMethodType($class, $method);
        }

        return TypeFacts::union(...$types);
    }
}
