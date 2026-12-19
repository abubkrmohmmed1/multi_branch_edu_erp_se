<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessFailure;

final class PaymentReceiptReviewService
{
    public function __construct(private BankakReceiptReader $reader) {}

    public function analyze(int $branch, int $noticeId): array
    {
        $notice = DB::table('payment_notices')->where('branch_id', $branch)->find($noticeId);
        if (! $notice || ! $notice->receipt_image_path || ! Storage::disk('local')->exists($notice->receipt_image_path)) {
            return ['error' => 'لا توجد صورة إيصال مرفقة لهذا الإشعار.', 'code' => 404];
        }
        if (! config('services.receipt_ocr.enabled')) {
            return ['error' => 'قراءة الإيصالات غير متوفرة الآن. يمكنك مراجعة الصورة يدوياً.', 'code' => 503];
        }
        $bankName = mb_strtolower(trim($notice->bank_name));
        $bankFormat = config('services.receipt_ocr.bank_aliases', [])[$bankName] ?? null;
        // Do not run one bank's OCR template on another bank's receipt. New formats plug in here.
        $reader = match ($bankFormat) {
            'bankak' => $this->reader,
            default => null,
        };
        if (! $reader) {
            return ['supported' => false, 'fields' => [], 'uncertain_fields' => [],
                'transaction_number_missing' => false, 'transaction_number_unverified' => true];
        }
        $lock = Cache::lock('local-bank-receipt-ocr', 18);
        if (! $lock->get()) {
            return ['error' => 'قارئ الإيصالات مشغول. حاول لاحقاً أو راجع الصورة يدوياً.', 'code' => 429];
        }
        try {
            $report = $reader->read((string) Storage::disk('local')->get($notice->receipt_image_path));
        } catch (ProcessFailure|\RuntimeException) {
            // Never return or log the raw image, OCR text, or subprocess error output.
            return ['error' => 'تعذرت قراءة الإيصال تلقائياً. راجع الصورة يدوياً.', 'code' => 503];
        } finally {
            $lock->release();
        }
        if ($report['supported']) {
            $readFields = $report['fields'];
            $report['reference_mismatch'] = $readFields['reference_no'] === null ? null : BankIdentifiers::reference($notice->reference_no) !== BankIdentifiers::reference($readFields['reference_no']);
            $report['amount_mismatch'] = $readFields['amount'] === null ? null : PaymentAmount::cents($notice->amount) !== PaymentAmount::cents($readFields['amount']);
            $report['declared'] = ['reference_no' => $notice->reference_no, 'amount' => $notice->amount];
            // Persist only whether the original image is missing its reference, not personal OCR output.
            if ($notice->status === 'pending' && (bool) $notice->receipt_reference_missing !== $report['transaction_number_missing']) {
                DB::table('payment_notices')->where('branch_id', $branch)->where('id', $noticeId)
                    ->where('status', 'pending')->where('receipt_image_path', $notice->receipt_image_path)
                    ->update(['receipt_reference_missing' => $report['transaction_number_missing'], 'updated_at' => now()]);
            }
        }

        return $report;
    }
}
