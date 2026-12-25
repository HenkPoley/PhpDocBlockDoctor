<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;

class ThrowsGatherer extends NodeVisitorAbstract
{
    /** Attribute of `throw` nodes, with the classes of the uncaught exceptions it throws */
    public const THROWN_CLASSES = 'thrownClasses';

    private \PhpParser\NodeFinder $nodeFinder;

    private \HenkPoley\DocBlockDoctor\AstUtils $astUtils;

    private CaughtExceptions $caughtExceptions;

    private string $filePath;

    private bool $ignoreAnnotatedThrows;

    /**
     * @var string
     */
    private $currentNamespace = '';

    /**
     * @var array<string, string>
     */
    private array $useMap = [];

    public function __construct(NodeFinder $nodeFinder, \HenkPoley\DocBlockDoctor\AstUtils $astUtils, string $filePath, bool $ignoreAnnotatedThrows = false)
    {
        $this->nodeFinder = $nodeFinder;
        $this->astUtils = $astUtils;
        $this->caughtExceptions = new CaughtExceptions($nodeFinder);
        $this->filePath = $filePath;
        $this->ignoreAnnotatedThrows = $ignoreAnnotatedThrows;
    }

    /**
     * @param array $nodes
     * @return null
     *
     * @throws \LogicException
     */
    public function beforeTraverse(array $nodes)
    {
        /** @var Node[] $nodes */
        $this->currentNamespace = '';
        $this->useMap = [];
        $nsNode = $this->nodeFinder->findFirstInstanceOf($nodes, Node\Stmt\Namespace_::class);
        if ($nsNode && $nsNode->name) {
            $this->currentNamespace = $nsNode->name->toString();
        }
        \HenkPoley\DocBlockDoctor\GlobalCache::setFileNamespace($this->filePath, $this->currentNamespace);

        foreach ($this->nodeFinder->find($nodes, static fn(Node $n): bool => $n instanceof Node\Stmt\Use_ || $n instanceof Node\Stmt\GroupUse) as $useNode) {
            if ($useNode instanceof Node\Stmt\Use_) {
                if (in_array($useNode->type, [Node\Stmt\Use_::TYPE_FUNCTION, Node\Stmt\Use_::TYPE_CONSTANT], true)) {
                    continue;
                }
                foreach ($useNode->uses as $useUse) {
                    $alias              = $useUse->alias ? $useUse->alias->toString() : $useUse->name->getLast();
                    $this->useMap[$alias] = $this->astUtils->resolveNameNodeToFqcn($useUse->name, '', [], false);
                }
            } elseif ($useNode instanceof Node\Stmt\GroupUse) {
                if (in_array($useNode->type, [Node\Stmt\Use_::TYPE_FUNCTION, Node\Stmt\Use_::TYPE_CONSTANT], true)) {
                    continue;
                }
                foreach ($useNode->uses as $useUse) {
                    $alias     = $useUse->alias ? $useUse->alias->toString() : $useUse->name->getLast();
                    $prefixStr = $useNode->prefix->toString();
                    $this->useMap[$alias] = $this->astUtils->resolveStringToFqcn($prefixStr . '\\' . $useUse->name->toString(), '', []);
                }
            }
        }
        \HenkPoley\DocBlockDoctor\GlobalCache::setFileUseMap($this->filePath, $this->useMap);

        return null;
    }

    /**
     * @param \PhpParser\Node $node
     * @return null
     */
    public function enterNode(Node $node)
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->gatherClassLike($node);
        }

        if ($node instanceof Node\Stmt\Class_) {
            $className = $this->getClassLikeFqcn($node);
            if ($className !== '') {
                $parentFqcn = null;
                if ($node->extends instanceof Node\Name) {
                    $parentFqcn = $this->astUtils->resolveNameNodeToFqcn($node->extends, $this->currentNamespace, $this->useMap, false);
                }
                $classKey = $className;
                \HenkPoley\DocBlockDoctor\GlobalCache::setClassParent($classKey, $parentFqcn);
                foreach ($node->implements as $iface) {
                    $ifaceFqcn = $this->astUtils->resolveNameNodeToFqcn($iface, $this->currentNamespace, $this->useMap, false);
                    if ($ifaceFqcn !== '') {
                        \HenkPoley\DocBlockDoctor\GlobalCache::addImplementation($ifaceFqcn, $className);
                    }
                }
            }

            return null;
        }

        if ($node instanceof Node\Stmt\Interface_) {
            $interfaceName = $this->getClassLikeFqcn($node);
            if ($interfaceName !== '') {
                foreach ($node->extends as $iface) {
                    $parentIface = $this->astUtils->resolveNameNodeToFqcn($iface, $this->currentNamespace, $this->useMap, false);
                    if ($parentIface !== '') {
                        // treat extended interfaces as having this interface as implementer
                        \HenkPoley\DocBlockDoctor\GlobalCache::addImplementation($parentIface, $interfaceName);
                    }
                }
            }

            return null;
        }

        if (!$node instanceof Node\Stmt\Function_ && !$node instanceof Node\Stmt\ClassMethod) {
            return null;
        }
        $key = $this->astUtils->getNodeKey($node, $this->currentNamespace);
        if ($key === null || $key === '') {
            return null;
        }
        \HenkPoley\DocBlockDoctor\GlobalCache::setAstNode($key, $node);
        \HenkPoley\DocBlockDoctor\GlobalCache::setFilePathForKey($key, $this->filePath);
        \HenkPoley\DocBlockDoctor\GlobalCache::setDirectThrowsForKey($key, []);
        $originalDescriptionsForKey = \HenkPoley\DocBlockDoctor\GlobalCache::getOriginalDescriptionsForKey($key);
        $currentAnnotatedThrowsFqcns = [];

        $docComment = $node->getDocComment();
        if ($docComment instanceof \PhpParser\Comment\Doc) {
            foreach (self::parseThrowsTags($docComment->getText()) as $tag) {
                foreach (explode('|', $tag['types']) as $exceptionName) {
                    $fqcn = $this->astUtils->resolveStringToFqcn($exceptionName, $this->currentNamespace, $this->useMap);
                    if ($fqcn === '') {
                        continue;
                    }
                    if (!$this->ignoreAnnotatedThrows) {
                        $currentAnnotatedThrowsFqcns[] = $fqcn;
                    }
                    if ($tag['description'] !== '' && !isset($originalDescriptionsForKey[$fqcn])) {
                        \HenkPoley\DocBlockDoctor\GlobalCache::setOriginalDescription($key, $fqcn, $tag['description']);
                        $originalDescriptionsForKey[$fqcn] = $tag['description'];
                    }
                }
            }
        }
        \HenkPoley\DocBlockDoctor\GlobalCache::setAnnotatedThrowsForKey(
            $key,
            array_values(array_unique($currentAnnotatedThrowsFqcns))
        );

        return null;
    }

    /**
     * Gather what is of interest for any class, interface, trait or enum.
     */
    private function gatherClassLike(Node\Stmt\ClassLike $node): void
    {
        $class = $this->getClassLikeFqcn($node);
        if ($class === '') {
            return;
        }
        GlobalCache::setClassNode($class, $node, $this->filePath);

        foreach ($node->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $traitName) {
                GlobalCache::addTraitForClass($class, $this->astUtils->resolveNameNodeToFqcn($traitName, $this->currentNamespace, $this->useMap, false));
            }
        }
        if ($node instanceof Node\Stmt\Enum_) {
            foreach ($node->implements as $interface) {
                GlobalCache::addImplementation($this->astUtils->resolveNameNodeToFqcn($interface, $this->currentNamespace, $this->useMap, false), $class);
            }
        }

        $doc = $node->getDocComment();
        foreach ($doc === null ? [] : ['mixin', 'see'] as $tag) {
            preg_match_all('/^[\s\/*]*@' . $tag . '\s+([\\\\\w]+)/m', $doc === null ? '' : $doc->getText(), $matches);
            $references = [];
            foreach ($matches[1] as $name) {
                $references[] = $this->astUtils->resolveStringToFqcn($name, $this->currentNamespace, $this->useMap);
            }
            GlobalCache::setClassReferences($class, $tag, $references);
        }

        $accessor = $node->getMethod('getFacadeAccessor');
        $return   = $accessor === null ? null : ($accessor->stmts[0] ?? null);
        if ($return instanceof Node\Stmt\Return_
            && $return->expr instanceof Node\Expr\ClassConstFetch
            && $return->expr->class instanceof Node\Name
        ) {
            GlobalCache::setFacadeAccessor($class, $this->astUtils->resolveNameNodeToFqcn($return->expr->class, $this->currentNamespace, $this->useMap, false));
        }
    }

    /**
     * Collect the `@throws` tags of a DocBlock, including multi-line descriptions.
     *
     * @return list<array{types: string, description: string}>
     */
    public static function parseThrowsTags(string $docText): array
    {
        $tags = [];
        $current = null;
        foreach (DocBlockUpdater::splitDocLines($docText) as $line) {
            $line = rtrim($line);
            // Generics are of no use here: ModelNotFoundException<\App\Models\User>
            if (preg_match('/^\s*@throws\s+([^\s<]+)(?:<[^>]*>+)?\s*(.*)/i', $line, $matches) === 1) {
                if ($current !== null) {
                    $tags[] = $current;
                }
                $current = ['types' => $matches[1], 'description' => $matches[2]];
            } elseif (preg_match('/^\s*@\w+/', $line) === 1) {
                if ($current !== null) {
                    $tags[] = $current;
                }
                $current = null;
            } elseif ($current !== null) {
                $current['description'] .= "\n" . $line;
            }
        }
        if ($current !== null) {
            $tags[] = $current;
        }

        return array_map(
            static fn(array $tag): array => ['types' => $tag['types'], 'description' => trim($tag['description'])],
            $tags
        );
    }

    /**
     * @param \PhpParser\Node $node
     * @return null
     *
     * @throws \LogicException
     */
    public function leaveNode(Node $node)
    {
        if (!$node instanceof Node\Stmt\Function_ && !$node instanceof Node\Stmt\ClassMethod) {
            return null;
        }
        $key = $this->astUtils->getNodeKey($node, $this->currentNamespace);
        if ($key === null || $key === '') {
            return null;
        }
        \HenkPoley\DocBlockDoctor\GlobalCache::setDirectThrowsForKey(
            $key,
            $this->calculateDirectThrowsForNode($node, $key)
        );

        return null;
    }

    /**
     * @param \PhpParser\Node $funcOrMethodNode
     * @psalm-param Function_|ClassMethod $funcOrMethodNode
     * @param string $funcKey Fully qualified method/function key
     *
     * @return list<string>
     *
     * @throws \LogicException
     */
    private function calculateDirectThrowsForNode(Node $funcOrMethodNode, string $funcKey): array
    {
        $fqcns = [];
        if ($funcOrMethodNode->stmts === null) {
            return [];
        }
        $throwNodes = $this->nodeFinder->findInstanceOf($funcOrMethodNode->stmts, Node\Expr\Throw_::class);
        $rethrown   = $this->linkCatches($throwNodes, $funcOrMethodNode);
        foreach ($throwNodes as $throwExpr) {
            // Skip throws that are unreachable due to a prior throw/return
            // statement in the current statement list.
            if ($this->astUtils->isNodeAfterExecutionEndingStmt($throwExpr, $funcOrMethodNode)) {
                continue;
            }
            foreach ($rethrown[spl_object_id($throwExpr)] ?? [] as $catch) {
                foreach ($catch->types as $typeNode) {
                    $thrownFqcn = $this->astUtils->resolveNameNodeToFqcn($typeNode, $this->currentNamespace, $this->useMap, false);
                    if (!$this->astUtils->isExceptionCaught($throwExpr, $thrownFqcn, $funcOrMethodNode, $this->currentNamespace, $this->useMap)) {
                        $this->recordThrow($funcKey, $thrownFqcn, $throwExpr, $fqcns);
                    }
                }
            }
            if ($throwExpr->expr instanceof Node\Expr\New_) {
                $newExpr = $throwExpr->expr;
                if ($newExpr->class instanceof Node\Name) {
                    $thrownFqcn = $this->astUtils->resolveNameNodeToFqcn(
                        $newExpr->class,
                        $this->currentNamespace,
                        $this->useMap,
                        false
                    );
                    if (!$this->astUtils->isExceptionCaught(
                        $throwExpr,
                        $thrownFqcn,
                        $funcOrMethodNode,
                        $this->currentNamespace,
                        $this->useMap
                    )) {
                        $this->recordThrow($funcKey, $thrownFqcn, $throwExpr, $fqcns);
                    }
                } elseif ($newExpr->class instanceof Node\Expr\Variable) {
                    $varName = $newExpr->class->name;
                    if (is_string($varName)) {
                        $classFqcn = $this->findClassStringAssignment(
                            $funcOrMethodNode->getStmts() ?? [],
                            $newExpr,
                            $varName
                        );
                        if ($classFqcn !== null && !$this->astUtils->isExceptionCaught(
                            $throwExpr,
                            $classFqcn,
                            $funcOrMethodNode,
                            $this->currentNamespace,
                            $this->useMap
                        )) {
                            $this->recordThrow($funcKey, $classFqcn, $throwExpr, $fqcns);
                        }
                    }
                }
            } elseif ($throwExpr->expr instanceof Node\Expr\Variable) {
                $varName = $throwExpr->expr->name;
                if (is_string($varName)) {
                    /** @var Node|null $parent */
                    $parent = $throwExpr->getAttribute('parent');
                    $catchNode = null;
                    while ($parent instanceof Node && $parent !== $funcOrMethodNode->getAttribute('parent')) {
                        if ($parent instanceof Node\Stmt\Catch_) {
                            $catchNode = $parent;
                            break;
                        }
                        if (($parent instanceof Node\Stmt\Function_ || $parent instanceof Node\Stmt\ClassMethod || $parent instanceof Node\Expr\Closure) && $parent !== $funcOrMethodNode) {
                            break;
                        }
                        /** @var Node|null $parent */
                        $parent = $parent->getAttribute('parent');
                    }
                    if ($catchNode && $catchNode->var instanceof Node\Expr\Variable && $catchNode->var->name === $varName) {
                        foreach ($catchNode->types as $typeNode) {
                            $thrownFqcn = $this->astUtils->resolveNameNodeToFqcn($typeNode, $this->currentNamespace, $this->useMap, false);
                                if (!$this->astUtils->isExceptionCaught($throwExpr, $thrownFqcn, $funcOrMethodNode, $this->currentNamespace, $this->useMap)) {
                                    $this->recordThrow($funcKey, $thrownFqcn, $throwExpr, $fqcns);
                                }
                        }
                        $instanceofTypes = $this->getInstanceofTypesBeforeThrow($catchNode->stmts, $throwExpr, $varName);
                    } else {
                        $instanceofTypes = $this->getInstanceofTypesBeforeThrow($funcOrMethodNode->getStmts() ?? [], $throwExpr, $varName);
                    }
                    foreach ($instanceofTypes as $fq) {
                        if (!$this->astUtils->isExceptionCaught($throwExpr, $fq, $funcOrMethodNode, $this->currentNamespace, $this->useMap)) {
                            $this->recordThrow($funcKey, $fq, $throwExpr, $fqcns);
                        }
                    }
                }
            }
        }
        $originsForKey = \HenkPoley\DocBlockDoctor\GlobalCache::getThrowOriginsForKey($funcKey);
        foreach ($originsForKey as $ex => $origins) {
            $origins = array_values(array_unique($origins));
            if (count($origins) > \HenkPoley\DocBlockDoctor\GlobalCache::MAX_ORIGIN_CHAINS) {
                $origins = array_slice($origins, 0, \HenkPoley\DocBlockDoctor\GlobalCache::MAX_ORIGIN_CHAINS);
            }
            $originsForKey[$ex] = $origins;
        }

        \HenkPoley\DocBlockDoctor\GlobalCache::setThrowOriginsForKey($funcKey, $originsForKey);

        // Not all files are read yet, so whether these classes exist gets checked by Application
        return array_values(array_unique($fqcns));
    }

    /**
     * Find which `throw`s are of an exception that was caught elsewhere, and note that at the `catch`.
     *
     * @param Node\Expr\Throw_[] $throws
     * @return array<int, list<Node\Stmt\Catch_>> By the object id of the `throw`
     *
     * @throws \LogicException
     */
    private function linkCatches(array $throws, Node $func): array
    {
        $links = [];
        foreach ($throws as $throw) {
            if ($this->astUtils->isNodeAfterExecutionEndingStmt($throw, $func)) {
                continue;
            }
            foreach ($this->caughtExceptions->findCatches($throw) as $catch) {
                if ($this->isSelected($throw, $catch)) {
                    continue;
                }
                $isDirect = $throw->expr instanceof Node\Expr\Variable && $catch->var instanceof Node\Expr\Variable && $throw->expr->name === $catch->var->name
                    && $this->nodeFinder->findFirst($catch->stmts, static fn(Node $node): bool => $node === $throw) !== null;
                if ($isDirect) {
                    // A plain `throw $e`, see AstUtils::isRethrown()
                    continue;
                }
                $links[spl_object_id($throw)][] = $catch;
                /** @var list<Node\Expr\Throw_> $thrownBy */
                $thrownBy   = $catch->getAttribute(CaughtExceptions::THROWN_BY, []);
                $thrownBy[] = $throw;
                $catch->setAttribute(CaughtExceptions::THROWN_BY, $thrownBy);
            }
        }

        return $links;
    }

    /**
     * Whether it is only thrown if it is an instance of some other class than was caught.
     */
    private function isSelected(Node\Expr\Throw_ $throw, Node\Stmt\Catch_ $catch): bool
    {
        if (!$throw->expr instanceof Node\Expr\Variable) {
            return false;
        }
        $name   = $throw->expr->name;
        $caught = ['Throwable'];
        foreach ($catch->types as $type) {
            $caught[] = $this->astUtils->resolveNameNodeToFqcn($type, $this->currentNamespace, $this->useMap, false);
        }

        $node = $throw;
        /** @var mixed $parent */
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node && !$parent instanceof Node\FunctionLike) {
            if (($parent instanceof Node\Stmt\If_ || $parent instanceof Node\Stmt\ElseIf_) && in_array($node, $parent->stmts, true)) {
                if ($this->isOtherType($parent->cond, $name, $caught)) {
                    return true;
                }
            }
            $node = $parent;
            /** @var mixed $parent */
            $parent = $node->getAttribute('parent');
        }

        return false;
    }

    /**
     * Whether a condition only holds when the variable is an instance of something else.
     *
     * @param string|Node\Expr $name
     * @param list<string> $caught
     */
    private function isOtherType(Node\Expr $condition, $name, array $caught): bool
    {
        if ($condition instanceof Node\Expr\BinaryOp\BooleanAnd) {
            return $this->isOtherType($condition->left, $name, $caught) || $this->isOtherType($condition->right, $name, $caught);
        }
        if ($condition instanceof Node\Expr\BinaryOp\BooleanOr) {
            return $this->isOtherType($condition->left, $name, $caught) && $this->isOtherType($condition->right, $name, $caught);
        }

        return $condition instanceof Node\Expr\Instanceof_
            && $condition->expr instanceof Node\Expr\Variable && $condition->expr->name === $name
            && $condition->class instanceof Node\Name
            && !in_array($this->astUtils->resolveNameNodeToFqcn($condition->class, $this->currentNamespace, $this->useMap, false), $caught, true);
    }

    /**
     * @param Node[] $stmts
     *
     * @return list<string>
     *
     * @throws \LogicException
     */
    private function getInstanceofTypesBeforeThrow(array $stmts, Node\Expr\Throw_ $throwExpr, string $varName): array
    {
        /** @var list<string> $types */
        $types = [];
        foreach ($stmts as $stmt) {
            $types = array_merge($types, $this->findInstanceofTypes($stmt, $varName));
            if ($this->nodeFinder->findFirst($stmt, static fn(Node $n): bool => $n === $throwExpr) instanceof \PhpParser\Node) {
                break;
            }
        }

        return array_values(array_unique(array_filter($types)));
    }

    /**
     * @return list<string>
     *
     * @throws \LogicException
     */
    private function findInstanceofTypes(Node $node, string $varName): array
    {
        $matches = $this->nodeFinder->find($node, static fn(Node $n): bool => $n instanceof Node\Expr\Instanceof_
            && $n->expr instanceof Node\Expr\Variable
            && $n->expr->name === $varName
            && $n->class instanceof Node\Name);
        $types = [];
        foreach ($matches as $ins) {
            /** @var Node\Expr\Instanceof_ $ins */
            $class = $ins->class;
            if ($class instanceof Node\Name) {
                if ($this->instanceofHasInterveningThrow($ins, $varName)) {
                    continue;
                }
                $types[] = $this->astUtils->resolveNameNodeToFqcn($class, $this->currentNamespace, $this->useMap, false);
            }
        }

        return $types;
    }

    /**
     * @throws \LogicException
     */
    private function instanceofHasInterveningThrow(Node\Expr\Instanceof_ $ins, string $varName): bool
    {
        /** @var Node|null $parent */
        $parent = $ins->getAttribute('parent');
        while ($parent instanceof Node && !$parent instanceof Node\Stmt\If_) {
            /** @var Node|null $parent */
            $parent = $parent->getAttribute('parent');
        }
        if ($parent instanceof Node\Stmt\If_) {
            $throws = $this->nodeFinder->findInstanceOf($parent->stmts, Node\Expr\Throw_::class);
            if ($throws !== []) {
                foreach ($throws as $t) {
                    if ($t->expr instanceof Node\Expr\Variable && $t->expr->name === $varName) {
                        return false;
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Find the class-string assignment for a variable prior to the given node.
     *
     * @param Node[] $stmts
     *
     * @throws \LogicException
     */
    private function findClassStringAssignment(array $stmts, Node $reference, string $varName): ?string
    {
        $assigns = $this->nodeFinder->findInstanceOf($stmts, Node\Expr\Assign::class);
        $bestPos = -1;
        $bestFqcn = null;
        foreach ($assigns as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $varName) {
                $pos = $assign->getStartFilePos();
                $refPos = $reference->getStartFilePos();
                if ($pos >= $refPos) {
                    continue;
                }
                if ($pos > $bestPos) {
                    if ($assign->expr instanceof Node\Expr\ClassConstFetch
                        && $assign->expr->class instanceof Node\Name
                        && $assign->expr->name instanceof Node\Identifier
                        && $assign->expr->name->toLowerString() === 'class') {
                        $bestFqcn = $this->astUtils->resolveNameNodeToFqcn(
                            $assign->expr->class,
                            $this->currentNamespace,
                            $this->useMap,
                            false
                        );
                        $bestPos = $pos;
                    } elseif ($assign->expr instanceof Node\Scalar\String_) {
                        $bestFqcn = $this->astUtils->resolveStringToFqcn(
                            $assign->expr->value,
                            $this->currentNamespace,
                            $this->useMap
                        );
                        $bestPos = $pos;
                    }
                }
            }
        }

        return $bestFqcn;
    }

    /**
     * Record a thrown exception for a function key.
     *
     * @param string              $funcKey
     * @param string              $fqcn
     * @param Node\Expr\Throw_    $throwExpr
     * @param list<string>        $fqcns
     */
    private function recordThrow(string $funcKey, string $fqcn, Node\Expr\Throw_ $throwExpr, array &$fqcns): void
    {
        $fqcns[] = $fqcn;
        /** @var list<string> $thrown */
        $thrown = $throwExpr->getAttribute(self::THROWN_CLASSES, []);
        $throwExpr->setAttribute(self::THROWN_CLASSES, array_merge($thrown, [$fqcn]));
        $loc = $this->filePath . ':' . $throwExpr->getStartLine();
        $chain = $funcKey . ' <- ' . $loc;
        $all = \HenkPoley\DocBlockDoctor\GlobalCache::getThrowOriginsForKey($funcKey);
        $origins = $all[$fqcn] ?? [];
        if (!in_array($chain, $origins, true) && count($origins) < \HenkPoley\DocBlockDoctor\GlobalCache::MAX_ORIGIN_CHAINS) {
            $origins[] = $chain;
        }
        $all[$fqcn] = $origins;
        \HenkPoley\DocBlockDoctor\GlobalCache::setThrowOriginsForKey($funcKey, $all);
    }

    /**
     * Build the fully qualified name for a class or interface node.
     *
     * @param Node\Stmt\ClassLike $node
     * @return string
     */
    private function getClassLikeFqcn(Node\Stmt\ClassLike $node): string
    {
        if ($node->hasAttribute('namespacedName')) {
            /** @var mixed $nsName */
            $nsName = $node->getAttribute('namespacedName');
            if ($nsName instanceof Node\Name) {
                return $nsName->toString();
            }
        } elseif ($node->name instanceof \PhpParser\Node\Identifier) {
            return ($this->currentNamespace ? $this->currentNamespace . '\\' : '') . $node->name->toString();
        }

        return '';
    }
}
