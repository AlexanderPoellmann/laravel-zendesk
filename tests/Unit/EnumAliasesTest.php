<?php

use AlexanderPoellmann\LaravelZendesk\Enums\Priorities;
use AlexanderPoellmann\LaravelZendesk\Enums\Priority;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRole;
use AlexanderPoellmann\LaravelZendesk\Enums\UserRoles;
use Symfony\Component\Process\Process;

/*
 * Priorities and UserRoles are deprecated aliases of Priority and UserRole until 1.0.
 * Autoloading happens once per process, so the deprecation itself is tested in a fresh PHP process.
 */

function legacyPriority(Priorities $priority): Priorities
{
    return $priority;
}

function legacyUserRole(?UserRoles $role = null): ?UserRoles
{
    return $role;
}

/**
 * Run the code in a new PHP process with the package autoloaded. Returns the value the code
 * returns and the E_USER_DEPRECATED messages the process triggered.
 *
 * @return array{deprecations: list<string>, result: mixed}
 */
function runInFreshProcess(string $code): array
{
    $script = tempnam(sys_get_temp_dir(), 'zendesk-enum-');
    $autoload = var_export(realpath(__DIR__.'/../../vendor/autoload.php'), true);
    file_put_contents($script, <<<PHP
        <?php

        namespace AlexanderPoellmann\LaravelZendesk\Enums;

        require {$autoload};

        \$deprecations = [];
        set_error_handler(function (int \$level, string \$message) use (&\$deprecations): bool {
            \$deprecations[] = \$message;

            return true;
        }, E_USER_DEPRECATED);

        \$result = (function () { {$code} })();

        echo json_encode(['deprecations' => \$deprecations, 'result' => \$result]);
        PHP);

    try {
        $process = new Process([PHP_BINARY, $script]);
        $process->mustRun();
    } finally {
        unlink($script);
    }

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('resolves the old names to the same cases', function (): void {
    expect(Priorities::Normal)->toBe(Priority::Normal)
        ->and(Priorities::Urgent === Priority::Urgent)->toBeTrue()
        ->and(UserRoles::Agent)->toBe(UserRole::Agent)
        ->and(Priorities::cases())->toBe(Priority::cases())
        ->and(UserRoles::from('end-user'))->toBe(UserRole::EndUser)
        ->and(Priorities::class)->not->toBe(Priority::class)
        ->and((new ReflectionClass(Priorities::class))->getName())->toBe(Priority::class)
        ->and((new ReflectionClass(UserRoles::class))->getName())->toBe(UserRole::class);
});

it('accepts the new cases where the old names are type hints', function (): void {
    expect(legacyPriority(Priority::High))->toBe(Priority::High)
        ->and(legacyUserRole(UserRole::Admin))->toBe(UserRole::Admin)
        ->and(Priority::Low instanceof Priorities)->toBeTrue();
});

it('triggers one deprecation per old name when it is first loaded', function (): void {
    $run = runInFreshProcess(<<<'CODE'
        $same = Priorities::Normal === Priority::Normal;
        $high = Priorities::High;
        $roles = [UserRoles::Agent, UserRoles::Admin];
        enum_exists(Priorities::class);
        enum_exists(UserRoles::class);

        return $same && $high === Priority::High && $roles === [UserRole::Agent, UserRole::Admin];
        CODE);

    expect($run['result'])->toBeTrue()
        ->and($run['deprecations'])->toBe([
            'AlexanderPoellmann\LaravelZendesk\Enums\Priorities is deprecated and will be removed in 1.0; use AlexanderPoellmann\LaravelZendesk\Enums\Priority instead.',
            'AlexanderPoellmann\LaravelZendesk\Enums\UserRoles is deprecated and will be removed in 1.0; use AlexanderPoellmann\LaravelZendesk\Enums\UserRole instead.',
        ]);
});

it('accepts a new case for an old type hint before anything named the old enum', function (): void {
    // PHP does not autoload a class to check a type, so Priority.php creates the alias itself.
    // The old name was never autoloaded here, so no deprecation is triggered.
    $run = runInFreshProcess(<<<'CODE'
        $legacy = fn (Priorities $priority, UserRoles $role): string => $priority->value.' '.$role->value;

        return $legacy(Priority::Urgent, UserRole::EndUser);
        CODE);

    expect($run)->toBe(['deprecations' => [], 'result' => 'urgent end-user']);
});

it('does not trigger a deprecation when only the new names are used', function (): void {
    $run = runInFreshProcess(<<<'CODE'
        return [Priority::Normal->value, UserRole::Agent->value];
        CODE);

    expect($run)->toBe(['deprecations' => [], 'result' => ['normal', 'agent']]);
});

it('declares the old names as deprecated for IDEs and static analysis', function (string $file, string $enum): void {
    $source = file_get_contents(__DIR__."/../../src/Enums/{$file}.php");

    expect($source)->toMatch('/if \(false\) \{\s*\/\*\*.*@deprecated Use \{@see '.$enum.'\} instead; removed in 1\.0\..*\*\/\s*enum '.$file.': string/s');
})->with([['Priorities', 'Priority'], ['UserRoles', 'UserRole']]);
