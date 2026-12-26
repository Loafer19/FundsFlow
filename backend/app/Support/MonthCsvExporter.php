<?php

namespace App\Support;

use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Generates an RFC 4180 CSV (with UTF-8 BOM for Excel) of a user's transactions for a given month.
 */
final class MonthCsvExporter
{
    /**
     * @return array{filename: string, contents: string, count: int, month: string}
     */
    public static function export(User $user, ?CarbonInterface $month = null): array
    {
        $target = ($month ?? $user->nowInTimezone())->copy();
        $from = $target->copy()->startOfMonth()->startOfDay();
        $to = $target->copy()->endOfMonth()->startOfDay();

        /** @var Collection<int, Transaction> $transactions */
        $transactions = $user->transactions()
            ->with('tags')
            ->onDays($from, $to)
            ->orderBy('at')
            ->orderBy('id')
            ->get();

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return [
                'filename' => 'fundsflow-' . $target->format('Y-m') . '.csv',
                'contents' => '',
                'count' => 0,
                'month' => $target->format('F Y'),
            ];
        }

        // UTF-8 BOM so Excel / Numbers display Ukrainian, Cyrillic and emoji cleanly.
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['Date', 'Kind', 'Amount', 'Tags / Accounts', 'Note', 'Fee'], ',', '"', '');

        foreach ($transactions as $transaction) {
            $isTransfer = $transaction->isTransfer();
            $kind = $isTransfer
                ? Transaction::KIND_TRANSFER
                : ((float) $transaction->amount > 0 ? 'income' : 'expense');

            $amount = number_format((float) $transaction->amount, 2, '.', '');
            $tagsLabel = self::formatTags($transaction);
            $fee = '';

            if ($isTransfer) {
                $extras = TransferData::currentExtras($transaction);

                if ($extras['fee'] > 0) {
                    $fee = number_format((float) $extras['fee'], 2, '.', '');
                }
            }

            fputcsv($stream, [
                $transaction->at->format('Y-m-d H:i'),
                $kind,
                $amount,
                self::safeCell($tagsLabel),
                self::safeCell((string) ($transaction->note ?? '')),
                $fee,
            ], ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return [
            'filename' => 'fundsflow-' . $target->format('Y-m') . '.csv',
            'contents' => $csv,
            'count' => $transactions->count(),
            'month' => $target->format('F Y'),
        ];
    }

    private static function formatTags(Transaction $transaction): string
    {
        if ($transaction->isTransfer()) {
            $fromId = TransferData::side($transaction->tags, Transaction::LINK_FROM);
            $toId = TransferData::side($transaction->tags, Transaction::LINK_TO);
            $byId = $transaction->tags->keyBy('id');
            $from = $fromId !== null ? $byId->get($fromId) : null;
            $to = $toId !== null ? $byId->get($toId) : null;

            $fromLabel = $from instanceof Tag ? trim($from->emoji . ' ' . $from->title) : '?';
            $toLabel = $to instanceof Tag ? trim($to->emoji . ' ' . $to->title) : '?';

            return "{$fromLabel} -> {$toLabel}";
        }

        return $transaction->tags
            ->map(static fn (Tag $tag): string => trim($tag->emoji . ' ' . $tag->title))
            ->filter(static fn (string $label): bool => $label !== '')
            ->implode('; ');
    }

    /**
     * Guard spreadsheet apps against formula execution on user-entered text.
     */
    private static function safeCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
