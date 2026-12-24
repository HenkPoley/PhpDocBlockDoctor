<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;

/**
 * A function, together with what is known about one particular way to call it.
 */
final class Scope
{
    public string $funcKey;

    public Node\FunctionLike $func;

    /** Class of `$this` and `static`; may be a descendant of the class that declares the method. */
    public ?string $thisClass;

    /**
     * Types of the variables, for as far as these are known. See TypeFacts.
     *
     * @var array<string, list<string>>
     */
    public array $facts;

    /**
     * @param array<string, list<string>> $facts
     */
    public function __construct(string $funcKey, Node\FunctionLike $func, ?string $thisClass, array $facts)
    {
        $this->funcKey   = $funcKey;
        $this->func      = $func;
        $this->thisClass = $thisClass;
        $this->facts     = $facts;
    }

    /**
     * The class in which a method is written, or null for a function.
     */
    public static function getDeclaringClass(string $funcKey): ?string
    {
        $class = strstr($funcKey, '::', true);

        return $class === false ? null : $class;
    }
}
