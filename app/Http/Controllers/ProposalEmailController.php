<?php

namespace App\Http\Controllers;

use App\Jobs\SendProposalEmail;
use App\Support\ProposalAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProposalEmailController extends Controller
{
    public function sendEmail(Request $request, string $token)
    {
        $data = $request->validate(['email' => 'required|email:rfc|max:254', 'request_id' => 'required|uuid']);
        $recipient = trim($data['email']);
        $hash = hash('sha256', $recipient);
        [$proposalId, $attempt, $dispatch] = DB::transaction(function () use ($request, $token, $data, $hash) {
            $row = ProposalAccess::owned($request, $token, true);
            $previous = DB::table('proposal_email_attempts')->where('proposal_id', $row->id)
                ->where('request_id', $data['request_id'])->first();
            if ($previous) {
                abort_unless(hash_equals($previous->recipient_hash, $hash), 409);

                return [(int) $row->id, $previous->id, false];
            }

            abort_if($row->withdrawn_at || $row->archived_at, 422, 'Предложение уже недоступно для отправки.');
            $snapshot = ProposalAccess::snapshot($row);
            ProposalAccess::ensureCurrent($row, $snapshot);
            abort_if(!$row->accepted_at && ProposalAccess::isExpired($snapshot), 422, 'Срок действия предложения истёк.');
            $attempt = DB::table('proposal_email_attempts')->insertGetId([
                'proposal_id' => $row->id, 'status' => 'queued', 'created_at' => now(),
                'request_id' => $data['request_id'], 'recipient_hash' => $hash,
            ]);

            return [(int) $row->id, $attempt, true];
        }, 3);
        if (!$dispatch) {
            return $this->result($attempt);
        }

        try {
            SendProposalEmail::dispatch($proposalId, $recipient, $attempt);
        } catch (\Throwable $failure) {
            DB::table('proposal_email_attempts')->where('id', $attempt)->where('status', 'queued')->update(['status' => 'failed']);
            throw $failure;
        }

        DB::table('proposal_contact_tasks')->where('proposal_id', $proposalId)->delete();

        return $this->result($attempt);
    }

    private function result(int $attempt)
    {
        $status = DB::table('proposal_email_attempts')->where('id', $attempt)->value('status');

        return response()->json(['queued' => $status === 'queued', 'status' => $status], 202)
            ->header('Cache-Control', 'private, no-store');
    }
}
