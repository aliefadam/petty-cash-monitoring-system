<?php

namespace App\Services;

use App\Models\Reconciliation;
use App\Models\Reference;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReconciliationService
{
    public function saveUpload(array $data, $file, string $mode = 'replace'): Reconciliation
    {
        return DB::transaction(function () use ($data, $file, $mode) {
            if (!$file || !$file->isValid()) {
                throw ValidationException::withMessages(['file' => 'File upload tidak valid atau sudah tidak tersedia. Silakan pilih file Excel kembali.']);
            }

            $temporaryPath = $file->getPathname();
            if (!$temporaryPath || !is_readable($temporaryPath)) {
                throw ValidationException::withMessages(['file' => 'File upload tidak dapat dibaca oleh server. Silakan coba unggah ulang.']);
            }

            $extension = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
            $path = 'reconciliations/' . Str::random(40) . '.' . $extension;
            $contents = file_get_contents($temporaryPath);
            if ($contents === false || !Storage::disk('public')->put($path, $contents)) {
                throw ValidationException::withMessages(['file' => 'File gagal disimpan ke server. Silakan coba lagi.']);
            }
            $existing = Reconciliation::where('month', $data['month'])->where('year', $data['year'])->first();
            $attributes = [
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'uploaded_at' => now(),
            ];
            if ($mode !== 'append' || !$existing) {
                $attributes += [
                    'opening_balance' => data_get($data, 'summary.openingBalance'),
                    'balance_shortage' => data_get($data, 'summary.balanceShortage'),
                    'updated_balance' => data_get($data, 'summary.updatedBalance'),
                    'pending_reimburse' => data_get($data, 'summary.pendingReimburse'),
                ];
            }
            $reconciliation = Reconciliation::updateOrCreate(
                ['month' => $data['month'], 'year' => $data['year']],
                $attributes
            );
            if ($mode === 'replace') {
                $reconciliation->transactions()->delete();
                $reconciliation->transactions()->createMany(array_map(fn ($row) => $this->transactionAttributes($row), $data['transactions']));
            } else {
                $nextRowNumber = ((int) $reconciliation->transactions()->max('row_number')) + 1;
                $reconciliation->transactions()->createMany(array_map(
                    fn ($row, $index) => $this->transactionAttributes(array_merge($row, ['rowNumber' => $nextRowNumber + $index])),
                    $data['transactions'],
                    array_keys($data['transactions'])
                ));
                $this->ensureOpeningBalance($reconciliation);
                $this->recalculateBalances($reconciliation);
            }
            return $reconciliation->load('transactions');
        });
    }

    public function addMonitoringTransaction(Reconciliation $reconciliation, array $row): void
    {
        DB::transaction(function () use ($reconciliation, $row) {
            $this->saveGeneratedReference($row);
            $this->ensureOpeningBalance($reconciliation);
            $reconciliation->transactions()->create($this->transactionAttributes($row));
            $this->recalculateBalances($reconciliation);
            $reconciliation->touch();
        });
    }

    public function updateMonitoringTransaction(Transaction $transaction, array $row): void
    {
        $reconciliation = $transaction->reconciliation;
        DB::transaction(function () use ($transaction, $reconciliation, $row) {
            $this->saveGeneratedReference($row);
            if ($reconciliation) $this->ensureOpeningBalance($reconciliation);
            $row['rowNumber'] = $transaction->row_number;
            $transaction->update($this->transactionAttributes($row));
            if ($reconciliation) {
                $this->recalculateBalances($reconciliation);
                $reconciliation->touch();
            }
        });
    }

    public function deleteMonitoringTransaction(Transaction $transaction): void
    {
        $reconciliation = $transaction->reconciliation;
        if ($reconciliation) $this->ensureOpeningBalance($reconciliation);
        $transaction->delete();
        if ($reconciliation) {
            $this->recalculateBalances($reconciliation);
            $reconciliation->touch();
        }
    }

    public function replaceTransactions(Reconciliation $reconciliation, array $transactions): Reconciliation
    {
        return DB::transaction(function () use ($reconciliation, $transactions) {
            $reconciliation->transactions()->delete();
            $reconciliation->transactions()->createMany(array_map(fn ($row) => $this->transactionAttributes($row), $transactions));
            return $reconciliation->load('transactions');
        });
    }

    public function delete(Reconciliation $reconciliation): void
    {
        DB::transaction(function () use ($reconciliation) {
            if ($reconciliation->file_path) Storage::disk('public')->delete($reconciliation->file_path);
            $reconciliation->delete();
        });
    }

    private function transactionAttributes(array $row): array
    {
        $debit = $row['debit'] ?? (($row['type'] ?? null) === 'DB' ? $row['amount'] : null);
        $credit = $row['credit'] ?? (($row['type'] ?? null) === 'CR' ? $row['amount'] : null);
        $type = (float) ($debit ?? 0) > 0 ? 'DB' : 'CR';
        $amount = $type === 'DB' ? (float) $debit : (float) ($credit ?? $row['amount'] ?? 0);
        $description = $row['description'] ?? implode(' · ', array_filter([
            $row['title'] ?? null,
            $row['note'] ?? null,
            $row['po'] ?? null,
            $row['suratNo'] ?? null,
            $row['pr'] ?? null,
            $row['rfq'] ?? null,
            $row['tl'] ?? null,
            $row['inv'] ?? null,
            $row['transactionLabel'] ?? null,
        ]));

        return [
            'row_number' => $row['rowNumber'] ?? null,
            'transaction_date' => $row['date'],
            'description' => $description ?: 'Transaksi tanpa keterangan',
            'branch' => $row['branch'] ?? '',
            'amount' => $amount,
            'type' => $type,
            'balance' => $row['balance'] ?? null,
            'keywords' => $row['keywords'] ?? $this->extractKeywords($description),
            'inv' => $row['inv'] ?? null,
            'tl' => $row['tl'] ?? null,
            'rfq' => $row['rfq'] ?? null,
            'pr' => $row['pr'] ?? null,
            'po' => $row['po'] ?? null,
            'surat_no' => $row['suratNo'] ?? $row['surat_no'] ?? null,
            'reference_code' => ($row['referenceCode'] ?? $row['reference_code'] ?? '') ?: null,
            'finance_ticket' => ($row['financeTicket'] ?? $row['finance_ticket'] ?? '') ?: null,
            'internal_memo' => ($row['internalMemo'] ?? $row['internal_memo'] ?? '') ?: null,
            'title' => $row['title'] ?? null,
            'note' => $row['note'] ?? null,
            'debit' => $debit,
            'credit' => $credit,
            'transaction_label' => $row['transactionLabel'] ?? $row['transaction_label'] ?? null,
            'reimburse' => $row['reimburse'] ?? null,
        ];
    }

    private function ensureOpeningBalance(Reconciliation $reconciliation): void
    {
        if ($reconciliation->opening_balance !== null) return;

        $first = $reconciliation->transactions()
            ->orderBy('transaction_date')
            ->orderBy('row_number')
            ->orderBy('id')
            ->first();

        if (!$first || $first->balance === null) {
            $reconciliation->opening_balance = 0;
        } else {
            $movement = $this->transactionMovement($first);
            $reconciliation->opening_balance = (float) $first->balance - $movement;
        }

        $reconciliation->save();
    }

    private function recalculateBalances(Reconciliation $reconciliation): void
    {
        $balance = (float) ($reconciliation->opening_balance ?? 0);
        $transactions = $reconciliation->transactions()
            ->orderBy('transaction_date')
            ->orderBy('row_number')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            $balance = round($balance + $this->transactionMovement($transaction), 2);
            $transaction->balance = $balance;
            $transaction->save();
        }
    }

    private function transactionMovement(Transaction $transaction): float
    {
        $debit = $transaction->debit !== null
            ? (float) $transaction->debit
            : ($transaction->type === 'DB' ? (float) $transaction->amount : 0);
        $credit = $transaction->credit !== null
            ? (float) $transaction->credit
            : ($transaction->type === 'CR' ? (float) $transaction->amount : 0);

        return $debit - $credit;
    }

    private function saveGeneratedReference(array $row): void
    {
        if (!($row['referenceCodeGenerated'] ?? false)) return;

        $code = strtoupper(trim($row['referenceCode'] ?? ''));
        if ($code === '' || Reference::where('code', $code)->exists()) {
            throw ValidationException::withMessages(['transaction.referenceCode' => 'Nomor referensi sudah digunakan. Generate nomor baru.']);
        }

        $description = collect([
            $row['title'] ?? null,
            $row['note'] ?? null,
            $row['po'] ?? null,
            $row['suratNo'] ?? null,
            $row['pr'] ?? null,
            $row['rfq'] ?? null,
            $row['tl'] ?? null,
            $row['inv'] ?? null,
        ])->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn ($value) => trim($value))
            ->implode(' · ');

        Reference::create([
            'code' => $code,
            'description' => mb_substr($description ?: 'Petty cash', 0, 500),
            'amount' => $row['debit'] ?? $row['credit'] ?? 0,
        ]);
    }

    private function extractKeywords(string $text): array
    {
        $keywords = [];
        preg_match_all('/(?<![A-Z0-9])(\d{2,6}\/[A-Z]{1,8}-PO\/\d{1,2}\/\d{4})(?![A-Z0-9])/i', $text, $poMatches);
        foreach (array_unique(array_map('strtoupper', $poMatches[1] ?? [])) as $value) {
            $keywords[] = ['kind' => 'po', 'value' => $value];
        }
        preg_match_all('/(?<![A-Z0-9])(OP|TX|PF|BL|RE|PAY)-[A-Z0-9]+(?:-[A-Z0-9]+)*/i', $text, $prefixMatches, PREG_SET_ORDER);
        foreach ($prefixMatches as $match) {
            $value = strtoupper($match[0]);
            if (!collect($keywords)->contains('value', $value)) {
                $keywords[] = ['kind' => 'prefix', 'value' => $value, 'prefix' => strtoupper($match[1])];
            }
        }
        return $keywords;
    }
}
