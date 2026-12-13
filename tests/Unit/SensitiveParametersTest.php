<?php

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Symfony\Component\Finder\Finder;

/*
 * A Response holds the request it answers, and both that request and a PendingRequest hold the
 * credentials. As an argument of any frame, one would put them into an exception's trace, so every
 * such parameter in src/ is marked, whether or not something in the method throws today.
 */

/** Whether the type is, or contains, Laravel's Response or PendingRequest. */
function holdsZendeskCredentials(?ReflectionType $type): bool
{
    return match (true) {
        $type instanceof ReflectionNamedType => is_a($type->getName(), Response::class, true) || is_a($type->getName(), PendingRequest::class, true),
        $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_any($type->getTypes(), holdsZendeskCredentials(...)),
        default => false,
    };
}

/**
 * Every method and function declared in src/, by name.
 *
 * @return array<string, ReflectionFunctionAbstract>
 */
function zendeskSourceFunctions(): array
{
    $root = (string) realpath(__DIR__.'/../../src');
    $functions = [];

    foreach (Finder::create()->files()->in($root)->name('*.php') as $file) {
        if ($file->getRelativePathname() === 'helpers.php') {
            continue;
        }

        $class = new ReflectionClass('AlexanderPoellmann\\LaravelZendesk\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/\\', '\\\\'));

        foreach ($class->getMethods() as $method) {
            if ($method->getFileName() === $class->getFileName()) {
                $functions[$class->getShortName().'::'.$method->getName()] = $method;
            }
        }
    }

    foreach (get_defined_functions()['user'] as $name) {
        $function = new ReflectionFunction($name);

        if (str_starts_with((string) $function->getFileName(), $root.DIRECTORY_SEPARATOR)) {
            $functions[$name] = $function;
        }
    }

    return $functions;
}

it('marks every Response and PendingRequest parameter as sensitive', function (): void {
    $marked = [];
    $unmarked = [];

    foreach (zendeskSourceFunctions() as $name => $function) {
        foreach ($function->getParameters() as $parameter) {
            if (! holdsZendeskCredentials($parameter->getType())) {
                continue;
            }

            if ($parameter->getAttributes(SensitiveParameter::class) === []) {
                $unmarked[] = "{$name}(\${$parameter->getName()})";
            } else {
                $marked[] = "{$name}(\${$parameter->getName()})";
            }
        }
    }

    expect($unmarked)->toBe([])
        // The search works: a nullable, a private and a static parameter are among those found.
        ->and($marked)->toContain('RetryPolicy::waitBeforeRetry($response)', 'RequestRunner::describe($response)', 'Deadline::limit($request)', 'ErrorMapper::requestId($response)');
});
