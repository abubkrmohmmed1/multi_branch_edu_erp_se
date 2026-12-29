<?php

namespace App\Http\Controllers\Web;

use App\Services\FinancialSettingService;
use App\Services\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

trait AdminInvoiceTax
{
    private function canConfigureInvoiceTax(object $user): bool
    {
        $role = $this->activeStaffRole($user);

        return in_array($role, ['super_admin', 'finance_manager'], true)
            && in_array('fees.manage', PermissionCatalog::permissionsForRole($role), true);
    }

    public function showInvoiceTax(Request $request): View|RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canConfigureInvoiceTax($user), 403);
        $filter = $request->validate(['branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id']]);
        if (isset($filter['branch_id'])) {
            $this->assertBranchAccess($user, (int) $filter['branch_id']);
        }
        $id = $this->resolveEffectiveBranchId($request, $user);
        $branch = $id ? DB::table('branches')->find($id) : null;

        return view('admin.invoice-tax', $this->viewData($request, $user, 'finance', [
            'branch' => $branch, 'policy' => $branch ? FinancialSettingService::resolveForBranch($id) : null,
        ]));
    }

    public function saveInvoiceTax(Request $request): RedirectResponse
    {
        $user = $this->resolveAdminUser($request);
        if (! $user) {
            return redirect('/admin/login');
        }
        abort_unless($this->canConfigureInvoiceTax($user), 403);
        $input = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id'],
            'invoice_tax_enabled' => ['required', 'boolean'], 'tax_vat_percent' => ['required', 'decimal:0,2', 'min:0', 'max:50']]);
        $branch = (int) $input['branch_id'];
        $this->assertBranchAccess($user, $branch);
        FinancialSettingService::saveInvoiceTaxPolicy($branch, (bool) $input['invoice_tax_enabled'], (string) $input['tax_vat_percent'], (int) $user->id);

        return redirect()->route('admin.invoice-tax', ['branch_id' => $branch])->with('status_msg', 'تم حفظ سياسة الضريبة لهذا الفرع. لا يتغير أي قيد سابق.');
    }
}
