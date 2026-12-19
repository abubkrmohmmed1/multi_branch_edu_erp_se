<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Display metadata only. Does not create or update a payment or journal entry. */
final class InvoicePrintMetadata
{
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
        $links = self::lines($fields['social_links'] ?? '');
        foreach ($phones as $phone) {
            if (mb_strlen($phone) > 36 || ! preg_match('/^(?=.*\p{Nd})[+\p{Nd} ().-]+$/uD', $phone)) {
                throw ValidationException::withMessages(['phones' => 'أدخل رقم هاتف صحيحاً في كل سطر.']);
            }
        }
        foreach ($links as $link) {
            if (! self::safeHttpsLink($link) || mb_strlen($link) > 160) {
                throw ValidationException::withMessages(['social_links' => 'أدخل رابط HTTPS صالحاً (حتى 160 حرفاً) في كل سطر.']);
            }
        }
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

        return $invoices->each(function (object $invoice) use ($school, $profiles, $branchNames) {
            $branchValues = self::decode($profiles->get(self::scope((int) $invoice->branch_id)));
            $invoice->print_contact = [
                'address' => $branchValues['address'] ?? $school['address'],
                'phones' => $branchValues['phones'] ?: $school['phones'],
                'social_links' => $branchValues['social_links'] ?: $school['social_links'],
            ];
            $invoice->branch_name ??= $branchNames->get($invoice->branch_id);
        });
    }

    public static function scope(?int $branchId): string
    {
        return $branchId === null ? 'school' : 'branch:'.$branchId;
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
