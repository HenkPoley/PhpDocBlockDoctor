<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Finds the `catch` that a thrown variable got its exception from, possibly by way of other
 * variables: `catch (\Exception $e) { $last = $e; } throw $last;`
 */
final class CaughtExceptions
{
    /** Attribute of a `catch`, with the `throw`s elsewhere that may throw exactly what it caught */
    public const THROWN_BY = 'thrownBy';

    private NodeFinder $nodeFinder;

    public function __construct(NodeFinder $nodeFinder)
    {
        $this->nodeFinder = $nodeFinder;
    }

    /**
     * @return list<Node\Stmt\Catch_>
     *
     * @throws \LogicException
     */
    public function findCatches(Expr\Throw_ $throw): array
    {
        $func = self::getFunction($throw);
        if ($func === null) {
            return [];
        }

        $catches   = [];
        $seen      = [];
        $variables = self::getVariables($throw->expr);
        while ($variables !== []) {
            $variable = array_pop($variables);
            if (isset($seen[spl_object_id($variable)])) {
                continue;
            }
            $seen[spl_object_id($variable)] = true;

            $enclosing = self::getEnclosingCatch($variable, $func);
            foreach ($enclosing !== null ? [$enclosing] : $this->getReachingWrites($variable, $func) as $write) {
                if ($write instanceof Node\Stmt\Catch_) {
                    $catches[spl_object_id($write)] = $write;
                } else {
                    $variables = array_merge($variables, self::getVariables($write->expr));
                }
            }
        }

        return array_values($catches);
    }

    /**
     * @return list<Expr\Assign|Expr\AssignOp\Coalesce|Node\Stmt\Catch_>
     *
     * @throws \LogicException
     */
    private function getReachingWrites(Expr\Variable $variable, Node\FunctionLike $func): array
    {
        /** @var list<Expr\Assign|Expr\AssignOp\Coalesce|Node\Stmt\Catch_> $writes */
        $writes = $this->nodeFinder->find($func->getStmts() ?? [], static function (Node $node) use ($variable, $func): bool {
            if (!$node instanceof Expr\Assign && !$node instanceof Expr\AssignOp\Coalesce && !$node instanceof Node\Stmt\Catch_) {
                return false;
            }

            return $node->var instanceof Expr\Variable && $node->var->name === $variable->name
                && self::getFunction($node) === $func
                && !($node instanceof Node\Stmt\Catch_ && self::isLeaving($node));
        });
        $coalesces = array_filter($writes, static fn(Node $write): bool => $write instanceof Expr\AssignOp\Coalesce);
        $others    = array_filter($writes, static fn(Node $write): bool => !$write instanceof Expr\AssignOp\Coalesce);

        // `??=` may keep the value there was
        return array_merge(array_values($coalesces), VariableUsage::getReachingAssigns(array_values($others), $variable, $func)[0]);
    }

    /**
     * The variables that an expression may have the value of.
     *
     * @return list<Expr\Variable>
     */
    private static function getVariables(Expr $expr): array
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name) && $expr->name !== 'this' ? [$expr] : [];
        }
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return array_merge(self::getVariables($expr->left), self::getVariables($expr->right));
        }
        if ($expr instanceof Expr\Ternary) {
            return array_merge(self::getVariables($expr->if ?? $expr->cond), self::getVariables($expr->else));
        }

        return $expr instanceof Expr\Assign ? self::getVariables($expr->expr) : [];
    }

    private static function getEnclosingCatch(Expr\Variable $variable, Node\FunctionLike $func): ?Node\Stmt\Catch_
    {
        /** @var mixed $parent */
        $parent = $variable->getAttribute('parent');
        while ($parent instanceof Node && $parent !== $func) {
            if ($parent instanceof Node\Stmt\Catch_ && $parent->var instanceof Expr\Variable && $parent->var->name === $variable->name) {
                return $parent;
            }
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }

        return null;
    }

    /**
     * Whether the code after the `catch` is never reached from there.
     */
    private static function isLeaving(Node\Stmt\Catch_ $catch): bool
    {
        $last = $catch->stmts === [] ? null : $catch->stmts[count($catch->stmts) - 1];

        return $last instanceof Node\Stmt\Return_
            || ($last instanceof Node\Stmt\Expression && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));
    }

    private static function getFunction(Node $node): ?Node\FunctionLike
    {
        /** @var mixed $parent */
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node && !$parent instanceof Node\FunctionLike) {
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }

        return $parent instanceof Node\FunctionLike ? $parent : null;
    }
}
