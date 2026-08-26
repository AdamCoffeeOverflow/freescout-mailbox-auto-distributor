<?php

namespace Modules\MailboxAutoDistributor\Services;

use App\ActivityLog;
use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\User;
use Illuminate\Support\Facades\DB;
use Modules\MailboxAutoDistributor\Models\AuditLog;
use Modules\MailboxAutoDistributor\Models\PendingAssignment;
use Modules\MailboxAutoDistributor\Services\Settings;

class Assigner
{
    const CORE_LOG_NAME = 'mailbox_auto_distributor';

    public function __construct()
    {
        // Make the module alias constant available even if service is resolved
        // in unusual boot orders (e.g. artisan contexts).
        if (!defined('MAILBOXAUTODISTRIBUTOR_MODULE')) {
            define('MAILBOXAUTODISTRIBUTOR_MODULE', 'mailboxautodistributor');
        }
    }

    /**
     * Backward-compatible event entry point. Event-driven callers are deliberately queue-only so
     * assignment never mutates a Conversation inside FreeScout's notification lifecycle.
     */
    public function assignIfEnabled(Conversation $conversation, array $context = []): void
    {
        $this->queueIfEnabled($conversation, $context + ['source' => 'event']);
    }

    /**
     * Persist a pending assignment without changing the Conversation.
     *
     * FreeScout 1.8.233 registers notification events with the live Conversation model and processes
     * them later. Changing user_id in the originating hook can therefore change notification recipient
     * selection and expose the 1.8.233 BroadcastNotification object/int regression. This method is the
     * compatibility boundary: hooks enqueue only; the scheduler performs assignment later.
     */
    public function queueIfEnabled(Conversation $conversation, array $context = []): bool
    {
        $mailboxId = (int)$conversation->mailbox_id;
        $conversationId = (int)$conversation->id;
        if (!$mailboxId || !$conversationId) {
            return false;
        }

        return (bool)DB::transaction(function () use ($mailboxId, $conversationId, $context) {
            $mailbox = Mailbox::find($mailboxId);
            if (!$mailbox) {
                return false;
            }

            /** @var Settings $settings */
            $settings = app(Settings::class);
            $meta = $settings->forMailbox($mailbox);
            if (empty($meta['enabled'])) {
                return false;
            }

            $conversationFresh = Conversation::where('id', $conversationId)->lockForUpdate()->first();
            if (!$conversationFresh || (int)$conversationFresh->mailbox_id !== $mailboxId) {
                return false;
            }

            // Respect an existing manual/workflow assignment. The mailbox default may be replaced
            // later when the explicit override option is enabled, but it is left untouched here.
            if (!empty($conversationFresh->user_id)) {
                $mailboxDefault = (int)($mailbox->ticket_assignee ?? 0);
                $canOverrideDefault = !empty($meta['override_default_assignee'])
                    && $mailboxDefault > 0
                    && (int)$conversationFresh->user_id === $mailboxDefault;
                if (!$canOverrideDefault) {
                    return false;
                }
            }

            // Workflows-first adds its configured delay. Otherwise the row is due immediately and
            // will normally be picked up on the next scheduler pass (typically within one minute).
            $minutes = !empty($meta['defer_enabled']) ? (int)($meta['defer_minutes'] ?? 5) : 0;
            $minutes = max(0, min(60, $minutes));

            $this->enqueueDeferred($meta, $mailboxId, $conversationId, $minutes, $context);
            return true;
        }, 3);
    }

    /**
     * Used only by the pending processor. Assignment occurs outside the originating FreeScout hook.
     *
     * @param array $context Extra meta for audit/debugging.
     */
    public function assignNow(Conversation $conversation, array $context = []): void
    {
        $this->assignInternal($conversation, $context + ['source' => 'pending_worker']);
    }

    protected function assignInternal(Conversation $conversation, array $context = []): void
    {
        $mailboxId = (int)$conversation->mailbox_id;
        if (!$mailboxId) {
            return;
        }

        // Transaction protects round-robin pointer from race conditions.
        DB::transaction(function () use ($mailboxId, $conversation, $context) {
            /** @var Mailbox|null $mailbox */
            $mailbox = Mailbox::where('id', $mailboxId)->lockForUpdate()->first();
            if (!$mailbox) {
                return;
            }

            /** @var Settings $settings */
            $settings = app(Settings::class);
            $meta = $settings->forMailbox($mailbox);
            if (empty($meta['enabled'])) {
                return;
            }

            // Determine whether we should treat the conversation as "assignable".
            // Some mailbox settings auto-assign a default agent. When module is enabled,
            // we can optionally override that default.
            $conversationFresh = Conversation::where('id', $conversation->id)->lockForUpdate()->first();
            if (!$conversationFresh) {
                return;
            }

            $wasDefaultAssigned = false;
            if (!empty($conversationFresh->user_id)) {
                $shouldOverrideDefault = !empty($meta['override_default_assignee']);
                $mailboxDefault = (int)($mailbox->ticket_assignee ?? 0);
                if (!$shouldOverrideDefault || !$mailboxDefault || (int)$conversationFresh->user_id !== $mailboxDefault) {
                    // Already assigned by something else (manual, workflow, etc.). Respect it.
                    return;
                }
                $wasDefaultAssigned = true;
            }

            // Exclusions: skip if any excluded tag is present.
            if ($this->isExcludedByTags($conversationFresh, $meta)) {
                $this->audit($meta, $mailboxId, (int)$conversation->id, null, 'skipped', null, 'Excluded by tag', [
                    'source' => $context['source'] ?? 'event',
                ]);
                return;
            }


            $eligible = $meta['users'] ?? [];
            if (!is_array($eligible) || !count($eligible)) {
                // Fallback (optional)
                $this->tryFallback($mailbox, $meta, $conversationFresh, $context, 'Pool empty');
                return;
            }

            // Ensure users are valid, active, and have mailbox access.
            $eligible = array_values(array_unique(array_map('intval', $eligible)));
            $eligible = array_filter($eligible, function ($id) { return $id > 0; });
            if (!$eligible) {
                $this->tryFallback($mailbox, $meta, $conversationFresh, $context, 'No valid users in pool');
                return;
            }

            $eligible = $this->resolveAssignablePool($mailbox, $eligible);
            if (!$eligible) {
                $this->tryFallback($mailbox, $meta, $conversationFresh, $context, 'Pool assignees inactive or missing mailbox access');
                return;
            }

            $lastAssigned = (int)($meta['last_assigned_user_id'] ?? 0);

            // Sticky assignment (same customer + normalized subject)
            $stickyUserId = null;
            if (!empty($meta['sticky_enabled'])) {
                $days = (int)($meta['sticky_days'] ?? 60);
                $days = max(1, min(365, $days));
                $stickyUserId = $this->findStickyAssignee($conversationFresh, $mailboxId, $days, $eligible);
            }

            $mode = $meta['mode'] ?? 'round_robin';
            $selectedUserId = null;

            if ($stickyUserId) {
                $selectedUserId = $stickyUserId;
                $mode = 'sticky';
            } elseif ($mode === 'least_open') {
                $selectedUserId = $this->pickLeastOpen($mailboxId, $eligible, $lastAssigned);
                $mode = 'least_open';
            } else {
                $selectedUserId = $this->pickRoundRobin($eligible, $lastAssigned);
                $mode = 'round_robin';
            }

            if (!$selectedUserId) {
                $this->tryFallback($mailbox, $meta, $conversationFresh, $context, 'No eligible assignee selected');
                return;
            }

            // Assign (conversationFresh already locked above).

            // Assign using FreeScout helper so folder_id is updated correctly.
            $oldFolderId = (int)$conversationFresh->folder_id;
            $prevUserId = (int)$conversationFresh->user_id;
            $conversationFresh->setUser((int)$selectedUserId);
            $conversationFresh->save();

            // Update folder counters so sidebar badge reflects the move immediately.
            $newFolderId = (int)$conversationFresh->folder_id;
            if ($oldFolderId && $oldFolderId !== $newFolderId) {
                $oldFolder = Folder::find($oldFolderId);
                if ($oldFolder) {
                    $oldFolder->updateCountersNow();
                }
            }
            if ($newFolderId) {
                $newFolder = Folder::find($newFolderId);
                if ($newFolder) {
                    $newFolder->updateCountersNow();
                }
            }

            // Mine counters are computed by user_id (not by folder_id), so refresh them explicitly.
            if ($prevUserId > 0 && $prevUserId !== (int)$selectedUserId) {
                $this->updateMineFolderCountersNow($mailboxId, $prevUserId);
            }
            $this->updateMineFolderCountersNow($mailboxId, (int)$selectedUserId);

            // Persist pointer.
            $meta['last_assigned_user_id'] = (int)$selectedUserId;
            $meta['mode'] = ($meta['mode'] ?? 'round_robin'); // keep configured mode
            $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
            $mailbox->save();

            $this->audit($meta, $mailboxId, (int)$conversation->id, (int)$selectedUserId, 'assigned', $mode, null, [
                'source' => $context['source'] ?? 'event',
            ]);
        }, 3);
    }

    protected function enqueueDeferred(array $meta, int $mailboxId, int $conversationId, int $minutes, array $context = []): void
    {
        // Upsert by conversation_id to avoid duplicates.
        PendingAssignment::updateOrCreate(
            ['conversation_id' => $conversationId],
            [
                'mailbox_id' => $mailboxId,
                'run_at' => now()->addMinutes($minutes),
                'status' => 'waiting',
                'attempts' => 0,
                'processed_at' => null,
                'reason' => 'Waiting for FreeScout notification lifecycle',
                'snapshot' => [
                    'mode' => $meta['mode'] ?? 'round_robin',
                    'users' => $meta['users'] ?? [],
                    'source' => isset($context['source']) ? substr((string)$context['source'], 0, 64) : null,
                ],
            ]
        );
    }

    /**
     * Normalize selected mailbox assignees for distribution.
     *
     * FreeScout's Teams module represents teams as robot users. Those records can be assigned to
     * conversations, but they should not be filtered out by human-agent-only active checks.
     */
    protected function resolveAssignablePool(Mailbox $mailbox, array $selectedIds): array
    {
        $selectedIds = array_values(array_unique(array_map('intval', $selectedIds)));
        $selectedIds = array_values(array_filter($selectedIds, function ($id) {
            return $id > 0;
        }));

        if (!$selectedIds) {
            return [];
        }

        $mailboxUserIds = DB::table('mailbox_user')
            ->where('mailbox_id', (int)$mailbox->id)
            ->pluck('user_id')
            ->toArray();
        $mailboxUserIds = array_values(array_unique(array_map('intval', $mailboxUserIds)));
        $selectedIds = array_values(array_intersect($selectedIds, $mailboxUserIds));

        if (!$selectedIds) {
            return [];
        }

        $users = User::whereIn('id', $selectedIds)->get()->keyBy('id');
        $assignable = [];

        foreach ($selectedIds as $id) {
            $user = $users->get($id);
            if ($user && $this->isAssignableActor($user)) {
                $assignable[] = (int)$id;
            }
        }

        return $assignable;
    }

    /**
     * Human users must be active. Robot users are module-owned assignable actors such as Teams.
     */
    protected function isAssignableActor(User $user): bool
    {
        $typeRobot = defined(User::class.'::TYPE_ROBOT') ? constant(User::class.'::TYPE_ROBOT') : 2;
        $statusDeleted = defined(User::class.'::STATUS_DELETED') ? constant(User::class.'::STATUS_DELETED') : 3;

        if ((int)$user->type === (int)$typeRobot) {
            return (int)$user->status !== (int)$statusDeleted;
        }

        return $user->isActive();
    }

    protected function tryFallback(Mailbox $mailbox, array $meta, Conversation $conversationFresh, array $context, string $reason): void
    {
        $fallbackId = (int)($meta['fallback_user_id'] ?? 0);
        if (!$fallbackId) {
            $this->audit($meta, (int)$mailbox->id, (int)$conversationFresh->id, null, 'skipped', null, $reason, [
                'source' => $context['source'] ?? 'event',
            ]);
            return;
        }

        $fallbackPool = $this->resolveAssignablePool($mailbox, [$fallbackId]);
        if (!in_array($fallbackId, $fallbackPool, true)) {
            $this->audit($meta, (int)$mailbox->id, (int)$conversationFresh->id, null, 'skipped', null, 'Fallback inactive or missing mailbox access', [
                'source' => $context['source'] ?? 'event',
            ]);
            return;
        }

        // Respect existing workflow/manual assignments. The only existing assignment that may be
        // replaced is the mailbox default when the explicit override setting is enabled.
        if (!empty($conversationFresh->user_id)) {
            $mailboxDefault = (int)($mailbox->ticket_assignee ?? 0);
            if (empty($meta['override_default_assignee'])
                || !$mailboxDefault
                || (int)$conversationFresh->user_id !== $mailboxDefault
            ) {
                return;
            }
        }

        $oldFolderId = (int)$conversationFresh->folder_id;
        $prevUserId = (int)$conversationFresh->user_id;
        $conversationFresh->setUser($fallbackId);
        $conversationFresh->save();

        $newFolderId = (int)$conversationFresh->folder_id;
        if ($oldFolderId && $oldFolderId !== $newFolderId) {
            $oldFolder = Folder::find($oldFolderId);
            if ($oldFolder) {
                $oldFolder->updateCountersNow();
            }
        }
        if ($newFolderId) {
            $newFolder = Folder::find($newFolderId);
            if ($newFolder) {
                $newFolder->updateCountersNow();
            }
        }

        if ($prevUserId > 0 && $prevUserId !== $fallbackId) {
            $this->updateMineFolderCountersNow((int)$mailbox->id, $prevUserId);
        }
        $this->updateMineFolderCountersNow((int)$mailbox->id, $fallbackId);

        $this->audit($meta, (int)$mailbox->id, (int)$conversationFresh->id, $fallbackId, 'assigned', 'fallback', $reason, [
            'source' => $context['source'] ?? 'event',
        ]);
    }

    protected function isExcludedByTags(Conversation $conversation, array $meta): bool
    {
        $exclude = $meta['exclude_tags'] ?? '';
        if (!is_string($exclude) || trim($exclude) === '') {
            return false;
        }

        $excludeList = array_filter(array_map(function ($t) { return mb_strtolower(trim($t)); }, preg_split('/[,\n]+/', $exclude)));
        if (!$excludeList) {
            return false;
        }

        $tags = [];

        // Try common ways FreeScout exposes tags.
        if (method_exists($conversation, 'tags')) {
            try {
                $tags = $conversation->tags()->pluck('name')->toArray();
            } catch (\Throwable $e) {
                $this->logUnexpected('tag exclusion lookup', $e);
            }
        }
        if (!$tags && property_exists($conversation, 'tags') && is_array($conversation->tags)) {
            $tags = $conversation->tags;
        }
        if (!$tags && isset($conversation->meta['tags']) && is_array($conversation->meta['tags'])) {
            $tags = $conversation->meta['tags'];
        }

        $tags = array_map(function ($t) { return mb_strtolower(trim((string)$t)); }, $tags);
        foreach ($tags as $tag) {
            if ($tag !== '' && in_array($tag, $excludeList, true)) {
                return true;
            }
        }
        return false;
    }

    protected function findStickyAssignee(Conversation $conversation, int $mailboxId, int $days, array $eligible): ?int
    {
        $customerId = (int)($conversation->customer_id ?? 0);
        if (!$customerId) {
            return null;
        }

        $subject = $this->normalizeSubject((string)($conversation->subject ?? ''));
        if ($subject === '') {
            return null;
        }

        $since = now()->subDays($days);

        $candidates = Conversation::where('mailbox_id', $mailboxId)
            ->where('customer_id', $customerId)
            ->where('id', '!=', $conversation->id)
            ->whereNotNull('user_id')
            ->where('state', Conversation::STATE_PUBLISHED)
            ->where('created_at', '>=', $since)
            ->orderBy('created_at', 'desc')
            ->limit(25)
            ->get(['id', 'subject', 'user_id']);

        foreach ($candidates as $c) {
            $s = $this->normalizeSubject((string)$c->subject);
            if ($s !== '' && $s === $subject) {
                $uid = (int)$c->user_id;
                if ($uid && in_array($uid, $eligible, true)) {
                    return $uid;
                }
            }
        }

        return null;
    }

    protected function normalizeSubject(string $subject): string
    {
        $s = trim(mb_strtolower($subject));
        if ($s === '') {
            return '';
        }

        // Strip common reply/forward prefixes repeatedly.
        $prefixes = [
            're', 'fw', 'fwd', 'aw', 'sv', 'tr', 'wg', 'antwoord', 'antwort', 'réf', 'vs', 'enc',
        ];

        $pattern = '/^(' . implode('|', array_map('preg_quote', $prefixes)) . ')\s*:\s*/iu';
        for ($i = 0; $i < 5; $i++) {
            $new = preg_replace($pattern, '', $s);
            if ($new === null || $new === $s) {
                break;
            }
            $s = trim($new);
        }

        // Collapse whitespace.
        $collapsed = preg_replace('/\s+/u', ' ', $s);
        if ($collapsed !== null) {
            $s = $collapsed;
        }
        return trim($s);
    }

    protected function audit(array $meta, int $mailboxId, int $conversationId, ?int $assignedUserId, string $action, ?string $mode, ?string $reason, array $extraMeta = []): void
    {
        if (empty($meta['audit_enabled'])) {
            return;
        }

        try {
            AuditLog::create([
                'mailbox_id' => $mailboxId,
                'conversation_id' => $conversationId,
                'assigned_user_id' => $assignedUserId,
                'action' => $action,
                'mode' => $mode,
                'reason' => $reason,
                'meta' => $extraMeta,
            ]);

            $this->writeCoreActivityLog(
                $mailboxId,
                $conversationId,
                $assignedUserId,
                $action,
                $mode,
                $reason,
                $extraMeta
            );

            // Prune to last 200 per mailbox to avoid growth.
            $keep = 200;
            $ids = AuditLog::where('mailbox_id', $mailboxId)
                ->orderBy('id', 'desc')
                ->skip($keep)
                ->take(500)
                ->pluck('id')
                ->toArray();
            if ($ids) {
                AuditLog::whereIn('id', $ids)->delete();
            }
        } catch (\Throwable $e) {
            $this->logUnexpected('module audit logging', $e);
        }
    }

    protected function writeCoreActivityLog(
        int $mailboxId,
        int $conversationId,
        ?int $assignedUserId,
        string $action,
        ?string $mode,
        ?string $reason,
        array $extraMeta = []
    ): void {
        try {
            if (!class_exists(ActivityLog::class)) {
                return;
            }

            $description = 'Mailbox Auto-Distributor: '.$action;
            if ($mode) {
                $description .= ' via '.$mode;
            }

            $properties = [
                'mailbox_id' => $mailboxId,
                'conversation_id' => $conversationId,
                'assigned_user_id' => $assignedUserId,
                'action' => $action,
                'mode' => $mode,
                'reason' => $reason,
                'source' => $extraMeta['source'] ?? null,
            ];

            foreach ($extraMeta as $key => $value) {
                if (!array_key_exists($key, $properties)) {
                    $properties[$key] = $value;
                }
            }

            $data = [
                'log_name' => self::CORE_LOG_NAME,
                'description' => $description,
                'subject_id' => $conversationId,
                'subject_type' => Conversation::class,
                'properties' => $properties,
            ];

            if (\Auth::check()) {
                $data['causer_id'] = (int)\Auth::id();
                $data['causer_type'] = User::class;
            }

            ActivityLog::create($data);
        } catch (\Throwable $e) {
            $this->logUnexpected('FreeScout activity logging', $e);
        }
    }

    /**
     * Round-robin selection from ordered list.
     */
    protected function pickRoundRobin(array $eligible, int $lastAssigned): ?int
    {
        sort($eligible);

        if (!$eligible) {
            return null;
        }

        if (!$lastAssigned || !in_array($lastAssigned, $eligible, true)) {
            return (int)$eligible[0];
        }

        $idx = array_search($lastAssigned, $eligible, true);
        if ($idx === false) {
            return (int)$eligible[0];
        }

        $nextIdx = $idx + 1;
        if ($nextIdx >= count($eligible)) {
            $nextIdx = 0;
        }

        return (int)$eligible[$nextIdx];
    }

    /**
     * Pick user with least open conversations (Active + Pending) in a mailbox.
     * Tie-breaks using round-robin next selection.
     */
    protected function pickLeastOpen(int $mailboxId, array $eligible, int $lastAssigned): ?int
    {
        sort($eligible);

        if (!$eligible) {
            return null;
        }

        // Count open conversations per user in this mailbox.
        // Statuses: Active (1) + Pending (2) are typical "open". This is conservative and compatible.
        $counts = Conversation::selectRaw('user_id, COUNT(*) as c')
            ->where('mailbox_id', $mailboxId)
            ->whereIn('user_id', $eligible)
            ->whereIn('status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])
            ->where('state', Conversation::STATE_PUBLISHED)
            ->groupBy('user_id')
            ->pluck('c', 'user_id')
            ->toArray();

        $min = null;
        $best = [];

        foreach ($eligible as $uid) {
            $c = (int)($counts[$uid] ?? 0);
            if ($min === null || $c < $min) {
                $min = $c;
                $best = [$uid];
            } elseif ($c === $min) {
                $best[] = $uid;
            }
        }

        if (!$best) {
            return null;
        }

        // If tie, use round-robin within tied set.
        return $this->pickRoundRobin($best, $lastAssigned);
    }

    /**
     * Force-refresh counters for the personal "Mine" folder.
     *
     * Important: Mine folder counters are computed by user_id/mailbox_id,
     * not by conversations.folder_id. So if we assign a conversation,
     * we must explicitly refresh Mine counters or the sidebar badge can stay stale
     * until some other action triggers a full mailbox counters update.
     */
    protected function updateMineFolderCountersNow(int $mailboxId, int $userId): void
    {
        if ($mailboxId <= 0 || $userId <= 0) {
            return;
        }
        try {
            $mineFolder = Folder::where('mailbox_id', $mailboxId)
                ->where('type', Folder::TYPE_MINE)
                ->where('user_id', $userId)
                ->first();
            if ($mineFolder) {
                $mineFolder->updateCountersNow();
            }
        } catch (\Throwable $e) {
            $this->logUnexpected('Mine folder counter refresh', $e);
        }
    }

    protected function logUnexpected(string $operation, \Throwable $e): void
    {
        try {
            \Log::error(
                '[MailboxAutoDistributor] '.$operation.' failed: '.get_class($e).' code='.(string)$e->getCode()
            );
        } catch (\Throwable $ignored) {
            // Logging must never change assignment outcome.
        }
    }
}
