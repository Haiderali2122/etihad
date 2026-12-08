<?php

namespace App\Http\Controllers;

use App\Models\ForemanCash;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Support\ForemanTeams;
use App\Support\PayrollCalculator;
use App\Support\PressMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class PayrollRunController extends Controller
{
    public function index(): View
    {
        return view('payroll.index', [
            'runs' => PayrollRun::query()->withCount('lines')->withSum('lines', 'net_pay')->latest('month')->get(),
            'suggested' => now()->subMonthNoOverflow()->format('Y-m'),
        ]);
    }

    public function store(Request $request, PayrollCalculator $calculator): RedirectResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = Carbon::createFromFormat('!Y-m', $data['month'])->startOfMonth();

        $existing = PayrollRun::query()->whereDate('month', $month)->first();
        if ($existing) {
            return redirect()->route('payroll.show', $existing);
        }

        $run = $calculator->prepare($month, $request->user());

        return redirect()->route('payroll.show', $run)->with('status', __('Payroll for :month prepared for :n people.', ['month' => $run->label(), 'n' => $run->lines->count()]));
    }

    /**
     * The "Salaries (10th)" button: the month being paid on the coming 10th. Up to the 21st that is last month
     * (paid on this month's 10th); from the 22nd on it is this month (paid next month). Made the first time.
     */
    public function tenth(Request $request, PayrollCalculator $calculator): RedirectResponse
    {
        $month = (today()->day <= 21 ? today()->subMonthNoOverflow() : today())->startOfMonth();
        $run = PayrollRun::query()->whereDate('month', $month->toDateString())->first();

        if (! $run) {
            if (! $request->user()->can('payroll.prepare')) {
                return redirect()->route('payroll.index');
            }
            $run = $calculator->prepare($month, $request->user());
        }

        return redirect()->route('payroll.show', $run);
    }

    public function show(PayrollRun $payrollRun): View
    {
        $lines = $payrollRun->lines()->with('employee.foreman')->get();
        // Each foreman followed by his team, then everyone else, as on the 22nd.
        $order = ForemanTeams::ordered($lines->pluck('employee')->filter())->pluck('id')->flip();
        $lines = $lines->sortBy(fn ($l) => $order[$l->employee_id] ?? PHP_INT_MAX)->values();

        return view('payroll.show', [
            'run' => $payrollRun->load('finalizer'),
            'lines' => $lines,
            // What each foreman was given between the 22nd and the 9th, from the Foreman cash tab.
            'cash' => ForemanCash::totals($payrollRun->month, ForemanCash::Final),
            'totals' => [
                'salary' => $lines->sum('monthly_salary'),
                'overtime' => $lines->sum('overtime_amount'),
                'absence' => $lines->sum('absence_deduction'),
                'late' => $lines->sum(fn (PayrollLine $l) => $l->lateDeduction()),
                'advances' => $lines->sum('advances_deducted'),
                'loans' => $lines->sum('loan_deducted'),
                'net' => $lines->sum('net_pay'),
                'taken' => $lines->sum('taken_from_foreman'),
            ],
            'unmarked' => $lines->sum('unmarked_days'),
        ]);
    }

    /**
     * Hand edits on a draft: this month's loan instalment, bonus, other deductions and a note.
     */
    public function updateLines(Request $request, PayrollRun $payrollRun, PayrollCalculator $calculator): RedirectResponse|JsonResponse
    {
        abort_unless($payrollRun->isDraft(), 409, __('This payroll is finalized. Reopen it to make changes.'));

        $data = $request->validate([
            'lines' => ['required', 'array'],
            'lines.*.loan_deducted' => ['required', 'integer', 'min:0'],
            'lines.*.bonus' => ['sometimes', 'integer', 'min:0'],
            // The sheet no longer shows Bonus or Other deductions; a line keeps any amount it already had.
            'lines.*.other_deduction' => ['sometimes', 'integer', 'min:0'],
            // Days the manager marks absent for the month's late time.
            'lines.*.late_absent_days' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:31'],
            // Overtime hours typed by the manager; left empty, the hours from attendance count.
            'lines.*.overtime_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:744'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'lines.*.taken_from_foreman' => ['nullable', 'integer', 'min:0'],
        ]);

        // Kharcha taken from the foreman between the 23rd and the 9th; a foreman's own is what he kept of his cash.
        $allLines = $payrollRun->lines()->with('employee')->get();
        $cash = ForemanCash::totals($payrollRun->month, ForemanCash::Final);
        $taken = $allLines->mapWithKeys(fn ($l) => [$l->employee_id => (int) ($data['lines'][$l->id]['taken_from_foreman'] ?? 0)])->all();
        $errors = [];
        foreach (ForemanTeams::kept($allLines->pluck('employee')->filter(), $cash, $taken) as $foremanId => $kept) {
            if ($kept < 0) {
                $errors["cash.{$foremanId}"] = __('The team of :name took Rs :n more than the cash given to him.', ['name' => $allLines->firstWhere('employee_id', $foremanId)?->employee->name, 'n' => number_format(-$kept)]);
            }
            $taken[$foremanId] = max(0, $kept);
        }
        if ($errors) {
            if ($request->expectsJson()) {
                return response()->json(['message' => reset($errors), 'errors' => $errors], 422);
            }

            return redirect()->route('payroll.show', $payrollRun)->withErrors($errors)->withInput();
        }

        $errors = [];
        foreach ($payrollRun->lines()->with('employee')->get() as $line) {
            $row = $data['lines'][$line->id] ?? null;
            if (! $row) {
                continue;
            }
            $owed = $line->employee->loanBalance();
            if ($row['loan_deducted'] > $owed) {
                $errors["lines.{$line->id}.loan_deducted"] = __(':name only owes Rs :n on loans.', ['name' => $line->employee->name, 'n' => number_format($owed)]);

                continue;
            }
            $line->fill(collect($row)->except(['taken_from_foreman', 'overtime_hours'])->all() + ['taken_from_foreman' => $taken[$line->employee_id] ?? 0]);
            if (array_key_exists('overtime_hours', $row)) {
                $counted = (float) ($line->counted_overtime_hours ?? $line->overtime_hours);
                $hours = $row['overtime_hours'] === null || $row['overtime_hours'] === '' ? $counted : round((float) $row['overtime_hours'], 2);
                $line->overtime_hours = $hours;
                $line->overtime_overridden = abs($hours - $counted) >= 0.01;
                $line->overtime_amount = PressMath::roundToTen($line->overtimeRate($payrollRun->rules ?? []) * $hours);
            }
            if (array_key_exists('late_absent_days', $row)) {
                $line->late_absent_days = (float) ($row['late_absent_days'] ?? 0);
            }
            $line->loan_overridden = (int) $row['loan_deducted'] !== $calculator->loanInstalments($line->employee, $payrollRun->month->copy()->endOfMonth());
            $line->net_pay = $line->computeNet();
            if ($line->taken_from_foreman > max(0, $line->net_pay)) {
                $errors["lines.{$line->id}.taken_from_foreman"] = __(':name took Rs :took but only Rs :n is left to pay; give the extra as a loan.', ['name' => $line->employee->name, 'took' => number_format($line->taken_from_foreman), 'n' => number_format(max(0, $line->net_pay))]);

                continue;
            }
            $line->save();
        }

        // The sheet saving itself as it is typed: each line's new figures, or why a line was not saved.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $errors ? reset($errors) : __('Saved'),
                'errors' => $errors,
                'lines' => $payrollRun->lines()->get()->mapWithKeys(fn ($l) => [$l->id => ['net' => (int) $l->net_pay, 'give' => (int) $l->net_pay - (int) $l->taken_from_foreman, 'overtime' => (int) $l->overtime_amount]]),
            ], $errors ? 422 : 200);
        }
        $redirect = redirect()->route('payroll.show', $payrollRun);
        if ($errors) {
            return $redirect->withErrors($errors)->withInput();
        }
        // Saved from a person's "Save & slip": straight to their slip, with what was just typed.
        if ($slip = $request->integer('slip')) {
            return redirect()->route('payroll.slips', [$payrollRun, 'line' => $slip])->with('status', __('Saved.'));
        }

        return $redirect->with('status', __('Payroll saved.'));
    }

    public function recalculate(Request $request, PayrollRun $payrollRun, PayrollCalculator $calculator): RedirectResponse
    {
        $calculator->prepare($payrollRun->month, $request->user(), $request->boolean('reset'));

        return redirect()->route('payroll.show', $payrollRun)->with('status', __('Payroll recalculated from the latest attendance, advances and loans.'));
    }

    public function finalize(Request $request, PayrollRun $payrollRun, PayrollCalculator $calculator): RedirectResponse
    {
        abort_unless($payrollRun->isDraft(), 409);

        $earlier = $payrollRun->earlierDraft();
        if ($earlier) {
            return redirect()->route('payroll.show', $payrollRun)
                ->withErrors(['payroll' => __('Finalize :month first. Its advances and loan instalments come before this month.', ['month' => $earlier->label()])]);
        }

        $calculator->finalize($payrollRun, $request->user());

        return redirect()->route('payroll.show', $payrollRun)->with('status', __('Payroll for :month finalized. Advances and loan instalments are marked as deducted.', ['month' => $payrollRun->label()]));
    }

    public function reopen(PayrollRun $payrollRun, PayrollCalculator $calculator): RedirectResponse
    {
        abort_if($payrollRun->isDraft(), 409);
        $calculator->reopen($payrollRun);

        return redirect()->route('payroll.show', $payrollRun)->with('status', __('Payroll reopened as a draft.'));
    }

    /**
     * Printable salary slips: all of them, or one employee's with ?line=.
     */
    public function slips(Request $request, PayrollRun $payrollRun): View
    {
        $lines = $payrollRun->lines()->with('employee')
            ->when($request->integer('line'), fn ($q, $id) => $q->whereKey($id))
            ->get()->sortBy(fn ($row) => (string) $row->employee?->code, SORT_NATURAL | SORT_FLAG_CASE)->values();

        return view('payroll.slips', ['run' => $payrollRun, 'lines' => $lines]);
    }
}
