<?php

namespace App\Services\Accounting;

use App\Services\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OtherRevenueCategoryService
{
    public static function query(): Builder
    {
        return DB::table('other_revenue_categories');
    }

    public static function lookup(int $id): ?object
    {
        return self::query()->where('id', $id)->lockForUpdate()->first();
    }

    public function add(Request $request, string $name, bool $external): void
    {
        $name = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $name) ?? '');
        if ($name === '' || ! preg_match('/[\p{L}\p{N}]/u', $name)) {
            throw ValidationException::withMessages(['name' => 'أدخل اسماً واضحاً لتصنيف الإيراد.']);
        }
        $key = mb_strtolower(BankIdentifiers::digits($name));
        DB::transaction(function () use ($request, $name, $key, $external) {
            if (! self::query()->insertOrIgnore(['name' => $name, 'name_key' => $key, 'is_external' => $external,
                'created_at' => now(), 'updated_at' => now()])) {
                throw ValidationException::withMessages(['name' => 'هذا الاسم موجود في تصنيفات المؤسسة بالفعل.']);
            }
            $id = (int) self::query()->where('name_key', $key)->value('id');
            AuditLogger::logAction($request, 'other_revenue_category_created', 'other_revenue_category', $id, [
                'name' => $name, 'external_party' => $external,
            ]);
        }, 3);
    }

    public function setActive(Request $request, int $id, bool $active): void
    {
        DB::transaction(function () use ($request, $id, $active) {
            $category = self::lookup($id);
            abort_unless($category, 404);
            if ((bool) $category->is_active === $active) {
                return;
            }
            self::query()->where('id', $id)->update(['is_active' => $active, 'updated_at' => now()]);
            AuditLogger::logAction($request, $active ? 'other_revenue_category_restored' : 'other_revenue_category_archived', 'other_revenue_category', $id);
        }, 3);
    }
}
