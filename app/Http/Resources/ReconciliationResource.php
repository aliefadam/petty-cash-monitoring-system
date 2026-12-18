<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReconciliationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = $this->derivedSummary();
        $transactions = $this->whenLoaded('transactions', fn () => TransactionResource::collection($this->transactions)->resolve());

        return [
            'id' => (string) $this->id,
            'month' => $this->month,
            'year' => $this->year,
            'fileName' => $this->file_name,
            'uploadedAt' => $this->uploaded_at->toISOString(),
            'openingBalance' => $this->opening_balance !== null ? (float) $this->opening_balance : $summary['openingBalance'],
            'balanceShortage' => $this->balance_shortage !== null ? (float) $this->balance_shortage : $summary['balanceShortage'],
            'updatedBalance' => $this->updated_balance !== null ? (float) $this->updated_balance : $summary['updatedBalance'],
            'pendingReimburse' => $this->pending_reimburse !== null ? (float) $this->pending_reimburse : $summary['pendingReimburse'],
            'transactions' => $transactions,
        ];
    }

    private function derivedSummary(): array
    {
        if (!$this->relationLoaded('transactions') || $this->transactions->isEmpty()) {
            return ['openingBalance' => null, 'balanceShortage' => null, 'updatedBalance' => null, 'pendingReimburse' => null];
        }

        $transactions = $this->transactions->sortBy(fn ($transaction) => sprintf('%s-%010d-%010d', $transaction->transaction_date?->format('Y-m-d') ?? '', $transaction->row_number ?? 0, $transaction->id))->values();
        $openingIndex = $transactions->search(fn ($transaction) => preg_match('/saldo\s+awal/i', implode(' ', array_filter([$transaction->title, $transaction->note, $transaction->description]))));
        $openingTransaction = $openingIndex !== false ? $transactions[$openingIndex] : null;
        $movement = fn ($transaction) => $transaction->type === 'DB' ? (float) $transaction->amount : -(float) $transaction->amount;
        $openingBalance = $openingTransaction
            ? (float) ($openingTransaction->debit ?? $openingTransaction->amount)
            : ($transactions[0]->balance !== null ? (float) $transactions[0]->balance - $movement($transactions[0]) : null);

        $calculatedBalance = $openingBalance;
        foreach ($transactions->slice($openingIndex !== false ? $openingIndex + 1 : 0) as $transaction) {
            if ($calculatedBalance !== null) $calculatedBalance += $movement($transaction);
        }

        $last = $transactions->last();
        $updatedBalance = $last->balance !== null ? (float) $last->balance : $calculatedBalance;
        $pendingReimburse = $transactions
            ->filter(fn ($transaction) => strtolower(trim((string) $transaction->reimburse)) === 'belum')
            ->sum(fn ($transaction) => (float) $transaction->amount);

        return [
            'openingBalance' => $openingBalance,
            'balanceShortage' => $openingBalance !== null && $updatedBalance !== null ? $openingBalance - $updatedBalance : null,
            'updatedBalance' => $updatedBalance,
            'pendingReimburse' => $pendingReimburse,
        ];
    }
}
