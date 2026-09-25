<?php

namespace AlexanderPoellmann\LaravelZendesk\Contracts;

use Zendesk\API\HttpClient;

interface ZendeskClientFactory
{
    public function anonymous(): HttpClient;

    public function authenticated(): HttpClient;
}
