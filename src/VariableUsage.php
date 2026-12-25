<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Tells which variables of a function are read and changed, and where.
 */
final class VariableUsage
{
    /** Attribute of functions, see findWrittenVariables() */
    public const WRITTEN_VARIABLES = 'writtenVariables';

    private CallResolver $callResolver;

    private NodeFinder $nodeFinder;

    /** @var array<string, array<int|string, true>>|null */
    private ?array $referenceParameters = null;

    /** @var array<string, array{assigns: array<string, list<Expr\Assign>>, writes: array<string, int>, appends: array<string, true>, reads: array<string, true>}> */
    private array $variables = [];

    public function __construct(CallResolver $callResolver, NodeFinder $nodeFinder)
    {
        $this->callResolver = $callResolver;
        $this->nodeFinder   = $nodeFinder;
    }

    /**
     * How each of the variables in a function is used.
     *
     * @return array{assigns: array<string, list<Expr\Assign>>, writes: array<string, int>, appends: array<string, true>, reads: array<string, true>}
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public function get(string $funcKey, Node\FunctionLike $func): array
    {
        if (isset($this->variables[$funcKey])) {
            return $this->variables[$funcKey];
        }

        // Collected before the body got pruned, if it was
        /** @var array<string, int> $writes */
        $writes  = $func->getAttribute(self::WRITTEN_VARIABLES) ?? self::findWrittenVariables($func, $this->nodeFinder);
        $assigns = [];
        $reads   = [];
        foreach ($this->nodeFinder->find($func->getStmts() ?? [], static fn(): bool => true) as $node) {
            if ($node instanceof Expr\Variable) {
                if (is_string($node->name)) {
                    $reads[$node->name] = true;
                }
            } elseif ($node instanceof Expr\Assign) {
                if ($node->var instanceof Expr\Variable && is_string($node->var->name)) {
                    $assigns[$node->var->name][] = $node;
                }
            } elseif ($node instanceof Expr\CallLike) {
                $writes = self::addWrites($writes, $node, $this->getReferencedArguments($node, new Scope($funcKey, $func, Scope::getDeclaringClass($funcKey), [])));
            }
        }
        if (isset($writes['*'])) {
            $writes = array_fill_keys(array_merge(array_keys($reads), array_keys($assigns)), 0) + $writes;
        }

        $appends = [];
        foreach (array_keys($writes) as $name) {
            if (strncmp((string) $name, '[]', 2) === 0) {
                $appends[substr((string) $name, 2)] = true;
            }
        }

        return $this->variables[$funcKey] = ['assigns' => $assigns, 'writes' => $writes, 'appends' => $appends, 'reads' => $reads];
    }

    /**
     * The assignments that may have determined the value of a variable.
     *
     * @template T of Node
     * @param list<T> $assigns
     * @return array{0: list<T>, 1: bool} And whether these certainly replaced the initial value
     */
    public static function getReachingAssigns(array $assigns, Expr\Variable $variable, Node\FunctionLike $func): array
    {
        $position = $variable->getStartFilePos();
        if ($position < 0) {
            return [$assigns, false];
        }
        $reaching   = [];
        $isReplaced = false;
        foreach ($assigns as $assign) {
            /** @var mixed $statement */
            $statement = $assign->getAttribute('parent');
            $isDirect  = $statement instanceof Node\Stmt\Expression && $statement->getAttribute('parent') === $func;
            if ($assign->getEndFilePos() >= $position && ($isDirect || !self::isInLoop($assign, $func))) {
                // Happens later
                continue;
            }
            if ($isDirect) {
                $reaching   = [];
                $isReplaced = true;
            }
            $reaching[] = $assign;
        }

        return [$reaching, $isReplaced];
    }

    private static function isInLoop(Node $node, Node\FunctionLike $func): bool
    {
        /** @var mixed $parent */
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node && $parent !== $func) {
            if ($parent instanceof Node\Stmt\Foreach_ || $parent instanceof Node\Stmt\For_ || $parent instanceof Node\Stmt\While_ || $parent instanceof Node\Stmt\Do_
                || $parent instanceof Node\FunctionLike
            ) {
                return true;
            }
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }

        return false;
    }

    /**
     * Variables that are changed in other ways than by a plain assignment, or by being passed by reference.
     *
     * @return array<string, int> The names, with the position in the file from where on it may have changed.
     *                             A `*` when it may be any variable. When only elements are added
     *                             to it, as if it is an array, the name is preceded by `[]`.
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function findWrittenVariables(Node\FunctionLike $func, NodeFinder $nodeFinder): array
    {
        $names = [];
        foreach ($nodeFinder->find($func->getStmts() ?? [], static fn(): bool => true) as $node) {
            $written = [];
            if ($node instanceof Expr\Assign) {
                $target = $node->var;
                while ($target instanceof Expr\ArrayDimFetch) {
                    $target = $target->var;
                }
                if ($node->var instanceof Expr\ArrayDimFetch && $target instanceof Expr\Variable && is_string($target->name)) {
                    $names['[]' . $target->name] = 0;
                } elseif (!$node->var instanceof Expr\Variable) {
                    $written[] = $node->var;
                } elseif (!is_string($node->var->name)) {
                    $names['*'] = 0;
                }
            } elseif ($node instanceof Expr\AssignRef) {
                $written[] = $node->var;
                $written[] = $node->expr;
            } elseif ($node instanceof Expr\AssignOp || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
                $written[] = $node->var;
            } elseif ($node instanceof Node\Stmt\Foreach_) {
                $written[] = $node->valueVar;
                $written[] = $node->keyVar;
                if ($node->byRef) {
                    $written[] = $node->expr;
                }
            } elseif ($node instanceof Node\ArrayItem) {
                // Either destructuring, or `[&$x]`
                if ($node->byRef) {
                    $written[] = $node->value;
                }
            } elseif ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\StaticVar) {
                $written[] = $node->var;
            } elseif ($node instanceof Node\Stmt\Unset_ || $node instanceof Node\Stmt\Global_) {
                $written = array_values($node->vars);
            } elseif ($node instanceof Node\ClosureUse) {
                if ($node->byRef) {
                    $written[] = $node->var;
                }
            } elseif ($node instanceof Expr\Include_
                || ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toLowerString() === 'extract')
            ) {
                $names['*'] = 0;
            }
            $names = self::addWrites($names, $node, $written);
        }

        return $names;
    }

    /**
     * @param array<string, int> $writes
     * @param array<Node|null> $written
     * @return array<string, int>
     */
    private static function addWrites(array $writes, Node $by, array $written): array
    {
        $names = self::getNames($written);
        if ($names === []) {
            return $writes;
        }
        // In a loop, what comes later in the code may happen earlier. A closure can be called at any time.
        $isRepeated = $by instanceof Node\Stmt\Foreach_ || $by instanceof Node\ClosureUse || $by instanceof Node\ArrayItem;
        $position   = $isRepeated ? $by->getStartFilePos() : $by->getEndFilePos();
        /** @var mixed $parent */
        $parent = $by->getAttribute('parent');
        while ($parent instanceof Node) {
            if ($parent instanceof Node\Stmt\Foreach_ || $parent instanceof Node\Stmt\For_ || $parent instanceof Node\Stmt\While_ || $parent instanceof Node\Stmt\Do_ || $parent instanceof Expr\Closure) {
                $position = $parent->getStartFilePos();
            }
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }
        foreach (array_keys($names) as $name) {
            $writes[$name] = min($writes[$name] ?? PHP_INT_MAX, max(0, $position));
        }

        return $writes;
    }

    /**
     * @param array<Node|null> $nodes
     * @return array<string, true>
     */
    private static function getNames(array $nodes): array
    {
        $names = [];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            if ($node instanceof Expr\Variable) {
                $names[is_string($node->name) ? $node->name : '*'] = true;
            } elseif ($node instanceof Expr\ArrayDimFetch) {
                // Not the variables in the index
                $nodes[] = $node->var;
            } elseif ($node instanceof Expr\List_ || $node instanceof Expr\Array_) {
                foreach ($node->items as $item) {
                    $nodes[] = $item === null ? null : $item->value;
                }
            }
            // Changing a property does not change which object is in the variable
        }

        return $names;
    }

    /**
     * Arguments that might get changed by the call.
     *
     * @return list<Expr>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function getReferencedArguments(Expr\CallLike $call, Scope $scope): array
    {
        $name = '__construct';
        if (!$call instanceof Expr\New_) {
            $callee = $call instanceof Expr\FuncCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall ? $call->name : null;
            $name   = $callee instanceof Node\Name ? $callee->getLast() : ($callee instanceof Node\Identifier ? $callee->toString() : null);
        }
        $targets      = $this->callResolver->getTargets($call, $scope, null);
        $isReferenced = [];
        foreach ($targets as $target) {
            $callee = GlobalCache::getAstNode($target['key']);
            foreach ($callee === null ? [] : $callee->getParams() as $i => $param) {
                if ($param->byRef) {
                    $isReferenced[$param->variadic ? '*' : $i] = true;
                }
            }
        }
        if ($targets === [] && !$call instanceof Expr\New_) {
            // It might be any function by that name
            $isReferenced = $this->getReferenceParameters()[strtolower($name ?? '')] ?? [];
        }
        $parameters   = $call instanceof Expr\FuncCall && $name !== null && function_exists($name) ? (new \ReflectionFunction($name))->getParameters() : [];

        $referenced = [];
        foreach (AstUtils::getArguments($call) ?? [] as $i => $argument) {
            $parameter = $parameters[$i] ?? end($parameters);
            if ($name === null || isset($isReferenced[$i]) || isset($isReferenced['*'])
                || ($argument->name !== null && $isReferenced !== [])
                || ($parameter !== false && $parameter->isPassedByReference())
            ) {
                $referenced[] = $argument->value;
            }
        }

        return $referenced;
    }

    /**
     * @return array<string, array<int|string, true>> Lowercase function name to the positions of its by-reference parameters
     */
    private function getReferenceParameters(): array
    {
        if ($this->referenceParameters === null) {
            $this->referenceParameters = [];
            foreach (GlobalCache::getAstNodeMap() as $func) {
                foreach ($func->params as $i => $param) {
                    if ($param->byRef) {
                        $this->referenceParameters[$func->name->toLowerString()][$param->variadic ? '*' : $i] = true;
                    }
                }
            }
        }

        return $this->referenceParameters;
    }
}
