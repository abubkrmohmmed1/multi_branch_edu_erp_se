<?php

namespace App\Services\Accounting;

use App\Services\FinancialSettingService;
use App\Services\Admissions\SiblingPresence;
use App\Services\InvoicePrintMetadata;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AnnualInvoiceService
{
    private const MAX_CENTS = 999_999_999_999;

    public function __construct(private JournalPostingService $ledger, private StudentCreditService $credits) {}

    public static function itemRules(): array
    {
        return [
            'items' => ['sometimes', 'array', 'max:24'],
            'items.*.label' => ['required', 'string', 'max:100'],
            'items.*.amount' => ['bail', 'required', PaymentAmount::positiveRule()],
        ];
    }

    public function issue(object $student, string $year, array $input, int $actor, ?string $name, Closure $quote): array
    {
        $branch = (int) $student->branch_id;
        return $this->inBranch($branch, function () use ($branch, $student, $year, $input, $actor, $name, $quote) {
            $student = DB::table('students')->where('branch_id', $branch)->where('id', $student->id)->lockForUpdate()->first();
            if (! $student) {
                abort(409, 'تغير فرع الطالب. راجع الفاتورة وأعد المحاولة.');
            }
            $draft = (bool) ($input['draft'] ?? false);
            $items = $this->lines($input['items'] ?? []);
            $key = $input['request_key'] ?? null;
            $hash = hash('sha256', json_encode([
                $student->id, $year, $input['fee_structure_id'] ?? null, (bool) ($input['include_transport'] ?? false),
                $input['due_date'] ?? null, $draft, $items,
            ], JSON_THROW_ON_ERROR));
            if ($key !== null) {
                $prior = DB::table('annual_invoice_requests')->where(['branch_id' => $branch, 'request_key' => $key])->first();
                if ($prior) {
                    if ($prior->payload_hash !== $hash) {
                        $this->invalid('request_key', 'مفتاح الطلب مستخدم لبيانات أخرى.');
                    }
                    return ['invoice' => DB::table('invoices')->find($prior->invoice_id), 'created' => false];
                }
            }
            [$slot, $existing] = $this->claim($branch, (int) $student->id, $year);
            if ($existing) {
                if ($items !== []) {
                    throw new ConflictHttpException('الفاتورة السنوية موجودة. افتح الفاتورة نفسها لمراجعة أو إضافة البنود.');
                }
                if ($key !== null) {
                    $this->saveRequest($branch, (int) $existing->id, $key, $hash);
                }
                return ['invoice' => $existing, 'created' => false];
            }
            if ($student->status !== 'active') {
                $this->invalid('student_id', 'يلزم اختيار طالب نشط لإنشاء فاتورة سنوية جديدة.');
            }
            $parts = $quote($student);
            $itemTotal = array_sum(array_column($items, 'cents'));
            $net = $this->amount($parts['base_net'] + $itemTotal);
            $gross = $this->amount($parts['base_gross'] + $itemTotal);
            $now = now();
            $number = 'INV-'.$now->format('ym').'-'.strtoupper(Str::random(12));
            $id = DB::table('invoices')->insertGetId([
                'branch_id' => $branch, 'student_id' => $student->id, 'academic_year' => $year, 'invoice_number' => $number,
                'issued_by_name' => $draft ? null : InvoicePrintMetadata::cleanText($name), 'print_lines' => $parts['print_lines'],
                'currency_code' => $parts['currency_code'], 'gross_amount' => PaymentAmount::decimal($gross),
                'discount_amount' => PaymentAmount::decimal($parts['discount']), 'net_amount' => PaymentAmount::decimal($net),
                'invoice_tax_amount' => PaymentAmount::decimal($parts['tax_cents'] ?? 0),
                'base_invoice_tax_rate' => $parts['tax_rate'] ?? null,
                'staff_sibling_stages' => app(SiblingPresence::class)->staffInvoiceSnapshot((int) $student->id),
                'paid_amount' => '0.00', 'status' => 'unpaid', 'state' => 'draft', 'due_date' => $parts['due_date'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('annual_invoice_slots')->where('id', $slot)->update(['invoice_id' => $id]);
            $this->insertDraftLines($branch, $id, $actor, $items);
            if ($key !== null) {
                $this->saveRequest($branch, $id, $key, $hash);
            }
            $invoice = DB::table('invoices')->find($id);
            if ($draft) {
                $this->audit($branch, $actor, 'annual_invoice_draft_created', $id, []);
            } else {
                $invoice = $this->postDraftLocked($invoice, $actor, $name);
            }

            return ['invoice' => $invoice, 'created' => true];
        });
    }

    public function replaceDraftItems(int $branch, int $id, int $actor, array $items): object
    {
        return $this->inBranch($branch, function () use ($branch, $id, $actor, $items) {
            $invoice = $this->invoice($branch, $id);
            $this->assertCanonical($invoice);
            abort_unless($invoice->state === 'draft' && $invoice->move_id === null, 409, 'الفاتورة ليست مسودة قابلة للتعديل.');
            $old = DB::table('annual_invoice_items')->where('invoice_id', $id)->where('kind', 'draft')->pluck('amount');
            $items = $this->lines($items);
            $delta = array_sum(array_column($items, 'cents')) - $old->sum(fn ($amount) => PaymentAmount::cents($amount));
            $this->applyDelta($invoice, $delta);
            DB::table('annual_invoice_items')->where('invoice_id', $id)->where('kind', 'draft')->delete();
            $this->insertDraftLines($branch, $id, $actor, $items);
            $this->audit($branch, $actor, 'annual_invoice_draft_items_updated', $id, ['line_count' => count($items)]);

            return $this->invoice($branch, $id);
        });
    }

    public static function discountRules(): array
    {
        return ['discount_type' => ['required', 'in:none,percent,fixed'],
            'discount_value' => ['exclude_if:discount_type,none', 'bail', 'required', PaymentAmount::positiveRule()],
            'discount_reason' => ['exclude_if:discount_type,none', 'required', 'string', 'max:180']];
    }

    public function setDraftDiscount(int $branch, int $id, int $actor, array $input): object
    {
        return $this->inBranch($branch, function () use ($branch, $id, $actor, $input) {
            $invoice = $this->invoice($branch, $id);
            $this->assertCanonical($invoice);
            abort_unless($invoice->state === 'draft' && $invoice->move_id === null, 409, 'الخصم اليدوي متاح في المسودة فقط.');
            $charges = [];
            foreach (json_decode($invoice->print_lines ?? '', true) ?? [] as $line) {
                $charges[$line['kind']] = PaymentAmount::cents($line['amount']);
            }
            if (! isset($charges['tuition'])) {
                $this->invalid('discount_value', 'لا توجد رسوم دراسية مثبتة في المسودة يمكن تطبيق الخصم عليها.');
            }
            $tuition = $charges['tuition'];
            $transport = $charges['transport'] ?? 0;
            $type = $input['discount_type'];
            $value = $type === 'none' ? 0 : PaymentAmount::cents($input['discount_value']);
            if ($value === null || ($type === 'percent' && $value > 10000) || ($type === 'fixed' && $value > $tuition)) {
                $this->invalid('discount_value', 'الخصم لا يتجاوز ١٠٠٪ أو مبلغ الرسوم الدراسية.');
            }
            $discount = $type === 'percent' ? intdiv($tuition * $value + 5000, 10000) : $value;
            $priorTax = FinanceControlAccount::invoiceTaxCents($invoice);
            $taxRate = PaymentAmount::cents($invoice->base_invoice_tax_rate ?? 0);
            if ($invoice->base_invoice_tax_rate === null && $priorTax > 0) {
                $this->invalid('discount_value', 'أعد إعداد المسودة القديمة الخاضعة للضريبة أولاً؛ نسبة الإصدار الأصلية غير مثبتة.');
            }
            $newTax = intdiv(($tuition + $transport - $discount) * $taxRate + 5000, 10000);
            $gross = $this->amount(PaymentAmount::cents($invoice->gross_amount) - $priorTax + $newTax);
            $net = $this->amount($gross - $discount);
            if ($net <= $newTax) {
                $this->invalid('discount_value', 'يلزم صافي رسوم موجب بعد الخصم لترحيل الفاتورة.');
            }
            $reason = $type === 'none' ? null : trim($input['discount_reason']);
            DB::table('invoices')->where('id', $id)->update([
                'discount_amount' => PaymentAmount::decimal($discount), 'invoice_tax_amount' => PaymentAmount::decimal($newTax),
                'gross_amount' => PaymentAmount::decimal($gross), 'net_amount' => PaymentAmount::decimal($net),
                'manual_discount_type' => $type, 'manual_discount_value' => $type === 'none' ? null : PaymentAmount::decimal($value),
                'manual_discount_reason' => $reason, 'base_invoice_tax_rate' => PaymentAmount::decimal($taxRate),
                'print_lines' => InvoicePrintMetadata::snapshotLines(['tuition' => PaymentAmount::decimal($tuition),
                    'transport' => $transport ? PaymentAmount::decimal($transport) : null, 'vat' => $newTax ? PaymentAmount::decimal($newTax) : null]),
                'updated_at' => now(),
            ]);
            $this->audit($branch, $actor, 'annual_invoice_manual_discount_set', $id, ['type' => $type, 'value' => $value, 'discount_cents' => $discount, 'reason' => $reason]);
            return $this->invoice($branch, $id);
        });
    }

    public function postDraft(int $branch, int $id, int $actor, ?string $name): object
    {
        return $this->inBranch($branch, function () use ($branch, $id, $actor, $name) {
            $invoice = $this->invoice($branch, $id);
            $this->assertCanonical($invoice);
            if ($invoice->state === 'posted' && $invoice->move_id !== null) {
                return $invoice;
            }

            return $this->postDraftLocked($invoice, $actor, $name);
        });
    }

    public function append(int $branch, int $id, int $actor, array $input): array
    {
        return $this->inBranch($branch, function () use ($branch, $id, $actor, $input) {
            $invoice = $this->invoice($branch, $id);
            $label = trim($input['label']);
            $reason = trim($input['reason']);
            $amount = PaymentAmount::cents($input['amount']);
            if ($label === '' || $reason === '') {
                $this->invalid('label', 'يلزم اسم البند وسبب الإضافة.');
            }
            $existing = DB::table('annual_invoice_items')->where(['branch_id' => $branch, 'request_key' => $input['request_key']])->first();
            if ($existing) {
                if ((int) $existing->invoice_id !== $id || $existing->label !== $label || $existing->reason !== $reason
                    || PaymentAmount::cents($existing->amount) !== $amount) {
                    $this->invalid('request_key', 'مفتاح الطلب مستخدم لبند آخر.');
                }
                return ['invoice' => $invoice, 'item' => $existing, 'created' => false];
            }
            $this->assertCanonical($invoice);
            if ($invoice->state !== 'posted' || ! $this->credits->hasOriginalInvoiceMove($invoice)) {
                $this->invalid('invoice_id', 'يلزم أصل قيد سليم وفاتورة سنوية مرحّلة غير ملغاة.');
            }
            $this->applyDelta($invoice, $amount);
            $decimal = PaymentAmount::decimal($amount);
            $move = $this->ledger->postMove($branch, 'INV', 'entry', now()->toDateString(), $invoice->currency_code, [
                ['account_code' => '1200', 'debit' => $decimal, 'credit' => 0, 'name' => $label],
                ['account_code' => '4000', 'debit' => 0, 'credit' => $decimal, 'name' => $label],
            ], 'ADD-'.$invoice->invoice_number.'-'.$input['request_key'], 'student', (int) $invoice->student_id);
            $item = DB::table('annual_invoice_items')->insertGetId([
                'branch_id' => $branch, 'invoice_id' => $id, 'kind' => 'addition', 'move_id' => $move,
                'label' => $label, 'amount' => $decimal, 'request_key' => $input['request_key'],
                'reason' => $reason, 'actor_id' => $actor, 'created_at' => now(),
            ]);
            $this->audit($branch, $actor, 'annual_invoice_item_added', $id, ['item_id' => $item, 'move_id' => $move, 'amount' => $decimal, 'reason' => $reason]);

            return ['invoice' => $this->invoice($branch, $id), 'item' => DB::table('annual_invoice_items')->find($item), 'created' => true];
        });
    }

    public function duplicates(int $branch): array
    {
        $keys = $this->standard()->where('branch_id', $branch)->whereNotNull('academic_year')->groupBy('student_id', 'academic_year')
            ->havingRaw('COUNT(*) > 1')->select('student_id', 'academic_year')->orderBy('student_id')->orderBy('academic_year')->simplePaginate(25);
        $keys->setCollection($keys->getCollection()->map(function ($row) use ($branch) {
            $row->student_name = DB::table('students')->where('id', $row->student_id)->value('full_name');
            $row->invoices = $this->standard()->where(['branch_id' => $branch, 'student_id' => $row->student_id, 'academic_year' => $row->academic_year])
                ->orderBy('id')->get(['id', 'invoice_number', 'state', 'net_amount', 'paid_amount', 'currency_code', 'created_at']);
            $row->selected_invoice_id = DB::table('annual_invoice_slots')->where(['branch_id' => $branch, 'student_id' => $row->student_id,
                'academic_year' => $row->academic_year])->value('invoice_id');
            return $row;
        }));

        return $keys->toArray();
    }

    public function resolveDuplicate(int $branch, int $id, int $user, string $reason): object
    {
        return $this->inBranch($branch, function () use ($branch, $id, $user, $reason) {
            $invoice = $this->invoice($branch, $id);
            $tuple = ['branch_id' => $branch, 'student_id' => $invoice->student_id, 'academic_year' => $invoice->academic_year];
            $rows = $this->standard()->where($tuple)->get();
            if ($invoice->billing_kind !== 'standard' || $invoice->state === 'cancel' || $rows->count() < 2
                || $rows->contains(fn ($row) => (int) $row->id !== $id && $row->state !== 'cancel')) {
                $this->invalid('invoice_id', 'اختر الأصل بعد تصحيح الفواتير المكررة الأخرى رسمياً، دون حذفها.');
            }
            $prior = DB::table('annual_invoice_slots')->where($tuple)->value('invoice_id');
            if ($prior !== null && (int) $prior !== $id) {
                $this->invalid('invoice_id', 'سبق تحديد فاتورة سنوية أخرى. راجع الإدارة المالية.');
            }
            if ($prior === null) {
                DB::table('annual_invoice_slots')->updateOrInsert($tuple, ['invoice_id' => $id]);
                $this->audit($branch, $user, 'annual_invoice_duplicate_resolved', $id, ['reason' => $reason, 'other_ids' => $rows->pluck('id')->reject(fn ($n) => (int) $n === $id)->values()->all()]);
            }
            return $invoice;
        });
    }

    private function postDraftLocked(object $invoice, int $actor, ?string $name): object
    {
        abort_unless($invoice->state === 'draft' && $invoice->move_id === null, 409, 'الفاتورة ليست مسودة قابلة للترحيل.');
        $branch = (int) $invoice->branch_id;
        $tax = FinanceControlAccount::invoiceTaxCents($invoice);
        if (PaymentAmount::cents($invoice->discount_amount) > 0 && $invoice->manual_discount_type === null) {
            $this->invalid('discount_value', 'تتضمن هذه المسودة خصماً تلقائياً قديماً. اختر بلا خصم أو اعتمد خصماً يدوياً قبل الترحيل.');
        }
        if ($tax > 0 && ! FinancialSettingService::resolveForBranch($branch)['invoice_tax_enabled']) {
            $this->invalid('invoice_tax_amount', 'سياسة الضريبة غير مفعّلة الآن لهذا الفرع. راجع مسودة الفاتورة قبل اعتمادها.');
        }
        $net = $this->amount(PaymentAmount::cents($invoice->net_amount));
        if ($tax >= $net) {
            $this->invalid('invoice_tax_amount', 'مبلغ الضريبة في الفاتورة غير صالح.');
        }
        $move = $this->ledger->postInvoiceMove($branch, PaymentAmount::decimal($net), now()->toDateString(),
            $invoice->currency_code, $invoice->invoice_number, (int) $invoice->student_id, taxCents: $tax);
        DB::table('annual_invoice_items')->where('invoice_id', $invoice->id)->where('kind', 'draft')->update(['kind' => 'initial', 'move_id' => $move]);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'state' => 'posted', 'move_id' => $move, 'issued_by_name' => InvoicePrintMetadata::cleanText($name), 'updated_at' => now(),
            'staff_sibling_stages' => app(SiblingPresence::class)->staffInvoiceSnapshot((int) $invoice->student_id),
        ]);
        $this->audit($branch, $actor, 'invoice_created', (int) $invoice->id, ['invoice_number' => $invoice->invoice_number, 'net_amount' => $invoice->net_amount, 'move_id' => $move]);

        return $this->invoice($branch, (int) $invoice->id);
    }

    private function applyDelta(object $invoice, int $delta): void
    {
        $gross = $this->amount(PaymentAmount::cents($invoice->gross_amount) + $delta);
        $net = $this->amount(PaymentAmount::cents($invoice->net_amount) + $delta);
        $paid = PaymentAmount::cents($invoice->paid_amount);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'gross_amount' => PaymentAmount::decimal($gross), 'net_amount' => PaymentAmount::decimal($net),
            'status' => $paid === $net ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'), 'updated_at' => now(),
        ]);
    }

    private function amount(?int $cents): int
    {
        if ($cents === null || $cents <= 0 || $cents > self::MAX_CENTS) {
            $this->invalid('amount', 'إجمالي الفاتورة خارج النطاق المسموح.');
        }
        return $cents;
    }

    private function standard(): Builder
    {
        return DB::table('invoices')->where('billing_kind', 'standard');
    }

    private function assertCanonical(object $invoice): void
    {
        if ($invoice->billing_kind !== 'standard') {
            $this->invalid('invoice_id', 'هذا الإجراء مخصص للفاتورة السنوية.');
        }
        [, $existing] = $this->claim((int) $invoice->branch_id, (int) $invoice->student_id, $invoice->academic_year);
        abort_unless((int) ($existing?->id ?? 0) === (int) $invoice->id, 409, 'اختر الفاتورة السنوية المعتمدة.');
    }

    private function claim(int $branch, int $student, string $year): array
    {
        $tuple = ['branch_id' => $branch, 'student_id' => $student, 'academic_year' => $year];
        // Reserve under database uniqueness even on SQLite, where lockForUpdate alone is not a row lock.
        DB::table('annual_invoice_slots')->insertOrIgnore($tuple);
        $slot = DB::table('annual_invoice_slots')->where($tuple)->lockForUpdate()->first();
        if ($slot->invoice_id !== null) {
            return [$slot->id, $this->invoice($branch, (int) $slot->invoice_id)];
        }
        $matches = $this->standard()->where($tuple)->orderBy('id')->limit(2)->get();
        if ($matches->count() > 1) {
            throw new ConflictHttpException('هناك فواتير سنوية مكررة. راجع القائمة قبل إضافة فاتورة أو بند.');
        }
        $first = $matches->first();
        if ($first) {
            DB::table('annual_invoice_slots')->where('id', $slot->id)->update(['invoice_id' => $first->id]);
        }

        return [$slot->id, $first];
    }

    private function lines(array $items): array
    {
        return array_map(function ($item) {
            $label = trim($item['label']);
            if ($label === '') {
                $this->invalid('items', 'اسم بند الرسوم مطلوب.');
            }
            return ['label' => $label, 'cents' => PaymentAmount::cents($item['amount'])];
        }, $items);
    }

    private function insertDraftLines(int $branch, int $invoice, int $actor, array $items): void
    {
        foreach ($items as $item) {
            DB::table('annual_invoice_items')->insert([
                'branch_id' => $branch, 'invoice_id' => $invoice, 'kind' => 'draft', 'label' => $item['label'],
                'amount' => PaymentAmount::decimal($item['cents']), 'actor_id' => $actor, 'created_at' => now(),
            ]);
        }
    }

    private function saveRequest(int $branch, int $invoice, string $key, string $hash): void
    {
        DB::table('annual_invoice_requests')->insert(['branch_id' => $branch, 'invoice_id' => $invoice, 'request_key' => $key, 'payload_hash' => $hash]);
    }

    private function invoice(int $branch, int $id): object
    {
        return DB::table('invoices')->where('branch_id', $branch)->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    private function inBranch(int $branch, Closure $call): mixed
    {
        return DB::transaction(function () use ($branch, $call) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                // Take SQLite's write lock before the first read, so a concurrent request waits
                // instead of failing to upgrade a now-stale read snapshot.
                DB::table('branches')->where('id', $branch)->update(['id' => DB::raw('id')]);
            } else {
                DB::table('branches')->where('id', $branch)->lockForUpdate()->first();
            }
            return $call();
        }, 3);
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    private function audit(int $branch, int $actor, string $action, int $id, array $payload): void
    {
        DB::table('audit_logs')->insert([
            'branch_id' => $branch, 'user_id' => $actor, 'action' => $action, 'entity_type' => 'invoice',
            'entity_id' => $id, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
