<?php

namespace App\Services\Accounting;

use DateTimeImmutable;
use GdImage;
use RuntimeException;
use Symfony\Component\Process\Process;

/** On-server reading aid. It never verifies a transaction or makes a posting decision. */
class BankakReceiptReader
{
    private const GREEN_FIELDS = ['reference_no', 'date_time', 'from_account', 'to_account', 'recipient', null, 'comment', 'amount'];

    private float $deadline;

    private const DETAILS_FIELDS = ['reference_no', 'date_time', null, 'amount', 'from_account', 'to_account', null, 'recipient', 'comment'];

    public function read(string $bytes): array
    {
        $this->deadline = microtime(true) + 12;
        if (strlen($bytes) > 4 * 1024 * 1024 || ! function_exists('imagecreatefromstring')) {
            return $this->unsupported();
        }
        $size = @getimagesizefromstring($bytes);
        if (! $size || $size[0] < 300 || $size[1] < 500 || $size[0] * $size[1] > 4_000_000
            || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return $this->unsupported();
        }
        $im = @imagecreatefromstring($bytes);
        if (! $im) {
            return $this->unsupported();
        }
        if (! imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }
        [$w, $h] = $size;
        $sample = imagecolorat($im, (int) ($w * .46), (int) ($h * .41));
        $green = (($sample >> 8) & 255) - ($sample & 255) > 35;
        $lines = $this->lines($im, $green);
        $steps = [];
        for ($i = 1; $i < count($lines); $i++) {
            $steps[] = $lines[$i] - $lines[$i - 1];
        }
        sort($steps);
        $step = $steps[intdiv(count($steps), 2)] ?? 0;
        if ($step < $h * .027 || $step > $h * .074 || min($steps) < $step * .75 || max($steps) > $step * 1.45) {
            return $this->unsupported();
        }
        $fields = $green ? self::GREEN_FIELDS : self::DETAILS_FIELDS;
        $cropped = $green && count($lines) === 7;
        if ($cropped) {
            array_shift($fields);
            array_unshift($lines, max(0, $lines[0] - $step - 6));
        } elseif ($green && count($lines) === 8) {
            $lines[] = $lines[7] + $step;
        }
        if (count($lines) !== count($fields) + 1) {
            return $this->unsupported();
        }
        // Only infer which side holds the values, never infer a reference from other numbers.
        $english = false;
        if ($green && ! $cropped) {
            $left = $this->normalize('reference_no', $this->scan($im, $lines[0], $lines[1], 'reference_no', false, true, 1));
            $right = $this->normalize('reference_no', $this->scan($im, $lines[0], $lines[1], 'reference_no', true, true, 1));
            $english = $right !== null && $left === null;
            if (($left === null && $right === null) || ($left !== null && $right !== null)) {
                return $this->unsupported();
            }
        }
        $answer = array_fill_keys(array_filter(self::GREEN_FIELDS), null);
        $uncertain = [];
        foreach ($fields as $index => $field) {
            if ($field === null) {
                continue;
            }
            $variants = $field === 'recipient' || $field === 'comment' ? [0, 1, 2] : [0, 1];
            $values = [];
            foreach ($variants as $variant) {
                $values[] = $this->normalize($field, $this->scan($im, $lines[$index], $lines[$index + 1], $field, $english, $green, $variant));
            }
            if ($field === 'reference_no' || $field === 'amount' || str_ends_with($field, '_account')) {
                if ($values[0] !== $values[1] || $values[0] === null) {
                    $values[] = $this->normalize($field, $this->scan($im, $lines[$index], $lines[$index + 1], $field, $english, $green, 2));
                }
                // Disagreement about money/IDs warrants a human read, even when two passes agree.
                $valid = array_values(array_filter($values, fn ($value) => $value !== null));
                if (count($valid) >= 2 && count(array_unique($valid)) === 1) {
                    $answer[$field] = $valid[0];
                } else {
                    $uncertain[] = $field;
                }
            } elseif ($field === 'date_time') {
                $answer[$field] = $values[0] ?? $values[1];
                if ($answer[$field] === null || ($values[0] !== null && $values[1] !== null && $values[0] !== $values[1])) {
                    $answer[$field] = null;
                    $uncertain[] = $field;
                }
            } elseif ($field === 'comment' && in_array('N/A', $values, true)) {
                // N/A is a placeholder, not a free-text comment.
                $answer[$field] = null;
            } else {
                $answer[$field] = ($field === 'comment' ? ($values[2] ?? $values[0] ?? $values[1]) : ($values[1] ?? $values[2] ?? $values[0]));
                if ($answer[$field] === null || count(array_unique(array_filter($values))) !== 1) {
                    $uncertain[] = $field;
                }
            }
        }
        if ($answer['date_time'] === null && $answer['reference_no'] === null && $answer['to_account'] === null) {
            return $this->unsupported();
        }

        return ['supported' => true, 'format' => $green ? ($english ? 'green_en' : 'green_ar') : 'details_ar',
            'fields' => $answer, 'uncertain_fields' => $uncertain, 'transaction_number_missing' => $cropped,
            'transaction_number_unverified' => $answer['reference_no'] === null];
    }

    private function unsupported(): array
    {
        return ['supported' => false, 'fields' => [], 'uncertain_fields' => [], 'transaction_number_missing' => false, 'transaction_number_unverified' => true];
    }

    private function lines(GdImage $im, bool $green): array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $rows = [];
        $peak = 0;
        $last = -$h;
        for ($y = (int) ($h * .20); $y < $h * .75; $y++) {
            $n = $k = 0;
            for ($x = (int) ($w * .20); $x < $w * .80; $x += 2) {
                [$min, $max] = $this->brightness(imagecolorat($im, $x, $y));
                $n++;
                $k += (int) ($green ? $min > 115 && $max - $min < 110 : $max < 239 && $max - $min < 45);
            }
            if ($k / $n <= .70) {
                continue;
            }
            if ($y - $last > $h * .009) {
                $rows[] = $y;
                $peak = 0;
            }
            if ($k > $peak) {
                $rows[array_key_last($rows)] = $y;
                $peak = $k;
            }
            $last = $y;
        }

        return $rows;
    }

    private function brightness(int $rgb): array
    {
        $r = ($rgb >> 16) & 255;
        $g = ($rgb >> 8) & 255;
        $b = $rgb & 255;

        return [min($r, $g, $b), max($r, $g, $b)];
    }

    private function scan(GdImage $im, int $top, int $bottom, string $field, bool $english, bool $green, int $variant): string
    {
        $w = imagesx($im);
        $h = imagesy($im);
        [$left, $right] = $english ? ($variant === 2 ? [.44, .958] : [.43, .971])
            : ($green ? ($variant === 2 ? [.066, .60] : [.054, .59]) : [.025, .59]);
        $x0 = (int) ($w * $left);
        $cropW = (int) ($w * $right) - $x0;
        $margin = $variant === 0 ? 4 : ($h < 1450 ? 3 : 5);
        $top += $margin;
        $cropH = min($h, $bottom) - $margin - $top;
        $crop = imagecreatetruecolor($cropW, $cropH);
        $hist = array_fill(0, 256, 0);
        $cols = [];
        for ($x = 0; $x < $cropW; $x++) {
            $count = 0;
            for ($y = 0; $y < $cropH; $y++) {
                $pix = imagecolorat($im, $x0 + $x, $top + $y);
                [$min, $max] = $this->brightness($pix);
                $on = $green ? ($variant === 0 ? $min > 115 && $max - $min < 110 : $min > 110 && $max - $min < 115)
                    : $max < ($variant === 0 ? 170 : 227);
                $count += (int) $on;
                $r = ($pix >> 16) & 255;
                $g = ($pix >> 8) & 255;
                $b = $pix & 255;
                $gray = $variant === 0 ? ($on ? 0 : 255) : ($green ? 255 - ($variant === 1 ? $r : $b) : (int) round(.299 * $r + .587 * $g + .114 * $b));
                $hist[$gray]++;
                imagesetpixel($crop, $x, $y, $gray * 0x010101);
            }
            if (($variant === 0 && $count > $cropH * .70) || ($variant !== 0 && $count > $cropH * .48 && ($x < $cropW * .16 || $x > $cropW * .94))) {
                $cols[] = $x;
            }
        }
        $percentile = function (float $fraction) use ($hist, $cropH, $cropW): int {
            $acc = 0;
            foreach ($hist as $value => $count) {
                $acc += $count;
                if ($acc >= $cropH * $cropW * $fraction) {
                    return $value;
                }
            }

            return 255;
        };
        $background = $variant === 0 ? 255 : $percentile(.50);
        foreach ($cols as $x) {
            $pad = $variant === 0 ? 0 : 2;
            imagefilledrectangle($crop, max(0, $x - $pad), 0, min($cropW - 1, $x + $pad), $cropH - 1, $background * 0x010101);
        }
        if ($variant !== 0) {
            $lo = $percentile(.02);
            $hi = $percentile(.98);
            if ($hi > $lo + 10) {
                for ($x = 0; $x < $cropW; $x++) {
                    for ($y = 0; $y < $cropH; $y++) {
                        $n = max(0, min(255, (int) (((imagecolorat($crop, $x, $y) & 255) - $lo) * 255 / ($hi - $lo))));
                        imagesetpixel($crop, $x, $y, $n * 0x010101);
                    }
                }
            }
        }
        $zoom = $variant === 0 ? max(1.4, 950 / $w) : max(1.6, 1450 / $w);
        $zw = (int) round($cropW * $zoom);
        $zh = (int) round($cropH * $zoom);
        $out = imagecreatetruecolor($zw + 24, $zh + 24);
        imagefill($out, 0, 0, 0xffffff);
        imagecopyresampled($out, $crop, 12, 12, 0, 0, $zw, $zh, $cropW, $cropH);
        ob_start();
        imagepng($out);
        $input = (string) ob_get_clean();
        $isText = in_array($field, ['recipient', 'comment'], true);
        $language = $isText && ! $english ? ($field === 'recipient' && $variant === 2 ? 'ara' : 'ara+eng') : 'eng';
        if (! $english && ! $isText && $variant > 0) {
            $language = 'eng+ara';
        }
        $args = ['tesseract', 'stdin', 'stdout', '-l', $language, '--psm', $isText || $field === 'date_time' ? '6' : '7'];
        if (! $isText && $field !== 'date_time') {
            $args[] = '-c';
            $args[] = 'tessedit_char_whitelist=0123456789٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹,.٫٬ ';
        }
        $dir = config('services.receipt_ocr.tessdata_dir');
        if (is_string($dir) && $dir !== '') {
            array_push($args, '--tessdata-dir', $dir);
        }
        $remaining = $this->deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('Receipt OCR time limit reached.');
        }
        $process = new Process($args, env: ['OMP_THREAD_LIMIT' => '1'], input: $input, timeout: min(2., $remaining));
        $process->mustRun();

        return trim(preg_replace('/\s+/u', ' ', $process->getOutput()) ?? '');
    }

    private function normalize(string $field, string $value): ?string
    {
        $value = BankIdentifiers::digits(trim(str_replace(["\u{200E}", "\u{200F}"], '', $value)));
        if ($value === '') {
            return null;
        }
        if ($field === 'reference_no') {
            return preg_match('/\A[0-9]{11}\z/', $value) ? $value : null;
        }
        if (str_ends_with($field, '_account')) {
            $digits = BankIdentifiers::accountNumber($value);

            return $digits !== null && in_array(strlen($digits), [7, 16], true) ? $digits : null;
        }
        if ($field === 'amount') {
            $value = strtr($value, ['٫' => '.', '٬' => ',']);
            if (! preg_match('/\A(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)\.[0-9]{2}\z/', $value)) {
                return null;
            }
            $amount = PaymentAmount::cents(str_replace(',', '', $value));

            return $amount > 0 ? PaymentAmount::decimal($amount) : null;
        }
        if ($field === 'date_time') {
            if (! preg_match('/\b([0-9]{2}-[A-Za-z]{3}-[0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2})\b/', $value, $match)) {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!d-M-Y H:i:s', $match[1]);

            return $date && $date->format('d-M-Y H:i:s') === $match[1] ? $date->format('Y-m-d H:i:s') : null;
        }

        return mb_substr($value, 0, 100);
    }
}
