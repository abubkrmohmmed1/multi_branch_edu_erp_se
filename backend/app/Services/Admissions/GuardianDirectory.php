<?php

namespace App\Services\Admissions;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GuardianDirectory
{
    public const MAX_RESULTS = 8;
    private const MAX_CANDIDATES = 72;

    public static function name(string $value): string
    {
        $value = preg_replace('/[\x{0640}\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? '';
        $value = strtr(mb_strtolower($value), ['أ'=>'ا', 'إ'=>'ا', 'آ'=>'ا', 'ٱ'=>'ا', 'ى'=>'ي', 'ی'=>'ي']);
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? '');
    }

    public static function digits(string $value): string
    {
        return strtr($value, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
    }

    public static function identity(?string $value): ?string
    {
        return filled($value) ? strtoupper(preg_replace('/[\s-]+/u', '', self::digits($value)) ?? '') : null;
    }

    /** Phone lookup keys are digits in country context. Partial input is not a verified number. */
    public static function phone(?string $value, string $country): array
    {
        $raw = trim(self::digits($value ?? ''));
        if (! preg_match('/\A[+0-9()\h.-]+\z/u', $raw)) {
            return ['', false];
        }
        $key = preg_replace('/\D+/', '', $raw) ?? '';
        $international = str_starts_with($raw, '+') || str_starts_with($key, '00');
        if (str_starts_with($key, '00')) {
            $key = substr($key, 2);
        }
        if ($country === 'SD') {
            if (! $international && str_starts_with($key, '0')) {
                $key = '249'.substr($key, 1);
            } elseif (! $international && ! str_starts_with($key, '249')) {
                $key = '249'.$key;
            }
            if (str_starts_with($key, '249')) {
                return [$key, strlen($key) === 12];
            }
        }
        return [$key, $international && preg_match('/\A[1-9][0-9]{7,14}\z/', $key) === 1];
    }

    private static function nameKeys(string $value): array
    {
        $name = self::name($value);
        $tokens = array_slice(explode(' ', $name), 0, 6);
        if (mb_strlen(str_replace(' ', '', $name)) < 3) { return []; }
        $compact = str_replace(' ', '', $name);
        $keys = ['0:'.substr(hash('sha256', $name), 0, 28), '1:'.substr(hash('sha256', $compact), 0, 28)];
        $tokens = array_values(array_filter($tokens, fn ($token) => mb_strlen($token) >= 3));
        $short = array_map(fn ($token) => mb_substr($token, 0, 3), $tokens);
        for ($i = 0; $i < count($short); $i++) {
            for ($j = $i + 1; $j < count($short); $j++) {
                $keys[] = '2:'.$short[$i].':'.$short[$j];
            }
        }
        return array_values(array_unique([...$keys, '9:'.mb_substr($compact, 0, 3), ...array_map(fn ($token) => '9:'.$token, $short)]));
    }

    public static function indexRecord(object $guardian): void
    {
        $country = $guardian->identity_country ?? '*';
        $identity = self::identity($guardian->national_id ?? null);
        [$phone] = self::phone($guardian->phone ?? null, $guardian->phone_country ?? 'SD');
        DB::table('guardians')->where('id', $guardian->id)->update([
            'identity_key' => filled($identity) ? "$country:$identity" : null,
            'phone_key' => $phone !== '' ? $phone : null,
        ]);
        DB::table('guardian_search_keys')->where('guardian_id', $guardian->id)->delete();
        $keys = self::nameKeys($guardian->full_name);
        if ($keys !== []) {
            DB::table('guardian_search_keys')->insert(array_map(fn ($key) => ['search_key' => $key, 'guardian_id' => $guardian->id], $keys));
        }
    }

    public function locked(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('guardian_directory_lock')->where('id', 1)->update(['id' => 1]);
            } else {
                DB::table('guardian_directory_lock')->where('id', 1)->lockForUpdate()->first();
            }
            return $work();
        }, 3);
    }

    private function identityQuery(string $country, string $identity)
    {
        return DB::table('guardians')->where(function ($q) use ($country, $identity) {
            $q->whereIn('identity_key', ["$country:$identity", "*:$identity"])
                ->orWhere(fn ($q) => $q->where('identity_country', $country)->where('national_id', $identity))
                ->orWhere(fn ($q) => $q->whereNull('identity_country')->where('national_id', $identity));
        });
    }

    public function lookup(string $kind, string $query, string $country, int $actor, int $branch): array
    {
        $reason = $kind;
        if ($kind === 'name') {
            $name = self::name($query);
            $keys = self::nameKeys($name);
            if ($keys === []) {
                return [];
            }
            $ids = DB::table('guardian_search_keys')->select('guardian_id')->whereIn('search_key', $keys)
                ->orderBy('search_key')->orderBy('guardian_id')->limit(self::MAX_CANDIDATES);
            $rows = DB::table('guardians')->whereIn('id', $ids)->get()->map(fn ($row) => [$row, $this->nameScore($name, self::name($row->full_name))])
                ->filter(fn ($candidate) => $candidate[1] >= 2)->sortByDesc(fn ($candidate) => $candidate[1])->take(self::MAX_RESULTS)
                ->map(fn ($candidate) => [$candidate[0], $candidate[1] >= 12 ? 'name_prefix' : 'similar_name']);
        } elseif ($kind === 'identity') {
            $id = self::identity($query);
            if ($id === null || ! preg_match('/\A[A-Z0-9]{6,32}\z/', $id)) {
                return [];
            }
            $found = $this->identityQuery($country, $id)->orderBy('id')->limit(self::MAX_RESULTS + 1)->get();
            $reason = $found->count() !== 1 ? 'identity_review' : ($found[0]->identity_country === null ? 'identity_legacy' : 'identity');
            $rows = $found->take(self::MAX_RESULTS)->map(fn ($row) => [$row, $reason]);
        } elseif ($kind === 'email') {
            if (! filter_var($query, FILTER_VALIDATE_EMAIL)) {
                return [];
            }
            $rows = DB::table('guardians')->where('contact_email', mb_strtolower($query))->orderBy('id')->limit(self::MAX_RESULTS)->get()->map(fn ($row) => [$row, 'email']);
        } else {
            [$key, $complete] = self::phone($query, $country);
            if (strlen($key) < ($country === 'SD' ? 7 : 5) || strlen($key) > 15) {
                return [];
            }
            $prefixes = $complete ? array_map(fn ($length) => substr($key, 0, $length), range($country === 'SD' ? 7 : 5, strlen($key) - 1)) : [];
            $candidates = DB::table('guardians')->select('id')->where('phone_country', $country)->where(function ($q) use ($key, $prefixes) {
                $q->where(fn ($q) => $q->where('phone_key', '>=', $key)->where('phone_key', '<', $key.':'));
                if ($prefixes !== []) {
                    $q->orWhereIn('phone_key', $prefixes);
                }
            })->orderBy('phone_key')->orderBy('id')->limit(self::MAX_CANDIDATES);
            $rows = DB::table('guardians')->whereIn('id', $candidates)->orderByRaw('CASE WHEN phone_key = ? THEN 0 ELSE 1 END', [$key])->limit(self::MAX_RESULTS)->get()
                ->map(fn ($row) => [$row, $complete && $row->phone_key === $key ? 'phone' : 'partial_phone']);
        }

        return $rows->map(fn ($candidate) => $this->masked($candidate[0], $candidate[1], $actor, $branch))->values()->all();
    }

    private function nameScore(string $search, string $name): int
    {
        if ($search === $name) {
            return 30;
        }
        if (str_starts_with($name, $search)) {
            return 16;
        }
        $a = str_replace(' ', '', $search);
        $b = str_replace(' ', '', $name);
        if ($a === $b || str_starts_with($b, $a)) {
            return 10;
        }
        $searchParts = explode(' ', $search);
        $nameParts = explode(' ', $name);
        $common = count(array_intersect(array_unique($searchParts), array_unique($nameParts)));
        if ($common >= 2 && $common >= min(count($searchParts), count($nameParts)) - 1) {
            return 4 + $common;
        }
        foreach ($nameParts as $part) {
            if (mb_strlen($search) >= 3 && str_starts_with($part, $search)) {
                return 3;
            }
        }
        return 0;
    }

    private function masked(object $row, string $reason, int $actor, int $branch): array
    {
        return ['token' => $reason === 'identity_review' ? null : Crypt::encryptString(json_encode([$row->id, $actor, $branch, now()->addMinutes(20)->timestamp, $this->databaseScope()], JSON_THROW_ON_ERROR)),
            'name' => $row->full_name, 'reason' => $reason,
            'phone_end' => filled($row->phone_key) ? substr($row->phone_key, -3) : null,
            'identity_end' => filled($row->national_id) ? mb_substr($row->national_id, -3) : null];
    }

    public function selected(string $token, int $actor, int $branch): object
    {
        try {
            $claims = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            $claims = null;
        }
        if (! is_array($claims) || count($claims) !== 5 || (int) $claims[1] !== $actor || (int) $claims[2] !== $branch || (int) $claims[3] < now()->timestamp
            || $claims[4] !== $this->databaseScope()
            || ! ($guardian = DB::table('guardians')->find((int) $claims[0]))) {
            $this->invalid('guardian_selection', 'انتهى اختيار ولي الأمر أو تغير الفرع. ابحث عنه ثم اختره مرة أخرى.');
        }
        if ($this->hasConflictingIdentity($guardian)) {
            $this->invalid('guardian_selection', 'هناك تعارض بين ملفات الرقم الوطني. راجع الهوية قبل متابعة الربط.');
        }
        return $guardian;
    }

    public function create(array $data, bool $legacy = false): object
    {
        $country = strtoupper($data['country'] ?? 'SD');
        $identity = self::identity($data['national_id'] ?? null);
        $name = trim((string) ($data['name'] ?? ''));
        if (mb_strlen(self::name($name)) < 3 || ($identity !== null && ! preg_match('/\A[A-Z0-9]{6,32}\z/', $identity))) {
            $this->invalid('guardian_details', 'أكمل اسم ولي الأمر وأدخل رقماً وطنياً صحيحاً أو اتركه فارغاً.');
        }
        if ($identity !== null) {
            $matches = $this->identityQuery($country, $identity)->orderBy('id')->limit(2)->get();
            if ($matches->count() > 1) {
                $this->invalid('guardian_details', 'الرقم الوطني له سجلات سابقة متعارضة وتجب مراجعتها.');
            }
            if ($matches->isNotEmpty()) {
                if ($legacy && self::name($matches[0]->full_name) === self::name($name)) {
                    self::indexRecord($matches[0]);
                    return $matches[0];
                }
                $this->invalid('guardian_details', 'مطابقة مؤكدة بالرقم الوطني. اختر الملف من البحث بعد مراجعة صلة القرابة؛ لن يُنشأ ملف مكرر.');
            }
        }
        [$phone, $complete] = self::phone($data['phone'] ?? null, $country);
        if (filled($data['phone'] ?? null) && (strlen($phone) < 4 || strlen($phone) > 15)) {
            $this->invalid('guardian_details', 'راجع رقم الهاتف؛ لا تضف أرقاماً غير معروفة.');
        }
        $id = DB::table('guardians')->insertGetId(['national_id' => $identity, 'identity_country' => $country,
            'full_name' => $name, 'phone' => $complete ? '+'.$phone : ($data['phone'] ?? null), 'phone_country' => $country,
            'contact_email' => filled($data['email'] ?? null) ? mb_strtolower($data['email']) : null,
            'relationship_type' => 'guardian', 'created_at' => now(), 'updated_at' => now()]);
        $guardian = DB::table('guardians')->find($id);
        self::indexRecord($guardian);
        return $guardian;
    }

    public function completePhone(object $guardian, string $input): void
    {
        [$old, $oldFull] = self::phone($guardian->phone, $guardian->phone_country);
        [$new, $full] = self::phone($input, $guardian->phone_country);
        if ($oldFull && $new === $old) {
            return;
        }
        if (! $full || $oldFull || strlen($old) < ($guardian->phone_country === 'SD' ? 7 : 5) || ! str_starts_with($new, $old)) {
            $this->invalid('guardian_details', 'التصحيح يجب أن يكون امتداداً كاملاً لرقم ناقص في الملف نفسه؛ لم يُستبدل رقم قائم.');
        }
        DB::table('guardians')->where('id', $guardian->id)->update(['phone' => '+'.$new, 'phone_key' => $new, 'updated_at' => now()]);
    }

    public function hasConflictingIdentity(object $guardian): bool
    {
        $id = self::identity($guardian->national_id);
        if ($id === null) { return false; }
        if ($guardian->identity_country === null) {
            // Legacy identity without a documented country cannot override another person's known document.
            return DB::table('guardians')->where('national_id', $guardian->national_id)->where('id', '!=', $guardian->id)->exists()
                || DB::table('guardians')->where('identity_key', '*:'.$id)->where('id', '!=', $guardian->id)->exists();
        }
        return $this->identityQuery($guardian->identity_country, $id)->where('id', '!=', $guardian->id)->exists();
    }

    private function databaseScope(): string
    {
        $connection = DB::connection();
        return hash('sha256', $connection->getName().'|'.$connection->getDatabaseName());
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
