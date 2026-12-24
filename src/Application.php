<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class Application
{
    private FileSystem $fileSystem;

    private AstParser $astParser;

    public function __construct(?FileSystem $fileSystem = null, ?AstParser $astParser = null)
    {
        $this->fileSystem = $fileSystem ?? new NativeFileSystem();
        $this->astParser  = $astParser  ?? new PhpParserAstParser();
    }

    /**
     * @param string[] $argv
     *
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \RangeException
     * @throws \RuntimeException
     */
    public function run(array $argv): int
    {
        // ------------------------------------------------------------
        // 1) First, check for help flags. If --help or -h is anywhere
        //    on the command line, print usage and exit immediately.
        // ------------------------------------------------------------
        foreach ($argv as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                $this->printHelp();

                return 0;
            }
        }

        GlobalCache::clear();

        try {
            $opt = $this->parseOptions($argv);
        } catch (\InvalidArgumentException $e) {
            fwrite(STDERR, "Error: {$e->getMessage()}\n");

            return 2;
        }
        if (!$this->fileSystem->isDir($opt->rootDir) && !$this->fileSystem->isFile($opt->rootDir)) {
            fwrite(STDERR, "Error: Path '{$opt->rootDir}' does not exist.\n");

            return 2;
        }
        $this->resolveDirectories($opt);

        $nodeFinder = new NodeFinder();
        $astUtils   = new AstUtils();

        $phpFiles  = $this->collectPhpFiles($opt);
        $filesRead = $this->processFilesPass1($phpFiles, $nodeFinder, $astUtils, $opt);

        $this->resolveThrowsGlobally($nodeFinder, $astUtils, $opt);

        $filesFixed = $this->updateFiles($phpFiles, $astUtils, $opt);

        if ($opt->verbose && !$opt->quiet) {
            echo "\n=== Summary ===\n";
            echo 'Files read (' . count($filesRead) . "):\n";
            foreach ($filesRead as $f) {
                echo "  - $f\n";
            }
            echo "\nFiles fixed (" . count($filesFixed) . "):\n";
            foreach ($filesFixed as $f) {
                echo "  - $f\n";
            }
            $resolvedCount = count(GlobalCache::getResolvedThrows());
            $firstKey = array_key_first(GlobalCache::getResolvedThrows());
            if (is_string($firstKey)) {
                $resolvedForKey = GlobalCache::getResolvedThrowsForKey($firstKey);
                $originsForKey  = GlobalCache::getThrowOriginsForKey($firstKey);
                $resolvedCount += count($resolvedForKey) + count($originsForKey);
            }
            echo "\nResolved throws: $resolvedCount\n\n";
        }

        return 0;
    }

    /**
     * @param string[] $argv
     *
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function parseOptions(array $argv): ApplicationOptions
    {
        $opt = new ApplicationOptions();

        $counter = count($argv);
        for ($i = 1; $i < $counter; $i++) {
            $arg = $argv[$i];

            if ($arg === '--verbose' || $arg === '-v') {
                $opt->verbose = true;

                continue;
            }

            if ($arg === '--quiet' || $arg === '-q') {
                $opt->quiet = true;

                continue;
            }

            if ($arg === '--trace-throw-origins') {
                $opt->traceOrigins = true;

                continue;
            }

            if ($arg === '--trace-throw-call-sites') {
                $opt->traceCallSites = true;

                continue;
            }

            if ($arg === '--ignore-annotated-throws') {
                $opt->ignoreAnnotatedThrows = true;

                continue;
            }

            if ($arg === '--no-simplify-use-statements') {
                $opt->simplifyUseStatements = false;

                continue;
            }

            if ($arg === '--simplify-use-statements') {
                $opt->simplifyUseStatements = true;

                continue;
            }

            if (strncmp($arg, '--read-dirs=', strlen('--read-dirs=')) === 0) {
                $dirs       = substr($arg, 12);
                $opt->readDirs = array_filter(array_map('trim', explode(',', $dirs)));

                continue;
            }

            if (strncmp($arg, '--write-dirs=', strlen('--write-dirs=')) === 0) {
                $dirs        = substr($arg, 13);
                $opt->writeDirs = array_filter(array_map('trim', explode(',', $dirs)));

                continue;
            }

            if (strncmp($arg, '-', 1) === 0) {
                throw new \InvalidArgumentException("Unknown option '{$arg}'. Use --help to list the available options.");
            }

            if ($opt->rootDir === '') {
                $opt->rootDir = $arg;
            }
        }

        if ($opt->rootDir === '') {
            $cwd = $this->fileSystem->getCurrentWorkingDirectory();
            if ($cwd === false) {
                throw new \RuntimeException('Cannot determine current working directory');
            }
            $opt->rootDir = $cwd;
        }

        $opt->rootDir = rtrim($opt->rootDir, DIRECTORY_SEPARATOR);

        return $opt;
    }

    private function resolveDirectories(ApplicationOptions $opt): void
    {
        $rootDir   = $opt->rootDir;
        $readDirs  = $opt->readDirs;
        $writeDirs = $opt->writeDirs;

        if ($readDirs === null) {
            $readDirs = [];
            foreach (array_merge(['src', 'tests', 'vendor'], $this->getAutoloadDirs($rootDir, true)) as $dir) {
                $path = $rootDir . DIRECTORY_SEPARATOR . $dir;
                if (!in_array($path, $readDirs, true) && $this->fileSystem->isDir($path)) {
                    $readDirs[] = $path;
                }
            }
            if ($readDirs === [$rootDir . DIRECTORY_SEPARATOR . 'vendor']) {
                // The code of the project itself is not in any of the usual places
                $readDirs = [];
            }
            if ($readDirs === []) {
                $readDirs[] = $rootDir;
            }
        } else {
            $readDirs = array_map(function (string $d) use ($rootDir): string {
                if (strncmp($d, DIRECTORY_SEPARATOR, strlen(DIRECTORY_SEPARATOR)) !== 0 && !preg_match('/^[A-Za-z]:\\\\/', $d)) {
                    return $rootDir . DIRECTORY_SEPARATOR . $d;
                }

                return $d;
            }, $readDirs);
        }

        if ($writeDirs === null) {
            $writeDirs = [];
            foreach (array_merge(['src'], $this->getAutoloadDirs($rootDir, false)) as $dir) {
                $path = $rootDir . DIRECTORY_SEPARATOR . $dir;
                if (!in_array($path, $writeDirs, true) && $this->fileSystem->isDir($path)) {
                    $writeDirs[] = $path;
                }
            }
            if ($writeDirs === []) {
                $writeDirs = $readDirs;
            }
        } else {
            $opt->writeVendor = true;
            $writeDirs = array_map(static function (string $d) use ($rootDir): string {
                if (strncmp($d, DIRECTORY_SEPARATOR, strlen(DIRECTORY_SEPARATOR)) !== 0 && !preg_match('/^[A-Za-z]:\\\\/', $d)) {
                    return $rootDir . DIRECTORY_SEPARATOR . $d;
                }

                return $d;
            }, $writeDirs);
        }

        $opt->readDirs  = $readDirs;
        $opt->writeDirs = $writeDirs;

        if ($opt->verbose && !$opt->quiet) {
            echo "[Verbose] Running DocBlockDoctor on: {$rootDir}\n";
            echo '[Verbose] Reading from: ' . implode(', ', $readDirs) . "\n";
            echo '[Verbose] Writing to:  ' . implode(', ', $writeDirs) . "\n";
        }
    }

    /**
     * Directories with code of the project itself, according to its composer.json.
     *
     * @return list<string>
     */
    private function getAutoloadDirs(string $rootDir, bool $includeDev): array
    {
        $path = $rootDir . DIRECTORY_SEPARATOR . 'composer.json';
        $json = $this->fileSystem->isFile($path) ? $this->fileSystem->getContents($path) : false;
        /** @var mixed $composer */
        $composer = $json === false ? null : json_decode($json, true);
        if (!is_array($composer)) {
            return [];
        }

        $dirs = [];
        foreach ($includeDev ? ['autoload', 'autoload-dev'] : ['autoload'] as $section) {
            foreach (['psr-4', 'psr-0'] as $type) {
                /** @var mixed $paths */
                $paths = $composer[$section][$type] ?? [];
                /** @var mixed $pathsForPrefix */
                foreach (is_array($paths) ? $paths : [] as $pathsForPrefix) {
                    /** @var mixed $dir */
                    foreach (is_array($pathsForPrefix) ? $pathsForPrefix : [$pathsForPrefix] as $dir) {
                        $dir = is_string($dir) ? trim($dir, './') : '';
                        if ($dir !== '') {
                            $dirs[] = $dir;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($dirs));
    }

    /**
     * @return string[]
     */
    private function collectPhpFiles(ApplicationOptions $opt): array
    {
        /** @var list<string> $phpFilePaths */
        $phpFilePaths = [];
        foreach ($opt->readDirs ?? [] as $dir) {
            if ($this->fileSystem->isFile($dir)) {
                if (pathinfo($dir, PATHINFO_EXTENSION) === 'php') {
                    $real = $this->fileSystem->realPath($dir);
                    if ($real !== false) {
                        $phpFilePaths[] = $real;
                    }
                }

                continue;
            }

            try {
                /** @var RecursiveIteratorIterator<\RecursiveDirectoryIterator> $rii */
                $rii = new RecursiveIteratorIterator(
                    new RecursiveCallbackFilterIterator(
                        new RecursiveDirectoryIterator(
                            $dir,
                            RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS
                        ),
                        function ($file, $key, \RecursiveDirectoryIterator $iterator): bool {
                            $fileInfo = $file instanceof \SplFileInfo ? $file : new \SplFileInfo((string)$file);
                            $filename = $fileInfo->getFilename();
                            if ($iterator->hasChildren()) {
                                return !in_array($filename, ['.git', 'node_modules', '.history', 'cache'], true);
                            }

                            return $fileInfo->isFile() && $fileInfo->getExtension() === 'php';
                        }
                    ),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
            } catch (\UnexpectedValueException $e) {
                fwrite(STDERR, "Error: Cannot open directory '{$dir}'.\n");

                continue;
            }

            /** @var \SplFileInfo $fileInfo */
            foreach ($rii as $fileInfo) {
                $realPath = $fileInfo->getRealPath();
                if ($realPath !== false) {
                    $phpFilePaths[] = $realPath;
                }
            }
        }

        return array_values(array_unique($phpFilePaths));
    }

    /**
     * @param string[] $phpFilePaths
     * @return string[]
     *
     * @throws \LogicException
     * @throws \RangeException
     */
    private function processFilesPass1(array $phpFilePaths, NodeFinder $nodeFinder, AstUtils $astUtils, ApplicationOptions $opt): array
    {
        if (!$opt->quiet) {
            if ($opt->verbose) {
                echo 'Pass 1: Gathering info on ' . count($phpFilePaths) . " files...\n";
            } else {
                echo "Pass 1: Gathering info...\n";
            }
        }

        GlobalCache::clear();

        $filesRead = [];
        $nameResolverForPass1    = new NameResolver(null, ['replaceNodes' => false, 'preserveOriginalNames' => true]);
        $parentConnectorForPass1 = new ParentConnectingVisitor();

        foreach ($phpFilePaths as $filePath) {
            $filesRead[] = $filePath;
            if ($opt->verbose && !$opt->quiet) {
                echo "  • Processing: {$filePath}\n";
            }

            $code = $this->fileSystem->getContents($filePath);
            if ($code === false) {
                if (!$opt->quiet) {
                    echo "  ! Cannot read file: {$filePath}\n";
                }

                continue;
            }

            try {
                $ast = $this->astParser->parse($code);
                if ($ast === null) {
                    if ($opt->verbose && !$opt->quiet) {
                        echo "    → No AST for {$filePath}\n";
                    }

                    continue;
                }

                $this->astParser->traverse($ast, [
                    $nameResolverForPass1,
                    $parentConnectorForPass1,
                    new ThrowsGatherer(
                        $nodeFinder,
                        $astUtils,
                        $filePath,
                        $opt->ignoreAnnotatedThrows
                    ),
                ]);

            } catch (Error $e) {
                if (!$opt->quiet) {
                    echo "Parse error (Pass 1) in {$filePath}: {$e->getMessage()}\n";
                }
            }
        }

        if (!$opt->quiet) {
            echo "Pass 1 Complete.\n";
        }

        return $filesRead;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    private function resolveThrowsGlobally(NodeFinder $nodeFinder, AstUtils $astUtils, ApplicationOptions $opt): void
    {
        if (!$opt->quiet) {
            echo "\nIntermediate Phase: Globally resolving throws...\n";
        }

        foreach (array_keys(GlobalCache::getResolvedThrows()) as $key) {
            GlobalCache::setResolvedThrowsForKey($key, []);
        }
        foreach (array_keys(GlobalCache::getAstNodeMap()) as $funcKey) {
            $direct    = GlobalCache::getDirectThrowsForKey($funcKey);
            $annotated = GlobalCache::getAnnotatedThrowsForKey($funcKey);
            $initial   = $direct;
            if (!$opt->ignoreAnnotatedThrows) {
                $initial = array_values(array_unique(array_merge($initial, $annotated)));
            } else {
                $initial = array_values(array_unique($initial));
            }
            sort($initial);
            GlobalCache::setResolvedThrowsForKey($funcKey, $initial);
            $origins = GlobalCache::getThrowOriginsForKey($funcKey);
            foreach (array_merge($direct, $annotated) as $ex) {
                if (!isset($origins[$ex])) {
                    $origins[$ex] = [];
                }
            }
            GlobalCache::setThrowOriginsForKey($funcKey, $origins);
        }

        $maxGlobalIterations   = count(GlobalCache::getAstNodeMap()) + 5;
        $currentGlobalIteration = 0;

        do {
            $changedInThisGlobalIteration = false;
            $currentGlobalIteration++;

            foreach (GlobalCache::getAstNodeMap() as $funcKey => $funcNode) {
                $filePathOfFunc  = GlobalCache::getFilePathForKey($funcKey) ?? '';
                $callerNamespace = GlobalCache::getFileNamespace($filePathOfFunc);
                $callerUseMap    = GlobalCache::getFileUseMap($filePathOfFunc);

                $baseThrows = GlobalCache::getDirectThrowsForKey($funcKey);
                if (!$opt->ignoreAnnotatedThrows) {
                    $baseThrows = array_values(array_unique(array_merge(
                        $baseThrows,
                        GlobalCache::getAnnotatedThrowsForKey($funcKey)
                    )));
                } else {
                    $baseThrows = array_values(array_unique($baseThrows));
                }

                $throwsFromCallees = [];
                $originsFromCallees = [];
                if ($funcNode->stmts === null) {
                    // Interface or abstract method - preserve previously resolved throws
                    $existing   = GlobalCache::getResolvedThrowsForKey($funcKey);
                    $newThrows  = array_values(array_unique(array_merge($baseThrows, $existing)));
                    sort($newThrows);
                    $newOrigins = GlobalCache::getThrowOriginsForKey($funcKey);
                    if ($this->storeResolvedData($funcKey, $newThrows, $newOrigins)) {
                        $changedInThisGlobalIteration = true;
                    }

                    continue;
                }
                $callNodes = array_merge(
                    $nodeFinder->findInstanceOf($funcNode->stmts, Node\Expr\MethodCall::class),
                    $nodeFinder->findInstanceOf($funcNode->stmts, Node\Expr\StaticCall::class),
                    $nodeFinder->findInstanceOf($funcNode->stmts, Node\Expr\FuncCall::class),
                    $nodeFinder->findInstanceOf($funcNode->stmts, Node\Expr\New_::class)
                );

                foreach ($callNodes as $callNode) {
                        if ($astUtils->isNodeAfterExecutionEndingStmt($callNode, $funcNode)) {
                            continue;
                        }
                        $calleeKey = $astUtils->getCalleeKey($callNode, $callerNamespace, $callerUseMap, $funcNode);
                        if ($calleeKey !== null && $calleeKey !== $funcKey) {
                            $exceptionsFromCallee = GlobalCache::getResolvedThrowsForKey($calleeKey);
                            foreach ($exceptionsFromCallee as $ex) {
                                if ($astUtils->isExceptionCaught($callNode, $ex, $funcNode, $callerNamespace, $callerUseMap)) {
                                    continue;
                                }
                                $throwsFromCallees[] = $ex;
                                $calleeOrigins = GlobalCache::getThrowOriginsForKey($calleeKey);
                                $orig = $calleeOrigins[$ex] ?? [];
                                if (!isset($originsFromCallees[$ex])) {
                                    $originsFromCallees[$ex] = [];
                                }
                                foreach ($orig as $chain) {
                                    if (strpos($chain, $funcKey . ' <- ') !== false) {
                                        continue; // avoid infinite recursion
                                    }
                                    $segments = explode(' <- ', $chain);
                                    if (preg_match('/:\d+$/', $segments[0])) {
                                        array_shift($segments);
                                    }
                                    $chainWithoutSite = implode(' <- ', $segments);
                                    if ($chainWithoutSite === '') {
                                        continue;
                                    }
                                    $callSite = $filePathOfFunc . ':' . $callNode->getStartLine();
                                    $newChain = $callSite . ' <- ' . $funcKey . ' <- ' . $chainWithoutSite;
                                    if (!in_array($newChain, $originsFromCallees[$ex], true) && count($originsFromCallees[$ex]) < GlobalCache::MAX_ORIGIN_CHAINS) {
                                        $originsFromCallees[$ex][] = $newChain;
                                    }
                                }
                            }
                        }
                    }
                
                $newThrows = array_values(array_unique(array_merge($baseThrows, $throwsFromCallees)));
                sort($newThrows);

                $newOrigins = GlobalCache::getThrowOriginsForKey($funcKey);
                foreach ($originsFromCallees as $ex => $list) {
                    if (!isset($newOrigins[$ex])) {
                        $newOrigins[$ex] = [];
                    }
                    foreach ($list as $ch) {
                        if (!in_array($ch, $newOrigins[$ex], true) && count($newOrigins[$ex]) < GlobalCache::MAX_ORIGIN_CHAINS) {
                            $newOrigins[$ex][] = $ch;
                        }
                    }
                }
                foreach ($newOrigins as $ex => $list) {
                    $list = array_values(array_unique($list));
                    if (count($list) > GlobalCache::MAX_ORIGIN_CHAINS) {
                        $list = array_slice($list, 0, GlobalCache::MAX_ORIGIN_CHAINS);
                    }
                    $newOrigins[$ex] = $list;
                }

                if ($this->storeResolvedData($funcKey, $newThrows, $newOrigins)) {
                    $changedInThisGlobalIteration = true;
                }
            }

            $changedFromInterfaces = $this->propagateInterfaceThrows();
            if ($changedFromInterfaces) {
                $changedInThisGlobalIteration = true;
            }

            if ($currentGlobalIteration >= $maxGlobalIterations) {
                if (!$opt->quiet) {
                    echo "Warning: Global Throws Resolution max iterations ({$currentGlobalIteration}).\n";
                }
                break;
            }
        } while ($changedInThisGlobalIteration);

        if (!$opt->quiet) {
            echo "Global Throws Resolution Complete.\n";
        }
    }

    private function propagateInterfaceThrows(): bool
    {
        $changed = false;
        foreach (GlobalCache::getInterfaceImplementations() as $iface => $impls) {
            $impls = array_values(array_unique($impls));
            $ifacePrefix = ltrim($iface, '\\') . '::';
            foreach (array_keys(GlobalCache::getAstNodeMap()) as $key) {
                if (strncmp($key, $ifacePrefix, strlen($ifacePrefix)) !== 0) {
                    continue;
                }
                $method = substr($key, strlen($ifacePrefix));
                $throws = GlobalCache::getResolvedThrowsForKey($key);
                $orig   = GlobalCache::getThrowOriginsForKey($key);
                foreach ($impls as $class) {
                    $implKey = ltrim($class, '\\') . '::' . $method;
                    foreach (GlobalCache::getResolvedThrowsForKey($implKey) as $ex) {
                        if (!in_array($ex, $throws, true)) {
                            $throws[] = $ex;
                        }
                        foreach (GlobalCache::getThrowOriginsForKey($implKey)[$ex] ?? [] as $ch) {
                            if (!isset($orig[$ex])) {
                                $orig[$ex] = [];
                            }
                            if (!in_array($ch, $orig[$ex], true) && count($orig[$ex]) < GlobalCache::MAX_ORIGIN_CHAINS) {
                                $orig[$ex][] = $ch;
                            }
                        }
                    }
                }
                sort($throws);
                foreach ($orig as $ex => $list) {
                    $list = array_values(array_unique($list));
                    if (count($list) > GlobalCache::MAX_ORIGIN_CHAINS) {
                        $list = array_slice($list, 0, GlobalCache::MAX_ORIGIN_CHAINS);
                    }
                    $orig[$ex] = $list;
                }
                if ($throws !== (GlobalCache::getResolvedThrowsForKey($key)) || $orig !== (GlobalCache::getThrowOriginsForKey($key))) {
                    GlobalCache::setResolvedThrowsForKey($key, $throws);
                    GlobalCache::setThrowOriginsForKey($key, $orig);
                    $changed = true;
                }
            }
        }

        return $changed;
    }

    /**
     * Store resolved throws and origins for a function key.
     *
     * @param string   $funcKey
     * @param string[] $newThrows
     * @param array<string, string[]> $newOrigins
     *
     * @return bool True when data changed.
     */
    private function storeResolvedData(string $funcKey, array $newThrows, array $newOrigins): bool
    {
        $oldThrows  = GlobalCache::getResolvedThrowsForKey($funcKey);
        $oldOrigins = GlobalCache::getThrowOriginsForKey($funcKey);
        if ($newThrows !== $oldThrows || $newOrigins !== $oldOrigins) {
            GlobalCache::setResolvedThrowsForKey($funcKey, $newThrows);
            GlobalCache::setThrowOriginsForKey($funcKey, $newOrigins);
            return true;
        }

        return false;
    }

    /**
     * @param string[] $phpFilePaths
     * @return string[]
     *
     * @throws \LogicException
     * @throws \RangeException
     */
    private function updateFiles(array $phpFilePaths, AstUtils $astUtils, ApplicationOptions $opt): array
    {
        $writeDirs     = $opt->writeDirs;
        $verbose       = $opt->verbose;
        $traceOrigins  = $opt->traceOrigins;
        $traceCallSites = $opt->traceCallSites;

        $lineShiftMap = [];

        $vendorDir = $opt->writeVendor ? false : $this->fileSystem->realPath($opt->rootDir . DIRECTORY_SEPARATOR . 'vendor');

        $phpFilesForWriting = array_filter($phpFilePaths, function (string $path) use ($writeDirs, $vendorDir): bool {
            $realPath = $this->fileSystem->realPath($path);
            if ($realPath === false) {
                return false;
            }
            if ($vendorDir !== false && strncmp($realPath, $vendorDir . DIRECTORY_SEPARATOR, strlen($vendorDir) + 1) === 0) {
                return false;
            }
            foreach (($writeDirs ?? []) as $dir) {
                $dirReal = $this->fileSystem->realPath($dir);
                if ($dirReal !== false && (strncmp($realPath, $dirReal . DIRECTORY_SEPARATOR, strlen($dirReal . DIRECTORY_SEPARATOR)) === 0 || $realPath === $dirReal)) {
                    return true;
                }
            }

            return false;
        });

        if ($traceCallSites) {
            $lineShiftMap = $this->buildLineShiftMap(
                $phpFilesForWriting,
                $astUtils,
                $traceOrigins,
                $traceCallSites,
                $opt->simplifyUseStatements,
                $opt->quiet
            );
        }

        if (!$opt->quiet) {
            echo "\nPass 2: Updating files ...\n";
            if ($verbose) {
                echo 'Processing ' . count($phpFilesForWriting) . " files...\n";
            }
        }

        $filesFixed = [];

        foreach ($phpFilesForWriting as $filePath) {
            if ($verbose && !$opt->quiet) {
                echo "  • Processing (Pass 2): {$filePath}\n";
            }

            $fileOverallModified     = false;
            $maxFilePassIterations   = 3;
            $currentFilePassIteration = 0;

            do {
                $currentFilePassIteration++;
                if ($currentFilePassIteration > $maxFilePassIterations) {
                    if (!$opt->quiet) {
                        echo "Warning: Max iterations for file {$filePath}. Skipping further passes on this file.\n";
                    }
                    break;
                }

                $modifiedInThisPass = false;
                $codeAtStart       = $this->fileSystem->getContents($filePath);
                if ($codeAtStart === false) {
                    if (!$opt->quiet) {
                        echo "  ! Cannot read file: {$filePath}\n";
                    }
                    break;
                }

                try {
                    $currentNameResolver  = new NameResolver(null, ['replaceNodes' => false, 'preserveOriginalNames' => true]);
                    $currentParentConnector = new ParentConnectingVisitor();
                    $currentAST = $this->astParser->parse($codeAtStart);

                    if ($currentAST === null) {
                        if (!$opt->quiet) {
                            echo "Error parsing {$filePath} (Pass 2).\n";
                        }
                        break;
                    }

                    $this->astParser->traverse($currentAST, [
                        $currentNameResolver,
                        $currentParentConnector,
                    ]);
                } catch (Error $e) {
                    if (!$opt->quiet) {
                        echo "Parse error (Pass 2) in {$filePath}: {$e->getMessage()}\n";
                    }
                    break;
                }

                if ($opt->simplifyUseStatements) {
                    $useSimplifierSurgical = new UseStatementSimplifierSurgical();
                    $traverserUseSurgical  = new NodeTraverser();
                    $traverserUseSurgical->addVisitor($useSimplifierSurgical);
                    $traverserUseSurgical->traverse($currentAST);

                    if ($useSimplifierSurgical->pendingPatches !== []) {
                        $newCode = $codeAtStart;
                        $patches = $useSimplifierSurgical->pendingPatches;
                        usort($patches, fn(array $a, array $b): int => $b['startPos'] <=> $a['startPos']);

                        foreach ($patches as $patch) {
                            $newCode = substr_replace(
                                $newCode,
                                $patch['replacementText'],
                                $patch['startPos'],
                                $patch['length']
                            );
                        }

                        if ($newCode !== $codeAtStart) {
                            $writeOk = $this->fileSystem->putContents($filePath, $newCode);
                            if (!$writeOk && !$opt->quiet) {
                                echo "  ! Unable to write file: {$filePath}\n";
                            }
                            if ($verbose && !$opt->quiet) {
                                echo "    → Surgically simplified use statements in {$filePath}\n";
                            }
                            $fileOverallModified = true;

                            continue; // Re‐parse from scratch after a surgical change
                        }
                    }
                }

                $docBlockUpdater   = new DocBlockUpdater($astUtils, $filePath, $traceOrigins, $traceCallSites, $opt->quiet);
                if ($traceCallSites && $lineShiftMap !== []) {
                    $docBlockUpdater->setLineShiftMap($lineShiftMap);
                }
                $this->astParser->traverse($currentAST, [$docBlockUpdater]);

                if ($docBlockUpdater->pendingPatches !== []) {
                    $currentFileContent = $this->fileSystem->getContents($filePath);
                    if ($currentFileContent === false) {
                        if (!$opt->quiet) {
                            echo "  ! Cannot read file: {$filePath}\n";
                        }
                        break;
                    }

                    $newFileContent = (new DocBlockPatcher())->apply($currentFileContent, $docBlockUpdater->pendingPatches);

                    if ($newFileContent !== $currentFileContent) {
                        $writeOk = $this->fileSystem->putContents($filePath, $newFileContent);
                        if (!$writeOk && !$opt->quiet) {
                            echo "  ! Unable to write file: {$filePath}\n";
                        }
                        if ($verbose && !$opt->quiet) {
                            echo "    → Applied DocBlock changes to {$filePath}\n";
                        }
                        $modifiedInThisPass = true;
                        $fileOverallModified = true;
                    }
                }

                if (! $modifiedInThisPass) {
                    break;
                }
            } while (true);

            if ($fileOverallModified) {
                if ($verbose && !$opt->quiet) {
                    echo "  ✓ Finished {$filePath} after modifications.\n";
                }
                $filesFixed[] = $filePath;
            }
        }

        if (!$opt->quiet) {
            echo "All done.\n";
        }

        return $filesFixed;
    }

    /**
     * @param string[] $phpFilePaths
     * @return array<string, list<array{line: int, delta: int}>>
     *
     * @throws \LogicException
     * @throws \RangeException
     */
    private function buildLineShiftMap(array $phpFilePaths, AstUtils $astUtils, bool $traceOrigins, bool $traceCallSites, bool $simplifyUseStatements, bool $quiet): array
    {
        $lineShiftMap = [];

        foreach ($phpFilePaths as $filePath) {
            $codeAtStart = $this->fileSystem->getContents($filePath);
            if ($codeAtStart === false) {
                if (!$quiet) {
                    echo "  ! Cannot read file for line shift map: {$filePath}\n";
                }
                continue;
            }

            $currentCode = $codeAtStart;
            $currentAST = null;
            $maxIterations = 3;
            for ($iteration = 0; $iteration < $maxIterations; $iteration++) {
                try {
                    $currentAST = $this->astParser->parse($currentCode);
                    if ($currentAST === null) {
                        break;
                    }
                    $currentNameResolver    = new NameResolver();
                    $currentParentConnector = new ParentConnectingVisitor();
                    $this->astParser->traverse($currentAST, [
                        $currentNameResolver,
                        $currentParentConnector,
                    ]);
                } catch (Error $e) {
                    $currentAST = null;
                    break;
                }

                if (!$simplifyUseStatements) {
                    break;
                }

                $useSimplifierSurgical = new UseStatementSimplifierSurgical();
                $traverserUseSurgical  = new NodeTraverser();
                $traverserUseSurgical->addVisitor($useSimplifierSurgical);
                $traverserUseSurgical->traverse($currentAST);

                if ($useSimplifierSurgical->pendingPatches === []) {
                    break;
                }

                $newCode = $currentCode;
                $patches = $useSimplifierSurgical->pendingPatches;
                usort($patches, fn(array $a, array $b): int => $b['startPos'] <=> $a['startPos']);
                foreach ($patches as $patch) {
                    $newCode = substr_replace(
                        $newCode,
                        $patch['replacementText'],
                        $patch['startPos'],
                        $patch['length']
                    );
                }
                if ($newCode === $currentCode) {
                    break;
                }
                $currentCode = $newCode;
                $currentAST = null;
            }

            if ($currentAST === null) {
                continue;
            }

            $docBlockUpdater = new DocBlockUpdater($astUtils, $filePath, $traceOrigins, $traceCallSites, true);
            $this->astParser->traverse($currentAST, [$docBlockUpdater]);
            if ($docBlockUpdater->pendingPatches === []) {
                continue;
            }

            $shifts = $this->calculateLineShifts($currentCode, $docBlockUpdater->pendingPatches);
            if ($shifts !== []) {
                $lineShiftMap[$filePath] = $shifts;
            }
        }

        return $lineShiftMap;
    }

    /**
     * @param list<array{type:string,node:\PhpParser\Node,newDocText:null|string,patchStart:int,patchEnd:int}> $patches
     * @return list<array{line: int, delta: int}>
     */
    private function calculateLineShifts(string $content, array $patches): array
    {
        $patcher = new DocBlockPatcher();
        $shifts = [];

        foreach ($patches as $patch) {
            $patchStart = $patch['patchStart'];
            $patchEnd   = $patch['patchEnd'];
            $startLine = $this->countLineBreaks(substr($content, 0, max(0, $patchStart))) + 1;

            $oldSegment = '';
            if ($patchEnd >= $patchStart && $patchEnd >= 0) {
                $oldSegment = substr($content, $patchStart, $patchEnd - $patchStart + 1);
            }

            if ($patch['type'] === 'remove' && $patchEnd >= $patchStart && $patchEnd >= 0) {
                [$start, $length] = $patcher->getRemovalRange($content, $patchStart, $patchEnd);
                $oldSegment = substr($content, $start, $length);
            }

            $oldBreaks = $this->countLineBreaks($oldSegment);
            $newBreaks = 0;
            if ($patch['type'] === 'add' || $patch['type'] === 'update') {
                $newDocText = $patch['newDocText'];
                if ($newDocText !== null) {
                    $newBreaks = $this->countLineBreaks($newDocText);
                    if ($patch['type'] === 'add') {
                        $newBreaks += 1;
                    }
                }
            }

            $delta = $newBreaks - $oldBreaks;
            if ($delta !== 0) {
                $shifts[] = ['line' => $startLine, 'delta' => $delta];
            }
        }

        usort($shifts, fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        return $shifts;
    }

    private function countLineBreaks(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        return (int) preg_match_all(DocBlockPatcher::LINE_BREAK_REGEX, $text);
    }

    /**
     * Print usage instructions for this CLI utility.
     */
    private function printHelp(): void
    {
        $help = <<<'USAGE'
Usage:
  php vendor/bin/doc-block-doctor [options] [<path>]

Options:
  -h, --help                Display this help message and exit
  -v, --verbose             Enable verbose output (show each file being processed)
  -q, --quiet               Suppress all non-error output
  --read-dirs=DIRS          Comma-separated list of directories to read
  --write-dirs=DIRS         Comma-separated list of directories to update
  --trace-throw-origins     Replace @throws descriptions with origin locations and call chain
  --trace-throw-call-sites  Replace @throws descriptions with call site line numbers
  --ignore-annotated-throws Ignore existing @throws annotations when analyzing
  --simplify-use-statements Enable `use Foo\Bar\{Baz}` simplification (default)
  --no-simplify-use-statements Disable `use` statement simplification

Arguments:
  <path>           Path to a file or directory to process.
                   If omitted, defaults to the current working directory.

Description:
  DocBlockDoctor cleans up `@throws` annotations and optionally simplifies `use …{…}`
  statements in your PHP codebase. It statically analyzes each PHP file, gathers thrown exceptions
  (including those bubbled up from called methods/functions), and writes updated DocBlocks.

Examples:
  # Process the current directory (quiet mode)
  php vendor/bin/doc-block-doctor --quiet

  # Process a specific directory, with verbose logging
  php vendor/bin/doc-block-doctor --verbose /path/to/project

  # Show help
  php vendor/bin/doc-block-doctor --help

USAGE;

        echo $help . "\n";
    }
}
