<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

/**
 * Value object holding command line options for the application.
 */
class ApplicationOptions
{
    public bool $verbose = false;

    public bool $quiet = false;

    public bool $traceOrigins = false;

    public bool $traceCallSites = false;

    public bool $ignoreAnnotatedThrows = false;

    public bool $simplifyUseStatements = true;

    public string $rootDir = '';

    /** @var string[]|null */
    public ?array $readDirs = null;

    /** @var string[]|null */
    public ?array $writeDirs = null;

    /** Whether vendor/ may be modified, only when the user asked for specific directories. */
    public bool $writeVendor = false;

    /**
     * Whether everything thrown deep inside of vendor/ is relevant, or only what the
     * called vendor function itself documents or throws.
     */
    public bool $deepVendorThrows = true;

    /** Whether to only add the exceptions that a function throws itself, not those of the functions it calls. */
    public bool $onlyDirectThrows = false;

    /** Whether data of an unknown type may be of any class that is Arrayable and such. */
    public bool $includeUnknownData = false;
}
