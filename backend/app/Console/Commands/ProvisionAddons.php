<?php

namespace App\Console\Commands;

use App\Services\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProvisionAddons extends Command
{
    protected $signature = 'erp:provision-addons
                            {--plan= : Apply a commercial preset plan (starter, academic, enterprise, custom)}
                            {--max-branches= : Maximum allowed branches (0 for unlimited)}
                            {--max-students= : Maximum allowed students (0 for unlimited)}
                            {--expires= : License expiration date (YYYY-MM-DD, or "none" to clear)}
                            {--enable=* : Add-on module keys to enable}
                            {--disable=* : Add-on module keys to disable}
                            {--list : Display current add-on status}';

    protected $description = 'Provider-only CLI to manage commercial plans, limits, and licensed add-on modules for the institution.';

    public function handle(): int
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $allowed = array_keys(PermissionCatalog::DEFAULT_ADDON_FEATURES);
        $current = PermissionCatalog::addonFeatures();

        $plan = $this->option('plan');
        $maxBranchesOpt = $this->option('max-branches');
        $maxStudentsOpt = $this->option('max-students');
        $expiresOpt = $this->option('expires');
        $enableList = $this->parseList((array) $this->option('enable'));
        $disableList = $this->parseList((array) $this->option('disable'));

        $hasChanges = $plan !== null || $maxBranchesOpt !== null || $maxStudentsOpt !== null
            || $expiresOpt !== null || !empty($enableList) || !empty($disableList);

        if ($this->option('list') && !$hasChanges) {
            $license = PermissionCatalog::licenseSummary();
            $this->line("Plan: {$license['plan_name']} ({$license['plan_label_ar']}) | Branches: {$license['current_branches']}/" . ($license['max_branches'] ?? '∞') . " | Students: {$license['current_students']}/" . ($license['max_students'] ?? '∞') . ' | Expires: ' . ($license['license_expires_at'] ?? 'Never'));
            $this->table(['Module Key', 'Status'], collect($current)->map(fn ($v, $k) => [$k, $v ? 'ENABLED' : 'DISABLED'])->all());
            return self::SUCCESS;
        }

        foreach (array_merge($enableList, $disableList) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->error("Unknown add-on key: {$key}. Allowed: " . implode(', ', $allowed));
                return self::FAILURE;
            }
        }

        $update = ['updated_at' => now()];

        if ($plan !== null) {
            $validPlans = array_merge(['custom'], array_keys(PermissionCatalog::PLAN_PRESETS));
            if (!in_array($plan, $validPlans, true)) {
                $this->error("Unknown plan: {$plan}. Allowed: " . implode(', ', $validPlans));
                return self::FAILURE;
            }
            $update['plan_name'] = $plan;
            if (isset(PermissionCatalog::PLAN_PRESETS[$plan])) {
                $preset = PermissionCatalog::PLAN_PRESETS[$plan];
                $current = array_merge($current, $preset['features']);
                $update['max_branches'] = $preset['max_branches'];
                $update['max_students'] = $preset['max_students'];
            }
        }

        foreach ($enableList as $key) {
            $current[$key] = true;
        }
        foreach ($disableList as $key) {
            $current[$key] = false;
        }

        if ($maxBranchesOpt !== null) {
            $val = (int) $maxBranchesOpt;
            $update['max_branches'] = $val > 0 ? $val : null;
        }
        if ($maxStudentsOpt !== null) {
            $val = (int) $maxStudentsOpt;
            $update['max_students'] = $val > 0 ? $val : null;
        }
        if ($expiresOpt !== null) {
            $update['license_expires_at'] = strtolower((string) $expiresOpt) === 'none' ? null : (string) $expiresOpt;
        }

        $update['addon_features'] = json_encode($current);

        DB::table('institution_settings')->update($update);

        PermissionCatalog::clearCache();

        $license = PermissionCatalog::licenseSummary();
        $this->info("Updated institution license ({$license['plan_name']}) and add-on modules successfully:");
        $this->table(['Module Key', 'Status'], collect($current)->map(fn ($v, $k) => [$k, $v ? 'ENABLED' : 'DISABLED'])->all());

        return self::SUCCESS;
    }

    private function parseList(array $raw): array
    {
        $items = [];
        foreach ($raw as $entry) {
            foreach (explode(',', (string) $entry) as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $items[] = $trimmed;
                }
            }
        }
        return $items;
    }
}
