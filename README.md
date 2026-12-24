# DocBlockDoctor for PHP

It cleans up the `@throws` exception PhpDoc annotations for functions throughout your codebase using static analysis.

Something of a longstanding gap in the PHP tooling. The best tooling would not bubble exceptions through the call chain once it encountered a super class such as \Throwable, that everything inherits from. Since inheritance _kind of_ means you may ignore specialisation. Except of course, highly specific exceptions can be useful to properly inform the end user. Specific cases can be notified of fixed. Very generic cases have no solution except noting that something failed. Don't know what, but it's broken. PhpStorm has a habit of dumping duplicates in your docblock if multiple calls throw the same exception class. Which you then tediously need to clean up. This effectively meant nearly nobody really properly uses exceptions in the PHP ecosystem.

Oh, and it also cleans up `use Foo\Bar\{Baz};` statements to `use Foo\Bar\Baz;`.

Vibe coded this into existence with Google Gemini Pro 2.5, and OpenAI o4-mini-high, and of course some experience with PHP. Code is probably a mess.

## Installing

This package is currently not in the Composer repository.

Add the GitHub repository as a source:

```shell
php composer config repositories.phpdocdoctor vcs https://github.com/HenkPoley/PhpDocBlockDoctor
php composer require henk-poley/doc-block-doctor:dev-main
```

Or add to your `composer.json`:

```json
{
	"require": {
		"henk-poley/doc-block-doctor": "dev-main"
	},
	"repositories": [
		{
			"type": "vcs",
			"url": "https://github.com/HenkPoley/PhpDocBlockDoctor"
		}
	]
}
```

## Commandline syntax

```shell
php ./vendor/bin/doc-block-doctor [options] <path>

Options:
  -h, --help         Display the help message and exit
  -v, --verbose      Show each file being processed
  -q, --quiet        Suppress all non-error output
  --read-dirs=DIRS   Comma-separated list of directories to read when gathering info (default: src, tests, vendor, and the autoload directories in composer.json, otherwise <path>)
  --write-dirs=DIRS  Comma-separated list of directories that may be modified (default: src, and the autoload directories in composer.json, otherwise the read directories except vendor)
  --trace-throw-origins  Replace @throws descriptions with origin locations and call chain
  --trace-throw-call-sites  Replace @throws descriptions with call site line numbers
  --ignore-annotated-throws Ignore existing @throws annotations when analyzing
  --throws=all       Include what the called functions throw (default)
  --throws=direct    Only add what a function throws itself, or a function of PHP that it calls
  --vendor-throws=all  Include everything thrown deep inside of vendor/ (default)
  --vendor-throws=documented  Only include what the called vendor function itself documents or throws, for less detail and memory use
  --unknown-data=ignore  Leave out what data of an unknown type might throw, `--verbose` lists where that is (default)
  --unknown-data=all  Assume that data of an unknown type may be of any class that is Arrayable, Jsonable, Stringable, and such, and that `vendor/` may pass invalid arguments to PHP
  --simplify-use-statements Enable `use Foo\Bar\{Baz}` simplification (default)
  --no-simplify-use-statements Disable `use` statement simplification
```

Exits with status 2 when given an unknown option, or a path that does not exist.

## Result

```php
/**
 * <first everything else>
 * 
 * @throws \All\Your\SpecificExceptions Then an empty line and, all the `@throws` as Fully Qualified Class Name (FQCN) plus their description.
 * @throws \Throwable Even if you annotate a super class like \Exception, it will *still* add all the specific exceptions you can expect to catch as well. 
 */
```

Thrown exceptions and `@throws` annotations bubble up along the call chain. It tracks direct function calls, function calls from object variables, and class instantiation. It sorts the exceptions, and de-duplicates them. Exception classes that do not exist, do not propagate along the call chain.

A DocBlock that already lists exactly the right exceptions is left as it is, whatever the order, layout, or notation of the class names. Except with the `--trace-…` options, since these replace the descriptions.

It cannot track runtime dynamically attached class functions. To compensate it normally believes any `@throws` that are already annotated. Sadly the `@method` annotation for "Laravel Facade"-like cannot specify thrown exceptions, it is not in the spec, so good luck. With the `--ignore-annotated-throws` option you can disable this behaviour and clean out stale annotations.

Exceptions are never combined into their parent class. If a function may throw both `\Exception` and something that extends it, both are listed. And after `catch (\Throwable $e) { report($e); throw $e; }` you still get the specific exceptions from within the `try`.

When that is too much, for example to propose to a project that you contribute to, use `--throws=direct`. That only adds the exceptions of a `throw` in the function itself, and of the functions of PHP that it calls. So each can be verified by just looking at that function. Existing annotations stay. Since it does not tell what the called functions throw, a `catch (\Throwable $e) { throw $e; }` is just a `\Throwable` then.

## PHP itself

The exceptions of PHP's own functions and classes are included, such as a `\JsonException`, `\PDOException`, or `\Random\RandomException`. Only when these may occur the way you call it: `json_decode()` needs the `JSON_THROW_ON_ERROR` flag for that, while `intdiv($x, 2)` and `new \DateTimeZone('UTC')` are always fine. It depends on the version of PHP that you run this with. For instance `new \DateTime($x)` throws a `\DateMalformedStringException` since PHP 8.3, and just an `\Exception` before that.

Libraries in `vendor/` are trusted to pass valid arguments to PHP. So you do not get a `\ValueError`, `\DivisionByZeroError` and such from within these, except for the `\ValueError` of an enum that does not have the value. Use `--unknown-data=all` to include these. In your own code they are always included, unless the argument is known to be fine.

The list is derived from [phpstorm-stubs](https://github.com/JetBrains/phpstorm-stubs) (Apache License 2.0), with corrections. That is not complete, especially for `\ValueError`. See `tools/generate-php-throws.php` on how to update it. Operators are not covered, such as the `\DivisionByZeroError` of `1 / $x`.

## Laravel

Run it from the root of your project, without any options. It reads the directories to update from `composer.json`, so that includes `app/`. It never modifies `vendor/`, unless you include that in `--write-dirs`.

It follows calls through:

* Facades, via their `getFacadeAccessor()` when that returns a class name, and otherwise via `@see`.
* The container: `app(Foo::class)`, `resolve(Foo::class)`, `app()->make(Foo::class)`, and `App::make(Foo::class)`.
* Eloquent: `User::where(…)->firstOrFail()`, local scopes, and methods on the model that a query returns.
* `throw_if()`, `throw_unless()`, `abort()`, and `$request->validate()`.

It does not know about bindings in your service providers, other macros, what your event listeners throw, queued jobs, or route model binding. Interfaces get the exceptions of all their implementations in your own code.

By default you get every exception that may come out of the framework, except for those that provably cannot occur the way you call it. For instance `abort(404)` only throws a `NotFoundHttpException`, and `collect([1])` throws nothing. This goes by:

- the types of arguments, including literal values, and the checks on those such as `is_array()`, `instanceof`, and early returns;
- the class of `$this`, so methods that are overridden do not count;
- which listeners exist, for events of a known class;
- `Event::fake()`, `Carbon::setTestNow()` and such only being used by tests.

Types that are only known from an annotation may be wrong. These are used to rule out calls, but never a `throw` that is right there in the function. An existing `@throws` is only ignored for a call, when it is known where the exception comes from and that cannot be reached. The ones on your own functions always stay, use `--ignore-annotated-throws` to get rid of outdated ones. That includes those of a class that cannot be found, for which you get a warning. Unless the class only moved to another namespace, then the description moves along.

The type of data is not always known. When it is not, `$anything->toArray()` could throw whatever any `Arrayable` class may throw, which is mostly noise. So by default that is left out, and you only get those exceptions when the class is known. This may hide something real, for instance the `DecryptException` of an encrypted attribute may be missing for a collection of models. The tool tells how many of your functions this concerns, and `--verbose` lists the places. Most will be in the framework, where the type got lost along the way. For those in your own code, adding types helps. Use `--unknown-data=all` to include everything instead.

What remains can still be a lot, about anything that uses the database for example. With `--vendor-throws=documented`, functions in `vendor/` only contribute the exceptions that they document or throw themselves. That is far shorter, but also hides specific exceptions such as the `QueryException` behind a `DB::transaction()`.

On a large application `--trace-throw-origins` may need more than the default limit of 3 GB of memory. Use `php -d memory_limit=-1 vendor/bin/doc-block-doctor` to lift that.

## Dependencies

Uses `nikic/php-parser` AST parser for PHP.

DocBlockDoctor runs on PHP 7.4 and higher, the minimum for `nikic/php-parser` 5.x.
The tests and other development tools need at least PHP 8.2.

## Backstory

Had a crashing "single"-sign-on system that uses customisations of [SimpleSAMLphp](https://github.com/simplesamlphp/simplesamlphp). Found out that the project has the common PHP problem that the `@throws` annotations were not maintained, and thus the developers were not able to properly catch exceptions. After grappling with it for a bit, I wrote this to clean that up, and then thought it might be useful for others.

## TODO

* Handle more of the runtime injection that Laravel does, such as service provider bindings (`$this->app->bind(Contract::class, Implementation::class)`) and macros.
* Reduce the unknown data (see `--verbose`), so more code can be proven to never execute. To start with `data_get()` when the keys are known, and the types within collections.
* Extend what is known about PHP itself: operators (`1 / $x`, `$x % 0`), a `match` without a matching arm, and the `\ValueError`s that phpstorm-stubs does not mention.
* Find some new repos to test on. So far: SimpleSAMLphp (a while ago), [Koel](https://github.com/koel/koel), a fresh Laravel application, and the tests of PHP itself.
