<?php

declare(strict_types=1);

namespace WPLokerBJM\Core\Container\Support\WPHooks\Debug;

use Spatie\Backtrace\{Backtrace, Frame};

/**
 * Captures compact backtraces for logging.
 *
 * Development-only diagnostics.
 *
 * @internal
 */
final class WPHooksBacktrace
{
    /**
     * @return list<string>
     */
    public static function capture(
        int $limit = 30,
    ): array {
        $backtrace = Backtrace::create()
            ->trimFilePaths()
            ->limit(max(0, $limit));

        $frames = $backtrace->frames();

        return array_map(
            static fn(Frame $frame): string => sprintf(
                '%s:%d %s()',
                $frame->trimmedFilePath ?? $frame->file ?? '[internal]',
                $frame->lineNumber ?? 0,
                $frame->class !== null
                    ? "{$frame->class}::{$frame->method}"
                    : $frame->method,
            ),
            $frames,
        );
    }
}
