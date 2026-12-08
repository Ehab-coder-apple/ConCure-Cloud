<?php

namespace App\Http\Controllers;

use App\Models\DentalProcedure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DentalProcedureController extends Controller
{
    /**
     * Create a clinic-specific dental procedure.
     *
     * Procedures with clinic_id = null are global (shared catalog, seeded
     * once and visible to every tenant). This lets a tenant add a
     * procedure their clinic actually performs - e.g. something missing
     * from the seeded CDT list, or a local/non-standard procedure - without
     * it appearing in every other clinic's dropdown. It's scoped by
     * clinic_id exactly like the existing global procedures are, and
     * DentalProcedure::getAvailableForClinic() already merges global +
     * this clinic's own rows for the treatment-plan dropdown.
     */
    public function store(Request $request)
    {
        $user = Auth::user();

        if (!in_array($user->role, ['doctor', 'assistant', 'admin', 'program_owner', 'dental_dept'])) {
            return response()->json([
                'success' => false,
                'message' => __('You do not have permission to add procedures.'),
            ], 403);
        }

        if (!$user->clinic_id) {
            return response()->json([
                'success' => false,
                'message' => __('No clinic associated with this account.'),
            ], 422);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:20',
            'category' => 'required|string|in:' . implode(',', array_keys(DentalProcedure::CATEGORIES)),
            'description' => 'nullable|string|max:1000',
            'default_cost' => 'nullable|numeric|min:0|max:999999.99',
            'estimated_duration_minutes' => 'nullable|integer|min:0|max:1440',
        ]);

        $procedure = DentalProcedure::create([
            'name' => $validated['name'],
            'code' => $validated['code'] ?? null,
            'category' => $validated['category'],
            'description' => $validated['description'] ?? null,
            'default_cost' => $validated['default_cost'] ?? null,
            'estimated_duration_minutes' => $validated['estimated_duration_minutes'] ?? null,
            'currency' => 'USD',
            'clinic_id' => $user->clinic_id,
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => __('Procedure added successfully.'),
            'procedure' => [
                'id' => $procedure->id,
                'name' => $procedure->name,
                'code' => $procedure->code,
                'category' => $procedure->category,
                'category_label' => $procedure->category_display,
                'cost' => $procedure->default_cost,
                'duration' => $procedure->estimated_duration_minutes,
                'description' => $procedure->description,
            ],
        ]);
    }
}
