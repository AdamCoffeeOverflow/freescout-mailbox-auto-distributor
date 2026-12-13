<img width="250" height="250" alt="icon" src="https://github.com/user-attachments/assets/8672d8bc-2038-41a2-b7a6-e494c43cd452" />


Author: AdamCoffeeOverflow

<a href="https://www.buymeacoffee.com/AdamOverflow" target="_blank" rel="noopener noreferrer">
  <img
    src="https://img.buymeacoffee.com/button-api/?text=Buy%20me%20coffee!&emoji=%E2%98%95&slug=AdamOverflow&button_colour=FF5F5F&font_colour=ffffff&font_family=Inter&outline_colour=000000&coffee_colour=FFDD00"
    alt="Buy me a coffee"
  />
</a>

# freescout-mailbox-auto-distributor
Automatically assigns new incoming customer conversations, and optionally moved unassigned conversations, in a mailbox to a selected assignee pool

<img width="800" height="900" alt="Screenshot 2026-02-14 143256" src="https://github.com/user-attachments/assets/b00f7099-9346-4ef1-8156-f7091f23d7eb" />

- **Round-robin (rotate)**
- **Least open (even by workload)** — assigns to the assignee with the fewest **Active + Pending** conversations in the same mailbox.

## Install
1. Download the **Release** Version for easy install (Do not download via **<> Code link**)
2. Copy the module folder into your FreeScout instance:
   - `Modules/MailboxAutoDistributor`
3. Activate it in **Manage → Modules**.
4. (Optional) clear caches:
   - `php artisan cache:clear`

## Configuration (per mailbox)

Go to **Mailboxes → (your mailbox) → Mailbox Auto-Distributor** in the mailbox settings menu.

The module uses its own settings page rather than embedding its fields in Edit Mailbox. Existing mailbox configuration is retained; no settings migration is required.

- Enable Auto-Distributor
- Choose a distribution mode
- Select eligible agents or Teams
- Optional: enable **Moved tickets** to distribute conversations moved into this mailbox when they land unassigned

Settings are stored **per mailbox** (mailbox meta), so each mailbox can have its own pool and mode.

## Permissions

The settings section is shown only to users who can update mailbox settings:

- Admins
- Mailbox managers/users with the mailbox permission to **Update Settings**

If a user cannot update mailbox settings, they will not see or be able to change Auto-Distributor configuration.

## Behavior

- Runs on **incoming customer-created conversations**.
- Optional **Moved tickets** setting: when FreeScout moves a conversation into this mailbox and it lands unassigned, Auto-Distributor applies the same mailbox distribution rules.
- By default, assigns only if the conversation is **unassigned**.
- If the mailbox has a **default assignee** configured, enable **Override default assignee** in the module settings to let the pool assignment take precedence.
- Does not change tags/statuses/threads.

## Notes

- Teams module compatibility: Teams can be selected as assignees when they have access to the mailbox.
- Assignee emails are not displayed in the mailbox settings pool to avoid exposing addresses unnecessarily.

- Least-open counts only **Active + Pending** conversations.
- If the eligible assignee pool is empty or invalid, the module does nothing (conversation stays unassigned).

## License

AGPL-3.0-or-later. See `LICENSE`.


## Workflows-first (deferred assignment)

If you use the FreeScout Workflows module (or any automation that assigns tickets), enable **Workflows-first (defer assignment)** in the mailbox settings.

How it works:
- On new customer ticket, Auto-Distributor enqueues a pending assignment and waits.
- When processed, it assigns **only if the conversation is still unassigned**.

### Cron (recommended)

This module integrates with Laravel Scheduler via FreeScout's `schedule` hook.

If your server already runs FreeScout's scheduler (recommended):

```bash
* * * * * php /path/to/freescout/artisan schedule:run >> /dev/null 2>&1
```

…then deferred assignments are processed automatically.

If you prefer a dedicated cron (also works):

```bash
php artisan mailboxautodistributor:process
```

If you cannot run cron, enable **Web fallback (no-cron mode)**. This is less reliable and processes pending assignments only when new customer tickets arrive.

## Migrations

This module includes database tables for deferred assignments and audit logs. When diagnostics are enabled for a mailbox, entries are also written to **Manage > Logs > Mailbox Auto Distributor**. After installing/updating, run:

```bash
php artisan migrate
```
