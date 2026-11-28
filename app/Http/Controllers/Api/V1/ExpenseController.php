<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('expenses as e')
            ->leftJoin('users as u', 'e.user_id', '=', 'u.id')
            ->leftJoin('outlets as o', 'e.outlet_id', '=', 'o.id')
            ->select('e.*', 'u.name as user_name', 'o.name as outlet_name');

        if ($request->filled('outlet_id')) {
            $query->where('e.outlet_id', $request->outlet_id);
        }
        if ($request->filled('category')) {
            $query->where('e.category', $request->category);
        }
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('e.title', 'like', "%{$q}%")
                    ->orWhere('e.category', 'like', "%{$q}%")
                    ->orWhere('e.notes', 'like', "%{$q}%");
            });
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('e.expense_date')->orderByDesc('e.id')->limit(200)->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'category' => 'required|string|max:100',
            'title' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'expense_date' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $user = $request->user();
        $id = DB::table('expenses')->insertGetId([
            'outlet_id' => $validated['outlet_id'] ?? $user->outlet_id ?? 1,
            'user_id' => $user->id,
            'category' => $validated['category'],
            'title' => $validated['title'],
            'amount' => $validated['amount'],
            'expense_date' => $validated['expense_date'],
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Expense recorded.',
            'data' => DB::table('expenses')->where('id', $id)->first(),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $expense = DB::table('expenses')->where('id', $id)->first();
        if (!$expense) {
            return response()->json(['status' => 'error', 'message' => 'Expense not found.'], 404);
        }

        $validated = $request->validate([
            'category' => 'sometimes|required|string|max:100',
            'title' => 'sometimes|required|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0.01',
            'expense_date' => 'sometimes|required|date',
            'notes' => 'nullable|string',
        ]);

        DB::table('expenses')->where('id', $id)->update(array_merge($validated, ['updated_at' => now()]));

        return response()->json([
            'status' => 'success',
            'message' => 'Expense updated.',
            'data' => DB::table('expenses')->where('id', $id)->first(),
        ]);
    }

    public function destroy($id)
    {
        DB::table('expenses')->where('id', $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Expense deleted.',
        ]);
    }
}
