<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReceiptRegisterController extends Controller
{
    public function __invoke(Request $request)
    {
        $today = CarbonImmutable::today('Europe/Moscow');
        $period = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:'.$today->toDateString(),
        ]);
        abort_if(CarbonImmutable::parse($period['from'])->diffInDays(CarbonImmutable::parse($period['to'])) > 365,
            422, 'Выберите период не длиннее 366 дней.');

        $rows = DB::table('proposal_receipts as r')
            ->join('proposals as p', 'p.id', '=', 'r.proposal_id')
            ->leftJoin('proposal_invoices as i', function ($join) {
                $join->on('i.id', '=', 'r.invoice_id')->on('i.proposal_id', '=', 'p.id');
            })
            ->where('p.owner', 'user:'.$request->user()->id)
            ->whereBetween('r.paid_on', [$period['from'], $period['to']])
            ->select(['r.id', 'r.proposal_id', 'r.payment_index', 'r.paid_on', 'r.amount', 'r.reference', 'r.voided_at', 'i.id as invoice_id']);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            try {
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['КП', 'Счёт', 'Дата оплаты', 'Платёж', 'Сумма, ₽', 'Статус', 'Назначение'], ';', '"', '');
                foreach ($rows->lazyById(500, 'r.id', 'id') as $row) {
                    $reference = (string) $row->reference;
                    if (preg_match('/^[\s\p{Z}\p{Cf}]*[=+\-@]|^[\t\r\n]/u', $reference)) {
                        $reference = "'".$reference;
                    }
                    fputcsv($out, [
                        'КП-'.str_pad((string) $row->proposal_id, 4, '0', STR_PAD_LEFT),
                        $row->invoice_id ? ProposalInvoiceController::number($row->invoice_id) : '',
                        $row->paid_on, $row->payment_index + 1, number_format($row->amount / 100, 2, ',', ''),
                        $row->voided_at ? 'Аннулировано' : 'Учтено', $reference,
                    ], ';', '"', '');
                }
            } finally {
                fclose($out);
            }
        }, 'receipts-'.$period['from'].'-'.$period['to'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
