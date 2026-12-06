<?php

namespace AlexanderPoellmann\LaravelZendesk\Enums;

enum UserRole: string
{
    case EndUser = 'end-user';
    case Agent = 'agent';
    case Admin = 'admin';
}

// The deprecated name exists as soon as this enum does. PHP does not autoload a class to check a
// type, so a parameter typed with the old name would otherwise reject UserRole::Agent until
// something else had loaded UserRoles. See UserRoles.php.
if (! enum_exists('AlexanderPoellmann\LaravelZendesk\Enums\UserRoles', false)) {
    class_alias(UserRole::class, 'AlexanderPoellmann\LaravelZendesk\Enums\UserRoles');
}
