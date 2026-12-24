<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Tells what the functions and methods of PHP itself throw, for as far as the arguments of the call can cause that.
 */
final class PhpThrows
{
    /** Exceptions that are only about the arguments, and thus do not occur when all of these are fine */
    private const ABOUT_ARGUMENTS = ['ArgumentCountError', 'ArithmeticError', 'DivisionByZeroError', 'Error', 'TypeError', 'ValueError'];

    /** Functions that compose the value themselves, or check it first */
    private const PASSES_VALID_DATA = [
        'Carbon\\CarbonInterval::__construct',
        'Carbon\\Traits\\Date::hasRelativeKeywords',
        'Symfony\\Component\\Clock\\MonotonicClock::now',
        'Symfony\\Component\\HttpFoundation\\Cookie::expiresTimestamp',
    ];

    /** To convert data, for which an invalid value is to be expected */
    private const CONVERTS_DATA = ['backedenum::from'];

    /**
     * The positions of the arguments that can cause the exceptions, optionally of a specific one. By default
     * that is any argument for the ABOUT_ARGUMENTS, while other exceptions can always occur.
     */
    private const CAUSES = [
        'array_chunk' => [1],
        'array_fill' => [1],
        'backedenum::from' => [0],
        'base_convert' => [1, 2],
        'bcdiv DivisionByZeroError' => [1],
        'bcmod DivisionByZeroError' => [1],
        'bcpowmod DivisionByZeroError' => [2],
        'constant' => [0],
        'curl_multi_select' => [1],
        'date_create_from_format' => [1],
        'date_create_immutable_from_format' => [1],
        'date_parse_from_format' => [1],
        'dateinterval::__construct' => [0],
        'dateinterval::createfromdatestring' => [0],
        'dateperiod::__construct' => [0],
        'dateperiod::createfromiso8601string' => [0],
        'datetime::__construct' => [0],
        'datetime::createfromformat' => [1],
        'datetime::modify' => [0],
        'datetimeimmutable::__construct' => [0],
        'datetimeimmutable::createfromformat' => [1],
        'datetimeimmutable::modify' => [0],
        'datetimezone::__construct' => [0],
        'domattr::__construct' => [0],
        'domdocument::createattribute' => [0],
        'domdocument::createattributens' => [0, 1],
        'domdocument::createelement' => [0],
        'domdocument::createelementns' => [0, 1],
        'domdocument::createentityreference' => [0],
        'domdocument::createprocessinginstruction' => [0],
        'domelement::__construct' => [0],
        'domelement::setattribute' => [0],
        'domelement::setattributens' => [0, 1],
        'exec' => [0],
        'explode' => [0],
        'fgetcsv' => [1, 2, 3, 4],
        'file' => [1],
        'fprintf' => [1],
        'fread' => [1],
        'grapheme_str_split' => [1],
        'hash' => [0],
        'hash_hkdf' => [0, 1, 2],
        'hash_hmac' => [0],
        'hash_hmac_file' => [0],
        'hash_init' => [0],
        'hash_pbkdf2' => [0, 3, 4],
        'imageavif' => [2, 3],
        'imagejpeg' => [2],
        'imagepng' => [2],
        'imagescale' => [1, 2],
        'imagewebp' => [2],
        'intdiv' => [1],
        'intldateformatter::__construct' => [0, 1, 2, 3],
        'json_decode ValueError' => [2],
        'json_validate' => [1, 2],
        'limititerator::__construct' => [1, 2],
        'mb_convert_encoding' => [1, 2],
        'mb_convert_kana' => [1],
        'mb_decode_numericentity' => [1],
        'mb_encode_numericentity' => [1],
        'mb_str_split' => [1],
        'mb_stripos' => [2],
        'mb_strpos' => [2],
        'mb_strripos' => [2],
        'mb_strrpos' => [2],
        'numberformatter::__construct' => [0, 1, 2],
        'passthru' => [0],
        'printf' => [0],
        'range' => [2],
        'reflectionclass::__construct' => [0],
        'reflectionclass::getmethod' => [0],
        'reflectionclass::getproperty' => [0],
        'reflectionclass::implementsinterface' => [0],
        'reflectionclassconstant::__construct' => [0, 1],
        'reflectionenum::__construct' => [0],
        'reflectionfunction::__construct' => [0],
        'reflectionmethod::__construct' => [0, 1],
        'reflectionproperty::__construct' => [0, 1],
        'regexiterator::__construct' => [1],
        'round' => [2],
        'setcookie' => [2],
        'settype' => [1],
        'simplexmlelement::__construct' => [0],
        'sprintf' => [0],
        'str_pad' => [2],
        'str_repeat' => [1],
        'str_split' => [1],
        'stream_set_chunk_size' => [1],
        'stripos' => [2],
        'strpos' => [2],
        'strripos' => [2],
        'strrpos' => [2],
        'substr_count' => [1, 2, 3],
        'trigger_error' => [1],
        'unserialize' => [1],
        'version_compare' => [2],
        'wordwrap' => [1, 2],
        'xmlreader::open' => [0, 1],
        'xmlreader::xml' => [0, 1],
    ];

    /** Functions that tell beforehand whether it will succeed */
    private const CHECKS = [
        'constant' => ['defined'],
        'reflectionclass::__construct' => ['class_exists', 'enum_exists', 'interface_exists', 'trait_exists'],
        'reflectionclass::getmethod' => ['hasmethod', 'method_exists'],
        'reflectionclass::getproperty' => ['hasproperty', 'property_exists'],
        'reflectionenum::__construct' => ['enum_exists'],
        'reflectionfunction::__construct' => ['function_exists'],
        'reflectionmethod::__construct' => ['method_exists'],
        'reflectionproperty::__construct' => ['property_exists'],
    ];

    /** Position of the options with JSON_THROW_ON_ERROR */
    private const JSON_FLAGS = ['json_decode' => 3, 'json_encode' => 1];

    private const THROW_ON_ERROR = 4_194_304;

    /** @var array<string, list<string>>|null */
    private static ?array $throws = null;

    /** @var array<string, true> */
    private static array $methods = [];

    private CallResolver $callResolver;

    private ReachabilityAnalyzer $analyzer;

    public function __construct(CallResolver $callResolver, ReachabilityAnalyzer $analyzer)
    {
        $this->callResolver = $callResolver;
        $this->analyzer     = $analyzer;
    }

    /**
     * @param array<string, list<string>>|null $facts Types of the variables at the call, see TypeFacts
     * @param bool $trustsArguments Whether to assume that arguments are valid. When false, those that are not
     *        known to be are taken for a possible cause of the likes of a ValueError.
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    public function getThrown(Expr\CallLike $call, Scope $scope, ?array $facts, bool $trustsArguments): array
    {
        $thrown = [];
        if (in_array($scope->funcKey, self::PASSES_VALID_DATA, true)) {
            return [];
        }
        foreach ($this->getKeys($call, $scope, $facts) as $key) {
            foreach (self::getAll()[$key] ?? [] as $exception) {
                foreach (explode('|', $exception) as $alternative) {
                    $isTrusted = $trustsArguments && in_array($alternative, self::ABOUT_ARGUMENTS, true) && !in_array($key, self::CONVERTS_DATA, true);
                    if (class_exists($alternative, false)) {
                        if (!$isTrusted && $this->isPossible($key, $alternative, $call, $scope, $facts)) {
                            $thrown[] = $alternative;
                        }

                        break;
                    }
                }
            }
        }

        return array_values(array_unique($thrown));
    }

    /**
     * @return array<string, list<string>>
     */
    private static function getAll(): array
    {
        if (self::$throws === null) {
            /** @var array<string, list<string>> $throws */
            $throws       = require __DIR__ . '/../resources/php-throws.php';
            self::$throws = $throws;
            foreach (array_keys($throws) as $key) {
                $method = strstr($key, '::');
                if ($method !== false) {
                    self::$methods[substr($method, 2)] = true;
                }
            }
        }

        return self::$throws;
    }

    /**
     * @param array<string, list<string>>|null $facts
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function getKeys(Expr\CallLike $call, Scope $scope, ?array $facts): array
    {
        $throws = self::getAll();
        if ($call instanceof Expr\FuncCall) {
            $function = $this->callResolver->getNativeFunction($call, $scope);

            return $function !== null && isset($throws[$function]) ? [$function] : [];
        }
        $method = strtolower(CallResolver::getMethodName($call) ?? '');
        if (!isset(self::$methods[$method]) || !($call instanceof Expr\New_ || $call instanceof Expr\StaticCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)) {
            return [];
        }
        $keys = [];
        foreach ($this->callResolver->getNativeClasses($call, $method, $scope, $facts) as $class) {
            if (!CallResolver::isNativeClass($class) || !method_exists($class, $method)) {
                continue;
            }
            // The method may be from an ancestor, for which it is documented
            $declaring  = (new \ReflectionMethod($class, $method))->getDeclaringClass()->getName();
            $parents    = class_parents($declaring);
            $interfaces = class_implements($declaring);
            foreach (array_merge([$declaring], $parents === false ? [] : $parents, $interfaces === false ? [] : $interfaces) as $ancestor) {
                $key = strtolower($ancestor) . '::' . $method;
                if (isset($throws[$key])) {
                    $keys[] = $key;

                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function isPossible(string $key, string $exception, Expr\CallLike $call, Scope $scope, ?array $facts): bool
    {
        $arguments = AstUtils::getArguments($call);
        if ($arguments === null) {
            return false;
        }
        if ($exception === 'JsonException' && isset(self::JSON_FLAGS[$key])) {
            return $this->mayThrowOnError($this->getArgument($arguments, self::JSON_FLAGS[$key], 'flags'), $scope, $facts);
        }
        if (self::isChecked($call, self::CHECKS[$key] ?? [])) {
            return false;
        }
        if ($key === 'min' || $key === 'max') {
            // Several arguments are compared with each other, instead of the values within
            $values = $arguments[0]->value ?? null;

            return count($arguments) === 1 && $values !== null && !$arguments[0]->unpack && !($values instanceof Expr\Array_ && $values->items !== []);
        }

        $causes = self::CAUSES[$key . ' ' . $exception] ?? self::CAUSES[$key] ?? null;
        if ($causes === null) {
            if (!in_array($exception, self::ABOUT_ARGUMENTS, true)) {
                return true;
            }
            foreach ($arguments as $argument) {
                if ($argument->unpack || !$this->isFine($argument->value, $scope, $facts)) {
                    return true;
                }
            }

            return false;
        }
        foreach ($causes as $position) {
            $argument = $this->getArgument($arguments, $position, null);
            if ($argument === false || ($argument !== null && !$this->isFine($argument, $scope, $facts))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Node\Arg> $arguments
     * @param string|null $name Of the parameter. When not given, any named argument is taken for the one
     * @return Expr|false|null False if it is not certain, null if it is not passed
     */
    private function getArgument(array $arguments, int $position, ?string $name)
    {
        $named = null;
        foreach ($arguments as $i => $argument) {
            if ($argument->unpack) {
                return false;
            }
            if ($argument->name === null) {
                if ($i === $position) {
                    return $argument->value;
                }
            } elseif ($name === null || $argument->name->toString() === $name) {
                $named = $name === null ? false : $argument->value;
            }
        }

        return $named;
    }

    /**
     * @param Expr|false|null $flags
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function mayThrowOnError($flags, Scope $scope, ?array $facts): bool
    {
        if (!$flags instanceof Expr) {
            return $flags === false;
        }
        foreach ($this->analyzer->getType($scope, $flags, $facts) ?? ['int'] as $type) {
            if (strncmp($type, 'int', 3) === 0 && ($type === 'int' || ((int) substr($type, 4) & self::THROW_ON_ERROR) !== 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the value is written in the code. If that would be wrong, it would never have worked.
     *
     * @param array<string, list<string>>|null $facts
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \ReflectionException
     */
    private function isFine(Expr $value, Scope $scope, ?array $facts): bool
    {
        if (self::isLiteral($value)) {
            return true;
        }
        $type = $this->analyzer->getType($scope, $value, $facts);
        foreach ($type ?? ['unknown'] as $alternative) {
            if (!in_array($alternative, ['null', 'true', 'false'], true) && preg_match('/^(int|new|obj|class):/', $alternative) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether it is within an `if`, `&&`, or `?:` that uses one of these functions or methods.
     *
     * @param list<string> $functions
     *
     * @throws \LogicException
     */
    private static function isChecked(Expr $call, array $functions): bool
    {
        $child = $call;
        /** @var mixed $parent */
        $parent = $functions === [] ? null : $call->getAttribute('parent');
        while ($parent instanceof Node && !$parent instanceof Node\FunctionLike) {
            $condition = null;
            if ($parent instanceof Expr\BinaryOp\BooleanAnd) {
                $condition = $parent->left;
            } elseif ($parent instanceof Expr\Ternary) {
                $condition = $child === $parent->if ? $parent->cond : null;
            } elseif ($parent instanceof Node\Stmt\If_) {
                $condition = in_array($child, $parent->stmts, true) ? $parent->cond : null;
            }
            if ($condition !== null && $condition !== $child && !$condition instanceof Expr\BooleanNot) {
                $check = (new NodeFinder())->findFirst([$condition], static fn(Node $node): bool => ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->toLowerString(), $functions, true))
                    || ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), $functions, true)));
                if ($check !== null) {
                    return true;
                }
            }
            $child = $parent;
            /** @var mixed $parent */
            $parent = $parent->getAttribute('parent');
        }

        return false;
    }

    private static function isLiteral(Expr $value): bool
    {
        if ($value instanceof Expr\Array_) {
            foreach ($value->items as $item) {
                if ($item->unpack || !self::isLiteral($item->value) || ($item->key !== null && !self::isLiteral($item->key))) {
                    return false;
                }
            }

            return true;
        }
        if ($value instanceof Expr\BinaryOp) {
            return self::isLiteral($value->left) && self::isLiteral($value->right);
        }
        if ($value instanceof Expr\UnaryMinus || $value instanceof Expr\UnaryPlus) {
            return self::isLiteral($value->expr);
        }
        if ($value instanceof Expr\PropertyFetch) {
            // The value of an enum
            return $value->var instanceof Expr\ClassConstFetch;
        }
        if ($value instanceof Expr\FuncCall) {
            return $value->name instanceof Node\Name && in_array($value->name->toLowerString(), ['get_class', 'get_called_class', 'get_parent_class'], true);
        }

        return $value instanceof Expr\ClassConstFetch
            || $value instanceof Node\Scalar\String_
            || $value instanceof Node\Scalar\Int_
            || $value instanceof Node\Scalar\Float_
            || $value instanceof Node\Scalar\MagicConst
            || ($value instanceof Expr\ConstFetch && $value->name->toString() !== BodyPruner::UNKNOWN);
    }
}
