<?php

/*
 * Deprecated alias of UserRole, kept until 1.0. Composer's PSR-4 autoloader loads this file when
 * code names UserRoles before UserRole has been loaded; UserRole.php creates the alias in every
 * other case. UserRoles::Agent === UserRole::Agent.
 */

namespace AlexanderPoellmann\LaravelZendesk\Enums;

// Loading UserRole creates the alias. Create it here only when UserRole was declared without running
// its file, as opcache_compile_file() preloading does.
if (enum_exists(UserRole::class) && ! enum_exists('AlexanderPoellmann\LaravelZendesk\Enums\UserRoles', false)) {
    class_alias(UserRole::class, 'AlexanderPoellmann\LaravelZendesk\Enums\UserRoles');
}

trigger_error(
    'AlexanderPoellmann\LaravelZendesk\Enums\UserRoles is deprecated and will be removed in 1.0; use AlexanderPoellmann\LaravelZendesk\Enums\UserRole instead.',
    E_USER_DEPRECATED,
);

// @phpstan-ignore if.alwaysFalse (never runs: a declaration for IDEs and static analysis only)
if (false) {
    /**
     * Never declared: this stub shows IDEs and static analysis the deprecated name.
     *
     * @deprecated Use {@see UserRole} instead; removed in 1.0.
     */
    enum UserRoles: string
    {
        case EndUser = 'end-user';
        case Agent = 'agent';
        case Admin = 'admin';
    }
}
