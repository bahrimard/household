<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Models\Transaction;
use App\Modules\Accounting\Models\TransactionAttachment;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lampiran transaksi (struk/bukti). MIME diperiksa dari ISI berkas (finfo), nama berkas acak, disimpan di disk privat
 * dan hanya diunduh lewat controller yang memeriksa otorisasi + mencatat file_access_logs.
 */
final class AttachmentService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_PER_TRANSACTION = 10;

    /** @var array<string, string> mime → ekstensi */
    public const ALLOWED = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private readonly Auditor $auditor) {}

    public function store(string $householdId, Transaction $transaction, UploadedFile $file, string $userId): TransactionAttachment
    {
        if ($transaction->household_id !== $householdId) {
            throw new DomainRuleViolation('Transaksi tidak ditemukan.');
        }
        if ($transaction->status === Transaction::VOIDED) {
            throw new DomainRuleViolation('Transaksi yang sudah di-void tidak dapat diberi lampiran.');
        }
        if (! $file->isValid() || $file->getSize() === false || $file->getSize() <= 0) {
            throw new DomainRuleViolation('Berkas lampiran tidak valid.', 'file');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new DomainRuleViolation('Ukuran lampiran maksimal 5 MB.', 'file');
        }
        $path = $file->getRealPath();
        $mime = $path !== false ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false;
        if ($mime === false || ! isset(self::ALLOWED[$mime])) {
            throw new DomainRuleViolation('Jenis berkas tidak diizinkan (hanya PDF, JPEG, PNG, atau WebP).', 'file');
        }
        if (TransactionAttachment::query()->where('transaction_id', $transaction->id)->count() >= self::MAX_PER_TRANSACTION) {
            throw new DomainRuleViolation('Maksimal '.self::MAX_PER_TRANSACTION.' lampiran per transaksi.', 'file');
        }

        $disk = (string) config('filesystems.default', 'local');
        $stored = Storage::disk($disk)->putFileAs("finance/{$householdId}/{$transaction->id}", $file, Str::random(40).'.'.self::ALLOWED[$mime]);
        if ($stored === false) {
            throw new DomainRuleViolation('Gagal menyimpan lampiran.', 'file');
        }

        $attachment = TransactionAttachment::query()->create([
            'household_id' => $householdId, 'transaction_id' => $transaction->id, 'disk' => $disk, 'path' => $stored,
            'original_name' => $this->safeName($file->getClientOriginalName()), 'mime_type' => $mime,
            'size_bytes' => (int) $file->getSize(), 'sha256' => hash_file('sha256', (string) $path), 'uploaded_by' => $userId,
        ]);
        $this->auditor->record('finance.attachment.uploaded', $householdId, 'transaction', $transaction->id, ['attachment_id' => $attachment->id, 'mime' => $mime], $userId);

        return $attachment;
    }

    public function delete(string $householdId, Transaction $transaction, string $attachmentId, string $userId): void
    {
        if (! in_array($transaction->status, [Transaction::DRAFT, Transaction::PENDING], true)) {
            throw new DomainRuleViolation('Lampiran transaksi yang sudah diposting tidak dapat dihapus.');
        }
        $attachment = TransactionAttachment::query()->where('household_id', $householdId)->where('transaction_id', $transaction->id)->whereKey($attachmentId)->first()
            ?? throw new DomainRuleViolation('Lampiran tidak ditemukan.');
        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();
        $this->auditor->record('finance.attachment.deleted', $householdId, 'transaction', $transaction->id, ['attachment_id' => $attachmentId], $userId);
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return mb_substr($name !== '' ? $name : 'lampiran', 0, 255);
    }
}
