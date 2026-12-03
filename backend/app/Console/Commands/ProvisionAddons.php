<?php

namespace App\Console\Commands;

use App\Services\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProvisionAddons extends Command
{
    protected $signature = 'erp:provision-addons
                            {--enable=* : Add-on module keys to enable}
                            {--disable=* : Add-on module keys to disable}
                            {--list : Display current add-on status}';

    protected $description = 'Provider-only CLI to enable or disable licensed add-on modules for the institution.';

    public function handle(): int
    {
        PermissionCatalog::ensureDefaultsSeeded();
        $allowed = array_keys(PermissionCatalog::DEFAULT_ADDON_FEATURES);
        $current = PermissionCatalog::addonFeatures();

        if ($this->option('list') && empty($this->option('enable')) && empty($this->option('disable'))) {
            $this->table(['Module Key', 'Status'], collect($current)->map(fn ($v, $k) => [$k, $v ? 'ENABLED' : 'DISABLED'])->all());
            return self::SUCCESS;
        }

        $enableList = $this->parseList((array) $this->option('enable'));
        $disableList = $this->parseList((array) $this->option('disable'));

        foreach (array_merge($enableList, $disableList) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->error("Unknown add-on key: {$key}. Allowed: " . implode(', ', $allowed));
                return self::FAILURE;
            }
        }

        foreach ($enableList as $key) {
            $current[$key] = true;
        }
        foreach ($disableList as $key) {
            $current[$key] = false;
        }

        DB::table('institution_settings')->update([
            'addon_features' => json_encode($current),
            'updated_at' => now(),
        ]);

        PermissionCatalog::clearCache();

        $this->info('Updated institution add-on modules successfully:');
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
