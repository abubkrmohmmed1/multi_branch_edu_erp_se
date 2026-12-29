<?php

namespace App\Http\Controllers\Web;

use App\Services\Accounting\OperatingExpenseService as Expenses;
use App\Services\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

trait AdminOperatingExpenses
{
    public function operatingExpenses(Request $request): View|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $branch = $this->resolveEffectiveBranchId($request, $user);
        $branchRow = $branch === null ? null : DB::table('branches')->where('id', $branch)->firstOrFail();
        $filters = $request->validate(['kind' => ['nullable', 'in:bill,voucher'], 'vendor_id' => ['nullable', 'integer', 'min:1'],
            'balance' => ['nullable', 'in:due,overdue,paid']]);
        $paymentTotals = DB::table(Expenses::PAY)->whereIn('state', ['pending', 'confirmed'])
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch))
            ->selectRaw("document_id, SUM(CASE WHEN state = 'confirmed' THEN amount_cents ELSE 0 END) as paid, SUM(CASE WHEN state = 'pending' THEN amount_cents ELSE 0 END) as reserved")
            ->groupBy('document_id');
        $query = Expenses::documents($branch)->join('branches as b', 'b.id', '=', 'd.branch_id')
            ->join(Expenses::VENDORS.' as v', 'v.id', '=', 'd.vendor_id')
            ->leftJoinSub($paymentTotals, 'p', 'p.document_id', '=', 'd.id');
        $outstanding = 'd.total_cents - COALESCE(p.paid,0)';
        $open = (clone $query)->where('d.kind', 'bill')->where('d.state', 'posted')->whereRaw($outstanding.' > 0')
            ->when($filters['vendor_id'] ?? null, fn ($q, $v) => $q->where('d.vendor_id', $v));
        $today = now()->toDateString();
        $totals = (clone $open)->selectRaw('b.name as branch_name, d.currency_code, v.name as vendor_name, SUM('.$outstanding.') AS due_total, '
            .'SUM(CASE WHEN d.due_on < ? THEN '.$outstanding.' ELSE 0 END) AS overdue_total, SUM(COALESCE(p.reserved,0)) AS reserved_total', [$today])
            ->groupBy('b.id', 'b.name', 'd.currency_code', 'v.id', 'v.name')->orderBy('v.name')->simplePaginate(25, pageName: 'due_page')->withQueryString();
        $rows = $query->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('d.kind', $v))
            ->when($filters['vendor_id'] ?? null, fn ($q, $v) => $q->where('d.vendor_id', $v))
            ->when($filters['balance'] ?? null, function ($q, $mode) use ($outstanding, $today) {
                $q->where('d.kind', 'bill')->where('d.state', 'posted')->whereRaw($outstanding.($mode === 'paid' ? ' = 0' : ' > 0'));
                if ($mode === 'overdue') {
                    $q->where('d.due_on', '<', $today);
                }
            })->orderByDesc('d.id')->select('d.*', 'b.name as branch_name', 'v.name as vendor_name')
            ->selectRaw('COALESCE(p.paid,0) AS paid, COALESCE(p.reserved,0) AS reserved')->simplePaginate(25)->withQueryString();

        return view('admin.operating-expenses', $this->viewData($request, $user, 'finance', [
            'branch' => $branchRow, 'rows' => $rows, 'totals' => $totals, 'filters' => $filters, 'today' => $today,
            'vendors' => DB::table(Expenses::VENDORS.' as v')->join('branches as b', 'b.id', '=', 'v.branch_id')
                ->when($branch !== null, fn ($q) => $q->where('v.branch_id', $branch))->orderBy('v.name')->get(['v.id', 'v.name', 'b.name as branch_name']),
            'canReview' => $this->expenseCanReview($user),
        ]));
    }

    public function storeOperatingVendor(Request $request, Expenses $expenses): RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $input = $request->validate(['branch_id' => ['required', 'integer', 'min:1'], 'vendor_name' => ['required', 'string', 'max:120']]);
        $expenses->addVendor($request, $this->expenseSelectedBranch($request, $user, (int) $input['branch_id']), $input['vendor_name']);

        return redirect()->route('admin.expenses.index')->with('status_msg', 'تمت إضافة المورد أو المستفيد لهذا الفرع.');
    }

    public function operatingExpenseForm(Request $request, ?int $id = null): View|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $doc = $id === null ? null : $this->expenseDoc($request, $user, $id);
        $branch = $this->resolveEffectiveBranchId($request, $user);
        abort_unless($branch !== null && ($doc === null || ($doc->state === 'draft' && (int) $doc->branch_id === $branch && $this->expenseCanEdit($user, $doc))), 403);
        $branchRow = DB::table('branches')->where('id', $branch)->where('is_active', true)->firstOrFail();
        $kind = $doc->kind ?? ($request->validate(['kind' => ['nullable', 'in:bill,voucher']])['kind'] ?? 'bill');

        return view('admin.operating-expense-form', $this->viewData($request, $user, 'finance', [
            'branch' => $branchRow, 'doc' => $doc, 'kind' => $kind,
            'items' => $doc ? DB::table(Expenses::ITEMS)->where('document_id', $doc->id)->orderBy('id')->get() : collect(),
            'vendors' => DB::table(Expenses::VENDORS)->where('branch_id', $branch)->orderBy('name')->get(['id', 'name']),
        ]));
    }

    public function saveOperatingExpense(Request $request, Expenses $expenses, ?int $id = null): RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        if ($id !== null) {
            abort_unless($this->expenseCanEdit($user, $this->expenseDoc($request, $user, $id)), 403);
        }
        $raw = $request->validate(['items' => ['nullable', 'array', 'max:12']])['items'] ?? [];
        $request->merge(['items' => array_values(array_filter($raw, fn ($line) => ! is_array($line) || filled($line['description'] ?? null) || filled($line['unit_amount'] ?? null)))]);
        $input = $request->validate(Expenses::docRules($id !== null) + ['branch_id' => ['required', 'integer', 'min:1']]);
        $branch = $this->expenseSelectedBranch($request, $user, (int) $input['branch_id']);
        $id = $expenses->saveDoc($request, $branch, (int) $user->id, $input, $id);
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.expenses.show', ['id' => $id])->with('status_msg', 'تم حفظ المسودة دون قيد مالي.');
    }

    public function showOperatingExpense(Request $request, int $id): View|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $doc = $this->expenseDoc($request, $user, $id);
        $scope = $this->resolveEffectiveBranchId($request, $user);
        $selected = $scope === (int) $doc->branch_id;
        $canReview = $selected && $this->expenseCanReview($user);
        $payments = DB::table(Expenses::PAY.' as p')->where('p.document_id', $id)->where('p.branch_id', $doc->branch_id)
            ->leftJoin(Expenses::BANK.' as b', 'b.id', '=', 'p.bank_debit_id')->orderByDesc('p.id')->get(['p.*', 'b.evidence_id as bank_evidence_id']);
        $candidates = $canReview ? $payments->mapWithKeys(fn ($pay) => [$pay->id => Expenses::candidate($pay)]) : collect();
        $balances = Expenses::balances($id);

        return view('admin.operating-expense-detail', $this->viewData($request, $user, 'finance', [
            'doc' => $doc, 'selected' => $selected, 'canReview' => $canReview, 'canEdit' => $selected && $this->expenseCanEdit($user, $doc),
            'items' => DB::table(Expenses::ITEMS)->where('document_id', $id)->orderBy('id')->get(), 'payments' => $payments,
            'candidates' => $candidates, 'balances' => $balances,
        ]));
    }

    public function actOnOperatingExpense(Request $request, int $id, string $action, Expenses $expenses): RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $doc = $this->expenseDoc($request, $user, $id);
        $branch = $this->expenseSelectedBranch($request, $user, (int) $doc->branch_id);
        $actor = (int) $user->id;
        $manager = $this->expenseCanReview($user);
        if (in_array($action, ['submit', 'discard', 'return', 'approve'], true)) {
            abort_unless($manager || (in_array($action, ['submit', 'discard'], true) && $this->expenseCanEdit($user, $doc)), 403);
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'],
                'reason' => [in_array($action, ['return', 'discard'], true) ? 'required' : 'nullable', 'string', 'max:255'],
                'reviewed' => $action === 'approve' ? ['required', 'accepted'] : ['nullable']]);
            $expenses->review($request, $branch, $id, $actor, (int) $input['revision'], $action, $input['reason'] ?? null);
        } elseif ($action === 'pay') {
            abort_unless($manager, 403);
            $expenses->registerPay($request, $branch, $id, $actor, $request->validate(Expenses::payRules()));
        } elseif ($action === 'reverse') {
            abort_unless($manager, 403);
            $input = $request->validate(['reversal_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'reason' => ['required', 'string', 'max:255'], 'no_refund' => ['required', 'accepted']]);
            $expenses->reverseBill($request, $branch, $id, $input['reversal_on'], $input['reason']);
        } else {
            abort_unless($manager, 403);
            $input = $request->validate(['pay_id' => ['required', 'integer', 'min:1'],
                'debit_id' => $action === 'bank-confirm' ? ['required', 'integer', 'min:1'] : ['prohibited'],
                'reason' => $action === 'bank-discard' ? ['required', 'string', 'max:255'] : ['prohibited'],
                'confirm_review' => ['required', 'accepted']]);
            $expenses->bankAction($request, $branch, $id, (int) $input['pay_id'], $actor, isset($input['debit_id']) ? (int) $input['debit_id'] : null, $input['reason'] ?? null);
        }
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.expenses.show', ['id' => $id])->with('status_msg', 'تم حفظ الإجراء. لا يرسل النظام أموالاً.');
    }

    public function operatingBankDebits(Request $request): View|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->expenseCanReview($user), 403);
        $branch = $this->resolveEffectiveBranchId($request, $user);
        $branchRow = $branch === null ? null : DB::table('branches')->where('id', $branch)->firstOrFail();
        $debits = $branchRow === null ? null : DB::table(Expenses::BANK.' as b')->where('b.branch_id', $branch)
            ->leftJoin(Expenses::PAY.' as p', 'p.bank_debit_id', '=', 'b.id')->orderByDesc('b.id')
            ->simplePaginate(25, ['b.*', 'p.document_id']);

        return view('admin.operating-expense-bank', $this->viewData($request, $user, 'finance', ['debits' => $debits, 'branch' => $branchRow]));
    }

    public function storeOperatingBankDebit(Request $request, Expenses $expenses, ?int $id = null): RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->expenseCanReview($user), 403);
        $rules = $id === null ? Expenses::bankRules() : ['reason' => ['required', 'string', 'max:255']];
        $input = $request->validate($rules + ['branch_id' => ['required', 'integer', 'min:1']]);
        $branch = $this->expenseSelectedBranch($request, $user, (int) $input['branch_id']);
        if ($id === null) {
            $expenses->addDebit($request, $branch, (int) $user->id, $input);
        } else {
            $expenses->discardDebit($request, $branch, $id, $input['reason']);
        }
        $request->attributes->set('audit_logged', true);

        return redirect()->route('admin.expenses.bank')->with('status_msg', 'تم تحديث بند الكشف. لم يُنشأ قيد من هذه الصفحة.');
    }

    public function operatingExpenseEvidence(Request $request, int $id, ?int $payment = null): Response|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        $doc = $this->expenseDoc($request, $user, $id);
        $evidence = $payment === null ? $doc->evidence_id : DB::table(Expenses::PAY)->where(['document_id' => $id, 'id' => $payment, 'branch_id' => $doc->branch_id])->value('evidence_id');

        return $this->expenseEvidenceResponse($evidence);
    }

    public function operatingDebitEvidence(Request $request, int $id): Response|RedirectResponse
    {
        $user = $this->expenseUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->expenseCanReview($user), 403);
        $scope = $this->resolveEffectiveBranchId($request, $user);
        abort_if($scope === null, 403);

        return $this->expenseEvidenceResponse(DB::table(Expenses::BANK)->where(['id' => $id, 'branch_id' => $scope])->value('evidence_id'));
    }

    private function expenseEvidenceResponse(?int $id): Response
    {
        abort_unless($id, 404);
        $file = DB::table(Expenses::FILES)->where('id', $id)->firstOrFail();
        $extension = match ($file->mime_type) {
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', default => abort(404),
        };

        return response(base64_decode($file->content_base64, true), 200, ['Content-Type' => $file->mime_type,
            'Content-Disposition' => 'attachment; filename="expense-evidence.'.$extension.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function expenseUser(Request $request): ?object
    {
        $user = $this->resolveAdminUser($request);
        abort_if($user && ! $this->expenseCanEnter($user), 403);

        return $user;
    }

    private function expenseCanEnter(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return ($user->branch_id !== null || $this->isGlobalScope($user))
            && in_array($role, ['accountant', 'finance_manager', 'super_admin'], true)
            && in_array('payments.reconcile', PermissionCatalog::permissionsForRole($role), true)
            && Schema::hasTable(Expenses::DOCS);
    }

    private function expenseCanReview(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return in_array($role, ['finance_manager', 'super_admin'], true)
            && in_array('fiscal.close', PermissionCatalog::permissionsForRole($role), true);
    }

    private function expenseCanEdit(object $user, object $doc): bool
    {
        return (int) $doc->created_by === (int) $user->id || $this->expenseCanReview($user);
    }

    private function expenseSelectedBranch(Request $request, object $user, int $expected): int
    {
        $scope = $this->isGlobalScope($user) ? $request->session()->get(self::SESSION_BRANCH_KEY) : $user->branch_id;
        abort_unless($scope !== null && (int) $scope === $expected, 403, 'اختر الفرع الصحيح قبل تسجيل أي إجراء.');

        return $expected;
    }

    private function expenseDoc(Request $request, object $user, int $id): object
    {
        $scope = $request->isMethod('GET') ? $this->resolveEffectiveBranchId($request, $user)
            : ($this->isGlobalScope($user) ? $request->session()->get(self::SESSION_BRANCH_KEY) : $user->branch_id);

        return Expenses::documents($scope === null ? null : (int) $scope)->where('d.id', $id)
            ->join('branches as b', 'b.id', '=', 'd.branch_id')->join(Expenses::VENDORS.' as v', 'v.id', '=', 'd.vendor_id')
            ->join('users as maker', 'maker.id', '=', 'd.created_by')->leftJoin('users as checker', 'checker.id', '=', 'd.approved_by')
            ->leftJoin('account_moves as entry', 'entry.id', '=', 'd.move_id')->leftJoin('account_moves as reversed', 'reversed.id', '=', 'd.reversal_move_id')
            ->firstOrFail(['d.*', 'b.name as branch_name', 'v.name as vendor_name', 'maker.name as creator_name', 'checker.name as checker_name',
                'entry.name as move_name', 'reversed.name as reversal_move_name']);
    }
}
