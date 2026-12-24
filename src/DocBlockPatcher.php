<?php

declare(strict_types=1);

namespace HenkPoley\DocBlockDoctor;

/**
 * Applies the patches collected by DocBlockUpdater to source text.
 *
 * Works on byte offsets only, so it does not depend on the encoding of the file.
 *
 * @psalm-type DocBlockPatch = array{type:string,node:\PhpParser\Node,newDocText:null|string,patchStart:int,patchEnd:int}
 */
final class DocBlockPatcher
{
    /**
     * Line breaks as PHP itself counts them. Unlike `\R` this never matches part
     * of a multibyte character, and unlike `\R` with the `u` modifier it does not
     * fail on source files that are not valid UTF-8.
     */
    public const LINE_BREAK_REGEX = '/\r\n|\n|\r/';

    /**
     * @param list<DocBlockPatch> $patches
     */
    public function apply(string $code, array $patches): string
    {
        $lineEnding = self::detectLineEnding($code);

        // Bottom to top, so the offsets of the patches still to be applied stay valid.
        usort($patches, static fn(array $a, array $b): int => $b['patchStart'] <=> $a['patchStart']);

        $newCode = $code;
        foreach ($patches as $patch) {
            if ($patch['type'] === 'remove') {
                [$start, $length] = $this->getRemovalRange($code, $patch['patchStart'], $patch['patchEnd']);
                $newCode = substr_replace($newCode, '', $start, $length);

                continue;
            }

            if ($patch['newDocText'] === null) {
                continue;
            }

            $start     = $patch['patchStart'];
            $lineStart = $this->findLineStart($code, $start);
            $prefix    = substr($code, $lineStart, $start - $lineStart);

            if (trim($prefix) === '') {
                // The DocBlock gets whole lines of its own, indented like the function below it.
                $indent = $this->getIndentAt($code, $patch['node']->getStartFilePos());
                $length = $patch['type'] === 'update' ? $patch['patchEnd'] - $lineStart + 1 : 0;
                $start  = $lineStart;
                $first  = $indent;
                $after  = '';
            } else {
                // Other code precedes it on the same line; leave that alone.
                $indent = $this->getIndentAt($code, $start);
                $length = $patch['type'] === 'update' ? $patch['patchEnd'] - $start + 1 : 0;
                $first  = '';
                $after  = $indent;
            }

            $replacement = $first . str_replace("\n", $lineEnding . $indent, $patch['newDocText']);
            if ($patch['type'] === 'add') {
                $replacement .= $lineEnding . $after;
            }

            $newCode = substr_replace($newCode, $replacement, $start, $length);
        }

        return $newCode;
    }

    /**
     * Range to delete for a DocBlock; the entire line(s) when nothing else is on there.
     *
     * @return array{0: int, 1: int} Start offset, and length
     */
    public function getRemovalRange(string $code, int $patchStart, int $patchEnd): array
    {
        $lineStart = $this->findLineStart($code, $patchStart);
        $length    = $patchEnd - $patchStart + 1;

        $isAloneBefore = trim(substr($code, $lineStart, $patchStart - $lineStart)) === '';
        if ($isAloneBefore && preg_match('/\G(?:\r\n|\n|\r)/', $code, $matches, 0, $patchEnd + 1) === 1) {
            return [$lineStart, $patchEnd + 1 + strlen($matches[0]) - $lineStart];
        }

        return [$patchStart, $length];
    }

    public static function detectLineEnding(string $code): string
    {
        if (strpos($code, "\r\n") !== false) {
            return "\r\n";
        }
        if (strpos($code, "\n") !== false) {
            return "\n";
        }

        return strpos($code, "\r") !== false ? "\r" : "\n";
    }

    private function findLineStart(string $code, int $offset): int
    {
        $before = substr($code, 0, $offset);
        $lf     = strrpos($before, "\n");
        $cr     = strrpos($before, "\r");

        return max($lf === false ? 0 : $lf + 1, $cr === false ? 0 : $cr + 1);
    }

    private function getIndentAt(string $code, int $offset): string
    {
        $lineStart = $this->findLineStart($code, $offset);

        return substr($code, $lineStart, strspn($code, " \t", $lineStart));
    }
}
