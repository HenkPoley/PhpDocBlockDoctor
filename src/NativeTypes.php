<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;

/**
 * Tells what functions and methods of PHP itself return.
 */
final class NativeTypes
{
    private TypeFacts $typeFacts;

    public function __construct(TypeFacts $typeFacts)
    {
        $this->typeFacts = $typeFacts;
    }

    /**
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     */
    public function getFunctionType(string $function): ?array
    {
        return function_exists($function) ? $this->fromReflection(new \ReflectionFunction($function)) : null;
    }

    /**
     * @param string $class Not one of the analyzed code
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public function getMethodType(string $class, string $method): ?array
    {
        if (!class_exists($class, false) && !interface_exists($class, false)) {
            return null;
        }
        $types = [];
        // Otherwise it is a descendant that has the method
        $candidates = method_exists($class, $method) ? [$class] : array_filter(
            get_declared_classes(),
            static fn(string $other): bool => is_subclass_of($other, $class) && method_exists($other, $method)
        );
        foreach ($candidates as $candidate) {
            // Closures do have this one, but there is no reflection for it without an instance
            $isInvoke = $candidate === \Closure::class && strcasecmp($method, '__invoke') === 0;
            $types[]  = $isInvoke ? null : $this->fromReflection(new \ReflectionMethod($candidate, $method));
        }

        return TypeFacts::union(...$types);
    }

    /**
     * @return list<string>|null
     *
     * @throws \InvalidArgumentException
     */
    private function fromReflection(\ReflectionFunctionAbstract $function): ?array
    {
        if (!$function->isInternal()) {
            return null;
        }
        $type = $function->getReturnType();
        if ($type === null && method_exists($function, 'getTentativeReturnType')) {
            $type = $function->getTentativeReturnType();
        }
        if (!$type instanceof \ReflectionNamedType || $type->getName() === 'static' || $type->getName() === 'self') {
            return null;
        }
        $name = $type->isBuiltin() ? new Node\Identifier($type->getName()) : new Node\Name\FullyQualified($type->getName());

        return $this->typeFacts->fromType($type->allowsNull() && $type->getName() !== 'null' ? new Node\NullableType($name) : $name, '', null, null);
    }
}
