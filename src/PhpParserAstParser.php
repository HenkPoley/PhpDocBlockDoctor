<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;

class PhpParserAstParser implements AstParser
{
    private Parser $parser;

    /**
     * @throws \InvalidArgumentException
     * @throws \PhpParser\Error
     */
    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForVersion(PhpVersion::getNewestSupported());
    }

    /**
     * @return Node[]|null
     *
     * @throws \LogicException
     * @throws \PhpParser\Error
     * @throws \RangeException
     * @throws \TypeError
     */
    public function parse(string $code): ?array
    {
        return $this->parser->parse($code);
    }

    /**
     * @param Node[] $ast
     * @param NodeVisitor[] $visitors
     *
     * @throws \LogicException
     */
    public function traverse(array $ast, array $visitors): void
    {
        $traverser = new NodeTraverser();
        foreach ($visitors as $v) {
            $traverser->addVisitor($v);
        }
        $traverser->traverse($ast);
    }
}
