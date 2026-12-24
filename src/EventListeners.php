<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

use PhpParser\Node;

/**
 * Tells what Laravel's event dispatcher will not do for a certain event, going by the classes
 * that could be a listener for it.
 *
 * Laravel itself dispatches events for about everything, e.g. each query that is executed. Without
 * this, all of those seem to possibly broadcast, and use the queue.
 */
final class EventListeners
{
    public const DISPATCHER = 'Illuminate\\Events\\Dispatcher';

    private AstUtils $astUtils;

    private TypeFacts $typeFacts;

    /** @var array<string, list<string>> */
    private array $unreachable = [];

    /** @var list<array{type: Node|null, file: string, class: string, isQueued: bool}>|null */
    private ?array $candidates = null;

    public function __construct(AstUtils $astUtils, TypeFacts $typeFacts)
    {
        $this->astUtils  = $astUtils;
        $this->typeFacts = $typeFacts;
    }

    /**
     * @param string $event The exact class of the event
     * @return list<string> Keys of the methods of the dispatcher that will not be called
     */
    public function getUnreachable(string $event): array
    {
        if (isset($this->unreachable[$event])) {
            return $this->unreachable[$event];
        }

        $unreachable = [];
        if ($this->typeFacts->isInstanceOf(['new:' . $event], 'Illuminate\\Contracts\\Broadcasting\\ShouldBroadcast') === false) {
            $unreachable[] = self::DISPATCHER . '::broadcastEvent';
        }
        $isQueued  = false;
        $isHandled = false;
        foreach ($this->getCandidates() as $candidate) {
            $type = $candidate['type'] === null ? null : $this->typeFacts->fromType($candidate['type'], $candidate['file'], $candidate['class'], $candidate['class']);
            foreach (TypeFacts::getClasses($type) ?? [$event] as $class) {
                if ($this->typeFacts->isInstanceOf(['new:' . $event], $class) !== false) {
                    $isHandled = true;
                    $isQueued  = $isQueued || $candidate['isQueued'];
                }
            }
        }
        if (!$isQueued) {
            $unreachable[] = self::DISPATCHER . '::createQueuedHandlerCallable';
        }
        if (!$isHandled) {
            $unreachable[] = self::DISPATCHER . '::createClassListener';
        }

        return $this->unreachable[$event] = $unreachable;
    }

    /**
     * Methods that might handle an event, with the type of the event.
     *
     * @return list<array{type: Node|null, file: string, class: string, isQueued: bool}>
     */
    private function getCandidates(): array
    {
        if ($this->candidates !== null) {
            return $this->candidates;
        }
        $this->candidates = [];
        foreach (GlobalCache::getAstNodeMap() as $key => $func) {
            $class = Scope::getDeclaringClass($key);
            $event = $func->params[0] ?? null;
            if ($class === null || $event === null || !$func instanceof Node\Stmt\ClassMethod || !$func->isPublic()) {
                continue;
            }
            $file     = GlobalCache::getFilePathForKey($key) ?? '';
            $isQueued = $this->astUtils->isSubclassUsingCache($class, 'Illuminate\\Contracts\\Queue\\ShouldQueue');
            $isVendor = strpos($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) !== false;
            // Event subscribers can use any method
            $isUsual  = in_array($func->name->toLowerString(), ['handle', '__invoke'], true) || GlobalCache::findAstNodeKey($class . '::subscribe') !== null;
            $type     = $event->type;
            if ($type === null || $type instanceof Node\Identifier) {
                // Accepts anything, or no objects at all
                $mayBeObject = $type === null || in_array($type->toLowerString(), ['object', 'mixed'], true);
                if (!$mayBeObject || !$isUsual || ($isVendor && !$isQueued)) {
                    continue;
                }
                $type = null;
            } elseif (!$isUsual && $isVendor && !$isQueued) {
                // Packages use an object, or closure, as the listener for these
                continue;
            }
            $this->candidates[] = ['type' => $type, 'file' => $file, 'class' => $class, 'isQueued' => $isQueued];
        }

        return $this->candidates;
    }
}
