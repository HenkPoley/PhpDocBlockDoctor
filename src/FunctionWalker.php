<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Goes through the code of one function, for one way of calling it, and collects what may be
 * executed and returned.
 *
 * What annotations say about types is only assumed to be correct. Code that checks these types
 * is there because they may be wrong. So with assumptions a `throw` is never ruled out, calls are.
 */
final class FunctionWalker
{
    private Scope $scope;

    private TypeInference $typeInference;

    private NodeFinder $nodeFinder;

    /** While looking at code that is assumed to be unreachable */
    private bool $onlyThrows = false;

    /** Whether an annotation was of influence on what got looked at */
    private bool $hasAssumed = false;

    /** @var list<list<string>|null> Types of what the function returns */
    private array $returns = [];

    /** @var list<array{0: Expr, 1: array<string, list<string>>|null}> */
    private array $reachable = [];

    public function __construct(Scope $scope, TypeInference $typeInference, NodeFinder $nodeFinder)
    {
        $this->scope         = $scope;
        $this->typeInference = $typeInference;
        $this->nodeFinder    = $nodeFinder;
    }

    /**
     * @return list<array{0: Expr, 1: array<string, list<string>>|null}> The calls and throws that may be executed, and
     *         the types of the variables there. Null within closures and such, that have variables of their own.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getReachable(): array
    {
        $this->walk($this->scope->func->getStmts() ?? [], $this->scope->facts);

        return $this->reachable;
    }

    /**
     * @return array{0: list<string>|null, 1: bool} The type, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getReturnType(): array
    {
        if (!$this->walk($this->scope->func->getStmts() ?? [], $this->scope->facts)) {
            $this->returns[] = ['null'];
        }

        // Anything that was assumed may have influenced which of the returns got looked at
        return [TypeFacts::union(...$this->returns), !$this->hasAssumed];
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, list<string>>|null $facts
     * @return bool Whether execution never gets past these statements
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function walk(array $stmts, ?array $facts): bool
    {
        $terminates = false;
        foreach ($stmts as $stmt) {
            if ($terminates) {
                break;
            }
            $terminates = $this->walkStatement($stmt, $facts);
        }

        return $terminates;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function walkUnlikely(array $stmts, ?array $facts): void
    {
        $onlyThrows       = $this->onlyThrows;
        $this->onlyThrows = true;
        $this->walk($stmts, $facts);
        $this->onlyThrows = $onlyThrows;
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function visitUnless(bool $isRuledOut, bool $isCertain, ?Node $node, ?array $facts): void
    {
        if ($isRuledOut && $isCertain) {
            return;
        }
        $onlyThrows       = $this->onlyThrows;
        $this->onlyThrows = $onlyThrows || $isRuledOut;
        $this->visit($node, $facts);
        $this->onlyThrows = $onlyThrows;
    }

    /**
     * @param array<string, list<string>>|null $facts Gets extended with what the statement tells about what follows
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function walkStatement(Node\Stmt $stmt, ?array &$facts): bool
    {
        if ($stmt instanceof Node\Stmt\Return_) {
            $this->visit($stmt->expr, $facts);
            // Unless it is in a closure
            if (!$this->onlyThrows && $facts !== null && !isset($facts['this'])) {
                [$type, $isCertain] = $stmt->expr === null ? [['null'], true] : $this->typeInference->getArgumentType($this->scope, $stmt->expr, $facts);
                $this->returns[]    = $type;
                $this->hasAssumed   = $this->hasAssumed || !$isCertain;
            }

            return true;
        }
        if ($stmt instanceof Node\Stmt\Foreach_) {
            $this->visit($stmt->expr, $facts);
            [$type, $isCertain] = $this->typeInference->getArgumentType($this->scope, $stmt->expr, $facts);
            if ($type !== ['empty-array']) {
                $this->walk($stmt->stmts, $facts);
            } elseif (!$isCertain) {
                $this->hasAssumed = true;
                $this->walkUnlikely($stmt->stmts, $facts);
            }

            return false;
        }
        if ($stmt instanceof Node\Stmt\Expression) {
            $this->visit($stmt->expr, $facts);

            return $stmt->expr instanceof Expr\Throw_ || $stmt->expr instanceof Expr\Exit_;
        }
        if ($stmt instanceof Node\Stmt\If_) {
            $terminates = true;
            $onlyThrows = $this->onlyThrows;
            $isDecided  = false;
            // When some branch continues after the `if`, then nothing is learned from the conditions
            $initial        = $facts;
            $mayFallThrough = false;
            foreach (array_merge([$stmt], $stmt->elseifs) as $branch) {
                $this->visit($branch->cond, $facts);
                [$outcome, $isCertain] = $this->decide($branch->cond, $facts);
                if ($outcome === false) {
                    if (!$isCertain) {
                        $this->walkUnlikely($branch->stmts, $facts);
                    }

                    continue;
                }
                $otherwise = $this->typeInference->narrow($this->scope, $branch->cond, false, $facts);
                $isTerminating = $this->walk($branch->stmts, $this->typeInference->narrow($this->scope, $branch->cond, true, $facts));
                $terminates    = $isDecided ? $terminates : $isTerminating && $terminates;
                if ($outcome === true) {
                    if ($isCertain) {
                        $this->onlyThrows = $onlyThrows;

                        return $terminates;
                    }
                    // The rest is assumed to be unreachable
                    $isDecided        = true;
                    $this->onlyThrows = true;
                }
                if ($isTerminating || $stmt->else !== null || count($stmt->elseifs) > 0) {
                    $mayFallThrough = $mayFallThrough || !$isTerminating;
                    $facts          = $otherwise;
                } else {
                    $mayFallThrough = true;
                }
            }
            $isTerminating    = $stmt->else !== null && $this->walk($stmt->else->stmts, $facts);
            $this->onlyThrows = $onlyThrows;
            if ($mayFallThrough) {
                $facts = $initial;
            }

            return $isDecided ? $terminates : $isTerminating && $terminates;
        }
        if ($stmt instanceof Node\Stmt\TryCatch) {
            $terminates = $this->walk($stmt->stmts, $facts);
            foreach ($stmt->catches as $catch) {
                $terminates = $this->walk($catch->stmts, $facts) && $terminates;
            }

            return ($stmt->finally !== null && $this->walk($stmt->finally->stmts, $facts)) || $terminates;
        }
        if ($stmt instanceof Node\Stmt\Block) {
            return $this->walk($stmt->stmts, $facts);
        }
        if ($stmt instanceof Node\Stmt\Function_ || $stmt instanceof Node\Stmt\ClassLike) {
            $facts = null;
        }
        // Loops, switches and such may not be executed at all, or be left early.
        $this->visitChildren($stmt, $facts);

        return false;
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function visitChildren(Node $node, ?array $facts): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $child */
            $child = $node->$name;
            if ($child instanceof Node) {
                $this->visit($child, $facts);
            } elseif (is_array($child) && $child !== []) {
                if ($name === 'stmts' && !$node instanceof Node\Stmt\ClassLike) {
                    /** @var array<Node\Stmt> $child */
                    $this->walk($child, $facts);

                    continue;
                }
                /** @var mixed $item */
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->visit($item, $facts);
                    }
                }
            }
        }
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function visit(?Node $node, ?array $facts): void
    {
        if ($node === null) {
            return;
        }
        if ($node instanceof Node\Stmt) {
            $this->walkStatement($node, $facts);

            return;
        }
        if ($node instanceof Expr\Ternary) {
            $this->visit($node->cond, $facts);
            [$outcome, $isCertain] = $this->decide($node->cond, $facts);
            $this->visitUnless($outcome === false, $isCertain, $node->if, $this->typeInference->narrow($this->scope, $node->cond, true, $facts));
            $this->visitUnless($outcome === true, $isCertain, $node->else, $this->typeInference->narrow($this->scope, $node->cond, false, $facts));

            return;
        }
        if ($node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\LogicalAnd
            || $node instanceof Expr\BinaryOp\BooleanOr || $node instanceof Expr\BinaryOp\LogicalOr
        ) {
            $this->visit($node->left, $facts);
            $isAnd = $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\LogicalAnd;
            [$outcome, $isCertain] = $this->decide($node->left, $facts);
            $this->visitUnless($outcome === !$isAnd, $isCertain, $node->right, $this->typeInference->narrow($this->scope, $node->left, $isAnd, $facts));

            return;
        }
        if ($node instanceof Expr\BinaryOp\Coalesce) {
            $this->visit($node->left, $facts);
            [$type, $isCertain] = $this->typeInference->getArgumentType($this->scope, $node->left, $facts);
            $this->hasAssumed   = $this->hasAssumed || !$isCertain;
            $this->visitUnless(TypeFacts::check('is_null', $type) === false, $isCertain, $node->right, $facts);

            return;
        }
        if ($node instanceof Expr\Match_) {
            $this->visitMatch($node, $facts);

            return;
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $this->visitChildren($node, $this->getCapturedFacts($node, $facts));

            return;
        }

        if ($node instanceof Expr\Throw_ || ($node instanceof Expr\CallLike && !$this->onlyThrows)) {
            $this->reachable[] = [$node, $facts];
        }
        $this->visitChildren($node, $facts);
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function visitMatch(Expr\Match_ $match, ?array $facts): void
    {
        $this->visit($match->cond, $facts);
        [$subject, $isSubjectCertain] = $this->typeInference->getArgumentType($this->scope, $match->cond, $facts);
        $onlyThrows = $this->onlyThrows;
        $default    = null;
        foreach ($match->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm;

                continue;
            }
            foreach ($arm->conds as $cond) {
                $this->visit($cond, $facts);
                if ($subject === ['true']) {
                    // Arms need to be exactly true, so being truthy is not sufficient
                    [$matches, $isCertain] = $this->decide($cond, $facts);
                    if ($matches === true && !TypeInference::isBoolean($cond)) {
                        $matches = null;
                    }
                } else {
                    [$type, $isCertain] = $this->typeInference->getArgumentType($this->scope, $cond, $facts);
                    $matches            = TypeFacts::isEqual($subject, $type, true);
                }
                $isCertain = $isCertain && $isSubjectCertain;
                $isNarrowing = $subject === ['true'] && TypeInference::isBoolean($cond);
                $this->visitUnless($matches === false, $isCertain, $arm->body, $isNarrowing ? $this->typeInference->narrow($this->scope, $cond, true, $facts) : $facts);
                if ($isNarrowing) {
                    $facts = $this->typeInference->narrow($this->scope, $cond, false, $facts);
                }
                if ($matches === true) {
                    if ($isCertain) {
                        $this->onlyThrows = $onlyThrows;

                        return;
                    }
                    $this->onlyThrows = true;
                }
            }
        }
        if ($default !== null) {
            $this->visit($default->body, $facts);
        }
        $this->onlyThrows = $onlyThrows;
    }

    /**
     * @param Expr\Closure|Expr\ArrowFunction $closure
     * @param array<string, list<string>>|null $facts
     * @return array<string, list<string>>|null
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getCapturedFacts(Expr $closure, ?array $facts): ?array
    {
        if ($facts === null) {
            return null;
        }
        /** @var list<Expr\Variable> $variables */
        $variables = $closure instanceof Expr\ArrowFunction
            ? $this->nodeFinder->findInstanceOf([$closure->expr], Expr\Variable::class)
            : array_map(static fn(Node\ClosureUse $use): Expr\Variable => $use->var, array_filter($closure->uses, static fn(Node\ClosureUse $use): bool => !$use->byRef));
        $captured = [];
        foreach ($variables as $variable) {
            $name = $variable->name;
            if (!is_string($name) || $name === 'this' || isset($captured[$name])) {
                continue;
            }
            [$type, $isCertain] = $this->typeInference->getArgumentType($this->scope, $variable, $facts);
            if ($type !== null) {
                $captured[$name] = $isCertain ? $type : array_merge([TypeFacts::ASSUMED], $type);
            }
        }
        foreach ($closure->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                unset($captured[$param->var->name]);
            }
        }
        // It may have variables of its own, by the same name
        foreach ($this->nodeFinder->findInstanceOf($closure->getStmts(), Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                unset($captured[$assign->var->name]);
            }
        }
        // Marks that other variables are not those of the function
        $captured['this'] = [];

        return $captured;
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return array{0: bool|null, 1: bool} The outcome, and whether that is certain
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function decide(Expr $condition, ?array $facts): array
    {
        [$outcome, $isCertain] = $this->typeInference->decide($this->scope, $condition, $facts);
        $this->hasAssumed      = $this->hasAssumed || ($outcome !== null && !$isCertain);

        return [$outcome, $isCertain];
    }
}
