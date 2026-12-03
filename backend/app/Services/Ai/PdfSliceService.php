<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Slices specific page ranges from PDF files using Python pypdf
 * so only requested pages are sent to the LLM.
 */
class PdfSliceService
{
    public function sliceFileToBase64(string $absolutePath, ?int $pageFrom = null, ?int $pageTo = null): string
    {
        $bytes = @file_get_contents($absolutePath);
        if ($bytes === false) {
            return '';
        }

        return $this->sliceBytesToBase64($bytes, $pageFrom, $pageTo);
    }

    public function sliceBytesToBase64(string $pdfBytes, ?int $pageFrom = null, ?int $pageTo = null): string
    {
        if ($pdfBytes === '') {
            return '';
        }

        if ($pageFrom === null && $pageTo === null) {
            return base64_encode($pdfBytes);
        }

        $from = max(1, $pageFrom ?? 1);
        $to = $pageTo !== null ? max($from, $pageTo) : 0; // 0 means until last page

        $tmpDir = sys_get_temp_dir();
        $inFile = tempnam($tmpDir, 'pdf_in_');
        $outFile = tempnam($tmpDir, 'pdf_out_');

        if ($inFile === false || $outFile === false) {
            return base64_encode($pdfBytes);
        }

        try {
            file_put_contents($inFile, $pdfBytes);

            $script = <<<'PY'
import sys
from pypdf import PdfReader, PdfWriter

in_path, out_path, p_from, p_to = sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4])
reader = PdfReader(in_path)
total = len(reader.pages)
if total == 0:
    sys.exit(2)

start = max(1, min(p_from, total))
end = total if p_to <= 0 else max(start, min(p_to, total))

writer = PdfWriter()
for idx in range(start - 1, end):
    writer.add_page(reader.pages[idx])

with open(out_path, "wb") as f:
    writer.write(f)
PY;

            foreach (['python', 'python3', 'py'] as $bin) {
                try {
                    $process = new Process([$bin, '-c', $script, $inFile, $outFile, (string) $from, (string) $to]);
                    $process->setTimeout(15);
                    $process->run();

                    if ($process->isSuccessful() && file_exists($outFile)) {
                        $sliced = file_get_contents($outFile);
                        if (is_string($sliced) && strlen($sliced) > 0) {
                            return base64_encode($sliced);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::debug('PdfSliceService binary attempt failed', [
                        'binary' => $bin,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::warning('PdfSliceService falling back to full PDF because pypdf slicing failed.');
            return base64_encode($pdfBytes);
        } finally {
            @unlink($inFile);
            @unlink($outFile);
        }
    }
}
