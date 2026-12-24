<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Removes the parts of function bodies that cannot have any influence on which
 * exceptions are thrown. The syntax trees of everything in vendor/ do not fit in
 * a reasonable amount of memory otherwise.
 */
final class BodyPruner
{
    /** The name of a constant, that replaces any expression that does not matter */
    public const UNKNOWN = 'UNKNOWN_VALUE';

    private NodeFinder $nodeFinder;

    /** @var array<string, Expr> */
    private array $expressions;

    /** @var array<int, Node\Arg> By object id of the expression */
    private array $arguments = [];

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(NodeFinder $nodeFinder)
    {
        $this->nodeFinder = $nodeFinder;
        // Shared by everything that gets replaced. All that matters about these is the type.
        $this->expressions = [
            'unknown' => new Expr\ConstFetch(new Node\Name(self::UNKNOWN)),
            // Not `[]`, as it is of importance whether an array is empty
            'array'   => new Expr\Cast\Array_(new Expr\ConstFetch(new Node\Name(self::UNKNOWN))),
            'string'  => new Node\Scalar\String_(''),
            'text'    => new Node\Scalar\String_('text'),
            // Not a literal
            'composed' => new Expr\Cast\String_(new Expr\ConstFetch(new Node\Name(self::UNKNOWN))),
            'closure' => new Expr\Closure(),
        ];
        foreach ($this->expressions as $expression) {
            $this->arguments[spl_object_id($expression)] = new Node\Arg($expression);
        }
    }

    /**
     * @param Node\Stmt\ClassMethod|Node\Stmt\Function_ $function
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function prune(Node $function): void
    {
        $stmts = $function->stmts;
        if ($stmts !== null) {
            $function->setAttribute(VariableUsage::WRITTEN_VARIABLES, VariableUsage::findWrittenVariables($function, $this->nodeFinder));
            $function->stmts = $this->pruneStatements($stmts);
        }
    }

    /**
     * @param Node\Stmt[] $stmts
     * @return Node\Stmt[]
     */
    private function pruneStatements(array $stmts): array
    {
        $kept = [];
        foreach ($stmts as $stmt) {
            // Whatever follows a return is unreachable
            if ($this->pruneNode($stmt) || $stmt instanceof Node\Stmt\Return_) {
                $kept[] = $stmt;
            }
        }

        return $kept;
    }

    /**
     * @return bool Whether there is anything relevant in the node
     */
    private function pruneNode(Node $node): bool
    {
        $isRelevant = $node instanceof Expr\CallLike
            || $node instanceof Expr\Throw_
            || $node instanceof Expr\Assign
            || $node instanceof Expr\Instanceof_
            || $node instanceof Expr\ClassConstFetch
            || $node instanceof Node\Stmt\Goto_
            || $node instanceof Node\Stmt\Label
            || $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassLike;

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $child */
            $child = $node->$name;
            if ($child instanceof Node) {
                if ($this->pruneNode($child)) {
                    $isRelevant = true;
                } elseif ($child instanceof Expr && $this->isReplaceable($node, $name)) {
                    self::replace($node, $name, $this->simplify($child));
                }
            } elseif (is_array($child) && $child !== []) {
                if ($name === 'stmts' && !$node instanceof Node\Stmt\ClassLike) {
                    /** @var Node\Stmt[] $stmts */
                    $stmts       = $child;
                    $stmts       = $this->pruneStatements($stmts);
                    self::replace($node, $name, $stmts);
                    $isRelevant  = $isRelevant || $stmts !== [];

                    continue;
                }
                $items = [];
                /** @var mixed $item */
                foreach ($child as $item) {
                    /** @var mixed $replacement */
                    $replacement = $item;
                    if ($item instanceof Node && $this->pruneNode($item)) {
                        $isRelevant = true;
                    } elseif ($node instanceof Expr\Array_) {
                        continue;
                    } elseif ($item instanceof Node\Arg && $item->name === null && !$item->unpack) {
                        $replacement = $this->arguments[spl_object_id($item->value)] ?? $item;
                    }
                    /** @psalm-suppress MixedAssignment */
                    $items[] = $replacement;
                }
                if ($node instanceof Expr\Array_ && $items === []) {
                    $items[] = new Node\ArrayItem($this->expressions['unknown']);
                }
                self::replace($node, $name, $items);
            }
        }

        return $isRelevant;
    }

    /**
     * @param Node|array<mixed> $value
     * @psalm-suppress DynamicPropertyAssignment The names come from getSubNodeNames()
     */
    private static function replace(Node $node, string $name, $value): void
    {
        $node->$name = $value;
    }

    /**
     * Keep only what may be of use to determine the type, or the outcome of a condition.
     */
    private function simplify(Expr $expr): Expr
    {
        if (($expr instanceof Expr\Variable && is_string($expr->name))
            || $expr instanceof Node\Scalar\Int_
            || $expr instanceof Node\Scalar\Float_
            || $expr instanceof Expr\ConstFetch
            || $expr instanceof Expr\BinaryOp\Identical
            || $expr instanceof Expr\BinaryOp\NotIdentical
            || $expr instanceof Expr\BinaryOp\Equal
            || $expr instanceof Expr\BinaryOp\NotEqual
            || $expr instanceof Expr\BinaryOp\BooleanAnd
            || $expr instanceof Expr\BinaryOp\BooleanOr
            || $expr instanceof Expr\BinaryOp\LogicalAnd
            || $expr instanceof Expr\BinaryOp\LogicalOr
            || $expr instanceof Expr\BinaryOp\Coalesce
            || $expr instanceof Expr\BinaryOp\BitwiseOr
            || $expr instanceof Expr\BooleanNot
            || $expr instanceof Expr\Isset_
            || $expr instanceof Expr\Empty_
            || $expr instanceof Expr\Ternary
            || ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this')
        ) {
            return $expr;
        }
        $text = self::getLiteralText($expr);
        if ($text !== null) {
            return $this->expressions[$text !== '' && $text !== '0' ? 'text' : 'string'];
        }
        if ($expr instanceof Expr\Array_ && $expr->items === []) {
            return $expr;
        }
        if ($expr instanceof Expr\Array_ || $expr instanceof Expr\Cast\Array_) {
            return $this->expressions['array'];
        }
        if ($expr instanceof Node\Scalar\InterpolatedString || $expr instanceof Expr\BinaryOp\Concat || $expr instanceof Expr\Cast\String_) {
            return $this->expressions['composed'];
        }
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            return $this->expressions['closure'];
        }

        return $this->expressions['unknown'];
    }

    /**
     * Long texts are often split over several lines, that is still one literal text.
     */
    private static function getLiteralText(Expr $expr): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch && $expr->name->toString() === 'PHP_EOL') {
            return "\n";
        }
        if (!$expr instanceof Expr\BinaryOp\Concat) {
            return null;
        }
        $left  = self::getLiteralText($expr->left);
        $right = self::getLiteralText($expr->right);

        return $left === null || $right === null ? null : $left . $right;
    }

    private function isReplaceable(Node $node, string $name): bool
    {
        return $node instanceof Node\Arg
            || $name === 'cond' && !$node instanceof Expr\Ternary
            || $node instanceof Expr\BinaryOp && !$node instanceof Expr\BinaryOp\Coalesce;
    }
}
