<?php

/*
 * Deprecated alias of Priority, kept until 1.0. Composer's PSR-4 autoloader loads this file when
 * code names Priorities before Priority has been loaded; Priority.php creates the alias in every
 * other case. Priorities::Normal === Priority::Normal.
 */

namespace AlexanderPoellmann\LaravelZendesk\Enums;

// Loading Priority creates the alias. Create it here only when Priority was declared without running
// its file, as opcache_compile_file() preloading does.
if (enum_exists(Priority::class) && ! enum_exists('AlexanderPoellmann\LaravelZendesk\Enums\Priorities', false)) {
    class_alias(Priority::class, 'AlexanderPoellmann\LaravelZendesk\Enums\Priorities');
}

trigger_error(
    'AlexanderPoellmann\LaravelZendesk\Enums\Priorities is deprecated and will be removed in 1.0; use AlexanderPoellmann\LaravelZendesk\Enums\Priority instead.',
    E_USER_DEPRECATED,
);

// @phpstan-ignore if.alwaysFalse (never runs: a declaration for IDEs and static analysis only)
if (false) {
    /**
     * Never declared: this stub shows IDEs and static analysis the deprecated name.
     *
     * @deprecated Use {@see Priority} instead; removed in 1.0.
     */
    enum Priorities: string
    {
        case Low = 'low';
        case Normal = 'normal';
        case High = 'high';
        case Urgent = 'urgent';
    }
}
