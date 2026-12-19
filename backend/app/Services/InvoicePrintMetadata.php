<?php

namespace App\Services;

use App\Services\Accounting\PaymentAmount;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Display metadata only. Does not create or update a payment or journal entry. */
final class InvoicePrintMetadata
{
    private const CHARGES = ['tuition', 'transport', 'vat', 'additional_fee'];

    /** Capture the values already used to issue the invoice, not its payment transactions. */
    public static function snapshotLines(array $charges): string
    {
        $lines = [];
        foreach (self::CHARGES as $kind) {
            if (isset($charges[$kind])) {
                $lines[] = ['kind' => $kind, 'amount' => number_format((float) $charges[$kind], 2, '.', '')];
            }
        }

        return json_encode($lines, JSON_THROW_ON_ERROR);
    }

    /** @return list<array{kind: string, amount: string}> */
    private static function decodeLines(?string $snapshot): array
    {
        $lines = json_decode($snapshot ?? '', true);
        if (! is_array($lines) || ! array_is_list($lines)) {
            return [];
        }

        $valid = [];
        $seen = [];
        foreach ($lines as $line) {
            $kind = $line['kind'] ?? null;
            $amount = $line['amount'] ?? null;
            if (! in_array($kind, self::CHARGES, true) || isset($seen[$kind])
                || ! is_string($amount) || ! preg_match('/\A-?[0-9]{1,10}\.[0-9]{2}\z/', $amount)) {
                return []; // A partial or invalid snapshot must not masquerade as itemized.
            }
            $seen[$kind] = true;
            $valid[] = ['kind' => $kind, 'amount' => $amount];
        }

        return $valid;
    }

    /** @return array{address: ?string, phones: list<string>, social_links: list<string>} */
    public static function decode(?string $stored): array
    {
        $values = json_decode($stored ?? '', true);
        return [
            'address' => self::cleanText($values['address'] ?? null),
            'phones' => self::strings($values['phones'] ?? []),
            'social_links' => array_values(array_filter(
                self::strings($values['social_links'] ?? []), self::safeHttpsLink(...)
            )),
        ];
    }

    public static function cleanText(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $name = trim($name);

        return $name === '' ? null : $name;
    }

    /** Parse the three validated form fields. Empty branch fields inherit the school value. */
    public static function fromForm(array $fields): array
    {
        $phones = self::lines($fields['phones'] ?? '');
        $links = [];
        $linkLines = self::lines($fields['social_links'] ?? '');
        foreach ($phones as $phone) {
            if (mb_strlen($phone) > 36 || ! preg_match('/^(?=.*\p{Nd})[+\p{Nd} ().-]+$/uD', $phone)) {
                throw ValidationException::withMessages(['phones' => 'أدخل رقم هاتف صحيحاً في كل سطر.']);
            }
        }
        foreach ($linkLines as $link) {
            $normalized = self::normalizeHttpsLink($link);
            if ($normalized === null || mb_strlen($normalized) > 160) {
                throw ValidationException::withMessages([
                    'social_links' => 'أدخل رابط تواصل صالحاً في كل سطر (حتى 160 حرفاً بعد إضافة HTTPS).',
                ]);
            }
            $links[] = $normalized;
        }
        $links = array_values(array_unique($links));
        if (count($phones) > 4 || count($links) > 4) {
            throw ValidationException::withMessages(['print_contact' => 'أدخل حتى 4 أرقام و4 روابط.']);
        }

        return ['address' => self::cleanText($fields['address'] ?? null), 'phones' => $phones, 'social_links' => $links];
    }

    /** Only decorate invoices already returned by the owning controller's access-scoped query. */
    public static function attach(Collection $invoices): Collection
    {
        if ($invoices->isEmpty()) {
            return $invoices;
        }

        $branchIds = $invoices->pluck('branch_id')->filter()->unique();
        $scopes = $branchIds->map(fn ($id) => self::scope((int) $id))->prepend(self::scope(null));
        $profiles = DB::table('invoice_print_contacts')->whereIn('scope', $scopes)->pluck('profile', 'scope');
        $school = self::decode($profiles->get(self::scope(null)));
        $branchNames = DB::table('branches')->whereIn('id', $branchIds)->pluck('name', 'id');

        $invoiceIds = $invoices->pluck('id');
        $items = DB::table('annual_invoice_items')->whereIn('invoice_id', $invoiceIds)->orderBy('id')->get()->groupBy('invoice_id');
        $credits = DB::table('invoice_credit_notes')->whereIn('invoice_id', $invoiceIds)->orderBy('id')->get()->groupBy('invoice_id');
        $issueDates = DB::table('account_moves')->whereIn('id', $invoices->pluck('move_id')->filter())->pluck('date', 'id');

        return $invoices->each(function (object $invoice) use ($school, $profiles, $branchNames, $items, $credits, $issueDates) {
            $branchValues = self::decode($profiles->get(self::scope((int) $invoice->branch_id)));
            $invoice->print_contact = [
                'address' => $branchValues['address'] ?? $school['address'],
                'phones' => $branchValues['phones'] ?: $school['phones'],
                'social_links' => $branchValues['social_links'] ?: $school['social_links'],
            ];
            $invoice->print_lines = self::decodeLines($invoice->print_lines ?? null);
            $ownItems = $items->get($invoice->id, collect())->where('branch_id', $invoice->branch_id);
            $itemTotal = $ownItems->sum(fn ($item) => PaymentAmount::cents($item->amount) ?? 0);
            $gross = PaymentAmount::cents($invoice->gross_amount);
            $invoice->print_base_gross = $gross !== null && $gross >= $itemTotal ? PaymentAmount::decimal($gross - $itemTotal) : null;
            $ownCredits = $credits->get($invoice->id, collect())->where('branch_id', $invoice->branch_id);
            $invoice->print_issued_on = $issueDates->get($invoice->move_id ?? null);
            $invoice->print_adjustments = $ownItems->filter(fn ($item) => (PaymentAmount::cents($item->amount) ?? 0) > 0)->map(fn ($item) => [
                'kind' => $item->kind, 'label' => $item->label, 'date' => substr($item->created_at, 0, 10),
                'amount' => PaymentAmount::decimal(PaymentAmount::cents($item->amount)),
            ])->merge($ownCredits->filter(fn ($note) => (PaymentAmount::cents($note->amount) ?? 0) > 0)->map(fn ($note) => [
                'kind' => 'credit', 'label' => $note->credit_number, 'date' => substr($note->created_at, 0, 10),
                'amount' => '-'.PaymentAmount::decimal(PaymentAmount::cents($note->amount)),
            ]))->sortBy('date')->values()->all();
            // Payments reduce a single receivable. Show base-first attribution only where
            // no untargeted credit note makes the underlying line assignment ambiguous.
            $invoice->print_payment_split = null;
            $paid = PaymentAmount::cents($invoice->paid_amount);
            $discount = PaymentAmount::cents($invoice->discount_amount);
            if ($ownItems->isNotEmpty() && $ownCredits->isEmpty() && ($invoice->state ?? null) === 'posted'
                && $gross !== null && $paid !== null && $discount !== null && $gross >= $itemTotal + $discount) {
                $paidBase = min($paid, $gross - $itemTotal - $discount);
                $invoice->print_payment_split = [
                    'base' => PaymentAmount::decimal($paidBase),
                    'named_items' => PaymentAmount::decimal($paid - $paidBase),
                ];
            }
            $invoice->branch_name ??= $branchNames->get($invoice->branch_id);
        });
    }

    public static function scope(?int $branchId): string
    {
        return $branchId === null ? 'school' : 'branch:'.$branchId;
    }

    /** Accept an omitted scheme only for a URL beginning with a dotted domain. */
    private static function normalizeHttpsLink(string $link): ?string
    {
        if (preg_match('~\Ahttps://~i', $link)) {
            $link = 'https://'.substr($link, strlen('https://'));
        } elseif (preg_match('~\A[a-z0-9][a-z0-9.-]*\.[a-z][a-z0-9-]*(?::[0-9]{1,5})?(?:[/?#]|\z)~i', $link)) {
            $link = 'https://'.$link;
        } else {
            return null;
        }

        return self::safeHttpsLink($link) ? $link : null;
    }

    private static function safeHttpsLink(string $link): bool
    {
        if (filter_var($link, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $url = parse_url($link);

        return ($url['scheme'] ?? null) === 'https' && ! empty($url['host'])
            && ! isset($url['user']) && ! isset($url['pass']);
    }

    /** @return list<string> */
    private static function lines(string $value): array
    {
        return self::strings(preg_split('/\R/u', $value) ?: []);
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(self::cleanText(...), $values))));
    }
}
