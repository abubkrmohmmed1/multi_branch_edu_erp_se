<?php

namespace App\Services\Accounting;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Legacy dashboard totals, using effective posted dates and the currency on the entry. */
final class FinancialPeriodFigures
{
    public function build(?int $branch, ?string $from, string $to): array
    {
        $moves = fn () => DB::table('account_moves as m')->where('m.state', 'posted')->where('m.date', '<=', $to)
            ->when($branch !== null, fn ($q) => $q->where('m.branch_id', $branch));
        $period = fn (Builder $q) => $q->when($from !== null, fn ($q) => $q->where('m.date', '>=', $from));
        $lineScope = fn (Builder $q) => $q->join('account_move_lines as l', 'l.move_id', '=', 'm.id')
            ->join('account_accounts as a', 'a.id', '=', 'l.account_id')->whereColumn('l.branch_id', 'm.branch_id')
            ->whereColumn('l.currency_code', 'm.currency_code')->whereColumn('a.branch_id', 'm.branch_id');
        $receivable = fn () => $lineScope($moves())->where('a.code', '1200');
        $billed = $period($receivable())->join('invoices as i', 'i.move_id', '=', 'm.id')->where('m.move_type', 'out_invoice')
            ->whereColumn('i.branch_id', 'm.branch_id')->whereColumn('i.currency_code', 'm.currency_code')
            ->selectRaw('m.branch_id, m.currency_code, SUM(l.debit - l.credit) as total, COUNT(DISTINCT i.id) as invoice_count')
            ->groupBy('m.branch_id', 'm.currency_code')->get();
        $additions = $period($moves())->join('annual_invoice_items as item', 'item.move_id', '=', 'm.id')->join('invoices as i', 'i.id', '=', 'item.invoice_id')
            ->where('item.kind', 'addition')->whereColumn('item.branch_id', 'm.branch_id')->whereColumn('i.branch_id', 'm.branch_id')
            ->whereColumn('i.currency_code', 'm.currency_code')->selectRaw('m.branch_id, m.currency_code, SUM(item.amount) as total')
            ->groupBy('m.branch_id', 'm.currency_code')->get();
        $credits = $period($moves())->join('invoice_credit_notes as note', 'note.move_id', '=', 'm.id')
            ->whereColumn('note.branch_id', 'm.branch_id')->whereColumn('note.currency_code', 'm.currency_code')->where('m.move_type', 'out_refund')
            ->selectRaw('m.branch_id, m.currency_code, SUM(note.amount) as total')->groupBy('m.branch_id', 'm.currency_code')->get();
        $pendingReceivable = $receivable()->selectRaw('m.branch_id, m.currency_code, SUM(l.debit - l.credit) as total')
            ->groupBy('m.branch_id', 'm.currency_code')->get();
        $cashPerReceipt = $period($lineScope($moves()))->join('payments as p', 'p.move_id', '=', 'm.id')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->whereColumn('p.branch_id', 'm.branch_id')->whereColumn('i.branch_id', 'm.branch_id')->whereColumn('i.currency_code', 'm.currency_code')
            ->whereColumn('p.receipt_number', 'm.ref')->where(fn ($q) => $q->where(fn ($q) => $q->where('p.payment_channel', 'cash')->where('a.code', '1010'))
            ->orWhere(fn ($q) => $q->whereIn('p.payment_channel', ['bankak', 'bank_transfer', 'cheque'])->where('a.code', '1020')))
            ->groupBy('m.branch_id', 'm.currency_code', 'p.id', 'p.payment_channel', 'p.amount')
            ->selectRaw('m.branch_id, m.currency_code, p.payment_channel, SUM(l.debit - l.credit) as net')
            ->havingRaw('ROUND(SUM(l.debit - l.credit), 2) = ROUND(p.amount, 2) AND p.amount > 0');
        $collections = DB::query()->fromSub($cashPerReceipt, 'receipts')->selectRaw('branch_id, currency_code, payment_channel, SUM(net) as total, COUNT(*) as tx_count')
            ->groupBy('branch_id', 'currency_code', 'payment_channel')->orderBy('payment_channel')->orderBy('currency_code')->get();
        $byBranch = $channels = [];
        foreach (['billed' => $billed, 'additions' => $additions, 'credits' => $credits, 'outstanding' => $pendingReceivable, 'collected' => $collections] as $kind => $rows) {
            foreach ($rows as $row) {
                $key = $row->branch_id.':'.$row->currency_code;
                $byBranch[$key] ??= ['branch_id' => (int) $row->branch_id, 'currency_code' => $row->currency_code,
                    'invoice_count' => 0, 'billed' => 0, 'collected' => 0, 'outstanding' => 0];
                $field = in_array($kind, ['credits', 'additions'], true) ? 'billed' : $kind;
                $cents = (int) round($row->total * 100);
                $byBranch[$key][$field] += $kind === 'credits' ? -$cents : $cents;
                $byBranch[$key]['invoice_count'] += (int) ($row->invoice_count ?? 0);
                if ($kind === 'collected') {
                    $channel = $row->currency_code.':'.$row->payment_channel;
                    $channels[$channel] ??= ['currency_code' => $row->currency_code, 'payment_channel' => $row->payment_channel, 'total' => 0, 'tx_count' => 0];
                    $channels[$channel]['total'] += $cents;
                    $channels[$channel]['tx_count'] += (int) $row->tx_count;
                }
            }
        }
        $names = DB::table('branches')->whereIn('id', array_unique(array_column($byBranch, 'branch_id')))->pluck('name', 'id');
        $byCurrency = [];
        foreach ($byBranch as &$row) {
            $row['branch_name'] = $names->get($row['branch_id']);
            $currency = $row['currency_code'];
            $byCurrency[$currency] ??= ['currency_code' => $currency, 'invoice_count' => 0, 'billed' => 0, 'collected' => 0, 'outstanding' => 0];
            foreach (['invoice_count', 'billed', 'collected', 'outstanding'] as $field) {
                $byCurrency[$currency][$field] += $row[$field];
            }
        }
        unset($row);
        $normalize = function (array $row) use ($from): array {
            $row['collection_rate'] = $from === null && $row['billed'] > 0 && $row['collected'] <= $row['billed']
                ? round($row['collected'] / $row['billed'] * 100, 1) : null;
            foreach (['billed', 'collected', 'outstanding'] as $field) {
                $row[$field] /= 100;
            }

            return $row;
        };
        ksort($byCurrency);
        $channels = array_map(fn ($r) => array_replace($r, ['total' => $r['total'] / 100]), $channels);

        return ['currencies' => array_values(array_map($normalize, $byCurrency)), 'branches' => array_values(array_map($normalize, $byBranch)), 'channels' => array_values($channels)];
    }
}
