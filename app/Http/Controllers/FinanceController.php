<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\AestheticInvoice;
use App\Models\MedicineSaleInvoice;
use App\Models\OrthodonticPayment;
use App\Models\InvoiceItem;
use App\Models\Expense;
use App\Models\Receipt;
use App\Models\Patient;
use App\Models\User;
use App\Mail\InvoiceMail;
use App\Notifications\ExpenseNeedsApprovalNotification;
use App\Notifications\ReceiptNeedsApprovalNotification;
use App\Services\StorageQuotaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;

class FinanceController extends Controller
{
    /**
     * Display the finance dashboard.
     */
    public function index()
    {
        $user = auth()->user();

        // Restricted create-only users must never see aggregate dashboard data.
        if (!$user->canViewFinance()) {
            return $this->redirectToFirstAllowedCreate($user, 'finance.index');
        }

        // Get financial statistics
        $stats = $this->getFinancialStats($user);

        // Get patients for the create invoice form
        $stats['patients'] = Patient::where('clinic_id', $user->clinic_id)
                          ->where('is_active', true)
                          ->orderBy('first_name')
                          ->orderBy('last_name')
                          ->get();

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);
        $stats['currency'] = $currency;
        $stats['currencySymbol'] = $currencySymbol;

        return view('finance.index', $stats);
    }

    /**
     * Display the invoice create form for restricted users (no listing, no stats).
     * Admins and broad-access users can still use this URL if they wish.
     */
    public function createInvoice()
    {
        $user = auth()->user();

        if (!$user->canCreateInvoices()) {
            abort(403, 'Access denied to create invoices.');
        }

        $patients = Patient::where('clinic_id', $user->clinic_id)
            ->where('is_active', true)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.create-invoice', compact('patients', 'currency', 'currencySymbol'));
    }

    /**
     * Display the expense create form for restricted users.
     */
    public function createExpense()
    {
        $user = auth()->user();

        if (!$user->canCreateExpenses()) {
            abort(403, 'Access denied to create expenses.');
        }

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.create-expense', compact('currency', 'currencySymbol'));
    }

    /**
     * Display the receipt create form for restricted users.
     */
    public function createReceipt()
    {
        $user = auth()->user();

        if (!$user->canCreateReceipts()) {
            abort(403, 'Access denied to create receipts.');
        }

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.create-receipt', compact('currency', 'currencySymbol'));
    }

    /**
     * Send a create-only user to the first create form they're allowed to use.
     * Used whenever a restricted user hits an aggregate URL (dashboard/list).
     */
    private function redirectToFirstAllowedCreate($user, string $attemptedRouteName)
    {
        if ($user->canCreateInvoices()) {
            return redirect()->route('finance.invoices.create');
        }
        if ($user->canCreateReceipts()) {
            return redirect()->route('finance.receipts.create');
        }
        if ($user->canCreateExpenses()) {
            return redirect()->route('finance.expenses.create');
        }

        abort(403, 'Access denied to finance module.');
    }


    /**
     * Display invoices.
     */
    public function invoices(Request $request)
    {
        $user = auth()->user();

        if (!$user->canViewFinance()) {
            return $this->redirectToFirstAllowedCreate($user, 'finance.invoices');
        }

        $query = Invoice::with(['patient', 'clinic', 'creator']);

        // Filter by clinic for all users
        $query->where('clinic_id', $user->clinic_id);

        // Apply filters
        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('patient', function ($pq) use ($search) {
                      $pq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('patient_id', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->byDateRange($request->date_from, $request->date_to);
        }

        $invoices = $query->latest()->paginate(15);

        $aestheticInvoicesQuery = AestheticInvoice::with([
            'patient',
            'creator',
            'session.patientPackage.package',
            'session.patientPackage.patient',
            'session.patient',
            'session.treatment',
        ])->where('clinic_id', $user->clinic_id);

        if ($request->filled('status')) {
            $aestheticStatus = $request->status === 'partial_paid' ? 'partial' : $request->status;
            $aestheticInvoicesQuery->byStatus($aestheticStatus);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $aestheticInvoicesQuery->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('patient_id', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $aestheticInvoicesQuery->byDateRange($request->date_from, $request->date_to);
        }

        $aestheticInvoices = $aestheticInvoicesQuery->latest()->paginate(10, ['*'], 'aesthetic_page');

        $medicineSaleInvoicesQuery = MedicineSaleInvoice::with(['patient', 'user'])
            ->where('clinic_id', $user->clinic_id);

        if ($request->filled('status')) {
            $this->applyMedicineSaleStatusFilter($medicineSaleInvoicesQuery, $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $medicineSaleInvoicesQuery->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('patient', function ($pq) use ($search) {
                        $pq->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('patient_id', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $medicineSaleInvoicesQuery->whereBetween('sold_at', [
                $request->date_from . ' 00:00:00',
                $request->date_to . ' 23:59:59',
            ]);
        }

        $medicineSaleInvoices = $medicineSaleInvoicesQuery
            ->latest('sold_at')
            ->paginate(10, ['*'], 'medicine_page');

        // Get patients for the create invoice form
        $patients = Patient::where('clinic_id', $user->clinic_id)
                          ->where('is_active', true)
                          ->orderBy('first_name')
                          ->orderBy('last_name')
                          ->get();

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.invoices', compact('invoices', 'aestheticInvoices', 'medicineSaleInvoices', 'patients', 'currency', 'currencySymbol'));
    }

    /**
     * Store a new invoice.
     */
    public function storeInvoice(Request $request)
    {
        $user = auth()->user();

        if (!$user->canCreateInvoices()) {
            abort(403, 'Access denied to create invoices.');
        }

        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'due_date' => 'nullable|date|after_or_equal:today',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'discount_rate' => 'nullable|numeric|min:0|max:100',
            'discount_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'payment_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|in:cash,card,bank_transfer,check,other',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.item_type' => 'required|in:consultation,procedure,medication,lab_test,other',
        ]);

        $paymentAmount = floatval($request->payment_amount ?? 0);
        $paymentMethod = $request->payment_method ?? 'cash';

        DB::transaction(function () use ($request, $user, $paymentAmount, $paymentMethod) {
            $invoice = Invoice::create([
                'patient_id' => $request->patient_id,
                'clinic_id' => $user->clinic_id,
                'due_date' => $request->due_date,
                'tax_rate' => $request->tax_rate ?? 0,
                'discount_rate' => $request->discount_rate ?? 0,
                'discount_amount' => $request->discount_amount ?? 0,
                'notes' => $request->notes,
                'terms' => $request->terms,
                'created_by' => $user->id,
                'status' => 'draft',
                'subtotal' => 0, // Will be calculated when items are added
            ]);

            foreach ($request->items as $itemData) {
                $invoice->addItem([
                    'description' => $itemData['description'],
                    'quantity' => $itemData['quantity'],
                    'unit_price' => $itemData['unit_price'],
                    'item_type' => $itemData['item_type'],
                ]);
            }

            // Refresh to get calculated totals
            $invoice->refresh();

            // Record payment if provided
            if ($paymentAmount > 0) {
                $paymentAmount = min($paymentAmount, (float) $invoice->total_amount);
                $invoice->markAsPaid($paymentAmount, $paymentMethod);
            }
        });

        // Restricted users return to the dedicated create form (never to the dashboard).
        if (!$user->canViewFinance()) {
            return redirect()->route('finance.invoices.create')
                ->with('success', __('Invoice created successfully.'));
        }

        return back()->with('success', 'Invoice created successfully.');
    }

    /**
     * Display expenses.
     */
    public function expenses(Request $request)
    {
        try {
            $user = auth()->user();

            if (!$user) {
                \Log::error('Expenses page accessed without authenticated user');
                return redirect()->route('login')->withErrors(['error' => 'Please log in to access expenses.']);
            }

            if (!$user->canViewFinance()) {
                return $this->redirectToFirstAllowedCreate($user, 'finance.expenses');
            }

            // Verify user has a valid clinic
            if (!$user->clinic_id) {
                \Log::error('User without clinic_id attempted to access expenses', ['user_id' => $user->id]);
                abort(403, 'User must be associated with a clinic to access expenses.');
            }
            $query = Expense::with(['clinic', 'creator', 'approver']);

            // Filter by clinic for all users
            $query->where('clinic_id', $user->clinic_id);

            // Apply filters
            if ($request->filled('status')) {
                $query->byStatus($request->status);
            }

            if ($request->filled('category')) {
                $query->byCategory($request->category);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('expense_number', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%")
                      ->orWhere('vendor_name', 'like', "%{$search}%");
                });
            }

            if ($request->filled('date_from') && $request->filled('date_to')) {
                $query->byDateRange($request->date_from, $request->date_to);
            }

            $expenses = $query->latest()->paginate(15);

            // Get clinic currency setting
            $currency = DB::table('settings')
                ->where('clinic_id', $user->clinic_id)
                ->where('key', 'currency')
                ->value('value') ?? 'USD';

            $currencySymbol = $this->getCurrencySymbol($currency);

            return view('finance.expenses', compact('expenses', 'currency', 'currencySymbol'));
        } catch (\Exception $e) {
            $userId = isset($user) ? $user->id : 'unknown';
            $clinicId = isset($user) ? $user->clinic_id : 'unknown';

            \Log::error('Error loading expenses page: ' . $e->getMessage(), [
                'user_id' => $userId,
                'clinic_id' => $clinicId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            // Return to finance dashboard with error message
            return redirect()->route('finance.index')
                ->withErrors(['error' => 'Failed to load expenses: ' . $e->getMessage() . '. Please contact support if this persists.']);
        }
    }

    /**
     * Store a new expense.
     */
    public function storeExpense(Request $request)
    {
        $user = auth()->user();

        if (!$user->canCreateExpenses()) {
            abort(403, 'Access denied to create expenses.');
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'category' => 'required|in:salary,rent,utilities,equipment,supplies,marketing,insurance,taxes,maintenance,other',
            'expense_date' => 'required|date',
            'payment_method' => 'required|in:cash,card,bank_transfer,check,other',
            'vendor_name' => 'nullable|string|max:255',
            'receipt_number' => 'nullable|string|max:255',
            'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'notes' => 'nullable|string',
            'is_recurring' => 'boolean',
            'recurring_frequency' => 'nullable|in:monthly,quarterly,yearly',
        ]);

        $expenseData = [
            'description' => $request->description,
            'amount' => $request->amount,
            'category' => $request->category,
            'expense_date' => $request->expense_date,
            'payment_method' => $request->payment_method,
            'vendor_name' => $request->vendor_name,
            'receipt_number' => $request->receipt_number,
            'notes' => $request->notes,
            'is_recurring' => $request->boolean('is_recurring'),
            'recurring_frequency' => $request->recurring_frequency,
            'clinic_id' => $user->clinic_id,
            'created_by' => $user->id,
            'status' => 'pending',
        ];

        // Handle receipt file upload to DigitalOcean Spaces
        if ($request->hasFile('receipt_file')) {
            $file = $request->file('receipt_file');
            $filename = time() . '_' . $file->getClientOriginalName();
            $tenantDir = StorageQuotaService::getTenantStoragePath($user->clinic_id, 'finance');
            $path = $file->storeAs($tenantDir, $filename, StorageQuotaService::SPACES_DISK);
            $expenseData['receipt_file'] = $path;
        }

        $expense = Expense::create($expenseData);

        // Notify admins about the new expense that needs approval
        $this->notifyAdminsForExpenseApproval($expense, $user, false);

        if (!$user->canViewFinance()) {
            return redirect()->route('finance.expenses.create')
                ->with('success', __('Expense created successfully and sent for approval.'));
        }

        return back()->with('success', 'Expense created successfully and sent for approval.');
    }

    /**
     * Approve an expense.
     */
    public function approveExpense(Expense $expense)
    {
        $user = auth()->user();

        if (!$user->hasPermission('finance_approve')) {
            abort(403, 'Insufficient permission to approve expenses.');
        }

        if (!$expense->canBeApproved()) {
            return back()->withErrors(['error' => 'Expense cannot be approved in its current status.']);
        }

        $expense->markAsApproved($user);

        return back()->with('success', 'Expense approved successfully.');
    }

    /**
     * Reject an expense.
     */
    public function rejectExpense(Expense $expense)
    {
        $user = auth()->user();

        if (!$user->hasPermission('finance_approve')) {
            abort(403, 'Insufficient permission to reject expenses.');
        }

        if (!$expense->canBeApproved()) {
            return back()->withErrors(['error' => 'Expense cannot be rejected in its current status.']);
        }

        $expense->markAsRejected($user);

        return back()->with('success', 'Expense rejected.');
    }

    /**
     * Delete an expense.
     */
    public function destroyExpense(Expense $expense)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to delete expenses.');
        }

        // Check if user can delete this expense (admin or creator)
        if (!$user->hasPermission('finance_delete') && $expense->created_by !== $user->id) {
            abort(403, 'You can only delete your own expenses.');
        }

        // Approved expenses affect revenue/margin reports, so only users with
        // explicit delete permission (not just the original creator) may remove
        // them. Deleting an approved expense automatically "refunds" it, since
        // all revenue/expense/margin totals are computed live from the
        // expenses table rather than from a cached balance.
        if ($expense->status === 'approved' && !$user->hasPermission('finance_delete')) {
            return redirect()->route('finance.expenses')->with('error', 'Only users with finance delete permission can delete approved expenses.');
        }

        // Delete the receipt file if it exists (supports both Spaces and legacy local)
        StorageQuotaService::deleteFromDisk($expense->receipt_file);

        $expense->delete();

        return redirect()->route('finance.expenses')->with('success', 'Expense deleted successfully.');
    }

    /**
     * Update an expense.
     * Note: Status is reset to 'pending' for admin re-approval when edited.
     */
    public function updateExpense(Request $request, Expense $expense)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to update expenses.');
        }

        // Check if user can edit this expense (admin or creator)
        if (!$user->hasPermission('finance_edit') && $expense->created_by !== $user->id) {
            abort(403, 'You can only edit your own expenses.');
        }

        // Don't allow editing of approved expenses
        if ($expense->status === 'approved') {
            return redirect()->route('finance.expenses')->with('error', 'Cannot edit approved expenses.');
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'category' => 'required|in:salary,rent,utilities,equipment,supplies,marketing,insurance,taxes,maintenance,other',
            'expense_date' => 'required|date',
            'payment_method' => 'required|in:cash,card,bank_transfer,check,other',
            'vendor_name' => 'nullable|string|max:255',
            'receipt_number' => 'nullable|string|max:255',
            'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'notes' => 'nullable|string',
        ]);

        // Handle file upload
        if ($request->hasFile('receipt_file')) {
            // Delete old file if exists (supports both Spaces and legacy local)
            StorageQuotaService::deleteFromDisk($expense->receipt_file);

            // Store new file on DigitalOcean Spaces
            $tenantDir = StorageQuotaService::getTenantStoragePath($user->clinic_id, 'finance');
            $receiptPath = $request->file('receipt_file')->store($tenantDir, StorageQuotaService::SPACES_DISK);
            $expense->receipt_file = $receiptPath;
        }

        // Update expense data and reset status to pending for re-approval
        $expense->update([
            'description' => $request->description,
            'amount' => $request->amount,
            'category' => $request->category,
            'expense_date' => $request->expense_date,
            'payment_method' => $request->payment_method,
            'vendor_name' => $request->vendor_name,
            'receipt_number' => $request->receipt_number,
            'notes' => $request->notes,
            'status' => 'pending', // Reset status to pending for admin re-approval
        ]);

        // Notify admins about the updated expense that needs approval
        $this->notifyAdminsForExpenseApproval($expense, $user, true);

        return redirect()->route('finance.expenses')->with('success', 'Expense updated successfully and sent for re-approval.');
    }

    /**
     * Delete an invoice.
     */
    public function destroyInvoice(Invoice $invoice)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to delete invoices.');
        }

        // Check if user can delete this invoice (admin or creator)
        if (!$user->hasPermission('finance_delete') && $invoice->created_by !== $user->id) {
            abort(403, 'You can only delete your own invoices.');
        }

        // Don't allow deletion of paid invoices
        if ($invoice->status === 'paid') {
            return redirect()->route('finance.invoices')->with('error', 'Cannot delete paid invoices.');
        }

        // Delete related invoice items first
        $invoice->items()->delete();

        // Delete the invoice
        $invoice->delete();

        return redirect()->route('finance.invoices')->with('success', 'Invoice deleted successfully.');
    }

    /**
     * Mark invoice as paid.
     */
    public function markInvoiceAsPaid(Request $request, Invoice $invoice)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance() || ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        $request->validate([
            'paid_amount' => 'required|numeric|min:0|max:' . $invoice->balance,
            'payment_method' => 'required|in:cash,card,bank_transfer,check,other',
        ]);

        $invoice->markAsPaid($request->paid_amount, $request->payment_method);

        return redirect()->route('finance.invoices')->with('success', 'Invoice marked as paid successfully.');
    }

    /**
     * Mark invoice as sent.
     */
    public function markInvoiceAsSent(Invoice $invoice)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance() || ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        if ($invoice->status !== 'draft') {
            return redirect()->route('finance.invoices')->with('error', 'Only draft invoices can be marked as sent.');
        }

        $invoice->markAsSent();

        return redirect()->route('finance.invoices')->with('success', 'Invoice marked as sent successfully.');
    }

    /**
     * Mark invoice as cancelled.
     */
    public function markInvoiceAsCancelled(Invoice $invoice)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance() || ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        if ($invoice->status === 'paid') {
            return redirect()->route('finance.invoices')->with('error', 'Cannot cancel paid invoices.');
        }

        $invoice->markAsCancelled();

        return redirect()->route('finance.invoices')->with('success', 'Invoice cancelled successfully.');
    }

    /**
     * Display receipts.
     */
    public function receipts(Request $request)
    {
        $user = auth()->user();

        if (!$user->canViewFinance()) {
            return $this->redirectToFirstAllowedCreate($user, 'finance.receipts');
        }

        $query = Receipt::with(['clinic', 'creator', 'approver']);

        // Filter by clinic for all users
        $query->where('clinic_id', $user->clinic_id);

        // Apply filters
        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        if ($request->filled('category')) {
            $query->byCategory($request->category);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('payer_name', 'like', "%{$search}%")
                  ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->byDateRange($request->date_from, $request->date_to);
        }

        $receipts = $query->latest()->paginate(15);

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.receipts', compact('receipts', 'currency', 'currencySymbol'));
    }

    /**
     * Store a new receipt.
     */
    public function storeReceipt(Request $request)
    {
        $user = auth()->user();

        if (!$user->canCreateReceipts()) {
            abort(403, 'Access denied to create receipts.');
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'category' => 'required|in:consultation_fee,procedure_fee,medication_sale,lab_test_fee,equipment_rental,insurance_reimbursement,donation,refund,other',
            'receipt_date' => 'required|date',
            'payment_method' => 'required|in:cash,card,bank_transfer,check,other',
            'payer_name' => 'nullable|string|max:255',
            'reference_number' => 'nullable|string|max:255',
            'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'notes' => 'nullable|string',
        ]);

        $receiptData = [
            'clinic_id' => $user->clinic_id,
            'description' => $request->description,
            'amount' => $request->amount,
            'category' => $request->category,
            'receipt_date' => $request->receipt_date,
            'payment_method' => $request->payment_method,
            'payer_name' => $request->payer_name,
            'reference_number' => $request->reference_number,
            'notes' => $request->notes,
            'created_by' => $user->id,
            'status' => 'pending', // All receipts start as pending for approval
        ];

        // Handle receipt file upload to DigitalOcean Spaces
        if ($request->hasFile('receipt_file')) {
            $file = $request->file('receipt_file');
            $filename = time() . '_' . $file->getClientOriginalName();
            $tenantDir = StorageQuotaService::getTenantStoragePath($user->clinic_id, 'finance');
            $path = $file->storeAs($tenantDir, $filename, StorageQuotaService::SPACES_DISK);
            $receiptData['receipt_file'] = $path;
        }

        $receipt = Receipt::create($receiptData);

        // Notify admins about the new receipt that needs approval
        $this->notifyAdminsForReceiptApproval($receipt, $user, false);

        if (!$user->canViewFinance()) {
            return redirect()->route('finance.receipts.create')
                ->with('success', __('Receipt created successfully and sent for approval.'));
        }

        return back()->with('success', 'Receipt created successfully and sent for approval.');
    }

    /**
     * Update an existing receipt.
     * Note: Status is reset to 'pending' for admin re-approval when edited.
     */
    public function updateReceipt(Request $request, Receipt $receipt)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to update receipts.');
        }

        // Check if user can edit this receipt (admin or creator)
        if (!$user->hasPermission('finance_edit') && $receipt->created_by !== $user->id) {
            abort(403, 'You can only edit your own receipts.');
        }

        // Don't allow editing of approved receipts
        if ($receipt->status === 'approved') {
            return redirect()->route('finance.receipts')->with('error', 'Cannot edit approved receipts.');
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'category' => 'required|in:consultation_fee,procedure_fee,medication_sale,lab_test_fee,equipment_rental,insurance_reimbursement,donation,refund,other',
            'receipt_date' => 'required|date',
            'payment_method' => 'required|in:cash,card,bank_transfer,check,other',
            'payer_name' => 'nullable|string|max:255',
            'reference_number' => 'nullable|string|max:255',
            'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'notes' => 'nullable|string',
        ]);

        // Handle receipt file upload
        if ($request->hasFile('receipt_file')) {
            // Delete old file if exists (supports both Spaces and legacy local)
            StorageQuotaService::deleteFromDisk($receipt->receipt_file);

            $file = $request->file('receipt_file');
            $filename = time() . '_' . $file->getClientOriginalName();
            $tenantDir = StorageQuotaService::getTenantStoragePath($user->clinic_id, 'finance');
            $path = $file->storeAs($tenantDir, $filename, StorageQuotaService::SPACES_DISK);
            $receipt->receipt_file = $path;
        }

        // Update receipt data and reset status to pending for re-approval
        $receipt->update([
            'description' => $request->description,
            'amount' => $request->amount,
            'category' => $request->category,
            'receipt_date' => $request->receipt_date,
            'payment_method' => $request->payment_method,
            'payer_name' => $request->payer_name,
            'reference_number' => $request->reference_number,
            'notes' => $request->notes,
            'status' => 'pending', // Reset status to pending for admin re-approval
        ]);

        // Notify admins about the updated receipt that needs approval
        $this->notifyAdminsForReceiptApproval($receipt, $user, true);

        return redirect()->route('finance.receipts')->with('success', 'Receipt updated successfully and sent for re-approval.');
    }

    /**
     * Delete a receipt.
     */
    public function destroyReceipt(Receipt $receipt)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to delete receipts.');
        }

        // Check if user can delete this receipt (admin or creator)
        if (!$user->hasPermission('finance_delete') && $receipt->created_by !== $user->id) {
            abort(403, 'You can only delete your own receipts.');
        }

        // Don't allow deletion of approved receipts
        if ($receipt->status === 'approved') {
            return redirect()->route('finance.receipts')->with('error', 'Cannot delete approved receipts.');
        }

        $receipt->delete();

        return redirect()->route('finance.receipts')->with('success', 'Receipt deleted successfully.');
    }

    /**
     * Generate invoice PDF.
     */
    public function generateInvoicePDF(Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        $invoice->load(['patient', 'clinic', 'items']);

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $invoice->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        $pdf = Pdf::loadView('finance.invoice-pdf', compact('invoice', 'currency', 'currencySymbol'));

        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }

    /**
     * Display invoice for printing.
     */
    public function printInvoice(Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        $invoice->load(['patient', 'clinic', 'items']);

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $invoice->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.invoice-print', compact('invoice', 'currency', 'currencySymbol'));
    }

    /**
     * Generate public PDF access for invoice (no authentication required).
     */
    public function publicInvoicePDF(Invoice $invoice, $token)
    {
        // Verify the token
        $expectedToken = $this->generateInvoiceToken($invoice);
        if (!hash_equals($expectedToken, $token)) {
            abort(403, 'Invalid access token for invoice.');
        }

        $invoice->load(['patient', 'clinic', 'items']);

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $invoice->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        $pdf = Pdf::loadView('finance.invoice-pdf', compact('invoice', 'currency', 'currencySymbol'));

        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }

    /**
     * Get invoice data for editing.
     */
    public function getInvoiceForEdit(Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to invoice.'
            ], 403);
        }

        // Load invoice with relationships
        $invoice->load(['patient', 'items']);

        return response()->json([
            'success' => true,
            'invoice' => [
                'id' => $invoice->id,
                'patient_id' => $invoice->patient_id,
                'due_date' => $invoice->due_date,
                'notes' => $invoice->notes,
                'total_amount' => $invoice->total_amount,
                'balance' => $invoice->balance,
                'items' => $invoice->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'item_type' => $item->item_type,
                    ];
                })
            ]
        ]);
    }

    /**
     * Update an existing invoice.
     */
    public function updateInvoice(Request $request, Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to invoice.'
            ], 403);
        }

        $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.item_type' => 'nullable|in:consultation,procedure,medication,lab_test,other',
            'payment_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|in:cash,card,bank_transfer,check,other',
            'payment_date' => 'nullable|date',
        ]);

        try {
            DB::beginTransaction();

            // Store current paid amount before updating
            $currentPaidAmount = $invoice->paid_amount ?? 0;

            // Update invoice basic info
            $invoice->update([
                'patient_id' => $request->patient_id,
                'due_date' => $request->due_date,
                'notes' => $request->notes,
            ]);

            // Delete existing items (without events to avoid interference)
            $invoice->items()->delete();

            // Add new items and calculate totals (without events)
            $subtotal = 0;
            foreach ($request->items as $itemData) {
                $total = $itemData['quantity'] * $itemData['unit_price'];
                $subtotal += $total;

                InvoiceItem::withoutEvents(function () use ($invoice, $itemData, $total) {
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'description' => $itemData['description'],
                        'quantity' => $itemData['quantity'],
                        'unit_price' => $itemData['unit_price'],
                        'total_price' => $total,
                        'item_type' => $itemData['item_type'] ?? 'other',
                    ]);
                });
            }

            // Update invoice totals (assuming no tax for now)
            $taxAmount = 0; // You can implement tax calculation here
            $totalAmount = $subtotal + $taxAmount;

            // Calculate new balance: total - (existing payments + new payment)
            $newPayment = $request->filled('payment_amount') && $request->payment_amount > 0
                ? floatval($request->payment_amount)
                : 0;

            $totalPaid = $currentPaidAmount + $newPayment;
            $newBalance = $totalAmount - $totalPaid;

            // Calculate the new status based on payment
            // We need to temporarily set the balance on the model to calculate status
            $invoice->balance = max(0, $newBalance);
            $newStatus = $invoice->calculateNewStatus();

            // Prepare update data
            $updateData = [
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'paid_amount' => $totalPaid,
                'balance' => max(0, $newBalance),
                'status' => $newStatus,
                'updated_at' => now(),
            ];

            // If a new payment was made, update payment method and date
            if ($newPayment > 0) {
                $updateData['payment_method'] = $request->payment_method;
                if (!$invoice->paid_at) {
                    $updateData['paid_at'] = $request->payment_date ?? now();
                }
            }

            // Set paid_at if fully paid and not already set
            if ($newStatus === 'paid' && !$invoice->paid_at) {
                $updateData['paid_at'] = now();
            }

            // Use raw DB update to avoid any Eloquent event issues
            DB::table('invoices')
                ->where('id', $invoice->id)
                ->update($updateData);

            // Refresh the model to get the updated values
            $invoice->refresh();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice updated successfully!' . ($newPayment > 0 ? ' Payment of ' . number_format($newPayment, 2) . ' recorded.' : '')
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Error updating invoice: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate secure token for invoice public access.
     */
    private function generateInvoiceToken(Invoice $invoice)
    {
        // Create a secure token based on invoice data and app key
        return hash('sha256', $invoice->id . $invoice->invoice_number . $invoice->created_at . config('app.key'));
    }

    /**
     * Get public PDF URL for invoice (for WhatsApp sharing).
     */
    public function getPublicPdfUrl(Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to invoice.'
            ], 403);
        }

        // Generate secure token
        $token = $this->generateInvoiceToken($invoice);

        // Create public URL
        $publicUrl = route('invoice.public.pdf', [
            'invoice' => $invoice->id,
            'token' => $token
        ]);

        return response()->json([
            'success' => true,
            'public_url' => $publicUrl,
            'invoice_number' => $invoice->invoice_number
        ]);
    }



    /**
     * Display financial reports dashboard.
     */
    public function reports()
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to financial reports.');
        }

        // Get basic report data
        $reportData = $this->getReportData($user);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.reports', $reportData + compact('currencySymbol'));
    }

    /**
     * Generate cash flow report.
     */
    public function cashFlowReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to cash flow reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $dateFrom = $request->date_from ? \Carbon\Carbon::parse($request->date_from) : now()->startOfMonth();
        $dateTo = $request->date_to ? \Carbon\Carbon::parse($request->date_to) : now()->endOfMonth();

        // Get cash flow data
        $cashFlowData = $this->getCashFlowData($user, $dateFrom, $dateTo);

        if ($request->wantsJson()) {
            return response()->json($cashFlowData);
        }

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.reports.cash-flow', compact('cashFlowData', 'dateFrom', 'dateTo', 'currencySymbol'));
    }

    /**
     * Render the Cash Flow report as a downloadable/printable PDF, matching
     * the Invoices Report pattern: clinic logo header via the shared
     * components.pdf-clinic-header partial, and the clinic's selected
     * currency symbol instead of a hardcoded '$'.
     */
    public function printCashFlowReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to cash flow reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $dateFrom = $request->date_from ? \Carbon\Carbon::parse($request->date_from) : now()->startOfMonth();
        $dateTo = $request->date_to ? \Carbon\Carbon::parse($request->date_to) : now()->endOfMonth();

        $cashFlowData = $this->getCashFlowData($user, $dateFrom, $dateTo);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        // Route to the Arabic-shaping mPDF renderer whenever the UI locale
        // is Arabic or the clinic's own name/address (always shown in the
        // shared pdf-clinic-header partial) contains Arabic text - DomPDF
        // cannot shape Arabic glyphs, so it renders them as disconnected,
        // visually-reversed letters.
        if (app()->getLocale() === 'ar'
            || $this->containsArabicText($this->clinicHeaderArabicCheckStrings($user->clinic_id))
        ) {
            return $this->printCashFlowReportArabic($cashFlowData, $dateFrom, $dateTo, $currencySymbol);
        }

        $pdf = Pdf::loadView('finance.reports.cash-flow-pdf', compact('cashFlowData', 'dateFrom', 'dateTo', 'currencySymbol'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream('cash-flow-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Render the Cash Flow report with proper Arabic shaping + RTL layout
     * via mPDF. See printInvoicesReportArabic()'s docblock for why DomPDF
     * can't be used when Arabic text is present.
     */
    private function printCashFlowReportArabic(array $cashFlowData, \Carbon\Carbon $dateFrom, \Carbon\Carbon $dateTo, string $currencySymbol)
    {
        $mpdf = $this->buildArabicSafeMpdf('portrait', __('Cash Flow Report'));

        $html = view('finance.reports.cash-flow-pdf-ar', compact('cashFlowData', 'dateFrom', 'dateTo', 'currencySymbol'))->render();
        $mpdf->WriteHTML($html);

        $filename = 'cash-flow-report-' . now()->format('Y-m-d') . '.pdf';

        return response($mpdf->Output($filename, \Mpdf\Output\Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Generate profit and loss report.
     */
    public function profitLossReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to profit and loss reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $dateFrom = $request->date_from ? \Carbon\Carbon::parse($request->date_from) : now()->startOfMonth();
        $dateTo = $request->date_to ? \Carbon\Carbon::parse($request->date_to) : now()->endOfMonth();

        // Get profit and loss data
        $profitLossData = $this->getProfitLossData($user, $dateFrom, $dateTo);

        if ($request->wantsJson()) {
            return response()->json($profitLossData);
        }

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.reports.profit-loss', compact('profitLossData', 'dateFrom', 'dateTo', 'currencySymbol'));
    }

    /**
     * Render the Profit & Loss report as a downloadable/printable PDF,
     * matching the Invoices Report pattern (clinic logo header + the
     * clinic's selected currency symbol instead of a hardcoded '$').
     */
    public function printProfitLossReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to profit and loss reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $dateFrom = $request->date_from ? \Carbon\Carbon::parse($request->date_from) : now()->startOfMonth();
        $dateTo = $request->date_to ? \Carbon\Carbon::parse($request->date_to) : now()->endOfMonth();

        $profitLossData = $this->getProfitLossData($user, $dateFrom, $dateTo);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        if (app()->getLocale() === 'ar'
            || $this->containsArabicText($this->clinicHeaderArabicCheckStrings($user->clinic_id))
        ) {
            return $this->printProfitLossReportArabic($profitLossData, $dateFrom, $dateTo, $currencySymbol);
        }

        $pdf = Pdf::loadView('finance.reports.profit-loss-pdf', compact('profitLossData', 'dateFrom', 'dateTo', 'currencySymbol'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream('profit-loss-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Render the Profit & Loss report with proper Arabic shaping + RTL
     * layout via mPDF. See printInvoicesReportArabic()'s docblock for why
     * DomPDF can't be used when Arabic text is present.
     */
    private function printProfitLossReportArabic(array $profitLossData, \Carbon\Carbon $dateFrom, \Carbon\Carbon $dateTo, string $currencySymbol)
    {
        $mpdf = $this->buildArabicSafeMpdf('portrait', __('Profit & Loss Report'));

        $html = view('finance.reports.profit-loss-pdf-ar', compact('profitLossData', 'dateFrom', 'dateTo', 'currencySymbol'))->render();
        $mpdf->WriteHTML($html);

        $filename = 'profit-loss-report-' . now()->format('Y-m-d') . '.pdf';

        return response($mpdf->Output($filename, \Mpdf\Output\Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Generate per-user financial performance report.
     */
    public function userPerformanceReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to user financial reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'user_id' => 'nullable|integer|exists:users,id',
            'module' => 'nullable|string|max:100',
        ]);

        $dateFrom = $request->date_from ? 
            \Carbon\Carbon::parse($request->date_from)->startOfDay() : now()->startOfMonth();
        $dateTo = $request->date_to ? 
            \Carbon\Carbon::parse($request->date_to)->endOfDay() : now()->endOfMonth();

        $selectedUserId = $request->filled('user_id') ? (int) $request->user_id : null;
        $selectedModule = filled($request->module) ? trim((string) $request->module) : null;

        $reportData = $this->getUserPerformanceData($user, $dateFrom, $dateTo, $selectedUserId, $selectedModule);

        if ($request->wantsJson()) {
            return response()->json($reportData);
        }

        $users = User::where('clinic_id', $user->clinic_id)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.reports.user-performance', compact(
            'reportData',
            'dateFrom',
            'dateTo',
            'users',
            'currencySymbol',
            'selectedUserId',
            'selectedModule'
        ));
    }

    /**
     * Render the Per-User Financial report as a downloadable/printable PDF,
     * matching the Invoices Report pattern (clinic logo header + the
     * clinic's selected currency symbol).
     */
    public function printUserPerformanceReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to user financial reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'user_id' => 'nullable|integer|exists:users,id',
            'module' => 'nullable|string|max:100',
        ]);

        $dateFrom = $request->date_from ?
            \Carbon\Carbon::parse($request->date_from)->startOfDay() : now()->startOfMonth();
        $dateTo = $request->date_to ?
            \Carbon\Carbon::parse($request->date_to)->endOfDay() : now()->endOfMonth();

        $selectedUserId = $request->filled('user_id') ? (int) $request->user_id : null;
        $selectedModule = filled($request->module) ? trim((string) $request->module) : null;

        $reportData = $this->getUserPerformanceData($user, $dateFrom, $dateTo, $selectedUserId, $selectedModule);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        $rowNames = array_map(fn ($row) => $row['user_name'] ?? null, $reportData['rows'] ?? []);

        if (app()->getLocale() === 'ar'
            || $this->containsArabicText($this->clinicHeaderArabicCheckStrings($user->clinic_id))
            || $this->containsArabicText($rowNames)
        ) {
            return $this->printUserPerformanceReportArabic($reportData, $dateFrom, $dateTo, $currencySymbol);
        }

        $pdf = Pdf::loadView('finance.reports.user-performance-pdf', compact('reportData', 'dateFrom', 'dateTo', 'currencySymbol'));
        $pdf->setPaper('a4', 'landscape');

        return $pdf->stream('user-performance-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Render the Per-User Financial report with proper Arabic shaping + RTL
     * layout via mPDF. See printInvoicesReportArabic()'s docblock for why
     * DomPDF can't be used when Arabic text is present.
     */
    private function printUserPerformanceReportArabic(array $reportData, \Carbon\Carbon $dateFrom, \Carbon\Carbon $dateTo, string $currencySymbol)
    {
        $mpdf = $this->buildArabicSafeMpdf('landscape', __('Per User Financial Report'));

        $html = view('finance.reports.user-performance-pdf-ar', compact('reportData', 'dateFrom', 'dateTo', 'currencySymbol'))->render();
        $mpdf->WriteHTML($html);

        $filename = 'user-performance-report-' . now()->format('Y-m-d') . '.pdf';

        return response($mpdf->Output($filename, \Mpdf\Output\Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Display the filterable invoices report: per period, category
     * (source module), item type, and user (invoice creator).
     */
    public function invoicesReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to invoices reports.');
        }

        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'category' => 'nullable|string|max:100',
            'item_type' => 'nullable|string|max:100',
            'user_id' => 'nullable|integer|exists:users,id',
        ]);

        $filters = $this->resolveInvoicesReportFilters($request);

        $rows = $this->buildInvoicesReportRows($user, $filters);

        $summary = $this->summarizeInvoicesReportRows($rows);

        $page = (int) $request->input('page', 1);
        $perPage = 25;
        $invoices = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $users = User::where('clinic_id', $user->clinic_id)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $categories = $this->getInvoiceReportCategories($user);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.reports.invoices', compact(
            'invoices',
            'summary',
            'users',
            'categories',
            'currencySymbol',
            'filters'
        ));
    }

    /**
     * Export the filtered invoices report to Excel.
     */
    public function exportInvoicesReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to invoices reports.');
        }

        $filters = $this->resolveInvoicesReportFilters($request);
        $rows = $this->buildInvoicesReportRows($user, $filters);

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\InvoicesReportExport($rows),
            'invoices-report-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    /**
     * Render the filtered invoices report as a printable PDF.
     *
     * Orientation is user-selectable via ?orientation=portrait|landscape
     * (defaults to portrait; any other value is ignored).
     *
     * When the active locale is Arabic, generation is routed through mPDF
     * instead of DomPDF: DomPDF cannot shape Arabic glyphs into their
     * connected presentation forms or apply the bidi algorithm, so Arabic
     * text came out as disconnected, visually-reversed letters (see
     * printInvoicesReportArabic() for the RTL/shaping setup, mirrored from
     * Master\DashboardController::featuresPdfArabic()). English/default
     * locale keeps using the existing DomPDF path unchanged.
     */
    public function printInvoicesReport(Request $request)
    {
        $user = auth()->user();

        if (!$user->canAccessFinance()) {
            abort(403, 'Access denied to invoices reports.');
        }

        $filters = $this->resolveInvoicesReportFilters($request);
        $invoices = $this->buildInvoicesReportRows($user, $filters);
        $summary = $this->summarizeInvoicesReportRows($invoices);

        $currency = DB::table('settings')
            ->where('clinic_id', $user->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        $orientation = $request->query('orientation') === 'landscape' ? 'landscape' : 'portrait';

        // Route to the Arabic-shaping mPDF renderer whenever the UI locale
        // is Arabic OR the report actually contains Arabic text (patient
        // names, staff names, item names, etc. can be in Arabic even while
        // the clinic's interface language is English). DomPDF has no
        // bidi/Arabic-presentation-forms support, so any Arabic text it
        // renders comes out with isolated, unshaped, left-to-right letters -
        // the exact "opposite/separated letters" symptom this fixes.
        if (app()->getLocale() === 'ar'
            || $this->invoicesReportContainsArabic($invoices)
            || $this->containsArabicText($this->clinicHeaderArabicCheckStrings($user->clinic_id))
        ) {
            return $this->printInvoicesReportArabic($invoices, $summary, $filters, $currencySymbol, $orientation);
        }

        $pdf = Pdf::loadView('finance.reports.invoices-pdf', compact('invoices', 'summary', 'filters', 'currencySymbol', 'orientation'));
        $pdf->setPaper('a4', $orientation);

        return $pdf->stream('invoices-report-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Detect whether any Arabic-script text appears in the report rows
     * (patient name, creator name, or item names), so the Arabic-shaping
     * mPDF renderer is used even when the clinic's active UI locale is
     * English but the underlying data (e.g. patient/staff names) is Arabic.
     */
    private function invoicesReportContainsArabic(\Illuminate\Support\Collection $rows): bool
    {
        foreach ($rows as $row) {
            if ($this->containsArabicText([$row->patient_name, $row->user_name, $row->item_types])) {
                return true;
            }
        }

        return false;
    }

    /**
     * True if any of the given strings contains Arabic-script text.
     *
     * Shared by every finance report's PDF-renderer decision: DomPDF has no
     * bidi/Arabic-presentation-forms support at all, so ANY Arabic text it
     * renders - not just report rows, but also the clinic name/address in
     * the shared pdf-clinic-header partial every report PDF includes -
     * comes out as disconnected, visually-reversed letters. Whenever this
     * returns true the report must be routed through the mPDF-based
     * Arabic-safe renderer instead.
     */
    private function containsArabicText(array $strings): bool
    {
        foreach ($strings as $text) {
            if ($text && preg_match('/[\x{0600}-\x{06FF}]/u', (string) $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strings worth scanning for Arabic script that are common to every
     * finance report PDF regardless of its own row data: the clinic's own
     * name and address, which appear in the pdf-clinic-header partial on
     * every single finance report PDF.
     */
    private function clinicHeaderArabicCheckStrings(?int $clinicId): array
    {
        $info = \App\Helpers\ClinicHelper::getClinicInfo($clinicId);

        return [$info['name'] ?? null, $info['address'] ?? null];
    }

    /**
     * Build a ready-to-use mPDF instance configured for Arabic shaping +
     * RTL layout, shared by every finance report's Arabic-safe PDF
     * renderer. Mirrors printInvoicesReportArabic()'s original setup
     * (itself mirrored from Master\DashboardController::featuresPdfArabic()).
     *
     * 'xbriyaz' is mPDF's bundled Arabic-shaping font - it has full Arabic
     * OTL (ligature/joining) support out of the box, unlike the Amiri TTF
     * shipped in storage/fonts/ which mPDF's parser can't read. Kashida
     * (tatweel) insertion is disabled for readability.
     */
    private function buildArabicSafeMpdf(string $orientation, string $title): \Mpdf\Mpdf
    {
        $tempDir = storage_path('mpdf/temp');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $fontDirs = $defaultConfig['fontDir'];
        $fontDirs[] = storage_path('fonts');

        $defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
        $fontData = $defaultFontConfig['fontdata'];

        foreach ($fontData as $family => &$cfg) {
            if (is_array($cfg) && array_key_exists('useKashida', $cfg)) {
                $cfg['useKashida'] = 0;
            }
        }
        unset($cfg);

        $mpdf = new \Mpdf\Mpdf([
            'mode'              => 'utf-8',
            'format'            => $orientation === 'landscape' ? 'A4-L' : 'A4',
            'tempDir'           => $tempDir,
            'fontDir'           => $fontDirs,
            'fontdata'          => $fontData,
            'default_font'      => 'xbriyaz',
            'autoScriptToLang'  => true,
            'autoLangToFont'    => true,
            'directionality'    => 'rtl',
            'margin_left'       => 10,
            'margin_right'      => 10,
            'margin_top'        => 12,
            'margin_bottom'     => 12,
        ]);

        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle($title);

        return $mpdf;
    }

    /**
     * Render the Invoices Report PDF with proper Arabic shaping and RTL
     * layout via mPDF. DomPDF has no bidi/Arabic-presentation-forms support
     * at all (it renders each letter in isolated form, left-to-right,
     * which is exactly the "ر ي ت ا و ف ل ا" symptom reported), whereas
     * mPDF ships native Arabic shaping + bidi reordering once
     * 'directionality' is set to 'rtl' - no manual glyph reversal needed.
     *
     * 'xbriyaz' is mPDF's bundled Arabic-shaping font (same one already
     * relied on for the Arabic Features PDF) - it has full Arabic OTL
     * (ligature/joining) support out of the box, unlike the Amiri TTF
     * shipped in storage/fonts/ which mPDF's parser can't read (see the
     * comment in featuresPdfArabic()). Kashida (tatweel) insertion is
     * disabled for the same readability reason as that method.
     */
    private function printInvoicesReportArabic(
        \Illuminate\Support\Collection $invoices,
        array $summary,
        array $filters,
        string $currencySymbol,
        string $orientation
    ) {
        $mpdf = $this->buildArabicSafeMpdf($orientation, __('Invoices Report'));

        $html = view('finance.reports.invoices-pdf-ar', compact('invoices', 'summary', 'filters', 'currencySymbol', 'orientation'))->render();
        $mpdf->WriteHTML($html);

        $filename = 'invoices-report-' . now()->format('Y-m-d') . '.pdf';

        return response($mpdf->Output($filename, \Mpdf\Output\Destination::STRING_RETURN), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Normalize the invoices report request filters into a plain array
     * shared by the screen, Excel export, and PDF print paths.
     */
    private function resolveInvoicesReportFilters(Request $request): array
    {
        return [
            'date_from' => $request->date_from
                ? \Carbon\Carbon::parse($request->date_from)->startOfDay()
                : now()->startOfMonth(),
            'date_to' => $request->date_to
                ? \Carbon\Carbon::parse($request->date_to)->endOfDay()
                : now()->endOfMonth(),
            'category' => filled($request->category) ? trim((string) $request->category) : null,
            'item_type' => filled($request->item_type) ? trim((string) $request->item_type) : null,
            'user_id' => $request->filled('user_id') ? (int) $request->user_id : null,
        ];
    }

    /**
     * Build the unified, filtered rows for the Invoices Report.
     *
     * "Invoices" in ConCure actually live in three separate tables:
     * generic Invoice (finance/quick-visit/dental...), AestheticInvoice,
     * and MedicineSaleInvoice (Pharmacy/Inventory). This merges all three
     * into one normalized, sorted collection so the report reflects every
     * invoice a clinic issues, not just the generic `invoices` table.
     *
     * "Category" maps to: 'dental' (generic Invoice linked to a dental
     * treatment), 'aesthetic' (AestheticInvoice), 'medicine_sale'
     * (MedicineSaleInvoice/Pharmacy), 'finance' (generic Invoice with no
     * source_module), or any other source_module value on generic
     * Invoice. "Item type" only applies to generic Invoice line items
     * (Aesthetic/Pharmacy invoices don't carry item types), so Aesthetic
     * and Pharmacy rows are excluded whenever an item_type filter is set.
     */
    private function buildInvoicesReportRows($user, array $filters): \Illuminate\Support\Collection
    {
        $rows = collect();

        $includeGenericInvoices = empty($filters['category'])
            || in_array($filters['category'], ['dental', 'finance'], true)
            || !in_array($filters['category'], ['aesthetic', 'medicine_sale'], true);

        if ($includeGenericInvoices) {
            $query = Invoice::with(['patient', 'creator', 'items', 'dentalTreatment'])
                ->where('clinic_id', $user->clinic_id)
                ->byDateRange($filters['date_from'], $filters['date_to']);

            if (!empty($filters['category'])) {
                if ($filters['category'] === 'dental') {
                    $query->whereHas('dentalTreatment');
                } elseif ($filters['category'] === 'finance') {
                    $query->whereDoesntHave('dentalTreatment')
                        ->where(function ($q) {
                            $q->whereNull('source_module')->orWhere('source_module', 'finance');
                        });
                } elseif (!in_array($filters['category'], ['aesthetic', 'medicine_sale'], true)) {
                    $query->where('source_module', $filters['category']);
                }
            }

            if (!empty($filters['item_type'])) {
                $query->whereHas('items', function ($q) use ($filters) {
                    $q->where('item_type', $filters['item_type']);
                });
            }

            if (!empty($filters['user_id'])) {
                $query->where('created_by', $filters['user_id']);
            }

            foreach ($query->get() as $invoice) {
                $category = $invoice->dentalTreatment ? 'dental' : ($invoice->source_module ?: 'finance');

                $rows->push((object) [
                    'invoice_number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date,
                    'patient_name' => $invoice->patient ? $invoice->patient->full_name : null,
                    'category' => $category,
                    'category_label' => ucfirst(str_replace('_', ' ', $category)),
                    'item_types' => $invoice->items->pluck('item_type')->filter()->unique()
                        ->map(fn ($t) => ucfirst(str_replace('_', ' ', $t)))->implode(', '),
                    'user_name' => $invoice->creator ? $invoice->creator->full_name : null,
                    'status' => $invoice->status,
                    'subtotal' => (float) $invoice->subtotal,
                    'tax_amount' => (float) $invoice->tax_amount,
                    'discount_amount' => (float) $invoice->discount_amount,
                    'total_amount' => (float) $invoice->total_amount,
                    'paid_amount' => (float) $invoice->paid_amount,
                    'balance' => (float) $invoice->balance,
                    'print_route' => $invoice->invoice_number ? route('finance.invoices.print', $invoice) : null,
                ]);
            }
        }

        // Aesthetic invoices don't carry item types - skip whenever an
        // item_type filter is active (there's nothing that could match).
        if (empty($filters['item_type']) && (empty($filters['category']) || $filters['category'] === 'aesthetic')) {
            $query = AestheticInvoice::with(['patient', 'creator', 'items.treatment'])
                ->where('clinic_id', $user->clinic_id)
                ->byDateRange($filters['date_from'], $filters['date_to']);

            if (!empty($filters['user_id'])) {
                $query->where('created_by', $filters['user_id']);
            }

            foreach ($query->get() as $invoice) {
                // Aesthetic invoices don't have a separate "item_type" taxonomy
                // like dental/finance invoices do, but they do have line items -
                // show each item's treatment name (falling back to its free-text
                // description) so the report isn't blank here.
                $itemNames = $invoice->items
                    ->map(fn ($item) => $item->treatment->name ?? $item->description)
                    ->filter()
                    ->unique()
                    ->implode(', ');

                $rows->push((object) [
                    'invoice_number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date,
                    'patient_name' => $invoice->patient ? $invoice->patient->full_name : null,
                    'category' => 'aesthetic',
                    'category_label' => 'Aesthetic',
                    'item_types' => $itemNames,
                    'user_name' => $invoice->creator ? $invoice->creator->full_name : null,
                    'status' => $invoice->status,
                    'subtotal' => (float) $invoice->subtotal,
                    'tax_amount' => (float) $invoice->tax_amount,
                    'discount_amount' => (float) $invoice->discount_amount,
                    'total_amount' => (float) $invoice->total_amount,
                    'paid_amount' => (float) $invoice->paid_amount,
                    'balance' => (float) $invoice->balance,
                    'print_route' => route('aesthetic.invoices.show', $invoice),
                ]);
            }
        }

        // Pharmacy/Inventory sale invoices don't carry item types either.
        if (empty($filters['item_type']) && (empty($filters['category']) || $filters['category'] === 'medicine_sale')) {
            $query = MedicineSaleInvoice::with(['patient', 'user', 'items.medicine'])
                ->where('clinic_id', $user->clinic_id)
                ->whereBetween('sold_at', [$filters['date_from'], $filters['date_to']]);

            if (!empty($filters['user_id'])) {
                $query->where('user_id', $filters['user_id']);
            }

            foreach ($query->get() as $invoice) {
                $total = (float) $invoice->total;
                $paid = (float) $invoice->paid_amount;

                // Pharmacy sales don't use the dental/finance "item_type"
                // taxonomy either, but each line item sold a specific
                // medicine - list the medicine names sold on this invoice.
                $itemNames = $invoice->items
                    ->map(fn ($item) => $item->medicine->name ?? null)
                    ->filter()
                    ->unique()
                    ->implode(', ');

                $rows->push((object) [
                    'invoice_number' => $invoice->invoice_number,
                    'date' => $invoice->sold_at,
                    'patient_name' => $invoice->patient ? $invoice->patient->full_name : null,
                    'category' => 'medicine_sale',
                    'category_label' => 'Pharmacy / Inventory',
                    'item_types' => $itemNames,
                    'user_name' => $invoice->user ? $invoice->user->full_name : null,
                    'status' => $invoice->status,
                    'subtotal' => (float) $invoice->subtotal,
                    'tax_amount' => (float) $invoice->tax,
                    'discount_amount' => (float) $invoice->discount,
                    'total_amount' => $total,
                    'paid_amount' => $paid,
                    'balance' => $total - $paid,
                    'print_route' => route('medicines.sales.show', $invoice),
                ]);
            }
        }

        return $rows->sortByDesc(fn ($row) => $row->date)->values();
    }

    /**
     * Totals for the filtered invoices report (independent of pagination).
     */
    private function summarizeInvoicesReportRows(\Illuminate\Support\Collection $rows): array
    {
        return [
            'count' => $rows->count(),
            'subtotal' => (float) $rows->sum('subtotal'),
            'tax_amount' => (float) $rows->sum('tax_amount'),
            'discount_amount' => (float) $rows->sum('discount_amount'),
            'total_amount' => (float) $rows->sum('total_amount'),
            'paid_amount' => (float) $rows->sum('paid_amount'),
            'balance' => (float) $rows->sum('balance'),
        ];
    }

    /**
     * Distinct categories (source modules) available for this clinic's
     * invoices, for the filter dropdown. Always includes 'dental' and
     * 'finance' as normalized virtual buckets.
     */
    private function getInvoiceReportCategories($user): array
    {
        $sourceModules = Invoice::where('clinic_id', $user->clinic_id)
            ->whereNotNull('source_module')
            ->distinct()
            ->pluck('source_module')
            ->filter()
            ->values()
            ->all();

        $categories = array_unique(array_merge(['dental', 'finance', 'aesthetic', 'medicine_sale'], $sourceModules));
        sort($categories);

        $labels = [
            'medicine_sale' => 'Pharmacy / Inventory',
        ];

        return array_combine(
            $categories,
            array_map(fn ($c) => $labels[$c] ?? ucfirst(str_replace('_', ' ', $c)), $categories)
        );
    }

    /**
     * Get financial statistics.
     */
    private function getFinancialStats($user): array
    {
        $stats = [];

        // Base queries - FILTER BY CLINIC
        $invoicesQuery = Invoice::where('clinic_id', $user->clinic_id);
        $aestheticInvoicesQuery = AestheticInvoice::where('clinic_id', $user->clinic_id);
        $medicineSaleInvoicesQuery = MedicineSaleInvoice::where('clinic_id', $user->clinic_id);
        $expensesQuery = Expense::where('clinic_id', $user->clinic_id);
        $receiptsQuery = Receipt::where('clinic_id', $user->clinic_id);



        // Current month stats
        $currentMonth = now()->startOfMonth();
        $currentMonthEnd = now()->endOfMonth();

        $monthlyInvoiceRevenue = $invoicesQuery->clone()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('total_amount');

        $monthlyReceiptRevenue = $receiptsQuery->clone()
            ->approved()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('amount');

        // Aesthetic invoice revenue
        $monthlyAestheticRevenue = $aestheticInvoicesQuery->clone()
            ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
            ->sum('total_amount');

        $monthlyMedicineRevenue = $medicineSaleInvoicesQuery->clone()
            ->whereBetween('sold_at', [$currentMonth, $currentMonthEnd])
            ->sum('total');

        $monthlyOrthodonticRevenue = OrthodonticPayment::where('clinic_id', $user->clinic_id)
            ->whereBetween('payment_date', [$currentMonth->toDateString(), $currentMonthEnd->toDateString()])
            ->sum('amount');

        $monthlyInvoicePayments = $invoicesQuery->clone()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('paid_amount');

        $monthlyAestheticPayments = $aestheticInvoicesQuery->clone()
            ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
            ->sum('paid_amount');

        $monthlyMedicinePayments = $medicineSaleInvoicesQuery->clone()
            ->whereBetween('sold_at', [$currentMonth, $currentMonthEnd])
            ->sum('paid_amount');

        $monthlyOrthodonticPayments = OrthodonticPayment::where('clinic_id', $user->clinic_id)
            ->whereBetween('payment_date', [$currentMonth->toDateString(), $currentMonthEnd->toDateString()])
            ->sum('amount');

        $monthlyRevenueSummary = $this->buildClinicRevenueSummary(
            $monthlyInvoiceRevenue,
            $monthlyAestheticRevenue,
            $monthlyReceiptRevenue,
            $monthlyInvoicePayments,
            $monthlyAestheticPayments,
        );

        // Total clinic revenue includes invoice totals, aesthetic invoice totals, receipts, and tracked paid amounts.
        $stats['monthlyRevenue'] = $monthlyRevenueSummary['total'] + $monthlyMedicineRevenue + $monthlyOrthodonticRevenue;
        $stats['monthlyReceipts'] = $monthlyReceiptRevenue;
        $stats['monthlyCollectedPayments'] = $monthlyRevenueSummary['invoice_payments']
            + $monthlyRevenueSummary['aesthetic_payments']
            + $monthlyMedicinePayments
            + $monthlyOrthodonticPayments;

        $stats['monthlyExpenses'] = $expensesQuery->clone()
            ->approved()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('amount');

        $stats['monthlyProfit'] = $stats['monthlyRevenue'] - $stats['monthlyExpenses'];

        // Outstanding amounts - Include ALL unpaid balances (sent, overdue, partial_paid)
        $stats['outstandingInvoices'] = $invoicesQuery->clone()
            ->whereIn('status', ['sent', 'overdue', 'partial_paid'])
            ->sum('balance');

        // Aesthetic outstanding
        $stats['outstandingInvoices'] += $aestheticInvoicesQuery->clone()
            ->whereIn('status', ['sent', 'overdue', 'partial'])
            ->sum('balance');

        $stats['outstandingInvoices'] += $medicineSaleInvoicesQuery->clone()
            ->whereColumn('paid_amount', '<', 'total')
            ->get(['total', 'paid_amount'])
            ->sum(fn ($invoice) => max(0, (float) $invoice->total - (float) $invoice->paid_amount));

        // Partial payments balance (subset of outstanding)
        $stats['partialPaymentsBalance'] = $invoicesQuery->clone()
            ->where('status', 'partial_paid')
            ->sum('balance');

        $stats['partialPaymentsBalance'] += $aestheticInvoicesQuery->clone()
            ->where('status', 'partial')
            ->sum('balance');

        $stats['partialPaymentsBalance'] += $medicineSaleInvoicesQuery->clone()
            ->where('paid_amount', '>', 0)
            ->whereColumn('paid_amount', '<', 'total')
            ->get(['total', 'paid_amount'])
            ->sum(fn ($invoice) => max(0, (float) $invoice->total - (float) $invoice->paid_amount));

        $stats['partialPaymentsCount'] = $invoicesQuery->clone()
            ->where('status', 'partial_paid')
            ->count();

        $stats['partialPaymentsCount'] += $aestheticInvoicesQuery->clone()
            ->where('status', 'partial')
            ->count();

        $stats['partialPaymentsCount'] += $medicineSaleInvoicesQuery->clone()
            ->where('paid_amount', '>', 0)
            ->whereColumn('paid_amount', '<', 'total')
            ->count();

        $stats['pendingReceipts'] = $receiptsQuery->clone()
            ->pending()
            ->sum('amount');

        $stats['pendingExpenses'] = $expensesQuery->clone()
            ->pending()
            ->sum('amount');

        // Counts
        $stats['totalInvoices'] = $invoicesQuery->clone()->count();
        $stats['totalInvoices'] += $aestheticInvoicesQuery->clone()->count();
        $stats['totalInvoices'] += $medicineSaleInvoicesQuery->clone()->count();

        $stats['overdueInvoices'] = $invoicesQuery->clone()->overdue()->count();
        $stats['overdueInvoices'] += $aestheticInvoicesQuery->clone()->overdue()->count();
        $stats['totalReceipts'] = $receiptsQuery->clone()->count();
        $stats['pendingReceiptCount'] = $receiptsQuery->clone()->pending()->count();
        $stats['pendingExpenseCount'] = $expensesQuery->clone()->pending()->count();

        // Monthly Cash flow calculation (current month only)
        // Total cash in = Invoice payments + Aesthetic invoice payments + Other receipts (current month)
        $monthlyOtherReceipts = $receiptsQuery->clone()
            ->approved()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('amount');

        $monthlyCashIn = $monthlyInvoicePayments + $monthlyAestheticPayments + $monthlyMedicinePayments + $monthlyOrthodonticPayments + $monthlyOtherReceipts;

        // Total cash out = Expenses (current month)
        $monthlyCashOut = $expensesQuery->clone()
            ->approved()
            ->byDateRange($currentMonth, $currentMonthEnd)
            ->sum('amount');

        $stats['monthlyCashFlow'] = $monthlyCashIn - $monthlyCashOut;
        $stats['monthlyCashIn'] = $monthlyCashIn;
        $stats['monthlyCashOut'] = $monthlyCashOut;

        // Set cashFlow to monthly cash flow for dashboard display
        $stats['cashFlow'] = $stats['monthlyCashFlow'];

        // ──────────────────────────────────────────
        // Revenue by Department / Module
        // ──────────────────────────────────────────
        $stats['deptRevenue'] = [
            'aesthetic' => [
                'label' => 'Aesthetic',
                'icon' => 'fa-spa',
                'color' => 'primary',
                'revenue' => $aestheticInvoicesQuery->clone()
                    ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
                    ->sum('total_amount'),
                'paid' => $aestheticInvoicesQuery->clone()
                    ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
                    ->sum('paid_amount'),
            ],
            'dental' => [
                'label' => 'Dental',
                'icon' => 'fa-tooth',
                'color' => 'danger',
                'revenue' => $invoicesQuery->clone()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->whereHas('dentalTreatment')
                    ->sum('total_amount'),
                'paid' => $invoicesQuery->clone()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->whereHas('dentalTreatment')
                    ->sum('paid_amount'),
            ],
            'medicine' => [
                'label' => 'Medicine / Pharmacy',
                'icon' => 'fa-pills',
                'color' => 'success',
                'revenue' => \App\Models\MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
                    ->whereBetween('sold_at', [$currentMonth, $currentMonthEnd])
                    ->sum('total'),
                'paid' => \App\Models\MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
                    ->whereBetween('sold_at', [$currentMonth, $currentMonthEnd])
                    ->sum('paid_amount'),
            ],
            'orthodontics' => [
                'label' => 'Orthodontics',
                'icon' => 'fa-teeth-open',
                'color' => 'secondary',
                'revenue' => OrthodonticPayment::where('clinic_id', $user->clinic_id)
                    ->whereBetween('payment_date', [$currentMonth->toDateString(), $currentMonthEnd->toDateString()])
                    ->sum('amount'),
                'paid' => OrthodonticPayment::where('clinic_id', $user->clinic_id)
                    ->whereBetween('payment_date', [$currentMonth->toDateString(), $currentMonthEnd->toDateString()])
                    ->sum('amount'),
            ],
            'general' => [
                'label' => 'General Clinic',
                'icon' => 'fa-hospital',
                'color' => 'info',
                'revenue' => $invoicesQuery->clone()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->whereDoesntHave('dentalTreatment')
                    ->sum('total_amount'),
                'paid' => $invoicesQuery->clone()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->whereDoesntHave('dentalTreatment')
                    ->sum('paid_amount'),
            ],
            'receipts' => [
                'label' => 'Receipts',
                'icon' => 'fa-receipt',
                'color' => 'warning',
                'revenue' => $receiptsQuery->clone()
                    ->approved()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->sum('amount'),
                'paid' => $receiptsQuery->clone()
                    ->approved()
                    ->byDateRange($currentMonth, $currentMonthEnd)
                    ->sum('amount'),
            ],
        ];

        $stats['deptTotalRevenue'] = collect($stats['deptRevenue'])->sum('revenue');

        // Recent activity
        $stats['recentInvoices'] = $invoicesQuery->clone()
            ->with(['patient'])
            ->latest()
            ->limit(5)
            ->get();

        $stats['recentMedicineSales'] = $medicineSaleInvoicesQuery->clone()
            ->with(['patient', 'user'])
            ->latest('sold_at')
            ->limit(5)
            ->get();

        $stats['recentReceipts'] = $receiptsQuery->clone()
            ->with(['creator'])
            ->latest()
            ->limit(5)
            ->get();

        $stats['recentExpenses'] = $expensesQuery->clone()
            ->with(['creator'])
            ->latest()
            ->limit(5)
            ->get();

        return $stats;
    }

    /**
     * Apply the finance status filter semantics to medicine sales.
     */
    private function applyMedicineSaleStatusFilter($query, string $status): void
    {
        if ($status === 'paid') {
            $query->whereColumn('paid_amount', '>=', 'total');
            return;
        }

        if ($status === 'partial_paid') {
            $query->where('paid_amount', '>', 0)
                ->whereColumn('paid_amount', '<', 'total');
            return;
        }

        // Medicine sales do not have draft/sent/overdue/cancelled states.
        $query->whereRaw('1 = 0');
    }

    /**
     * Get currency symbol for a given currency code
     */
    private function getCurrencySymbol($currencyCode): string
    {
        $symbols = [
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'IQD' => 'د.ع',
            'JOD' => 'د.أ',
            'EGP' => 'ج.م',
        ];

        return $symbols[$currencyCode] ?? '$';
    }

    /**
     * Get report data for reports dashboard.
     */
    private function getReportData($user): array
    {
        $data = [];

        // Base queries filtered by clinic
        $invoicesQuery = Invoice::where('clinic_id', $user->clinic_id);
        $expensesQuery = Expense::where('clinic_id', $user->clinic_id);
        $receiptsQuery = Receipt::where('clinic_id', $user->clinic_id);

        // Current month data
        $currentMonth = now()->startOfMonth();
        $currentMonthEnd = now()->endOfMonth();

        $currentMonthInvoiceRevenue = $invoicesQuery->clone()->byDateRange($currentMonth, $currentMonthEnd)->sum('total_amount');
        $currentMonthAestheticRevenue = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
            ->sum('total_amount');
        $currentMonthMedicineRevenue = MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
            ->whereBetween('sold_at', [$currentMonth, $currentMonthEnd])
            ->sum('total');
        $currentMonthInvoicePayments = $invoicesQuery->clone()->byDateRange($currentMonth, $currentMonthEnd)->sum('paid_amount');
        $currentMonthAestheticPayments = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($currentMonth->toDateString(), $currentMonthEnd->toDateString())
            ->sum('paid_amount');
        $currentMonthReceiptRevenue = $receiptsQuery->clone()->approved()->byDateRange($currentMonth, $currentMonthEnd)->sum('amount');

        $currentMonthRevenueSummary = $this->buildClinicRevenueSummary(
            $currentMonthInvoiceRevenue,
            $currentMonthAestheticRevenue,
            $currentMonthReceiptRevenue,
            $currentMonthInvoicePayments,
            $currentMonthAestheticPayments,
        );

        $data['currentMonth'] = [
            'revenue' => $currentMonthRevenueSummary['total'] + $currentMonthMedicineRevenue,
            'expenses' => $expensesQuery->clone()->approved()->byDateRange($currentMonth, $currentMonthEnd)->sum('amount'),
        ];
        $data['currentMonth']['profit'] = $data['currentMonth']['revenue'] - $data['currentMonth']['expenses'];

        // Previous month data for comparison
        $previousMonth = now()->subMonth()->startOfMonth();
        $previousMonthEnd = now()->subMonth()->endOfMonth();

        $previousMonthInvoiceRevenue = $invoicesQuery->clone()->byDateRange($previousMonth, $previousMonthEnd)->sum('total_amount');
        $previousMonthAestheticRevenue = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($previousMonth->toDateString(), $previousMonthEnd->toDateString())
            ->sum('total_amount');
        $previousMonthMedicineRevenue = MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
            ->whereBetween('sold_at', [$previousMonth, $previousMonthEnd])
            ->sum('total');
        $previousMonthInvoicePayments = $invoicesQuery->clone()->byDateRange($previousMonth, $previousMonthEnd)->sum('paid_amount');
        $previousMonthAestheticPayments = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($previousMonth->toDateString(), $previousMonthEnd->toDateString())
            ->sum('paid_amount');
        $previousMonthReceiptRevenue = $receiptsQuery->clone()->approved()->byDateRange($previousMonth, $previousMonthEnd)->sum('amount');

        $previousMonthRevenueSummary = $this->buildClinicRevenueSummary(
            $previousMonthInvoiceRevenue,
            $previousMonthAestheticRevenue,
            $previousMonthReceiptRevenue,
            $previousMonthInvoicePayments,
            $previousMonthAestheticPayments,
        );

        $data['previousMonth'] = [
            'revenue' => $previousMonthRevenueSummary['total'] + $previousMonthMedicineRevenue,
            'expenses' => $expensesQuery->clone()->approved()->byDateRange($previousMonth, $previousMonthEnd)->sum('amount'),
        ];
        $data['previousMonth']['profit'] = $data['previousMonth']['revenue'] - $data['previousMonth']['expenses'];

        // Year to date
        $yearStart = now()->startOfYear();
        $yearToDateInvoiceRevenue = $invoicesQuery->clone()->byDateRange($yearStart, now())->sum('total_amount');
        $yearToDateAestheticRevenue = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($yearStart->toDateString(), now()->toDateString())
            ->sum('total_amount');
        $yearToDateMedicineRevenue = MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
            ->whereBetween('sold_at', [$yearStart, now()])
            ->sum('total');
        $yearToDateInvoicePayments = $invoicesQuery->clone()->byDateRange($yearStart, now())->sum('paid_amount');
        $yearToDateAestheticPayments = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($yearStart->toDateString(), now()->toDateString())
            ->sum('paid_amount');
        $yearToDateReceiptRevenue = $receiptsQuery->clone()->approved()->byDateRange($yearStart, now())->sum('amount');

        $yearToDateRevenueSummary = $this->buildClinicRevenueSummary(
            $yearToDateInvoiceRevenue,
            $yearToDateAestheticRevenue,
            $yearToDateReceiptRevenue,
            $yearToDateInvoicePayments,
            $yearToDateAestheticPayments,
        );

        $data['yearToDate'] = [
            'revenue' => $yearToDateRevenueSummary['total'] + $yearToDateMedicineRevenue,
            'expenses' => $expensesQuery->clone()->approved()->byDateRange($yearStart, now())->sum('amount'),
        ];
        $data['yearToDate']['profit'] = $data['yearToDate']['revenue'] - $data['yearToDate']['expenses'];

        return $data;
    }

    /**
     * Get cash flow data for specified period.
     */
    private function getCashFlowData($user, $dateFrom, $dateTo): array
    {
        $data = [];

        // Cash inflows (invoices + receipts + aesthetic invoices)
        $invoiceInflows = Invoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom, $dateTo)
            ->selectRaw('DATE(created_at) as date, SUM(total_amount) as amount')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Cash inflows from aesthetic invoices
        $aestheticInflows = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom->toDateString(), $dateTo->toDateString())
            ->selectRaw('DATE(created_at) as date, SUM(total_amount) as amount')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $medicineSaleInflows = MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
            ->whereBetween('sold_at', [$dateFrom, $dateTo])
            ->selectRaw('DATE(sold_at) as date, SUM(total) as amount')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Cash inflows from receipts (approved only)
        $receiptInflows = Receipt::where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->selectRaw('DATE(receipt_date) as date, SUM(amount) as amount')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Merge inflows from invoices, receipts, and aesthetic invoices
        $inflows = $this->mergeInflowsByDate($invoiceInflows, $receiptInflows, $aestheticInflows, $medicineSaleInflows);

        // Cash outflows (expenses)
        $outflows = Expense::where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->selectRaw('DATE(expense_date) as date, SUM(amount) as amount')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $data['inflows'] = $inflows;
        $data['outflows'] = $outflows;
        $data['totalInflows'] = $inflows->sum('amount');
        $data['totalOutflows'] = $outflows->sum('amount');
        $data['netCashFlow'] = $data['totalInflows'] - $data['totalOutflows'];

        return $data;
    }

    /**
     * Get profit and loss data for specified period.
     */
    private function getProfitLossData($user, $dateFrom, $dateTo): array
    {
        $data = [];

        // Revenue breakdown from invoices
        $revenue = Invoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom, $dateTo)
            ->with('items')
            ->get();

        $revenueByType = $revenue->flatMap->items
            ->groupBy('item_type')
            ->map(function ($items) {
                return $items->sum(function ($item) {
                    return $item->quantity * $item->unit_price;
                });
            });

        // Add receipts to revenue
        $receipts = Receipt::where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->get();

        $receiptsByCategory = $receipts->groupBy('category')
            ->map(function ($receipts) {
                return $receipts->sum('amount');
            });

        // Merge receipt categories into revenue by type
        foreach ($receiptsByCategory as $category => $amount) {
            if (!isset($revenueByType[$category])) {
                $revenueByType[$category] = 0;
            }
            $revenueByType[$category] += $amount;
        }

        // Expense breakdown
        $expenses = Expense::where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->get();

        $expensesByCategory = $expenses->groupBy('category')
            ->map(function ($expenses) {
                return $expenses->sum('amount');
            });

        $aestheticRevenue = AestheticInvoice::where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom->toDateString(), $dateTo->toDateString())
            ->get();
        $medicineRevenue = MedicineSaleInvoice::where('clinic_id', $user->clinic_id)
            ->whereBetween('sold_at', [$dateFrom, $dateTo])
            ->get();

        $invoiceTotal = $revenue->sum('total_amount');
        $aestheticTotal = $aestheticRevenue->sum('total_amount');
        $medicineTotal = $medicineRevenue->sum('total');
        $invoicePaymentsTotal = $revenue->sum('paid_amount');
        $aestheticPaymentsTotal = $aestheticRevenue->sum('paid_amount');
        $receiptTotal = $receipts->sum('amount');

        if ($aestheticTotal > 0) {
            $revenueByType['aesthetic_invoices'] = ($revenueByType['aesthetic_invoices'] ?? 0) + $aestheticTotal;
        }

        if ($invoicePaymentsTotal > 0) {
            $revenueByType['invoice_payments'] = ($revenueByType['invoice_payments'] ?? 0) + $invoicePaymentsTotal;
        }

        if ($aestheticPaymentsTotal > 0) {
            $revenueByType['aesthetic_payments'] = ($revenueByType['aesthetic_payments'] ?? 0) + $aestheticPaymentsTotal;
        }

        if ($medicineTotal > 0) {
            $revenueByType['medicine_sales'] = ($revenueByType['medicine_sales'] ?? 0) + $medicineTotal;
        }

        $revenueSummary = $this->buildClinicRevenueSummary(
            $invoiceTotal,
            $aestheticTotal,
            $receiptTotal,
            $invoicePaymentsTotal,
            $aestheticPaymentsTotal,
        );

        $data['revenue'] = [
            'total' => $revenueSummary['total'] + $medicineTotal,
            'byType' => $revenueByType,
        ];

        $data['expenses'] = [
            'total' => $expenses->sum('amount'),
            'byCategory' => $expensesByCategory,
        ];

        $data['grossProfit'] = $data['revenue']['total'] - $data['expenses']['total'];
        $data['profitMargin'] = $data['revenue']['total'] > 0
            ? ($data['grossProfit'] / $data['revenue']['total']) * 100
            : 0;

        return $data;
    }

    /**
     * Build a per-user financial summary for the requested date range.
     */
    private function getUserPerformanceData($user, $dateFrom, $dateTo, ?int $selectedUserId = null, ?string $selectedModule = null): array
    {
        $clinicUsers = User::where('clinic_id', $user->clinic_id)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->keyBy('id');

        $rows = [];
        $availableModules = [];

        $ensureRow = function ($userId, ?User $responsibleUser = null) use (&$rows, $clinicUsers) {
            $key = $userId ?: 'unassigned';

            if (!isset($rows[$key])) {
                $responsibleUser = $responsibleUser ?: ($userId ? $clinicUsers->get($userId) : null);
                $rows[$key] = [
                    'user_id' => $userId,
                    'user_name' => $responsibleUser?->full_name ?? __('Unassigned'),
                    'role' => $responsibleUser?->role ?? __('unassigned'),
                    'billed_revenue' => 0.0,
                    'collected_payments' => 0.0,
                    'other_receipts' => 0.0,
                    'total_revenue' => 0.0,
                    'expenses' => 0.0,
                    'net_total' => 0.0,
                    'invoice_count' => 0,
                    'receipt_count' => 0,
                    'expense_count' => 0,
                    'modules' => [],
                ];
            }

            return $key;
        };

        $addModuleMetrics = function (array &$row, string $moduleKey, float $billed = 0.0, float $collected = 0.0, float $receipts = 0.0, float $expenses = 0.0): void {
            if (!isset($row['modules'][$moduleKey])) {
                $row['modules'][$moduleKey] = [
                    'label' => ucfirst(str_replace('_', ' ', $moduleKey)),
                    'billed' => 0.0,
                    'collected' => 0.0,
                    'receipts' => 0.0,
                    'expenses' => 0.0,
                ];
            }

            $row['modules'][$moduleKey]['billed'] += $billed;
            $row['modules'][$moduleKey]['collected'] += $collected;
            $row['modules'][$moduleKey]['receipts'] += $receipts;
            $row['modules'][$moduleKey]['expenses'] += $expenses;
        };

        $standardInvoices = Invoice::with(['creator', 'dentalTreatment.assignedDoctor'])
            ->where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom, $dateTo)
            ->get();

        foreach ($standardInvoices as $invoice) {
            $moduleKey = $invoice->dentalTreatment ? 'dental' : ($invoice->source_module ?: 'finance');

            if ($selectedModule && $selectedModule !== $moduleKey) {
                continue;
            }

            $availableModules[$moduleKey] = true;
            $responsibleUser = $invoice->dentalTreatment?->assignedDoctor ?: $invoice->creator;

            if ($selectedUserId && ($responsibleUser?->id !== $selectedUserId)) {
                continue;
            }

            $rowKey = $ensureRow($responsibleUser?->id, $responsibleUser);
            $rows[$rowKey]['billed_revenue'] += (float) $invoice->total_amount;
            $rows[$rowKey]['collected_payments'] += (float) $invoice->paid_amount;
            $rows[$rowKey]['total_revenue'] += (float) $invoice->total_amount + (float) $invoice->paid_amount;
            $rows[$rowKey]['invoice_count']++;
            $addModuleMetrics($rows[$rowKey], $moduleKey, (float) $invoice->total_amount, (float) $invoice->paid_amount);
        }

        $aestheticInvoices = AestheticInvoice::with(['creator', 'session.assignedUser'])
            ->where('clinic_id', $user->clinic_id)
            ->byDateRange($dateFrom->toDateString(), $dateTo->toDateString())
            ->get();

        foreach ($aestheticInvoices as $invoice) {
            $moduleKey = 'aesthetic';

            if ($selectedModule && $selectedModule !== $moduleKey) {
                continue;
            }

            $availableModules[$moduleKey] = true;
            $responsibleUser = $invoice->session?->assignedUser ?: $invoice->creator;

            if ($selectedUserId && ($responsibleUser?->id !== $selectedUserId)) {
                continue;
            }

            $rowKey = $ensureRow($responsibleUser?->id, $responsibleUser);
            $rows[$rowKey]['billed_revenue'] += (float) $invoice->total_amount;
            $rows[$rowKey]['collected_payments'] += (float) $invoice->paid_amount;
            $rows[$rowKey]['total_revenue'] += (float) $invoice->total_amount + (float) $invoice->paid_amount;
            $rows[$rowKey]['invoice_count']++;
            $addModuleMetrics($rows[$rowKey], $moduleKey, (float) $invoice->total_amount, (float) $invoice->paid_amount);
        }

        $receipts = Receipt::with('creator')
            ->where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->get();

        foreach ($receipts as $receipt) {
            $moduleKey = 'finance';

            if ($selectedModule && $selectedModule !== $moduleKey) {
                continue;
            }

            $availableModules[$moduleKey] = true;
            $responsibleUser = $receipt->creator;

            if ($selectedUserId && ($responsibleUser?->id !== $selectedUserId)) {
                continue;
            }

            $rowKey = $ensureRow($responsibleUser?->id, $responsibleUser);
            $rows[$rowKey]['other_receipts'] += (float) $receipt->amount;
            $rows[$rowKey]['total_revenue'] += (float) $receipt->amount;
            $rows[$rowKey]['receipt_count']++;
            $addModuleMetrics($rows[$rowKey], $moduleKey, 0.0, 0.0, (float) $receipt->amount);
        }

        $expenses = Expense::with('creator')
            ->where('clinic_id', $user->clinic_id)
            ->approved()
            ->byDateRange($dateFrom, $dateTo)
            ->get();

        foreach ($expenses as $expense) {
            $moduleKey = 'finance';

            if ($selectedModule && $selectedModule !== $moduleKey) {
                continue;
            }

            $availableModules[$moduleKey] = true;
            $responsibleUser = $expense->creator;

            if ($selectedUserId && ($responsibleUser?->id !== $selectedUserId)) {
                continue;
            }

            $rowKey = $ensureRow($responsibleUser?->id, $responsibleUser);
            $rows[$rowKey]['expenses'] += (float) $expense->amount;
            $rows[$rowKey]['expense_count']++;
            $addModuleMetrics($rows[$rowKey], $moduleKey, 0.0, 0.0, 0.0, (float) $expense->amount);
        }

        if ($selectedUserId && !collect($rows)->contains(fn ($row) => $row['user_id'] === $selectedUserId)) {
            $ensureRow($selectedUserId, $clinicUsers->get($selectedUserId));
        }

        $rows = collect($rows)
            ->map(function ($row) {
                $row['net_total'] = $row['total_revenue'] - $row['expenses'];
                ksort($row['modules']);
                return $row;
            })
            ->sortByDesc('total_revenue')
            ->values();

        return [
            'summary' => [
                'people_count' => $rows->count(),
                'billed_revenue' => $rows->sum('billed_revenue'),
                'collected_payments' => $rows->sum('collected_payments'),
                'other_receipts' => $rows->sum('other_receipts'),
                'total_revenue' => $rows->sum('total_revenue'),
                'expenses' => $rows->sum('expenses'),
                'net_total' => $rows->sum('net_total'),
            ],
            'rows' => $rows->all(),
            'available_modules' => collect(array_keys($availableModules))->sort()->values()->all(),
            'attribution_note' => __('Dental-linked invoices use the assigned doctor when available. All other records are attributed to the creator recorded by the system.'),
        ];
    }

    /**
     * Build a consistent clinic revenue summary from billed revenue, receipts, and tracked paid amounts.
     */
    private function buildClinicRevenueSummary(
        float $invoiceRevenue,
        float $aestheticRevenue,
        float $receiptRevenue,
        float $invoicePayments = 0.0,
        float $aestheticPayments = 0.0,
    ): array {
        return [
            'invoice_revenue' => $invoiceRevenue,
            'aesthetic_revenue' => $aestheticRevenue,
            'receipt_revenue' => $receiptRevenue,
            'invoice_payments' => $invoicePayments,
            'aesthetic_payments' => $aestheticPayments,
            // Revenue is the invoiced/billed amount (accrual basis) plus
            // standalone receipts. `invoice_payments` / `aesthetic_payments`
            // are the amounts actually collected against those SAME
            // invoices, so they must NOT be added here too - doing so
            // double-counts fully/partially paid invoices. Those payment
            // figures are used separately for `monthlyCollectedPayments`
            // and cash-flow calculations.
            'total' => $invoiceRevenue + $aestheticRevenue + $receiptRevenue,
        ];
    }

    /**
     * Merge inflows from invoices and receipts by date.
     */
    private function mergeInflowsByDate($invoiceInflows, $receiptInflows, $aestheticInflows = null, $medicineSaleInflows = null)
    {
        $merged = [];

        // Add invoice inflows
        foreach ($invoiceInflows as $inflow) {
            $date = $inflow->date;
            if (!isset($merged[$date])) {
                $merged[$date] = 0;
            }
            $merged[$date] += $inflow->amount;
        }

        // Add receipt inflows
        foreach ($receiptInflows as $inflow) {
            $date = $inflow->date;
            if (!isset($merged[$date])) {
                $merged[$date] = 0;
            }
            $merged[$date] += $inflow->amount;
        }

        // Add aesthetic invoice inflows
        if ($aestheticInflows) {
            foreach ($aestheticInflows as $inflow) {
                $date = $inflow->date;
                if (!isset($merged[$date])) {
                    $merged[$date] = 0;
                }
                $merged[$date] += $inflow->amount;
            }
        }

        if ($medicineSaleInflows) {
            foreach ($medicineSaleInflows as $inflow) {
                $date = $inflow->date;
                if (!isset($merged[$date])) {
                    $merged[$date] = 0;
                }
                $merged[$date] += $inflow->amount;
            }
        }

        // Convert back to collection format
        $result = collect();
        foreach ($merged as $date => $amount) {
            $result->push((object) ['date' => $date, 'amount' => $amount]);
        }

        return $result->sortBy('date')->values();
    }

    /**
     * Send invoice via email.
     */
    public function emailInvoice(Request $request, Invoice $invoice)
    {
        $user = auth()->user();



        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {


            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access to invoice.'
            ], 403);
        }

        try {
            $validated = $request->validate([
                'email' => 'required|email',
                'subject' => 'nullable|string|max:255',
                'message' => 'nullable|string|max:1000',
            ]);



        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Invoice email validation failed', [
                'invoice_id' => $invoice->id,
                'errors' => $e->errors()
            ]);

            $errorMessages = [];
            foreach ($e->errors() as $field => $messages) {
                $errorMessages = array_merge($errorMessages, $messages);
            }

            return response()->json([
                'success' => false,
                'message' => 'Validation failed: ' . implode(', ', $errorMessages)
            ], 422);
        }

        $recipientEmail = $request->email;
        $customMessage = $request->message;
        // Handle checkbox value properly - "on" means checked, null/empty means unchecked
        $attachPdf = $request->has('attach_pdf') && in_array($request->attach_pdf, ['on', 'true', '1', true]);

        try {
            $invoice->load(['patient', 'clinic', 'items']);

            // Send the email
            Mail::to($recipientEmail)->send(new InvoiceMail($invoice, $attachPdf, $customMessage));

            // Update invoice status to 'sent' if it was draft
            if ($invoice->status === 'draft') {
                $invoice->markAsSent();
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice sent successfully to ' . $recipientEmail
            ]);

        } catch (\Exception $e) {
            \Log::error('Invoice email failed', [
                'invoice_id' => $invoice->id,
                'recipient' => $recipientEmail,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to send invoice email. Error: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show email invoice form.
     */
    public function showEmailForm(Invoice $invoice)
    {
        $user = auth()->user();

        // Check access
        if (!$user->canAccessFinance() ||
            ($invoice->clinic_id !== $user->clinic_id)) {
            abort(403, 'Unauthorized access to invoice.');
        }

        $invoice->load(['patient', 'clinic']);

        return response()->json([
            'success' => true,
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'patient_name' => $invoice->patient->first_name . ' ' . $invoice->patient->last_name,
                'patient_email' => $invoice->patient->email,
                'patient_whatsapp' => $invoice->patient->whatsapp_phone ?: $invoice->patient->phone,
                'total_amount' => $invoice->total_amount,
                'status' => $invoice->status,
            ]
        ]);
    }

    /**
     * Public invoice view (no authentication required).
     */
    public function publicInvoiceView(Invoice $invoice, $token)
    {
        // Verify the token
        $expectedToken = $this->generateInvoiceToken($invoice);
        if (!hash_equals($expectedToken, $token)) {
            abort(403, 'Invalid access token for invoice.');
        }

        $invoice->load(['patient', 'clinic', 'items']);

        // Get clinic currency setting
        $currency = DB::table('settings')
            ->where('clinic_id', $invoice->clinic_id)
            ->where('key', 'currency')
            ->value('value') ?? 'USD';

        $currencySymbol = $this->getCurrencySymbol($currency);

        return view('finance.invoice-print', compact('invoice', 'currency', 'currencySymbol'));
    }

    /**
     * Notify admins about expenses that need approval.
     */
    private function notifyAdminsForExpenseApproval(Expense $expense, User $submittedBy, bool $isUpdate = false)
    {
        // Get all users with finance approval permissions in the same clinic
        $admins = User::where('clinic_id', $expense->clinic_id)
            ->where('id', '!=', $submittedBy->id) // Don't notify the person who submitted/updated
            ->get()
            ->filter(function ($user) {
                return $user->hasPermission('finance_approve');
            });

        // Send notification to each admin
        foreach ($admins as $admin) {
            $admin->notify(new ExpenseNeedsApprovalNotification($expense, $submittedBy, $isUpdate));
        }
    }

    /**
     * Notify admins about receipts that need approval.
     */
    private function notifyAdminsForReceiptApproval(Receipt $receipt, User $submittedBy, bool $isUpdate = false)
    {
        // Get all users with finance approval permissions in the same clinic
        $admins = User::where('clinic_id', $receipt->clinic_id)
            ->where('id', '!=', $submittedBy->id) // Don't notify the person who submitted/updated
            ->get()
            ->filter(function ($user) {
                return $user->hasPermission('finance_approve');
            });

        // Send notification to each admin
        foreach ($admins as $admin) {
            $admin->notify(new \App\Notifications\ReceiptNeedsApprovalNotification($receipt, $submittedBy, $isUpdate));
        }
    }
}
