<?php

use AlexanderPoellmann\LaravelZendesk\Zendesk;

if (! function_exists('zendesk')) {
    function zendesk(): Zendesk
    {
        return app(Zendesk::class);
    }
}
