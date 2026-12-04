<?php

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

final class BankReceiptCsv
{
    public static function read(string $contents, string $owner, ?array $invoiceNumbers): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        if (!mb_check_encoding($contents, 'UTF-8')) {
            throw ValidationException::withMessages(['file' => 'Сохраните CSV в UTF-8.']);
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $rows = [];
        $seen = [];
        $today = today('Europe/Moscow')->toDateString();
        try {
            if (fgetcsv($stream, separator: ';', escape: '') !== ['id', 'date', 'amount', 'invoice']) {
                throw ValidationException::withMessages(['file' => 'Заголовок CSV должен быть id;date;amount;invoice.']);
            }
            for ($line = 2; ($columns = fgetcsv($stream, separator: ';', escape: '')) !== false; $line++) {
                if ($columns === [null]) {
                    continue;
                }
                if (count($rows) >= 100) {
                    throw ValidationException::withMessages(['file' => 'В одном файле может быть до 100 операций.']);
                }
                [$id, $date, $decimal, $invoice] = array_pad($columns, 4, '');
                $id = trim($id);
                $invoice = trim($invoice);
                $date = trim($date);
                $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
                    : false;
                $amount = Money::cents(trim($decimal));
                $status = 'ready';
                if (count($columns) !== 4 || !preg_match('/^[a-zA-Z0-9._\/-]{1,64}$/D', $id)
                    || !$parsed || $parsed->format('Y-m-d') !== $date || $date > $today || !$amount
                    || strlen($invoice) > 40) {
                    $status = 'invalid';
                } elseif (isset($seen[$id])) {
                    $status = 'duplicate';
                } elseif ($invoiceNumbers !== null && $invoice !== '' && !in_array($invoice, $invoiceNumbers, true)) {
                    $status = 'other_invoice';
                }
                if ($status !== 'invalid') {
                    $seen[$id] = true;
                }
                $rows[$line] = ['line' => $line, 'id' => $id, 'date' => $date, 'amount' => $amount,
                    'invoice' => $invoice, 'status' => $status,
                    'request_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'estimate/bank/'.$owner.'/'.$id)->toString()];
            }
        } finally {
            fclose($stream);
        }

        $imported = DB::table('proposal_receipts')->whereIn('request_id', array_column($rows, 'request_id'))
            ->pluck('request_id')->flip();
        foreach ($rows as &$row) {
            if ($row['status'] !== 'invalid' && $imported->has($row['request_id'])) {
                $row['status'] = 'duplicate';
            }
        }
        unset($row);

        return $rows;
    }
}
