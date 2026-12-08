<?php

namespace Tests\Feature;

use App\Http\Controllers\DentalProcedureController;
use App\Http\Middleware\ActivationMiddleware;
use App\Http\Middleware\AuditMiddleware;
use App\Http\Middleware\EnsureContractIsAccepted;
use App\Http\Middleware\SetClinicTimezone;
use App\Http\Middleware\SetLocale;
use App\Models\Clinic;
use App\Models\DentalProcedure;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Covers DentalProcedureController::store() - lets a tenant add a
 * clinic-specific procedure (clinic_id = their own clinic) to fill gaps in
 * the global/shared procedure catalog, without it leaking into other
 * clinics' dropdowns. DentalProcedure::getAvailableForClinic() already
 * merges clinic_id IS NULL (global) with clinic_id = $clinicId (own) rows,
 * so creating the record with the right clinic_id is all the controller
 * needs to get right.
 */
class DentalProcedureControllerTest extends TestCase
{
    private Clinic $clinicA;
    private Clinic $clinicB;
    private User $doctor;
    private User $labTech;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            ActivationMiddleware::class,
            AuditMiddleware::class,
            EnsureContractIsAccepted::class,
            SetClinicTimezone::class,
            SetLocale::class,
        ]);

        foreach (['dental_procedures', 'users', 'clinics'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('clinics', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('role');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('dental_procedures', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->text('description')->nullable();
            $table->string('category');
            $table->decimal('default_cost', 10, 2)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->integer('estimated_duration_minutes')->nullable();
            $table->text('pre_procedure_instructions')->nullable();
            $table->text('post_procedure_instructions')->nullable();
            $table->boolean('requires_anesthesia')->default(false);
            $table->boolean('is_frequent')->default(false);
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $this->clinicA = Clinic::create(['name' => 'Clinic A']);
        $this->clinicB = Clinic::create(['name' => 'Clinic B']);

        $this->doctor = User::create([
            'username' => 'doc_a',
            'email' => 'doc_a@example.com',
            'password' => bcrypt('password'),
            'first_name' => 'Doc',
            'last_name' => 'A',
            'role' => 'doctor',
            'is_active' => true,
            'clinic_id' => $this->clinicA->id,
        ]);

        $this->labTech = User::create([
            'username' => 'lab_a',
            'email' => 'lab_a@example.com',
            'password' => bcrypt('password'),
            'first_name' => 'Lab',
            'last_name' => 'A',
            'role' => 'dental_lab_technician',
            'is_active' => true,
            'clinic_id' => $this->clinicA->id,
        ]);

        Route::post('/__test/dental/procedures', [DentalProcedureController::class, 'store'])
            ->middleware(['web', 'auth']);
    }

    protected function tearDown(): void
    {
        foreach (['dental_procedures', 'users', 'clinics'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_doctor_can_add_a_clinic_specific_procedure(): void
    {
        $response = $this->actingAs($this->doctor)->postJson('/__test/dental/procedures', [
            'name' => 'Pulpotomy - Primary Tooth',
            'category' => 'endodontics',
            'code' => 'D9999',
            'default_cost' => 120.50,
            'estimated_duration_minutes' => 40,
            'description' => 'Local addition for pediatric cases.',
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('procedure.name', 'Pulpotomy - Primary Tooth');
        $response->assertJsonPath('procedure.category', 'endodontics');
        $response->assertJsonPath('procedure.category_label', 'Endodontics');

        $this->assertDatabaseHas('dental_procedures', [
            'name' => 'Pulpotomy - Primary Tooth',
            'category' => 'endodontics',
            'code' => 'D9999',
            'clinic_id' => $this->clinicA->id,
        ]);
    }

    public function test_new_procedure_is_only_visible_to_the_creating_clinic(): void
    {
        $this->actingAs($this->doctor)->postJson('/__test/dental/procedures', [
            'name' => 'Clinic A Only Procedure',
            'category' => 'restorative',
        ])->assertOk();

        $visibleToClinicA = DentalProcedure::getAvailableForClinic($this->clinicA->id)
            ->pluck('name')->all();
        $visibleToClinicB = DentalProcedure::getAvailableForClinic($this->clinicB->id)
            ->pluck('name')->all();

        $this->assertContains('Clinic A Only Procedure', $visibleToClinicA);
        $this->assertNotContains('Clinic A Only Procedure', $visibleToClinicB);
    }

    public function test_name_and_category_are_required(): void
    {
        $response = $this->actingAs($this->doctor)->postJson('/__test/dental/procedures', [
            'default_cost' => 50,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'category']);
    }

    public function test_category_must_be_a_known_value(): void
    {
        $response = $this->actingAs($this->doctor)->postJson('/__test/dental/procedures', [
            'name' => 'Something',
            'category' => 'not_a_real_category',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['category']);
    }

    public function test_role_without_permission_is_rejected(): void
    {
        $response = $this->actingAs($this->labTech)->postJson('/__test/dental/procedures', [
            'name' => 'Should Not Be Added',
            'category' => 'restorative',
        ]);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('dental_procedures', ['name' => 'Should Not Be Added']);
    }
}
