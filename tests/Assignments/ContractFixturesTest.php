<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Permissions\DataTransferObjects\Assignment;
use RoundlyConsulting\Permissions\Exceptions\PermissionDoesNotExist;
use RoundlyConsulting\Permissions\Exceptions\PermissionException;
use RoundlyConsulting\Permissions\Exceptions\RoleDoesNotExist;
use RoundlyConsulting\Permissions\Facades\Permissions;
use RoundlyConsulting\Permissions\Support\ScopeReference;
use RoundlyConsulting\Permissions\Support\Scopes;
use RoundlyConsulting\Permissions\Tests\Fixtures\Project;
use RoundlyConsulting\Permissions\Tests\Fixtures\Team;
use RoundlyConsulting\Permissions\Tests\Fixtures\Tenant;
use RoundlyConsulting\Permissions\Tests\Fixtures\User;

/*
 * The contract fixtures the Rust twin (permissions-for-rust-laravel) copies byte-identical: the
 * SQLite schema, the authorization verdicts of one fixed scenario, the stored assignment rows,
 * the fingerprint vectors and the exception messages. Run with PERMISSIONS_WRITE_CONTRACT=1 to
 * rewrite them. Only the default key types on SQLite produce them.
 *
 * Morph aliases (`user`, `project`, `tenant`, `team`) stand for the morph names a Rust host gives
 * its models, so the stored rows and fingerprints are the same in both languages.
 */

function permissionsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('PERMISSIONS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function permissionsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** @return array{type: string, id: int}|null */
function permissionsContractScope(?Model $scope): ?array
{
    return $scope === null ? null : ['type' => $scope->getMorphClass(), 'id' => (int) $scope->getKey()];
}

/** @return list<string> */
function permissionsContractSorted(iterable $names): array
{
    $names = [...$names];
    sort($names, SORT_STRING);

    return array_values($names);
}

beforeEach(function (): void {
    $this->morphMap = Relation::morphMap();

    if (Schema::getConnection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }

    Relation::morphMap([
        'user' => User::class,
        'project' => Project::class,
        'tenant' => Tenant::class,
        'team' => Team::class,
    ]);
});

afterEach(function (): void {
    Relation::morphMap($this->morphMap, false);
    Permissions::resolveRoleOwnerUsing(null);
    Permissions::resolveScopeUsing(null);
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['permissions', 'roles', 'permission_role', 'model_roles', 'model_permissions', 'role_assignments', 'permission_assignments'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    permissionsContract('schema.sqlite.json', permissionsContractJson($tables));
});

it('matches the verdicts, rows and assignments contract fixtures', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));

    foreach (['posts.view', 'posts.edit', 'posts.delete', 'reports.export', 'billing.manage'] as $name) {
        Permissions::permission($name);
    }

    Permissions::role('viewer')->givePermissionTo('posts.view');
    Permissions::role('editor')->givePermissionTo('posts.view', 'posts.edit');
    Permissions::role('admin')->givePermissionTo('posts.view', 'posts.edit', 'posts.delete', 'reports.export', 'billing.manage');

    $tenantOne = Tenant::query()->create(['name' => 'one']);
    $tenantTwo = Tenant::query()->create(['name' => 'two']);
    $projectOne = Project::query()->create(['name' => 'one', 'tenant_id' => $tenantOne->getKey()]);
    $projectTwo = Project::query()->create(['name' => 'two', 'tenant_id' => $tenantTwo->getKey()]);
    $team = Team::query()->create(['name' => 'same id as project one']);

    Permissions::owner($tenantOne)->role('reviewer')->givePermissionTo('posts.delete');
    Permissions::owner($tenantTwo)->role('reviewer')->givePermissionTo('reports.export');
    Permissions::resolveRoleOwnerUsing(static fn (Model $scope): ?Model => $scope instanceof Project ? $scope->tenant : null);

    $ada = User::query()->create(['name' => 'ada']);
    $bob = User::query()->create(['name' => 'bob']);
    $cy = User::query()->create(['name' => 'cy']);

    $ada->assignRole('viewer');
    $ada->givePermissionTo('reports.export');
    Permissions::for($ada)->in($projectOne)->until(CarbonImmutable::parse('2026-03-11 00:00:00', 'UTC'))->assignRole('editor');
    Permissions::for($ada)->in($team)->from(CarbonImmutable::parse('2026-03-12 00:00:00', 'UTC'))->assignRole('admin');
    Permissions::for($ada)
        ->between(CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC'), CarbonImmutable::parse('2026-03-15 00:00:00', 'UTC'))
        ->givePermissionTo('billing.manage');

    Permissions::for($bob)->in($projectOne)->assignRole('reviewer');
    Permissions::for($bob)->in($tenantTwo)->assignRole('reviewer');
    Permissions::for($bob)->until(CarbonImmutable::parse('2026-03-10 13:00:00', 'UTC'))->assignRole('editor');
    Permissions::for($bob)->in($projectTwo)->givePermissionTo('billing.manage');

    $users = ['ada' => $ada, 'bob' => $bob, 'cy' => $cy];
    $scopes = [
        'unscoped' => null,
        'project_one' => [$projectOne],
        'project_two' => [$projectTwo],
        'team' => [$team],
        'tenant_one' => [$tenantOne],
        'tenant_two' => [$tenantTwo],
        'project_two_or_team' => [$projectTwo, $team],
    ];
    $instants = ['2026-03-10 12:00:00', '2026-03-10 14:00:00', '2026-03-12 00:00:00', '2026-03-20 00:00:00'];
    $abilities = ['posts.view', 'posts.edit', 'posts.delete', 'reports.export', 'billing.manage', 'unknown.ability'];

    $checks = [];

    foreach ([true, false] as $global) {
        config(['permissions.assignments.global_applies_in_scope' => $global]);

        foreach ($instants as $instant) {
            $at = CarbonImmutable::parse($instant, 'UTC');
            $this->travelTo($at);

            foreach ($users as $userName => $user) {
                foreach ($scopes as $scopeName => $scopeModels) {
                    $handle = Permissions::for($user->fresh())->at($at);

                    if ($scopeModels !== null) {
                        $handle = $handle->in($scopeModels);
                    }

                    $gate = [];

                    foreach ($abilities as $ability) {
                        $gate[$ability] = $scopeModels === null
                            ? $user->fresh()->can($ability)
                            : $user->fresh()->can($ability, Permissions::scope($scopeModels));
                    }

                    $checks[] = [
                        'global_applies_in_scope' => $global,
                        'at' => $instant,
                        'user' => $userName,
                        'scope' => $scopeName,
                        'roles' => permissionsContractSorted($handle->roleNames()),
                        'permissions' => permissionsContractSorted($handle->permissionNames()),
                        'gate' => $gate,
                    ];
                }
            }
        }
    }

    config(['permissions.assignments.global_applies_in_scope' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));

    $traits = [];

    foreach ($users as $userName => $user) {
        $fresh = $user->fresh();
        $traits[$userName] = [
            'has_role_viewer' => $fresh->hasRole('viewer'),
            'has_role_editor' => $fresh->hasRole('editor'),
            'has_role_reviewer' => $fresh->hasRole('reviewer'),
            'has_permission_billing' => $fresh->hasPermissionTo('billing.manage'),
            'has_permission_edit' => $fresh->hasPermissionTo('posts.edit'),
            'role_names' => permissionsContractSorted($fresh->getRoleNames()),
            'direct_permissions' => permissionsContractSorted($fresh->getPermissionNames()),
            'all_permissions' => permissionsContractSorted($fresh->getAllPermissions()->pluck('name')),
            'role_in_project_one' => User::query()->roleIn($projectOne, 'reviewer')->whereKey($user->getKey())->exists(),
            'editor_in_project_one' => User::query()->roleIn($projectOne, 'editor')->whereKey($user->getKey())->exists(),
            'viewer_query' => User::query()->role('viewer')->whereKey($user->getKey())->exists(),
        ];
    }

    $assignments = [];

    foreach ($users as $userName => $user) {
        $entries = array_map(static fn (Assignment $entry): array => [
            'kind' => $entry->kind->value,
            'name' => $entry->name,
            'scope' => permissionsContractScope($entry->scope),
            'valid_from' => $entry->validFrom?->format('Y-m-d H:i:s'),
            'valid_until' => $entry->validUntil?->format('Y-m-d H:i:s'),
            'is_active' => $entry->isActive,
        ], Permissions::for($user->fresh())->assignments()->all());

        usort($entries, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        $assignments[$userName] = $entries;
    }

    $rows = [];
    $roleNames = DB::table('roles')->pluck('name', 'id')->all();
    $permissionNames = DB::table('permissions')->pluck('name', 'id')->all();
    $userNames = [$ada->getKey() => 'ada', $bob->getKey() => 'bob', $cy->getKey() => 'cy'];

    foreach (['role_assignments' => 'role_id', 'permission_assignments' => 'permission_id'] as $table => $column) {
        foreach (DB::table($table)->orderBy('fingerprint')->get() as $row) {
            $rows[$table][] = [
                'grant' => $column === 'role_id' ? $roleNames[$row->role_id] : $permissionNames[$row->permission_id],
                'model_type' => $row->model_type,
                'holder' => $userNames[$row->model_id],
                'scope_type' => $row->scope_type,
                'scope_id' => $row->scope_id === null ? null : (int) $row->scope_id,
                'valid_from' => $row->valid_from,
                'valid_until' => $row->valid_until,
                'fingerprint' => $row->fingerprint,
            ];
        }
    }

    $owned = [];

    foreach (DB::table('roles')->orderBy('owner_key')->orderBy('name')->get() as $role) {
        $owned[] = [
            'name' => $role->name,
            'owner_type' => $role->owner_type,
            'owner_id' => $role->owner_id === null ? null : (int) $role->owner_id,
            'owner_key' => $role->owner_key,
        ];
    }

    permissionsContract('verdicts.json', permissionsContractJson([
        'checks' => $checks,
        'traits' => $traits,
        'assignments' => $assignments,
    ]));
    permissionsContract('rows.json', permissionsContractJson([
        'roles' => $owned,
        ...$rows,
    ]));
});

it('matches the fingerprint contract fixture', function (): void {
    $user = static function (int|string $id): User {
        $user = new User;
        $user->setAttribute('id', $id);

        return $user;
    };
    $scope = static function (string $type, string $id): ScopeReference {
        return new ScopeReference($type, $id);
    };
    $at = static fn (string $value): CarbonImmutable => Scopes::utc(CarbonImmutable::parse($value, 'UTC'));

    $vectors = [
        ['holder' => 1, 'grant' => 3, 'scope' => null, 'from' => null, 'until' => null],
        ['holder' => 1, 'grant' => 3, 'scope' => ['project', '7'], 'from' => null, 'until' => null],
        ['holder' => 1, 'grant' => 3, 'scope' => ['project', '7'], 'from' => '2026-01-01 00:00:00', 'until' => null],
        ['holder' => 1, 'grant' => 3, 'scope' => null, 'from' => null, 'until' => '2026-12-31 23:59:59'],
        ['holder' => 42, 'grant' => 12, 'scope' => ['team', '5'], 'from' => '2026-03-01 08:30:00', 'until' => '2026-03-02 08:30:00'],
        ['holder' => '42', 'grant' => '12', 'scope' => ['team', '5'], 'from' => '2026-03-01 08:30:00', 'until' => '2026-03-02 08:30:00'],
        ['holder' => 9_007_199_254_740_993, 'grant' => 1, 'scope' => ['tenant', '9007199254740993'], 'from' => null, 'until' => null],
    ];

    $fixtures = [];

    foreach ($vectors as $vector) {
        $fixtures[] = [
            ...$vector,
            'holder_type' => 'user',
            'fingerprint' => Scopes::fingerprint(
                $user($vector['holder']),
                $vector['grant'],
                $vector['scope'] === null ? null : $scope(...$vector['scope']),
                $vector['from'] === null ? null : $at($vector['from']),
                $vector['until'] === null ? null : $at($vector['until']),
            ),
        ];
    }

    permissionsContract('fingerprints.json', permissionsContractJson($fixtures));
});

it('matches the messages contract fixture', function (): void {
    $at = static fn (string $value): CarbonImmutable => CarbonImmutable::parse($value, 'UTC');

    permissionsContract('messages.json', permissionsContractJson([
        'role_does_not_exist' => RoleDoesNotExist::named('ghost')->getMessage(),
        'permission_does_not_exist' => PermissionDoesNotExist::named('posts.ghost')->getMessage(),
        'invalid_type_role' => PermissionException::invalidType('Role')->getMessage(),
        'invalid_type_permission' => PermissionException::invalidType('Permission')->getMessage(),
        'unsaved_model_role' => PermissionException::unsavedModel('Role')->getMessage(),
        'unsaved_model_permission' => PermissionException::unsavedModel('Permission')->getMessage(),
        'assignments_disabled' => PermissionException::assignmentsDisabled()->getMessage(),
        'invalid_window' => PermissionException::invalidWindow($at('2026-03-10 12:00:00'), $at('2026-03-10 11:00:00'))->getMessage(),
        'window_already_ended' => PermissionException::windowAlreadyEnded($at('2026-03-09 00:00:00'))->getMessage(),
        'one_scope_to_write_0' => PermissionException::oneScopeToWrite(0)->getMessage(),
        'one_scope_to_write_2' => PermissionException::oneScopeToWrite(2)->getMessage(),
        'empty_scope' => PermissionException::emptyScope()->getMessage(),
        'role_outside_owner' => PermissionException::roleOutsideOwner('reviewer')->getMessage(),
        'missing_scope_parameter' => PermissionException::missingScopeParameter('project')->getMessage(),
        'invalid_stored_date' => PermissionException::invalidStoredDate('valid_until')->getMessage(),
    ]));
});
