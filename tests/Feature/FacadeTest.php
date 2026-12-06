<?php

use AlexanderPoellmann\LaravelZendesk\Facades\Zendesk as ZendeskFacade;
use AlexanderPoellmann\LaravelZendesk\Zendesk;

/**
 * The public instance methods of Zendesk as "name(type $param, …): return type", with class
 * names fully qualified, as the facade's @method tags must declare them.
 *
 * @return array<string, string>
 */
function zendeskPublicMethods(): array
{
    $type = static fn (?ReflectionType $type): string => match (true) {
        $type === null => 'mixed',
        $type instanceof ReflectionNamedType => ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '')
            .($type->isBuiltin() ? $type->getName() : '\\'.$type->getName()),
        default => (string) $type,
    };

    $methods = [];

    foreach ((new ReflectionClass(Zendesk::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isStatic() || $method->isConstructor()) {
            continue;
        }

        $parameters = array_map(
            fn (ReflectionParameter $parameter): string => $type($parameter->getType()).' $'.$parameter->getName(),
            $method->getParameters(),
        );
        $methods[$method->getName()] = $method->getName().'('.implode(', ', $parameters).'): '.$type($method->getReturnType());
    }

    ksort($methods);

    return $methods;
}

/**
 * The facade's @method static tags in the same form; generic array types count as array.
 *
 * @return array<string, string>
 */
function zendeskFacadeTags(): array
{
    preg_match_all(
        '/^\s*\*\s*@method\s+static\s+(\S+)\s+(\w+)\(([^()]*)\)/m',
        (string) (new ReflectionClass(ZendeskFacade::class))->getDocComment(),
        $matches,
        PREG_SET_ORDER,
    );

    $tags = [];

    foreach ($matches as [, $return, $name, $parameters]) {
        // Drop default values and generic array shapes: reflection knows neither.
        $parameters = preg_replace('/array(<(?:[^<>]|(?1))*>|\{[^}]*\})/', 'array', $parameters);
        $parameters = preg_replace('/\s*=\s*(\[\]|null|true|false|\'[^\']*\'|-?\d+)/', '', $parameters);
        $tags[$name] = "{$name}({$parameters}): {$return}";
    }

    ksort($tags);

    return $tags;
}

it('declares a @method tag for every public method of Zendesk, with its signature', function (): void {
    expect(zendeskFacadeTags())->toBe(zendeskPublicMethods());
});

it('marks the deprecated methods as deprecated in their tags', function (): void {
    $doc = (string) (new ReflectionClass(ZendeskFacade::class))->getDocComment();

    foreach ((new ReflectionClass(Zendesk::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isStatic() || $method->isConstructor()) {
            continue;
        }

        $deprecated = str_contains((string) $method->getDocComment(), '@deprecated');
        expect((bool) preg_match('/@method static \S+ '.$method->getName().'\(.*\) Deprecated: use /', $doc))
            ->toBe($deprecated, $method->getName());
    }
});
