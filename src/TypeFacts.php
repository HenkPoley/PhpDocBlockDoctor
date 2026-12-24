<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;

/**
 * Reasoning about types, used to prove that code cannot be reached.
 *
 * A type is a list of alternatives, that has to be complete: `null`, `true`, `false`, `int`,
 * `int:404`, `float`, `string`, `truthy-string`, `class:Foo` (the name of an exception), `array`, `array:Foo` (that
 * has the name of an exception as its last element), `empty-array`, `new:Foo` (exactly that class) and `obj:Foo`
 * (that class, or a descendant). Whenever there is any doubt the type is a PHP null
 * instead, for unknown. Similarly, conditions are true, false, or null for unknown.
 */
final class TypeFacts
{
    /** First element of the type of a variable, when it originates from an annotation */
    public const ASSUMED = '?';

    private const MAX_ALTERNATIVES = 8;

    private const CHECKS = [
        'is_null'     => ['null'],
        'is_array'    => ['array', 'empty-array'],
        'is_string'   => ['string', 'truthy-string', 'class'],
        'is_int'      => ['int'],
        'is_integer'  => ['int'],
        'is_float'    => ['float'],
        'is_bool'     => ['true', 'false'],
        'is_object'   => ['new', 'obj'],
        'is_scalar'   => ['int', 'float', 'string', 'truthy-string', 'class', 'true', 'false'],
    ];

    private const BUILTIN = [
        'array' => ['array'], 'string' => ['string'], 'int' => ['int'], 'float' => ['float', 'int'],
        'bool' => ['true', 'false'], 'false' => ['false'], 'true' => ['true'], 'null' => ['null'], 'void' => ['null'],
    ];

    private const DOC_ALIASES = [
        'list' => 'array', 'non-empty-array' => 'array', 'non-empty-list' => 'array', 'associative-array' => 'array',
        'non-empty-string' => 'string', 'numeric-string' => 'string', 'class-string' => 'string', 'lowercase-string' => 'string',
        'integer' => 'int', 'positive-int' => 'int', 'non-negative-int' => 'int', 'boolean' => 'bool',
    ];

    /** Implemented without being mentioned in the code */
    private const IMPLICIT_INTERFACES = ['Stringable', 'UnitEnum', 'BackedEnum'];

    private AstUtils $astUtils;

    public function __construct(AstUtils $astUtils)
    {
        $this->astUtils = $astUtils;
    }

    /**
     * @param list<string>|null ...$types
     * @return list<string>|null
     */
    public static function union(?array ...$types): ?array
    {
        $union = [];
        foreach ($types as $type) {
            if ($type === null) {
                return null;
            }
            $union = array_merge($union, $type);
        }
        $union = array_values(array_unique($union));
        sort($union);

        return $union === [] || count($union) > self::MAX_ALTERNATIVES ? null : $union;
    }

    /**
     * @param string|null $self   What `self` relates to
     * @param string|null $static What `static` relates to
     * @return list<string>|null
     */
    public function fromType(?Node $type, string $file, ?string $self, ?string $static): ?array
    {
        if ($type instanceof Node\Identifier) {
            return self::BUILTIN[$type->toLowerString()] ?? null;
        }
        if ($type instanceof Node\NullableType) {
            return self::union(['null'], $this->fromType($type->type, $file, $self, $static));
        }
        if ($type instanceof Node\UnionType) {
            return self::union(...array_map(fn(Node $part): ?array => $this->fromType($part, $file, $self, $static), $type->types));
        }
        if (!$type instanceof Node\Name) {
            return null;
        }
        $lower = $type->toLowerString();
        if ($lower === 'self' || $lower === 'static') {
            $class = $lower === 'self' ? $self : $static;

            return $class === null ? null : ['obj:' . $class];
        }
        if ($lower === 'parent') {
            return null;
        }
        $class = $this->astUtils->resolveNameNodeToFqcn($type, GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file), false);

        return $this->isKnownClass($class) ? ['obj:' . $class] : null;
    }

    /**
     * @return list<string>|null
     */
    public function fromTag(string $tag, string $doc, string $file, ?string $static): ?array
    {
        if (preg_match('/@' . $tag . '\s+(.+)/', $doc, $matches) !== 1) {
            return null;
        }
        // Up to the first space outside of brackets, split on every | outside of brackets
        $parts = [''];
        $depth = 0;
        foreach (str_split($matches[1]) as $char) {
            if (in_array($char, ['<', '(', '{', '['], true)) {
                $depth++;
            } elseif (in_array($char, ['>', ')', '}', ']'], true)) {
                $depth--;
            } elseif ($depth === 0 && ($char === '|' || trim($char) === '')) {
                if ($char !== '|') {
                    break;
                }
                $parts[] = '';

                continue;
            }
            $parts[count($parts) - 1] .= $char;
        }
        if ($depth !== 0) {
            return null;
        }

        return self::union(...array_map(
            /** @return list<string>|null */
            fn(string $part): ?array => $this->fromDocType($part, $file, $static),
            $parts
        ));
    }

    /**
     * @return list<string>|null
     */
    private function fromDocType(string $type, string $file, ?string $static): ?array
    {
        if (strncmp($type, '?', 1) === 0) {
            return self::union(['null'], $this->fromDocType(substr($type, 1), $file, $static));
        }
        if (substr($type, -2) === '[]') {
            return ['array'];
        }
        if ($type === '$this' || $type === 'static') {
            return $static === null ? null : ['obj:' . $static];
        }
        if (preg_match('/^([\\\\\w-]+)(?:<.*>|\{.*\})?$/', $type, $matches) !== 1) {
            return null;
        }
        $name    = strtolower($matches[1]);
        $builtin = self::BUILTIN[self::DOC_ALIASES[$name] ?? $name] ?? null;
        if ($builtin !== null || $name === 'self') {
            return $builtin;
        }
        $class = $this->astUtils->resolveStringToFqcn($matches[1], GlobalCache::getFileNamespace($file), GlobalCache::getFileUseMap($file));

        return $this->isKnownClass($class) ? ['obj:' . $class] : null;
    }

    public static function isCheck(string $function): bool
    {
        return isset(self::CHECKS[$function]);
    }

    /**
     * What a value is when `is_array()` and such returned true.
     *
     * @return list<string>|null
     */
    public static function getCheckedType(string $function): ?array
    {
        $kinds = self::CHECKS[$function] ?? [];

        return $kinds === [] || in_array('obj', $kinds, true) ? null : array_values(array_diff($kinds, ['truthy-string', 'class', 'empty-array']));
    }

    /**
     * The type of something that is both of these; the first of which it certainly is.
     *
     * @param list<string> $other
     * @return list<string>
     */
    public function intersect(string $alternative, array $other): array
    {
        if (count($other) !== 1 || strncmp($alternative, 'obj:', 4) !== 0 || strncmp($other[0], 'obj:', 4) !== 0) {
            return count($other) === 1 && strncmp($other[0], $alternative . ':', strlen($alternative) + 1) === 0 ? $other : [$alternative];
        }

        // When neither extends the other it is a descendant of both, stay with what is known already
        return $this->astUtils->isSubclassUsingCache(substr($other[0], 4), substr($alternative, 4)) ? $other : [$alternative];
    }

    /**
     * Outcome of `is_array($x)` and the like.
     *
     * @param list<string>|null $type
     */
    public static function check(string $function, ?array $type): ?bool
    {
        if ($function === 'is_callable' && $type !== null) {
            return self::forAll($type, static function (string $alternative): ?bool {
                if ($alternative === 'new:Closure' || $alternative === 'obj:Closure') {
                    return true;
                }

                return in_array(explode(':', $alternative, 2)[0], ['null', 'true', 'false', 'int', 'float', 'empty-array'], true) ? false : null;
            });
        }
        $accepted = self::CHECKS[$function] ?? null;
        if ($type === null || $accepted === null) {
            return null;
        }

        return self::forAll($type, static fn(string $alternative): bool => in_array(explode(':', $alternative, 2)[0], $accepted, true));
    }

    /**
     * Outcome of `is_subclass_of($name, $class)` and `is_a($name, $class, true)`, for the name of an exception.
     *
     * @param list<string>|null $name
     * @param list<string>|null $class
     */
    public function isNameOfDescendant(?array $name, ?array $class, bool $orSame): ?bool
    {
        if ($name === null || $class === null || count($class) !== 1 || strncmp($class[0], 'class:', 6) !== 0) {
            return null;
        }
        $parent = substr($class[0], 6);

        return self::forAll($name, function (string $alternative) use ($parent, $orSame): ?bool {
            if (strncmp($alternative, 'class:', 6) !== 0) {
                return null;
            }
            $child = substr($alternative, 6);

            return $this->astUtils->isSubclassUsingCache($child, $parent) && ($orSame || $child !== $parent) ? true : null;
        });
    }

    /**
     * @param list<string>|null $type
     */
    public static function isTruthy(?array $type): ?bool
    {
        return $type === null ? null : self::forAll($type, static function (string $alternative): ?bool {
            if ($alternative === 'null' || $alternative === 'false' || $alternative === 'int:0' || $alternative === 'empty-array') {
                return false;
            }

            return $alternative === 'true' || $alternative === 'truthy-string' || strpos($alternative, ':') !== false ? true : null;
        });
    }

    /**
     * Outcome of `$left === $right`, or `==`.
     *
     * @param list<string>|null $left
     * @param list<string>|null $right
     */
    public static function isEqual(?array $left, ?array $right, bool $strict): ?bool
    {
        if ($left === null || $right === null) {
            return null;
        }
        if (count($left) === 1 && $left === $right && (in_array($left[0], ['null', 'true', 'false', 'empty-array'], true) || strncmp($left[0], 'int:', 4) === 0)) {
            return true;
        }
        foreach ($left as $a) {
            foreach ($right as $b) {
                [$kindA] = explode(':', $a, 2);
                [$kindB] = explode(':', $b, 2);
                $differs = $kindA === 'int' && $kindB === 'int' && $a !== $b && $a !== 'int' && $b !== 'int';
                if ($strict) {
                    $groups  = ['truthy-string' => 'string', 'class' => 'string', 'empty-array' => 'array', 'new' => 'object', 'obj' => 'object'];
                    $differs = $differs || ($groups[$kindA] ?? $kindA) !== ($groups[$kindB] ?? $kindB);
                }
                if (!$differs) {
                    return null;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string>|null $type
     */
    public function isInstanceOf(?array $type, string $class): ?bool
    {
        return $type === null ? null : self::forAll($type, function (string $alternative) use ($class): ?bool {
            [$kind, $actual] = explode(':', $alternative, 2) + [1 => ''];
            if ($kind !== 'new' && $kind !== 'obj') {
                return false;
            }
            if ($this->astUtils->isSubclassUsingCache($actual, $class)) {
                return true;
            }
            if (!$this->isKnownClass($class) || in_array($class, self::IMPLICIT_INTERFACES, true) || !$this->hasKnownAncestors($actual)) {
                return null;
            }
            if ($kind === 'new' || $this->isFinal($actual)) {
                return false;
            }

            // A descendant may implement any interface, but it cannot extend an unrelated class.
            // PHP only allows descendants of its own two classes to implement DateTimeInterface.
            if ($this->astUtils->isSubclassUsingCache($actual, 'DateTimeInterface') && $this->isClass($class) && !$this->astUtils->isSubclassUsingCache($class, 'DateTimeInterface')) {
                return $this->astUtils->isSubclassUsingCache('DateTime', $class) || $this->astUtils->isSubclassUsingCache('DateTimeImmutable', $class) ? null : false;
            }

            return $this->isClass($actual) && $this->isClass($class) && !$this->astUtils->isSubclassUsingCache($class, $actual) ? false : null;
        });
    }

    /**
     * What is known about an argument once it has been passed to a parameter with a native type.
     *
     * @param list<string>|null $argument
     * @param list<string>|null $declared
     * @return list<string>|null
     */
    public function coerce(?array $argument, ?array $declared, ?Node $type): ?array
    {
        if ($argument === null || $type === null || ($type instanceof Node\Identifier && $type->toLowerString() === 'mixed')) {
            return $argument ?? $declared;
        }
        foreach ($argument as $alternative) {
            [$kind] = explode(':', $alternative, 2);
            if ($declared === null) {
                // Scalars might be converted
                $isAccepted = in_array($kind, ['new', 'obj', 'array', 'empty-array', 'null'], true);
            } elseif ($kind === 'new' || $kind === 'obj') {
                $isAccepted = false;
                foreach (self::getClasses($declared) ?? [] as $class) {
                    $isAccepted = $isAccepted || $this->isInstanceOf([$alternative], $class) === true;
                }
            } else {
                $isAccepted = in_array(['truthy-string' => 'string', 'class' => 'string', 'empty-array' => 'array'][$kind] ?? $kind, $declared, true);
            }
            if (!$isAccepted) {
                return $declared;
            }
        }

        return $argument;
    }

    /**
     * @param list<string>|null $type
     * @return list<string>|null The classes, or null when the type is unknown
     */
    public static function getClasses(?array $type): ?array
    {
        if ($type === null) {
            return null;
        }
        $classes = [];
        foreach ($type as $alternative) {
            if (strncmp($alternative, 'new:', 4) === 0 || strncmp($alternative, 'obj:', 4) === 0) {
                $classes[] = substr($alternative, 4);
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * @param list<string> $type
     * @param callable(string): ?bool $check
     */
    private static function forAll(array $type, callable $check): ?bool
    {
        $result = null;
        foreach ($type as $i => $alternative) {
            $outcome = $check($alternative);
            if ($outcome === null || ($i > 0 && $outcome !== $result)) {
                return null;
            }
            $result = $outcome;
        }

        return $result;
    }

    public function isKnownClass(string $class): bool
    {
        return GlobalCache::getClassNode($class) !== null || class_exists($class, false) || interface_exists($class, false);
    }

    private function hasKnownAncestors(string $class): bool
    {
        $queue = [$class];
        $seen  = [];
        while ($queue !== []) {
            $current = array_pop($queue);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            if (GlobalCache::getClassNode($current) === null) {
                if (class_exists($current, false) || interface_exists($current, false)) {
                    continue;
                }

                return false;
            }
            $parent = GlobalCache::getClassParent($current);
            $queue  = array_merge($queue, $parent === null ? [] : [$parent], GlobalCache::getInterfacesForClass($current));
        }

        return true;
    }

    private function isClass(string $class): bool
    {
        $node = GlobalCache::getClassNode($class);

        return $node === null ? class_exists($class, false) : $node instanceof Node\Stmt\Class_;
    }

    private function isFinal(string $class): bool
    {
        $node = GlobalCache::getClassNode($class);
        if ($node === null) {
            return class_exists($class, false) && (new \ReflectionClass($class))->isFinal();
        }

        return $node instanceof Node\Stmt\Enum_ || ($node instanceof Node\Stmt\Class_ && $node->isFinal());
    }
}
