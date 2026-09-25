<?php

namespace AlexanderPoellmann\LaravelZendesk\Enums;

enum Priorities: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';
}
