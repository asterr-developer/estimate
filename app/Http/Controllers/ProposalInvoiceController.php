<?php

namespace App\Http\Controllers;

use App\Support\InvoiceShare;
use App\Support\ProposalAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\ProposalPaymentHistory;
use Dompdf\Dompdf;
use Dompdf\Options;

final class ProposalInvoiceController extends Controller
{
    public function __construct(private ProposalPaymentController $payments) {}

    public function paymentDocument(string $token, int $payment)
    {
        $row = ProposalAccess::find($token);
        abort_unless($row->accepted_at && !$row->archived_at, 404);
        $snapshot = ProposalAccess::snapshot($row);
        $summary = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
        abort_if($summary['requires_reconciliation'], 422, 'В предыдущих версиях есть оплаты. Уточните остаток у подрядчика.');
        $entry = $summary['schedule'][$payment] ?? null;
        abort_unless($entry && $entry['remaining'] > 0, 404);
        ProposalAccess::ensureCurrent($row, $snapshot);
        abort_if(empty($snapshot['sender_details']), 422, 'Подрядчику нужно указать платёжные реквизиты.');
        return $this->renderPaymentPdf('estimate-payment-pdf', compact('snapshot', 'entry', 'row', 'payment'),
            'payment-'.$row->id.'-'.($payment + 1).'.pdf');
    }

    public function issueInvoice(Request $request, string $token)
    {
        $data = $request->validate(['request_id' => 'required|uuid', 'remaining' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $token, $data) {
            $row = ProposalAccess::owned($request, $token, true);
            $previous = DB::table('proposal_invoices')->where('request_id', $data['request_id'])->first();
            if ($previous) {
                abort_unless((int) $previous->proposal_id === (int) $row->id
                    && json_decode($previous->summary, true, flags: JSON_THROW_ON_ERROR)['remaining'] === (int) $data['remaining'], 409);

                return;
            }

            [$snapshot, $summary] = $this->invoiceData($row);
            abort_unless($summary['remaining'] === (int) $data['remaining'], 409, 'Остаток изменился. Обновите оплаты.');
            abort_if(DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')->exists(),
                409, 'На эту редакцию уже выпущен счёт. Сначала отмените его, если нужен новый.');
            DB::table('proposal_invoices')->insert([
                'proposal_id' => $row->id, 'request_id' => $data['request_id'], 'issued_on' => today('Europe/Moscow')->toDateString(),
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            ]);
        }, 3);

        return $this->payments->receipts($request, $token);
    }

    public function cancelInvoice(Request $request, string $token, int $invoice)
    {
        DB::transaction(function () use ($request, $token, $invoice) {
            $row = ProposalAccess::owned($request, $token, true);
            $query = DB::table('proposal_invoices')->where('proposal_id', $row->id)->where('id', $invoice);
            abort_unless((clone $query)->exists(), 404);
            $query->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
        }, 3);

        return $this->payments->receipts($request, $token);
    }

    public function shareInvoice(Request $request, string $token, int $invoice)
    {
        [, $code, $expires] = DB::transaction(function () use ($request, $token, $invoice) {
            $row = ProposalAccess::owned($request, $token, true);
            $stored = DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')->find($invoice);
            abort_unless($stored, 404);
            abort_unless($row->accepted_at && !$row->archived_at && !$row->withdrawn_at, 422);
            ProposalAccess::ensureCurrent($row, ProposalAccess::snapshot($row));
            InvoiceShare::manual(InvoiceShare::active()->where('invoice_id', $invoice))
                ->update(['revoked_at' => now()]);

            return InvoiceShare::issue($invoice);
        }, 3);

        return response()->json(['url' => route('invoice.client', ['code' => $code], false), 'expires_at' => $expires->toDateTimeString()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function revokeInvoiceShare(Request $request, string $token, int $invoice)
    {
        DB::transaction(function () use ($request, $token, $invoice) {
            $row = ProposalAccess::owned($request, $token, true);
            abort_unless(DB::table('proposal_invoices')->where('proposal_id', $row->id)->where('id', $invoice)->exists(), 404);
            DB::table('proposal_invoice_shares')->where('invoice_id', $invoice)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }, 3);

        return response()->noContent();
    }

    public function clientInvoice(string $code)
    {
        [$row, $invoice, $unavailable] = $this->sharedInvoice($code);
        $data = ['unavailable' => $unavailable, 'pdfPath' => route('invoice.client.pdf', ['code' => $code], false)];
        if (!$unavailable) {
            $snapshot = json_decode($invoice->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $issued = json_decode($invoice->summary, true, flags: JSON_THROW_ON_ERROR);
            $current = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
            $data += [
                'number' => self::number($invoice->id), 'title' => $snapshot['title'],
                'issuedOn' => \Illuminate\Support\Carbon::parse($invoice->issued_on)->format('d.m.Y'),
                'issuedAmount' => $issued['remaining'], 'remaining' => $current['remaining'],
                'rubles' => fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.',
            ];
        }

        return response()->view('estimate-invoice-share', $data, $unavailable ? 410 : 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function clientInvoicePdf(string $code)
    {
        [$row, $invoice, $unavailable] = $this->sharedInvoice($code);
        abort_if($unavailable, 410);

        return $this->storedInvoicePdf($row, $invoice)->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex');
    }

    private function sharedInvoice(string $code): array
    {
        $share = DB::table('proposal_invoice_shares')->where('token_hash', hash('sha256', $code))->first();
        abort_unless($share, 404);
        $invoice = DB::table('proposal_invoices')->find($share->invoice_id);
        abort_unless($invoice, 404);
        $row = DB::table('proposals')->find($invoice->proposal_id);
        abort_unless($row, 404);
        $reason = match (true) {
            $invoice->cancelled_at !== null => 'Подрядчик отменил счёт.',
            $share->revoked_at !== null => 'Подрядчик отозвал ссылку.',
            $share->expires_at === null || \Illuminate\Support\Carbon::parse($share->expires_at)->lte(now())
                => 'Срок ссылки истёк. Запросите новую ссылку у подрядчика.',
            !$row->accepted_at || $row->archived_at || $row->withdrawn_at || ProposalAccess::replacement($row, ProposalAccess::snapshot($row)) !== null
                => 'Смета больше не доступна для оплаты по этому счёту.',
            default => null,
        };

        return [$row, $invoice, $reason];
    }

    public function downloadInvoice(Request $request, string $token, int $invoice)
    {
        $row = ProposalAccess::owned($request, $token);
        $stored = DB::table('proposal_invoices')->where('proposal_id', $row->id)->find($invoice);
        abort_unless($stored, 404);

        return $this->storedInvoicePdf($row, $stored);
    }

    private function storedInvoicePdf(object $row, object $stored)
    {
        $snapshot = json_decode($stored->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $summary = json_decode($stored->summary, true, flags: JSON_THROW_ON_ERROR);
        $issuedOn = \Illuminate\Support\Carbon::parse($stored->issued_on)->format('d.m.Y');
        $number = self::number($stored->id);
        $rubles = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.';

        return $this->renderPaymentPdf('estimate-invoice-draft', compact('row', 'snapshot', 'summary', 'issuedOn', 'number', 'rubles'),
            strtolower($number).'.pdf');
    }

    public static function number(int $id): string
    {
        return 'INV-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function invoiceDraft(Request $request, string $token)
    {
        $row = ProposalAccess::owned($request, $token);
        [$snapshot, $summary] = $this->invoiceData($row);
        $issuedOn = today('Europe/Moscow')->format('d.m.Y');
        $rubles = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.';

        return $this->renderPaymentPdf('estimate-invoice-draft', compact('row', 'snapshot', 'summary', 'issuedOn', 'rubles'),
            'invoice-draft-'.$row->id.'.pdf');
    }

    private function invoiceData(object $row): array
    {
        abort_unless($row->accepted_at && !$row->archived_at && !$row->withdrawn_at, 404);
        $snapshot = ProposalAccess::snapshot($row);
        ProposalAccess::ensureCurrent($row, $snapshot);
        $summary = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
        abort_if($summary['requires_reconciliation'], 422, 'Распределите поступления по актуальному графику.');
        abort_unless($summary['remaining'] > 0, 422, 'Смета полностью оплачена.');
        abort_if(blank($snapshot['sender_details'] ?? null), 422, 'Укажите реквизиты подрядчика.');

        return [$snapshot, $summary];
    }

    private function renderPaymentPdf(string $template, array $data, string $filename)
    {
        $pdf = new Dompdf(new Options(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]));
        $pdf->setPaper('A4');
        $pdf->loadHtml(view($template, $data)->render(), 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
