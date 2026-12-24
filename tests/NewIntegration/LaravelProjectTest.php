<?php
declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor\Tests\NewIntegration;

/**
 * A project laid out like Laravel, with a minimal imitation of the framework.
 */
class LaravelProjectTest extends ProjectTestCase
{
    private const FRAMEWORK = 'vendor/laravel/framework/src/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('composer.json', '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        $this->write(self::FRAMEWORK . 'helpers.php', <<<'PHP'
        <?php
        if (!function_exists('abort')) {
            /** @throws \Vendor\HttpException */
            function abort($code) { app()->abort($code); }
        }
        function throw_if($condition, $exception = 'RuntimeException') { if ($condition) { throw is_string($exception) ? new \RuntimeException() : $exception; } }
        function app($abstract = null) {}
        function resolve($abstract) {}
        function undocumented() { (new \Vendor\Internal())->run(); }
        PHP);
        $this->write(self::FRAMEWORK . 'Vendor.php', <<<'PHP'
        <?php
        namespace Vendor;
        class HttpException extends \RuntimeException {}
        class InternalException extends \RuntimeException {}
        class Internal { public function run() { throw new InternalException(); } }
        class Manager { /** @throws \Throwable */ public function transaction($c) {} }
        PHP);
        $this->write(self::FRAMEWORK . 'Facades.php', <<<'PHP'
        <?php
        namespace Illuminate\Support\Facades;
        abstract class Facade { public static function __callStatic($m, $a) {} }
        /** @see \Vendor\Manager */
        class DB extends Facade { protected static function getFacadeAccessor() { return 'db'; } }
        PHP);
        $this->write(self::FRAMEWORK . 'Eloquent.php', <<<'PHP'
        <?php
        namespace Illuminate\Database\Eloquent;
        class ModelNotFoundException extends \RuntimeException { /** @return $this */ public function setModel($m) {} }
        abstract class Model {
            /** @return \Illuminate\Database\Eloquent\Builder<static> */
            public static function query() {}
            public static function __callStatic($m, $a) {}
        }
        class QueryBuilder { public function sum() { throw new \OverflowException(); } /** @return $this */ public function limit($n) {} }
        /**
         * @template TModel of Model
         * @mixin QueryBuilder
         */
        class Builder {
            /** @return $this */
            public function where($c) {}
            /** @return TModel */
            public function firstOrFail() { throw (new ModelNotFoundException)->setModel('x'); }
        }
        PHP);
        $this->write(self::FRAMEWORK . 'Http.php', <<<'PHP'
        <?php
        namespace Illuminate\Http;
        class Request {}
        PHP);
        $this->write(self::FRAMEWORK . 'Validation.php', <<<'PHP'
        <?php
        namespace Illuminate\Validation;
        class ValidationException extends \Exception {}
        class Validator { /** @throws \Illuminate\Validation\ValidationException */ public function validate() {} }
        PHP);
        $this->write('app/Models/Order.php', <<<'PHP'
        <?php
        namespace App\Models;
        class Order extends \Illuminate\Database\Eloquent\Model {
            public function scopePaid($query) { throw new \DomainException(); }
            public function pay() { throw new \App\PaymentFailed(); }
        }
        PHP);
        // Sorted after the files that use it, which should not matter
        $this->write('app/PaymentFailed.php', "<?php\nnamespace App;\nclass PaymentFailed extends \\RuntimeException {}\n");
        $this->write('app/Facades/Pay.php', <<<'PHP'
        <?php
        namespace App\Facades;
        class Pay extends \Illuminate\Support\Facades\Facade { protected static function getFacadeAccessor() { return \App\Gateway::class; } }
        PHP);
        $this->write('app/Gateway.php', "<?php\nnamespace App;\nclass Gateway {\n    public function charge() { throw new PaymentFailed(); }\n}\n");
        $this->write('app/Service.php', <<<'PHP'
        <?php
        namespace App;
        use App\Models\Order;
        use Illuminate\Http\Request;
        use Illuminate\Support\Facades\DB;
        class Service {
            public function __construct(private Gateway $gateway) {}
            public function helper() { abort(404); }
            public function throwIf($x) { throw_if($x, PaymentFailed::class); }
            public function throwIfMessage($x) { throw_if($x, 'Oops'); }
            public function container() { app(Gateway::class)->charge(); }
            public function resolved() { $g = resolve(Gateway::class); $g->charge(); }
            public function ownFacade() { Facades\Pay::charge(); }
            public function frameworkFacade() { DB::transaction(fn () => $this->gateway->charge()); }
            public function model($id) { return Order::where($id)->firstOrFail(); }
            public function query($id) { return Order::query()->limit(1)->where($id)->firstOrFail(); }
            public function foundModel($id) { $order = Order::where($id)->firstOrFail(); $order->pay(); }
            public function mixin() { return Order::where(1)->sum(); }
            public function scope() { return Order::paid(); }
            public function closureParameter($orders) { $orders->each(function (Order $o) { $o->pay(); }); }
            public function macro(Request $r) { $r->validate([]); }
            public function nullsafe(?Gateway $g) { $g?->charge(); }
            public function union(Gateway|Order $x) { $x->charge(); }
            public function conditional($x) { try { $this->gateway->charge(); } catch (\Exception $e) { if ($x) { report($e); } throw $e; } }
            public function logged() { try { $this->gateway->charge(); } catch (\Throwable $e) { report($e); throw $e; } }
            public function swallowed() { try { $this->gateway->charge(); } catch (\Throwable $e) { report($e); } }
            public function deep() { undocumented(); }
        }
        PHP);
    }

    public function testFindsExceptionsThroughLaravelIndirections(): void
    {
        $vendorBefore = $this->read(self::FRAMEWORK . 'Vendor.php');

        $this->runDoctor();

        $notFound = 'Illuminate\\Database\\Eloquent\\ModelNotFoundException';
        $expected = [
            'helper'           => ['Vendor\\HttpException'],
            'throwIf'          => ['App\\PaymentFailed'],
            'throwIfMessage'   => ['RuntimeException'],
            'container'        => ['App\\PaymentFailed'],
            'resolved'         => ['App\\PaymentFailed'],
            'ownFacade'        => ['App\\PaymentFailed'],
            'frameworkFacade'  => ['App\\PaymentFailed', 'Throwable'],
            'model'            => [$notFound],
            'query'            => [$notFound],
            'foundModel'       => ['App\\PaymentFailed', $notFound],
            'mixin'            => ['OverflowException'],
            'scope'            => ['DomainException'],
            'closureParameter' => ['App\\PaymentFailed'],
            'macro'            => ['Illuminate\\Validation\\ValidationException'],
            'nullsafe'         => ['App\\PaymentFailed'],
            'union'            => ['App\\PaymentFailed'],
            'conditional'      => ['App\\PaymentFailed', 'Exception'],
            'logged'           => ['App\\PaymentFailed', 'Throwable'],
            'swallowed'        => [],
            'deep'             => ['Vendor\\InternalException'],
        ];
        $actual = [];
        foreach (array_keys($expected) as $function) {
            $actual[$function] = $this->throwsOf('app/Service.php', $function);
        }
        $this->assertSame($expected, $actual);
        $this->assertSame($vendorBefore, $this->read(self::FRAMEWORK . 'Vendor.php'), 'vendor/ must not be modified');
    }

    public function testDocumentedVendorThrowsOnly(): void
    {
        $this->runDoctor('--vendor-throws=documented');

        $this->assertSame([], $this->throwsOf('app/Service.php', 'deep'));
        $this->assertSame(['Vendor\\HttpException'], $this->throwsOf('app/Service.php', 'helper'));
    }

    public function testExceptionsAreNotCombinedIntoTheirParent(): void
    {
        $this->write('app/All.php', <<<'PHP'
        <?php
        namespace App;
        class All {
            private Gateway $gateway;
            public function parent() { throw new \RuntimeException(); }
            public function root() { throw new \Exception(); }
            /** @throws \Throwable */
            public function everything() { $this->root(); $this->parent(); $this->gateway->charge(); }
        }
        PHP);

        $this->runDoctor();

        $this->assertSame(['App\\PaymentFailed', 'Exception', 'RuntimeException', 'Throwable'], $this->throwsOf('app/All.php', 'everything'));
    }
}
