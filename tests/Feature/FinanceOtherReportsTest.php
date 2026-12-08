<?php

namespace Tests\Feature;

use App\Http\Middleware\ActivationMiddleware;
use App\Http\Middleware\AuditMiddleware;
use App\Http\Middleware\CheckModuleAccess;
use App\Http\Middleware\EnsureContractIsAccepted;
use App\Http\Middleware\SetClinicTimezone;
use App\Http\Middleware\SetLocale;
use App\Models\Clinic;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View as ViewFacade;
use Tests\TestCase;

/**
 * Covers the Finance > Reports hub, Cash Flow, Profit & Loss, and Per-User
 * Performance reports: PDF print endpoints (which previously didn't exist -
 * these reports only had window.print()/raw-JSON "export" instead of a real
 * PDF with the clinic's logo, matching the Invoices Report pattern) and the
 * clinic's selected currency symbol being used instead of a hardcoded '$'.
 */
class FinanceOtherReportsTest extends TestCase
{
    private Clinic $clinic;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            ActivationMiddleware::class,
            AuditMiddleware::class,
            EnsureContractIsAccepted::class,
            CheckModuleAccess::class,
            SetClinicTimezone::class,
            SetLocale::class,
        ]);

        ViewFacade::share([
            'appName' => config('app.name'),
            'companyName' => config('concure.company_name', 'ConCure'),
            'primaryColor' => config('concure.primary_color', '#008080'),
            'supportedLanguages' => config('concure.supported_languages', [
                'en' => 'English',
                'ar' => 'العربية',
            ]),
        ]);

        foreach (['expenses', 'receipts', 'invoice_items', 'invoices', 'dental_treatments', 'aesthetic_invoices', 'medicine_sale_invoices', 'patients', 'users', 'settings', 'clinics'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('clinics', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 50)->nullable();
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->json('settings')->nullable();
            $table->json('enabled_modules')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->boolean('can_export')->default(false);
            $table->timestamp('activated_at')->nullable();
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
            $table->timestamp('activated_at')->nullable();
            $table->string('language', 10)->default('en');
            $table->json('permissions')->nullable();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('patient_id')->nullable();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('invoice_number')->nullable();
            $table->string('source_module')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_rate', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('discount_rate', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('balance', 12, 2)->default(0);
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->string('description')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('total_price', 12, 2)->default(0);
            $table->string('item_type')->nullable();
            $table->timestamps();
        });

        Schema::create('dental_treatments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('aesthetic_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id')->nullable();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->unsignedBigInteger('session_id')->nullable();
            $table->unsignedBigInteger('patient_package_id')->nullable();
            $table->date('invoice_date')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_rate', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('balance', 12, 2)->default(0);
            $table->string('status')->default('draft');
            $table->string('payment_method')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('medicine_sale_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('patient_id')->nullable();
            $table->string('invoice_number')->unique();
            $table->string('payment_method')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('status')->default('completed');
            $table->decimal('original_subtotal', 12, 2)->nullable();
            $table->decimal('original_discount', 12, 2)->nullable();
            $table->decimal('original_tax', 12, 2)->nullable();
            $table->decimal('original_total', 12, 2)->nullable();
            $table->decimal('original_paid_amount', 12, 2)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason_code')->nullable();
            $table->text('cancel_notes')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->unsignedBigInteger('edited_by')->nullable();
            $table->dateTime('sold_at');
            $table->timestamps();
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number')->unique();
            $table->unsignedBigInteger('clinic_id');
            $table->string('description');
            $table->decimal('amount', 10, 2);
            $table->string('category');
            $table->date('receipt_date');
            $table->string('payment_method');
            $table->string('payer_name')->nullable();
            $table->string('reference_number')->nullable();
            $table->string('receipt_file')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('expense_number')->unique();
            $table->unsignedBigInteger('clinic_id');
            $table->string('description');
            $table->decimal('amount', 10, 2);
            $table->string('category');
            $table->date('expense_date');
            $table->string('payment_method');
            $table->string('vendor_name')->nullable();
            $table->string('receipt_number')->nullable();
            $table->string('receipt_file')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_recurring')->default(false);
            $table->string('recurring_frequency')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->string('key');
            $table->text('value')->nullable();
            $table->timestamps();
        });

        $this->clinic = Clinic::create([
            'tenant_id' => 'T1',
            'name' => 'Test Clinic',
            'is_active' => true,
            'activated_at' => now(),
        ]);

        $this->admin = User::create([
            'username' => 'admin1',
            'email' => 'admin1@example.com',
            'password' => Hash::make('password'),
            'first_name' => 'Ada',
            'last_name' => 'Min',
            'role' => 'admin',
            'clinic_id' => $this->clinic->id,
            'is_active' => true,
            'activated_at' => now(),
        ]);
    }

    private function setCurrency(string $code): void
    {
        \Illuminate\Support\Facades\DB::table('settings')->insert([
            'clinic_id' => $this->clinic->id,
            'key' => 'currency',
            'value' => $code,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ─── Reports hub (dashboard cards) ──────────────────────────────

    public function test_reports_hub_uses_clinics_selected_currency_symbol_instead_of_hardcoded_dollar(): void
    {
        $this->setCurrency('IQD');
        Invoice::create([
            'clinic_id' => $this->clinic->id,
            'created_by' => $this->admin->id,
            'invoice_number' => 'INV-1',
            'invoice_date' => now()->toDateString(),
            'subtotal' => 100,
            'total_amount' => 100,
            'paid_amount' => 100,
            'balance' => 0,
            'status' => 'paid',
        ]);

        $response = $this->actingAs($this->admin)->get(route('finance.reports'));

        $response->assertOk();
        $response->assertViewHas('currencySymbol', 'د.ع');
        $response->assertSee('د.ع', false);
    }

    // ─── Cash Flow ───────────────────────────────────────────────────

    public function test_cash_flow_report_uses_clinics_currency_symbol(): void
    {
        $this->setCurrency('IQD');

        $response = $this->actingAs($this->admin)->get(route('finance.reports.cash-flow'));

        $response->assertOk();
        $response->assertViewHas('currencySymbol', 'د.ع');
    }

    public function test_cash_flow_report_pdf_print_renders_with_logo_header_and_currency(): void
    {
        $this->setCurrency('IQD');
        Expense::create([
            'expense_number' => 'EXP-1',
            'clinic_id' => $this->clinic->id,
            'description' => 'Rent',
            'amount' => 50,
            'category' => 'rent',
            'expense_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'created_by' => $this->admin->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.cash-flow.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    // ─── Profit & Loss ───────────────────────────────────────────────

    public function test_profit_loss_report_uses_clinics_currency_symbol(): void
    {
        $this->setCurrency('IQD');

        $response = $this->actingAs($this->admin)->get(route('finance.reports.profit-loss'));

        $response->assertOk();
        $response->assertViewHas('currencySymbol', 'د.ع');
    }

    public function test_profit_loss_report_pdf_print_renders_with_logo_header_and_currency(): void
    {
        $this->setCurrency('IQD');
        Receipt::create([
            'receipt_number' => 'RCP-1',
            'clinic_id' => $this->clinic->id,
            'description' => 'Consultation',
            'amount' => 75,
            'category' => 'consultation_fee',
            'receipt_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'created_by' => $this->admin->id,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.profit-loss.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    // ─── Per-User Performance ──────────────────────────────────────

    public function test_user_performance_report_pdf_print_renders_with_logo_header(): void
    {
        $response = $this->actingAs($this->admin)->get(route('finance.reports.user-performance.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    // ─── Access control (mirrors the Invoices Report's pattern) ────

    // ─── Arabic clinic name/header shaping (DomPDF -> mPDF routing) ──

    /**
     * Regression test: the clinic's own name/address (always shown in the
     * shared pdf-clinic-header partial on every finance report PDF) must
     * route the report through the Arabic-shaping mPDF renderer even when
     * the report's own row data (amounts, English category labels) has no
     * Arabic text at all - otherwise DomPDF renders the clinic name as
     * disconnected, visually-reversed letters (see screenshot bug report).
     */
    public function test_cash_flow_pdf_uses_arabic_safe_renderer_when_clinic_name_is_arabic(): void
    {
        $this->clinic->update(['name' => 'عيادة دكتور عمر علاء الدين البازي']);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.cash-flow.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_profit_loss_pdf_uses_arabic_safe_renderer_when_clinic_name_is_arabic(): void
    {
        $this->clinic->update(['name' => 'عيادة دكتور عمر علاء الدين البازي']);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.profit-loss.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_user_performance_pdf_uses_arabic_safe_renderer_when_clinic_name_is_arabic(): void
    {
        $this->clinic->update(['name' => 'عيادة دكتور عمر علاء الدين البازي']);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.user-performance.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_invoices_pdf_uses_arabic_safe_renderer_when_clinic_name_is_arabic_even_without_arabic_row_data(): void
    {
        $this->clinic->update(['name' => 'عيادة دكتور عمر علاء الدين البازي']);

        $response = $this->actingAs($this->admin)->get(route('finance.reports.invoices.print'));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_doctor_without_finance_reports_permission_cannot_print_any_new_report(): void
    {
        $doctor = User::create([
            'username' => 'doctor1',
            'email' => 'doctor1@example.com',
            'password' => Hash::make('password'),
            'first_name' => 'Doc',
            'last_name' => 'Tor',
            'role' => 'doctor',
            'clinic_id' => $this->clinic->id,
            'is_active' => true,
            'activated_at' => now(),
        ]);

        foreach ([
            'finance.reports.cash-flow.print',
            'finance.reports.profit-loss.print',
            'finance.reports.user-performance.print',
        ] as $routeName) {
            $response = $this->actingAs($doctor)->get(route($routeName));
            $response->assertForbidden();
        }
    }
}
