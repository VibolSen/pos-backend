<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('q');
        $departmentId = $request->query('department_id');

        $query = DB::table('employees as e')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.id')
            ->leftJoin('outlets as o', 'e.outlet_id', '=', 'o.id')
            ->leftJoin('users as u', 'e.user_id', '=', 'u.id');

        if (!empty($departmentId)) {
            $query->where('e.department_id', $departmentId);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('e.first_name', 'like', "%{$search}%")
                  ->orWhere('e.last_name', 'like', "%{$search}%")
                  ->orWhere('e.employee_code', 'like', "%{$search}%")
                  ->orWhere('e.email', 'like', "%{$search}%")
                  ->orWhere('e.phone', 'like', "%{$search}%")
                  ->orWhere('u.email', 'like', "%{$search}%");
            });
        }

        $employees = $query->select(
                'e.id',
                'e.employee_code',
                'e.first_name',
                'e.last_name',
                'e.email',
                'e.phone',
                'e.designation',
                'e.employment_type',
                'e.hire_date',
                'e.salary',
                'e.is_active',
                'e.department_id',
                'd.name as department_name',
                'e.outlet_id',
                'o.name as outlet_name',
                'e.user_id',
                'u.name as user_name',
                'u.email as user_email',
                'u.role as user_role',
                'u.is_active as user_is_active',
                'e.created_at'
            )
            ->orderBy('e.id', 'desc')
            ->get();

        // Attach live shift & sales performance for linked POS user accounts
        $linkedUserIds = $employees->pluck('user_id')->filter()->unique()->values()->all();
        $shiftCounts = [];
        $salesStats = [];

        if (!empty($linkedUserIds)) {
            $shiftCounts = DB::table('shifts')
                ->whereIn('user_id', $linkedUserIds)
                ->select('user_id', DB::raw('COUNT(*) as shifts_count'))
                ->groupBy('user_id')
                ->pluck('shifts_count', 'user_id')
                ->all();

            $salesRows = DB::table('sales')
                ->whereIn('user_id', $linkedUserIds)
                ->where('status', 'completed')
                ->select('user_id', DB::raw('COUNT(*) as sales_count'), DB::raw('COALESCE(SUM(grand_total), 0) as total_sales'))
                ->groupBy('user_id')
                ->get();

            foreach ($salesRows as $row) {
                $salesStats[$row->user_id] = [
                    'sales_count' => (int) $row->sales_count,
                    'total_sales' => round((float) $row->total_sales, 2),
                ];
            }
        }

        $employees = $employees->map(function ($emp) use ($shiftCounts, $salesStats) {
            $emp->full_name = trim($emp->first_name . ' ' . $emp->last_name);
            $uid = $emp->user_id;
            $emp->shifts_count = $uid ? (int) ($shiftCounts[$uid] ?? 0) : 0;
            $emp->sales_count = $uid ? (int) ($salesStats[$uid]['sales_count'] ?? 0) : 0;
            $emp->total_sales = $uid ? (float) ($salesStats[$uid]['total_sales'] ?? 0) : 0;
            return $emp;
        });

        return response()->json([
            'status' => 'success',
            'data' => $employees,
        ]);
    }

    public function show($id)
    {
        $emp = DB::table('employees as e')
            ->leftJoin('departments as d', 'e.department_id', '=', 'd.id')
            ->leftJoin('outlets as o', 'e.outlet_id', '=', 'o.id')
            ->leftJoin('users as u', 'e.user_id', '=', 'u.id')
            ->where('e.id', $id)
            ->select(
                'e.*',
                'd.name as department_name',
                'o.name as outlet_name',
                'u.name as user_name',
                'u.email as user_email',
                'u.role as user_role',
                'u.is_active as user_is_active'
            )
            ->first();

        if (!$emp) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        $emp->full_name = trim($emp->first_name . ' ' . $emp->last_name);
        $emp->shifts_count = $emp->user_id ? (int) DB::table('shifts')->where('user_id', $emp->user_id)->count() : 0;
        $emp->sales_count = $emp->user_id ? (int) DB::table('sales')->where('user_id', $emp->user_id)->where('status', 'completed')->count() : 0;
        $emp->total_sales = $emp->user_id ? round((float) DB::table('sales')->where('user_id', $emp->user_id)->where('status', 'completed')->sum('grand_total'), 2) : 0.0;

        $recentShifts = $emp->user_id
            ? DB::table('shifts as sh')
                ->leftJoin('outlets as o', 'sh.outlet_id', '=', 'o.id')
                ->where('sh.user_id', $emp->user_id)
                ->select('sh.*', 'o.name as outlet_name')
                ->orderByDesc('sh.id')
                ->limit(15)
                ->get()
            : [];

        $payrollExpenses = DB::getSchemaBuilder()->hasTable('expenses')
            ? DB::table('expenses')
                ->where('category', 'Payroll')
                ->where('title', 'like', "%{$emp->employee_code}%")
                ->orderByDesc('expense_date')
                ->limit(12)
                ->get()
            : [];

        return response()->json([
            'status' => 'success',
            'data' => [
                'employee' => $emp,
                'recent_shifts' => $recentShifts,
                'payroll_expenses' => $payrollExpenses,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'department_id' => 'nullable|integer|exists:departments,id',
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'designation' => 'required|string|max:255',
            'employment_type' => 'required|string|in:Full-time,Part-time,Contract',
            'hire_date' => 'nullable|date',
            'salary' => 'nullable|numeric|min:0',
        ]);

        $code = 'EMP-' . rand(100, 999);

        $id = DB::table('employees')->insertGetId([
            'employee_code' => $code,
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'department_id' => $validated['department_id'] ?? null,
            'outlet_id' => $validated['outlet_id'] ?? 1,
            'user_id' => $validated['user_id'] ?? null,
            'designation' => $validated['designation'],
            'employment_type' => $validated['employment_type'],
            'hire_date' => $validated['hire_date'] ?? now()->toDateString(),
            'salary' => $validated['salary'] ?? 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Employee profile created successfully.',
            'data' => ['id' => $id],
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'department_id' => 'nullable|integer|exists:departments,id',
            'outlet_id' => 'nullable|integer|exists:outlets,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'designation' => 'required|string|max:255',
            'employment_type' => 'required|string|in:Full-time,Part-time,Contract',
            'hire_date' => 'nullable|date',
            'salary' => 'nullable|numeric|min:0',
        ]);

        DB::table('employees')->where('id', $id)->update([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'department_id' => $validated['department_id'] ?? null,
            'outlet_id' => $validated['outlet_id'] ?? null,
            'user_id' => array_key_exists('user_id', $validated) ? $validated['user_id'] : null,
            'designation' => $validated['designation'],
            'employment_type' => $validated['employment_type'],
            'hire_date' => $validated['hire_date'] ?? null,
            'salary' => $validated['salary'] ?? 0,
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Employee record updated successfully.',
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $employee = DB::table('employees')->where('id', $id)->first();
        if (!$employee) {
            return response()->json(['status' => 'error', 'message' => 'Employee not found.'], 404);
        }

        DB::transaction(function () use ($employee) {
            DB::table('employees')->where('id', $employee->id)->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);

            // Security sync: automatically deactivate linked POS login account
            if (!empty($employee->user_id)) {
                DB::table('users')->where('id', $employee->user_id)->update([
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
            }
        });

        $syncMsg = !empty($employee->user_id) ? ' and linked POS login account disabled.' : '.';
        AuditLogger::log($request, 'employee.deactivated', 'employee', (int) $employee->id, "Deactivated {$employee->employee_code}{$syncMsg}");

        return response()->json([
            'status' => 'success',
            'message' => "Employee record deactivated{$syncMsg}",
        ]);
    }

    public function postPayroll(Request $request)
    {
        $validated = $request->validate([
            'payroll_month' => 'required|regex:/^\d{4}-\d{2}$/',
            'expense_date' => 'nullable|date',
            'employee_id' => 'nullable|integer|exists:employees,id',
            'outlet_id' => 'nullable|integer|exists:outlets,id',
        ]);

        $month = $validated['payroll_month'];
        $expenseDate = $validated['expense_date'] ?? now()->toDateString();

        $query = DB::table('employees')
            ->where('is_active', true)
            ->where('salary', '>', 0);

        if (!empty($validated['employee_id'])) {
            $query->where('id', (int) $validated['employee_id']);
        } elseif (!empty($validated['outlet_id'])) {
            $query->where('outlet_id', (int) $validated['outlet_id']);
        }

        $employees = $query->get();
        if ($employees->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active employees with salary > 0 found for payroll.',
            ], 422);
        }

        $posted = 0;
        $skipped = 0;
        $totalAmount = 0.0;
        $actorId = $request->user()?->id;

        DB::transaction(function () use ($employees, $month, $expenseDate, $actorId, &$posted, &$skipped, &$totalAmount) {
            foreach ($employees as $emp) {
                $fullName = trim($emp->first_name . ' ' . $emp->last_name);
                $title = "Payroll ({$month}) — {$fullName} ({$emp->employee_code})";

                $exists = DB::table('expenses')
                    ->where('category', 'Payroll')
                    ->where('title', $title)
                    ->exists();

                if ($exists) {
                    $skipped++;
                    continue;
                }

                $salary = round((float) $emp->salary, 2);
                DB::table('expenses')->insert([
                    'outlet_id' => $emp->outlet_id ?? 1,
                    'user_id' => $actorId,
                    'category' => 'Payroll',
                    'title' => $title,
                    'amount' => $salary,
                    'expense_date' => $expenseDate,
                    'notes' => "Monthly salary posted from HRM for {$month} ({$emp->designation})",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $posted++;
                $totalAmount += $salary;
            }
        });

        AuditLogger::log(
            $request,
            'employee.payroll_posted',
            'expense',
            null,
            "Posted payroll for {$month}: {$posted} employee(s), total $" . number_format($totalAmount, 2)
        );

        return response()->json([
            'status' => 'success',
            'message' => $posted > 0
                ? "Posted payroll for {$posted} employee(s) ($" . number_format($totalAmount, 2) . ") to Expenses." . ($skipped > 0 ? " ({$skipped} already posted)" : '')
                : "Payroll for {$month} was already posted for all selected employees.",
            'data' => [
                'posted' => $posted,
                'skipped' => $skipped,
                'total_amount' => round($totalAmount, 2),
            ],
        ]);
    }
}
