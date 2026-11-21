<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Debug;

use WPLokerBJM\Shared\Utilities\SharedUtils;

/**
 * Compact backtrace capture for unexpected hook removals.
 * Development-only diagnostics: callers must gate capture behind {@see SharedUtils::isDevelopment()}
 *
 * @internal
 */
final class RemovalTrace
{
    /**
     * @return list<string> Human-readable frames, newest call first.
     */
    public static function capture(int $limit = 30): array
    {
        $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, $limit);
        $trace = [];

        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;
            $class = $frame['class'] ?? null;
            $function = $frame['function'] ?? null;
            $type = $frame['type'] ?? null;

            $location = $file !== null
                ? $file . ($line !== null ? ':' . $line : '')
                : '[internal]';
            $callable = $class !== null
                ? $class . $type . $function
                : (string) $function;

            $trace[] = $location . ' ' . $callable . '()';
        }

        return $trace;
    }
}
