<?php

namespace Modules\MailboxAutoDistributor\Services;

use App\Conversation;
use Illuminate\Support\Facades\DB;
use Modules\MailboxAutoDistributor\Models\PendingAssignment;

class PendingProcessor
{
    /** @var Assigner */
    protected $assigner;

    public function __construct(Assigner $assigner)
    {
        $this->assigner = $assigner;
    }

    /**
     * Process due pending assignments. Returns the number transitioned to terminal states.
     */
    public function processDue(int $limit = 50): int
    {
        $limit = max(1, min(500, $limit));
        $this->recoverStaleWaiting();
        $this->recoverStaleProcessing();

        $pendingIds = PendingAssignment::query()
            ->where('status', 'pending')
            ->where('run_at', '<=', now())
            ->orderBy('run_at', 'asc')
            ->limit($limit)
            ->toBase()
            ->pluck('id')
            ->all();

        if (!$pendingIds) {
            return 0;
        }

        $processed = 0;

        foreach ($pendingIds as $pendingId) {
            $pendingId = (int)$pendingId;
            $claim = $this->claim($pendingId);
            if (!$claim) {
                continue;
            }

            try {
                $conversation = Conversation::find((int)$claim['conversation_id']);
                if (!$conversation) {
                    if ($this->finalize($pendingId, 'failed', 'Conversation not found')) {
                        $processed++;
                    }
                    continue;
                }

                if ((int)$conversation->mailbox_id !== (int)$claim['mailbox_id']) {
                    if ($this->finalize($pendingId, 'failed', 'Mailbox mismatch')) {
                        $processed++;
                    }
                    continue;
                }

                $beforeUserId = (int)$conversation->user_id;
                $snapshot = $this->sanitizeSnapshot($claim['snapshot']);

                // Assigner revalidates current settings and decides whether an existing assignment
                // is the overridable mailbox default or a manual/workflow assignment to preserve.
                $this->assigner->assignNow($conversation, [
                    'source' => !empty($snapshot['source']) ? $snapshot['source'].'_pending' : 'pending_worker',
                    'snapshot' => $snapshot,
                ]);

                $fresh = Conversation::find((int)$claim['conversation_id']);
                $afterUserId = $fresh ? (int)$fresh->user_id : 0;

                if ($fresh && $afterUserId > 0 && ($beforeUserId === 0 || $afterUserId !== $beforeUserId)) {
                    if ($this->finalize($pendingId, 'assigned', null)) {
                        $processed++;
                    }
                } elseif ($beforeUserId > 0 && $afterUserId === $beforeUserId) {
                    if ($this->finalize($pendingId, 'skipped', 'Existing assignment preserved')) {
                        $processed++;
                    }
                } elseif ($this->finalize($pendingId, 'skipped', 'No eligible assignee')) {
                    $processed++;
                }
            } catch (\Throwable $e) {
                $this->logUnexpected('pending assignment '.$pendingId, $e);
                if ($this->retryOrFail($pendingId)) {
                    $processed++;
                }
            }
        }

        return $processed;
    }

    protected function claim(int $pendingId)
    {
        return DB::transaction(function () use ($pendingId) {
            $locked = PendingAssignment::where('id', $pendingId)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'pending' || $locked->run_at > now()) {
                return null;
            }

            $locked->status = 'processing';
            $locked->attempts = (int)$locked->attempts + 1;
            $locked->reason = null;
            $locked->processed_at = null;
            $locked->save();

            return [
                'conversation_id' => (int)$locked->conversation_id,
                'mailbox_id' => (int)$locked->mailbox_id,
                'snapshot' => $locked->snapshot,
            ];
        }, 3);
    }

    protected function finalize(int $pendingId, string $status, $reason): bool
    {
        $allowed = ['assigned', 'skipped', 'failed'];
        if (!in_array($status, $allowed, true)) {
            $status = 'failed';
            $reason = 'Invalid terminal status';
        }

        return (bool)DB::transaction(function () use ($pendingId, $status, $reason) {
            $locked = PendingAssignment::where('id', $pendingId)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'processing') {
                return false;
            }

            $locked->status = $status;
            $locked->reason = $reason;
            $locked->processed_at = now();
            $locked->save();
            return true;
        }, 3);
    }

    /**
     * Return true when the row became terminal, false when a retry was scheduled.
     */
    protected function retryOrFail(int $pendingId): bool
    {
        $maxAttempts = max(1, min(10, (int)config('mailboxautodistributor.pending_process.max_attempts', 3)));
        $baseMinutes = max(1, min(15, (int)config('mailboxautodistributor.pending_process.retry_base_minutes', 2)));

        return (bool)DB::transaction(function () use ($pendingId, $maxAttempts, $baseMinutes) {
            $locked = PendingAssignment::where('id', $pendingId)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'processing') {
                return false;
            }

            $attempts = max(1, (int)$locked->attempts);
            if ($attempts >= $maxAttempts) {
                $locked->status = 'failed';
                $locked->reason = 'Processing error after retries';
                $locked->processed_at = now();
                $locked->save();
                return true;
            }

            $delay = min(60, $baseMinutes * (int)pow(2, max(0, $attempts - 1)));
            $locked->status = 'pending';
            $locked->run_at = now()->addMinutes($delay);
            $locked->reason = 'Retry scheduled';
            $locked->processed_at = null;
            $locked->save();
            return false;
        }, 3);
    }

    protected function recoverStaleWaiting(): void
    {
        $staleMinutes = max(5, min(120, (int)config('mailboxautodistributor.pending_process.stale_waiting_minutes', 30)));
        $cutoff = now()->subMinutes($staleMinutes);

        PendingAssignment::where('status', 'waiting')
            ->where('updated_at', '<=', $cutoff)
            ->update([
                'status' => 'pending',
                'reason' => 'Recovered abandoned notification-lifecycle wait',
            ]);
    }

    protected function recoverStaleProcessing(): void
    {
        $staleMinutes = max(5, min(120, (int)config('mailboxautodistributor.pending_process.stale_processing_minutes', 10)));
        $maxAttempts = max(1, min(10, (int)config('mailboxautodistributor.pending_process.max_attempts', 3)));
        $cutoff = now()->subMinutes($staleMinutes);

        PendingAssignment::where('status', 'processing')
            ->where('updated_at', '<=', $cutoff)
            ->where('attempts', '>=', $maxAttempts)
            ->update([
                'status' => 'failed',
                'reason' => 'Stale processing exceeded retry limit',
                'processed_at' => now(),
            ]);

        PendingAssignment::where('status', 'processing')
            ->where('updated_at', '<=', $cutoff)
            ->where('attempts', '<', $maxAttempts)
            ->update([
                'status' => 'pending',
                'run_at' => now(),
                'reason' => 'Recovered stale processing',
                'processed_at' => null,
            ]);
    }

    protected function sanitizeSnapshot($snapshot): array
    {
        if (!is_array($snapshot)) {
            return [];
        }

        return [
            'mode' => isset($snapshot['mode']) ? (string)$snapshot['mode'] : null,
            'users' => isset($snapshot['users']) && is_array($snapshot['users'])
                ? array_values(array_filter(array_map('intval', $snapshot['users']), function ($id) {
                    return $id > 0;
                }))
                : [],
            'source' => isset($snapshot['source']) ? substr((string)$snapshot['source'], 0, 64) : null,
        ];
    }

    protected function logUnexpected($operation, \Throwable $e): void
    {
        try {
            \Log::error(
                '[MailboxAutoDistributor] '.$operation.' failed: '.get_class($e).' code='.(string)$e->getCode()
            );
        } catch (\Throwable $ignored) {
            // Logging must not break assignment processing.
        }
    }
}
