<?php

namespace App\Services\Academics;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Temporary stored uploads still require a valid, authorized record to be downloaded. */
final class LearningFiles
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    public function store(string $base64, string $filename): array
    {
        if (strlen($base64) > 11200000) {
            $this->fail('حجم الملف أعلى من 8 ميجابايت.');
        }
        $bytes = base64_decode($base64, true);
        if ($bytes === false || strlen($bytes) < 8 || strlen($bytes) > self::MAX_BYTES) {
            $this->fail('راجع الملف وحجمه قبل إعادة الرفع.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext = match ($mime) {
            'application/pdf' => str_starts_with($bytes, '%PDF-') ? 'pdf' : null,
            'image/jpeg', 'image/png', 'image/webp' => $this->imageExtension($bytes, $mime),
            default => null,
        };
        if ($ext === null) {
            $this->fail('اختار PDF أو صورة PNG أو JPEG أو WebP صالحة.');
        }
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '', $filename) ?? '';
        $stem = trim(pathinfo($filename, PATHINFO_FILENAME), ' .');
        $filename = (mb_substr($stem, 0, 120) ?: 'attachment').'.'.$ext;
        $path = 'academic-learning/'.Str::uuid().'.'.$ext;
        if (!Storage::disk('local')->put($path, $bytes)) {
            $this->fail('ما قدرنا نخزّن المرفق. جرّب تاني.');
        }

        return ['file_path' => $path, 'file_name' => $filename, 'file_type' => $mime, 'file_size' => strlen($bytes)];
    }

    private function imageExtension(string $bytes, string $mime): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || ($info['mime'] ?? null) !== $mime || $info[0] > 10000 || $info[1] > 10000 || $info[0] * $info[1] > 25000000) {
            return null;
        }

        return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
    }

    /** Call only after the owning post or submission passes the audience check. */
    public function download(object $record): StreamedResponse
    {
        $path = $record->file_path ?? null;
        abort_unless(is_string($path) && preg_match('/^academic-learning\/[a-f0-9-]{36}\.(pdf|jpg|png|webp)$/D', $path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $record->file_name, [
            'Content-Type' => $record->file_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file_base64' => $message]);
    }
}
