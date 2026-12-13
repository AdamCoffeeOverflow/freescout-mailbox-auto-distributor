<?php

namespace Modules\MailboxAutoDistributor\Http\Controllers;

use App\Mailbox;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Modules\MailboxAutoDistributor\Services\Settings;

class MailboxSettingsController extends Controller
{
    const MAX_POOL_SIZE = 100;
    const MAX_EXCLUDE_TAGS_LENGTH = 1000;

    public function edit($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        abort_unless(auth()->user()->can('updateSettings', $mailbox), 403);

        $meta = app(Settings::class)->forMailbox($mailbox);
        $mailboxUserIds = $this->mailboxUserIds($mailbox);
        $mailboxUsers = $mailboxUserIds
            ? \App\User::whereIn('id', $mailboxUserIds)->orderBy('first_name')->orderBy('last_name')->get()
            : collect();

        return view(MAILBOXAUTODISTRIBUTOR_MODULE.'::mailboxes.settings', [
            'mailbox' => $mailbox,
            'mad' => $meta,
            'mailbox_users' => $mailboxUsers,
        ]);
    }

    public function save($id, Request $request)
    {
        return \DB::transaction(function () use ($id, $request) {
            $mailbox = Mailbox::where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless(auth()->user()->can('updateSettings', $mailbox), 403);

            $validator = $this->mailboxSettingsValidator(Validator::make($request->all(), ['mad_enabled' => 'required|in:0,1']), $mailbox, $request);
            if ($validator->fails()) {
                return redirect()->route('mailboxautodistributor.mailboxes.settings', ['id' => $id])
                    ->withErrors($validator)->withInput();
            }

            $this->mailboxSettingsBeforeSave($mailbox, $request);
            $mailbox->save();

            \Session::flash('flash_success_floating', __('Mailbox settings saved'));

            return redirect()->route('mailboxautodistributor.mailboxes.settings', ['id' => $id]);
        });
    }

    protected function mailboxSettingsValidator($validator, $mailbox, $request)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return $validator;
        }

        $validator->after(function ($validator) use ($mailbox, $request) {
            $enabled = (bool)$request->input('mad_enabled');

            // Disabled module settings must not be blocked by inactive fields.
            if (!$enabled) {
                return;
            }

            $mode = (string)$request->input('mad_mode', 'round_robin');
            if (!in_array($mode, ['round_robin', 'least_open'], true)) {
                $validator->errors()->add('mad_mode', __('Please choose a valid distribution mode.'));
            }

            $usersValid = true;
            $users = $this->normalizePostedIds($request->input('mad_users', []), $usersValid);
            if (!$usersValid) {
                $validator->errors()->add('mad_users', __('Please choose a valid agent selection.'));
            } elseif (count($users) > self::MAX_POOL_SIZE) {
                $validator->errors()->add('mad_users', __('Too many assignees were selected.'));
            }

            $allowedIds = $this->mailboxUserIds($mailbox);
            if ($users && array_diff($users, $allowedIds)) {
                $validator->errors()->add('mad_users', __('One or more selected assignees are not available for this mailbox.'));
            }

            $fallbackRaw = $request->input('mad_fallback_user_id', 0);
            if (!$this->isIntegerInput($fallbackRaw)) {
                $validator->errors()->add('mad_fallback_user_id', __('Please choose a valid fallback assignee.'));
            } else {
                $fallbackId = (int)$fallbackRaw;
                if ($fallbackId > 0 && !in_array($fallbackId, $allowedIds, true)) {
                    $validator->errors()->add('mad_fallback_user_id', __('The fallback assignee is not available for this mailbox.'));
                }
            }

            $this->validateIntegerRange($validator, $request->input('mad_defer_minutes', 5), 1, 60, 'mad_defer_minutes', __('Defer minutes must be between 1 and 60.'));
            $this->validateIntegerRange($validator, $request->input('mad_sticky_days', 60), 1, 365, 'mad_sticky_days', __('Sticky lookback must be between 1 and 365 days.'));

            $excludeTags = $request->input('mad_exclude_tags') ?? '';
            if (!is_string($excludeTags) || mb_strlen($excludeTags) > self::MAX_EXCLUDE_TAGS_LENGTH) {
                $validator->errors()->add('mad_exclude_tags', __('Exclusion tags are too long.'));
            }
        });

        return $validator;
    }

    protected function mailboxSettingsBeforeSave($mailbox, $request)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return;
        }

        $enabled = (bool)$request->input('mad_enabled');

        $meta = isset($mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE])
            ? $mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE]
            : [];
        if (!is_array($meta)) {
            $meta = [];
        }

        // Preserve inactive module configuration when explicitly disabling the module.
        // Disabling Auto-Distributor also remains safe if stored assignees changed.
        if (!$enabled) {
            $meta['enabled'] = 0;
            $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
            return;
        }

        $mode = (string)$request->input('mad_mode', 'round_robin');

        $idsValid = true;
        $users = $this->normalizePostedIds($request->input('mad_users', []), $idsValid);
        $allowedIds = $this->mailboxUserIds($mailbox);
        $users = array_values(array_intersect($users, $allowedIds));
        $users = array_slice($users, 0, self::MAX_POOL_SIZE);

        $deferEnabled = (bool)$request->input('mad_defer_enabled');
        $deferMinutes = max(1, min(60, (int)$request->input('mad_defer_minutes', 5)));
        // In-request fallback processing is intentionally disabled on 1.8.233 compatibility builds.
        $webFallback = false;

        $stickyEnabled = (bool)$request->input('mad_sticky_enabled');
        $stickyDays = max(1, min(365, (int)$request->input('mad_sticky_days', 60)));

        $excludeTags = trim((string)$request->input('mad_exclude_tags', ''));
        if (mb_strlen($excludeTags) > self::MAX_EXCLUDE_TAGS_LENGTH) {
            $excludeTags = mb_substr($excludeTags, 0, self::MAX_EXCLUDE_TAGS_LENGTH);
        }

        $fallbackUserId = max(0, (int)$request->input('mad_fallback_user_id', 0));
        if ($fallbackUserId > 0 && !in_array($fallbackUserId, $allowedIds, true)) {
            $fallbackUserId = 0;
        }

        $meta['enabled'] = 1;
        $meta['mode'] = in_array($mode, ['round_robin', 'least_open'], true) ? $mode : 'round_robin';
        $meta['users'] = $users;
        $meta['defer_enabled'] = $deferEnabled ? 1 : 0;
        $meta['defer_minutes'] = $deferMinutes;
        $meta['web_fallback'] = $webFallback ? 1 : 0;
        $meta['sticky_enabled'] = $stickyEnabled ? 1 : 0;
        $meta['sticky_days'] = $stickyDays;
        $meta['exclude_tags'] = $excludeTags;
        $meta['fallback_user_id'] = $fallbackUserId;
        $meta['override_default_assignee'] = (bool)$request->input('mad_override_default_assignee') ? 1 : 0;
        $meta['assign_moved_unassigned'] = (bool)$request->input('mad_assign_moved_unassigned') ? 1 : 0;
        $meta['audit_enabled'] = (bool)$request->input('mad_audit_enabled') ? 1 : 0;

        if (empty($users)
            || (!empty($meta['last_assigned_user_id'])
                && !in_array((int)$meta['last_assigned_user_id'], $users, true))
        ) {
            $meta['last_assigned_user_id'] = 0;
        }

        $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
    }

    protected function normalizePostedIds($values, &$valid)
    {
        $valid = true;
        if (!is_array($values)) {
            $valid = false;
            return [];
        }

        $ids = [];
        foreach ($values as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (!$this->isIntegerInput($value) || (int)$value <= 0) {
                $valid = false;
                continue;
            }
            $ids[] = (int)$value;
        }

        return array_values(array_unique($ids));
    }

    protected function mailboxUserIds($mailbox)
    {
        $ids = \DB::table('mailbox_user')
            ->where('mailbox_id', (int)$mailbox->id)
            ->pluck('user_id')
            ->toArray();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    protected function isIntegerInput($value)
    {
        if (is_int($value)) {
            return true;
        }
        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1;
    }

    protected function validateIntegerRange($validator, $value, $min, $max, $field, $message)
    {
        if (!$this->isIntegerInput($value) || (int)$value < $min || (int)$value > $max) {
            $validator->errors()->add($field, $message);
        }
    }

}
