<?php

namespace AlexanderPoellmann\LaravelZendesk\Enums;

enum Priority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';
}

// The deprecated name exists as soon as this enum does. PHP does not autoload a class to check a
// type, so a parameter typed with the old name would otherwise reject Priority::High until
// something else had loaded Priorities. See Priorities.php.
if (! enum_exists('AlexanderPoellmann\LaravelZendesk\Enums\Priorities', false)) {
    class_alias(Priority::class, 'AlexanderPoellmann\LaravelZendesk\Enums\Priorities');
}
