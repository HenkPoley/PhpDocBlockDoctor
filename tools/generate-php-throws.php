<?php

declare(strict_types=1);

/*
 * Extracts what PHP itself throws from jetbrains/phpstorm-stubs, into resources/php-throws.php:
 *
 *   git clone --depth 1 https://github.com/JetBrains/phpstorm-stubs /tmp/phpstorm-stubs
 *   php tools/generate-php-throws.php /tmp/phpstorm-stubs
 *
 * Run it with a recent version of PHP and many extensions; it lists what does not (or no longer) exist.
 */

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

require __DIR__ . '/../vendor/autoload.php';

const EXTENSIONS = [
    'Core', 'FFI', 'PDO', 'Phar', 'Reflection', 'SPL', 'SimpleXML', 'amqp', 'bcmath', 'curl', 'date', 'dom', 'exif',
    'fileinfo', 'filter', 'ftp', 'gd', 'gmp', 'hash', 'iconv', 'imagick', 'intl', 'json', 'libsodium', 'libxml',
    'mbstring', 'memcached', 'mongodb', 'mysqli', 'openssl', 'pcntl', 'pcre', 'pgsql', 'posix', 'random', 'readline',
    'redis', 'session', 'soap', 'sockets', 'sodium', 'sqlite3', 'standard', 'tokenizer', 'uri', 'xml', 'xmlreader',
    'xmlwriter', 'xsl', 'zip', 'zlib',
];

/** About what others implement or do, about what no-one calls, or about what cannot be told from the call. */
const LEAVE_OUT = [
    'intbackedenum::from', 'stringbackedenum::from',
    'iteratoraggregate::getiterator', 'serializable::serialize', 'serializable::unserialize', 'weakmap::getiterator',
    'closure::getcurrent', 'fibererror::__construct', 'get_class', 'get_called_class', 'array_walk',
    'spl_autoload', 'spl_autoload_register', 'simplexmlelement::current', 'simplexmlelement::key',
    'domxpath::query', 'phar::__construct', 'assert_options', 'emptyiterator::current', 'emptyiterator::key',
];

/** Where the stubs are incomplete or vague. `A|B` is A, or B for versions of PHP that do not have A. */
const CORRECTIONS = [
    'json_decode'                              => ['JsonException', 'ValueError'],
    'json_encode'                              => ['JsonException'],
    'random_int'                               => ['Random\\RandomException|Exception', 'ValueError'],
    'random_bytes'                             => ['Random\\RandomException|Exception', 'ValueError'],
    'intdiv'                                   => ['ArithmeticError', 'DivisionByZeroError'],
    'datetime::__construct'                    => ['DateMalformedStringException|Exception'],
    'datetimeimmutable::__construct'           => ['DateMalformedStringException|Exception'],
    'datetimezone::__construct'                => ['DateInvalidTimeZoneException|Exception'],
    'dateinterval::__construct'                => ['DateMalformedIntervalStringException|Exception'],
    'dateperiod::__construct'                  => ['DateMalformedPeriodStringException|Exception'],
    'reflectionclassconstant::__construct'     => ['ReflectionException'],
    'mysqli::__construct'                      => ['mysqli_sql_exception'],
    'mysqli::real_connect'                     => ['mysqli_sql_exception'],
    'mysqli::query'                            => ['mysqli_sql_exception'],
    'mysqli::real_query'                       => ['mysqli_sql_exception'],
    'mysqli::multi_query'                      => ['mysqli_sql_exception'],
    'mysqli::prepare'                          => ['mysqli_sql_exception'],
    'mysqli::execute_query'                    => ['mysqli_sql_exception'],
    'mysqli::select_db'                        => ['mysqli_sql_exception'],
    'mysqli::commit'                           => ['mysqli_sql_exception'],
    'mysqli_stmt::prepare'                     => ['mysqli_sql_exception'],
    'mysqli_stmt::execute'                     => ['mysqli_sql_exception'],
    'mysqli_connect'                           => ['mysqli_sql_exception'],
    'mysqli_real_connect'                      => ['mysqli_sql_exception'],
    'mysqli_query'                             => ['mysqli_sql_exception'],
    'mysqli_real_query'                        => ['mysqli_sql_exception'],
    'mysqli_multi_query'                       => ['mysqli_sql_exception'],
    'mysqli_prepare'                           => ['mysqli_sql_exception'],
    'mysqli_execute_query'                     => ['mysqli_sql_exception'],
    'mysqli_select_db'                         => ['mysqli_sql_exception'],
    'mysqli_commit'                            => ['mysqli_sql_exception'],
    'mysqli_stmt_prepare'                      => ['mysqli_sql_exception'],
    'mysqli_stmt_execute'                      => ['mysqli_sql_exception'],
    'soapclient::__construct'                  => ['SoapFault'],
    'soapclient::__call'                       => ['SoapFault'],
    'soapclient::__soapcall'                   => ['SoapFault'],
    'ffi::cdef'                                => ['FFI\\ParserException'],
    'ffi::new'                                 => ['FFI\\ParserException'],
    'numberformatter::__construct'             => ['IntlException'],
    'intldateformatter::__construct'           => ['IntlException'],
    // The TypeError is for what static analysis reports already
    'backedenum::from'                         => ['ValueError'],
    'explode'                                  => ['ValueError'],
    'str_repeat'                               => ['ValueError'],
    'str_pad'                                  => ['ValueError'],
    'substr_count'                             => ['ValueError'],
    'mb_str_split'                             => ['ValueError'],
    'base_convert'                             => ['ValueError'],
    'fread'                                    => ['ValueError'],
    'usleep'                                   => ['ValueError'],
    'splqueue::dequeue'                        => ['RuntimeException'],
    'splpriorityqueue::extract'                => ['RuntimeException'],
    'splpriorityqueue::top'                    => ['RuntimeException'],
    'pharfileinfo::__construct'                => ['BadMethodCallException', 'UnexpectedValueException'],
];

$directory = $argv[1] ?? '';
if (!is_dir($directory . '/Core')) {
    fwrite(STDERR, "Usage: php tools/generate-php-throws.php <directory of phpstorm-stubs>\n");
    exit(2);
}

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$throws = [];
foreach (EXTENSIONS as $extension) {
    foreach (is_dir("$directory/$extension") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$directory/$extension", FilesystemIterator::SKIP_DOTS)) : [] as $file) {
        if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
        foreach ($finder->find($nodes, static fn(Node $node): bool => $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike) as $node) {
            $name      = (string) $node->namespacedName;
            $functions = $node instanceof Node\Stmt\ClassLike ? $node->getMethods() : [$node];
            foreach ($functions as $function) {
                $key = strtolower($function instanceof Node\Stmt\ClassMethod ? $name . '::' . $function->name : $name);
                preg_match_all('/@throws\s+([\w\\\\|]+)/', (string) $function->getDocComment(), $matches);
                foreach (explode('|', implode('|', $matches[1])) as $exception) {
                    $namespaced = substr($name, 0, (int) strrpos($name, '\\')) . '\\' . $exception;
                    // Not always written in full
                    $exception = !class_exists($exception) && class_exists($namespaced) ? $namespaced : ltrim($exception, '\\');
                    // For fibers and such: whatever the callback throws
                    if ($exception !== '' && $exception !== 'Throwable' && !preg_match('/::__(sleep|wakeup)$/', $key)) {
                        $throws[$key][$exception] = $exception;
                    }
                }
            }
        }
    }
}

$throws = array_diff_key(array_replace($throws, CORRECTIONS), array_flip(LEAVE_OUT));
ksort($throws);

$lines = [];
foreach ($throws as $key => $exceptions) {
    sort($exceptions);
    $lines[] = '    ' . var_export($key, true) . ' => [' . implode(', ', array_map(static fn(string $exception): string => var_export($exception, true), $exceptions)) . "],\n";

    [$class, $method] = explode('::', $key) + [1 => null];
    if ($method === null ? !function_exists($class) : !(class_exists($class) || interface_exists($class)) || !method_exists($class, $method)) {
        echo "Not in this PHP: $key\n";
    }
    foreach ($exceptions as $exception) {
        foreach (explode('|', $exception) as $alternative) {
            if (!class_exists($alternative)) {
                echo "Not in this PHP: $alternative, thrown by $key\n";
            }
        }
    }
}

file_put_contents(__DIR__ . '/../resources/php-throws.php', <<<'PHP'
<?php

declare(strict_types=1);

/*
 * What the functions and methods of PHP throw. The names of these are in lowercase.
 *
 * Generated by tools/generate-php-throws.php, do not edit. Derived from https://github.com/JetBrains/phpstorm-stubs:
 * reduced to the names of the exceptions, with corrections. Copyright JetBrains s.r.o. and contributors, licensed
 * under the Apache License, Version 2.0: https://www.apache.org/licenses/LICENSE-2.0
 */

return [

PHP
    . implode('', $lines) . "];\n");
echo count($lines) . " functions\n";
