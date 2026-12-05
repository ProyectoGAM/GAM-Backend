<?php

namespace Tests\Feature\Geography;

use App\Models\Geography\Department;
use App\Models\Geography\Locality;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class GeographyEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_catalog_mutations_reject_invalid_payloads_without_overwriting_existing_records(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['can_manage_geography']), ['*']);
        $department = Department::factory()->create(['name' => 'First Department']);
        $second = Department::factory()->create();
        $locality = Locality::factory()->create(['department_id' => $department->id, 'name' => 'Santa Lucia']);
        $base = '/api/v1/departments/'.$department->id;
        $this->patchJson($base, [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($base.'/localities', [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($base.'/localities', ['name' => ' SANTA LUCIA '])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/departments/'.$second->id.'/localities', ['name' => 'Santa Lucia'])
            ->assertCreated()->assertJsonPath('data.department_id', $second->id);
        $this->assertSame('First Department', $department->fresh()->name);
        $this->assertSame($department->id, $locality->fresh()->department_id);
    }

    public function test_locality_can_move_between_departments_without_overwriting_its_name(): void
    {
        $old = Department::factory()->create();
        $new = Department::factory()->create();
        $locality = Locality::factory()->create(['department_id' => $old->id, 'name' => 'Santa Clara']);
        $url = '/api/v1/localities/'.$locality->id;
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->patchJson($url, ['department_id' => $new->id])->assertForbidden();

        $actor = $this->userWithPermissions(['can_manage_geography']);
        Sanctum::actingAs($actor, ['*']);
        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('request');
        $this->patchJson($url, ['department_id' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $collision = Locality::factory()->create(['department_id' => $new->id, 'name' => 'Santa Clara']);
        $this->patchJson($url, ['department_id' => $new->id])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame($old->id, $locality->fresh()->department_id);
        $this->patchJson($url, ['name' => 'Santa Clara Norte'])->assertOk()
            ->assertJsonPath('data.department_id', $old->id)->assertJsonPath('data.name', 'Santa Clara Norte');
        $this->patchJson($url, ['department_id' => $new->id])->assertOk()
            ->assertJsonPath('data.department_id', $new->id)->assertJsonPath('data.name', 'Santa Clara Norte');
        $this->assertSame('Santa Clara', $collision->fresh()->name);
        $this->assertDatabaseHas('localities', ['id' => $locality->id, 'department_id' => $new->id, 'normalized_name' => 'santa clara norte']);
        $this->assertDatabaseHas('activity_log', ['event' => 'locality_updated', 'subject_id' => $locality->id, 'causer_id' => $actor->id]);
    }

    public function test_department_rename_preserves_localities_and_rejects_a_duplicate(): void
    {
        $actor = $this->userWithPermissions(['can_manage_geography']);
        Sanctum::actingAs($actor, ['*']);
        $department = Department::factory()->create(['name' => 'County One']);
        Department::factory()->create(['name' => 'County Two']);
        $locality = Locality::factory()->create(['department_id' => $department->id]);
        $url = '/api/v1/departments/'.$department->id;

        $this->patchJson($url, ['name' => '  COUNTY TWO  '])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('County One', $department->fresh()->name);
        $this->patchJson($url, ['name' => 'County Three'])->assertOk()->assertJsonPath('data.name', 'County Three');
        $this->assertDatabaseHas('departments', ['id' => $department->id, 'normalized_name' => 'county three']);
        $this->assertSame($department->id, $locality->fresh()->department_id);
        $this->assertDatabaseHas('activity_log', ['event' => 'department_updated', 'subject_id' => $department->id, 'causer_id' => $actor->id]);
    }

    // Flujo: solicita departamentos sin sesión y verifica la respuesta no autorizada.
    public function test_returns_401_when_departamentos_are_requested_without_authentication(): void
    {
        // Acción: consulta el catálogo de departamentos sin autenticación.
        $this->getJson('/api/v1/departments')->assertUnauthorized();
    }

    // Flujo: autentica un usuario sin permiso y verifica que no puede crear geografías.
    public function test_returns_403_when_user_cannot_manage_geography(): void
    {
        // Preparación: autentica un usuario sin permiso de gestión.
        Sanctum::actingAs(User::factory()->create(), ['*']);

        // Acción: intenta crear un departamento.
        $this->postJson('/api/v1/departments', ['name' => 'Montevideo'])
            ->assertForbidden();
    }

    // Flujo: crea un departamento y una localidad; verifica persistencia y auditoría.
    public function test_valid_payload_creates_department_and_locality_with_audit_entries(): void
    {
        // Preparación: autentica al actor con permiso de gestión.
        $actor = $this->userWithPermissions(['can_manage_geography']);
        Sanctum::actingAs($actor, ['*']);

        // Acción 1: crea el departamento.
        $departmentResponse = $this->postJson('/api/v1/departments', [
            'name' => 'Montevideo',
        ])->assertCreated()->assertJsonPath('data.name', 'Montevideo');

        $departmentId = (int) $departmentResponse->json('data.id');

        // Acción 2: crea una localidad dentro del departamento.
        $this->postJson("/api/v1/departments/{$departmentId}/localities", [
            'name' => 'Santiago Vázquez',
        ])->assertCreated()
            ->assertJsonPath('data.department_id', $departmentId)
            ->assertJsonPath('data.name', 'Santiago Vázquez');

        // Verificación: confirma registros normalizados y sus auditorías.
        $this->assertDatabaseHas('departments', [
            'id' => $departmentId,
            'normalized_name' => 'montevideo',
        ]);
        $this->assertDatabaseHas('localities', [
            'department_id' => $departmentId,
            'normalized_name' => 'santiago vázquez',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'event' => 'department_created',
            'causer_id' => $actor->getKey(),
        ]);
        $this->assertDatabaseHas('activity_log', [
            'event' => 'locality_created',
            'causer_id' => $actor->getKey(),
        ]);
    }

    // Flujo: crea un nombre duplicado con distinta capitalización y verifica la validación.
    public function test_returns_422_for_a_case_insensitive_duplicate_department_name(): void
    {
        // Preparación: persiste el departamento original y autentica al gestor.
        Department::factory()->create(['name' => 'Canelones']);
        Sanctum::actingAs($this->userWithPermissions(['can_manage_geography']), ['*']);

        // Acción: intenta registrar el mismo nombre con espacios y mayúsculas.
        $this->postJson('/api/v1/departments', ['name' => '  CANELONES  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name'])
            ->assertJsonPath('errors.name.0', 'El nombre ya está registrado.');
    }

    // Flujo: consulta departamentos y localidades con permiso, búsqueda y paginación.
    public function test_view_permission_returns_paginated_departamentos_and_nested_localidades(): void
    {
        // Preparación: crea la jerarquía geográfica y autentica al lector.
        $departamento = Department::factory()->create(['name' => 'Rocha']);
        Locality::factory()->for($departamento)->create(['name' => 'Chuy']);
        Sanctum::actingAs($this->userWithPermissions(['can_view_geography']), ['*']);

        // Acción 1: lista departamentos aplicando búsqueda y paginación.
        $this->getJson('/api/v1/departments?search=roch&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Rocha')
            ->assertJsonPath('data.0.localities_count', 1)
            ->assertJsonPath('meta.per_page', 10);

        // Acción 2: consulta las localidades anidadas del departamento.
        $this->getJson("/api/v1/departments/{$departamento->getKey()}/localities")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Chuy')
            ->assertJsonPath('data.0.department.name', 'Rocha');
    }

    /** @param list<string> $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
