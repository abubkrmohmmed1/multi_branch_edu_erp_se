<?php

namespace App\Console\Commands;

use App\Services\SudaneseVisualPackService;
use Illuminate\Console\Command;
use Throwable;

class ImportSudaneseVisualPack extends Command
{
    protected $signature = 'erp:import-visual-pack
                            {--list : List available pre-built Sudanese curriculum packs}
                            {--pack= : Pack key to import}
                            {--file= : Custom JSON pack file path to import}
                            {--course-id= : Target course ID}';

    protected $description = 'Import pre-generated Sudanese curriculum visual packs into a course with zero AI runtime cost.';

    public function handle(SudaneseVisualPackService $service): int
    {
        $packs = $service->listPacks();
        if ($this->option('list') || (!$this->option('pack') && !$this->option('file'))) {
            $this->table(
                ['Pack Key', 'Title', 'Grade', 'Visuals'],
                collect($packs)->map(fn ($p) => [
                    $p['key'] ?? '-',
                    $p['title_ar'] ?? '-',
                    $p['grade_ar'] ?? '-',
                    count($p['visuals'] ?? []),
                ])->all()
            );
            return self::SUCCESS;
        }

        $courseId = (int) $this->option('course-id');
        if ($courseId <= 0) {
            $this->error('Please provide a valid --course-id=...');
            return self::FAILURE;
        }

        try {
            if ($file = $this->option('file')) {
                $res = $service->importFromFileToCourse($courseId, (string) $file);
            } else {
                $res = $service->importPackToCourse($courseId, (string) $this->option('pack'));
            }
            $this->info("Imported {$res['imported']} visual asset(s) into course #{$res['course_id']}.");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
